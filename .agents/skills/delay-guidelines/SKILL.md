---
name: delay-guidelines
description: >-
  House rules for the delivery delay addons (late delivery tracking and delay
  prediction on Odoo): module map, delay definition, data model, prediction
  model, cron, carrier webhooks, access rights, reports, performance, tests,
  demo data. Use when writing or reviewing any file of a delivery_delay_*
  addon outside static/ (for static/ see delay-web-guidelines), or when the
  user mentions don giao tre, du bao giao tre, delivery delay, late delivery,
  on-time delivery, carrier tracking.
---

# Quy tắc cho addon giao hàng trễ

Quy tắc cho code của các addon `delivery_delay_*`. Mọi thứ dưới `static/` có skill
riêng: `delay-web-guidelines`.

Hệ thống làm bốn việc theo thứ tự phụ thuộc: **theo dõi** phiếu giao hàng
(`stock.picking`), **phát hiện trễ** theo một định nghĩa duy nhất, **dự báo**
xác suất trễ cho đơn chưa giao, **báo cáo và cảnh báo**.

Giả định mặc định (agent nói rõ giả định ở câu trả lời đầu và hỏi lại nếu sai):
Odoo Community, PostgreSQL, Python 3.10+, nhóm 3 đến 5 người, repository công
khai, dữ liệu huấn luyện ban đầu là **dữ liệu giả lập**.

Quy tắc chia theo lĩnh vực, mỗi lĩnh vực một file trong `guidelines/`, mỗi quy
tắc một mục. Không quy tắc nào cao hơn quy tắc nào. Chỉ đọc các mục khớp với
file đang sửa, nhưng đọc **trọn mục**.

## Trước khi viết code

1. Đọc `version_info` trong `odoo/release.py` của checkout, nói rõ phiên bản tìm
   thấy (xem [Xác nhận API theo phiên bản Odoo](guidelines/versions.md#xác-nhận-api-theo-phiên-bản-odoo)).
2. Đọc `__manifest__.py` của các module `delivery_delay_*` đã có và `git log --oneline -20`.
3. Không đoán tên field, method, XML id của Odoo từ trí nhớ: `git grep` trong checkout.
4. Quyết định mỗi phần của tính năng thuộc module nào, rồi mới tạo file.

| Quy tắc | Đọc khi |
| --- | --- |
| [Đặt code vào module sở hữu concern](guidelines/architecture.md#đặt-code-vào-module-sở-hữu-concern) | bắt đầu một tính năng, tạo module hoặc file mới, trước khi viết code |
| [Cấu trúc module và tên file](guidelines/module_structure.md#cấu-trúc-module-và-tên-file) | tạo hoặc di chuyển file trong một addon |
| [Manifest và phụ thuộc](guidelines/manifest.md#manifest-và-phụ-thuộc) | sửa `__manifest__.py`, thêm thư viện Python |
| [Quy ước Python](guidelines/python.md#quy-ước-python) | viết Python trong addon: import, đặt tên, dịch chuỗi |
| [Một định nghĩa duy nhất cho giao trễ](guidelines/delay_definition.md#một-định-nghĩa-duy-nhất-cho-giao-trễ) | viết điều kiện, domain hay báo cáo có chữ "trễ", "quá hạn", "đúng hạn" |
| [Không lưu field phụ thuộc thời điểm hiện tại](guidelines/delay_definition.md#không-lưu-field-phụ-thuộc-thời-điểm-hiện-tại) | khai báo field compute liên quan đến ngày giờ, `now()` |
| [Mô hình dữ liệu](guidelines/data_model.md#mô-hình-dữ-liệu) | sửa `models/`, thêm field, index, ràng buộc |
| [Chỉ dùng feature biết trước lúc dự báo](guidelines/prediction.md#chỉ-dùng-feature-biết-trước-lúc-dự-báo) | thêm hoặc đổi feature của mô hình dự báo |
| [Huấn luyện ngoài Odoo, suy luận bằng Python thuần](guidelines/prediction.md#huấn-luyện-ngoài-odoo-suy-luận-bằng-python-thuần) | lưu, nạp, chạy mô hình; thêm thư viện ML |
| [Baseline, phiên bản và fallback](guidelines/prediction.md#baseline-phiên-bản-và-fallback) | tạo, kích hoạt, thay mô hình; đặt ngưỡng cảnh báo |
| [Đánh giá mô hình trung thực](guidelines/prediction.md#đánh-giá-mô-hình-trung-thực) | báo cáo độ chính xác, viết README hay báo cáo kết quả |
| [Cron theo lô và idempotent](guidelines/cron.md#cron-theo-lô-và-idempotent) | tạo hoặc sửa `ir.cron`, xử lý hàng loạt |
| [Thông báo theo chuyển trạng thái](guidelines/cron.md#thông-báo-theo-chuyển-trạng-thái) | gửi mail, activity, tin nhắn cảnh báo |
| [Webhook hãng vận chuyển](guidelines/controllers.md#webhook-hãng-vận-chuyển) | sửa `controllers/`, `@http.route`, nhận dữ liệu từ bên ngoài |
| [Phân quyền và portal](guidelines/security.md#phân-quyền-và-portal) | sửa `security/`, trang portal |
| [Dashboard và báo cáo](guidelines/reports.md#dashboard-và-báo-cáo) | sửa `report/`, view graph, pivot, list của báo cáo |
| [Gom lô ORM](guidelines/performance.md#gom-lô-orm) | gọi ORM trong vòng lặp, truy vấn thống kê, chấm điểm hàng loạt |
| [Bộ test tối thiểu](guidelines/tests.md#bộ-test-tối-thiểu) | sửa `tests/`, thêm tính năng |
| [Sửa bug phải có test fail trước](guidelines/tests.md#sửa-bug-phải-có-test-fail-trước) | sửa một lỗi |
| [Đóng băng thời gian trong test](guidelines/tests.md#đóng-băng-thời-gian-trong-test) | test dùng `freeze_time`, kiểm `create_date`, `cr.now()`, hoặc "quá hạn" |
| [Trung thực về dữ liệu giả lập](guidelines/data.md#trung-thực-về-dữ-liệu-giả-lập) | dùng hay sinh dữ liệu giả, trình bày kết quả mô hình |
| [Dữ liệu mẫu phải ẩn danh](guidelines/data.md#dữ-liệu-mẫu-phải-ẩn-danh) | thêm file `demo`, dữ liệu mẫu, ảnh chụp màn hình vào repo |
| [Xác nhận API theo phiên bản Odoo](guidelines/versions.md#xác-nhận-api-theo-phiên-bản-odoo) | viết view, quyền truy cập, route, ràng buộc SQL |

Thay đổi trên bản đã phát hành của dự án còn theo skill `delay-release-policy`.
Mục bảo mật chi tiết ở `delay-security`; commit và PR ở `delay-git`.

Để thêm hoặc sắp xếp lại quy tắc, theo [AUTHORING.md](AUTHORING.md).
