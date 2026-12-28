# Hệ thống Quản lý Vận đơn và Dự báo Giao trễ (DelayGuard Express v2.0.0)

Bài tập lớn môn **Phát triển Phần mềm Mã nguồn mở (FIT4111)** — **Đề tài 24** — Nhóm 12 (Lớp KHMT 18-01).

## 1. Mục tiêu và kiến trúc hệ thống
Từ phiên bản `v2.0.0`, hệ thống mở rộng thành hai cổng tách biệt theo 3 vai trò (`leader`, `staff`, `customer`), hỗ trợ đầy đủ luồng từ tạo vận đơn, tra cứu hành trình, dự báo rủi ro giao trễ bằng ML cho đến xử lý hỗ trợ và báo cáo đối chiếu.

- **Cổng Khách hàng (PHP + MySQL, ẩn hoàn toàn điểm ML):**
  - Công khai (không cần đăng nhập): tra cứu nhiều mã vận đơn theo timeline (`/portal.php` — `/` tự điều hướng về đây khi chưa đăng nhập), ước tính cước phí (`/shipping_fee.php`), tra cứu mạng lưới bưu cục (`/branches.php`) và đăng ký tài khoản (`/register.php`).
  - Khách hàng (`customer`): quản lý đơn và gửi yêu cầu giục giao (`/customer_orders.php`), tạo vận đơn tự tính tuyến theo Tỉnh/Thành và Quận/Huyện (`/create_order.php`), in phiếu gửi kèm mã vạch SVG (`/print_bill.php`), cập nhật hồ sơ/địa chỉ lấy hàng mặc định và đổi mật khẩu (`/profile.php`).
- **Cổng Vận hành & Quản trị (PHP 8.5 + MySQL 8.4):**
  - Vận hành (`leader`, `staff`): bảng tổng quan biểu đồ Chart.js (`/dashboard.php`), danh sách cần theo dõi chia 4 tab ưu tiên (`/index.php`), danh sách toàn bộ vận đơn & xuất CSV theo bộ lọc (`/orders.php`), chi tiết vận đơn đồng bộ chặng hành trình từ danh sách kho có sẵn (`/order_detail.php`), hộp thư xử lý yêu cầu giục giao (`/tickets.php`), nhập lô CSV báo lỗi theo dòng và chống trùng mã (`/import.php`), báo cáo đối chiếu drill-down (`/reports.php`).
  - Quản trị (`leader`): cấu hình ngưỡng phân loại ML động + bộ mô phỏng What-if (`/ml_settings.php`), phân công tự động cân bằng tải và quản lý nhân sự/khách hàng (`/staff_manage.php`).
  - Ràng buộc nghiệp vụ: khóa chỉnh sửa trạng thái/hành trình/phân công đối với đơn đã chốt (`delivered`/`canceled`); nhân viên (`staff`) chỉ được cập nhật các đơn đã phân công cho chính mình.
- **Dịch vụ Dự báo ML (Python 3.14 + Flask + scikit-learn):** Chạy độc lập qua HTTP/JSON (`GET /health`, `GET /model-info`, `POST /predict`). Khi dịch vụ Python gián đoạn/timeout, ứng dụng PHP vẫn lưu đơn và cho phép chấm lại mà không tạo bản ghi trùng.
- **Trang quản trị độc lập (`demo-external/index.html`):** Minh họa hệ thống bên ngoài gọi trực tiếp API chỉ đọc `/api/watchlist.php` qua HTTP/JSON phục vụ bàn giao chéo.

## 2. Môi trường đã kiểm chứng trên Linux
| Thành phần | Phiên bản kiểm chứng |
| :--- | :--- |
| Hệ điều hành | Ubuntu Linux (WSL2) |
| PHP | 8.5.4 (`php8.5-cli`, `php-mysql`, `php-curl`, `php-mbstring`) |
| Cơ sở dữ liệu | MySQL 8.4.13 (`utf8mb4`, múi giờ `+07:00`) |
| Python | 3.14.4 (`pandas`, `numpy`, `scikit-learn`, `joblib`, `flask`) |

## 3. Dữ liệu, quy đổi VNĐ và đánh giá mô hình dự báo
- **Nguồn dữ liệu:** Bộ dữ liệu công khai *Brazilian E-Commerce Public Dataset by Olist* ([Kaggle](https://www.kaggle.com/datasets/olistbr/brazilian-ecommerce)), tải qua bản sao nén `.csv.gz` tại [`labzinho/dataset-olist`](https://github.com/labzinho/dataset-olist). Giấy phép dữ liệu: **CC BY-NC-SA 4.0**.
- **Chống rò rỉ dữ liệu (No Data Leakage):** Ghép `olist_orders_dataset` và `olist_order_items_dataset` theo `order_id` (`98.666` đơn). Mô hình chỉ dùng **5 nhóm đặc trưng có sẵn tại thời điểm đặt hàng** (`purchased_at`, `item_count`, `total_price`, `total_freight`, `promised_days` cùng các tỷ lệ dẫn xuất). Các đơn bị hủy hoặc thiếu ngày giao (`2.196` đơn) được tách riêng sang `data/business_test_orders.csv`.
- **Quy tắc gán nhãn & chia tập:** Nhãn trễ tính theo **ngày**: `DATE(order_delivered_customer_date) > DATE(order_estimated_delivery_date)`. Tập có nhãn (`96.470` đơn) chia theo thời gian đặt hàng 80% cũ / 20% mới (`77.176` train / `19.294` test, mốc cắt: `2018-05-26 18:18:03`).
- **Quy tắc tính cước VNĐ & quy đổi ML:**
  - Dùng chung danh mục Tỉnh/Thành, Quận/Huyện và kho/bưu cục trong `php-app/src/geo_data.php` để tự động nhận diện tuyến (`Nội tỉnh / Nội thành`, `Cận vùng (Cùng miền)`, `Liên miền (Khác miền)`).
  - Cước 1 kg đầu tiên theo tuyến Nội tỉnh / Cận vùng / Liên miền: Hỏa tốc `35.000 / 50.000 / 65.000 ₫` (`+8.000 ₫/kg`, cam kết `2/4/6` ngày), Tiêu chuẩn `22.000 / 30.000 / 38.000 ₫` (`+5.000 ₫/kg`, cam kết `4/6/8` ngày), Tiết kiệm `16.000 / 22.000 / 28.000 ₫` (`+3.500 ₫/kg`, cam kết `7/9/11` ngày); phụ thu `+5.000 ₫/kiện` từ kiện thứ 2.
  - Phí bảo hiểm khai giá: miễn phí (`0 ₫`) cho hàng dưới `1.000.000 ₫`; từ `1.000.000 ₫` trở lên tính `0,5%` (làm tròn nghìn đồng).
  - Khi gọi `POST /predict`, dịch vụ `python-service/app.py` tự nhận diện đơn nhập bằng VNĐ (`total_freight >= 5000` hoặc `total_price >= 10000`) và quy đổi tách biệt (`giá hàng / 4000`, `cước vận chuyển / 1000`) để khớp phân vị logistics Olist trước khi chấm điểm, tránh lệch phân phối mô hình.

### Kết quả đánh giá trên tập kiểm thử (19.294 đơn)
| Chỉ số | Giá trị |
| :--- | :--- |
| Tỷ lệ giao trễ thực tế tập test | `3,49%` |
| ROC-AUC (`LogisticRegression` — chọn tốt nhất trong 3 thuật toán so với `HistGradientBoosting` `0,6354` và `RandomForest` `0,6216`) | `0,7106` |
| Số đơn trễ thật trong **Top-20 mô hình** | `3 / 20` |
| Số đơn trễ thật trong **Top-20 baseline (hạn giao ngắn nhất)** | `6 / 20` |
| Ngưỡng phân mức mặc định (có thể chỉnh động tại `/ml_settings.php`) | Cao >= `9,76%`; Trung bình >= `8,19%` |

- **Các mức cấu hình nhanh trong `/ml_settings.php`:** Mặc định Olist (`9,76% / 8,19%`), Cân bằng (`12% / 8%`), Cao điểm cuối năm (`16% / 11%`).
- **Phân tích 1 ca dự báo đúng:** Đơn `90674f59a21207f91a7387785c66f340` (đặt `2018-08-14`, hạn `2018-08-24`, giá `1.999,98`, phí vận chuyển cao `225,71`, hẹn 10 ngày) được mô hình chấm điểm nguy cơ cao `94,23%` và thực tế giao ngày `2018-08-25` (trễ 1 ngày).
- **Phân tích 1 ca dự báo chưa đạt:** Đơn `076d1555fb53a89b0ef4d529e527a0f6` (đặt `2018-07-30`, hạn `2018-08-14`, giá trị lớn `2.338,08`, phí vận chuyển rất cao `375,28`, hẹn 15 ngày) bị mô hình chấm `98,65%` nhưng thực tế giao sớm 6 ngày vào `2018-08-08`. Nguyên nhân do chỉ sử dụng 5 đặc trưng lúc đặt hàng, chưa có dữ liệu khoảng cách địa lý hay năng lực đơn vị vận chuyển.

## 4. Yêu cầu môi trường và cài đặt từ đầu

### Bước 0: Chuẩn bị môi trường Linux (bỏ qua nếu đã dùng Ubuntu/Linux)
- **Trên Windows 10/11:** Mở PowerShell (Run as Administrator), chạy lệnh sau rồi khởi động lại máy để tạo môi trường Ubuntu (WSL2):
```powershell
wsl --install -d Ubuntu
```
- **Yêu cầu tối thiểu:** Ubuntu 22.04 trở lên (tương thích tốt với PHP 8.1+, MySQL 8.0+, Python 3.10+).

### Bước 1: Cài các gói hệ thống
Mở Terminal trên Ubuntu và chạy:
```bash
sudo apt update
sudo apt install -y git php-cli php-mysql php-curl php-mbstring mysql-server python3 python3-venv curl gzip
```

### Bước 2: Tải mã nguồn từ GitHub
```bash
git clone https://github.com/tuanpa06/PTPMMNM---KHMT-18-01---NHOM-12.git
cd PTPMMNM---KHMT-18-01---NHOM-12
```

### Bước 3: Dựng CSDL, migrate v2, tài khoản mẫu, tải dữ liệu Olist và huấn luyện mô hình
```bash
chmod +x scripts/*.sh tests/integration_test.py
./scripts/setup.sh
```
> **Lưu ý khi nâng cấp từ `v1.0.0` (đã có CSDL cũ):** Chạy lần lượt 2 lệnh migrate sau trước khi mở web:
> ```bash
> php database/migrate_v2.php
> php database/migrate_v2_1.php
> ```

### Bước 4: Khởi động hệ thống, nạp dữ liệu demo (tùy chọn) và kiểm thử tự động
- Khởi động đồng thời Web PHP (cổng `8080`), dịch vụ Python ML (cổng `8000`) và Trang độc lập (cổng `9000`):
```bash
./scripts/start.sh
```
- Mở một Terminal khác trong cùng thư mục để chạy kiểm thử tích hợp PHP – Python (7/7 PASS):
```bash
./scripts/test.sh
```
- *(Tùy chọn)* Khi dịch vụ Python ML đang chạy ở cổng `8000`, nạp thêm bộ dữ liệu demo gồm 45 vận đơn và 5 yêu cầu hỗ trợ mẫu:
```bash
php database/seed_demo_v2.php
```

## 5. Tài khoản mẫu & Điểm cuối API
Trang đăng nhập `/login.php` không hiển thị sẵn mật khẩu/nút điền nhanh và tự điều hướng theo vai trò (`customer` vào `/customer_orders.php`, `leader`/`staff` vào `/dashboard.php`).

| Vai trò | Tài khoản / Mật khẩu | Phạm vi chính |
| :--- | :--- | :--- |
| Quản trị điều phối (`leader`) | `leader` / `leader123` | Toàn quyền vận hành, phân công, cấu hình ML, quản lý nhân sự |
| Nhân viên vận hành (`staff`) | `staff1` / `staff123`, `staff2` / `staff123` | Xem vận đơn, ghi chú, xử lý hỗ trợ và cập nhật đơn được giao |
| Khách hàng (`customer`) | `customer1` / `customer123`, `customer2` / `customer123` | Tạo vận đơn, in phiếu gửi, theo dõi đơn và gửi yêu cầu giục giao |

- **Đường dẫn chính:**
  - Cổng khách hàng (công khai): `http://127.0.0.1:8080/portal.php` (hoặc `http://127.0.0.1:8080/`)
  - Đăng nhập hệ thống: `http://127.0.0.1:8080/login.php`
  - Trang quản trị độc lập gọi API: `http://127.0.0.1:9000`
- **API & Tệp mẫu:**
  - `GET http://127.0.0.1:8080/api/watchlist.php` (chỉ đọc, hỗ trợ `?risk_level=high&overdue_only=1&limit=50`)
  - `POST http://127.0.0.1:8080/api/ml_simulate.php` (thử nghiệm tính điểm rủi ro What-if từ `/ml_settings.php`)
  - Python ML (`http://127.0.0.1:8000`): `GET /health`, `GET /model-info`, `POST /predict`
  - Tệp CSV mẫu kiểm thử: `data/sample_orders.csv` (có thể tải mẫu VNĐ trực tiếp tại `/import.php?download_sample=1`)

## 6. Cấu trúc thư mục chính
```text
├── config/                  # Cấu hình mẫu (config.example.php)
├── data/                    # CSV mẫu (sample_orders.csv) & đơn tách nghiệp vụ
├── database/                # schema.sql, seed.php, migrate_v2.php, migrate_v2_1.php, seed_demo_v2.php
├── demo-external/           # Trang HTML/JS độc lập gọi API chỉ đọc
├── php-app/
│   ├── public/              # Cổng khách hàng, vận hành, quản trị & api/ (watchlist.php, ml_simulate.php)
│   ├── src/                 # db.php, auth.php, order_service.php, ml_client.php, settings_service.php, geo_data.php
│   └── views/               # layout.php (quản trị) và portal_layout.php (khách hàng)
├── python-service/          # train.py, app.py, requirements.txt và model/metrics.json
├── scripts/                 # setup.sh, start.sh, test.sh vận hành trên Linux
└── tests/                   # integration_test.py kiểm thử tự động PHP - Python
```

## 7. Giấy phép
Mã nguồn phát hành theo giấy phép **MIT** (xem tệp `LICENSE`). Bộ dữ liệu Olist tuân theo giấy phép **CC BY-NC-SA 4.0**.
