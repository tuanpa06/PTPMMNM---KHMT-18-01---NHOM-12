#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

echo "=== [1/2] Kiem tra cu phap toan bo tep PHP ==="
find php-app database config -name "*.php" -print0 | xargs -0 -n1 php -l

STARTED_PY=0
STARTED_PHP=0
PY_PID=""
PHP_PID=""

cleanup() {
  if [ "$STARTED_PY" -eq 1 ] && [ -n "$PY_PID" ]; then
    kill "$PY_PID" >/dev/null 2>&1 || true
  fi
  if [ "$STARTED_PHP" -eq 1 ] && [ -n "$PHP_PID" ]; then
    kill "$PHP_PID" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

if ! curl -sf http://127.0.0.1:8000/health >/dev/null 2>&1; then
  python-service/.venv/bin/python python-service/app.py >/tmp/delayguard_py_test.log 2>&1 &
  PY_PID=$!
  STARTED_PY=1
  sleep 2
fi

if ! curl -sf http://127.0.0.1:8080/login.php >/dev/null 2>&1; then
  php -S 127.0.0.1:8080 -t php-app/public >/tmp/delayguard_php_test.log 2>&1 &
  PHP_PID=$!
  STARTED_PHP=1
  sleep 1
fi

echo "=== [2/2] Chay kiem thu tich hop PHP - Python ==="
python3 tests/integration_test.py