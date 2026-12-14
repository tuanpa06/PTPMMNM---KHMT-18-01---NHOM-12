# Quy ước Python

- PEP 8; `ruff.toml` ở gốc repo là chuẩn của những gì được kiểm tra.
- Import bốn nhóm, mỗi nhóm xếp theo alphabet: (1) thư viện chuẩn, (2) thư viện ngoài,
  (3) submodule `odoo` (`from odoo import api, fields, models`), (4) `odoo.addons.*`
  (hiếm, chỉ khi cần).
- Tên model `_name`: dạng chấm, tiền tố theo module, **số ít**
  (`delivery.delay.prediction`, không phải `...predictions`).
- Biến giữ class model viết PascalCase (`Picking = self.env['stock.picking']`). Biến
  giữ id hoặc danh sách id có hậu tố `_id`/`_ids`.
- Mẫu tên method: compute `_compute_<field>`, search `_search_<field>`, default
  `_default_<field>`, constraint `_check_<name>`, hành động từ nút `action_*` (bắt đầu
  bằng `self.ensure_one()` khi cần một bản ghi), tác vụ cron `_cron_<name>`.
- Thứ tự thân model: thuộc tính riêng (`_name`, `_description`, `_inherit`) → default →
  field → index/constraint → compute/search → `@api.constrains` → ghi đè CRUD → action
  → method nghiệp vụ khác.
- Method bắt đầu bằng `_` theo mặc định; chỉ để public khi thật sự là API (xem
  [Phân quyền và portal](security.md#phân-quyền-và-portal)).

## Dịch chuỗi

Chỉ dịch **chuỗi tĩnh**, truyền giá trị làm tham số:

```python
# good
raise UserError(self.env._("Record %s cannot be modified", record.display_name))

# bad: định dạng trước khi tra bản dịch
raise UserError(self.env._("Record %s cannot be modified" % record.display_name))
```

- Không gọi dịch ở cấp module hay class (chạy lúc import, chưa biết ngôn ngữ).
- Giá trị của field dịch bằng cờ `translate`, không dùng `_()`.
- Dấu câu ASCII trong comment, docstring và thông báo (xem skill `delay-git` cho commit).
- Không comment điều mà code đã tự nói. Chỉ comment khi cần nêu một lý do mà code không
  thể hiện được: một ngoại lệ do yêu cầu, một `sudo()`, một `csrf=False`.
