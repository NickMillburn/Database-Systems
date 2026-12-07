# Network Observation Database

Database Systems course project. A MySQL database of the connections on a home
network, a PHP web interface to query it and add to it, and capture agents that
report connections from two points on the network. Runs on a LAMP server (the
Jetson Orin Nano).

The stretch goals (two capture points, merging what both saw, and a report on
where they disagree) are built in. See [Stretch goals](#stretch-goals).

All of the data is simulated. The two capture points are two simulated agents
running on the Jetson. The agent can also read real connections on a real
machine, but that mode has not been run on the real machines yet.

## What is in this folder

| Path | What it is |
|------|------------|
| `sql/schema.sql` | Creates the `netobs` database and its five base tables |
| `sql/stretch.sql` | Stretch goals: the `capture_point` table, four new `connection` columns, the health view |
| `sql/seed.sql` | The devices, interfaces, services and organizations |
| `sql/queries.sql` | The eight proposal questions and the stretch goal queries as plain SQL, for phpMyAdmin |
| `web/` | The PHP pages (front end) and `ingest.php`, where the agents send data |
| `agent/capture_agent.py` | The capture agent. Real mode reads conntrack. `--simulate` fakes a capture point |
| `simulator/netsim.py` | The traffic model the simulated agents use (who talks to whom, how often) |
| `deploy/install.sh` | One-command setup for the laptop or the Jetson |
| `deploy/netobs-agent@.service` | systemd unit that runs one simulated agent per capture point on boot |
| `deploy/run_dev.sh` | Runs the pages and both agents without Apache or systemd |
| `deploy/uninstall.sh` | Removes the services and web pages again |

## Setup

Same command on the laptop and on the Jetson (both Ubuntu):

```
sudo bash deploy/install.sh
```

It does the following, skipping anything already in place:

1. Installs missing packages: Apache, PHP, the PHP MySQL driver, PyMySQL, and
   MariaDB **only if no database server is installed yet**.
2. Creates the `netobs` database and the `jetson` / `orin` login the class uses.
3. Loads `schema.sql` and `seed.sql` if the tables do not exist yet.
4. Loads `stretch.sql` if the capture point columns do not exist yet. This is
   also what upgrades a database installed before the stretch goals. Its
   existing connections are kept and show as "not captured".
5. Copies `web/` to `/var/www/html/netobs/`.
6. Installs phpMyAdmin if it is missing.
7. Removes the old `netobs-sim` service if it is there, then installs and
   starts `netobs-agent@pve` and `netobs-agent@pihome-node-01`. On a new
   database they fill in 30 days of connections in about a minute.

Then open:

- `http://<address>/netobs/` for the project pages
- `http://<address>/phpmyadmin/` and log in as `jetson` / `orin`

Other ways to run it:

```
sudo bash deploy/install.sh --reset    # wipe the tables and start over (30 days from both capture points)
sudo bash deploy/install.sh --dev      # database only, no Apache / phpMyAdmin / service
bash deploy/run_dev.sh                 # after --dev: pages on http://localhost:8080/
bash deploy/run_dev.sh 20              # same, with 20x traffic
```

To move it to the Jetson: push, `git clone` (or `git pull`) on the Jetson, and run
the install command there. After pulling a change, run it again. It recopies the
pages and restarts the agents without touching the data.

## The capture agent services

```
systemctl status 'netobs-agent@*'                  # are they running
journalctl -u 'netobs-agent@*' -f                  # watch what they send
sudo systemctl stop netobs-agent@pihome-node-01    # one capture point goes quiet
sudo systemctl start netobs-agent@pihome-node-01   # it comes back
```

They start on boot. Every time an agent starts it first fills in the time since
its last report, so if the Jetson was off for three days the three days get
filled in and "this week" reports still have data.

Normal speed is about one connection a minute (more in the evening). For a
demo where rows should visibly pour in, run both agents by hand at 20x:

```
sudo systemctl stop 'netobs-agent@*'
for cp in pve pihome-node-01; do
    python3 /opt/netobs/capture_agent.py --simulate --hostname $cp --speed 20 &
done
# watch, then:
kill %1 %2
sudo systemctl start netobs-agent@pve netobs-agent@pihome-node-01
```

Both must get the same `--speed` and start together. New rows arrive once a
minute, because the simulation works in whole minutes. The dashboard's
"Watch live" link reloads every 5 seconds to show them arriving.

## Schema

Same five tables as the UML and schema deliverable. The only changes are the
PostgreSQL types, because LAMP means MySQL:

| Deliverable (PostgreSQL) | Here (MySQL) | Why |
|---|---|---|
| `MACADDR` | `CHAR(17)` | MySQL has no MAC type; `aa:bb:cc:dd:ee:ff` is 17 characters |
| `INET` | `VARCHAR(45)` | No IP type; 45 fits the longest IPv6 text |
| `TIMESTAMPTZ` | `DATETIME` | Stored in UTC, shifted to local time when displayed |
| `VARCHAR` direction / access_path | `ENUM` | The database rejects values outside the list |

```
device(device_id, name, device_type, owner, registered_on)
interface(mac_address, device_id -> device, if_type)
service(device_id -> device, port, protocol, service_name)
organization(org_id, org_name, country, asn)
connection(connection_id, mac_address -> interface, org_id -> organization (nullable),
           (svc_device_id, svc_port, svc_protocol) -> service (nullable),
           local_ip, local_port, remote_ip, remote_port, protocol,
           started_at, ended_at, bytes_sent, bytes_received,
           direction, access_path, source)
```

How each relationship from the ER diagram became a foreign key:

- **HAS** (device 1:N interface): `interface.device_id`
- **RUNS** (device 1:N service, identifying): `service.device_id`, which is also
  part of the service's primary key because service is a weak entity
- **CONNECTS** (interface 1:N connection, total): `connection.mac_address`, NOT NULL
- **BELONGS TO** (organization 1:N connection, partial): `connection.org_id`, nullable
- **TARGETS** (service 1:N connection, partial): the three `svc_` columns, nullable.
  Three columns because the service key is three columns.

`local_*` is always my interface's end and `remote_*` is the other end. An
internal connection is stored once, from the interface that started it.

## Stretch goals

### What was promised and where it is

| Stretch goal | Where |
|---|---|
| **B.** Capture agent in Python on two machines | `agent/capture_agent.py`, one process per capture point |
| **B.** Same code path as the web form | Agents POST to `web/ingest.php`. It and `add_connection.php` both store rows through `web/connection_lib.php` |
| **B.** Each row tagged with who reported it | `connection.reported_by` -> `capture_point` |
| **B.** Merge when both saw it, keep both byte counts | `ingest.php` sets `confirmed_by`, `confirmed_bytes_sent`, `confirmed_bytes_received` on the first reporter's row |
| **B.** `capture_point(id, hostname, last_report_at)` | `sql/stretch.sql` |
| **B.** Reads live connections from the OS on a schedule | Real mode: `conntrack -L` and `ip neigh` every 10 seconds. Written and tested on sample output only, see below |
| **A.** Comparison report | `web/compare.php`: one-sided, byte counts apart by more than a margin, start times apart, inbound on unregistered ports |
| **A.** Queries that join connection against itself | The one-sided and start-time views. Also `sql/queries.sql` 9 and 10 |
| **A.** Per-capture-point summary view | `capture_point_health` in `sql/stretch.sql` |
| **A.** Page with seen-by column and health summary | `web/capture.php` |

### What stretch.sql adds

```
capture_point(capture_point_id, hostname, last_report_at)
connection(... , reported_by -> capture_point (nullable),
                 confirmed_by -> capture_point (nullable),
                 confirmed_bytes_sent, confirmed_bytes_received)
capture_point_health   (view)
```

| reported_by | confirmed_by | Meaning |
|---|---|---|
| NULL | NULL | Not from a capture point: typed in by hand, or from before the agents |
| set | NULL | One capture point saw it |
| set | set | Both saw it. `bytes_*` is the first one's count, `confirmed_bytes_*` the second's |

### How a report becomes a row

1. The agent POSTs a batch of connections as JSON to `ingest.php` with the
   token from `config.php`. The agents have no database login.
2. `ingest.php` takes a lock so two batches cannot interleave, and starts a transaction.
3. For each connection it looks for a row another capture point already
   reported with the same interface, addresses, ports and protocol, and a
   start time within `MERGE_WINDOW` (2 seconds).
   - Found and not confirmed yet: **UPDATE** it with this side's byte counts.
   - Found and this capture point is already on it: skip. Resending a batch is harmless.
   - Not found: look up the service and organization (same functions as the
     form) and **INSERT** with `reported_by` set.
4. It sets the capture point's `last_report_at` and commits. An empty batch
   still does this, so `last_report_at` works as a heartbeat.

### How the simulation works

`capture_agent.py --simulate --hostname pve` pretends to be a capture point.
Two of them run on the Jetson, one per capture point, as separate processes
that share nothing.

- **Same traffic.** For every minute, each agent seeds Python's random
  generator with that minute's number and runs the traffic model in
  `netsim.py`. Same seed, same connections, so both "see" the same network.
- **Different views.** Each then applies its own flaws, seeded with its
  hostname: it misses a few percent of connections, its byte counts are off by
  up to 1% (and by 15 to 50% on a few), and occasionally its clock is 10 to 40
  seconds out. The Pi is set to be worse than the Proxmox server. The numbers
  are in `PROFILES` at the top of the agent.
- **Same road in.** The rows go through HTTP and `ingest.php` exactly as real
  ones would. They are stored with `source = capture-sim` instead of `capture`.

Those flaws are what the comparison report finds: a missed connection is
one-sided, a bad byte count is over the margin, and a clock that is out lands
outside the merge window.

### Demo: a capture point stops reporting

1. Open Capture points and click "Watch live".
2. `sudo systemctl stop netobs-agent@pihome-node-01`
3. Its "last report" starts counting up, and it turns stale after 10 minutes.
   Rows per hour shows it at 0 for the current hour while pve keeps counting.
   On Comparison, "seen by one only" climbs.
4. `sudo systemctl start netobs-agent@pihome-node-01`. It reports the time it
   missed and those rows merge into pve's. To keep the hole in the data
   instead, start it by hand with `--skip-gap`.

### Running the agent on the real machines

Not done yet. What it needs:

1. Register the machine's hostname under "Register a capture point" on the
   Manage page (pve and pihome-node-01 already are).
2. Copy `agent/capture_agent.py` to the machine. Real mode needs only Python 3.
3. `sudo apt install conntrack` and `sudo sysctl net.netfilter.nf_conntrack_acct=1`
   (without the second one every byte count is 0).
4. `sudo python3 capture_agent.py --server http://<jetson address>/netobs`
5. On the Jetson, stop that capture point's simulated agent first:
   `sudo systemctl disable --now netobs-agent@pve`

Limits of real mode as written:

- A machine only reports connections that pass through it. The Proxmox
  server sees its own traffic and its guests'. A Pi sees its own, unless it is
  also the router or DNS server.
- It only reports connections where one end is a registered interface, and it
  finds the interface by MAC address from the neighbour table.
- Tailscale interfaces have no real MAC address, so their connections are skipped.
- It cannot tell a Cloudflare Tunnel connection from any other, so inbound
  connections come out as `port_forward` or `tailscale`.
- The clocks on the two machines need to agree to within 2 seconds (NTP) or
  nothing merges. The start-time view on the Comparison page shows when they do not.

## Web pages

All pages use `mysqli` with prepared statements, the same way as the DMV pages
from class. User input only ever reaches SQL through `bind_param`.

Every page has a collapsed "Show the SQL this ran" box under each result. On
Log a connection and Manage it appears after a form is submitted and lists the
statements that submit ran. `rows()` and `run()` in `db.php` record each
statement, so the box shows exactly what was sent to the database, with `?`
where a value was bound.

| File | What it does |
|------|--------------|
| `config.php` | Database login, the local time offset, and the capture settings (token, merge window) |
| `db.php` | Opens the connection. `rows()` runs a SELECT, `run()` runs an INSERT/UPDATE, `show_table()` prints results as HTML, `page_header()` prints the nav |
| `connection_lib.php` | Checks a connection, looks up its service and organization, inserts it. Used by the form and by the agents |
| `index.php` | Dashboard: row counts, last 24 hours, newest connections |
| `reports.php` | **Query interface.** The eight questions |
| `connections.php` | The connection log with filters. Reports link here to drill down |
| `add_connection.php` | **Add interface.** Log one connection by hand |
| `manage.php` | **Add / modify interface.** Devices, interfaces, services, organizations, capture points |
| `ingest.php` | **Stretch B.** Not a page. Receives the agents' batches and merges them |
| `capture.php` | **Stretch A.** Capture point health, rows per hour, each device's connections with seen-by |
| `compare.php` | **Stretch A.** Where the two capture points disagree |

### Query interface (reports.php)

Each question is one query. All of them join at least two tables. The page has
a "Show the SQL this ran" box under every result.

| # | Tables joined | Technique worth pointing out |
|---|---|---|
| 1 | connection, interface, device | GROUP BY + COUNT / SUM |
| 2 | connection, interface | Filter on a device, group by access path |
| 3 | connection, organization, interface | COUNT(DISTINCT), LIMIT 10 |
| 4 | connection, service, device | Join on the three-column service key |
| 5 | connection, interface, device | Subqueries: count per hour, max per device, join them |
| 6 | connection, interface, device, organization | NOT EXISTS for "never before" |
| 7 | connection, interface, device, organization | NULL foreign key + LEFT JOIN |
| 8 | connection, interface | IP history rebuilt from the log with MIN / MAX |

### Add and modify (the non-trivial transactions)

**Log a connection** (`add_connection.php`). The form asks for what a log line
would contain. Before inserting, the page:

1. Looks up the chosen MAC in `interface` and `device` to find the device.
2. If no local IP was typed, reads the interface's latest one from `connection`.
3. Looks in `service` for a match on device + port + protocol. For inbound
   that is this device and the local port. For internal it first finds which
   device last used the remote IP, then checks that device's services.
4. Looks in `connection` and `organization` for who already owns the remote IP.
5. Inserts into `connection` with those links filled in.

So one insert reads from all five tables. It also refuses combinations that make no
sense (an outbound connection over `lan`, for example).

**Register a service** (`manage.php`). One transaction that does an INSERT and
an UPDATE: it adds the service, then links every earlier inbound connection
that hit that device and port (they had no service to point at before). Good
demo: open report 7, note a port such as 23 on optiplex, register it as a
service, and those rows are gone from report 7.

**Register a device** (`manage.php`). One transaction that inserts the device
and its first interface. If the MAC is already taken, the rollback removes the
device row too.

**Label an outside IP** (`manage.php`). An UPDATE that sets the organization on
every connection to that address.

## How the traffic model works

`netsim.py` has a list of traffic patterns (`OUTBOUND`, `INTERNAL`, `INBOUND`),
for example "nick-phone browses the web about 10 times an hour at its evening
peak, mostly to Google and Meta". Each pattern has an hourly activity
profile, a style (which sets ports, byte sizes and duration), and a rate.

`generate(t0, t1)` walks a time range. For each pattern it draws how many
connections happened from a Poisson distribution (the usual model for "events
at an average rate") and builds a row for each. The simulated agents call it
one minute at a time, for history and for live rows alike.

Details that make the reports have something to show:

- **DHCP**: client devices change LAN address every few days (report 8).
- **Port scans**: inbound hits on ports with no registered service (report 7).
- **New organizations**: about 1 in 500 outbound connections goes somewhere
  the device does not normally go (report 6).
- **Unknown device**: one device of type `unknown` that makes about two connections a day.
- **Tailscale and Cloudflare Tunnel**: inbound Jellyfin traffic split across
  both, so report 2 has two paths to compare.

A device added on the Manage page gets no simulated traffic unless a pattern
is added for it.

`source` is `capture-sim` for rows from a simulated agent, `capture` for rows
from a real one, and `manual` for rows entered on the web page. `generator`
and `simulator` are rows from before the stretch goals, when `netsim.py` wrote
to the table directly. It can still do that (`netsim.py seed` / `run`), but
the install no longer uses it, because running it next to the agents would
double the traffic.

## Walkthrough order for the TA

1. `sql/schema.sql`: tables, keys, how each ER relationship became a foreign key.
2. phpMyAdmin: show the tables are populated. Paste a query from `sql/queries.sql` into the SQL tab.
3. `web/db.php`, then `web/reports.php`: run report 6 or 7 and open "Show the SQL".
4. `web/add_connection.php`: log the example connection from the hint on the page and show the links it filled in.
5. `web/manage.php`: register a service and show report 7 change.
6. `journalctl -u 'netobs-agent@*' -f` next to the dashboard's "Watch live".
7. Stretch B: `sql/stretch.sql`, then `web/ingest.php` (the merge), then `agent/capture_agent.py`.
8. Stretch A: Capture points page, then Comparison. Open "Show the SQL" on the one-sided view for the self-join.

## What was and was not tested

The base project was tested in a clean Ubuntu 24.04 container, against both
MariaDB 10.11 and MySQL 8.0, with PHP 8.3 and Python 3.13 (schema, seed, all
eight queries, every page and form, the install script, Apache, phpMyAdmin).

The stretch goals were tested on the laptop against a separate MariaDB 10.11
with PHP 8.3 and Python 3.12:

- `stretch.sql` on a new database, on a reset one, and on one that already
  held 30 days of generated connections.
- Both simulated agents filling in 30 days at the same time through
  `ingest.php`: about 29,000 connections, 88% merged, the rest one-sided or
  with start times apart. Sending the same data again adds nothing.
- `ingest.php` with a wrong token, an unknown capture point, bad JSON, bad
  rows inside a good batch, and a third capture point reporting a merged row.
- Every page, old and new, and the forms on Log a connection and Manage.
- `deploy/run_dev.sh` at 20x (history at normal speed, live rows at 20x).
- The conntrack, `ip neigh` and `ip addr` parsers, on sample text.

Not tested:

- **Real mode against a real conntrack table.** No machine has it set up. The
  parsing was checked on sample lines only.
- `deploy/install.sh` since the stretch changes, and the `netobs-agent@`
  services under systemd. The unit file passes `systemd-analyze verify`, and
  the command it runs was tested by hand.
- `stretch.sql` on MySQL 8.0. It avoids MariaDB-only syntax, but only MariaDB was run.
- Anything on ARM / JetPack. The code avoids anything newer than PHP 7.4 and
  Python 3.6 syntax so the older versions JetPack ships should run it, but
  that is by design, not by test.

## Not built (was in the proposal)

- CSV upload of connection records.
- Editing or deleting existing rows from the web pages (phpMyAdmin can do it).
