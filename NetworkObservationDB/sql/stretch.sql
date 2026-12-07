-- ============================================================================
-- stretch.sql
--
-- WHAT THIS FILE DOES
-- Adds what the stretch goals need on top of schema.sql:
--   1. the capture_point table (the machines that report connections)
--   2. four new columns on connection, so a row can say who reported it and
--      hold a second machine's byte counts
--      and an index for matching the two machines' rows for one connection
--   3. the capture_point_health view the Capture points page reads from
-- Run it once after schema.sql:  mysql < sql/stretch.sql
-- deploy/install.sh runs it whenever connection does not have the new columns
-- yet, which covers both a fresh install and upgrading an existing database.
--
-- HOW A CONNECTION ROW RECORDS TWO VIEWS
--   reported_by     the capture point that reported the connection first
--   bytes_sent / bytes_received            that capture point's counts
--   confirmed_by    the second capture point that saw the same connection
--   confirmed_bytes_sent / _received       the second capture point's counts
-- A row seen by one machine has confirmed_by NULL. A row from before the
-- capture agents existed (or typed in by hand) has reported_by NULL as well.
-- ============================================================================

-- Makes every statement below apply to the netobs database.
USE netobs;

-- ---- Section 1: capture points ----
-- Creates the capture_point table. One row is a machine that reports connections.
-- last_report_at is set by web/ingest.php every time the agent on that machine
-- sends a batch, even an empty one, so it works as a heartbeat.
CREATE TABLE IF NOT EXISTS capture_point (
    capture_point_id INT AUTO_INCREMENT PRIMARY KEY,
    hostname         VARCHAR(60) NOT NULL UNIQUE,
    last_report_at   DATETIME NULL
) ENGINE=InnoDB;

-- Adds the two machines from the proposal: the Proxmox server and a Raspberry Pi.
-- IGNORE skips one that is already there.
INSERT IGNORE INTO capture_point (hostname) VALUES ('pve'), ('pihome-node-01');
-- Clears every capture point's last report time.
-- This file only runs when connection has no capture columns, so no row in it
-- came from a capture point. If capture_point survived a reset of the other
-- tables, forget its old report times so the agents fill the history in again.
UPDATE capture_point SET last_report_at = NULL;

-- ---- Section 2: new columns on connection ----
-- Adds four columns to connection, a foreign key on two of them, and the matching index.
-- All four are nullable, so every existing row and every existing INSERT stays valid.
ALTER TABLE connection
    ADD COLUMN reported_by              INT NULL,
    ADD COLUMN confirmed_by             INT NULL,
    ADD COLUMN confirmed_bytes_sent     BIGINT NULL,
    ADD COLUMN confirmed_bytes_received BIGINT NULL,
    ADD CONSTRAINT fk_conn_reported_by  FOREIGN KEY (reported_by)  REFERENCES capture_point(capture_point_id),
    ADD CONSTRAINT fk_conn_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES capture_point(capture_point_id),
    ADD INDEX idx_conn_match (mac_address, remote_ip, remote_port, local_port, started_at);
-- idx_conn_match is for the self-joins on the Comparison page. They look up
-- "the other capture point's row for this connection" once per unmerged row.
-- Without it the best index was remote_ip alone, about 200 candidate rows per
-- lookup, and the page took several seconds. deploy/install.sh adds the same
-- index to a database that ran this file before the index was in it.

-- ---- Section 3: health view ----
-- Creates the capture_point_health view.
-- One row per capture point: when it last reported and how many connections it
-- saw (as first reporter or as the confirming one) in the last hour and day.
-- LEFT JOIN so a capture point that has reported nothing still gets a row.
CREATE OR REPLACE VIEW capture_point_health AS
SELECT cp.capture_point_id,
       cp.hostname,
       cp.last_report_at,
       TIMESTAMPDIFF(MINUTE, cp.last_report_at, UTC_TIMESTAMP()) AS minutes_since_report,
       COALESCE(SUM(c.started_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR), 0) AS rows_last_hour,
       COUNT(c.connection_id) AS rows_last_24h,
       ROUND(COUNT(c.connection_id) / 24, 1) AS rows_per_hour,
       COALESCE(SUM(c.reported_by = cp.capture_point_id), 0) AS reported_first,
       COALESCE(SUM(c.confirmed_by = cp.capture_point_id), 0) AS confirmed_second
FROM capture_point cp
LEFT JOIN connection c
       ON (c.reported_by = cp.capture_point_id OR c.confirmed_by = cp.capture_point_id)
      AND c.started_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
GROUP BY cp.capture_point_id, cp.hostname, cp.last_report_at;
