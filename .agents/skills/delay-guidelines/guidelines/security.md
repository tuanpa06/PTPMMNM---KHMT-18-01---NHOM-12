# Phân quyền và portal

Nhóm đề xuất (trong `security/delivery_delay_tracking_security.xml`):

| Nhóm | Quyền |
| --- | --- |
| `group_delivery_delay_user` | đọc dashboard, cảnh báo và dự báo |
| `group_delivery_delay_manager` | cấu hình ngưỡng, dung sai, quản lý model dự báo, xem metrics |

- Khai báo quyền truy cập đúng định dạng của phiên bản Odoo đang dùng
  (`ir.model.access.csv` + `ir.rule` ở bản cũ, `ir.access.csv` ở master): xác nhận ở
  checkout. Mặc định từ chối: model không có dòng quyền thì không ai truy cập được.
- Model có `company_id` cần quy tắc giới hạn theo công ty.
- Không cấp `create`/`write`/`unlink` cho `base.group_portal` hay `base.group_public`.
- **Portal** chỉ trả cho khách các picking của chính họ và chỉ các field cần: trạng thái,
  ngày giao dự kiến, hãng, mã vận đơn. **Không** trả `risk_score`, `reasons`, `features`,
  tên model hay dữ liệu của khách khác. Kiểm tra quyền bằng cơ chế token/kiểm tra truy cập
  tài liệu của portal, không tự so `partner_id` rồi `sudo()`.
- Method public trên model gọi được từ xa với tham số do kẻ tấn công chọn. Mặc định đặt
  tên có `_`; chỉ để public khi thật sự là API và có kiểm tra tham số.
- Domain dựng từ dữ liệu người dùng nhập dùng `Domain` hoặc whitelist, không nối chuỗi.
- SQL thô (`cr.execute`) dùng tham số hoặc `odoo.tools.SQL`, không f-string.

Kiểm tra an toàn đầy đủ: skill `delay-security`.
