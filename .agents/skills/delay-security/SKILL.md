---
name: delay-security
description: >-
  Security audit of the delivery delay addons: access control and portal
  exposure, sudo, SQL and domain injection, carrier webhooks (signature, CSRF,
  replay), loading prediction models (no pickle/eval), secrets, anonymized
  demo data. Use when auditing an addon, or judging whether a construct (a
  sudo, a route, a model upload) is safe.
---

# Kiểm tra an toàn addon giao hàng trễ

Kiểm tra theo cách đặc thù của Odoo mà quyền truy cập và injection bị hỏng, cộng các điểm
riêng của đề tài: webhook từ bên ngoài, nạp mô hình dự báo, dữ liệu khách hàng. Khi một
tính năng cần nhiều quyền hơn quy tắc cho, nó được **tối thiểu, trong phạm vi hẹp nhất,
kèm comment nêu lý do**; mở rộng âm thầm (`sudo()` trần, nới dòng quyền) là một phát hiện.

Phần chung của Odoo (field `groups`, method public, SQL, domain, XSS, `eval`, timing attack)
còn ở skill `odoo-security` nếu đã cài; skill này nhắc các điểm quan trọng nhất và thêm điểm riêng.

## Quy trình

- Xem lại file `security/` theo [Quyền truy cập](#quyền-truy-cập).
- Quét addon theo mọi mẫu trong bảng; mỗi lần khớp đối chiếu với mục tương ứng. Khớp chưa
  phải phát hiện; mục nói điều gì làm nó thành phát hiện.
- Báo cáo từng phát hiện với mức độ, file và dòng, cách sửa tối thiểu.

Kiểm tra xong khi mọi mẫu đã quét và mọi lần khớp đã đánh giá.

| Quét | Đối chiếu |
| --- | --- |
| `sudo(`, `with_user(`, `with_company(` | [Không sudo thừa](#không-sudo-thừa) |
| `cr.execute`, `SQL(`, f-string hay `%` gần SQL | [SQL tham số hoá](#sql-tham-số-hoá) |
| `@http.route(` | [Webhook và route](#webhook-và-route) |
| `pickle`, `joblib`, `eval(`, `exec(`, `safe_eval`, `yaml.load` | [Nạp mô hình dự báo](#nạp-mô-hình-dự-báo) |
| field chứa khoá, token, secret | [Bí mật](#bí-mật) |
| method public (không `_`) | [Method public](#method-public) |
| trang portal, template khách thấy | [Portal](#portal) |
| file `demo`, CSV, ảnh trong repo | [Dữ liệu mẫu](#dữ-liệu-mẫu) |
| `==` so khớp chữ ký, token | [Webhook và route](#webhook-và-route) |

## Quyền truy cập

Cách khai báo quyền theo phiên bản Odoo: xem `../delay-guidelines/guidelines/security.md`.
Kiểm tra với góc nhìn kẻ tấn công:

- Gắn cờ mọi quyền `create`/`write`/`unlink` cấp cho `base.group_everyone`, `base.group_portal`,
  `base.group_public`; xem kỹ cả `read` trên model chứa dữ liệu khách hay dữ liệu kinh doanh.
- Dòng quyền không nhóm (restriction) chỉ che một số thao tác thì các thao tác còn lại do
  dòng quyền có nhóm quyết định. Phủ **tất cả** thao tác cần hạn chế.
- Model đa công ty cần dòng hạn chế theo công ty.
- Hàm `create` kiểm tra `vals` trước `super().create()` có thể bị vượt qua bằng khoá
  `default_<field>` của context hay `ir.default`; đặt kiểm tra ở `_prepare_create_values`
  hoặc kiểm tra kết quả sau khi tạo (nếu lỗi truyền ra ngoài giao dịch).

## Không sudo thừa

`sudo()` là rủi ro hàng đầu; xem hai lần, nhất là trong controller và method public. Không
dùng nó để che lỗi quyền. Với mỗi `sudo()`, xác nhận **không có** thứ do kẻ tấn công chọn:
đọc model/bản ghi/field tuỳ ý, tạo model/giá trị tuỳ ý, ghi model/bản ghi/giá trị tuỳ ý.

## SQL tham số hoá

- Dùng ORM (`search`, `_read_group`) khi có thể; SQL thô bỏ qua kiểm tra quyền, dịch và `active`.
- Phải viết SQL thì **không** nối bằng `+`, `%`, `.format`, f-string. Truyền giá trị làm
  tham số hoặc dùng `odoo.tools.SQL`. Tên bảng/cột động dùng `SQL.identifier(...)` và
  không bao giờ đưa vào dữ liệu người dùng nhập thô.
- Truy vấn cho báo cáo (SQL view) dựng bằng `SQL(...)` và chỉ chứa hằng số của module.

## Webhook và route

- Webhook là `auth='public'`: không gì được tin trước khi **kiểm chữ ký** (HMAC) trên body
  thô, so bằng `hmac.compare_digest`.
- `csrf=False` chỉ cho route đã có xác thực chữ ký, kèm comment lý do.
- Chống phát lại: có dấu thời gian trong chữ ký và từ chối quá cũ, và/hoặc mã sự kiện duy
  nhất, ghi một lần.
- Chỉ nhận trường trong whitelist, giới hạn kích thước body, không để dữ liệu hãng chọn
  model, bản ghi hay field cần ghi.
- Thông báo lỗi không tiết lộ carrier nào tồn tại hay vì sao chữ ký sai.
- Route cho người dùng đăng nhập dùng `auth='user'` và phương thức `POST` cho thao tác thay đổi dữ liệu.

## Nạp mô hình dự báo

- **Cấm `pickle`**, `joblib.load`/`numpy.load(allow_pickle=True)` trên file không tin cậy, `eval`,
  `exec`, `yaml.load` không `safe_load`: nạp file là chạy mã tuỳ ý.
- Mô hình là JSON có schema (kiểm kiểu, kích thước, tên feature) hoặc ONNX từ nguồn đã kiểm.
- Chỉ nhóm quản lý được tải mô hình lên, ghi lại ai tải, phiên bản nào.
- Không dùng `getattr`/`setattr` với tên do dữ liệu mô hình chọn.

## Bí mật

- Khoá webhook, token API: `groups="base.group_system"` (hoặc `groups=fields.NO_ACCESS` để
  ẩn với tất cả); một field token trên model có dòng quyền rộng đọc được qua `search_read`.
- Không có bí mật trong git, log, demo, ảnh chụp. Lộ rồi thì **thu hồi**, không chỉ xoá commit.
- Field `related` đi qua nhiều model mặc định tính bằng `sudo`: đặt `related_sudo=False` trên
  chuỗi chạm dữ liệu nhạy cảm.

## Method public

Mọi method public gọi được từ xa với đối số kẻ tấn công chọn; quyền chỉ được kiểm khi CRUD,
không kiểm khi gọi method. Mặc định tiền tố `_`; chỉ để public khi thật sự là API và có kiểm
tra đầu vào. `@api.private` là cách chính thống khi đổi tên làm hỏng người gọi.

## Portal

- Khách chỉ thấy picking của mình qua cơ chế truy cập tài liệu của portal, không tự so
  `partner_id` rồi `sudo()`.
- Không trả `risk_score`, `reasons`, `features`, tên mô hình hay thông tin khách khác.
- Dữ liệu đến từ hãng hiển thị bằng template tự escape; cấm `Markup(`/`markup(` trên dữ liệu đó.

## Dữ liệu mẫu

Repository công khai: demo và ảnh chụp chứa tên, số điện thoại, email, địa chỉ hay mã vận
đơn thật là phát hiện nghiêm trọng. Dữ liệu mẫu phải sinh ngẫu nhiên và ẩn danh.
