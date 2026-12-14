# Test Hoot cho dashboard

- Test JS đặt trong `static/tests/`, chạy qua `WebSuite`; kiểm tra số test thực chạy,
  không chỉ "không lỗi".
- Mỗi khẳng định "phần tử vắng mặt" đi cùng một khẳng định "phần tử có mặt" ở cùng trạng
  thái: nếu không, test pass cả khi cả trang trống.
- Thành phần có debounce hoặc timer (ô tìm kiếm, tự làm mới KPI): đóng băng thời gian
  trong test thay vì chờ thật.
- Tour: bước gây tải lại trang đặt `expectUnloadPage: true`; bước cuối để client ở trạng
  thái ổn định (không còn chỉnh sửa hay request đang bay).
