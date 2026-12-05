#!/usr/bin/env bash
# Full QA run on a throwaway Linux machine (Debian/Ubuntu):
# installs MariaDB + PHP if missing, creates an empty *_test database,
# then runs the unit/integration suite, the race tests and the integrity check.
# It NEVER touches a production database: everything runs against naturganic_qa_test.
#
#   bash scripts/qa_linux.sh            (from the project folder)
set -euo pipefail
cd "$(dirname "$0")/.."

need=()
command -v php >/dev/null || need+=(php-cli)
php -m 2>/dev/null | grep -qi pdo_mysql || need+=(php-mysql)
php -m 2>/dev/null | grep -qi mbstring || need+=(php-mbstring)
php -m 2>/dev/null | grep -qi '^xml$' || need+=(php-xml)
php -m 2>/dev/null | grep -qi '^zip$' || need+=(php-zip)
command -v mariadbd >/dev/null || command -v mysqld >/dev/null || need+=(mariadb-server)
if [ ${#need[@]} -gt 0 ]; then
  SUDO=""; [ "$(id -u)" -ne 0 ] && SUDO="sudo"
  $SUDO apt-get update -qq
  DEBIAN_FRONTEND=noninteractive $SUDO apt-get install -y -qq "${need[@]}"
fi

# Private MariaDB instance in ./storage/qa-mysql (no system service needed).
DATA="$PWD/storage/qa-mysql"; SOCK="$DATA/mysqld.sock"; PORT=33061
if [ ! -d "$DATA/mysql" ]; then
  mkdir -p "$DATA"
  mariadb-install-db --no-defaults --datadir="$DATA" --auth-root-authentication-method=normal >/dev/null 2>&1 \
    || mysql_install_db --no-defaults --datadir="$DATA" >/dev/null
fi
if ! [ -S "$SOCK" ]; then
  (mariadbd --no-defaults --datadir="$DATA" --socket="$SOCK" --port=$PORT --bind-address=127.0.0.1 --user="$(whoami)" \
     --log-bin-trust-function-creators=1 >"$DATA/err.log" 2>&1 \
   || mysqld --no-defaults --datadir="$DATA" --socket="$SOCK" --port=$PORT --bind-address=127.0.0.1 --user="$(whoami)" \
     --log-bin-trust-function-creators=1 >"$DATA/err.log" 2>&1) &
  for i in $(seq 1 60); do [ -S "$SOCK" ] && break; sleep 1; done
fi
CLIENT=$(command -v mariadb || command -v mysql)
$CLIENT --no-defaults -S "$SOCK" -uroot -e "
  CREATE DATABASE IF NOT EXISTS naturganic_qa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE DATABASE IF NOT EXISTS naturganic_qa_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER IF NOT EXISTS 'qa'@'127.0.0.1' IDENTIFIED BY 'qa-pass-2026';
  GRANT ALL ON naturganic_qa.* TO 'qa'@'127.0.0.1';
  GRANT ALL ON naturganic_qa_test.* TO 'qa'@'127.0.0.1';
  FLUSH PRIVILEGES;"
$CLIENT --no-defaults -S "$SOCK" -uroot -N -e "SELECT VERSION();"

# QA-only environment file (the real .env is kept aside and restored).
[ -f .env ] && cp .env .env.qa-backup
cat > .env <<EOF
APP_NAME="Naturganic QA"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8099
APP_TIMEZONE=Asia/Manila
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_FORCE_HTTPS=false
LOG_LEVEL=warning
DB_HOST=127.0.0.1
DB_PORT=$PORT
DB_DATABASE=naturganic_qa
DB_USERNAME=qa
DB_PASSWORD=qa-pass-2026
DB_TEST_DATABASE=naturganic_qa_test
SESSION_SECURE=false
EOF
restore() { [ -f .env.qa-backup ] && mv .env.qa-backup .env || rm -f .env; }
trap restore EXIT

status=0
php tests/run.php || status=1
php tests/concurrency/sale_race.php || status=1
php tests/concurrency/purchase_race.php || status=1
php tests/concurrency/login_race.php || status=1
php tests/concurrency/admin_race.php || status=1

# A fresh application database: migrate (with automatic backup check), seed, integrity.
php bin/migrate.php --fresh --yes >/dev/null
php bin/integrity.php || status=1
php bin/backup.php || status=1
exit $status
