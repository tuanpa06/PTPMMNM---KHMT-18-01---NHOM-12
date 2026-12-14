# Webhook hãng vận chuyển

Dữ liệu từ hãng vận chuyển là **không tin cậy** cho đến khi xác thực chữ ký.

```python
@http.route('/delivery_delay/webhook/<string:carrier_code>',
            type='http', auth='public', methods=['POST'], csrf=False)
def carrier_webhook(self, carrier_code, **kwargs):
    body = request.httprequest.get_data()
    carrier = request.env['delivery.carrier'].sudo().search(
        [('delivery_delay_code', '=', carrier_code)], limit=1)
    secret = (carrier.delivery_delay_secret or '').encode()
    expected = hmac.new(secret, body, hashlib.sha256).hexdigest()
    given = request.httprequest.headers.get('X-Signature', '')
    if not carrier or not secret or not hmac.compare_digest(expected, given):
        raise Forbidden()
    # từ đây dữ liệu đã xác thực: parse JSON, whitelist trường, ghi sự kiện
```

- `csrf=False` chỉ cho route webhook có chữ ký, kèm comment nêu lý do; route khác giữ CSRF.
- So khớp chữ ký bằng `hmac.compare_digest`, không dùng `==` (tấn công thời gian).
- Khoá bí mật lưu trong field `groups="base.group_system"`; không đưa vào git, log, hay
  dữ liệu demo.
- `sudo()` hẹp: chỉ để tìm hãng và tạo `delivery.delay.event` cho picking khớp
  `carrier_tracking_ref`; không `sudo()` cả request. Chỉ nhận các trường trong danh sách
  cho phép, giới hạn kích thước body.
- Idempotent: hãng thường gửi lại cùng một sự kiện; chỉ tạo một bản ghi, dựa trên mã sự
  kiện của hãng hoặc cặp (picking, status, event_time).
- Loại route JSON (`json` hay `jsonrpc`) tuỳ phiên bản Odoo: xem
  [Xác nhận API theo phiên bản Odoo](versions.md#xác-nhận-api-theo-phiên-bản-odoo).
