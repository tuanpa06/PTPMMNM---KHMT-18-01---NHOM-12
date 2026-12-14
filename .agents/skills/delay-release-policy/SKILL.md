---
name: delay-release-policy
description: >-
  What a change may and may not do on an already released version of the
  delivery delay project (branch 19.0 or whichever Odoo version it targets):
  only bug fixes, no signature or data-model change, a fix that works on
  databases that are not updated. Also how to tell a released version of the
  project from the development branch. Use before writing a bug fix on a
  release branch, and when reviewing one.
---

# Chính sách nhánh phát hành

Sau khi nhóm gắn thẻ bản phát hành (ví dụ `v1.0.0` cho Odoo 19.0), người khác chạy nó trên
database thật và cập nhật bằng cách kéo code rồi khởi động lại, thường **không** chạy cập nhật
module. Một thay đổi trên nhánh phát hành chịu các quy tắc dưới đây. Trên nhánh phát triển
(`main`) thì không áp dụng. Xác định đang ở nhánh nào **trước khi** thiết kế thay đổi.

## Xác định nhánh

- Nhánh phát hành: tên theo phiên bản Odoo (`19.0`), có thẻ phát hành tương ứng; phiên bản
  trong `__manifest__.py` đã được gắn thẻ.
- Nhánh phát triển: `main` hoặc nhánh chưa gắn thẻ.
- Quyết định từ thẻ và manifest, không từ lời yêu cầu hay tên nhánh làm việc (tên nhánh có thể
  sai với code nó chứa). Không khớp thì nói ra và hỏi nhắm vào phiên bản nào.
- Phiên bản Odoo đích đọc từ `odoo/release.py` của checkout Odoo: chỉ coi Odoo `FINAL` là ổn định.
- Nói rõ đã tìm thấy nhánh nào và chính sách nào áp dụng, trong lập luận lẫn trả lời, trước khi viết.

## Thay đổi trên nhánh phát hành

Chỉ **sửa lỗi** đi vào nhánh phát hành; cải tiến và tính năng vào `main`. Sửa lỗi đã merge trên
nhánh phát hành được đưa tiếp lên `main` (cherry-pick hoặc PR riêng), không viết lại hai lần khác nhau.

- Giá trị trên rủi ro: giữ thay đổi tối thiểu, chỉ về lỗi. Rủi ro cao hoặc giá trị thấp thì để `main`.
- Không cải tiến kỹ thuật hay chức năng, không thay đổi hình thức (format, PEP 8). Theo phong cách
  code xung quanh.
- Method public (không `_`) là API cho người tích hợp: không đổi chữ ký. Hạn chế đổi cả chữ ký
  private vì module mở rộng ghi đè chúng.
- Không đổi mô hình dữ liệu: không thêm, xoá, đổi kiểu không tương thích cột đã lưu. Field
  compute không lưu thêm được nếu thật cần.
- Giữ XML id của dữ liệu đã có; không xoá record mà dữ liệu người dùng có thể tham chiếu.
- Không sửa chuỗi dịch nguồn đã có, kể cả lỗi chính tả (làm hỏng bản dịch). Sửa ở `main`.
- Không thêm module mới trên nhánh phát hành.
- Thay đổi phiên bản manifest theo chuẩn (tăng patch) và ghi `CHANGELOG.md`.

## Sửa lỗi phải chạy được trên database chưa cập nhật

Sau khi kéo code và khởi động lại không có `-u`, database chạy Python và JavaScript mới nhưng
giữ view, template, menu và dữ liệu đã cài trước đó. Do đó:

- Sửa phải chạy được chỉ từ code. Python không được phụ thuộc vào XML đã đổi (không thêm class,
  thuộc tính, tham chiếu field hay markup trong XML mà Python rồi dựa vào).
- Chỉ đổi XML khi bất khả kháng, và khi đó database giữ XML cũ vẫn phải chạy và vẫn nhận bản sửa.
- Muốn đổi thứ template hiển thị, tạo thay đổi bằng Python hay JavaScript, kể cả khi lặp markup,
  và comment rằng đây là bản sửa cho nhánh phát hành để `main` dời lại.
- Bản sửa có thể cần cập nhật module tường minh miễn người không chạy nó vẫn an toàn. Sửa lỗi
  bảo mật nghiêm trọng phải chạy chỉ với kéo code và khởi động lại.

## Trên nhánh phát triển

Các quy tắc trên không áp dụng. Sửa tận gốc ở nơi nó thuộc về: thêm field, đổi chữ ký và người
gọi, sửa template. Không mang workaround của nhánh phát hành vào `main`; khi bản sửa được đưa lên,
`main` là nơi dọn nó.
