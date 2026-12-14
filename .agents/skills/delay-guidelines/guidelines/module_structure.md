# Cấu trúc module và tên file

- Thư mục chuẩn: `models/`, `views/`, `controllers/`, `data/`, `security/`, `static/`,
  `i18n/`, và tuỳ chọn `wizard/`, `report/`, `tests/`.
- Mỗi file một class model, đặt theo tên model với dấu chấm thành gạch dưới
  (`delivery_delay_event.py`), kể cả khi model chỉ `_inherit` (`stock_picking.py`).
- Hậu tố: view backend `*_views.xml`, trang portal `*_templates.xml`, menu tuỳ chọn
  `*_menus.xml`, dữ liệu `*_data.xml`, demo `*_demo.xml`, wizard `<transient>.py` +
  `<transient>_views.xml`.
- Báo cáo thống kê (SQL view): `<model>_report.py` + `<model>_report_views.xml`.
- Bảo mật: dòng quyền truy cập trong `security/` theo định dạng của phiên bản Odoo
  (xem [Xác nhận API theo phiên bản Odoo](versions.md#xác-nhận-api-theo-phiên-bản-odoo));
  nhóm và record khác trong `security/<module>_security.xml`.
- Controller đặt theo tính năng (`carrier_webhook.py`), hoặc theo tên module được mở
  rộng (`portal.py`).
- Tên file và thư mục là định danh Python: chữ thường `[a-z0-9_]`.
- Mỗi module có `README.md` ngắn (mục đích, phụ thuộc, cấu hình) và
  `static/description/icon.png`.
- XML id: view `<model>_view_<type>` (`form`/`list`/`search`), action `<model>_action`,
  menu `<model>_menu`, nhóm `<module>_group_<name>`.
- Class CSS trong view và template có tiền tố `o_delivery_delay_`.
- Một test mỗi chủ đề: `test_delay_definition.py`, `test_overdue_search.py`,
  `test_webhook.py`, ... và import từng file trong `tests/__init__.py`.
