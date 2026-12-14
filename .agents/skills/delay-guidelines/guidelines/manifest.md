# Manifest và phụ thuộc

- `name` bắt buộc; `version` theo dạng Odoo `<phiên bản Odoo>.<major>.<minor>.<patch>`
  (ví dụ `19.0.1.0.0`). Tăng phiên bản và ghi `CHANGELOG.md` khi phát hành.
- `depends` liệt kê mọi module có dùng tính năng hoặc tài nguyên, chỉ phụ thuộc trực
  tiếp. Không liệt kê `base`.
- `license` đặt có chủ đích cho **mọi** module và khớp với `LICENSE` ở gốc repo (xem
  skill `delay-open-source`).
- `data` luôn được cài hoặc cập nhật; `demo` chỉ nạp ở chế độ demo. Giữ đúng thứ tự
  nạp (record phụ thuộc đứng trước).
- `auto_install` chỉ cho module "nối" (bridge), nạp tự động khi phụ thuộc đã có.
- `application` là `True` chỉ với ứng dụng đầy đủ, không phải module kỹ thuật.
- Thư viện Python ngoài Odoo khai báo trong `external_dependencies`
  (`{'python': [...]}`) và ghim phiên bản trong `requirements.txt`. Mỗi thư viện mới
  phải có giấy phép tương thích với giấy phép của dự án.
- Không phụ thuộc module Enterprise.
- `assets` khai báo cách nạp file tĩnh vào bundle; không đăng ký asset ở chỗ khác.
