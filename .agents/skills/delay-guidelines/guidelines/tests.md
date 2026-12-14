# Bộ test tối thiểu

- Dùng `TransactionCase` (hoặc `HttpCase` cho controller và tour), bắt đầu từ
  `odoo.addons.base.tests.common.BaseCommon`. Test mặc định chạy `post_install`; đặt
  đúng một trong `at_install`/`post_install`.
- File `test_*.py` **phải được import trong `tests/__init__.py`** và class phải định nghĩa
  trong file đó, nếu không test không chạy mà không báo gì. Kiểm tra dòng cuối
  `... of N tests` đúng số mong đợi.
- Tạo bản ghi dùng chung của cả class một lần trong `setUpClass`.
- Bao log lỗi dự kiến bằng `mute_logger(...)`.

| Chủ đề | Kiểm tra |
| --- | --- |
| Định nghĩa trễ | đúng hạn, trễ, quá hạn, trong dung sai, `cancel`, không có ngày hẹn, ba nguồn của `promised_date` |
| Field theo thời gian | `is_overdue` đổi khi thời gian trôi, tìm kiếm `= True/False` đúng |
| Dự báo | điểm trong [0, 1], fallback baseline khi không có model, không dùng feature chỉ biết sau khi giao |
| Cron | chạy hai lần không trùng; một picking lỗi không dừng cả lô |
| Thông báo | chỉ gửi khi đổi mức; không gửi lại |
| Webhook | chữ ký sai bị từ chối; gửi lặp không tạo trùng |
| Quyền | người dùng thường, portal, công ty khác; portal không đọc được điểm rủi ro |

- Gọi route JSON-RPC bằng `self.make_jsonrpc_request(route, params)` và kiểm bằng kết
  quả, không chỉ `status_code == 200` (route JSON-RPC trả 200 cả khi bị từ chối).
- Trước bước chạy dưới `with_user`/`with_company`, gọi `self.env.invalidate_all()`: giá
  trị đã có trong cache được trả về mà không kiểm quyền.
- Test của script huấn luyện dùng dữ liệu nhỏ cố định và seed cố định.

# Sửa bug phải có test fail trước

Một bug fix đi kèm test tái hiện bug khi có thể. **Chạy test trên code chưa sửa và thấy
nó fail**, rồi mới sửa. Test pass cả khi chưa sửa thì chưa chứng minh gì. Test có sẵn
"đã bao phủ ca này" chỉ tính khi nó fail lúc bỏ bản sửa.

# Đóng băng thời gian trong test

Test kiểm `create_date`, `write_date` hay giá trị lấy từ `self.env.cr.now()` đặt thời
gian bằng `self.mock_datetime_and_now(dt)`, không chỉ `freeze_time`.

`freeze_time` đổi `datetime.now()` nhưng không đổi đồng hồ của cursor: cursor hỏi
PostgreSQL `now()` một lần cho cả transaction, tức cả class test. Với logic "quá hạn" so
sánh với `fields.Datetime.now()`, test phải đặt cả hai đồng hồ cho khớp.

```python
# bad: create_date vẫn theo đồng hồ thật
with freeze_time("2026-01-01 10:00:00"):
    picking = self.env["stock.picking"].create(vals)

# good: cả hai đồng hồ cùng ở 2026-01-01 10:00:00
with self.mock_datetime_and_now("2026-01-01 10:00:00"):
    picking = self.env["stock.picking"].create(vals)
```

`now()` viết trong SQL vẫn trả giờ thật: code truyền `self.env.cr.now()` làm tham số truy vấn.
