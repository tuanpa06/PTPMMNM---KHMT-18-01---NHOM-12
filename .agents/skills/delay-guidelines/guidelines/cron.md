# Cron theo lô và idempotent

- Cron chấm điểm xử lý theo **lô giới hạn** (vài trăm picking mỗi lần), chọn picking
  chưa `done`/`cancel` và chưa có dự báo trong N giờ qua hoặc có sự kiện mới. Dùng cơ
  chế tiến độ và commit theo lô của `ir.cron` nếu phiên bản Odoo có (`git grep
  _commit_progress`); nếu không, giới hạn bằng `limit` và để lần sau làm tiếp.
- Chạy hai lần liên tiếp cho kết quả như chạy một lần: không tạo dự báo trùng cho cùng
  picking, cùng model, cùng cửa sổ thời gian.
- Một picking lỗi không làm hỏng cả lô: bắt lỗi quanh từng bản ghi trong savepoint
  (`with self.env.cr.savepoint():`), ghi log kèm id, đi tiếp. Không `except Exception: pass`.
- Việc điền `actual_late` cho picking vừa `done` là một cron riêng với cron chấm điểm.
- Method cron là private (`_cron_...`).

## Vì sao

Cron chạy trên dữ liệu lớn dần; không theo lô thì một lần chạy giữ giao dịch quá lâu, và
không idempotent thì mỗi lần chạy lại làm bẩn dữ liệu.

# Thông báo theo chuyển trạng thái

Gửi cảnh báo khi **mức rủi ro đổi** (ví dụ `low` sang `high`) hoặc khi picking thành
quá hạn, không gửi mỗi lần cron chạy.

- Cách gửi: `mail.activity` cho người phụ trách và `message_post` trên picking. Mail
  dùng `mail.template`, không tự ghép HTML bằng chuỗi.
- Ghi dấu đã cảnh báo (field hoặc chính bản ghi dự báo) để lần chạy sau biết.
- Giới hạn tần suất: tối đa một cảnh báo cùng loại cho một picking trong một cửa sổ
  cấu hình được.
- Tin gửi **khách** không chứa điểm rủi ro nội bộ; chỉ nêu ngày giao dự kiến mới hoặc lời
  xin lỗi khi đã quá hạn.
