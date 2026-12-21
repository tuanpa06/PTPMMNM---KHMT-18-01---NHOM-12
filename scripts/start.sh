#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

if command -v service >/dev/null 2>&1; then
  sudo service mysql start >/dev/null 2>&1 || true
fi

if [ ! -f python-service/model/delay_model.joblib ]; then
  echo "Chua co tep mo hinh. Vui long chay ./scripts/setup.sh truoc."
  exit 1
fi

PIDS=()
cleanup() {
  echo ""
  echo "Dang dung cac dich vu..."
  for pid in "${PIDS[@]}"; do
    kill "$pid" >/dev/null 2>&1 || true
  done
  exit 0
}
trap cleanup INT TERM

python-service/.venv/bin/python python-service/app.py &
PIDS+=($!)

php -S 127.0.0.1:8080 -t php-app/public &
PIDS+=($!)

python3 -m http.server 9000 -d demo-external >/dev/null 2>&1 &
PIDS+=($!)

echo "============================================================"
echo " He thong DelayGuard Ops da khoi dong:"
echo "  - Web ung dung PHP   : http://127.0.0.1:8080"
echo "  - Dich vu Python ML  : http://127.0.0.1:8000/health"
echo "  - API Chi doc        : http://127.0.0.1:8080/api/watchlist.php"
echo "  - Trang doc lap demo : http://127.0.0.1:9000"
echo " Nhan Ctrl + C de dung dong thoi tat ca dich vu."
echo "============================================================"

wait