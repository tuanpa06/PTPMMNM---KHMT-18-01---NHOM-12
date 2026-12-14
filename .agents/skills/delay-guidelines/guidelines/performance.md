# Gom lô ORM

- Không gọi `create`, `search`, `_read_group` trong vòng lặp: gom thành một lời gọi cho cả lô.
- Tỷ lệ trễ theo hãng/vùng cho nhiều picking tính **một lần** bằng `_read_group` rồi tra
  bảng trong bộ nhớ, không tính lại cho từng picking.
- Không đọc x2many tăng không giới hạn (như toàn bộ `event_ids` của mọi picking) chỉ để
  đếm: dùng `_read_group` hay `search_count`.
- Khi chấm điểm hàng loạt, đọc các field cần cho cả lô một lần (`search_fetch` hay `read`
  với danh sách field), không đụng field không dùng.
- Chỉ lọc theo cột có index khi truy vấn là hot path; xem [Mô hình dữ liệu](data_model.md#mô-hình-dữ-liệu).
- Thay đổi gọi là "tối ưu" phải có số đo trước và sau với cỡ dữ liệu nêu rõ. Không đo
  thì không viết `[PERF]` (xem skill `delay-git`).

## Vì sao

Số truy vấn tăng theo số bản ghi là lỗi hiệu năng phổ biến nhất của cron và dashboard;
sửa ở giai đoạn cuối rất tốn.
