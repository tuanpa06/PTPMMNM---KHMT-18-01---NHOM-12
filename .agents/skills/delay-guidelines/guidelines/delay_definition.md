# Một định nghĩa duy nhất cho giao trễ

Điều kiện "trễ" được viết **một lần**, trong `delivery_delay_tracking`, và mọi nơi khác
(view, báo cáo, cron, dự báo, portal) gọi lại. Kiểm tra: không có hai chỗ tự viết
`date_done > ...` hay `< fields.Datetime.now()` cho cùng một ý.

Định nghĩa mặc định:

| Khái niệm | Điều kiện |
| --- | --- |
| Ngày hẹn giao `promised_date` | `commitment_date` của đơn bán nếu có, nếu không thì `date_deadline` của picking, nếu không thì `scheduled_date` |
| Đã giao trễ | picking `done` và `date_done` > `promised_date` + dung sai |
| Đang quá hạn | picking chưa `done`/`cancel` và bây giờ > `promised_date` + dung sai |
| Có nguy cơ | chưa quá hạn nhưng điểm dự báo >= ngưỡng |
| Đúng hạn | `done` và không trễ |

- **Dung sai** là tham số cấu hình (`ir.config_parameter` hoặc field trên công ty), mặc
  định 0 giờ, không hard-code.
- Phiếu `cancel` không tính vào tử số lẫn mẫu số của tỷ lệ đúng hạn.
- Backorder: ghi trong README là tính trễ theo từng phiếu giao hay theo đơn bán; mặc
  định theo từng phiếu giao.
- Múi giờ: so sánh ở UTC. Chỉ đổi múi giờ khi hiển thị hoặc khi nhóm theo "ngày" của
  người dùng.
- Tên field và method của Odoo ở bảng trên (`commitment_date`, `date_deadline`,
  `sale_id`...) xác nhận bằng `git grep` ở checkout trước khi dùng.

## Vì sao

Hai định nghĩa khác nhau cho cùng một chữ "trễ" làm dashboard, cảnh báo và nhãn huấn
luyện lệch nhau mà không ai thấy.

# Không lưu field phụ thuộc thời điểm hiện tại

Field `store=True` chỉ được phụ thuộc vào **dữ liệu** qua `@api.depends`, không phụ thuộc
"bây giờ". Odoo không tính lại field đã lưu khi đồng hồ chạy, nên giá trị cũ sai mà
không báo lỗi.

```python
# bad: "đang quá hạn" bị đóng băng ở lần tính cuối
is_overdue = fields.Boolean(compute='_compute_is_overdue', store=True)

@api.depends('promised_date', 'state')
def _compute_is_overdue(self):
    now = fields.Datetime.now()
    for picking in self:
        picking.is_overdue = picking.promised_date < now
```

```python
# good: không lưu, nhưng tìm kiếm được
is_overdue = fields.Boolean(compute='_compute_is_overdue', search='_search_is_overdue')

def _compute_is_overdue(self):
    now = fields.Datetime.now()
    for picking in self:
        picking.is_overdue = bool(
            picking.promised_date
            and picking.state not in ('done', 'cancel')
            and picking.promised_date < now
        )

def _search_is_overdue(self, operator, value):
    if operator not in ('=', '!=') or not isinstance(value, bool):
        raise UserError(self.env._("Unsupported search on overdue state."))
    domain = [
        ('promised_date', '<', fields.Datetime.now()),
        ('state', 'not in', ('done', 'cancel')),
    ]
    return domain if (operator == '=') == value else ['!', '&'] + domain
```

- Được lưu: `is_delivered_late` và `delay_hours` **của phiếu đã `done`**, vì chỉ phụ
  thuộc `date_done` và `promised_date`.
- Cần số liệu thời gian thực cho báo cáo lớn: tính trong SQL view (xem
  [Dashboard và báo cáo](reports.md#dashboard-và-báo-cáo)).
- Dạng trả về của method search (danh sách domain hay đối tượng `Domain`) tuỳ phiên bản
  Odoo: xem checkout.
