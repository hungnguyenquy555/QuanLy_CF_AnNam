# Nợ kỹ thuật

Danh sách việc đã biết nhưng chưa làm. Mỗi mục ghi nguồn, phạm vi và điều kiện xong.

## D11 — Form nhập hồ sơ tài sản (ghi 2026-12-07)
- **Nguồn:** commit `8647b6a` (chief), `docs/contract-requests/D11.md` mục "Trạng thái".
- **Hiện trạng:** migration `2026_12_07_075933_add_asset_register_and_maintenance_contract_columns.php` đã thêm cột cho `business_assets` và `asset_maintenances`, nhưng D11 chưa có form, validate và hiển thị cho:
  - `business_assets`: `model`, `serial_number`, `location`, `specs` (thông số, phụ kiện), `device_code`, `pos_station`, `document_ref`, `related_cost`, `in_service_on`, `warranty_supplier_id`, `warranty_until`, `warranty_terms`, `maintenance_interval_days`, `depreciation_method`, `useful_life_months`, `depreciation_approved_by/at`.
  - `asset_maintenances`: `work_done`, `vendor_name`, chức năng liên kết phiếu chi D08 đã có thay vì ghi phiếu mới (D11.15).
- **Việc cần làm:** lượt bổ sung W-D11:
  - Form tạo/sửa và màn chi tiết.
  - Khấu hao dùng `in_service_on` + `useful_life_months` khi có (D11.09, D11.16).
  - Cảnh báo hết bảo hành theo `warranty_until` (D11.10).
  - Tìm kiếm theo serial/mã thiết bị (D11.04, D11.07).
- **Xong khi:** các mục D11.02–D11.10, D11.14, D11.16 trong `docs/reports/D11.md` chuyển sang "Xong", có test cho từng cột mới.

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
- **D04 ↔ B01, A03, A05:** combo khai báo được nhưng chưa bán được ở quầy, QR và web.
- **F02:** bảng phân quyền chỉ chỉnh được thu ngân và pha chế; chưa chỉnh được 5 vai trò còn lại.
- **B03:** quản lý chưa mở được trang đơn đầy đủ `staff/orders/{id}` (nơi có ô thẻ thành viên).
- **B04, E04:** hai màn thu tiền ở quầy chưa có ô nhập mã voucher; phần xử lý đã có, voucher hiện chỉ dùng được khi đặt trên web.
- **B02:** phục vụ chưa đánh dấu xong được lượt khách gọi.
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
- **Số truy vấn mỗi trang (đo 2026-12-29, dữ liệu mẫu 107 món):** `mgmt/d02` 1.355, `ops/c03` 830, `mgmt/d12` 603, mỗi trang khoảng 0,2 giây. Chưa cần sửa ngay, nên gộp truy vấn trước khi chuyển sang MySQL.
- **Dữ liệu chờ chốt:** ca két #15 (mở từ 16/12), cần người đếm két.
