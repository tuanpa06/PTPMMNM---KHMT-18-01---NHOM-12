# Thêm một quy tắc

## Tệp

- Quy tắc nằm trong `guidelines/`, mỗi lĩnh vực một file: `prediction.md`,
  `cron.md`, `tests.md`, và file mới khi một lĩnh vực có quy tắc riêng.
- Trong một file, mỗi quy tắc là một mục `#`. Tiêu đề phát biểu luật: "Gom lô ORM",
  không phải "Vòng lặp".
- Thứ tự trong file không có ý nghĩa. Không quy tắc nào cao hơn quy tắc nào.

## Hai loại: quy ước và luật

- **Quy ước** là lựa chọn gói trong một dòng, làm theo đúng như viết.
  - Ví dụ: hậu tố `_id` cho `Many2one`, mỗi file một class model.
  - Không cần giải thích, viết thành gạch đầu dòng, nhóm theo chủ đề.
- **Luật** cần giải thích để áp dụng đúng.
  - Viết thành mục riêng: luật, rồi **vì sao**, rồi **ngoại lệ**.
  - Vài câu là cỡ thường. Được dùng tiêu đề phụ và khối code, không bắt buộc.
- Nâng quy ước thành luật khi nó cứ bị vi phạm dù đã được nạp: cần giải thích.

## Viết luật

- Phát biểu để người review trả lời có/không khi đối chiếu với code.
  - Tốt: "không có `store=True` phụ thuộc `now()`".
  - Xấu: "viết code hiệu quả".
- Vì sao và ngoại lệ đứng sau luật, không thay cho luật rõ ràng.
- Nêu cách làm thay thế. Luật cấm điều gì thì nói viết gì thay vào.

## Ví dụ

- Ví dụ là tuỳ chọn, thêm khi luật khó phát biểu nếu thiếu, giữ ở dạng sơ đồ:
  đoạn code hay cây thư mục nhỏ nhất đủ chứa khái niệm.
- Với luật "đừng làm X", cho thấy cùng đoạn code hai kiểu (xấu và tốt).
- Không dán code thật dài. Không trỏ vào file hay thư mục thật của repo: không
  ai kiểm tra, một tham chiếu cũ còn tệ hơn không có.

## Đăng ký quy tắc

- Thêm một dòng vào bảng trong `SKILL.md`.
- Ô "Đọc khi" nêu file hoặc hoạt động nên kích hoạt việc đọc, không phải mọi lần sửa mọi file.
- Liên kết trỏ vào tiêu đề mục. Đổi tiêu đề thì đổi anchor, nên sửa dòng bảng theo.
