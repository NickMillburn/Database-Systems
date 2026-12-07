<?php
/*
 * connection_lib.php
 *
 * WHAT THIS FILE DOES
 * The one code path that puts a row into the connection table. Two callers use it:
 *   add_connection.php   a person typing one connection into the form
 *   ingest.php           a capture agent sending a batch over HTTP
 * Both hand over what a raw log line would contain. The functions here check
 * it and look up the foreign keys in the other tables, so a connection reported
 * by a machine is linked exactly the same way as one typed in by hand.
 *
 * WHAT IS IN IT
 *   interface_device()   which device a MAC address belongs to
 *   check_connection()   refuses values that make no sense
 *   link_connection()    finds the service (TARGETS) and the organization (BELONGS TO)
 *   insert_connection()  the INSERT
 *
 * The lookups remember their answers for the rest of the request. A batch from
 * an agent has hundreds of rows but only a few dozen different addresses, so
 * this saves most of the queries.
 */

require_once __DIR__ . "/db.php";

// which access paths make sense for each direction
const ALLOWED_PATHS = [
    "outbound" => ["internet"],
    "inbound"  => ["tailscale", "cloudflare_tunnel", "port_forward"],
    "internal" => ["lan", "tailscale"],
];

// The device a registered interface belongs to, or null if the MAC is not registered.
function interface_device($mac)
{
    static $cache = [];
    if (!isset($cache[$mac])) {
        // Looks up the device that owns the interface with this MAC address.
        $found = rows(
            "SELECT d.device_id, d.name
             FROM interface i JOIN device d ON d.device_id = i.device_id
             WHERE i.mac_address = ?",
            "s",
            [$mac]
        );
        if (!$found) {
            return null;
        }
        $cache[$mac] = $found[0];
    }
    return $cache[$mac];
}

// Returns "" when the connection is acceptable, otherwise the reason it is not.
function check_connection($c)
{
    if (!isset(ALLOWED_PATHS[$c["direction"]])) {
        return "Pick a direction.";
    }
    if (!in_array($c["access_path"], ALLOWED_PATHS[$c["direction"]])) {
        return "A connection that is " . $c["direction"] . " can only use: "
             . implode(", ", ALLOWED_PATHS[$c["direction"]]) . ".";
    }
    if ($c["protocol"] != "tcp" && $c["protocol"] != "udp") {
        return "Protocol must be tcp or udp.";
    }
    if (!filter_var($c["local_ip"], FILTER_VALIDATE_IP) || !filter_var($c["remote_ip"], FILTER_VALIDATE_IP)) {
        return "Local and remote IP must be valid IP addresses.";
    }
    if ($c["local_port"] < 1 || $c["local_port"] > 65535 || $c["remote_port"] < 1 || $c["remote_port"] > 65535) {
        return "Ports must be between 1 and 65535.";
    }
    return "";
}

// The registered service on device + port + protocol, or null.
function service_at($device_id, $port, $protocol)
{
    static $cache = [];
    $key = "$device_id/$port/$protocol";
    if (!array_key_exists($key, $cache)) {
        // Looks up the registered service on this device, port and protocol, with its device's name.
        $found = rows(
            "SELECT s.service_name, d.name
             FROM service s JOIN device d ON d.device_id = s.device_id
             WHERE s.device_id = ? AND s.port = ? AND s.protocol = ?",
            "iis",
            [$device_id, $port, $protocol]
        );
        $cache[$key] = $found ? $found[0] : null;
    }
    return $cache[$key];
}

// Which of my devices last used this address as its own, or 0.
// A miss is not remembered: the device may show up later in the same batch.
function device_at_ip($ip)
{
    static $cache = [];
    if (!isset($cache[$ip])) {
        // Finds the device whose interface most recently used this address as its local IP.
        $found = rows(
            "SELECT i.device_id
             FROM connection c JOIN interface i ON i.mac_address = c.mac_address
             WHERE c.local_ip = ?
             ORDER BY c.started_at DESC LIMIT 1",
            "s",
            [$ip]
        );
        if (!$found) {
            return 0;
        }
        $cache[$ip] = (int) $found[0]["device_id"];
    }
    return $cache[$ip];
}

// The organization earlier connections to this address were linked to, or null.
function org_for_ip($ip)
{
    static $cache = [];
    if (!isset($cache[$ip])) {
        // Finds the organization on the most recent connection to this remote address.
        $found = rows(
            "SELECT c.org_id, o.org_name
             FROM connection c JOIN organization o ON o.org_id = c.org_id
             WHERE c.remote_ip = ?
             ORDER BY c.started_at DESC LIMIT 1",
            "s",
            [$ip]
        );
        if (!$found) {
            return null;
        }
        $cache[$ip] = $found[0];
    }
    return $cache[$ip];
}

// An organization looked up by its name, or null.
function org_by_name($name)
{
    static $cache = [];
    if (!array_key_exists($name, $cache)) {
        // Looks up one organization by its exact name.
        $found = rows("SELECT org_id, org_name FROM organization WHERE org_name = ?", "s", [$name]);
        $cache[$name] = $found ? $found[0] : null;
    }
    return $cache[$name];
}

// Find the two optional foreign keys for a connection that passed check_connection().
// $c may carry hints: org_id (picked on the form), org (a name sent by an agent),
// remote_mac (an agent that can see the other end's MAC address).
// Returns org_id, svc_device_id, svc_port, svc_protocol (each may be null) and
// notes, a list of sentences saying what was linked.
function link_connection($c, $device_id)
{
    $links = ["org_id" => null, "svc_device_id" => null, "svc_port" => null, "svc_protocol" => null, "notes" => []];

    // the service that was hit (the TARGETS relationship)
    $look_device = 0;
    $look_port = 0;
    if ($c["direction"] == "inbound") {
        // someone reached this device, so the service is on this device at the local port
        $look_device = $device_id;
        $look_port = $c["local_port"];
    } elseif ($c["direction"] == "internal") {
        // this device reached another one of mine. Its MAC says which one for certain.
        // Without it, fall back to whichever device last used the remote IP.
        $target = !empty($c["remote_mac"]) ? interface_device($c["remote_mac"]) : null;
        $look_device = $target ? (int) $target["device_id"] : device_at_ip($c["remote_ip"]);
        $look_port = $c["remote_port"];
    }
    if ($look_device) {
        $service = service_at($look_device, $look_port, $c["protocol"]);
        if ($service) {
            $links["svc_device_id"] = $look_device;
            $links["svc_port"] = $look_port;
            $links["svc_protocol"] = $c["protocol"];
            $links["notes"][] = "Matched the service " . $service["service_name"] . " on " . $service["name"] . ".";
        }
    }
    if ($c["direction"] != "outbound" && $links["svc_device_id"] === null) {
        $links["notes"][] = "No registered service on that port, so the service link was left empty.";
    }

    // who owns the remote address (the BELONGS TO relationship)
    if ($c["direction"] != "internal") {
        if (($c["org_id"] ?? "") !== "") {
            $links["org_id"] = (int) $c["org_id"];
        } elseif (($c["org"] ?? "") !== "" && ($named = org_by_name($c["org"]))) {
            $links["org_id"] = (int) $named["org_id"];
        } elseif ($known = org_for_ip($c["remote_ip"])) {
            $links["org_id"] = (int) $known["org_id"];
            $links["notes"][] = "Earlier connections say " . $c["remote_ip"] . " belongs to " . $known["org_name"] . ".";
        } else {
            $links["notes"][] = "No organization known for " . $c["remote_ip"] . ", so that link was left empty.";
        }
    }
    return $links;
}

// Insert one connection. started_at and ended_at are UTC "YYYY-MM-DD HH:MM:SS".
// $reported_by is a capture_point_id, or null for a row typed in by hand.
// Returns the new connection_id.
function insert_connection($c, $links, $source, $reported_by = null)
{
    // Adds one row to the connection table with its foreign keys already filled in.
    run(
        "INSERT INTO connection
            (mac_address, org_id, svc_device_id, svc_port, svc_protocol,
             local_ip, local_port, remote_ip, remote_port, protocol,
             started_at, ended_at, bytes_sent, bytes_received,
             direction, access_path, source, reported_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        // bind_param types, one letter per ? above in order: s = string, i = integer.
        // A PHP null is sent as SQL NULL, which is how the optional links are left empty.
        "siiissisisssiisssi",
        [$c["mac"], $links["org_id"], $links["svc_device_id"], $links["svc_port"], $links["svc_protocol"],
         $c["local_ip"], $c["local_port"], $c["remote_ip"], $c["remote_port"], $c["protocol"],
         $c["started_at"], $c["ended_at"], $c["bytes_sent"], $c["bytes_received"],
         $c["direction"], $c["access_path"], $source, $reported_by]
    );
    return db()->insert_id;
}
