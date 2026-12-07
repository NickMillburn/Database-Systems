#!/usr/bin/env bash
# run_dev.sh
#
# WHAT THIS FILE DOES
# Run the project without Apache or systemd: PHP's built-in web server plus the
# two simulated capture agents. Ctrl-C stops all three.
#
#   bash deploy/run_dev.sh         normal traffic rate
#   bash deploy/run_dev.sh 20      20x traffic, easier to watch
#
# Needs the database set up first:  sudo bash deploy/install.sh --dev
# work from the project folder no matter where the script was called from
cd "$(dirname "${BASH_SOURCE[0]}")/.."

# when this script exits (Ctrl-C), stop everything it started
trap 'kill $(jobs -p) 2>/dev/null' EXIT

# serve the web/ folder on port 8080, in the background (&)
php -S localhost:8080 -t web &
sleep 1
echo "Pages at http://localhost:8080/"

# one agent per capture point. Both get the same speed and start together, or
# they would not be simulating the same traffic.
for cp in pve pihome-node-01; do
    python3 -u agent/capture_agent.py --simulate --hostname "$cp" \
        --server http://localhost:8080 --speed "${1:-1}" &
done
wait
