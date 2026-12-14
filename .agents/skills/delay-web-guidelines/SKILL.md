---
name: delay-web-guidelines
description: >-
  House rules for the web code of the delivery delay addons: JavaScript, Owl
  templates and SCSS in static/src/ and static/tests/ (dashboard widgets, KPI
  cards, charts). Use when writing, reviewing, or moving files under static/
  in a delivery_delay_* addon.
---

# Quy tắc web cho addon giao hàng trễ

Áp dụng cho code web trong `static/src/` và `static/tests/`: JavaScript, template Owl
(XML) và SCSS. Không áp dụng cho `static/lib/` (thư viện bên ngoài) và `static/description/`.

Trước khi viết một dòng JS, kiểm tra xem view có sẵn (`graph`, `pivot`, `list`) đã đủ
chưa: xem [Dashboard và báo cáo](../delay-guidelines/guidelines/reports.md#dashboard-và-báo-cáo).
Cú pháp Owl và API web đổi theo phiên bản Odoo: xác nhận ở checkout.

Quy tắc chia theo lĩnh vực, mỗi lĩnh vực một file trong `guidelines/`, mỗi quy tắc một
mục. Không quy tắc nào cao hơn quy tắc nào. Chỉ đọc các mục khớp với code đang sửa.

| Quy tắc | Đọc khi |
| --- | --- |
| [Chỉ viết Owl khi view có sẵn không đủ](guidelines/javascript.md#chỉ-viết-owl-khi-view-có-sẵn-không-đủ) | quyết định có viết component dashboard hay không |
| [Tổ chức file theo tính năng](guidelines/javascript.md#tổ-chức-file-theo-tính-năng) | tạo file hoặc quyết định code nằm đâu |
| [Gom RPC của dashboard](guidelines/javascript.md#gom-rpc-của-dashboard) | gọi server từ vòng lặp hoặc nhiều lần cho một thao tác |
| [Không dựng HTML từ dữ liệu bằng chuỗi](guidelines/javascript.md#không-dựng-html-từ-dữ-liệu-bằng-chuỗi) | hiển thị tên hãng, mã vận đơn, nội dung do người dùng hay hãng cung cấp |
| [Hiển thị mức rủi ro: màu không đủ](guidelines/templates.md#hiển-thị-mức-rủi-ro-màu-không-đủ) | thêm badge, icon, màu cho mức `low/medium/high` |
| [SCSS và CSS](guidelines/scss.md#scss-và-css) | sửa `*.scss` |
| [Asset](guidelines/assets.md#asset) | thêm ảnh, font, thư viện biểu đồ |
| [Test Hoot cho dashboard](guidelines/tests.md#test-hoot-cho-dashboard) | viết test JS hoặc tour |

Để thêm quy tắc, theo [AUTHORING.md](AUTHORING.md).
