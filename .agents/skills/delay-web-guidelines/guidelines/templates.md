# Hiển thị mức rủi ro: màu không đủ

Mức `low/medium/high` luôn đi kèm **chữ hoặc nhãn**, không chỉ bằng màu (người mù màu
không phân biệt được). Icon có `role="img"` và nhãn (`aria-label` hoặc `title`), hoặc
`aria-hidden="true"` khi chỉ trang trí.

```xml
<!-- good -->
<span class="badge o_delivery_delay_risk_high">
    <i class="fa fa-exclamation-triangle" aria-hidden="true"/> High risk
</span>

<!-- bad: chỉ có màu đỏ -->
<span class="o_delivery_delay_dot_red"/>
```

- Chữ hiển thị trong template là chuỗi dịch được.
- Class CSS có tiền tố `o_delivery_delay_`, tên phẳng, không phản chiếu cấu trúc DOM.
