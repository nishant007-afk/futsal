#!/usr/bin/env bash
# start-server.sh — bring up MySQL + the GoalSpace PHP dev server on this phone.
# Usage: bash /root/futsal/start-server.sh
# Then open http://localhost:8080 in the phone browser.

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" >/dev/null 2>&1 && pwd)"

# 1. MariaDB
if ! mysqladmin status >/dev/null 2>&1; then
  if command -v service >/dev/null 2>&1; then
    sudo service mariadb start 2>/dev/null || service mariadb start 2>/dev/null || true
  fi
  if ! mysqladmin status >/dev/null 2>&1; then
    mkdir -p /run/mysqld 2>/dev/null || sudo mkdir -p /run/mysqld 2>/dev/null || true
    chown mysql:mysql /run/mysqld 2>/dev/null || sudo chown mysql:mysql /run/mysqld 2>/dev/null || true
    mysqld_safe --skip-syslog >/tmp/mysqld.log 2>&1 &
    for i in $(seq 1 30); do
      mysqladmin status >/dev/null 2>&1 && break
      sleep 1
    done
  fi
  if mysqladmin status >/dev/null 2>&1; then
    echo "[✓] MariaDB running"
  else
    echo "[✗] MariaDB failed to start — see /tmp/mysqld.log"
    exit 1
  fi
else
  echo "[✓] MariaDB already running"
fi

# 2. PHP built-in server
if curl -s -o /dev/null -m 2 http://127.0.0.1:8080/index.php; then
  echo "[✓] Web server already running on :8080"
else
  cd "$SCRIPT_DIR"
  nohup php -S 0.0.0.0:8080 router.php >/tmp/php_server.log 2>&1 &
  sleep 2
  if curl -s -o /dev/null -m 2 http://127.0.0.1:8080/index.php; then
    echo "[✓] Web server started on :8080"
  else
    echo "[✗] PHP server failed — see /tmp/php_server.log"
    exit 1
  fi
fi

echo ""
echo "Open in your phone browser:  http://localhost:8080"
echo "Logins: admin@futsal.com / manager@futsal.com / john@example.com  (password123)"
