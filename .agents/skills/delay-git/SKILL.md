---
name: delay-git
description: >-
  Git conventions for the delivery delay project: commit message format
  ([TAG] scope: header, a why-first body, reference trailers), branch naming,
  and pull request hygiene for a team fork workflow. Use when writing or
  amending a commit message, choosing the branch a change targets, or
  opening or updating a pull request.
---

# Quy ước git cho dự án giao hàng trễ

Áp dụng cho mọi commit và pull request của repository (gốc và các fork). Đây là quy ước của
dự án, không phải lời khuyên git chung. Dựa trên `odoo-git`, điều chỉnh cho nhóm nhỏ.

## Thông điệp commit

Một thông điệp commit là tiêu đề `[TAG] phạm_vi: tóm tắt`, dòng trống, thân nói **vì sao**
thay đổi được làm, và trailer tham chiếu ở cuối, mỗi dòng một cái.

```
[FIX] delivery_delay_tracking: stop counting cancelled pickings as late

Steps to reproduce:
- Create a delivery with a promised date in the past
- Cancel it
- Open the on-time delivery dashboard

The cancelled delivery is counted as overdue, so the on-time rate drops
for orders that were never meant to ship.

The overdue search only filtered on the promised date. After this
commit it also excludes the done and cancel states.

Fixes #14
```

```
[IMP] delivery_delay_prediction, *: bugfix and improvements

Fixed the scoring cron and improved the dashboard. Also updated the tests.
```

Thông điệp thứ hai trộn sửa lỗi với cải tiến, tóm tắt mơ hồ, và nói cái gì đổi mà không
nói vì sao.

### Tiêu đề

- `[TAG]`, dấu cách, phạm vi, dấu hai chấm, dấu cách, tóm tắt. Phạm vi là tên kỹ thuật của
  module (`delivery_delay_tracking`), hoặc `scripts`, `docs`, `ci`. Nhiều module: liệt kê
  (`[FIX] delivery_delay_tracking, delivery_delay_portal:`); rất nhiều: module chính rồi `*`.
- Tóm tắt hoàn thành câu "nếu áp dụng, commit này sẽ ...": động từ nguyên mẫu, không dấu
  chấm cuối, khoảng 50 ký tự; cả tiêu đề khoảng 70 đến 80 ký tự.
- "bugfix", "improvements", "changes" không phải tóm tắt.
- Tag:

  | Tag | Dùng cho |
  | --- | --- |
  | `[FIX]` | sửa lỗi |
  | `[IMP]` | cải tiến, mặc định trên nhánh phát triển |
  | `[REF]` | tái cấu trúc, tính năng viết lại mạnh |
  | `[ADD]` | module mới |
  | `[REM]` | xoá tài nguyên: code chết, view, module |
  | `[MOV]` | di chuyển file hoặc code không đổi nội dung (để lịch sử theo kịp) |
  | `[REV]` | revert một commit trước |
  | `[PERF]` | hiệu năng: tốc độ, bộ nhớ, số truy vấn |
  | `[CLN]` | dọn dẹp |
  | `[LINT]` | chạy lint |
  | `[I18N]` | file dịch |
  | `[DOC]` | tài liệu |
  | `[CI]` | cấu hình CI |
  | `[REL]` | phát hành |
  | `[MERGE]` | commit merge |

### Thân

Diff cho biết **cái gì**; phần còn lại đến từ ngoài diff: vì sao và ai bị ảnh hưởng (từ issue
hoặc người báo), kịch bản được báo cáo, số đo (từ một lần chạy), lý do revert. Đọc code cho
biết nó có thể sai gì, không cho biết điều gì đã được báo cáo. Hỏi tác giả điều thông điệp cần
mà cuộc trò chuyện chưa có (với bug: issue và kịch bản; với tính năng: ai yêu cầu). Chưa có
thì viết từ điều code và test cho thấy, rồi nói với tác giả phần nào suy ra và phần nào còn
thiếu. Một phỏng đoán hợp lý trình bày như báo cáo thật tệ hơn một câu hỏi.

- **Vì sao trước**: mục đích, cái gì sai và với ai. Chỉ tả cái gì khi là một lựa chọn kỹ
  thuật, và khi đó nói vì sao chọn.
- Tính năng hoặc cải tiến: nói nó làm gì và cho ai.
- Sửa lỗi: **các bước tái hiện** (làm gì, xảy ra gì, đáng lẽ gì). Dẫn bằng ca được báo cáo.
  Thông điệp sửa lỗi thiếu bước tái hiện là chưa xong.
- Dạng "Trước commit này, ... Sau commit này, ..." dùng khi hợp.
- Commit `[PERF]` có mục Benchmark: mô tả khối lượng và số bản ghi, số đo trước và sau với mức
  tăng tốc; nhiều cỡ dữ liệu khi cần. Số đến từ một lần chạy; chưa có thì hỏi.
- Ngắt dòng khoảng 72 ký tự. Đủ chứ không ngắn: cái gì sai và với ai, vì sao xảy ra, thay đổi
  làm gì và ràng buộc quyết định cách làm này. Không phải mọi sự kiện của công việc.
- Bỏ cái diff đã cho thấy (danh sách chỉnh sửa, dòng xoá thêm) và các phương án không chọn.
  Thử từng câu: nó có giúp người đọc thấy vấn đề, lý do, việc thay đổi làm, hay vì sao cách này?
  Không thì cắt.
- Chỉ dùng dấu câu ASCII, cả tiêu đề: không gạch dài, nháy cong, ký tự ba chấm.

### Trailer

- Tham chiếu nếu có, mỗi dòng một cái, sau thân: `Fixes #14` (issue được commit đóng),
  `Refs #9`, `Co-authored-by: Tên <email>`. Hỏi tác giả về issue; liên kết cái có thật, không
  có thì bỏ trailer. **Không bao giờ bịa tham chiếu.**
- `Co-authored-by` chỉ ghi người. Không ghi công cụ AI hay dòng "Generated with ..." trong
  commit; bỏ các dòng công cụ tự thêm. Nếu môn học yêu cầu khai báo việc dùng AI, khai báo
  trong mô tả PR hoặc báo cáo theo quy định của giảng viên. Người nộp chịu trách nhiệm cho thay đổi.

## Nhánh và pull request

- Nhánh phát triển là `main`; nhánh phát hành theo phiên bản Odoo (`19.0`), chỉ nhận sửa lỗi:
  xem `../delay-release-policy/SKILL.md`. Lỗi ảnh hưởng nhánh phát hành thì sửa ở nhánh phát
  hành cũ nhất bị ảnh hưởng, rồi đưa lên `main`; tính năng và thay đổi chưa ổn định vào `main`.
- Tên nhánh làm việc: `<đích>-<chủ_đề>` (`main-late-search-fix`, `19.0-cancel-pickings-fix`).
  Có thể thêm tên viết tắt của người làm.
- Làm trên fork hoặc nhánh cá nhân; mở PR vào nhánh đích. Cập nhật nhánh đích cục bộ bằng
  `git fetch origin <đích>:<đích>`; `rebase` nhánh làm việc lên nhánh đích rồi
  `git push --force-with-lease`. **Không merge nhánh đích vào nhánh làm việc.**
- Một thay đổi logic mỗi commit; một module mỗi commit trừ khi không tách được. `[MOV]` đứng
  commit riêng trước `[REF]` sửa code đã chuyển.
- Rebase trước khi gửi và mỗi khi xung đột; gộp (squash) commit sửa vặt vào commit gốc. PR chỉ
  chứa commit nên vào nhánh: không có commit "address review" hay merge.
- Mô tả PR giải thích vì sao như thân commit, liên kết issue nếu có, nêu cách kiểm tra (lệnh
  test đã chạy và kết quả). Mô tả PR một commit không ngắt dòng cứng: mỗi đoạn là một dòng.
- Mỗi PR một mục đích, nhỏ đủ review trong một buổi. Ít nhất một thành viên khác review trước
  khi merge; CI xanh mới merge.
- Sửa lỗi có test tái hiện khi có thể; **chạy test trên code chưa sửa và thấy fail**. Test có
  sẵn "đã bao phủ" chỉ tính khi nó fail lúc bỏ bản sửa.
- Người đóng góp ngoài nhóm ký thoả thuận đóng góp (nếu dự án yêu cầu, xem `CONTRIBUTING.md`) một lần.
