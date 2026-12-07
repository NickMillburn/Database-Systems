<?php
/*
 * capture.php  (the Capture points page, stretch goal A)
 *
 * WHAT THIS FILE DOES
 * Read-only. Three parts:
 *   1. Health: one box and one table row per capture point, from the
 *      capture_point_health view (last report time, rows per hour).
 *   2. Rows per hour for the last 24 hours, one column per capture point, so an
 *      hour where one machine went quiet stands out.
 *   3. One device's connections with a "seen by" column.
 *
 * HOW "SEEN BY" IS BUILT
 * connection has two foreign keys to capture_point: reported_by and
 * confirmed_by. The query joins capture_point twice, once for each, and
 * CONCAT_WS glues the hostnames that are there. Both NULL means the row is
 * from before the agents existed, or was typed in by hand.
 */

require_once __DIR__ . "/db.php";

// ---- Section 1: health, from the view ----
$mark = sql_mark();
// Reads one row per capture point from the health view and labels it reporting, stale or never reported.
$health = rows(
    "SELECT hostname AS capture_point,
            CASE WHEN last_report_at IS NULL THEN 'never reported'
                 WHEN minutes_since_report >= ? THEN 'stale'
                 ELSE 'reporting' END AS status,
            " . local_time("last_report_at") . " AS last_report_local,
            minutes_since_report, rows_last_hour, rows_last_24h, rows_per_hour,
            reported_first, confirmed_second
     FROM capture_point_health
     ORDER BY hostname",
    "i",
    [STALE_MINUTES]
);

$health_sql = sql_since($mark);

// ---- Section 2: rows per hour, one column per capture point ----
// The column list depends on which capture points exist, so it is built in a loop.
// The ids are integers from the database. The hostnames only become column
// headings, and anything outside letters, digits, dot and dash is stripped first.
$columns = "";
// The query in the loop header lists the capture points by hostname.
foreach (rows("SELECT capture_point_id, hostname FROM capture_point ORDER BY hostname") as $cp) {
    $id = (int) $cp["capture_point_id"];
    $heading = preg_replace('/[^A-Za-z0-9.-]/', '', $cp["hostname"]);
    $columns .= ",\n       SUM(c.reported_by = $id OR c.confirmed_by = $id) AS `$heading`";
}
$mark = sql_mark();
$hour = "DATE_FORMAT(" . local_time("c.started_at") . ", '%a %H:00')";
// Counts, for each hour of the last 24, how many connections each capture point saw and how many both saw.
$hourly = rows(
    "SELECT $hour AS hour_local$columns,
       SUM(c.confirmed_by IS NOT NULL) AS seen_by_both
FROM connection c
WHERE c.reported_by IS NOT NULL
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
GROUP BY hour_local
ORDER BY MIN(c.started_at) DESC"
);

$hourly_sql = sql_since($mark);

// ---- Section 3: one device's connections with the seen-by column ----
$devices = [];
// Lists the devices by name for the Device dropdown.
foreach (rows("SELECT device_id, name FROM device ORDER BY name") as $d) {
    $devices[$d["device_id"]] = $d["name"];
}
$device_id = (int) ($_GET["device_id"] ?? array_key_first($devices));
if (!isset($devices[$device_id])) {
    $device_id = (int) array_key_first($devices);
}
$days = max(1, min(365, (int) ($_GET["days"] ?? 1)));

// Lists one device's newest 200 connections, with which capture points saw each one and both pairs of byte counts.
$sql = "SELECT c.connection_id AS id, " . local_time("c.started_at") . " AS started_local,
       i.if_type AS interface, c.direction, c.access_path,
       CONCAT(c.remote_ip, ':', c.remote_port) AS remote_end, c.protocol,
       o.org_name AS organization,
       COALESCE(CONCAT_WS(' + ', r.hostname, f.hostname), 'not captured') AS seen_by,
       c.bytes_sent, c.bytes_received,
       c.confirmed_bytes_sent AS second_bytes_sent, c.confirmed_bytes_received AS second_bytes_received
FROM connection c
JOIN interface i ON i.mac_address = c.mac_address
LEFT JOIN organization o ON o.org_id = c.org_id
LEFT JOIN capture_point r ON r.capture_point_id = c.reported_by
LEFT JOIN capture_point f ON f.capture_point_id = c.confirmed_by
WHERE i.device_id = ?
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY
ORDER BY c.started_at DESC
LIMIT 200";
$mark = sql_mark();
$connections = rows($sql, "ii", [$device_id, $days]);

// Counts that device's connections for each combination of capture points that saw them.
$seen_summary = rows(
    "SELECT COALESCE(CONCAT_WS(' + ', r.hostname, f.hostname), 'not captured') AS seen_by,
            COUNT(*) AS connections
     FROM connection c
     JOIN interface i ON i.mac_address = c.mac_address
     LEFT JOIN capture_point r ON r.capture_point_id = c.reported_by
     LEFT JOIN capture_point f ON f.capture_point_id = c.confirmed_by
     WHERE i.device_id = ?
       AND c.started_at >= UTC_TIMESTAMP() - INTERVAL ? DAY
     GROUP BY seen_by
     ORDER BY connections DESC",
    "ii",
    [$device_id, $days]
);

$device_sql = sql_since($mark);

// ---- Section 4: output ----
$live = isset($_GET["live"]);
page_header(
    "Capture points",
    $live ? 5 : 0,
    "This is the health page from my A stretch goal. The summary reads from the "
    . "capture_point_health view. The connection list joins capture_point twice to build the "
    . "seen by column, so I can tell which machine reported each connection."
);
?>
<div class="cards">
<?php foreach ($health as $row): ?>
    <div class="card <?php echo $row["status"] == "reporting" ? "good" : "bad"; ?>">
        <b><?php echo h($row["capture_point"]); ?></b>
        <span><?php echo h($row["status"]); ?><?php
            if ($row["minutes_since_report"] !== null) {
                echo ", last report " . (int) $row["minutes_since_report"] . " min ago";
            } ?></span>
    </div>
<?php endforeach; ?>
</div>
<p class="hint">
    A capture point is stale when it has not reported for <?php echo STALE_MINUTES; ?> minutes. An agent reports
    every few seconds even when it saw nothing.
<?php if ($live): ?>
    Reloading every 5 seconds. <a href="capture.php">Stop</a>
<?php else: ?>
    <a href="capture.php?live=1">Watch live</a>
<?php endif; ?>
</p>

<h2>Health summary (from the capture_point_health view)</h2>
<?php show_table($health); ?>
<?php show_sql($health_sql); ?>

<h2>Rows per hour, last 24 hours</h2>
<p class="hint">How many connections each capture point saw in each hour. A machine that stopped reporting shows 0 while the other keeps counting.</p>
<?php show_table($hourly); ?>
<?php show_sql($hourly_sql); ?>

<h2>Connections by device, with who saw them</h2>
<form class="inline panel" method="get" action="capture.php">
    <label>Device
        <select name="device_id"><?php echo options($devices, $device_id); ?></select>
    </label>
    <label>Look back (days)
        <input type="number" name="days" min="1" max="365" value="<?php echo $days; ?>">
    </label>
    <button type="submit">Show</button>
</form>
<?php show_table($seen_summary); ?>
<p class="hint">
    Newest <?php echo count($connections); ?> connections. The first pair of byte counts is from the capture point
    named first under seen by. The second pair is from the one named second.
    <a href="compare.php?days=<?php echo $days; ?>">Compare the two views</a>
</p>
<?php show_table($connections); ?>
<?php show_sql($device_sql); ?>
<?php
page_footer();
