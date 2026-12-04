# An Nam Cafe — phiên bản vận hành QR tại bàn

Ứng dụng Laravel/MySQL cho quy trình: khách quét QR tại bàn → gửi món → quầy xác nhận → pha chế → giao món → thu tiền tại quầy. Đây là bản chạy thử nội bộ, chưa phải toàn bộ 54 module trong SRS.

## Chạy trên máy hiện tại

1. Mở PowerShell và chạy D:\\QuanLy_CF_AnNam\\scripts\\start-local.ps1.
2. Mở http://127.0.0.1:8000/login.
3. Thông tin đăng nhập chủ quán lần đầu nằm ở C:\\Users\\ADMIN\\.cache\\an-nam-tooling\\first-login.txt. Đổi mật khẩu tại mục **Đổi mật khẩu** sau khi đăng nhập.
4. Vào **Quản trị** để thêm bàn và menu thật, sau đó tải mã QR từng bàn.
5. Mở **Vận hành** trên máy quầy và máy pha chế. Khách quét QR bằng điện thoại để gửi món.

## Dữ liệu mẫu và giao diện khách

Chạy `php artisan db:seed --class=DemoCafeSeeder` trong thư mục `app` để tạo 2 bàn mẫu và 8 món minh họa. Chạy lại lệnh này không tạo bản trùng. Trong **Quản trị → Bàn & mã QR**, chọn **Mở menu** ở “Bàn Mẫu 01” hoặc “Bàn Mẫu 02” để trải nghiệm các màn hình menu, giỏ hàng và theo dõi món. Đơn mẫu vẫn xuất hiện ở **Vận hành** để thử quy trình, nhưng không tính vào chỉ số doanh thu và đơn hoàn tất hôm nay của quán. QR của bàn mẫu chỉ thấy món mẫu; QR của bàn thật chỉ thấy món thật. Không in mã QR của bàn mẫu để phục vụ khách.

Ứng dụng đang dùng MySQL cục bộ ở 127.0.0.1:3307; cấu hình đăng nhập DB nằm trong app/.env. Script khởi động MySQL và Laravel ở chế độ local. Để điện thoại truy cập được khi thử trong mạng quán, cần cấu hình địa chỉ LAN/domain và HTTPS phù hợp; QR tạo từ địa chỉ của trang quản trị đang mở. Không in QR trỏ tới 127.0.0.1 để dán tại bàn.

## Công nghệ và cấu trúc

- PHP 8.4, Laravel 13, MySQL 8.4; giao diện Blade và JavaScript nhỏ cho giỏ món.
- app/routes/web.php: đường dẫn khách, nhân viên và quản trị.
- app/app/Http/Controllers/CafeController.php: quy tắc và giao dịch cốt lõi.
- app/database/migrations: sơ đồ dữ liệu.
- app/resources/views: giao diện khách, quầy, bàn, quản trị.
- app/tests/Feature/CafeFlowTest.php: kiểm thử luồng đặt món, phân quyền, giá và thanh toán.

Chạy kiểm thử bằng php artisan test trong thư mục app sau khi PHP có extension pdo_sqlite. Nếu chuyển sang máy khác, cài PHP/Composer/MySQL, chạy composer install, tạo app/.env từ app/.env.example, điền MySQL, chạy php artisan key:generate và php artisan migrate. Tạo tài khoản chủ đầu tiên bằng lệnh php artisan cafe:create-owner sau khi đặt hai biến môi trường tiến trình AN_NAM_OWNER_EMAIL và AN_NAM_OWNER_PASSWORD (mật khẩu từ 12 ký tự).

## Sao lưu ra ngoài máy (bắt buộc trước khi vận hành)

1. Chạy `php artisan cafe:backup-key` trong thư mục `app`, dán kết quả vào `CAFE_BACKUP_KEY` trong `app/.env`. Lưu thêm khóa này ở nơi khác (trình quản lý mật khẩu); mất khóa thì không khôi phục được.
2. Đặt `CAFE_BACKUP_DISK=offsite` và `CAFE_BACKUP_OFFSITE_PATH` trỏ tới thư mục đồng bộ Google Drive/OneDrive hoặc ổ USB (không nằm cùng ổ đĩa với ứng dụng).
3. `php artisan cafe:backup` sẽ mã hóa bản dump (AES-256-GCM), ghi sang ổ ngoài, đọc lại và giải mã thử. Lệnh báo lỗi nếu chưa cấu hình hai biến trên. Lịch tự chạy 02:30 mỗi ngày, giữ 30 bản ở cả hai nơi.
4. Khôi phục: `php artisan cafe:backup-decrypt <tệp .sql.gz.enc>` rồi nạp tệp `.sql` vào MySQL. Nên diễn tập khôi phục trên máy thử định kỳ.

## Quy tắc đang áp dụng

- Khách không cần đăng nhập. Mã QR nhận diện bàn; yêu cầu luôn cần nhân viên kiểm tra bàn có khách và xác nhận.
- Chỉ lượt đã xác nhận mới tới pha chế. Gọi thêm là lượt mới.
- Giá món được chụp tại lúc gửi; nếu giá/tình trạng đổi trước khi quầy xác nhận, hệ thống yêu cầu từ chối để khách chọn lại.
- Mỗi lượt gửi có khóa chống lặp. Tiền tính lại trên máy chủ; chỉ thu khi món đã giao và không còn lượt chờ.
- Chuyển khoản chỉ ghi thành công khi thu ngân đã đối chiếu thực nhận và đánh dấu xác nhận. Bản này chưa kết nối ngân hàng.
- Nhân viên pha chế không được thu tiền. Mỗi thao tác quan trọng có nhật ký.

## Còn cần làm trước khi vận hành thật

- Nhập bàn, menu, giá và nhân viên thật; xác nhận quy tắc nhiều điện thoại cùng bàn và thanh toán.
- Bổ sung size/topping, hủy hoặc đổi món sau xác nhận, hoàn tiền, kiểm kho/công thức, ca/két, báo cáo đối chiếu, máy in và sao lưu/khôi phục theo SRS.
- Kiểm tra trên điện thoại, máy quầy, màn hình pha chế và mạng thật của quán. Cấu hình domain, HTTPS, APP_DEBUG=false, sao lưu DB và quản lý mật khẩu trước khi mở cho khách.
- Xác minh nghĩa vụ hóa đơn và chứng từ thực tế trước khi sử dụng cho giao dịch thật.
