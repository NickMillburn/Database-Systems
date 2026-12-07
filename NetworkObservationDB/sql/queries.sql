-- ============================================================================
-- queries.sql
--
-- WHAT THIS FILE DOES
-- Nothing on its own. It is not used by the web pages or the install. It is a
-- reference copy of the eight report queries and the stretch goal queries
-- (numbers 9 to 13, at the end) so they can be read in one place
-- and pasted into the SQL tab in phpMyAdmin.
-- Run them all with:  mysql -ujetson -porin -t < sql/queries.sql
--
-- Table aliases: c = connection, i = interface, d = device, o = organization,
-- s = service. Almost every query starts with the same chain,
--   connection -> interface -> device
-- because a connection only stores a MAC address, and the device name is two
-- joins away.
-- ============================================================================
--
-- The eight questions from the proposal as plain SQL.
-- These are the same queries the Reports page runs (web/reports.php), with the
-- page's inputs filled in, so they can be pasted into phpMyAdmin's SQL tab.
-- Times are stored in UTC, so "now" is UTC_TIMESTAMP(), not NOW().

-- Makes every statement below apply to the netobs database.
USE netobs;

-- 1. Which device made the most outbound connections this week?
-- Tables: connection, interface, device. GROUP BY device, COUNT the rows, biggest first.
SELECT d.name, COUNT(*) AS connections, SUM(c.bytes_sent) AS bytes_sent
FROM connection c
JOIN interface i ON i.mac_address = c.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE c.direction = 'outbound'
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
GROUP BY d.device_id, d.name
ORDER BY connections DESC;

-- 2. How much data did the media server send outside the house last month,
--    split by Cloudflare Tunnel vs. Tailscale?
-- Tables: connection, interface, device. Inbound rows for one device, grouped by path.
SELECT c.access_path, COUNT(*) AS connections, SUM(c.bytes_sent) AS bytes_sent
FROM connection c
JOIN interface i ON i.mac_address = c.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE d.name = 'jellyfin'
  AND c.direction = 'inbound'
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
GROUP BY c.access_path
ORDER BY bytes_sent DESC;

-- 3. What are the top 10 outside organizations my devices talk to?
-- Tables: connection, organization, interface. COUNT(DISTINCT ...) counts different devices.
SELECT o.org_name, o.country, COUNT(*) AS connections,
       COUNT(DISTINCT i.device_id) AS devices,
       SUM(c.bytes_sent + c.bytes_received) AS total_bytes
FROM connection c
JOIN organization o ON o.org_id = c.org_id
JOIN interface i ON i.mac_address = c.mac_address
WHERE c.direction = 'outbound'
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
GROUP BY o.org_id, o.org_name, o.country
ORDER BY connections DESC
LIMIT 10;

-- 4. Which services were reached from outside the house, and through which path?
-- Tables: connection, service, device. The service join uses all three key columns.
SELECT d.name AS device, s.service_name, s.port, s.protocol, c.access_path,
       COUNT(*) AS connections, MAX(c.started_at) AS last_seen_utc
FROM connection c
JOIN service s ON s.device_id = c.svc_device_id
              AND s.port = c.svc_port
              AND s.protocol = c.svc_protocol
JOIN device d ON d.device_id = s.device_id
WHERE c.direction = 'inbound'
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
GROUP BY d.name, s.service_name, s.port, s.protocol, c.access_path
ORDER BY connections DESC;

-- 5. What time of day is each device most active?
--    Inner query "h" counts connections per device per local hour.
--    Inner query "m" finds each device's biggest count. Joining them keeps the busiest hour.
--    (-06:00 is US Central standard time.)
-- Tables: connection, interface, device, inside two subqueries.
SELECT h.name, h.local_hour, h.connections
FROM (
    SELECT d.device_id, d.name,
           HOUR(CONVERT_TZ(c.started_at, '+00:00', '-06:00')) AS local_hour,
           COUNT(*) AS connections
    FROM connection c
    JOIN interface i ON i.mac_address = c.mac_address
    JOIN device d ON d.device_id = i.device_id
    WHERE c.started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
    GROUP BY d.device_id, d.name, local_hour
) h
JOIN (
    SELECT device_id, MAX(connections) AS busiest
    FROM (
        SELECT i.device_id,
               HOUR(CONVERT_TZ(c.started_at, '+00:00', '-06:00')) AS local_hour,
               COUNT(*) AS connections
        FROM connection c
        JOIN interface i ON i.mac_address = c.mac_address
        WHERE c.started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
        GROUP BY i.device_id, local_hour
    ) per_hour
    GROUP BY device_id
) m ON m.device_id = h.device_id AND m.busiest = h.connections
ORDER BY h.name;

-- 6. Which devices contacted an outside organization this week that they had
--    never contacted before?
--    NOT EXISTS throws out any device + organization pair that also shows up
--    before the week started.
-- Tables: connection, interface, device, organization, plus a subquery.
SELECT d.name AS device, o.org_name, o.country,
       MIN(c.started_at) AS first_contact_utc, COUNT(*) AS connections
FROM connection c
JOIN interface i ON i.mac_address = c.mac_address
JOIN device d ON d.device_id = i.device_id
JOIN organization o ON o.org_id = c.org_id
WHERE c.direction = 'outbound'
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
  AND NOT EXISTS (
        SELECT 1
        FROM connection older
        JOIN interface oi ON oi.mac_address = older.mac_address
        WHERE oi.device_id = i.device_id
          AND older.org_id = c.org_id
          AND older.started_at < UTC_TIMESTAMP() - INTERVAL 7 DAY
  )
GROUP BY d.device_id, d.name, o.org_id, o.org_name, o.country
ORDER BY first_contact_utc DESC;

-- 7. Which inbound connections hit a port that isn't registered as a service?
--    No TARGETS link = the three svc_ columns are NULL.
--    LEFT JOIN because some outside addresses have no organization.
-- Tables: connection, interface, device, organization.
SELECT c.connection_id, c.started_at AS started_utc, d.name AS device,
       c.local_port, c.protocol, c.remote_ip, o.org_name, c.access_path
FROM connection c
JOIN interface i ON i.mac_address = c.mac_address
JOIN device d ON d.device_id = i.device_id
LEFT JOIN organization o ON o.org_id = c.org_id
WHERE c.direction = 'inbound'
  AND c.svc_device_id IS NULL
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
ORDER BY c.started_at DESC;

-- 8. What IP addresses has my laptop had over the past month?
--    There is no IP history table. The history comes out of the connection log.
-- Tables: connection, interface, device.
SELECT i.if_type, i.mac_address, c.local_ip,
       MIN(c.started_at) AS first_seen_utc, MAX(c.started_at) AS last_seen_utc,
       COUNT(*) AS connections
FROM connection c
JOIN interface i ON i.mac_address = c.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE d.name = 'nick-laptop'
  AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
GROUP BY i.if_type, i.mac_address, c.local_ip
ORDER BY first_seen_utc;


-- ============================================================================
-- Stretch goals: comparing the two capture points.
-- These are the queries behind web/compare.php and web/capture.php.
-- New columns (sql/stretch.sql): reported_by is the capture point that sent the
-- row first, confirmed_by is the second one that saw the same connection, and
-- confirmed_bytes_* are that second one's counts. Aliases: a = a connection,
-- b = the same connection as the other capture point reported it, r / f = the
-- capture points behind reported_by / confirmed_by.
-- ============================================================================

-- 9. Which connections did only one capture point see?
--    Self-join: for each unconfirmed row a, look for a row b that the OTHER
--    capture point reported for the same interface, addresses, ports and
--    protocol within two minutes. LEFT JOIN + IS NULL keeps the rows with no such partner.
-- Tables: connection (twice), capture_point, interface, device.
SELECT a.connection_id, a.started_at AS started_utc, d.name AS device, a.direction,
       a.remote_ip, a.remote_port, a.protocol, r.hostname AS seen_only_by
FROM connection a
JOIN capture_point r ON r.capture_point_id = a.reported_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
LEFT JOIN connection b
        ON b.mac_address = a.mac_address
       AND b.local_ip = a.local_ip AND b.local_port = a.local_port
       AND b.remote_ip = a.remote_ip AND b.remote_port = a.remote_port
       AND b.protocol = a.protocol
       AND b.started_at BETWEEN a.started_at - INTERVAL 120 SECOND
                            AND a.started_at + INTERVAL 120 SECOND
       AND b.reported_by <> a.reported_by
WHERE a.confirmed_by IS NULL
  AND b.connection_id IS NULL
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
ORDER BY a.started_at DESC
LIMIT 200;

-- 10. Which connections did both capture points see, but at start times too
--     far apart to be merged into one row?
--     The same self-join as 9, keeping the pairs that DO exist.
--     b.reported_by > a.reported_by lists each pair once instead of twice.
-- Tables: connection (twice), capture_point (twice), interface, device.
SELECT a.connection_id AS id_a, b.connection_id AS id_b, d.name AS device,
       a.remote_ip, a.remote_port,
       r.hostname AS first_point, a.started_at AS first_started_utc,
       f.hostname AS second_point, b.started_at AS second_started_utc,
       TIMESTAMPDIFF(SECOND, a.started_at, b.started_at) AS seconds_apart
FROM connection a
JOIN connection b
        ON b.mac_address = a.mac_address
       AND b.local_ip = a.local_ip AND b.local_port = a.local_port
       AND b.remote_ip = a.remote_ip AND b.remote_port = a.remote_port
       AND b.protocol = a.protocol
       AND b.started_at BETWEEN a.started_at - INTERVAL 120 SECOND
                            AND a.started_at + INTERVAL 120 SECOND
       AND b.reported_by > a.reported_by
JOIN capture_point r ON r.capture_point_id = a.reported_by
JOIN capture_point f ON f.capture_point_id = b.reported_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE a.confirmed_by IS NULL
  AND b.confirmed_by IS NULL
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
ORDER BY a.started_at DESC
LIMIT 200;

-- 11. On which merged connections do the two byte counts differ by more than 10%?
--     A merged row holds both views, so no self-join is needed here.
--     The margin is measured against the bigger of the two counts.
-- Tables: connection, capture_point (twice), interface, device.
SELECT a.connection_id, a.started_at AS started_utc, d.name AS device,
       r.hostname AS first_point, a.bytes_sent, a.bytes_received,
       f.hostname AS second_point, a.confirmed_bytes_sent, a.confirmed_bytes_received
FROM connection a
JOIN capture_point r ON r.capture_point_id = a.reported_by
JOIN capture_point f ON f.capture_point_id = a.confirmed_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
WHERE (ABS(a.bytes_sent - a.confirmed_bytes_sent) * 100 > 10 * GREATEST(a.bytes_sent, a.confirmed_bytes_sent)
    OR ABS(a.bytes_received - a.confirmed_bytes_received) * 100 > 10 * GREATEST(a.bytes_received, a.confirmed_bytes_received))
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
ORDER BY a.started_at DESC
LIMIT 200;

-- 12. Which inbound connections hit an unregistered port, and who saw them?
--     Report 7 again, with the seen-by column. CONCAT_WS skips a NULL, so a
--     row seen by one capture point shows one hostname and a merged row shows two.
-- Tables: connection, capture_point (twice), interface, device, organization.
SELECT a.connection_id, a.started_at AS started_utc, d.name AS device,
       a.local_port, a.protocol, a.remote_ip, o.org_name,
       CONCAT_WS(' + ', r.hostname, f.hostname) AS seen_by
FROM connection a
JOIN capture_point r ON r.capture_point_id = a.reported_by
LEFT JOIN capture_point f ON f.capture_point_id = a.confirmed_by
JOIN interface i ON i.mac_address = a.mac_address
JOIN device d ON d.device_id = i.device_id
LEFT JOIN organization o ON o.org_id = a.org_id
WHERE a.direction = 'inbound'
  AND a.svc_device_id IS NULL
  AND a.started_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
ORDER BY a.started_at DESC
LIMIT 200;

-- 13. Is each capture point still reporting?
--     Reads the capture_point_health view (defined in sql/stretch.sql).
SELECT hostname, last_report_at, minutes_since_report,
       rows_last_hour, rows_last_24h, rows_per_hour
FROM capture_point_health
ORDER BY hostname;
