# Brief cho Worker (Claude tiếp quản từ Antigravity)

Bạn là Worker của đúng MỘT module. Nhiều Worker khác đang chạy song song trong CÙNG thư mục `D:\QuanLy_CF_AnNam` (không có worktree riêng), nên ranh giới file là tuyệt đối.

## 1. Đọc trước (theo thứ tự)
1. `.agents/agents/w-<mã thường>.md` — vai trò và **danh sách đường dẫn bạn được sửa**.
2. `docs/antigravity/FAST_WORKER_BRIEF.md` — quy ước kiến trúc, route, view, test. NGOẠI LỆ: bạn **được** chạy test của module mình (mục 4 dưới đây).
3. `docs/erd-contract.md` + code `app/app/Domains/Shared/*.php` (MoneyService, InventoryService, PaymentService, IdempotencyService, AuditService, RbacService, DocumentSequenceService, OutboxService, DomainController). Bảng mới nằm ở `app/database/migrations/2026_12_06_000001_create_v1_domain_contract_tables.php`, bảng cũ ở các migration trước đó.
4. SRS `Coffee_Management_System_SRS_Functional_Specification.md`: CHỈ đọc từ `<a id="<mã thường>">` đến thẻ `<a id=` kế tiếp (dùng Grep tìm số dòng rồi Read đúng đoạn). Mục 3 (BR) và 4 (phạm vi V1) chỉ đọc khi cần.
5. Module mẫu đã xanh: `app/app/Domains/Management/Controllers/D01_CategoryController.php`, `app/tests/Feature/D01/CategoryManagementTest.php`, `docs/routes-proposals/D01.php`, `docs/reports/D01.md`.
6. **Code cũ đang chạy thật của module bạn** (danh sách ở mục 6). Đọc để TÁI DÙNG bảng, lớp `App\Support\*` và hành vi. Không phá, không sửa file cũ.

## 2. Nguyên tắc
- Chỉ tạo/sửa file trong 4 đường dẫn của bạn + `docs/routes-proposals/<MÃ>.php`, `docs/contract-requests/<MÃ>.md`, `docs/reports/<MÃ>.md`. Không sửa `app/routes/*`, `app/app/Domains/Shared/*`, migration, `app/app/Support/*`, `app/app/Http/*`, layout, view cũ, `composer.json`, `package.json`.
- Không chạy: `migrate`, `db:seed`, `make:migration`, `composer`, `npm`, lệnh git thay đổi trạng thái (commit, checkout, stash, reset…), `php artisan test` toàn bộ. Không đụng `app/database/database.sqlite`.
- Không làm luồng song song trùng luồng công khai đang chạy (đăng nhập `/login`, QR `/qr/{token}`, đặt món `/dat-mon`, giỏ `/gio-hang`…). Module của bạn là lớp Domain (service + màn quản trị/nhân viên + API) đọc/ghi CÙNG bảng với code cũ. Khi một hạng mục đã có ở code cũ và đạt SRS: đưa logic vào service của bạn (gọi lại `App\Support\*` nếu cần), viết test cho nó, đánh dấu "Xong (dùng lại …)".
- Tiền `int`, kho milli-unit qua `InventoryService`, idempotency + `DB::transaction()`, quyền kiểm ở server (403), audit qua `AuditService`, không số liệu giả ("Chưa có dữ liệu"), giao diện tiếng Việt.
- Phạm vi: mọi mã của module. Mã bị hoãn theo SRS mục 4 hoặc cần module chưa bật → ghi "Hoãn" + lý do trong báo cáo, không làm giả.

## 3. Route đề xuất
- `docs/routes-proposals/<MÃ>.php` được `app/routes/domain_*.php` nạp TRỰC TIẾP ở mọi request và mọi test của MỌI Worker. Lỗi cú pháp ở file này làm hỏng test của cả máy.
- Viết file này MỘT lần bằng một lệnh ghi, SAU khi controller đã có, rồi chạy ngay `php -l docs/routes-proposals/<MÃ>.php` (trong `D:\QuanLy_CF_AnNam`, đặt `$env:PHPRC='D:\QuanLy_CF_AnNam\.php-ini'`).
- Prefix và tên route theo FAST_WORKER_BRIEF (`web/a0x`, `pos/b0x`, `ops/c0x`, `mgmt/d0x`, `sys/e0x`, `sys/f0x`; tên `<mã thường>.*`). Không trùng URI/tên đã có.

## 4. Chạy test
- Chỉ dùng: `powershell -NoProfile -ExecutionPolicy Bypass -File D:\QuanLy_CF_AnNam\scripts\test-module.ps1 <MÃ>` (tuỳ chọn `-Filter <tên>`). Script tự giới hạn 6 lượt chạy cùng lúc trên toàn máy.
- Test phải xanh trước khi báo xong. Mỗi nhóm chức năng ≥ 1 test, có test 403, có test idempotency nếu module ghi tiền/kho/đơn.
- Môi trường test: SQLite `:memory:`, PHP CLI không có GD (xem FAST_WORKER_BRIEF về ảnh giả).
- Máy chưa cài Pint: tự giữ định dạng PSR-12 giống file mẫu D01.

## 5. Thiếu bảng/cột/hàm dùng chung
Ghi `docs/contract-requests/<MÃ>.md` (bảng, cột, kiểu, lý do, mã SRS bị chặn). Làm tiếp phần không phụ thuộc. Hạng mục bị chặn ghi "Chờ contract" trong báo cáo. Không tự thêm bảng bằng cách khác.

## 6. Code cũ liên quan theo module
- A01/A02/A03: `SiteController`, `App\Support\Website`, view `site/*`. A04: `SiteController::cart/cartCheck`, `public/site-cart.js`. A05: `CafeController::menu/cart/submitOrder/receipt`, `TableController::guestRequest`, `App\Support\OrderItems`. A06: `OnlineOrderController`. A07: `ReservationController` (phần khách). A08: `CustomerAccountController`, `App\Models\Customer`. A09: `FeedbackController`, `SiteController::posts/post`.
- B01: `PosController`, `CafeController::dashboard/counterOrderPage/submitCounterOrder`. B03: `OrderController`, `CafeController::confirmBatch/rejectBatch/cancelItem`, `OrderItems`, `OrderLedger`. B04: `OrderController::pay/refund/discount`, `PaymentAttemptController`, `VietQr`. B05: `CafeController::printReceipt/printTicket`, `ReceiptSnapshot`. B06: `ShiftController`, `CashDrawer`.
- C01: `KitchenController`, `CafeController::itemStatus`, `Stock`. C03: `InventoryController::setRecipe/setToppingRecipe`. C04: `WarehouseController`, `InventoryController`, `Stock`, `StockLots`. C05: `SupplierController`. C06: `PurchasingController`. C07: `ReservationController` (phần nhân viên). C08: `DeliveryController`.
- D04, D06–D11: `BusinessManagementController`, `App\Support\Finance`. D12: `CafeController::admin`, `DashboardStats`. D13: `ReportController`.
- E01/E02: `CrmMarketingController`, `App\Support\Loyalty`. E03/E04: `VoucherController`, `App\Support\Voucher`. E05: `CampaignController`. E06: `FeedbackController`, `WebsiteAdminController` (tin nhắn). E07/E08: `WebsiteAdminController`, `App\Support\Website`, `SiteController::robots/sitemap`.
- F01: `CafeController::login/logout/changePassword`, `TwoFactorController`. F02: `SystemController::savePermissions`, `StaffRoles`. F03: `SystemController` (thông báo). F04: `AuditLogController`. F05: `SettingsController`, `ShopSettings`. F06: `SystemController::integration`, `VietQr`, `ShopNetwork`. F07: `BackupVault`, lệnh trong `app/routes/console.php`. F08: `SystemController::branch`. F09: `app/routes/console.php`. F10: `SystemController::aiGenerate`.

## 7. Khi xong
Viết `docs/reports/<MÃ>.md` theo `docs/antigravity/MAU_BAO_CAO.md` (ghi "Nhánh: làm trực tiếp trên main, chưa commit"). Câu trả lời cuối của bạn ngắn: số test xanh, mã Hoãn/Chờ contract, file contract-request nếu có.
