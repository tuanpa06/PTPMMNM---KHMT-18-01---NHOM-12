# Dashboard và báo cáo

- Làm bằng view có sẵn trước: `graph`, `pivot`, `list`, filter và nhóm theo hãng, vùng,
  kho, tuần. Chỉ viết component Owl khi view có sẵn không diễn đạt được; khi đó theo
  `delay-web-guidelines`.
- Báo cáo thống kê là **SQL view** (`_auto = False`, tạo trong `init`) trong file
  `delivery_delay_report.py` và `delivery_delay_report_views.xml`; dựng query bằng
  `odoo.tools.SQL`. Số liệu theo thời gian thực (đang quá hạn) tính trong SQL với tham số
  thời điểm, không phải field lưu sẵn.
- Chỉ số tối thiểu:
  - tỷ lệ giao đúng hạn (OTD) = đúng hạn / tổng đã giao, trừ `cancel`;
  - số giờ trễ trung bình;
  - số đơn đang quá hạn;
  - số đơn nguy cơ cao;
  - precision và recall của dự báo trên các đơn đã có kết quả thật.
- Mỗi chỉ số ghi **định nghĩa** ngay trong view (tooltip hoặc mô tả), khớp
  [Một định nghĩa duy nhất cho giao trễ](delay_definition.md#một-định-nghĩa-duy-nhất-cho-giao-trễ).
- Cú pháp view (`<tree>` hay `<list>`, `attrs` hay biểu thức trực tiếp) theo checkout.
- Đồ thị và bảng không trình bày số liệu của dữ liệu giả lập như thể là dữ liệu thật
  (xem [Trung thực về dữ liệu giả lập](data.md#trung-thực-về-dữ-liệu-giả-lập)).
