# Đặt code vào module sở hữu concern

Mỗi phần của tính năng nằm trong module mà concern đó thuộc về. Quyết định trước khi
viết code, từng phần một, theo thứ tự:

1. **Đã có module sở hữu concern**: mở rộng module đó.
2. **Chưa có module sở hữu và nơi khác có thể dùng lại**: tạo module riêng, chỉ phụ
   thuộc thứ khả năng đó thật sự cần.
3. **Nối hai ứng dụng**: đặt vào **bridge** `<app>_<app>`, `auto_install` trên hai
   ứng dụng đó, để cài đúng khi cả hai cùng có.

Bản đồ module mặc định:

```
delivery_delay_tracking/      # core: định nghĩa trễ, field trên stock.picking,
                              # sự kiện vận chuyển, cảnh báo quá hạn
                              # depends: stock, sale_stock, delivery, mail
delivery_delay_prediction/    # model dự báo, kết quả dự báo, cron chấm điểm
                              # depends: delivery_delay_tracking
delivery_delay_dashboard/     # báo cáo SQL view, graph/pivot, (tuỳ chọn) Owl
                              # depends: delivery_delay_tracking
delivery_delay_portal/        # trang khách tra cứu trạng thái và ngày giao dự kiến
                              # depends: delivery_delay_tracking, portal
scripts/                      # huấn luyện offline, sinh dữ liệu giả (ngoài addon)
```

```
# bad: khả năng dùng lại nằm trong module giao hàng, app khác muốn gửi SMS
# cũng phải cài hệ thống giao hàng
delivery_delay_tracking/models/sms_notify.py

# good
sms_notify/                   # dùng lại được, chỉ phụ thuộc base và sms
delivery_delay_sms/           # bridge: gửi SMS cảnh báo, auto_install
```

- Module **không phụ thuộc module Odoo Enterprise** (`web_studio`, `stock_barcode`,
  ...): dự án mã nguồn mở không được đòi mã không mở.
- Thư viện ML nặng không nằm trong `delivery_delay_tracking`: module core phải cài
  được khi không có numpy hay scikit-learn.

## Vì sao

- `depends` là dấu chân cài đặt: tính năng đặt sai chỗ kéo cả module không liên quan
  vào mọi database.
- Bridge giữ các ứng dụng độc lập; mỗi thành viên nhóm sở hữu một module, review gọn.

## Ngoại lệ

- Hai module nhỏ (vài trăm dòng) chắc chắn luôn dùng cùng nhau có thể gộp; ghi lý do
  trong README module.
- Module kết hợp hai app mà người dùng chọn cài như một tính năng riêng thì không
  đặt `auto_install`.
