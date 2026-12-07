<?php
/*
 * config.php
 *
 * WHAT THIS FILE DOES
 * Holds the settings every page needs. There is no logic in here, only constants.
 * db.php includes this file, and every page includes db.php, so these constants
 * are available everywhere.
 *
 * WHY IT IS ITS OWN FILE
 * If the database login ever changes, this is the only PHP file that has to be edited.
 */

// ---- Section 1: database login ----
// define(NAME, value) creates a constant. These four are handed to mysqli in db.php.
// jetson / orin is the same account the class pages use. localhost means the
// database is on the same machine as the web server.
// The simulator has the same defaults (see the top of simulator/netsim.py).
define("DB_HOST", "localhost");
define("DB_USER", "jetson");
define("DB_PASS", "orin");
define("DB_NAME", "netobs");

// ---- Section 2: time zone ----
// Times are stored in UTC. Pages show them shifted by this much (US Central standard time).
define("LOCAL_OFFSET", "-06:00");

// ---- Section 3: capture agents (stretch goals) ----
// The agents send this in the X-Netobs-Token header. ingest.php refuses anything else.
// The agents have the same default (see the top of agent/capture_agent.py).
define("INGEST_TOKEN", "netobs-capture");
// Two capture points saw the same connection if everything matches and their
// start times are at most this many seconds apart. Then the rows are merged.
define("MERGE_WINDOW", 2);
// Further apart than MERGE_WINDOW but within this many seconds is treated as
// "probably the same connection, but the clocks disagree" on the Comparison page.
define("NEAR_WINDOW", 120);
// A capture point that has not reported for this many minutes is shown as stale.
define("STALE_MINUTES", 10);
