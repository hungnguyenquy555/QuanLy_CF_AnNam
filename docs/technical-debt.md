# Nợ kỹ thuật

Danh sách việc đã biết nhưng chưa làm. Mỗi mục ghi nguồn, phạm vi và điều kiện xong.

## D11 — Hồ sơ tài sản (cập nhật 2026-12-31)
- **Đã xong:** toàn bộ 7 cột còn lại (`specs`, `device_code`, `pos_station`, `document_ref`, `related_cost`, `warranty_supplier_id`, `maintenance_interval_days`) cùng `work_done`, `vendor_name` và liên kết phiếu chi D08 đã có (`method = link_voucher`, D11.15). `related_cost` chỉ Chủ quán và Kế toán xem/nhập (RBAC server-side). Test: `D11ExtendedFieldsAndVoucherLinkTest`.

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
- **D04:** xong 2026-12-31. Combo đã bán được ở quầy, QR và web (2026-12-29). Form tạo/sửa đã có ô nhập trực quan cho nhóm món khách tự chọn (thêm/xóa nhóm, món, lọc size, phụ thu số nguyên VND), giữ tương thích ngược JSON `choice_groups_json` cho API. Test: `D04ChoiceGroupsUiTest`.
- **F03.15, F03.18:** lỗi hệ thống mới báo khi sao lưu lỗi; chưa có âm thanh, email, SMS, thông báo đẩy.
- **F04:** `AuditRecorder` và `AuditQueryService` chưa nối vào màn nào, chưa có test; chưa có xuất nhật ký (F04.17) và phát hiện bất thường (F04.18).

## Rà soát ngày 2026-12-24
- **A05:** xong 2026-12-31. Đã xóa `A05_QrOrderController` và `QrOrderService` (791 dòng code chết, thiếu view); lịch sử git (`1b61b02`) vẫn lưu nếu cần tham chiếu. QR tại bàn chạy bằng `CafeController`.
- **Route phân hệ A:** xong 2026-12-31. `routes/domain_a.php` đã dọn vòng lặp rỗng đọc `docs/routes-proposals/`, chỉ giữ ghi chú trỏ sang `web.php` và `srs-a08-customer.php`.
- **C03, C04, F03:** xong 2026-12-24. Việc hẹn giờ xử lý riêng từng công thức, từng lịch kiểm kê, từng nguồn thông báo; một mục hỏng không chặn các mục còn lại, cảnh báo ghi một lần mỗi ngày.
- **D02, C03:** công thức Americano (#3) đang trừ cả Robusta 24 g lẫn Arabica 23,4 g mỗi ly. Món #56 cùng tên đã ẩn.
- **A08:** mã nguồn và migration khóa tạm cho khách đã xong 2026-12-24 (`docs/reports/A08.md`). Migration `2026_12_24_200000_add_login_lock_to_customers` đã chạy trên dữ liệu quán lúc 20:17 cùng ngày, chủ quán duyệt; bản thử và bản thực hành cũng đã chạy. Quán mở khóa cho khách ở trang chi tiết khách (E01). CAPTCHA (Cloudflare Turnstile), ép HTTPS và webhook đối chiếu chuyển khoản đã xong ngày 2026-12-31 (`docs/reports/pr2-bao-mat-chuyen-khoan.md`), tự bật khi điền khóa trong `.env`.
- **Danh sách id dài (E01, E03, E04, D02):** đã dùng `whereIntegerInRaw` để không chạm giới hạn số biến của SQLite, test ở `LargeIdListTest`. `CustomerMergeService` vẫn dùng `whereNotIn` vì danh sách chỉ gồm món yêu thích, nhóm và chiến dịch của một khách.
- **C04:** `ingredients.avg_cost` là `DECIMAL(14,4)`, giá vốn của 1 đơn vị tồn (1 g, 1 ml) nên có phần lẻ. `reports.blade.php` chỉ làm tròn lúc hiển thị; cột Giá trị tính từ số gốc.
- **`env()` ngoài `config/`:** `TESSERACT_BINARY` đã đọc qua `config('cafe.tesseract')`. Lệnh tạo chủ quán trong `routes/console.php` vẫn đọc `CAFE_OWNER_EMAIL`, `CAFE_OWNER_PASSWORD` bằng `env()`: không đưa mật khẩu vào config vì `config:cache` ghi nó ra file.
- **`scripts/start-local.ps1`:** xong 2026-12-24, `.env` dùng SQLite thì nó chỉ đường sang `chay-web.bat`. Đã chạy thử trọn vẹn với một MySQL 8.4 tạm ở cổng 3307, chưa thử với dữ liệu MySQL cũ của máy (`docs/reports/F07.md`).
- **`resources/views/welcome.blade.php`:** trang mẫu của Laravel, không nơi nào gọi, đã xóa 2026-12-24.
- **SampleBusinessSeeder:** nhãn khách mẫu nay lưu dạng danh sách JSON (sửa 2026-12-24). Trước đó MySQL từ chối, còn SQLite nhận nhưng trang khách không hiện nhãn.
- **Màn chưa có:** `e05.index` (chiến dịch) và `e06.index` (khiếu nại) chưa có route, chỗ gọi đã bọc `Route::has`.
- **Nhật ký khi chạy test:** xong 2026-12-29, `phpunit.xml` đặt `LOG_CHANNEL=null` nên test không ghi vào `storage/logs` của quán.
- **Chạy nhiều nhóm test cùng lúc:** đặt `TEST_TOKEN` khác nhau cho từng nhóm. Không đặt thì các test dùng `Storage::fake` (C03, F07…) xóa tệp giả của nhau và báo lỗi ngẫu nhiên.
- **Số truy vấn mỗi trang (đo 2026-12-29, dữ liệu mẫu 107 món, trước → sau khi gom):** `mgmt/d02` 1.357 → 27, `ops/c03` 832 → 34, `mgmt/d12` 605 → 148; nội dung trang giống hệt trước khi gom. Cập nhật 2026-12-31: đã gom truy vấn theo lô trong `SupplierDebtService::dueSchedule()` (O(1), tối đa 5 truy vấn dù có 12 hay nhiều nhà cung cấp) và tái sử dụng `openItems()` trong `DashboardFinanceService::debts()` và `D10_DebtController::index()` (tối đa 7 truy vấn). Đo trên dữ liệu quán hiện tại (không có NCC/nợ): `DashboardService::build()` chạy **42 truy vấn**. Test giữ mức này: `D02ListQueryCountTest`, `RecipeListQueryCountTest`, `D12FinanceAndLiveTest`.
- **Trang cũ `/admin/business` (đã ẩn khỏi menu):** form lương, chi phí và nộp/rút quỹ ở đây vẫn lập phiếu tiền mặt mà không qua két. Dùng D07, D08, D09 thay thế.
- **Ca két #15 (mở từ 16/12):** xong 2026-12-29, chủ quán đã đếm két và chốt ca lúc 21:41.
