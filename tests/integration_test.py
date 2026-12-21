#!/usr/bin/env python3
"""Kiem thu tich hop tu dong PHP - MySQL - Python cho De tai 24."""

from __future__ import annotations

import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent
PHP_BASE = "http://127.0.0.1:8080"
PY_BASE = "http://127.0.0.1:8000"


class WebClient:
    def __init__(self) -> None:
        self.cj = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cj)
        )

    def get(self, path: str) -> tuple[int, str, dict]:
        req = urllib.request.Request(PHP_BASE + path, method="GET")
        with self.opener.open(req, timeout=5) as resp:
            return resp.status, resp.read().decode("utf-8"), dict(resp.headers)

    def post_form(self, path: str, data: dict[str, str]) -> tuple[int, str]:
        encoded = urllib.parse.urlencode(data).encode("utf-8")
        req = urllib.request.Request(
            PHP_BASE + path,
            data=encoded,
            headers={"Content-Type": "application/x-www-form-urlencoded"},
            method="POST",
        )
        try:
            with self.opener.open(req, timeout=5) as resp:
                return resp.status, resp.read().decode("utf-8")
        except urllib.error.HTTPError as err:
            return err.code, err.read().decode("utf-8", errors="replace")

    def post_multipart(
        self, path: str, fields: dict[str, str], file_field: str, filename: str, content: bytes
    ) -> tuple[int, str]:
        boundary = "----DelayGuardAutoTestBoundary7MA4YWxkTrZu0gW"
        lines: list[bytes] = []
        for k, v in fields.items():
            lines.append(f"--{boundary}\r\n".encode())
            lines.append(f'Content-Disposition: form-data; name="{k}"\r\n\r\n'.encode())
            lines.append(f"{v}\r\n".encode("utf-8"))

        lines.append(f"--{boundary}\r\n".encode())
        lines.append(
            f'Content-Disposition: form-data; name="{file_field}"; filename="{filename}"\r\n'.encode()
        )
        lines.append(b"Content-Type: text/csv\r\n\r\n")
        lines.append(content)
        lines.append(b"\r\n")
        lines.append(f"--{boundary}--\r\n".encode())
        body = b"".join(lines)

        req = urllib.request.Request(
            PHP_BASE + path,
            data=body,
            headers={"Content-Type": f"multipart/form-data; boundary={boundary}"},
            method="POST",
        )
        with self.opener.open(req, timeout=10) as resp:
            return resp.status, resp.read().decode("utf-8")


def extract_csrf(html: str) -> str:
    match = re.search(r'name="csrf_token"\s+value="([^"]+)"', html)
    assert match, "Khong tim thay csrf_token tren trang"
    return match.group(1)


def login_as(username: str, password: str) -> WebClient:
    client = WebClient()
    _, html, _ = client.get("/login.php")
    token = extract_csrf(html)
    status, body = client.post_form(
        "/login.php",
        {"csrf_token": token, "username": username, "password": password},
    )
    assert status == 200 and "Đăng xuất" in body, f"Dang nhap that bai voi {username}"
    return client


def cleanup_autotest_rows() -> None:
    php_code = (
        f"require '{BASE_DIR}/php-app/src/db.php';"
        "$pdo = db();"
        "$pdo->exec(\"DELETE FROM orders WHERE order_code LIKE 'AUTOTEST-%'\");"
        "$pdo->exec(\"DELETE FROM import_batches WHERE filename = 'autotest_orders.csv'\");"
    )
    subprocess.run(["php", "-r", php_code], check=True)


def fetch_json(url: str, payload: dict | None = None) -> tuple[int, dict]:
    if payload is None:
        req = urllib.request.Request(url, method="GET")
    else:
        req = urllib.request.Request(
            url,
            data=json.dumps(payload).encode("utf-8"),
            headers={"Content-Type": "application/json"},
            method="POST",
        )
    try:
        with urllib.request.urlopen(req, timeout=5) as resp:
            return resp.status, json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as err:
        return err.code, json.loads(err.read().decode("utf-8"))


def run_tests() -> None:
    cleanup_autotest_rows()

    try:
        # 1. Kiem tra dich vu Python (/health va /predict)
        code, health = fetch_json(PY_BASE + "/health")
        assert code == 200 and health.get("status") == "ok", f"Python /health loi: {health}"

        code, pred = fetch_json(
            PY_BASE + "/predict",
            {
                "order_code": "AUTOTEST-ML-01",
                "purchased_at": "2026-11-10 09:30:00",
                "item_count": 2,
                "total_price": 1500.0,
                "total_freight": 180.0,
                "promised_days": 8,
            },
        )
        assert code == 200 and "risk_score" in pred and pred["risk_level"] in ("low", "medium", "high")

        bad_code, _ = fetch_json(PY_BASE + "/predict", {"order_code": "BAD"})
        assert bad_code == 400, "Python /predict phai tra 400 khi thieu truong"
        print("[PASS] 1. Dich vu Python /health va /predict hoat dong chuan.")

        # 2. Dang nhap Leader & Nhap CSV gom ca 18/11 (2 don hop le + 1 dong loi)
        leader = login_as("leader", "leader123")
        _, import_html, _ = leader.get("/import.php")
        token = extract_csrf(import_html)

        csv_content = (
            "order_code,purchased_at,promised_date,product_code,price,freight_value\n"
            "AUTOTEST-1811-ONTIME,2026-11-10 09:30:00,2026-11-18,SP-T1,1200.00,140.00\n"
            "AUTOTEST-1811-ONTIME,2026-11-10 09:30:00,2026-11-18,SP-T2,300.00,40.00\n"
            "AUTOTEST-1811-LATE,2026-11-12 14:15:00,2026-11-18,SP-T3,180.00,22.00\n"
            "AUTOTEST-ERR-DATE,2026-11-20 10:00:00,2026-11-15,SP-ERR,100.00,10.00\n"
        ).encode("utf-8")

        status, resp_html = leader.post_multipart(
            "/import.php",
            {"csrf_token": token},
            "csv_file",
            "autotest_orders.csv",
            csv_content,
        )
        assert status == 200
        assert "2</strong> đơn hợp lệ" in resp_html or "2</strong> đơn hàng hợp lệ" in resp_html
        assert "1</strong> dòng lỗi" in resp_html
        assert "AUTOTEST-ERR-DATE" in resp_html

        # Nhap lai lan 2 kiem tra chong trung don
        token2 = extract_csrf(resp_html)
        _, dup_html = leader.post_multipart(
            "/import.php",
            {"csrf_token": token2},
            "csv_file",
            "autotest_orders.csv",
            csv_content,
        )
        assert "0</strong> đơn hợp lệ" in dup_html or "0</strong> đơn hàng hợp lệ" in dup_html
        print("[PASS] 2. Nhap CSV gom nhieu dong hang, bao loi theo dong va chong nhap trung.")

        # 3. Kiem tra API chi doc /api/watchlist.php
        code, api_data = fetch_json(PHP_BASE + "/api/watchlist.php?limit=200")
        assert code == 200 and api_data.get("status") == "ok"
        by_code = {item["order_code"]: item for item in api_data["items"]}
        assert "AUTOTEST-1811-ONTIME" in by_code and "AUTOTEST-1811-LATE" in by_code
        ontime_order = by_code["AUTOTEST-1811-ONTIME"]
        late_order = by_code["AUTOTEST-1811-LATE"]
        assert ontime_order["item_count"] == 2
        assert ontime_order["risk_score"] is not None
        print("[PASS] 3. API chi doc /api/watchlist.php tra du 2 don va diem nguy co ML.")

        # 4. Kiem tra phan quyen Staff bi chan khi phan cong (HTTP 403)
        staff = login_as("staff1", "staff123")
        _, staff_detail, _ = staff.get(f"/order_detail.php?id={ontime_order['id']}")
        staff_token = extract_csrf(staff_detail)
        forbidden_code, _ = staff.post_form(
            f"/order_detail.php?id={ontime_order['id']}",
            {
                "csrf_token": staff_token,
                "action": "assign",
                "assigned_to": "2",
                "note": "Thu vuot quyen",
            },
        )
        assert forbidden_code == 403, f"Nhan vien phan cong phai bi chan 403, nhan {forbidden_code}"
        print("[PASS] 4. Phan quyen hoat dong dung (Nhan vien bi chan 403 khi phan cong).")

        # 5. Truong nhom phan cong doi nguoi va giu nguyen lich su
        _, leader_detail, _ = leader.get(f"/order_detail.php?id={ontime_order['id']}")
        m_staff1 = re.search(r'<option value="(\d+)"[^>]*>[^<]*Trần Nhân Viên A', leader_detail)
        m_staff2 = re.search(r'<option value="(\d+)"[^>]*>[^<]*Lê Nhân Viên B', leader_detail)
        assert m_staff1 and m_staff2, "Khong tim thay staff1/staff2 trong danh sach phan cong"

        t_assign = extract_csrf(leader_detail)
        _, after_a1 = leader.post_form(
            f"/order_detail.php?id={ontime_order['id']}",
            {
                "csrf_token": t_assign,
                "action": "assign",
                "assigned_to": m_staff1.group(1),
                "note": "Giao dot 1 cho Nhan vien A",
            },
        )
        _, after_a2 = leader.post_form(
            f"/order_detail.php?id={ontime_order['id']}",
            {
                "csrf_token": extract_csrf(after_a1),
                "action": "assign",
                "assigned_to": m_staff2.group(1),
                "note": "Chuyen sang Nhan vien B",
            },
        )
        assert "Giao dot 1 cho Nhan vien A" in after_a2 and "Chuyen sang Nhan vien B" in after_a2
        print("[PASS] 5. Phan cong va doi nguoi phu trach giu nguyen lich su.")

        # 6. Ca bao ve 18/11 va 19/11: tinh dung han / tre theo NGAY va roi bang theo doi
        _, res_ontime = leader.post_form(
            f"/order_detail.php?id={ontime_order['id']}",
            {
                "csrf_token": extract_csrf(after_a2),
                "action": "update_status",
                "delivery_status": "delivered",
                "delivered_at": "2026-11-18T23:45",
                "status_note": "Giao cuoi ngay 18/11",
            },
        )
        assert "Thực tế: Đúng hạn" in res_ontime

        _, late_detail, _ = leader.get(f"/order_detail.php?id={late_order['id']}")
        _, res_late = leader.post_form(
            f"/order_detail.php?id={late_order['id']}",
            {
                "csrf_token": extract_csrf(late_detail),
                "action": "update_status",
                "delivery_status": "delivered",
                "delivered_at": "2026-11-19T08:15",
                "status_note": "Giao sang ngay 19/11",
            },
        )
        assert "Thực tế: Giao trễ" in res_late

        _, api_after = fetch_json(PHP_BASE + "/api/watchlist.php?limit=200")
        codes_after = {item["order_code"] for item in api_after["items"]}
        assert "AUTOTEST-1811-ONTIME" not in codes_after
        assert "AUTOTEST-1811-LATE" not in codes_after
        print("[PASS] 6. Ca bao ve 18/11 (Dung han) & 19/11 (Giao tre) dung quy tac va roi bang theo doi.")

        # 7. Kiem tra Bao cao & Xuat CSV theo bo loc
        rep_status, rep_html, _ = leader.get("/reports.php")
        assert rep_status == 200 and "Báo cáo đối chiếu" in rep_html

        csv_status, csv_body, csv_headers = leader.get("/orders.php?q=AUTOTEST-1811&export=csv")
        assert csv_status == 200
        assert "text/csv" in csv_headers.get("Content-Type", "").lower()
        assert "AUTOTEST-1811-ONTIME" in csv_body and "Đúng hạn" in csv_body
        assert "AUTOTEST-1811-LATE" in csv_body and "Giao trễ" in csv_body
        print("[PASS] 7. Trang bao cao va xuat CSV theo bo loc hoat dong dung.")

        print("\n=== TAT CA 7 KICH BAN KIEM THU TICH HOP DEU DAT (PASS) ===")
    finally:
        cleanup_autotest_rows()


if __name__ == "__main__":
    try:
        run_tests()
    except AssertionError as exc:
        print(f"\n[FAIL] Kiem thu that bai: {exc}", file=sys.stderr)
        sys.exit(1)
    except Exception as exc:
        print(f"\n[ERROR] Loi thuc thi kiem thu: {exc}", file=sys.stderr)
        sys.exit(1)