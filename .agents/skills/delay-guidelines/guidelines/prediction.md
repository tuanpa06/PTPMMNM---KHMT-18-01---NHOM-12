# Chỉ dùng feature biết trước lúc dự báo

Mọi feature phải **tồn tại tại thời điểm dự báo**. Kiểm tra bằng câu hỏi: "Nếu chạy dự
báo lúc 08:00 hôm qua, giá trị này đã biết chưa?". Nếu chưa, đó là rò rỉ dữ liệu: mô
hình trông rất tốt khi huấn luyện và vô dụng khi chạy thật.

Feature hợp lệ (chọn theo dữ liệu có thật):

- Lead time (hạn hẹn trừ lúc xác nhận), thứ trong tuần, giờ trong ngày.
- Hãng vận chuyển, kho xuất, loại phiếu, vùng nhận hàng (mã hoá thành nhóm, không phải
  địa chỉ cụ thể).
- Tổng khối lượng, số dòng hàng, cờ backorder, số lần đổi ngày hẹn.
- Tỷ lệ trễ lịch sử của hãng và vùng, tính trên dữ liệu **trước thời điểm dự báo**
  (cửa sổ trượt, ví dụ 90 ngày), không tính trên toàn bộ tập dữ liệu.
- Số sự kiện vận chuyển đã nhận, thời gian từ sự kiện cuối.

Không dùng: `date_done`, trạng thái cuối, thời gian giao thực tế, hoặc tỷ lệ trễ tính cả
những đơn xảy ra sau đơn đang xét.

Mỗi lần dự báo lưu `features` đã dùng (ảnh chụp tại thời điểm đó) để huấn luyện lại và
truy vết.

# Huấn luyện ngoài Odoo, suy luận bằng Python thuần

- **Huấn luyện chạy ngoài Odoo** (`scripts/train_delay_model.py`): đọc dữ liệu từ CSV
  xuất hoặc API ngoài, huấn luyện bằng scikit-learn, ghi ra **JSON** (hệ số, intercept,
  danh sách feature, phép chuẩn hoá, metrics). Worker Odoo không bao giờ huấn luyện
  trong một request.
- **Suy luận chạy trong Odoo** bằng Python thuần, đọc từ `delivery.delay.model`. Với
  hồi quy logistic chỉ cần tổng có trọng số và sigmoid, không cần numpy:

```python
def _predict_score(self, features):
    self.ensure_one()
    z = self.intercept + sum(
        self.coefficients.get(name, 0.0) * features.get(name, 0.0)
        for name in self.feature_names
    )
    z = max(-30.0, min(30.0, z))    # tránh tràn số của exp
    return 1.0 / (1.0 + math.exp(-z))
```

- **Cấm `pickle`, `joblib.load` trên file không tin cậy, `eval`, `exec`.** Nạp một file
  pickle là chạy mã tuỳ ý. Cần mô hình cây hay boosting: xuất sang ONNX, dùng
  `onnxruntime` trong module riêng `delivery_delay_ml` khai báo ở `external_dependencies`.
- Phép chuẩn hoá nằm **trong file JSON của mô hình**, để huấn luyện và suy luận dùng chung
  một phép biến đổi.
- Chỉ nhóm quản lý được tải file mô hình lên; kiểm kích thước và schema JSON trước khi lưu.

## Vì sao

Giữ Odoo nhẹ và an toàn, cài được ở nơi không có thư viện ML, và người khác tái hiện
kết quả bằng một script công khai.

# Baseline, phiên bản và fallback

- Luôn có **baseline đơn giản** để so sánh và để chạy khi chưa có mô hình: điểm = tỷ lệ
  trễ lịch sử theo (hãng, vùng) trong 90 ngày, có làm mượt khi ít mẫu.
- Mỗi `delivery.delay.model` có `version`, `trained_at`, `metrics`; mỗi `prediction` ghi
  `model_id`. Không ghi đè hệ số của model đang `active`: tạo bản mới rồi kích hoạt.
- Ngưỡng `medium` và `high` là cấu hình (mặc định 0.4 và 0.7, **chưa hiệu chỉnh**, ghi rõ
  điều này), không hard-code.
- Fallback: không có model `active` hoặc thiếu feature bắt buộc thì dùng baseline và ghi
  `reasons` là "baseline". Không raise lỗi làm hỏng cron hay form picking.
- Mỗi dự báo có `reasons`: 2 đến 3 feature đóng góp nhiều nhất (với hồi quy logistic là
  `hệ số x giá trị`), để người dùng hiểu vì sao đơn bị cảnh báo.

# Đánh giá mô hình trung thực

- Tách tập kiểm tra **theo thời gian** (huấn luyện trên quá khứ, kiểm tra trên giai
  đoạn sau), không xáo ngẫu nhiên.
- Dữ liệu giao trễ thường mất cân bằng: không báo "accuracy" một mình. Báo precision,
  recall, F1 của lớp "trễ", AUC, và so với baseline. Mô hình không thắng baseline thì
  nói thẳng.
- Báo cỡ mẫu, khoảng thời gian dữ liệu, tỷ lệ trễ thực của tập kiểm tra.
- Mỗi con số trong README hay báo cáo đến từ một lần chạy lặp lại được (lệnh, seed,
  commit).
- Sau khi triển khai, đo lại bằng `actual_late` điền trên dự báo đã có kết quả; hiển thị
  trên dashboard để biết mô hình có xuống cấp.
