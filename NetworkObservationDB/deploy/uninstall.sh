#!/usr/bin/env bash
# uninstall.sh
#
# WHAT THIS FILE DOES
# Removes what install.sh added for this project. Leaves Apache, PHP, the
# database server and phpMyAdmin installed.
#
#   sudo bash deploy/uninstall.sh             remove the services and the web pages
#   sudo bash deploy/uninstall.sh --drop-db   also delete the netobs database
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run this with sudo."
    exit 1
fi

# stop the capture agents, stop them starting on boot, and remove the unit file
# (netobs-sim is the service older installs of this project had instead)
systemctl disable --now netobs-agent@pve.service netobs-agent@pihome-node-01.service netobs-sim.service 2>/dev/null || true
rm -f /etc/systemd/system/netobs-agent@.service /etc/systemd/system/netobs-sim.service
systemctl daemon-reload
# remove the installed copies of the agent and the web pages
rm -rf /opt/netobs /var/www/html/netobs
echo "Removed the capture agent services and the web pages."

# optional: delete the database and all its data
if [[ "${1:-}" == "--drop-db" ]]; then
    # Deletes the whole netobs database: every table, the view and all the data.
    mysql -e "DROP DATABASE IF EXISTS netobs;"
    echo "Dropped the netobs database (the jetson login was left in place)."
fi
