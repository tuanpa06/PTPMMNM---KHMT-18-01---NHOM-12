---
name: delay-review
description: >-
  Review delivery delay addon code against the house rules, dispatching each
  changed file to delay-guidelines, delay-web-guidelines and delay-security,
  then judging the change on its merits (time, timezone, leakage, idempotence).
  Use when reviewing a diff, commit, PR, or module of the delivery delay project.
---

# Review code giao hàng trễ

Review có hai lượt. Quy tắc nhà (trong ba skill anh em, đọc lại mỗi lần review) là **nền
sàn**. Sau đó đánh giá thay đổi theo **giá trị thực**, như đồng nghiệp khó tính nhất của
tác giả; lượt này tìm ra phần lớn lỗi chặn merge.

| Skill anh em | Phạm vi |
| --- | --- |
| `../delay-guidelines/SKILL.md` | mọi file ngoài `static/`; bảng của nó ánh xạ loại file sang mục trong `guidelines/` |
| `../delay-web-guidelines/SKILL.md` | mọi file dưới `static/` |
| `../delay-security/SKILL.md` | controller, quyền truy cập, `sudo()`, SQL thô, `eval`, method public, nạp mô hình |

## Quy trình

1. **Phạm vi.** Làm việc trên checkout cục bộ của đúng revision cần review. Ghim commit
   và nhánh gốc để so sánh; lấy diff từ checkout, không từ bản lưu sẵn. Đọc
   `__manifest__.py` của module bị chạm (mục đích, `depends`), thông điệp commit, mô tả
   và bình luận của PR. Xác định phiên bản Odoo từ `odoo/release.py` và nhánh đích (nhánh
   phát triển hay nhánh phát hành: xem `../delay-release-policy/SKILL.md`).
2. **Ánh xạ.** Liệt kê mọi file đổi kèm các mục quy tắc áp dụng. Mỗi file ứng với ít nhất
   một mục: Python luôn có "Quy ước Python", file dưới `static/` đi theo skill web, file
   `tests/` có mục Tests, nhánh phát hành thêm skill release-policy. File không có mục nào
   là lỗi ánh xạ cần sửa, không phải file không có luật.
3. **Đọc.** Mở mọi mục đã ánh xạ **trước khi** viết phát hiện đầu tiên (file ngắn, đọc trọn).
4. **Lượt quy tắc.** Đối chiếu diff với các mục đã đọc.
5. **Lượt giá trị.** Với mỗi hunk, tìm đầu vào hoặc trạng thái làm nó sai (xem
   [Merits checks](#merits-checks)). Kiểm tra thông điệp commit nói đúng điều code làm, test
   có fail khi bỏ thay đổi, và chi phí khi dữ liệu lớn.
6. **Báo cáo.** Mỗi phát hiện gồm file và dòng, lỗi, kịch bản hỏng cụ thể, cách sửa, và mục
   quy tắc áp dụng hoặc *judgement* nếu đến từ lượt giá trị. Kết thúc bằng dòng
   **Guidelines read:** liệt kê mọi mục đã mở. Chỉ đánh dấu; chỉ sửa điều không mơ hồ.

Review xong khi mọi file đã ánh xạ, mọi mục đã đọc, mọi hunk qua hai lượt, mọi phát hiện nêu
mục quy tắc hoặc kịch bản hỏng.

## Merits checks

Chọn mục khớp với thay đổi; mỗi mục nói đọc lại gì, thường là code ngoài diff.

- **Điều kiện trễ viết lại ở chỗ khác.** Tìm mọi chỗ so sánh với `promised_date`, `date_done`,
  `fields.Datetime.now()`. Còn đúng một định nghĩa không? Phiếu `cancel`, không có ngày hẹn,
  backorder, trong dung sai thì sao?
- **Thời gian và múi giờ.** So sánh ở UTC? Nhóm theo "ngày" dùng múi giờ người dùng? Biên
  đúng nửa đêm, hạn đúng bằng giờ giao (`>` hay `>=`)?
- **Field mới có `store=True`.** Có phụ thuộc "bây giờ" không? Nếu có, nó sẽ sai dần theo thời gian.
- **Feature mới của mô hình.** Có biết được **trước** lúc dự báo không? Giá trị thống kê
  lịch sử có tính cả dữ liệu tương lai không? Huấn luyện và suy luận dùng chung phép biến đổi?
- **Số liệu hiệu năng của mô hình.** Có so với baseline, tách theo thời gian, nêu cỡ mẫu?
  Dữ liệu giả lập được gắn nhãn?
- **Cron hoặc vòng lặp mới.** Chạy hai lần có tạo trùng? Một bản ghi lỗi có chặn cả lô? Có
  ORM trong vòng lặp? Số truy vấn thay đổi thế nào ở 100, 10 000 picking?
- **Thông báo mới.** Gửi khi đổi trạng thái hay mỗi lần chạy? Khách có thấy điểm rủi ro nội bộ?
- **Webhook hoặc route mới.** Xác thực trước khi tin dữ liệu? Gửi lặp có idempotent? Kích
  thước body giới hạn? `csrf=False` có comment lý do?
- **Một trong nhiều anh em.** Sửa một báo cáo hay một nhánh của họ phiên bản tương tự mà
  không kiểm tra các báo cáo còn lại cùng lỗi là sai phạm vi, và là phát hiện đầu tiên.
- **Guard hoặc `return` sớm mới trong vòng lặp.** Đọc lại phần còn lại của hàm: việc mọi
  đường đều cần (ghi dấu đã cảnh báo, các bản ghi tiếp theo) có bị bỏ qua không?
- **Tuyên bố "không đổi hành vi".** Mỗi dòng runtime bị chạm giữ kết quả cũ cho giá trị rỗng,
  thiếu khoá, dữ liệu sai? Test xanh chỉ chứng minh các nhánh có test.
- **Domain viết lại để tối ưu.** Trả cùng bản ghi chưa đủ: chạy dưới cùng user, `sudo()`,
  công ty, `active_test`? Có benchmark?

## Mã mà diff không cho thấy

Module mở rộng lẫn nhau. Thứ diff đổi có thể được dùng bởi code không nằm trong diff: method
bị ghi đè, field và XML id được tham chiếu, template được gọi, khoá context.

- Ghi đè: `git grep "def <tên>("` rồi đọc. Còn gọi `super()` đúng tham số và đúng kết quả?
- Tên bị đổi hoặc xoá: `git grep` trong Python, XML, JavaScript. Tham chiếu cũ trong view,
  domain, xpath hay import chỉ hỏng lúc chạy.
- Tên mất người dùng: trên nhánh phát triển xoá cùng thay đổi (kèm script nâng cấp nếu xoá
  field); trên nhánh phát hành giữ nguyên để diff tối thiểu.
- Hợp đồng dùng chung: dictionary dữ liệu hay khoá context được sinh ở nhiều nơi, mọi nơi
  sinh phải thoả yêu cầu mới.
- Với thay đổi phát hành: đổi chữ ký method là lỗi riêng (xem `../delay-release-policy/SKILL.md`).

## Phiên bản

Cú pháp ORM và view đổi giữa phiên bản (`attrs=`, `<tree>`, `read_group`...). Trước khi
đánh dấu hay viết một API, xác nhận nó tồn tại trong revision đang review bằng `git grep`.
