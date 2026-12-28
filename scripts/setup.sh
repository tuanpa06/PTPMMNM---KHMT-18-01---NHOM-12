#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

echo "=== [1/5] Kiem tra cong cu he thong ==="
for cmd in php python3 mysql curl gunzip; do
  if ! command -v "$cmd" >/dev/null 2>&1; then
    echo "Thieu cong cu bat buoc: $cmd"
    exit 1
  fi
done

echo "=== [2/5] Khoi tao tep cau hinh, MySQL va migrate v2 ==="
if [ ! -f config/config.php ]; then
  cp config/config.example.php config/config.php
  echo "Da tao config/config.php tu mau."
fi

if command -v service >/dev/null 2>&1; then
  sudo service mysql start || true
fi

sudo mysql -e "CREATE DATABASE IF NOT EXISTS delay_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER IF NOT EXISTS 'btl_user'@'localhost' IDENTIFIED BY 'btl_pass123'; GRANT ALL PRIVILEGES ON delay_tracker.* TO 'btl_user'@'localhost'; FLUSH PRIVILEGES;"
mysql -u btl_user -pbtl_pass123 delay_tracker < database/schema.sql
php database/seed.php
php database/migrate_v2.php
php database/migrate_v2_1.php

echo "=== [3/5] Cai dat moi truong ao Python ==="
if [ ! -d python-service/.venv ]; then
  python3 -m venv python-service/.venv
fi
source python-service/.venv/bin/activate
pip install --upgrade pip >/dev/null
pip install -r python-service/requirements.txt

echo "=== [4/5] Tai du lieu Olist (CC BY-NC-SA 4.0) neu chua co ==="
mkdir -p data/raw
if [ ! -f data/raw/olist_orders_dataset.csv ]; then
  curl -fL -o data/raw/olist_orders_dataset.csv.gz \
    https://raw.githubusercontent.com/labzinho/dataset-olist/main/data/olist_orders_dataset.csv.gz
  gunzip -f data/raw/olist_orders_dataset.csv.gz
fi
if [ ! -f data/raw/olist_order_items_dataset.csv ]; then
  curl -fL -o data/raw/olist_order_items_dataset.csv.gz \
    https://raw.githubusercontent.com/labzinho/dataset-olist/main/data/olist_order_items_dataset.csv.gz
  gunzip -f data/raw/olist_order_items_dataset.csv.gz
fi

echo "=== [5/5] Huan luyen mo hinh ML ==="
python python-service/train.py

echo ""
echo "=== HOAN TAT CAI DAT! Chay ./scripts/start.sh de khoi dong he thong. ==="
echo "(Tuy chon) Sau khi start.sh dang chay, nap du lieu demo bang: php database/seed_demo_v2.php"
