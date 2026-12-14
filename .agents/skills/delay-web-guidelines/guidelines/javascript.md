# Chỉ viết Owl khi view có sẵn không đủ

Dùng `graph`, `pivot`, `list`, filter và nhóm trước. Component Owl riêng chỉ thêm khi
yêu cầu không diễn đạt được bằng view có sẵn (ví dụ thẻ KPI tổng hợp hoặc bản đồ tuyến).

## Vì sao

Mỗi component là code phải bảo trì, test và nâng cấp theo từng phiên bản Odoo; view có
sẵn được framework nâng cấp giúp.

# Tổ chức file theo tính năng

Gom file theo tính năng (`dashboard/`, `risk_badge/`), không theo loại (`components/`,
`services/`, `templates/`). Một component, template và style của nó đứng cạnh nhau.

# Gom RPC của dashboard

- Một thao tác của người dùng gọi server **một lần**: server trả cả KPI cần cho màn hình
  (dùng `_read_group` phía Python), không để client gọi mỗi thẻ một lần.
- Không gọi RPC trong vòng lặp.
- Khi người dùng đổi bộ lọc liên tục, dùng cơ chế điều phối request của framework để
  kết quả cũ không ghi đè kết quả mới.
- Chuỗi promise tự xâu bằng tay là dấu hiệu nên dùng helper có sẵn.

# Không dựng HTML từ dữ liệu bằng chuỗi

Tên hãng, mã vận đơn và ghi chú đến từ người dùng hoặc hãng vận chuyển, không tin cậy.
Hiển thị bằng template Owl (tự escape). Cấm `innerHTML`, `insertAdjacentHTML`, `markup()`
trên dữ liệu đó.
