# Nợ kỹ thuật

Danh sách việc đã biết nhưng chưa làm. Mỗi mục ghi nguồn, phạm vi và điều kiện xong.

## D11 — Hồ sơ tài sản (cập nhật 2026-12-29)
- **Đã xong:** hãng/model, số sê-ri, vị trí, ngày đưa vào sử dụng, hạn và điều kiện bảo hành, số tháng khấu hao riêng; báo trước 30 ngày khi sắp hết bảo hành; tìm theo số sê-ri và vị trí.
- **Còn lại:** các cột `specs`, `device_code`, `pos_station`, `document_ref`, `related_cost`, `warranty_supplier_id`, `maintenance_interval_days` chưa có ô nhập; `asset_maintenances` còn thiếu `work_done`, `vendor_name` và liên kết phiếu chi D08 đã có (D11.15).

## Phụ thuộc phân hệ F (ghi 2026-12-07)
- **D11, D10:** xong 2026-12-23. Số ngày báo trước đặt ở Thông báo → Cài đặt thông báo, F03 tự báo khi đến hạn.
- **D12:** toàn bộ `docs/contract-requests/D12.md`, gồm ngưỡng cảnh báo, bố cục, KPI, giờ chốt ngày, chi phí theo cơ sở và số khách mang đi.
- **D13.45:** lịch gửi báo cáo tự động, gồm bảng `report_schedules`, `report_delivery_logs`, hàng đợi và mailer.
- **D09:** cọc đặt bàn bằng chuyển khoản (C07) chưa vào sổ; chưa có `cash_movements.kind` và `finance_voucher_id`.

## Đăng nhập và sao lưu (ghi 2026-12-23)
- **F01.09, F01.12:** xong 2026-12-24, `/login` khóa tạm theo tài khoản khi sai 5 lần (`LoginAttemptService`).
- **F01.04:** xong 2026-12-23. Link hiện khi quán đã có hộp thư gửi mã.
- **F07.13:** chuyển "Sao lưu ngay" sang chạy nền khi dữ liệu lớn (177 MB mất khoảng 19 giây trong một lượt mở trang).
- **F07.17:** `cafe:restore` chưa thay được dữ liệu MySQL.

## Màn hình và phân quyền (ghi 2026-12-23)
- **Màn trùng đã ẩn khỏi menu (2026-12-23):** code và địa chỉ của các màn đã ẩn vẫn còn, danh sách ở `docs/reports/giai-doan-1.md`. Muốn xóa hẳn phải hỏi chủ quán, và chuyển các test đang gọi vào địa chỉ cũ (`CafeFlowTest`, `PosCoreTest`, `OperationsCoreTest`, `WebsiteTest`).
- **B02, D02:** khóa bàn, tách món sang bàn khác, sửa nhiều món và nhập xuất file chỉ có ở màn chủ quán đã ẩn; cần thì đưa sang `staff/floor` và `admin/products`.
- **D04:** combo đã bán được ở quầy, QR và web (2026-12-29). Nhóm món cho khách chọn vẫn khai báo bằng JSON trong form Combo, chưa có ô nhập trực quan.
- **F03.15, F03.18:** lỗi hệ thống mới báo khi sao lưu lỗi; chưa có âm thanh, email, SMS, thông báo đẩy.
- **F04:** `AuditRecorder` và `AuditQueryService` chưa nối vào màn nào, chưa có test; chưa có xuất nhật ký (F04.17) và phát hiện bất thường (F04.18).

## Rà soát ngày 2026-12-24
- **A05:** `A05_QrOrderController` và `QrOrderService` (791 dòng) không có route, không có test, thiếu view `website.a05.bill`, `website.a05.staff_access`. QR tại bàn đang chạy bằng `CafeController`. Chờ chủ quán chọn lưu trữ hay hoàn thiện.
- **Route phân hệ A:** `routes/domain_a.php` vẫn đọc `docs/routes-proposals/`, nhưng chưa có file A nào ở đó nên không nạp gì. `domain_ef.php` đã ghép thẳng như `domain_b`, `domain_c`, `domain_d`.
- **C03, C04, F03:** xong 2026-12-24. Việc hẹn giờ xử lý riêng từng công thức, từng lịch kiểm kê, từng nguồn thông báo; một mục hỏng không chặn các mục còn lại, cảnh báo ghi một lần mỗi ngày.
- **D02, C03:** công thức Americano (#3) đang trừ cả Robusta 24 g lẫn Arabica 23,4 g mỗi ly. Món #56 cùng tên đã ẩn.
- **A08:** mã nguồn và migration khóa tạm cho khách đã xong 2026-12-24 (`docs/reports/A08.md`). Migration `2026_12_24_200000_add_login_lock_to_customers` đã chạy trên dữ liệu quán lúc 20:17 cùng ngày, chủ quán duyệt; bản thử và bản thực hành cũng đã chạy. Quán mở khóa cho khách ở trang chi tiết khách (E01). Trước khi mở web ra internet cần thêm CAPTCHA, vì ai cũng có thể cố tình gõ sai để khóa tài khoản của khách.
- **Danh sách id dài (E01, E03, E04, D02):** đã dùng `whereIntegerInRaw` để không chạm giới hạn số biến của SQLite, test ở `LargeIdListTest`. `CustomerMergeService` vẫn dùng `whereNotIn` vì danh sách chỉ gồm món yêu thích, nhóm và chiến dịch của một khách.
- **C04:** `ingredients.avg_cost` là `DECIMAL(14,4)`, giá vốn của 1 đơn vị tồn (1 g, 1 ml) nên có phần lẻ. `reports.blade.php` chỉ làm tròn lúc hiển thị; cột Giá trị tính từ số gốc.
- **`env()` ngoài `config/`:** `TESSERACT_BINARY` đã đọc qua `config('cafe.tesseract')`. Lệnh tạo chủ quán trong `routes/console.php` vẫn đọc `AN_NAM_OWNER_EMAIL`, `AN_NAM_OWNER_PASSWORD` bằng `env()`: không đưa mật khẩu vào config vì `config:cache` ghi nó ra file.
- **`scripts/start-local.ps1`:** xong 2026-12-24, `.env` dùng SQLite thì nó chỉ đường sang `chay-web.bat`. Đã chạy thử trọn vẹn với một MySQL 8.4 tạm ở cổng 3307, chưa thử với dữ liệu MySQL cũ của máy (`docs/reports/F07.md`).
- **`resources/views/welcome.blade.php`:** trang mẫu của Laravel, không nơi nào gọi, đã xóa 2026-12-24.
- **SampleBusinessSeeder:** nhãn khách mẫu nay lưu dạng danh sách JSON (sửa 2026-12-24). Trước đó MySQL từ chối, còn SQLite nhận nhưng trang khách không hiện nhãn.
- **Màn chưa có:** `e05.index` (chiến dịch) và `e06.index` (khiếu nại) chưa có route, chỗ gọi đã bọc `Route::has`.
- **Nhật ký khi chạy test:** xong 2026-12-29, `phpunit.xml` đặt `LOG_CHANNEL=null` nên test không ghi vào `storage/logs` của quán.
- **Chạy nhiều nhóm test cùng lúc:** đặt `TEST_TOKEN` khác nhau cho từng nhóm. Không đặt thì các test dùng `Storage::fake` (C03, F07…) xóa tệp giả của nhau và báo lỗi ngẫu nhiên.
- **Số truy vấn mỗi trang (đo 2026-12-29, dữ liệu mẫu 107 món, trước → sau khi gom):** `mgmt/d02` 1.357 → 27, `ops/c03` 832 → 34, `mgmt/d12` 605 → 148; nội dung trang giống hệt trước khi gom. Test giữ mức này: `D02ListQueryCountTest`, `RecipeListQueryCountTest`, `D12FinanceAndLiveTest`. Còn lại ở `mgmt/d12`: công nợ vẫn đọc theo từng nhà cung cấp (`SupplierDebtService`, 4 truy vấn mỗi nhà).
- **Ca két #15 (mở từ 16/12):** xong 2026-12-29, chủ quán đã đếm két và chốt ca lúc 21:41.
