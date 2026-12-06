# HIẾN PHÁP DỰ ÁN AN NAM CAFE — ĐA TRÍ TUỆ (CLAUDE, CODEX, ANTIGRAVITY)

## 1. QUY TẮC GỐC CỦA DỰ ÁN (BẮT BUỘC GIỮ NGUYÊN)
- Thư mục mã nguồn Laravel nằm trong `app/` (mọi lệnh `php artisan`, `composer`, `npm` đều chạy bên trong `D:\QuanLy_CF_AnNam\app`).
- Run `php artisan db:seed --class=DemoCafeSeeder` in `app` for demo data; rerunning it creates no duplicates.
- Prefer existing tests over verification scripts or tinker when tests cover the functionality.
- If a frontend change doesn't show or Vite manifest errors appear, run `npm run build` in `app`.
- Keep the existing directory structure (`app/app`, `app/routes`, `app/resources/views`, `app/database`, `app/tests`); ask before creating new base folders outside `app/app/Domains/`.
- Ask before changing application dependencies (`composer.json`, `package.json`).

## 2. PHÂN VAI: ĐA TRÍ TUỆ (CLAUDE, CODEX, ANTIGRAVITY) CÙNG CODE & KIỂM TRA CHÉO
- **Quyền bình đẳng:** Cả 3 nền tảng (Antigravity, Claude Code, Codex/ChatGPT) đều tham gia VIẾT CODE, CHẠY TEST và REVIEW.
- **Chia để trị (Ranh giới lãnh thổ):** Để tránh xung đột ghi đè file, cháy hạn mức Token và lỗi khóa Git, tại cùng một thời điểm, mỗi AI phải nhận một Phân hệ (Domain) hoàn toàn độc lập. 
  - *Ví dụ:* Claude nhận Phân hệ A (Website), Codex nhận Phân hệ B (POS), Antigravity chạy cụm Phân hệ C (KDS & Kho). 
  - Tuyệt đối không để 2 AI cùng sửa một file hoặc cùng chạy các lệnh cài đặt (`composer`, `npm`) tại cùng một thời điểm.
- **Vòng lặp Kiểm tra chéo (Cross-Review):**
  - Khi AI (1) code xong một module -> Đẩy lên nhánh riêng (ví dụ: `feat/domain-a`) và tạo Pull Request (PR) vào `main`.
  - AI (2) hoặc AI (3) sẽ chuyển vai trò thành Reviewer: Kéo code từ nhánh đó về, đối chiếu với SRS, tự động chạy test, và **được quyền trực tiếp sửa code** nếu phát hiện vi phạm quy tắc nghiệp vụ (BR) trước khi báo cáo chủ dự án merge.

---

## 3. THÔNG TIN HỆ THỐNG & STACK
- **Tech Stack:** PHP 8.4, Laravel 13, MySQL 8.4 (`127.0.0.1:3307`), Blade + Vanilla JS.
- **Tài liệu gốc:** `Coffee_Management_System_SRS_Functional_Specification.md` (54 module, 1.034 hạng mục chức năng: `A01.01` -> `F10.20`).
- **Môi trường kiểm thử:** SQLite `:memory:` (cấu hình trong `app/phpunit.xml` để các AI chạy test song song không xung đột MySQL).

---

## 4. SƠ ĐỒ TỔ CHỨC 61 AGENT (3 TẦNG)

### Tầng 1: Tổng chỉ huy (`chief`)
- **Phạm vi độc quyền:** `app/database/migrations/*`, `docs/erd-contract.md`, `app/routes/web.php`, `app/app/Domains/Shared/*`, tạo khung rỗng `app/routes/domain_*.php` (sau đó mỗi lead tự ghép route vào file `domain_*.php` của phân hệ mình), `app/tests/Feature/E2E/*`.
- **Nhiệm vụ:**
  1. Giai đoạn 0: sinh migration V1 một lần, viết `docs/erd-contract.md`, viết dịch vụ dùng chung trong `app/app/Domains/Shared/` (tính tiền, phân bổ giảm giá, kho reserve/consume/release, ghi payment, audit, idempotency).
  2. Giai đoạn 1–3: Phối hợp điều hướng 6 Trưởng phân hệ, mỗi người một git worktree riêng (`workspace: branch`).
  3. Ghép route từ `docs/routes-proposals/`, xử lý `docs/contract-requests/`, chạy E2E-01 -> E2E-34.

### Tầng 2: Trưởng phân hệ (6 agent)
1. `lead-a` (`feat/domain-a`): `w-a01` -> `w-a09` — Phân hệ A (Website & QR).
2. `lead-b` (`feat/domain-b`): `w-b01` -> `w-b06` — Phân hệ B (Bán hàng POS).
3. `lead-c` (`feat/domain-c`): `w-c01` -> `w-c08` — Phân hệ C (Vận hành KDS & Kho).
4. `lead-d` (`feat/domain-d`): `w-d01` -> `w-d13` — Phân hệ D (Quản trị & Báo cáo).
5. `lead-e` (`feat/domain-e`): `w-e01` -> `w-e08` — Phân hệ E (CRM & Marketing).
6. `lead-f` (`feat/domain-f`): `w-f01` -> `w-f10` — Phân hệ F (Quản trị hệ thống).

### Tầng 3: 54 Fast Worker (mỗi Fast Worker = đúng 1 module)
Mỗi Fast Worker chỉ đọc đúng mục module của mình trong SRS và chỉ tạo/sửa file trong **đúng 4 đường dẫn được cấp** (Service, Controller, Blade View, Feature Test), cộng thêm `docs/routes-proposals/<MÃ>.php`, `docs/contract-requests/<MÃ>.md`, `docs/reports/<MÃ>.md`.

---

## 5. BẢNG PHÂN CÔNG 54 FAST WORKER & RANH GIỚI FILE CỨNG

### Phân hệ A — Website khách hàng (`app/app/Domains/Website/`, route: `app/routes/domain_a.php`)
- `W-A01` (Module `A01` - Trang chủ): `Services/A01_Home/`, `Controllers/A01_HomeController.php`, `app/resources/views/website/a01/`, `app/tests/Feature/A01/`
- `W-A02` (Module `A02` - Giới thiệu quán): `Services/A02_About/`, `Controllers/A02_AboutController.php`, `app/resources/views/website/a02/`, `app/tests/Feature/A02/`
- `W-A03` (Module `A03` - Menu trực tuyến): `Services/A03_Menu/`, `Controllers/A03_MenuController.php`, `app/resources/views/website/a03/`, `app/tests/Feature/A03/`
- `W-A04` (Module `A04` - Giỏ hàng): `Services/A04_Cart/`, `Controllers/A04_CartController.php`, `app/resources/views/website/a04/`, `app/tests/Feature/A04/`
- `W-A05` (Module `A05` - QR tại bàn): `Services/A05_QrOrder/`, `Controllers/A05_QrOrderController.php`, `app/resources/views/website/a05/`, `app/tests/Feature/A05/`
- `W-A06` (Module `A06` - Đặt món trực tuyến): `Services/A06_OnlineOrder/`, `Controllers/A06_OnlineOrderController.php`, `app/resources/views/website/a06/`, `app/tests/Feature/A06/`
- `W-A07` (Module `A07` - Đặt bàn trực tuyến): `Services/A07_Reservation/`, `Controllers/A07_ReservationController.php`, `app/resources/views/website/a07/`, `app/tests/Feature/A07/`
- `W-A08` (Module `A08` - Tài khoản khách hàng): `Services/A08_CustomerAuth/`, `Controllers/A08_CustomerAuthController.php`, `app/resources/views/website/a08/`, `app/tests/Feature/A08/`
- `W-A09` (Module `A09` - Tin tức & Đánh giá): `Services/A09_ContentReview/`, `Controllers/A09_ContentReviewController.php`, `app/resources/views/website/a09/`, `app/tests/Feature/A09/`

### Phân hệ B — Bán hàng POS (`app/app/Domains/Pos/`, route: `app/routes/domain_b.php`)
- `W-B01` (Module `B01` - Màn hình POS): `Services/B01_PosScreen/`, `Controllers/B01_PosScreenController.php`, `app/resources/views/pos/b01/`, `app/tests/Feature/B01/`
- `W-B02` (Module `B02` - Bàn & Khu vực): `Services/B02_TableArea/`, `Controllers/B02_TableAreaController.php`, `app/resources/views/pos/b02/`, `app/tests/Feature/B02/`
- `W-B03` (Module `B03` - Quản lý đơn hàng): `Services/B03_Order/`, `Controllers/B03_OrderController.php`, `app/resources/views/pos/b03/`, `app/tests/Feature/B03/`
- `W-B04` (Module `B04` - Thanh toán): `Services/B04_Payment/`, `Controllers/B04_PaymentController.php`, `app/resources/views/pos/b04/`, `app/tests/Feature/B04/`
- `W-B05` (Module `B05` - Hóa đơn & Phiếu in): `Services/B05_Invoice/`, `Controllers/B05_InvoiceController.php`, `app/resources/views/pos/b05/`, `app/tests/Feature/B05/`
- `W-B06` (Module `B06` - Ca bán & Két tiền): `Services/B06_CashShift/`, `Controllers/B06_CashShiftController.php`, `app/resources/views/pos/b06/`, `app/tests/Feature/B06/`

### Phân hệ C — Quản lý vận hành (`app/app/Domains/Operations/`, route: `app/routes/domain_c.php`)
- `W-C01` (Module `C01` - Pha chế KDS): `Services/C01_Kds/`, `Controllers/C01_KdsController.php`, `app/resources/views/ops/c01/`, `app/tests/Feature/C01/`
- `W-C02` (Module `C02` - Nguyên vật liệu): `Services/C02_Ingredient/`, `Controllers/C02_IngredientController.php`, `app/resources/views/ops/c02/`, `app/tests/Feature/C02/`
- `W-C03` (Module `C03` - Công thức BOM): `Services/C03_Bom/`, `Controllers/C03_BomController.php`, `app/resources/views/ops/c03/`, `app/tests/Feature/C03/`
- `W-C04` (Module `C04` - Quản lý kho): `Services/C04_Inventory/`, `Controllers/C04_InventoryController.php`, `app/resources/views/ops/c04/`, `app/tests/Feature/C04/`
- `W-C05` (Module `C05` - Nhà cung cấp): `Services/C05_Supplier/`, `Controllers/C05_SupplierController.php`, `app/resources/views/ops/c05/`, `app/tests/Feature/C05/`
- `W-C06` (Module `C06` - Mua hàng & Nhập hàng): `Services/C06_Purchase/`, `Controllers/C06_PurchaseController.php`, `app/resources/views/ops/c06/`, `app/tests/Feature/C06/`
- `W-C07` (Module `C07` - Tiếp nhận đặt bàn): `Services/C07_BookingOps/`, `Controllers/C07_BookingOpsController.php`, `app/resources/views/ops/c07/`, `app/tests/Feature/C07/`
- `W-C08` (Module `C08` - Quản lý giao hàng): `Services/C08_Delivery/`, `Controllers/C08_DeliveryController.php`, `app/resources/views/ops/c08/`, `app/tests/Feature/C08/`

### Phân hệ D — Quản trị kinh doanh (`app/app/Domains/Management/`, route: `app/routes/domain_d.php`)
- `W-D01` (Module `D01` - Danh mục SP): `Services/D01_Category/`, `Controllers/D01_CategoryController.php`, `app/resources/views/admin/d01/`, `app/tests/Feature/D01/`
- `W-D02` (Module `D02` - Sản phẩm): `Services/D02_Product/`, `Controllers/D02_ProductController.php`, `app/resources/views/admin/d02/`, `app/tests/Feature/D02/`
- `W-D03` (Module `D03` - Size & Topping): `Services/D03_Modifier/`, `Controllers/D03_ModifierController.php`, `app/resources/views/admin/d03/`, `app/tests/Feature/D03/`
- `W-D04` (Module `D04` - Quản lý Combo): `Services/D04_Combo/`, `Controllers/D04_ComboController.php`, `app/resources/views/admin/d04/`, `app/tests/Feature/D04/`
- `W-D05` (Module `D05` - Nhân viên): `Services/D05_Employee/`, `Controllers/D05_EmployeeController.php`, `app/resources/views/admin/d05/`, `app/tests/Feature/D05/`
- `W-D06` (Module `D06` - Lịch & Chấm công): `Services/D06_Attendance/`, `Controllers/D06_AttendanceController.php`, `app/resources/views/admin/d06/`, `app/tests/Feature/D06/`
- `W-D07` (Module `D07` - Tiền lương): `Services/D07_Payroll/`, `Controllers/D07_PayrollController.php`, `app/resources/views/admin/d07/`, `app/tests/Feature/D07/`
- `W-D08` (Module `D08` - Quản lý thu chi): `Services/D08_ExpenseIncome/`, `Controllers/D08_ExpenseIncomeController.php`, `app/resources/views/admin/d08/`, `app/tests/Feature/D08/`
- `W-D09` (Module `D09` - Sổ quỹ & Dòng tiền): `Services/D09_Cashbook/`, `Controllers/D09_CashbookController.php`, `app/resources/views/admin/d09/`, `app/tests/Feature/D09/`
- `W-D10` (Module `D10` - Quản lý công nợ): `Services/D10_Debt/`, `Controllers/D10_DebtController.php`, `app/resources/views/admin/d10/`, `app/tests/Feature/D10/`
- `W-D11` (Module `D11` - Tài sản & Thiết bị): `Services/D11_Asset/`, `Controllers/D11_AssetController.php`, `app/resources/views/admin/d11/`, `app/tests/Feature/D11/`
- `W-D12` (Module `D12` - Dashboard): `Services/D12_Dashboard/`, `Controllers/D12_DashboardController.php`, `app/resources/views/admin/d12/`, `app/tests/Feature/D12/`
- `W-D13` (Module `D13` - Báo cáo thống kê): `Services/D13_Report/`, `Controllers/D13_ReportController.php`, `app/resources/views/admin/d13/`, `app/tests/Feature/D13/`

### Phân hệ E — CRM & Marketing (`app/app/Domains/Crm/`, route: `app/routes/domain_e.php`)
- `W-E01` (Module `E01` - CRM Khách hàng): `Services/E01_Crm/`, `Controllers/E01_CrmController.php`, `app/resources/views/crm/e01/`, `app/tests/Feature/E01/`
- `W-E02` (Module `E02` - Thành viên & Điểm): `Services/E02_Loyalty/`, `Controllers/E02_LoyaltyController.php`, `app/resources/views/crm/e02/`, `app/tests/Feature/E02/`
- `W-E03` (Module `E03` - Khuyến mãi): `Services/E03_Promotion/`, `Controllers/E03_PromotionController.php`, `app/resources/views/crm/e03/`, `app/tests/Feature/E03/`
- `W-E04` (Module `E04` - Quản lý Voucher): `Services/E04_Voucher/`, `Controllers/E04_VoucherController.php`, `app/resources/views/crm/e04/`, `app/tests/Feature/E04/`
- `W-E05` (Module `E05` - Chiến dịch Marketing): `Services/E05_Campaign/`, `Controllers/E05_CampaignController.php`, `app/resources/views/crm/e05/`, `app/tests/Feature/E05/`
- `W-E06` (Module `E06` - Phản hồi & CSKH): `Services/E06_Support/`, `Controllers/E06_SupportController.php`, `app/resources/views/crm/e06/`, `app/tests/Feature/E06/`
- `W-E07` (Module `E07` - CMS Website): `Services/E07_Cms/`, `Controllers/E07_CmsController.php`, `app/resources/views/crm/e07/`, `app/tests/Feature/E07/`
- `W-E08` (Module `E08` - SEO & Analytics): `Services/E08_Seo/`, `Controllers/E08_SeoController.php`, `app/resources/views/crm/e08/`, `app/tests/Feature/E08/`

### Phân hệ F — Quản trị hệ thống (`app/app/Domains/System/`, route: `app/routes/domain_f.php`)
- `W-F01` (Module `F01` - Xác thực & Tài khoản): `Services/F01_Auth/`, `Controllers/F01_AuthController.php`, `app/resources/views/system/f01/`, `app/tests/Feature/F01/`
- `W-F02` (Module `F02` - Vai trò & Phân quyền): `Services/F02_Rbac/`, `Controllers/F02_RbacController.php`, `app/resources/views/system/f02/`, `app/tests/Feature/F02/`
- `W-F03` (Module `F03` - Thông báo): `Services/F03_Notification/`, `Controllers/F03_NotificationController.php`, `app/resources/views/system/f03/`, `app/tests/Feature/F03/`
- `W-F04` (Module `F04` - Audit Log): `Services/F04_Audit/`, `Controllers/F04_AuditController.php`, `app/resources/views/system/f04/`, `app/tests/Feature/F04/`
- `W-F05` (Module `F05` - Cấu hình hệ thống): `Services/F05_Setting/`, `Controllers/F05_SettingController.php`, `app/resources/views/system/f05/`, `app/tests/Feature/F05/`
- `W-F06` (Module `F06` - Tích hợp thiết bị/API): `Services/F06_Integration/`, `Controllers/F06_IntegrationController.php`, `app/resources/views/system/f06/`, `app/tests/Feature/F06/`
- `W-F07` (Module `F07` - Bảo mật & Backup): `Services/F07_SecurityBackup/`, `Controllers/F07_SecurityBackupController.php`, `app/resources/views/system/f07/`, `app/tests/Feature/F07/`
- `W-F08` (Module `F08` - Đa chi nhánh): `Services/F08_Branch/`, `Controllers/F08_BranchController.php`, `app/resources/views/system/f08/`, `app/tests/Feature/F08/`
- `W-F09` (Module `F09` - Vận hành kỹ thuật): `Services/F09_TechOps/`, `Controllers/F09_TechOpsController.php`, `app/resources/views/system/f09/`, `app/tests/Feature/F09/`
- `W-F10` (Module `F10` - AI & Tự động hóa): `Services/F10_Ai/`, `Controllers/F10_AiController.php`, `app/resources/views/system/f10/`, `app/tests/Feature/F10/`

---

## 6. QUY TẮC NGHIỆP VỤ & CHỐNG XUNG ĐỘT BẮT BUỘC
1. **Tiền tệ (BR-02):** VND lưu kiểu số nguyên (`BIGINT`/`INTEGER`), cấm dùng `FLOAT`/`DOUBLE`. Mọi tính toán giá, thuế, giảm giá thực hiện tại Server.
2. **Kho & BOM (BR-03):** Số lượng nguyên liệu dùng `DECIMAL(12,3)`. `available = on_hand - reserved`. Xác nhận đơn -> `reserve`; Bắt đầu pha -> `consume` (1 lần duy nhất); Hủy trước pha -> `release`; Hủy sau pha -> ghi nhận `hao hụt`, tuyệt đối không cộng lại tồn kho.
3. **Bất biến & Audit (BR-04, F04):** Không xóa cứng đơn hàng đã xác nhận, phiếu kho đã post, ca đã chốt hay nhật ký Audit Log. Mọi điều chỉnh phải tạo chứng từ bù/đảo.
4. **Chống trùng lặp (BR-06, F09):** Mọi request tạo đơn, gọi thêm, thanh toán, trừ kho đều phải kiểm tra `idempotency_key` và bọc trong `DB::transaction()`.
5. **Chống xung đột Đa AI (Bắt buộc tuân thủ):**
  - **Giao tiếp qua thư mục `docs/`:** Vì các AI không "nhìn thấy" khung chat của nhau, mọi API mới, bảng Database mới, hoặc tiến độ hoàn thành phải được AI đó tự động ghi chép vào `docs/reports/<MÃ_MODULE>.md` để các AI khác đọc và đồng bộ ngữ cảnh.
  - **Xử lý Git Lock:** Nếu báo lỗi `.git/index.lock`, AI phải tự động chờ (sleep) 15 giây rồi thử lại, tuyệt đối không được tự ý xóa file lock nếu không chắc chắn tiến trình kia đã kết thúc.
  - Không AI nào được chạy `php artisan make:migration`, sửa `app/routes/*.php` hay `app/app/Domains/Shared/*` nếu không thuộc thẩm quyền của Phân hệ đang đảm nhận. Cần route → ghi `docs/routes-proposals/<MÃ>.php`. Cần cột/bảng/hàm dùng chung → ghi `docs/contract-requests/<MÃ>.md`.
  - Tối đa **6 luồng (Fast Worker) chạy `php artisan test` cùng lúc** trên toàn máy. AI chỉ chạy test của thư mục mình đang phụ trách: `php artisan test tests/Feature/<MÃ>`.
  - **Chạy nối tiếp có kiểm soát (Bắt buộc):** Cấm kích hoạt đồng loạt nhiều phân hệ hoặc nhiều Fast Worker cùng lúc. Mỗi lượt điều phối chỉ được chạy **tối đa 2 Fast Worker song song** (cuốn chiếu từng cặp module). Xong cặp này, chạy test xanh (`php artisan test`) rồi mới gọi cặp tiếp theo.