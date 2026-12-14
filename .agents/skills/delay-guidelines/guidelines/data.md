# Trung thực về dữ liệu giả lập

- Dữ liệu sinh bằng script (`scripts/generate_demo_data.py`) luôn được **gắn nhãn giả lập**
  trong tên file, README và báo cáo.
- Kết quả của mô hình huấn luyện trên dữ liệu giả lập là minh hoạ quy trình, **không phải**
  bằng chứng mô hình đúng ngoài đời. Ghi rõ điều này cạnh mọi chỉ số.
- Quy luật sinh dữ liệu (ví dụ "hãng A trễ nhiều hơn vào cuối tuần") công khai trong script,
  để người đọc hiểu mô hình chỉ học lại đúng cái đã nhét vào.
- Không trình bày độ chính xác cao khi tập kiểm tra nhỏ hoặc mất cân bằng nặng mà không
  nêu cỡ mẫu và tỷ lệ lớp.
- Chưa có dữ liệu thật thì nói thẳng "chưa kiểm chứng trên dữ liệu thật" và nêu kế hoạch
  kiểm chứng.
- Số liệu không do một lần chạy tạo ra thì không được viết vào tài liệu.

# Dữ liệu mẫu phải ẩn danh

Repository công khai nên mọi dữ liệu mẫu (`demo`, CSV, ảnh chụp màn hình, log) **ẩn danh hoàn toàn**.

- Không có tên thật, số điện thoại, email, địa chỉ nhà, mã vận đơn thật.
- Dùng dữ liệu sinh ngẫu nhiên với tên giả rõ ràng (`Khach hang 001`), vùng ở mức tỉnh.
- Không đưa token, khoá bí mật hay chuỗi kết nối vào git; lộ rồi thì thu hồi, không chỉ xoá commit.
- Ảnh chụp màn hình trong README chụp từ dữ liệu giả lập.
