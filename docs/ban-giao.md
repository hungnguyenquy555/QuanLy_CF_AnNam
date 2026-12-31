# Bán và cài cho quán khác

Mỗi quán một bản cài, một tệp dữ liệu riêng. Việc nào cũng chạy trong thư mục `app`, trừ khi ghi khác.

## 1. Cho khách xem thử

Bấm đúp `mo-ban-demo.bat` ở thư mục gốc. Lần đầu máy dựng quán giả "Cà phê Mẫu" (khoảng 2 phút), rồi mở trình duyệt.

- Máy này: `http://localhost:8126/login`, bấm một nút ở phần "Đăng nhập nhanh để thử".
- Điện thoại của khách: cùng Wi-Fi, mở địa chỉ hiện trong cửa sổ đó, hoặc quét mã QR trên bàn của quán mẫu.
- Ai dùng chung Wi-Fi cũng vào được, kể cả vai chủ quán. Xem xong thì đóng cửa sổ.
- Số liệu cũ quá 1 giờ thì máy hỏi có dựng lại không. Trước khi đi gặp khách, hãy mở một lần cho sẵn.

**Không bao giờ cho khách xem bằng `chay-ban-thu.bat`:** bản đó chép từ dữ liệu quán thật.

| Lệnh | Việc |
|---|---|
| `php artisan cafe:make-clean-demo` | dựng quán mẫu: 60 ngày bán hàng, 6 nhân viên, 40 khách, tất cả là giả |
| `php artisan cafe:make-clean-demo D:/demo --days=30 --seed=7` | nơi khác, số ngày khác; cùng `--seed` và `--until` thì ra cùng số liệu |
| `php artisan cafe:open-demo --port=8127` | mở ở cổng khác |

Quán mẫu luôn bắt đầu từ tệp trống, chạy ở tiến trình riêng và không đọc `.env` của quán thật. Trước khi xong, lệnh soát mọi ô chữ: email ngoài `quanmau.test` và `example.com`, số điện thoại ngoài dải `0900 000 xxx` hay tên quán thật đều làm hỏng cả lần dựng.

## 2. Đóng gói bản giao

1. Lưu hết thay đổi vào Git (gói lấy từ bản đã lưu, không lấy từ thư mục đang làm).
2. Chạy `php artisan cafe:package`. Tệp `.zip` nằm trong `app/storage/app/ban-giao/`.

Danh sách tệp được giao nằm ở `app/Support/HandoverPackage.php`. Thứ gì mới mà chưa có trong danh sách thì không được giao. Không giao: tài liệu, dữ liệu, `.env`, bản sao lưu, bài test, công cụ bán hàng ở mục 1 và ảnh món của riêng quán đầu tiên (`provided-*`).

Tên phần mềm, số hỗ trợ: `PRODUCT_NAME`, `PRODUCT_SUPPORT_PHONE`, `PRODUCT_SUPPORT_URL` trong `.env` của máy đóng gói (in vào tờ hướng dẫn) và của máy khách (hiện ở cuối trang Cài đặt).

## 3. Cài ở quán mới

Theo tờ `HUONG-DAN-CAI-DAT.txt` trong gói: cài PHP 8.4, giải nén, bấm đúp `chay-web.bat`. Lần đầu máy chạy `cafe:install`: hỏi tên quán, địa chỉ, ngân hàng, email và mật khẩu chủ quán, rồi tạo khóa và dữ liệu trống. Máy đã có quán thì lệnh dừng ngay, không sửa gì.

Chủ quán tự gõ mật khẩu. Nhắc họ cất `APP_KEY` và `CAFE_BACKUP_KEY`: mất là không mở lại được bản sao lưu.

## 4. Cập nhật quán đã cài

1. Đóng cửa sổ web, chạy `php artisan cafe:backup`.
2. Giải nén bản mới đè lên thư mục cũ. Gói không có `.env` và dữ liệu nên hai thứ đó giữ nguyên.
3. Chạy `php artisan migrate --force`, rồi mở lại `chay-web.bat`.
