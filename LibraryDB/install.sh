#!/usr/bin/env bash
# install.sh
#
# WHAT THIS FILE DOES
# Sets the library project up on the Jetson, which already has the LAMP server
# and the jetson / orin database login from the earlier projects.
#   1. loads sql/schema.sql   (creates the library database, tables and view)
#   2. lets the jetson login use the library database
#   3. runs seed.php          (fills in the fake data)
#   4. copies web/ to /var/www/html/library so Apache serves it
#
#   sudo bash install.sh
#
# Running it again resets the database to the starting demo data.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run this with sudo."
    exit 1
fi

# the folder this script lives in, wherever it was cloned
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WEB_DIR=/var/www/html/library

echo "== Creating the library database"
# under sudo, root logs in to MySQL through the local socket with no password
mysql < "$DIR/sql/schema.sql"
mysql -e "GRANT ALL PRIVILEGES ON library.* TO 'jetson'@'localhost'; FLUSH PRIVILEGES;"

echo "== Loading the fake data"
php "$DIR/seed.php"

echo "== Copying the pages to $WEB_DIR"
mkdir -p "$WEB_DIR"
cp -r "$DIR/web/." "$WEB_DIR/"
# Apache runs as www-data, so the copies must be readable by everyone
chmod -R a+rX "$WEB_DIR"

IP=$(hostname -I 2>/dev/null | awk '{print $1}')
echo
echo "Done."
echo "Pages:       http://${IP:-localhost}/library/"
echo "phpMyAdmin:  http://${IP:-localhost}/phpmyadmin/   (jetson / orin, database: library)"
