# Bộ Skill cho hệ thống theo dõi và dự báo đơn giao trễ

Thư mục này chứa bộ Skill giúp AI agent phát triển đề tài **"Xây dựng hệ thống
theo dõi và dự báo đơn giao trễ"** trên nền Odoo Community, theo cách làm của một
dự án mã nguồn mở. Cấu trúc và định dạng theo bộ skill mẫu của Odoo
(`odoo-guidelines`, `odoo-review`, `odoo-security`, `odoo-git`,
`odoo-stable-policy`, `odoo-web-guidelines`) và theo chuẩn https://agentskills.io.

Skill là tài liệu có cấu trúc, giúp agent làm đúng ngay từ lần đầu, ít phải đoán.

## Các skill

| Skill | Dùng khi |
| --- | --- |
| `delay-guidelines` | viết hoặc review mọi file của addon (Python, XML, dữ liệu, bảo mật, test) ngoài `static/` |
| `delay-web-guidelines` | viết hoặc review JavaScript, Owl, SCSS dưới `static/` |
| `delay-review` | review một diff, commit, PR hoặc module |
| `delay-security` | kiểm tra an toàn: quyền truy cập, `sudo`, SQL, webhook, mô hình dự báo |
| `delay-git` | viết commit, đặt tên nhánh, mở PR |
| `delay-release-policy` | sửa lỗi trên phiên bản đã phát hành của dự án |
| `delay-open-source` | tệp gốc repo, giấy phép, CI, cách đón người đóng góp |

## Cài đặt

Sao chép nội dung thư mục này vào đúng chỗ của agent đang dùng (Claude Code,
Copilot CLI, Codex, OpenCode, ...). Vị trí thường gặp là `.agents/skills/` hoặc
`.claude/skills/` ở gốc thư mục chạy agent. Có thể cài toàn cục, xem tài liệu
của agent.

Các skill tham chiếu lẫn nhau nên **phải cài đủ cả bộ**. Nếu máy đã có bộ skill
`odoo-*` gốc, hãy cài cùng: bộ này chỉ bổ sung phần đặc thù giao hàng và dự báo.

## Sử dụng

Cài xong, khởi động lại phiên agent. Agent tự đọc skill phù hợp, ví dụ yêu cầu
_"Hãy review code này"_ sẽ kích hoạt `delay-review`.
