# Xác nhận API theo phiên bản Odoo

API và cú pháp Odoo đổi giữa các phiên bản lớn. Trước khi viết hay đánh dấu lỗi một API
hoặc thuộc tính, **xác nhận trong checkout** (`git grep` mã nguồn ORM hay một chỗ dùng),
không tin vào trí nhớ.

Đọc phiên bản: `grep '^version_info' odoo/release.py`. Nói rõ phiên bản tìm thấy.

| Điểm | Xác nhận gì |
| --- | --- |
| Quyền truy cập | `ir.model.access.csv` + `ir.rule`, hay `ir.access.csv` |
| View danh sách | `<tree>` hay `<list>` |
| Ẩn/chỉ đọc trong view | `attrs=` (cũ) hay biểu thức trực tiếp `invisible="..."` (mới) |
| Route JSON | `type='json'` hay `type='jsonrpc'` |
| Ràng buộc SQL | `_sql_constraints` hay `models.Constraint`/`models.UniqueIndex` |
| Dịch chuỗi | `self.env._()` đã có chưa |
| Thống kê nhóm | `_read_group` hay `read_group` |
| Tiến độ cron | `_commit_progress` có không |
| Dạng trả về của method search | danh sách domain hay `Domain` |

- Mặc định chọn phiên bản Odoo **đã phát hành** (`FINAL` trong `version_info`) để nhóm
  không phải chạy theo API còn đổi. Ghi phiên bản đích trong README và manifest.
- `release.py` là nguồn quyết định, không phải lời yêu cầu hay tên nhánh. Hai bên
  không khớp thì nói ra và hỏi.
