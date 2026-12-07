<?php
/*
 * compare.php  (the Comparison report, stretch goal A)
 *
 * WHAT THIS FILE DOES
 * Finds where the two capture points disagree. Read-only. Four views, picked
 * with ?v= in the URL:
 *   onesided      connections only one machine saw
 *   bytes         connections both saw, but whose byte counts differ by more
 *                 than the margin typed into the form
 *   clock         connections both saw at start times too far apart to merge
 *   unregistered  inbound hits on a port with no registered service, with who saw them
 *
 * WHERE THE SELF-JOINS ARE
 * onesided and clock join connection to itself (aliases a and b) on the
 * interface, both addresses, both ports and the protocol, looking for a row
 * the OTHER capture point reported within NEAR_WINDOW seconds.
 *   clock:     keeps the pairs that exist. ingest.php did not merge them because
 *              the start times were more than MERGE_WINDOW seconds apart.
 *   onesided:  LEFT JOIN and keep only rows where no partner was found, so a
 *              clock disagreement is not also counted as a missed connection.
 */

require_once __DIR__ . "/db.php";

// ---- Section 1: read the inputs from the URL ----
$views = [
    "onesided" => "Seen by one capture point only",
    "bytes" => "Byte counts disagree",
    "clock" => "Start times disagree",
    "unregistered" => "Inbound on unregistered ports",
];
$v = $_GET["v"] ?? "onesided";
if (!isset($views[$v])) {
    $v = "onesided";
}
$days = max(1, min(365, (int) ($_GET["days"] ?? 7)));
$margin = max(1, min(100, (int) ($_GET["margin"] ?? 10)));

// ---- Section 2: SQL pieces shared by several queries ----
// a and b describe the same connection when all of these match
$same_connection = "b.mac_address = a.mac_address
       AND b.local_ip = a.local_ip AND b.local_port = a.local_port
       AND b.remote_ip = a.remote_ip AND b.remote_port = a.remote_port
       AND b.protocol = a.protocol
       AND b.started_at BETWEEN a.started_at - INTERVAL " . NEAR_WINDOW . " SECOND
                            AND a.started_at + INTERVAL " . NEAR_WINDOW . " SECOND";
// true when a merged row's two byte counts are further apart than ? percent of the bigger one
$bytes_differ = "(ABS(a.bytes_sent - a.confirmed_bytes_sent) * 100 > ? * GREATEST(a.bytes_sent, a.confirmed_bytes_sent)
        OR ABS(a.bytes_received - a.confirmed_bytes_received) * 100 > ? * GREATEST(a.bytes_received, a.confirmed_bytes_received))";
$seen_by = "CONCAT_WS(' + ', r.hostname, f.hostname)";

// ---- Section 3: the summary boxes ----
$mark = sql_mark();
// Counts the captured connections in the window four ways: all of them, the ones both capture
// points saw, the ones whose byte counts disagree, and the inbound ones on unregistered ports.
// One pass over the rows. Each SUM counts the rows where its condition is true.
$summary = rows(
    "SELECT COUNT(*) AS captured,
            COALESCE(SUM(a.confirmed_by IS NOT NULL), 0) AS seen_by_both,
            COALESCE(SUM(a.confirmed_by IS NOT NULL AND $bytes_differ), 0) AS bytes_disagree,
            COALESCE(SUM(a.direction = 'inbound' AND a.svc_device_id IS NULL), 0) AS unregistered
     FROM connection a
     WHERE a.reported_by IS NOT NULL
       AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY",
    "iii",
    [$margin, $margin, $days]
)[0];
// The other two boxes need the self-join, so each is its own query.
// Counts the pairs of rows that are the same connection but were not merged, because the two
// capture points reported start times too far apart.
$clock_pairs = rows(
    "SELECT COUNT(*) AS n
     FROM connection a
     JOIN connection b ON $same_connection AND b.reported_by > a.reported_by
     WHERE a.confirmed_by IS NULL AND b.confirmed_by IS NULL
       AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY",
    "i",
    [$days]
)[0]["n"];
// Counts the rows only one capture point reported, with no matching row from the other.
$one_sided = rows(
    "SELECT COUNT(*) AS n
     FROM connection a
     LEFT JOIN connection b ON $same_connection AND b.reported_by <> a.reported_by
     WHERE a.reported_by IS NOT NULL AND a.confirmed_by IS NULL AND b.connection_id IS NULL
       AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY",
    "i",
    [$days]
)[0]["n"];

$box_sql = sql_since($mark);

// ---- Section 4: build the query for the chosen view ----
// Aliases: a = the connection, b = the same connection as the other capture point
// reported it, r / f = the capture points behind reported_by / confirmed_by,
// i = interface, d = device, o = organization.
$breakdown = [];
switch ($v) {
    case "onesided":
        // The FROM and WHERE shared by the two queries in this view: unmerged rows that have no
        // matching row from the other capture point.
        $from = "FROM connection a
JOIN capture_point r ON r.capture_point_id = a.reported_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
LEFT JOIN connection b
        ON $same_connection
       AND b.reported_by <> a.reported_by
WHERE a.confirmed_by IS NULL
  AND b.connection_id IS NULL
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY";
        // Lists the newest 200 connections that only one capture point saw.
        $sql = "SELECT a.connection_id AS id, " . local_time("a.started_at") . " AS started_local,
       d.name AS device, a.direction, a.access_path,
       CONCAT(a.local_ip, ':', a.local_port) AS local_end,
       CONCAT(a.remote_ip, ':', a.remote_port) AS remote_end, a.protocol,
       r.hostname AS seen_only_by, a.bytes_sent, a.bytes_received
$from
ORDER BY a.started_at DESC
LIMIT 200";
        $types = "i";
        $params = [$days];
        // Counts the same rows per capture point, to show who is seeing things the other misses.
        $breakdown = rows("SELECT r.hostname AS seen_only_by, COUNT(*) AS connections\n$from\nGROUP BY r.hostname ORDER BY connections DESC", $types, $params);
        break;

    case "bytes":
        // Lists the newest 200 merged connections whose two byte counts differ by more than the margin,
        // with how far apart they are in percent.
        $sql = "SELECT a.connection_id AS id, " . local_time("a.started_at") . " AS started_local,
       d.name AS device, a.direction,
       CONCAT(a.remote_ip, ':', a.remote_port) AS remote_end,
       r.hostname AS first_point, a.bytes_sent, a.bytes_received,
       f.hostname AS second_point,
       a.confirmed_bytes_sent AS second_bytes_sent, a.confirmed_bytes_received AS second_bytes_received,
       ROUND(100 * GREATEST(
             ABS(a.bytes_sent - a.confirmed_bytes_sent) / GREATEST(a.bytes_sent, a.confirmed_bytes_sent, 1),
             ABS(a.bytes_received - a.confirmed_bytes_received) / GREATEST(a.bytes_received, a.confirmed_bytes_received, 1)
       ), 1) AS percent_apart
FROM connection a
JOIN capture_point r ON r.capture_point_id = a.reported_by
JOIN capture_point f ON f.capture_point_id = a.confirmed_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE $bytes_differ
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY
ORDER BY a.started_at DESC
LIMIT 200";
        $types = "iii";
        $params = [$margin, $margin, $days];
        break;

    case "clock":
        // Lists the newest 200 pairs of rows that are the same connection, reported by the two
        // capture points at start times too far apart to merge.
        // b.reported_by > a.reported_by lists each pair once instead of twice
        $sql = "SELECT a.connection_id AS id_a, b.connection_id AS id_b,
       d.name AS device, a.direction,
       CONCAT(a.remote_ip, ':', a.remote_port) AS remote_end,
       r.hostname AS first_point, " . local_time("a.started_at") . " AS first_started_local,
       f.hostname AS second_point, " . local_time("b.started_at") . " AS second_started_local,
       TIMESTAMPDIFF(SECOND, a.started_at, b.started_at) AS seconds_apart
FROM connection a
JOIN connection b
        ON $same_connection
       AND b.reported_by > a.reported_by
JOIN capture_point r ON r.capture_point_id = a.reported_by
JOIN capture_point f ON f.capture_point_id = b.reported_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE a.confirmed_by IS NULL
  AND b.confirmed_by IS NULL
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY
ORDER BY a.started_at DESC
LIMIT 200";
        $types = "i";
        $params = [$days];
        break;

    case "unregistered":
        // Lists the newest 200 inbound connections to a port with no registered service, with who saw them.
        $sql = "SELECT a.connection_id AS id, " . local_time("a.started_at") . " AS started_local,
       d.name AS device, a.local_port, a.protocol, a.remote_ip,
       o.org_name AS organization, a.access_path, $seen_by AS seen_by
FROM connection a
JOIN capture_point r ON r.capture_point_id = a.reported_by
LEFT JOIN capture_point f ON f.capture_point_id = a.confirmed_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
LEFT JOIN organization o ON o.org_id = a.org_id
WHERE a.direction = 'inbound'
  AND a.svc_device_id IS NULL
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY
ORDER BY a.started_at DESC
LIMIT 200";
        $types = "i";
        $params = [$days];
        break;
}
$result = rows($sql, $types, $params);

// ---- Section 5: output ----
page_header(
    "Comparison",
    0,
    "This is the comparison report from my A stretch goal. It finds where the two capture "
    . "points disagree. The one-sided and start-time views join the connection table against "
    . "itself to look for the other machine's row for the same connection."
);
$boxes = [
    "captured connections" => $summary["captured"],
    "seen by both" => $summary["seen_by_both"],
    "seen by one only" => $one_sided,
    "byte counts disagree" => $summary["bytes_disagree"],
    "start times disagree" => $clock_pairs,
    "inbound, unregistered port" => $summary["unregistered"],
];
?>
<div class="cards">
<?php foreach ($boxes as $label => $n): ?>
    <div class="card"><b><?php echo number_format($n); ?></b><span><?php echo $label; ?></span></div>
<?php endforeach; ?>
</div>

<?php show_sql($box_sql, "Show the SQL behind these counts"); ?>

<form class="inline panel" method="get" action="compare.php" style="margin-top:14px">
    <input type="hidden" name="v" value="<?php echo h($v); ?>">
    <label>Look back (days)
        <input type="number" name="days" min="1" max="365" value="<?php echo $days; ?>">
    </label>
    <label>Byte margin (%)
        <input type="number" name="margin" min="1" max="100" value="<?php echo $margin; ?>">
    </label>
    <button type="submit">Run</button>
</form>

<p class="tabs">
<?php foreach ($views as $key => $label): ?>
    <a<?php echo $key == $v ? ' class="here"' : ''; ?> href="compare.php?v=<?php echo $key; ?>&amp;days=<?php echo $days; ?>&amp;margin=<?php echo $margin; ?>"><?php echo h($label); ?></a>
<?php endforeach; ?>
</p>

<h2><?php echo h($views[$v]); ?></h2>
<?php if ($breakdown): ?>
    <?php show_table($breakdown); ?>
    <p class="hint">The newest 200 of them:</p>
<?php endif; ?>
<?php show_table($result); ?>

<?php show_sql($sql); ?>
<?php
page_footer();
