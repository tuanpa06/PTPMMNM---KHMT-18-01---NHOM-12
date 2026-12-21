# Hướng dẫn đóng góp mã nguồn (CONTRIBUTING)

Tài liệu này quy định quy trình làm việc Git và tiêu chuẩn mã nguồn cho Nhóm 12 (Đề tài 24 - FIT4111).

## 1. Quy trình làm việc với GitHub
1. Mọi tính năng mới hoặc lỗi cần sửa đều phải được mở thành **GitHub Issue** trước khi thực hiện.
2. Không commit trực tiếp lên nhánh `main`. Luôn tách nhánh mới từ `main` theo quy ước:
   - Tính năng mới: `feat/<ten-tinh-nang>`
   - Sửa lỗi: `fix/<ten-loi>`
   - Tài liệu / dọn dẹp: `chore/<mo-ta-ngan>`
3. Viết commit rõ nghĩa theo chuẩn Conventional Commits (`feat:`, `fix:`, `docs:`, `chore:`).
4. Tạo **Pull Request (PR)** vào `main`, mô tả rõ thay đổi và cách kiểm thử.
5. Bắt buộc có tối thiểu **01 thành viên khác Review và Approve** trước khi bấm Merge.

## 2. Yêu cầu kiểm tra trước khi tạo Pull Request
- Chạy `./scripts/test.sh` đảm bảo toàn bộ kiểm tra cú pháp PHP và 7 kịch bản kiểm thử tích hợp đều đạt `PASS`.
- Không đẩy tệp cấu hình chứa mật khẩu thật (`config/config.php`), môi trường ảo (`.venv/`), hoặc bộ dữ liệu thô (`data/raw/`) lên kho mã nguồn.
- Không đưa các cột thông tin phát sinh sau thời điểm đặt hàng vào mô hình ML (tránh data leakage).