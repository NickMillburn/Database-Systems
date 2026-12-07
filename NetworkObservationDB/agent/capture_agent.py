#!/usr/bin/env python3
# capture_agent.py - reports the connections one machine sees to the database.
#
# One copy runs on each capture point (the Proxmox server and the Raspberry Pi).
# On a schedule it collects connections and sends them to web/ingest.php over
# HTTP. It has no database login. ingest.php tags each row with this machine's
# capture point and merges it with the other machine's row when both saw it.
#
#   capture_agent.py --server http://jetson/netobs
#       Real mode. Reads the kernel's connection tracking table with
#       `conntrack -L` and the neighbour table with `ip neigh`. Needs root,
#       the conntrack package, and `sysctl net.netfilter.nf_conntrack_acct=1`
#       for byte counts. Uses only the standard library, so this one file can be
#       copied to the machine on its own.
#
#   capture_agent.py --simulate --hostname pve --server http://localhost/netobs
#       Simulated mode, for when the real machines are not set up to send data.
#       Pretends to be the named capture point. Run it once per capture point,
#       all on the same box. Needs simulator/netsim.py next to it or in ../simulator.
#
# How two separate simulated agents manage to see the same connections:
# each rebuilds the same "true" traffic for every minute by seeding the random
# generator with that minute's number before running netsim's traffic model.
# Then each applies its own imperfections (a missed connection, a slightly
# different byte count, a clock that is off), seeded with its hostname. Nothing
# is shared between the processes, exactly as with two real machines.

import argparse
import ipaddress
import json
import os
import random
import re
import signal
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone

DEFAULT_SERVER = os.environ.get("NETOBS_SERVER", "http://localhost/netobs")
DEFAULT_TOKEN = os.environ.get("NETOBS_TOKEN", "netobs-capture")   # matches INGEST_TOKEN in web/config.php
BATCH = 500                 # connections per POST
MAX_PENDING = 50000         # unsent connections kept while the server is unreachable
TIME_FORMAT = "%Y-%m-%d %H:%M:%S"
TAILNET = ipaddress.ip_network("100.64.0.0/10")   # Tailscale hands out addresses from this range

# simulated mode
SLICE = 60                  # seconds of traffic generated per random seed
HISTORY_DAYS = 30           # how far back a capture point that has never reported fills in
# How imperfect each simulated capture point is. miss = share of connections it
# never sees, bytes_off = share where its byte counts come out clearly lower,
# clock_off = share where its clock was 10 to 40 seconds out.
PROFILES = {
    "pve": {"miss": 0.03, "bytes_off": 0.02, "clock_off": 0.005},
    "pihome-node-01": {"miss": 0.06, "bytes_off": 0.04, "clock_off": 0.015},
}
DEFAULT_PROFILE = {"miss": 0.05, "bytes_off": 0.03, "clock_off": 0.01}


# Print a line straight away. Under systemd these lines end up in the journal.
def log(msg):
    print(msg, flush=True)


# The current time in UTC, with no timezone attached and no fractions of a second,
# which is how the database stores times.
def utcnow():
    return datetime.now(timezone.utc).replace(tzinfo=None, microsecond=0)


# ==========================================================================
# Talking to ingest.php
# ==========================================================================
# Everything the agent says to ingest.php goes through this class. The agent never
# opens a database connection of its own.
class Server:
    def __init__(self, base_url, token, hostname, simulated):
        self.url = base_url.rstrip("/") + "/ingest.php"
        self.token = token
        self.hostname = hostname
        self.simulated = simulated

    # One HTTP request. No body means GET, a body means POST with that body as JSON.
    # The token header is what ingest.php checks before it accepts anything.
    # Returns the JSON reply as a dict, or raises OSError with the reason.
    def _call(self, url, body=None):
        data = json.dumps(body).encode() if body is not None else None
        request = urllib.request.Request(url, data=data, headers={
            "X-Netobs-Token": self.token, "Content-Type": "application/json"})
        try:
            with urllib.request.urlopen(request, timeout=60) as response:
                return json.loads(response.read().decode())
        except urllib.error.HTTPError as err:
            # ingest.php explains refusals in a JSON body; pass that on instead of a bare status code
            try:
                reason = json.loads(err.read().decode()).get("error", "")
            except ValueError:
                reason = ""
            raise OSError("server answered %d %s" % (err.code, reason))
        except ValueError:
            raise OSError("server did not answer with JSON (is %s the right address?)" % url)

    # GET: ask ingest.php when this capture point last reported and which interfaces are registered.
    def hello(self):
        return self._call(self.url + "?hostname=" + urllib.parse.quote(self.hostname))

    # POST: send one batch of connections. The reply says how many were inserted, merged,
    # already known or rejected.
    def send(self, connections):
        return self._call(self.url, {"hostname": self.hostname, "simulated": self.simulated,
                                     "connections": connections})


# ==========================================================================
# Real collector: the kernel's connection tracking table
# ==========================================================================
# Run a system command and return what it printed. Raises CalledProcessError if it fails.
def run_command(args):
    return subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                          universal_newlines=True, check=True).stdout


# Turn the text `conntrack -L -o extended` prints into a list of flows (dicts).
def parse_conntrack(text):
    # One flow per line. src/dst/sport/dport/bytes appear twice: first as the
    # side that opened the connection sent them, then as the replies came back.
    flows = []
    for line in text.splitlines():
        # skip anything that is not TCP or UDP (ICMP for example)
        fields = line.split()
        if len(fields) < 3 or fields[2] not in ("tcp", "udp"):
            continue
        # the first time a key shows up it belongs to the opener, the second time to the reply
        pairs = [f.split("=", 1) for f in fields if "=" in f]
        sides = [{}, {}]
        for key, value in pairs:
            if key in ("src", "dst", "sport", "dport", "bytes"):
                side = sides[0] if key not in sides[0] else sides[1]
                side[key] = value
        opener, reply = sides
        if not all(k in opener for k in ("src", "dst", "sport", "dport")):
            continue
        flows.append({
            "protocol": fields[2],
            "src": opener["src"], "sport": int(opener["sport"]),
            "dst": opener["dst"], "dport": int(opener["dport"]),
            "bytes_out": int(opener.get("bytes", 0)), "bytes_back": int(reply.get("bytes", 0)),
        })
    return flows


# Turn the text `ip neigh show` prints into a dict of IP address -> MAC address.
# This is how the agent knows which device an address on the LAN belongs to.
def parse_neighbours(text):
    # `ip neigh` lines look like: 192.168.0.110 dev vmbr0 lladdr a0:36:bc:10:00:02 REACHABLE
    found = {}
    for line in text.splitlines():
        match = re.match(r"(\S+) .*lladdr ([0-9a-f:]{17})", line)
        if match:
            found[match.group(1)] = match.group(2)
    return found


# The same IP address -> MAC address dict, for this machine's own interfaces.
def parse_own_addresses(link_text, addr_text):
    # This machine's own addresses are not in its neighbour table, so pair up
    # `ip -o link` (interface -> MAC) with `ip -o -4 addr` (interface -> address).
    mac_of = {}
    for line in link_text.splitlines():
        match = re.match(r"\d+: ([^:@]+)[:@].*link/ether ([0-9a-f:]{17})", line)
        if match:
            mac_of[match.group(1)] = match.group(2)
    found = {}
    for line in addr_text.splitlines():
        match = re.match(r"\d+: (\S+)\s+inet (\S+?)/", line)
        if match and match.group(1) in mac_of:
            found[match.group(2)] = mac_of[match.group(1)]
    return found


# Decide a flow's direction: internal (both ends are registered interfaces), outbound
# (only the opener is mine) or inbound (only the receiving end is mine).
def classify(flow, mac_of_ip, registered):
    # Turn a flow into a connection row as the database stores it: local_* is the
    # registered interface's end. Returns None when neither end is one of mine.
    src_mac = mac_of_ip.get(flow["src"])
    dst_mac = mac_of_ip.get(flow["dst"])
    src_mine = src_mac in registered
    dst_mine = dst_mac in registered
    if src_mine:
        row = {"mac": src_mac, "local_ip": flow["src"], "local_port": flow["sport"],
               "remote_ip": flow["dst"], "remote_port": flow["dport"],
               "bytes_sent": flow["bytes_out"], "bytes_received": flow["bytes_back"]}
        if dst_mine:
            row.update(direction="internal", access_path="lan", remote_mac=dst_mac)
        else:
            row.update(direction="outbound", access_path="internet")
    elif dst_mine:
        # inbound: local and remote swap, and so do the byte counts, because the row is
        # written from my interface's point of view
        from_tailnet = ipaddress.ip_address(flow["src"]) in TAILNET
        row = {"mac": dst_mac, "local_ip": flow["dst"], "local_port": flow["dport"],
               "remote_ip": flow["src"], "remote_port": flow["sport"],
               "bytes_sent": flow["bytes_back"], "bytes_received": flow["bytes_out"],
               "direction": "inbound", "access_path": "tailscale" if from_tailnet else "port_forward"}
    else:
        return None
    row["protocol"] = flow["protocol"]
    return row


# The real collector. The main loop uses a collector through three methods:
#   configure(hello, now)  take in what ingest.php said
#   collect(now)           return the connections to report this round
#   behind(now)            True when there is more to collect right away
# SimulatedCollector below has the same three, so the main loop does not care which it has.
class ConntrackCollector:
    simulated = False

    def __init__(self):
        self.open = {}          # flows seen on the last poll, keyed by their addresses and ports
        self.registered = set()

    # remember which MAC addresses are registered interfaces
    def configure(self, hello, now):
        self.registered = {i["mac"] for i in hello["interfaces"]}

    # the real collector reports as it goes, so it is never behind
    def behind(self, now):
        return False

    def collect(self, now):
        # A connection is reported once, when it has disappeared from the table:
        # only then are its end time and final byte counts known.
        # step 1: who has which address right now
        mac_of_ip = parse_neighbours(run_command(["ip", "neigh", "show"]))
        mac_of_ip.update(parse_own_addresses(run_command(["ip", "-o", "link", "show"]),
                                             run_command(["ip", "-o", "-4", "addr", "show"])))
        # step 2: read the flows that are open right now. A flow already seen last round
        # keeps the start time it was given then. A new one starts now.
        stamp = now.strftime(TIME_FORMAT)
        seen = {}
        for flow in parse_conntrack(run_command(["conntrack", "-L", "-o", "extended"])):
            row = classify(flow, mac_of_ip, self.registered)
            if row is None:
                continue
            key = (row["mac"], row["local_ip"], row["local_port"], row["remote_ip"], row["remote_port"], row["protocol"])
            row["started_at"] = self.open[key]["started_at"] if key in self.open else stamp
            row["ended_at"] = stamp
            seen[key] = row
        # step 3: anything that was open last round and is gone now has finished. Report those.
        finished = [row for key, row in self.open.items() if key not in seen]
        self.open = seen
        return finished


# ==========================================================================
# Simulated collector
# ==========================================================================
# Import simulator/netsim.py, the traffic model, from next to this file or from ../simulator.
def load_netsim():
    here = os.path.dirname(os.path.abspath(__file__))
    sys.path[:0] = [here, os.path.join(here, "..", "simulator")]
    import netsim
    return netsim


# The simulated collector. It pretends to be one capture point by rebuilding the traffic
# the model says happened, one minute ("slice") at a time, and then spoiling it a little
# the way this particular capture point would.
class SimulatedCollector:
    simulated = True

    # profile is this capture point's miss / bytes_off / clock_off rates from PROFILES above
    def __init__(self, hostname, speed, skip_gap, history_days):
        self.netsim = load_netsim()
        self.hostname = hostname
        self.speed = speed
        self.skip_gap = skip_gap
        self.history_days = history_days
        self.profile = PROFILES.get(hostname, DEFAULT_PROFILE)
        self.world = None
        self.next_slice = None      # number of the first minute not generated yet
        self.live_from = None       # number of the first minute that began after this agent started

    def configure(self, hello, now):
        # netsim's traffic patterns use names. Fill in its lookup tables from what
        # ingest.php sent. Organizations stay names, and ingest.php looks them up.
        netsim = self.netsim
        world = netsim.World.__new__(netsim.World)
        world.mac = {}
        for i in hello["interfaces"]:
            world.mac.setdefault((i["device"], i["if_type"]), i["mac"])
        world.device_id = {i["device"]: i["device"] for i in hello["interfaces"]}
        world.org_id = {name: name for name in netsim.ORG_IPS}
        world.services = set()
        self.world = world
        # everything below is only done once, on the first call: decide which minute to start from
        if self.next_slice is not None:
            return
        # --speed only applies to minutes that begin after the agents started, so
        # filling in history stays at the normal rate
        self.live_from = int((now - netsim.EPOCH).total_seconds()) // SLICE + 1
        # Start 30 days back if this capture point has never reported, otherwise where it
        # left off (resume_from comes from ingest.php).
        oldest = now - timedelta(days=self.history_days)
        start = oldest
        if hello.get("resume_from"):
            resume = now if self.skip_gap else datetime.strptime(hello["resume_from"], TIME_FORMAT)
            # one slice earlier than needed: a repeat is ignored by ingest.php, a gap is not
            start = max(oldest, resume - timedelta(seconds=SLICE))
        self.next_slice = int((start - netsim.EPOCH).total_seconds()) // SLICE
        log("simulating %s from %s UTC" % (self.hostname, netsim.EPOCH + timedelta(seconds=self.next_slice * SLICE)))

    # the number of the newest minute that has completely finished
    def _last_complete_slice(self, now):
        return int((now - self.netsim.EPOCH).total_seconds()) // SLICE - 1

    # True while there are finished minutes this agent has not generated yet
    def behind(self, now):
        return self.next_slice <= self._last_complete_slice(now)

    # Generate every finished minute that has not been generated yet and return the rows.
    def collect(self, now):
        # at most a day of slices per call, so catching up goes out in several batches
        last = min(self._last_complete_slice(now), self.next_slice + 86400 // SLICE - 1)
        rows = []
        while self.next_slice <= last:
            rows += self._one_slice(self.next_slice)
            self.next_slice += 1
        return rows

    # One minute of traffic as this capture point saw it.
    #   1. rebuild the true traffic for that minute (the same on every capture point)
    #   2. drop, shift or shrink some of it according to this capture point's profile
    #   3. return what is left as dicts in the shape ingest.php expects
    def _one_slice(self, number):
        netsim = self.netsim
        t0 = netsim.EPOCH + timedelta(seconds=number * SLICE)
        # the same seed on every capture point gives every capture point the same true traffic
        random.seed("netobs-world-%d" % number)
        speed = self.speed if number >= self.live_from else 1.0
        truth = netsim.generate(self.world, t0, t0 + timedelta(seconds=SLICE), "capture-sim", speed)
        # a separate generator for this capture point's own imperfections
        mine = random.Random("netobs-%s-%d" % (self.hostname, number))
        rows = []
        # t is one true connection: a tuple in the column order of netsim's INSERT_SQL
        for t in truth:
            # missed: this capture point never saw the connection, so it does not report it
            if mine.random() < self.profile["miss"]:
                continue
            # clock: usually within a second, occasionally 10 to 40 seconds out, which is too far to merge
            if mine.random() < self.profile["clock_off"]:
                shift = mine.choice((-1, 1)) * mine.randint(10, 40)
            else:
                shift = mine.choice((-1, 0, 0, 0, 1))
            # bytes: usually within 1 percent, occasionally 15 to 50 percent low
            if mine.random() < self.profile["bytes_off"]:
                factor = mine.uniform(0.5, 0.85)       # dropped packets it did not count
            else:
                factor = mine.uniform(0.99, 1.01)
            row = {
                "mac": t[0], "org": t[1], "local_ip": t[5], "local_port": t[6],
                "remote_ip": t[7], "remote_port": t[8], "protocol": t[9],
                "started_at": (t[10] + timedelta(seconds=shift)).strftime(TIME_FORMAT),
                "ended_at": (t[11] + timedelta(seconds=shift)).strftime(TIME_FORMAT),
                "bytes_sent": int(t[12] * factor), "bytes_received": int(t[13] * factor),
                "direction": t[14], "access_path": t[15],
            }
            if t[14] == "internal":
                row["remote_mac"] = self._mac_at(t[7], t[10])
            rows.append(row)
        return rows

    # Which of my interfaces had this IP address at that time, for internal connections.
    def _mac_at(self, ip, when):
        # a real agent reads the other end's MAC from the neighbour table; here it comes from the model
        for (device, if_type), mac in self.world.mac.items():
            try:
                if self.netsim.device_ip(device, if_type, when) == ip:
                    return mac
            except KeyError:
                pass    # a device added on the Manage page that the model has no address for
        return None


# ==========================================================================
# Main loop
# ==========================================================================
# Read the options, pick the real or the simulated collector, then loop:
# collect, send, sleep, until told to stop.
def main():
    parser = argparse.ArgumentParser(description="Capture agent for the Network Observation Database")
    parser.add_argument("--server", default=DEFAULT_SERVER, help="address of the web pages (default %(default)s)")
    parser.add_argument("--token", default=DEFAULT_TOKEN, help="INGEST_TOKEN from web/config.php")
    parser.add_argument("--hostname", default=socket.gethostname(),
                        help="capture point to report as (default: this machine's hostname)")
    parser.add_argument("--interval", type=int, default=10, help="seconds between collections")
    parser.add_argument("--simulate", action="store_true", help="generate fake traffic instead of reading conntrack")
    parser.add_argument("--speed", type=float, default=1.0,
                        help="simulated: live traffic multiplier. Start every simulated agent together "
                             "and with the same value, or they stop simulating the same traffic.")
    parser.add_argument("--skip-gap", action="store_true",
                        help="simulated: after a restart, do not fill in the time the agent was stopped")
    parser.add_argument("--history-days", type=int, default=HISTORY_DAYS,
                        help="simulated: how far back to fill in at most")
    parser.add_argument("--once", action="store_true", help="catch up, send, and exit")
    args = parser.parse_args()

    if args.simulate:
        collector = SimulatedCollector(args.hostname, args.speed, args.skip_gap, args.history_days)
    else:
        collector = ConntrackCollector()
    server = Server(args.server, args.token, args.hostname, collector.simulated)

    # systemctl stop sends SIGTERM and Ctrl+C sends SIGINT. Either one puts something in
    # this list, and the loop below ends cleanly the next time it checks it.
    stopping = []
    signal.signal(signal.SIGTERM, lambda *_: stopping.append(True))
    signal.signal(signal.SIGINT, lambda *_: stopping.append(True))

    # pending = collected but not sent yet. configured_at = when ingest.php was last asked.
    # failed = whether the last round hit an error.
    pending = []
    configured_at = 0
    failed = False
    log("capture agent for %s -> %s (%s)" % (args.hostname, server.url, "simulated" if args.simulate else "conntrack"))
    while not stopping:
        now = utcnow()
        try:
            # ask again every minute to pick up interfaces added on the Manage page
            if time.time() - configured_at > 60:
                collector.configure(server.hello(), now)
                configured_at = time.time()
            # conntrack has to be read every round to notice connections ending. The
            # simulation can wait, so it does not pile up more while a send is failing.
            if not pending or not collector.simulated:
                pending += collector.collect(now)
            # an empty POST still goes out: it is the heartbeat behind last_report_at
            # send 500 at a time until nothing is waiting
            while True:
                result = server.send(pending[:BATCH])
                if pending:
                    log("sent %d: %d new, %d merged with another capture point, %d already known, %d rejected%s"
                        % (len(pending[:BATCH]), result["inserted"], result["merged"], result["duplicate"],
                           result["rejected_count"],
                           " (first: %s)" % result["rejected"][0]["reason"] if result["rejected"] else ""))
                del pending[:BATCH]
                if not pending:
                    break
            failed = False
        except (OSError, subprocess.CalledProcessError) as err:
            # keep what was collected and try again on the next round
            failed = True
            del pending[:-MAX_PENDING]
            log("problem (%s), %d connections waiting, retrying" % (err, len(pending)))
        # still catching up on history: go straight round again without sleeping
        if not failed and collector.behind(utcnow()) and not stopping:
            continue
        # --once: stop after one catch-up instead of running forever
        if args.once:
            if failed:
                sys.exit(1)
            break
        # sleep in short steps so a stop signal is noticed quickly
        wake = time.time() + max(1, args.interval)
        while time.time() < wake and not stopping:
            time.sleep(0.5)
    log("stopped")


if __name__ == "__main__":
    main()
