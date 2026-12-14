---
name: delay-open-source
description: >-
  Open-source hygiene for the delivery delay repository: root files (README,
  LICENSE, CONTRIBUTING, CODE_OF_CONDUCT, SECURITY, CHANGELOG), license choice
  and dependency compatibility, CI, versioning, i18n, issue and PR templates,
  and welcoming outside contributors. Use when creating or changing the
  repository layout, choosing a license, adding a dependency, setting up CI,
  or preparing a release.
---

# Chuẩn mã nguồn mở cho repository

Repository phải cho **người lạ cài, chạy và đóng góp** mà không cần hỏi nhóm. Kiểm tra bằng
cách làm theo README trên một máy sạch.

## Tệp gốc bắt buộc

```
README.md            # mục tiêu, ảnh chụp (từ dữ liệu giả lập), sơ đồ module, cài đặt, chạy test, giấy phép
LICENSE              # văn bản đầy đủ của giấy phép đã chọn
CONTRIBUTING.md      # fork, đặt tên nhánh, chạy test, quy ước commit, quy trình review
CODE_OF_CONDUCT.md
SECURITY.md          # cách báo lỗ hổng riêng tư, không qua issue công khai
CHANGELOG.md         # theo từng phiên bản, ghi thay đổi người dùng thấy
requirements.txt     # phụ thuộc Python ngoài Odoo, ghim phiên bản
docker-compose.yml   # dựng Odoo + PostgreSQL để chạy thử bằng một lệnh
ruff.toml  .pre-commit-config.yaml
.github/ISSUE_TEMPLATE/  .github/pull_request_template.md  .github/workflows/ci.yml
```

## Giấy phép

- Chọn **có chủ đích** một giấy phép, ghi trong `LICENSE` và trường `license` của `__manifest__.py`
  của **mọi** module, bảo đảm hai nơi khớp nhau. `LGPL-3` phù hợp với addon Odoo; `AGPL-3` là lựa
  chọn của cộng đồng OCA. Nhóm quyết định và nêu lý do trong README.
- Với mỗi thư viện phụ thuộc mới (Python, JS), kiểm tra giấy phép tương thích với giấy phép của dự
  án và ghi lại. Không thêm thư viện không rõ giấy phép.
- **Không dùng mã Odoo Enterprise** (proprietary) hay phụ thuộc module Enterprise. Không chép mã từ
  nguồn không rõ giấy phép hay từ câu trả lời trên mạng mà không kiểm giấy phép.
- Giữ nguyên thông báo bản quyền của mã gốc khi dùng lại. Dữ liệu, ảnh, font bên thứ ba nêu nguồn và
  giấy phép.

## CI

- GitHub Actions (hoặc tương đương): dựng PostgreSQL, **cài module trên database mới**, chạy test
  `--test-tags /delivery_delay_tracking,/delivery_delay_prediction,...`, chạy `ruff` hoặc `pre-commit`.
- Kiểm tra số test thực chạy (dòng `... of N tests`), không chỉ "không lỗi".
- Có job cập nhật (`-u`) trên database đã có dữ liệu từ phiên bản trước khi phát hành.
- CI đỏ thì không merge. Không để lộ bí mật trong log CI.

## Phiên bản và phát hành

- Phiên bản module theo dạng Odoo (`19.0.1.0.0`). Tăng phiên bản, cập nhật `CHANGELOG.md`, gắn thẻ
  `v1.0.0` khi phát hành. Chính sách sau phát hành: `../delay-release-policy/SKILL.md`.
- Bản dịch: tạo và cập nhật `i18n/*.pot` và `vi.po` cho từng module.

## Đón người đóng góp

- `CONTRIBUTING.md` nêu cách dựng môi trường (docker-compose), chạy test, quy ước commit và PR (trỏ
  `../delay-git/SKILL.md`), và cách chọn việc.
- Gắn nhãn issue `good first issue` và `help wanted` cho việc nhỏ, mô tả đủ để làm.
- Trả lời issue và PR đầu tiên của người ngoài bằng thái độ tích cực và hướng dẫn cụ thể, không phán xét.
- Lỗ hổng bảo mật báo theo `SECURITY.md`, không công khai trước khi có bản sửa.

## Trước khi công khai repository

- [ ] Không có bí mật, token, chuỗi kết nối trong lịch sử git (nếu có: thu hồi, không chỉ xoá commit).
- [ ] Dữ liệu mẫu và ảnh chụp ẩn danh, dữ liệu giả lập có gắn nhãn.
- [ ] `LICENSE`, `license` trong manifest, README nhất quán.
- [ ] Làm theo README trên máy sạch cài được và test chạy được.
