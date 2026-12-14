# Mô hình dữ liệu

Mở rộng `stock.picking` (một file `stock_picking.py`, `_inherit`):

| Field | Loại | Ghi chú |
| --- | --- | --- |
| `promised_date` | Datetime, compute, store | phụ thuộc ngày cam kết của đơn bán, `date_deadline`, `scheduled_date` |
| `is_delivered_late` | Boolean, compute, store | chỉ phụ thuộc dữ liệu, xem [Không lưu field phụ thuộc thời điểm hiện tại](delay_definition.md#không-lưu-field-phụ-thuộc-thời-điểm-hiện-tại) |
| `delay_hours` | Float, compute, store | chỉ khi `done` |
| `is_overdue` | Boolean, compute, search | không lưu |
| `delay_risk_score` | Float, compute | điểm của dự báo mới nhất; không lưu rời rạc ở hai nơi |
| `delay_risk_level` | Selection `low/medium/high` | suy ra từ điểm và ngưỡng cấu hình |

Model mới (tên số ít, tiền tố theo module):

```
delivery.delay.event        # picking_id, event_time, status, source, external_ref
delivery.delay.prediction   # picking_id, model_id, predicted_at, risk_score, features,
                            # reasons, actual_late (điền khi giao xong, để đo lại mô hình)
delivery.delay.model        # name, version, algorithm, feature_names, coefficients (Json),
                            # intercept, metrics (Json), trained_at, active, company_id
```

- `picking_id` trên `event` và `prediction`: `required=True`, `ondelete='cascade'`,
  `index=True`.
- Chỉ index cột vừa được lọc nhiều vừa chọn lọc: `(picking_id, predicted_at)`, `event_time`.
  Không index cột ít giá trị như `state` hay boolean: tốn chỗ và làm chậm ghi.
- Mỗi picking có nhiều lần dự báo theo thời gian. "Dự báo mới nhất" lấy bằng
  `order='predicted_at desc, id desc'`: `_order` luôn kết thúc bằng field duy nhất.
- `company_id` có trên `prediction` và `model`, thêm `_check_company`.
- `features` và `reasons` là `fields.Json` để mô hình đổi feature mà không đổi schema.
  Không đưa dữ liệu cá nhân của khách vào đó.
- Ràng buộc "chỉ một model `active` mỗi công ty": dùng cơ chế unique index đúng với
  phiên bản Odoo đang dùng (kiểm tra ở checkout).
- Quan hệ: hậu tố `_id` cho `Many2one`, `_ids` cho `One2many`/`Many2many`.
- Nhóm quyền cho field nhạy cảm bằng thuộc tính `groups` (khoá bí mật của hãng vận
  chuyển: `groups="base.group_system"`).
