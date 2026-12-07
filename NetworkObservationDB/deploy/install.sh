#!/usr/bin/env bash
# install.sh
#
# WHAT THIS FILE DOES
# Sets the project up on an Ubuntu machine: this laptop or the Jetson.
# It is the scripted version of "configure a LAMP server and load the database":
#   1. install missing packages (Apache, PHP, MySQL driver, MariaDB if no database)
#   2. start the database server
#   3. create the netobs database and the jetson login
#   4. load sql/schema.sql and sql/seed.sql (creates and fills the reference tables)
#   5. load sql/stretch.sql (capture points, for the stretch goals) if it is not in yet
#   6. copy web/ to /var/www/html/netobs so Apache serves it
#   7. install phpMyAdmin
#   8. install and start the two simulated capture agents as services. They fill
#      the connection table: 30 days of history first, then live rows.
#
#
#   sudo bash deploy/install.sh            full LAMP setup + capture agent services
#   sudo bash deploy/install.sh --dev      database only (use deploy/run_dev.sh for the pages)
#   sudo bash deploy/install.sh --reset    also wipe and reload the tables
#
# Safe to run again. It skips packages that are already installed and leaves
# existing data alone unless --reset is given.
#
# If the database root account needs a password:
#   sudo DB_ROOT_PASS=yourpassword bash deploy/install.sh
# stop at the first command that fails, instead of carrying on with a half-finished setup
set -euo pipefail

# names used throughout the script
DB_NAME=netobs
DB_USER=jetson
DB_PASS=orin
WEB_DIR=/var/www/html/netobs
SIM_DIR=/opt/netobs
UNIT=netobs-agent@.service
# one simulated agent per capture point. The names match the rows in sql/stretch.sql.
CAPTURE_POINTS=(pve pihome-node-01)
# the service this project used before the capture agents replaced it
OLD_UNIT=netobs-sim.service

# read the command-line options
DEV=0
RESET=0
for arg in "$@"; do
    case "$arg" in
        --dev) DEV=1 ;;
        --reset) RESET=1 ;;
        *) echo "Unknown option: $arg"; exit 1 ;;
    esac
done

# installing packages and writing to /var/www needs root
if [[ $EUID -ne 0 ]]; then
    echo "Run this with sudo."
    exit 1
fi

# the project folder = one level up from where this script lives, wherever it was cloned
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export DEBIAN_FRONTEND=noninteractive

# two small helpers: print a heading, and ask dpkg whether a package is installed
step() { echo; echo "== $1"; }
installed() { dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q "install ok installed"; }

# ---------------------------------------------------------------- packages
step "Packages"
PACKAGES=(php-cli php-mysql python3 python3-pymysql)
# Keep whichever database server is already there. Install MariaDB only if there is none.
if ! installed mariadb-server && ! installed mysql-server && ! installed default-mysql-server; then
    PACKAGES+=(mariadb-server)
fi
if [[ $DEV -eq 0 ]]; then
    PACKAGES+=(apache2 libapache2-mod-php)
fi
MISSING=()
for pkg in "${PACKAGES[@]}"; do
    installed "$pkg" || MISSING+=("$pkg")
done
if [[ ${#MISSING[@]} -gt 0 ]]; then
    echo "Installing: ${MISSING[*]}"
    apt-get update -qq
    apt-get install -y -qq "${MISSING[@]}"
else
    echo "Everything needed is already installed."
fi

# ---------------------------------------------------------------- database
step "Database server"
if systemctl cat mariadb.service >/dev/null 2>&1; then
    systemctl enable --now mariadb
else
    systemctl enable --now mysql
fi

# root normally logs in through the local socket with no password when run under sudo
ROOT_SQL=(mysql)
if [[ -n "${DB_ROOT_PASS:-}" ]]; then
    ROOT_SQL=(mysql -uroot "-p${DB_ROOT_PASS}")
fi
# SELECT 1 reads no table and returns one row. It only proves that the root login works.
if ! "${ROOT_SQL[@]}" -e "SELECT 1" >/dev/null 2>&1; then
    echo "Could not log in to the database as root."
    echo "If root has a password, run:  sudo DB_ROOT_PASS=yourpassword bash deploy/install.sh $*"
    exit 1
fi

# Stop anything that writes connections before touching tables.
if [[ $DEV -eq 0 ]]; then
    systemctl stop "$OLD_UNIT" 2>/dev/null || true
    for cp in "${CAPTURE_POINTS[@]}"; do
        systemctl stop "netobs-agent@$cp.service" 2>/dev/null || true
    done
fi

step "Database $DB_NAME and user $DB_USER"
# Creates the database and the jetson login if they are missing, and gives that login
# full rights on this one database only.
"${ROOT_SQL[@]}" <<SQL
CREATE DATABASE IF NOT EXISTS $DB_NAME;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON $DB_NAME.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
# The same do-nothing query, this time to prove the jetson login and its password work.
if ! mysql -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "SELECT 1" >/dev/null 2>&1; then
    echo "The $DB_USER account exists but its password is not '$DB_PASS'."
    echo "Either change it back or put the real password in web/config.php."
    exit 1
fi

# only load the schema when the tables are missing (or --reset was given), so a rerun keeps the data
# Counts the tables named connection in this database. 0 means the schema is not loaded yet.
HAS_TABLES=$("${ROOT_SQL[@]}" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_name='connection'")
if [[ $RESET -eq 1 || "$HAS_TABLES" == "0" ]]; then
    echo "Loading sql/schema.sql and sql/seed.sql"
    "${ROOT_SQL[@]}" < "$PROJECT_DIR/sql/schema.sql"
    "${ROOT_SQL[@]}" < "$PROJECT_DIR/sql/seed.sql"
else
    echo "Tables already exist, leaving them alone (use --reset to reload)."
fi

# The stretch goal tables are an add-on to the base schema. A fresh or reset
# connection table does not have the reported_by column yet, and neither does a
# database installed before the stretch goals. Both get stretch.sql.
# Counts the columns named reported_by on connection. 0 means stretch.sql has not been run.
HAS_CAPTURE=$("${ROOT_SQL[@]}" -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB_NAME' AND table_name='connection' AND column_name='reported_by'")
if [[ "$HAS_CAPTURE" == "0" ]]; then
    echo "Loading sql/stretch.sql"
    "${ROOT_SQL[@]}" < "$PROJECT_DIR/sql/stretch.sql"
else
    echo "Capture point tables already exist."
fi

# A database that loaded stretch.sql before it had idx_conn_match gets the index here.
# Counts the index entries named idx_conn_match on connection. 0 means the index is missing.
HAS_MATCH_INDEX=$("${ROOT_SQL[@]}" -N -e "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema='$DB_NAME' AND table_name='connection' AND index_name='idx_conn_match'")
if [[ "$HAS_MATCH_INDEX" == "0" ]]; then
    echo "Adding the idx_conn_match index to connection"
    # Adds the index the Comparison page's self-joins use to find the matching row.
    "${ROOT_SQL[@]}" "$DB_NAME" -e "ALTER TABLE connection ADD INDEX idx_conn_match (mac_address, remote_ip, remote_port, local_port, started_at)"
fi

if [[ $DEV -eq 1 ]]; then
    step "Done (dev setup)"
    echo "Start the pages and the capture agents with:  bash deploy/run_dev.sh"
    echo "Then open http://localhost:8080/"
    exit 0
fi

# ---------------------------------------------------------------- web pages
step "Web pages -> $WEB_DIR"
mkdir -p "$WEB_DIR"
# Apache serves files from /var/www/html, so the pages are copied there
cp -r "$PROJECT_DIR/web/." "$WEB_DIR/"
# Apache runs as www-data, so the copies must be readable by everyone
chmod -R a+rX "$WEB_DIR"
systemctl enable --now apache2

# ---------------------------------------------------------------- phpMyAdmin
step "phpMyAdmin"
if [[ -d /usr/share/phpmyadmin ]]; then
    echo "Already installed."
else
    # Answer the installer's questions ahead of time: hook it into Apache, and skip
    # its optional settings database (not needed to browse tables).
    echo "phpmyadmin phpmyadmin/reconfigure-webserver multiselect apache2" | debconf-set-selections
    echo "phpmyadmin phpmyadmin/dbconfig-install boolean false" | debconf-set-selections
    apt-get update -qq
    apt-get install -y -qq phpmyadmin
fi
if [[ -f /etc/phpmyadmin/apache.conf && ! -e /etc/apache2/conf-enabled/phpmyadmin.conf ]]; then
    ln -sf /etc/phpmyadmin/apache.conf /etc/apache2/conf-available/phpmyadmin.conf
    a2enconf -q phpmyadmin
fi
systemctl reload apache2

# ---------------------------------------------------------------- capture agents
step "Capture agent services"
# The old simulator wrote connections straight into the table. The agents do
# that job now, and running both would double the traffic.
systemctl disable --now "$OLD_UNIT" 2>/dev/null || true
rm -f "/etc/systemd/system/$OLD_UNIT"
# copy the agent, the traffic model it uses, and the unit file into place, then
# tell systemd to load it, start each agent on every boot (enable) and now (restart)
install -D -m 644 "$PROJECT_DIR/agent/capture_agent.py" "$SIM_DIR/capture_agent.py"
install -m 644 "$PROJECT_DIR/simulator/netsim.py" "$SIM_DIR/netsim.py"
install -m 644 "$PROJECT_DIR/deploy/$UNIT" "/etc/systemd/system/$UNIT"
systemctl daemon-reload
for cp in "${CAPTURE_POINTS[@]}"; do
    systemctl enable "netobs-agent@$cp.service"
    systemctl restart "netobs-agent@$cp.service"
done

IP=$(hostname -I 2>/dev/null | awk '{print $1}')
step "Done"
echo "Pages:       http://${IP:-localhost}/netobs/"
echo "phpMyAdmin:  http://${IP:-localhost}/phpmyadmin/   (log in as $DB_USER / $DB_PASS)"
echo "Agents:      systemctl status 'netobs-agent@*'"
echo "Live log:    journalctl -u 'netobs-agent@*' -f"
echo "On a new database the agents take about a minute to fill in 30 days of connections."
