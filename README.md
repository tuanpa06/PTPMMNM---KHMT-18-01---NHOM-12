# Hệ thống Theo dõi và Dự báo Đơn giao trễ (DelayGuard Ops)

Bài tập lớn môn **Phát triển Phần mềm Mã nguồn mở (FIT4111)** — **Đề tài 24** — Nhóm 12 (Lớp KHMT 18-01).

## 1. Mục tiêu và kiến trúc hệ thống
Ứng dụng hỗ trợ bộ phận vận hành theo dõi đơn hàng đang giao, dự báo sớm nguy cơ giao trễ ngay tại thời điểm đặt hàng, phân công xử lý có lưu lịch sử và đối chiếu kết quả thực tế.

- **Ứng dụng Web (PHP 8.5 + MySQL 8.4):** Quản lý đăng nhập/phân quyền (`Trưởng nhóm` và `Nhân viên`), nhập CSV báo lỗi từng dòng, bảng theo dõi xếp hạng nguy cơ tách biệt nhãn quá hạn thực tế, phân công giữ lịch sử khi đổi người, cập nhật trạng thái giao (tính đúng hạn/trễ theo ngày), báo cáo đối chiếu + xuất CSV theo bộ lọc, và API chỉ đọc.
- **Dịch vụ Dự báo ML (Python 3.14 + Flask + scikit-learn):** Chạy độc lập qua HTTP/JSON (`GET /health`, `POST /predict`), tách hoàn toàn khỏi Web PHP. Khi dịch vụ Python gián đoạn/timeout, ứng dụng PHP vẫn lưu đơn và cho phép chấm lại mà không tạo bản ghi trùng.
- **Trang quản trị độc lập (`demo-external/index.html`):** Minh họa hệ thống bên ngoài gọi trực tiếp API chỉ đọc `/api/watchlist.php` qua HTTP/JSON phục vụ bàn giao chéo.

## 2. Môi trường đã kiểm chứng trên Linux
| Thành phần | Phiên bản kiểm chứng |
| :--- | :--- |
| Hệ điều hành | Ubuntu Linux (WSL2) |
| PHP | 8.5.4 (`php8.5-cli`, `php-mysql`, `php-curl`) |
| Cơ sở dữ liệu | MySQL 8.4.13 (`utf8mb4`, múi giờ `+07:00`) |
| Python | 3.14.4 (`pandas`, `numpy`, `scikit-learn`, `joblib`, `flask`) |

## 3. Dữ liệu và đánh giá mô hình dự báo
- **Nguồn dữ liệu:** Bộ dữ liệu công khai *Brazilian E-Commerce Public Dataset by Olist* ([Kaggle](https://www.kaggle.com/datasets/olistbr/brazilian-ecommerce)), tải qua bản sao nén `.csv.gz` phục vụ giảng dạy tại [`labzinho/dataset-olist`](https://github.com/labzinho/dataset-olist). Giấy phép dữ liệu: **CC BY-NC-SA 4.0**.
- **Chống rò rỉ dữ liệu (No Data Leakage):** Ghép `olist_orders_dataset` và `olist_order_items_dataset` theo `order_id` (`98.666` đơn). Mô hình chỉ sử dụng **5 nhóm đặc trưng có sẵn tại thời điểm đặt hàng** (`purchased_at`, `item_count`, `total_price`, `total_freight`, `promised_days` cùng các tỷ lệ dẫn xuất từ chúng). Các đơn bị hủy hoặc thiếu ngày giao (`2.196` đơn) được tách riêng khỏi tập huấn luyện sang `data/business_test_orders.csv` để thử nghiệp vụ.
- **Quy tắc gán nhãn & chia tập:** Nhãn trễ tính theo **ngày**: `DATE(order_delivered_customer_date) > DATE(order_estimated_delivery_date)`. Tập có nhãn (`96.470` đơn) được chia theo mốc thời gian đặt hàng 80% cũ / 20% mới (`77.176` train / `19.294` test, mốc cắt: `2018-05-26 18:18:03`).

### Kết quả đánh giá trên tập kiểm thử (19.294 đơn)
| Chỉ số | Giá trị |
| :--- | :--- |
| Tỷ lệ giao trễ thực tế tập test | `3,49%` |
| ROC-AUC (`HistGradientBoostingClassifier`) | `0,6354` |
| Số đơn trễ thật trong **Top-20 mô hình** | `5 / 20` |
| Số đơn trễ thật trong **Top-20 baseline (hạn giao ngắn nhất)** | `6 / 20` |
| Ngưỡng phân mức nguy cơ | Cao >= `0,0611`; Trung bình >= `0,0483` |

- **Phân tích 1 ca dự báo đúng:** Đơn `90674f59a21207f91a7387785c66f340` (đặt `2018-08-14`, hạn `2018-08-24`, giá `1.999,98`, phí vận chuyển cao `225,71`, hẹn 10 ngày) được mô hình chấm điểm nguy cơ cao `18,77%` và thực tế giao ngày `2018-08-25` (trễ 1 ngày).
- **Phân tích 1 ca dự báo chưa đạt:** Đơn `372f8e1a08cbd807194b89b3c31a448a` (đặt `2018-08-25`, hạn `2018-08-30`, giá trị lớn `2.300,00`, hẹn ngắn 5 ngày nhưng phí vận chuyển thấp `28,40`) bị mô hình chấm `21,83%` nhưng thực tế giao sớm vào `2018-08-28`. Nguyên nhân do chỉ sử dụng 5 đặc trưng lúc đặt hàng, chưa có dữ liệu khoảng cách địa lý hay năng lực đơn vị vận chuyển.

## 4. Yêu cầu môi trường và cài đặt từ đầu

### Bước 0: Chuẩn bị môi trường Linux (bỏ qua nếu đã dùng Ubuntu/Linux)
- **Trên Windows 10/11:** Mở PowerShell (Run as Administrator), chạy lệnh sau rồi khởi động lại máy để tạo môi trường Ubuntu (WSL2):
```powershell
wsl --install -d Ubuntu
```
- **Yêu cầu tối thiểu:** Ubuntu 22.04 trở lên (tương thích tốt với PHP 8.1+, MySQL 8.0+, Python 3.10+).

### Bước 1: Cài các gói hệ thống (bao gồm Git, PHP, MySQL, Python)
Mở Terminal trên Ubuntu và chạy:
```bash
sudo apt update
sudo apt install -y git php-cli php-mysql php-curl mysql-server python3 python3-venv curl gzip
```

### Bước 2: Tải mã nguồn từ GitHub
```bash
git clone [https://github.com/tuanpa06/PTPMMNM---KHMT-18-01---NHOM-12.git](https://github.com/tuanpa06/PTPMMNM---KHMT-18-01---NHOM-12.git)
cd PTPMMNM---KHMT-18-01---NHOM-12
```

### Bước 3: Dựng CSDL, tài khoản mẫu, tải dữ liệu Olist và huấn luyện mô hình
```bash
chmod +x scripts/*.sh tests/integration_test.py
./scripts/setup.sh
```

### Bước 4: Khởi động hệ thống và chạy kiểm thử tự động
- Khởi động đồng thời Web PHP (cổng `8080`), dịch vụ Python ML (cổng `8000`) và Trang độc lập (cổng `9000`):
```bash
./scripts/start.sh
```
- Mở một Terminal khác trong cùng thư mục để chạy kiểm thử tích hợp PHP – Python (đạt 7/7 PASS):
```bash
./scripts/test.sh
```

## 5. Tài khoản mẫu & Điểm cuối API
- **Trưởng nhóm (đầy đủ quyền, bao gồm phân công):** `leader` / `leader123`
- **Nhân viên vận hành (xem, ghi chú, cập nhật giao):** `staff1` / `staff123` và `staff2` / `staff123`
- **Tệp CSV mẫu kiểm thử:** `data/sample_orders.csv` (gồm đơn hẹn `18/11` nhiều dòng hàng và 2 dòng lỗi)
- **API chỉ đọc phục vụ bàn giao chéo:**
  - `GET [http://127.0.0.1:8080/api/watchlist.php](http://127.0.0.1:8080/api/watchlist.php)` (hỗ trợ tham số `?risk_level=high&overdue_only=1&limit=50`)
  - Trang quản trị độc lập gọi API: mở `[http://127.0.0.1:9000](http://127.0.0.1:9000)` sau khi chạy `./scripts/start.sh`.

## 6. Cấu trúc thư mục chính
```text
├── config/           # Cấu hình mẫu (config.example.php)
├── data/             # CSV mẫu (sample_orders.csv) & đơn tách nghiệp vụ
├── database/         # schema.sql và seed.php tạo tài khoản mẫu
├── demo-external/    # Trang HTML/JS độc lập gọi API chỉ đọc
├── php-app/          # Mã nguồn ứng dụng Web PHP (public/, src/, views/)
├── python-service/   # train.py, app.py, requirements.txt và model/metrics.json
├── scripts/          # setup.sh, start.sh, test.sh vận hành trên Linux
└── tests/            # integration_test.py kiểm thử tự động PHP - Python
```

## 7. Giấy phép
Mã nguồn phát hành theo giấy phép **MIT** (xem tệp `LICENSE`). Bộ dữ liệu Olist tuân theo giấy phép **CC BY-NC-SA 4.0**.