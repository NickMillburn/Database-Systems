<?php
/*
 * ingest.php  (where the capture agents send what they saw)
 *
 * WHAT THIS FILE DOES
 * It is not a page for people. agent/capture_agent.py talks to it over HTTP and
 * gets JSON back. The agents have no database login. This file is their only
 * way in, and it stores their rows with the same functions the Log a connection
 * form uses (connection_lib.php).
 *
 *   GET  ingest.php?hostname=pve
 *        "Who am I and what do you know?" Returns the capture point's last
 *        report time and the list of registered interfaces.
 *   POST ingest.php   with a JSON body {"hostname": "pve", "connections": [ ... ]}
 *        Stores the batch and returns how many rows were inserted, merged,
 *        already known, or rejected. An empty batch is a heartbeat.
 *
 * THE MERGE
 * Two capture points can see the same connection. For every row in a batch the
 * page looks for a row another capture point already reported with the same
 * interface, addresses, ports and protocol and a start time within MERGE_WINDOW
 * seconds.
 *   found, not yet confirmed  -> UPDATE it: set confirmed_by and the second pair
 *                                of byte counts. Both views end up in one row.
 *   found, reported by me     -> nothing to do. Sending a batch twice is harmless.
 *   not found                 -> INSERT a new row with reported_by = this capture point.
 *
 * WHY THERE IS A LOCK
 * Both agents report the same connections at almost the same moment. Without
 * the lock each could look, find nothing, and insert, leaving two rows for one
 * connection. GET_LOCK makes the batches take turns.
 */

require_once __DIR__ . "/connection_lib.php";

header("Content-Type: application/json");

function reply($status, $data)
{
    http_response_code($status);
    echo json_encode($data) . "\n";
    exit;
}

// ---- Section 1: who is calling ----
if (!hash_equals(INGEST_TOKEN, $_SERVER["HTTP_X_NETOBS_TOKEN"] ?? "")) {
    reply(403, ["error" => "Wrong or missing X-Netobs-Token header."]);
}
$is_post = $_SERVER["REQUEST_METHOD"] == "POST";
$body = [];
if ($is_post) {
    $body = json_decode(file_get_contents("php://input"), true);
    if (!is_array($body) || !is_array($body["connections"] ?? null)) {
        reply(400, ["error" => "The body must be JSON with a connections list."]);
    }
}
$hostname = (string) ($is_post ? ($body["hostname"] ?? "") : ($_GET["hostname"] ?? ""));
// Looks up the capture point with the hostname the agent gave.
$capture_point = rows("SELECT capture_point_id, last_report_at FROM capture_point WHERE hostname = ?", "s", [$hostname]);
if (!$capture_point) {
    reply(404, ["error" => "$hostname is not a registered capture point. Add it on the Manage page."]);
}
$me = (int) $capture_point[0]["capture_point_id"];

// ---- Section 2: GET, the agent asking what the database knows ----
if (!$is_post) {
    // An agent that has never reported starts after the newest row that did not
    // come from a capture point, so adding agents to a database that already has
    // generated history does not repeat that history.
    // The query finds the end time of the newest connection that did not come from a capture point.
    $resume = $capture_point[0]["last_report_at"]
           ?? rows("SELECT MAX(ended_at) AS newest FROM connection WHERE reported_by IS NULL")[0]["newest"];
    reply(200, [
        "hostname" => $hostname,
        "last_report_at" => $capture_point[0]["last_report_at"],
        "resume_from" => $resume,
        "merge_window" => MERGE_WINDOW,
        // Lists every registered interface with its device name, so the agent knows which MAC addresses are mine.
        "interfaces" => rows(
            "SELECT i.mac_address AS mac, d.name AS device, i.if_type
             FROM interface i JOIN device d ON d.device_id = i.device_id
             ORDER BY i.mac_address"
        ),
    ]);
}

// ---- Section 3: POST, store one reported connection ----
// Returns "inserted", "merged" or "duplicate", or throws with the reason it was refused.
function store_report($me, $r, $source)
{
    $c = [];
    foreach (["mac", "direction", "access_path", "protocol", "local_ip", "remote_ip", "started_at", "ended_at"] as $key) {
        $c[$key] = is_string($r[$key] ?? null) ? trim($r[$key]) : "";
    }
    foreach (["local_port", "remote_port", "bytes_sent", "bytes_received"] as $key) {
        $c[$key] = max(0, (int) ($r[$key] ?? 0));
    }
    $c["mac"] = strtolower($c["mac"]);
    $c["org"] = is_string($r["org"] ?? null) ? $r["org"] : "";
    $c["remote_mac"] = is_string($r["remote_mac"] ?? null) ? strtolower($r["remote_mac"]) : "";

    $device = interface_device($c["mac"]);
    if (!$device) {
        throw new InvalidArgumentException("Interface " . $c["mac"] . " is not registered.");
    }
    $problem = check_connection($c);
    if ($problem !== "") {
        throw new InvalidArgumentException($problem);
    }
    $time_format = '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/';
    if (!preg_match($time_format, $c["started_at"]) || !preg_match($time_format, $c["ended_at"])
        || $c["ended_at"] < $c["started_at"]) {
        throw new InvalidArgumentException("started_at and ended_at must be UTC YYYY-MM-DD HH:MM:SS, in that order.");
    }

    // Finds the rows a capture point already reported for this same connection: same
    // interface, addresses, ports and protocol, starting within MERGE_WINDOW seconds.
    // idx_conn_mac_started narrows this to one interface and a few seconds.
    $matches = rows(
        "SELECT connection_id, reported_by, confirmed_by
         FROM connection
         WHERE mac_address = ?
           AND started_at BETWEEN ? - INTERVAL " . MERGE_WINDOW . " SECOND AND ? + INTERVAL " . MERGE_WINDOW . " SECOND
           AND local_ip = ? AND local_port = ? AND remote_ip = ? AND remote_port = ? AND protocol = ?
           AND reported_by IS NOT NULL
         ORDER BY connection_id",
        "ssssisis",
        [$c["mac"], $c["started_at"], $c["started_at"],
         $c["local_ip"], $c["local_port"], $c["remote_ip"], $c["remote_port"], $c["protocol"]]
    );
    $unconfirmed = null;
    foreach ($matches as $m) {
        if ($m["reported_by"] == $me || $m["confirmed_by"] == $me) {
            return "duplicate";
        }
        if ($m["confirmed_by"] === null && $unconfirmed === null) {
            $unconfirmed = $m["connection_id"];
        }
    }
    if ($unconfirmed !== null) {
        // The merge: marks the first reporter's row as confirmed by this capture point
        // and stores this side's byte counts on it.
        run(
            "UPDATE connection
             SET confirmed_by = ?, confirmed_bytes_sent = ?, confirmed_bytes_received = ?
             WHERE connection_id = ?",
            "iiii",
            [$me, $c["bytes_sent"], $c["bytes_received"], $unconfirmed]
        );
        return "merged";
    }
    if ($matches) {
        // two other capture points already hold both slots of this row
        return "duplicate";
    }
    insert_connection($c, link_connection($c, (int) $device["device_id"]), $source, $me);
    return "inserted";
}

// ---- Section 4: POST, the whole batch in one transaction ----
// source says whether the rows are real ("capture") or simulated ("capture-sim")
$source = ($body["simulated"] ?? false) ? "capture-sim" : "capture";
$result = ["inserted" => 0, "merged" => 0, "duplicate" => 0, "rejected_count" => 0, "rejected" => []];

// Takes the named lock so two batches cannot be stored at the same time. Waits up to 30 seconds for it.
if (!rows("SELECT GET_LOCK('netobs_ingest', 30) AS got")[0]["got"]) {
    reply(503, ["error" => "Another batch is still being stored. Try again."]);
}
db()->begin_transaction();
try {
    foreach ($body["connections"] as $n => $r) {
        try {
            $result[store_report($me, is_array($r) ? $r : [], $source)]++;
        } catch (InvalidArgumentException $e) {
            // one bad row does not sink the batch. The agent is told why, for the first 20.
            $result["rejected_count"]++;
            if (count($result["rejected"]) < 20) {
                $result["rejected"][] = ["index" => $n, "reason" => $e->getMessage()];
            }
        }
    }
    // Records that this capture point reported just now (the heartbeat).
    run("UPDATE capture_point SET last_report_at = UTC_TIMESTAMP() WHERE capture_point_id = ?", "i", [$me]);
    db()->commit();
} catch (mysqli_sql_exception $e) {
    db()->rollback();
    // Gives the lock back so the next batch can go, even though this one failed.
    rows("SELECT RELEASE_LOCK('netobs_ingest')");
    reply(500, ["error" => "Database refused the batch: " . $e->getMessage()]);
}
// Gives the lock back so the next batch can go.
rows("SELECT RELEASE_LOCK('netobs_ingest')");
reply(200, $result);
