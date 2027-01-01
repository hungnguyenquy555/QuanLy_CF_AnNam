<?php

// Phân hệ D — Quản trị kinh doanh & Báo cáo (D01..D13).
// Route đã được chief ghép trực tiếp từ docs/routes-proposals/ (2026-12-07). Sửa route của phân hệ này tại đây; file đề xuất chỉ còn là lưu trữ.

use App\Domains\Management\Controllers\D01_CategoryController;
use App\Domains\Management\Controllers\D02_ProductController;
use App\Domains\Management\Controllers\D03_ModifierController;
use App\Domains\Management\Controllers\D04_ComboController;
use App\Domains\Management\Controllers\D05_EmployeeController;
use App\Domains\Management\Controllers\D06_AttendanceController;
use App\Domains\Management\Controllers\D07_PayrollController;
use App\Domains\Management\Controllers\D08_ExpenseIncomeController;
use App\Domains\Management\Controllers\D09_CashbookController;
use App\Domains\Management\Controllers\D10_DebtController;
use App\Domains\Management\Controllers\D11_AssetController;
use App\Domains\Management\Controllers\D12_DashboardController;
use App\Domains\Management\Controllers\D13_ReportController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->group(function (): void {
    // ---- D01 (ghép từ docs/routes-proposals/D01.php) ----
    // Đề xuất route cho module D01 — Quản lý danh mục sản phẩm (nạp trong domain_d.php với auth:web + EnsureOwnerTwoFactor).
    Route::prefix('mgmt/d01')->name('d01.')->group(function () {
        Route::get('/', [D01_CategoryController::class, 'index'])->name('index');
        Route::get('/{id}/edit', [D01_CategoryController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::post('/', [D01_CategoryController::class, 'store'])->name('store');
        Route::post('/reorder', [D01_CategoryController::class, 'reorder'])->name('reorder');
        Route::post('/{id}', [D01_CategoryController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/delete', [D01_CategoryController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::post('/{id}/toggle-active', [D01_CategoryController::class, 'toggleActive'])->whereNumber('id')->name('toggle-active');
        Route::post('/{id}/toggle-featured', [D01_CategoryController::class, 'toggleFeatured'])->whereNumber('id')->name('toggle-featured');
        Route::post('/{id}/channels', [D01_CategoryController::class, 'updateChannels'])->whereNumber('id')->name('channels');
        Route::post('/{id}/parent', [D01_CategoryController::class, 'updateParent'])->whereNumber('id')->name('parent');
    });

    // ---- D02 (ghép từ docs/routes-proposals/D02.php) ----
    // Đề xuất route cho Module D02 — Quản lý sản phẩm (Phân hệ D).
    // Đã được app/routes/domain_d.php bọc sẵn ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d02')->name('d02.')->group(function () {
        Route::get('/', [D02_ProductController::class, 'index'])->name('index');
        Route::get('/create', [D02_ProductController::class, 'create'])->name('create');
        Route::post('/', [D02_ProductController::class, 'store'])->name('store');

        Route::get('/export', [D02_ProductController::class, 'export'])->name('export');
        Route::get('/import', [D02_ProductController::class, 'importForm'])->name('import');
        Route::get('/import/template', [D02_ProductController::class, 'importTemplate'])->name('import.template');
        Route::post('/import/preview', [D02_ProductController::class, 'importPreview'])->name('import.preview');
        Route::post('/import/commit', [D02_ProductController::class, 'importCommit'])->name('import.commit');

        Route::get('/bulk', [D02_ProductController::class, 'bulkForm'])->name('bulk');
        Route::post('/bulk/preview', [D02_ProductController::class, 'bulkPreview'])->name('bulk.preview');
        Route::post('/bulk/commit', [D02_ProductController::class, 'bulkCommit'])->name('bulk.commit');

        Route::get('/{id}', [D02_ProductController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::post('/{id}', [D02_ProductController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/publish', [D02_ProductController::class, 'publish'])->whereNumber('id')->name('publish');
        Route::post('/{id}/duplicate', [D02_ProductController::class, 'duplicate'])->whereNumber('id')->name('duplicate');
        Route::post('/{id}/discontinue', [D02_ProductController::class, 'discontinue'])->whereNumber('id')->name('discontinue');
        Route::post('/{id}/restore', [D02_ProductController::class, 'restore'])->whereNumber('id')->name('restore');
        Route::delete('/{id}', [D02_ProductController::class, 'destroy'])->whereNumber('id')->name('destroy');

        Route::post('/{id}/availability', [D02_ProductController::class, 'toggleAvailability'])->whereNumber('id')->name('availability');
        Route::post('/{id}/sizes', [D02_ProductController::class, 'saveSizes'])->whereNumber('id')->name('sizes.save');
        Route::post('/{id}/channel-prices', [D02_ProductController::class, 'saveChannelPrices'])->whereNumber('id')->name('channel_prices.save');
        Route::post('/{id}/recipe-link', [D02_ProductController::class, 'updateRecipeLink'])->whereNumber('id')->name('recipe_link.update');

        Route::post('/{id}/images', [D02_ProductController::class, 'storeImages'])->whereNumber('id')->name('images.store');
        Route::post('/{id}/images/reorder', [D02_ProductController::class, 'reorderImages'])->whereNumber('id')->name('images.reorder');
        Route::post('/{id}/images/{imageId}/primary', [D02_ProductController::class, 'setPrimaryImage'])->whereNumber(['id', 'imageId'])->name('images.primary');
        Route::delete('/{id}/images/{imageId}', [D02_ProductController::class, 'deleteImage'])->whereNumber(['id', 'imageId'])->name('images.delete');

        Route::get('/{id}/cost', [D02_ProductController::class, 'costAnalysis'])->whereNumber('id')->name('cost');
        Route::get('/{id}/price-histories', [D02_ProductController::class, 'priceHistories'])->whereNumber('id')->name('price_histories');
    });

    // ---- D03 (ghép từ docs/routes-proposals/D03.php) ----
    // Đề xuất route cho module D03 — Quản lý size, topping và tùy chọn (D03.01..D03.18).
    // Được nạp tự động bởi app/routes/domain_d.php trong nhóm middleware ['web', 'auth:web', EnsureOwnerTwoFactor::class].

    Route::prefix('mgmt/d03')->name('d03.')->group(function () {
        Route::get('/', [D03_ModifierController::class, 'index'])->name('index');

        // D03.01..D03.03: Kích thước sản phẩm (Size) & mô hình giá
        Route::post('/products/{productId}/sizes', [D03_ModifierController::class, 'storeSize'])->whereNumber('productId')->name('sizes.store');
        Route::post('/sizes/{sizeId}', [D03_ModifierController::class, 'updateSize'])->whereNumber('sizeId')->name('sizes.update');
        Route::post('/products/{productId}/sizes/pricing', [D03_ModifierController::class, 'applySizePricing'])->whereNumber('productId')->name('sizes.pricing');

        // D03.04..D03.09, D03.18: Nhóm topping, topping, gán sản phẩm, định lượng & đồng bộ tồn kho
        Route::post('/topping-groups', [D03_ModifierController::class, 'storeToppingGroup'])->name('topping-groups.store');
        Route::post('/topping-groups/{groupId}', [D03_ModifierController::class, 'updateToppingGroup'])->whereNumber('groupId')->name('topping-groups.update');
        Route::post('/toppings', [D03_ModifierController::class, 'storeTopping'])->name('toppings.store');
        Route::post('/toppings/assign', [D03_ModifierController::class, 'assignToppings'])->name('toppings.assign');
        Route::post('/toppings/sync-stock', [D03_ModifierController::class, 'syncToppingsByStock'])->name('toppings.sync-stock');
        Route::post('/toppings/{toppingId}', [D03_ModifierController::class, 'updateTopping'])->whereNumber('toppingId')->name('toppings.update');
        Route::post('/toppings/{toppingId}/availability', [D03_ModifierController::class, 'toggleToppingAvailability'])->whereNumber('toppingId')->name('toppings.availability');
        Route::post('/toppings/{toppingId}/recipe', [D03_ModifierController::class, 'saveToppingRecipe'])->whereNumber('toppingId')->name('toppings.recipe');

        // D03.10..D03.17: Nhóm tùy chọn (Đường, Đá, Nhiệt độ, tùy chỉnh), mặc định, phụ thu & liên kết nguyên liệu
        Route::post('/option-groups', [D03_ModifierController::class, 'storeOptionGroup'])->name('option-groups.store');
        Route::post('/option-groups/assign', [D03_ModifierController::class, 'assignOptionGroups'])->name('option-groups.assign');
        Route::post('/option-groups/{groupId}', [D03_ModifierController::class, 'updateOptionGroup'])->whereNumber('groupId')->name('option-groups.update');
        Route::post('/option-groups/{groupId}/defaults', [D03_ModifierController::class, 'setOptionDefaults'])->whereNumber('groupId')->name('option-groups.defaults');
        Route::post('/option-groups/{groupId}/values', [D03_ModifierController::class, 'storeOptionValue'])->whereNumber('groupId')->name('option-groups.values.store');
        Route::post('/option-values/{valueId}', [D03_ModifierController::class, 'updateOptionValue'])->whereNumber('valueId')->name('option-values.update');

        // Kiểm thử xác thực & tính phụ thu phía server
        Route::post('/validate-selection', [D03_ModifierController::class, 'validateSelection'])->name('validate');
    });

    // ---- D04 (ghép từ docs/routes-proposals/D04.php) ----
    // Đề xuất route cho module D04 — Quản lý Combo (D04.01..D04.12).
    // Được app/routes/domain_d.php nạp tự động trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d04')->name('d04.')->group(function () {
        // Route tĩnh đặt trước route động /{id}
        Route::get('/', [D04_ComboController::class, 'index'])->name('index');
        Route::get('/create', [D04_ComboController::class, 'create'])->name('create');
        Route::get('/stats', [D04_ComboController::class, 'stats'])->name('stats');
        Route::get('/catalog/website', [D04_ComboController::class, 'catalogWebsite'])->name('catalog.website');
        Route::get('/catalog/pos', [D04_ComboController::class, 'catalogPos'])->name('catalog.pos');
        Route::post('/', [D04_ComboController::class, 'store'])->name('store');

        // Route chi tiết & thao tác theo ID combo
        Route::get('/{id}/edit', [D04_ComboController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::get('/{id}/cost', [D04_ComboController::class, 'cost'])->whereNumber('id')->name('cost');
        Route::match(['post', 'put', 'patch'], '/{id}', [D04_ComboController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/toggle-active', [D04_ComboController::class, 'toggleActive'])->whereNumber('id')->name('toggle-active');
        Route::post('/{id}/validate-selection', [D04_ComboController::class, 'validateSelection'])->whereNumber('id')->name('validate-selection');
        Route::post('/{id}/delete', [D04_ComboController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::delete('/{id}', [D04_ComboController::class, 'destroy'])->whereNumber('id')->name('destroy.delete');
    });

    // ---- D05 (ghép từ docs/routes-proposals/D05.php) ----
    // Đề xuất route cho Module D05 — Quản lý nhân viên (D05.01..D05.20)
    // Được bọc bởi middleware ['web', 'auth:web', EnsureOwnerTwoFactor::class] trong app/routes/domain_d.php.

    Route::prefix('mgmt/d05')->name('d05.')->group(function (): void {
        Route::get('/', [D05_EmployeeController::class, 'index'])->name('index');
        Route::get('/export', [D05_EmployeeController::class, 'export'])->name('export');
        Route::post('/employees', [D05_EmployeeController::class, 'store'])->name('employees.store');

        Route::prefix('employees/{id}')->whereNumber('id')->name('employees.')->group(function (): void {
            Route::get('/', [D05_EmployeeController::class, 'show'])->name('show');
            Route::post('/', [D05_EmployeeController::class, 'update'])->name('update');
            Route::post('/avatar', [D05_EmployeeController::class, 'uploadAvatar'])->name('avatar.upload');
            Route::get('/avatar', [D05_EmployeeController::class, 'showAvatar'])->name('avatar.show');
            Route::post('/contracts', [D05_EmployeeController::class, 'storeContract'])->name('contracts.store');
            Route::get('/contracts/{docId}', [D05_EmployeeController::class, 'downloadContract'])->whereNumber('docId')->name('contracts.download');
            Route::post('/account', [D05_EmployeeController::class, 'createAccount'])->name('account.create');
            Route::post('/roles', [D05_EmployeeController::class, 'assignRoles'])->name('roles.assign');
            Route::post('/branch', [D05_EmployeeController::class, 'assignBranch'])->name('branch.assign');
            Route::post('/lock', [D05_EmployeeController::class, 'lockAccount'])->name('lock');
            Route::post('/unlock', [D05_EmployeeController::class, 'unlockAccount'])->name('unlock');
            Route::post('/resign', [D05_EmployeeController::class, 'resign'])->name('resign');
        });
    });

    // ---- D06 (ghép từ docs/routes-proposals/D06.php) ----
    // Đề xuất route cho Module D06 — Quản lý lịch làm việc và chấm công (D06.01..D06.23).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].

    Route::prefix('mgmt/d06')->name('d06.')->group(function (): void {
        // Màn hình lịch làm việc & chấm công nhanh
        Route::get('/', [D06_AttendanceController::class, 'index'])->name('index');

        // Quản lý mẫu ca làm việc (tách biệt với cash_shifts)
        Route::get('/shifts', [D06_AttendanceController::class, 'shifts'])->name('shifts');
        Route::post('/shifts', [D06_AttendanceController::class, 'storeShift'])->name('shifts.store');
        Route::match(['post', 'put', 'patch'], '/shifts/{id}', [D06_AttendanceController::class, 'updateShift'])->whereNumber('id')->name('shifts.update');
        Route::post('/shifts/{id}/toggle', [D06_AttendanceController::class, 'toggleShift'])->whereNumber('id')->name('shifts.toggle');

        // Phân ca, sao chép lịch, xuất bản nháp, tự đăng ký ca
        Route::post('/schedules', [D06_AttendanceController::class, 'assignSchedule'])->name('schedules.assign');
        Route::post('/schedules/copy', [D06_AttendanceController::class, 'copySchedule'])->name('schedules.copy');
        Route::post('/schedules/publish', [D06_AttendanceController::class, 'publishSchedules'])->name('schedules.publish');
        Route::post('/schedules/register', [D06_AttendanceController::class, 'registerShift'])->name('schedules.register');
        Route::post('/schedules/{id}/approve', [D06_AttendanceController::class, 'approveSchedule'])->whereNumber('id')->name('schedules.approve');
        Route::post('/schedules/{id}/cancel', [D06_AttendanceController::class, 'cancelSchedule'])->whereNumber('id')->name('schedules.cancel');
        Route::post('/schedules/{id}/absent', [D06_AttendanceController::class, 'markScheduleAbsent'])->whereNumber('id')->name('schedules.absent');

        // Yêu cầu đổi ca, nghỉ phép, điều chỉnh chấm công
        Route::get('/requests', [D06_AttendanceController::class, 'requests'])->name('requests');
        Route::post('/swaps', [D06_AttendanceController::class, 'requestSwap'])->name('swaps.store');
        Route::post('/swaps/{id}/review', [D06_AttendanceController::class, 'reviewSwap'])->whereNumber('id')->name('swaps.review');
        Route::post('/leaves', [D06_AttendanceController::class, 'requestLeave'])->name('leaves.store');
        Route::post('/leaves/{id}/review', [D06_AttendanceController::class, 'reviewLeave'])->whereNumber('id')->name('leaves.review');

        // Chấm công vào/ra, tăng ca, vắng mặt, điều chỉnh
        Route::post('/attendance/check-in', [D06_AttendanceController::class, 'checkIn'])->name('attendance.check-in');
        Route::post('/attendance/check-out', [D06_AttendanceController::class, 'checkOut'])->name('attendance.check-out');
        Route::post('/attendance/mark-absent', [D06_AttendanceController::class, 'markAbsentByDate'])->name('attendance.mark-absent');
        Route::post('/attendance/adjustments', [D06_AttendanceController::class, 'requestAdjustment'])->name('attendance.adjustments.store');
        Route::post('/attendance/adjustments/{id}/review', [D06_AttendanceController::class, 'reviewAdjustment'])->whereNumber('id')->name('attendance.adjustments.review');
        Route::post('/attendance/{id}/overtime/confirm', [D06_AttendanceController::class, 'confirmOvertime'])->whereNumber('id')->name('attendance.overtime.confirm');

        // Chấm công bằng mã QR động: màn quầy hiện mã, điện thoại nhân viên quét để báo danh, trang chấm công cá nhân
        Route::get('/qr', [D06_AttendanceController::class, 'qrBoard'])->name('qr-board');
        Route::get('/scan/{token}', [D06_AttendanceController::class, 'scan'])->where('token', '[a-f0-9]{24}')->name('scan');
        Route::post('/scan', [D06_AttendanceController::class, 'scanCheckIn'])->middleware('throttle:20,1')->name('scan.check-in');
        Route::get('/me', [D06_AttendanceController::class, 'me'])->name('me');

        // Tổng hợp giờ công & xuất CSV bảng chấm công
        Route::get('/summary', [D06_AttendanceController::class, 'summary'])->name('summary');
        Route::get('/summary/export', [D06_AttendanceController::class, 'exportSummary'])->name('summary.export');
    });

    // ---- D07 (ghép từ docs/routes-proposals/D07.php) ----
    // Đề xuất route cho Module D07 — Quản lý tiền lương (D07.01..D07.18).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].

    Route::prefix('mgmt/d07')->name('d07.')->group(function (): void {
        // Danh sách bảng lương, đối chiếu chấm công D06 & lập bảng lương mới
        Route::get('/', [D07_PayrollController::class, 'index'])->name('index');
        Route::get('/runs/create', [D07_PayrollController::class, 'create'])->name('runs.create');
        Route::post('/runs', [D07_PayrollController::class, 'storeRun'])->name('runs.store');
        Route::post('/auto', [D07_PayrollController::class, 'saveAuto'])->name('auto');

        // Thiết lập mức lương, hệ số tăng ca, phụ cấp, thưởng, khấu trừ, tạm ứng & tiền tip
        Route::get('/rules', [D07_PayrollController::class, 'rules'])->name('rules');
        Route::post('/rules/rates', [D07_PayrollController::class, 'saveRate'])->name('rules.rates.store');
        Route::post('/rules/overtime-policy', [D07_PayrollController::class, 'saveOvertimePolicy'])->name('rules.overtime.store');
        Route::post('/rules/allowances', [D07_PayrollController::class, 'saveAllowance'])->name('rules.allowances.store');
        Route::post('/rules/bonuses', [D07_PayrollController::class, 'saveBonus'])->name('rules.bonuses.store');
        Route::post('/rules/deductions', [D07_PayrollController::class, 'saveDeduction'])->name('rules.deductions.store');
        Route::post('/rules/advances', [D07_PayrollController::class, 'saveAdvance'])->name('rules.advances.store');
        Route::post('/rules/tips', [D07_PayrollController::class, 'saveTipPool'])->name('rules.tips.store');
        Route::post('/rules/entries/{entryId}/cancel', [D07_PayrollController::class, 'cancelEntry'])->whereNumber('entryId')->name('rules.entries.cancel');

        // Phiếu lương cá nhân (nhân viên đang active tự xem) & lịch sử trả lương
        Route::get('/my-payslips', [D07_PayrollController::class, 'myPayslips'])->name('my-payslips');
        Route::get('/history', [D07_PayrollController::class, 'history'])->name('history');

        // Chi tiết bảng lương, tính lại, phê duyệt, chốt cứng, trả lương, phiếu lương & xuất CSV
        Route::prefix('runs/{runId}')->whereNumber('runId')->name('runs.')->group(function (): void {
            Route::get('/', [D07_PayrollController::class, 'show'])->name('show');
            Route::post('/recalculate', [D07_PayrollController::class, 'recalculate'])->name('recalculate');
            Route::post('/approve', [D07_PayrollController::class, 'approve'])->name('approve');
            Route::post('/lock', [D07_PayrollController::class, 'lock'])->name('lock');
            Route::post('/pay', [D07_PayrollController::class, 'pay'])->name('pay');
            Route::get('/export', [D07_PayrollController::class, 'export'])->name('export');
            Route::get('/payslips/{userId}', [D07_PayrollController::class, 'payslip'])->whereNumber('userId')->name('payslip');
        });
    });

    // ---- D08 (ghép từ docs/routes-proposals/D08.php) ----
    // Đề xuất route cho Module D08 — Quản lý thu chi (D08.01..D08.23).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d08')->name('d08.')->group(function (): void {
        // Tổng quan thu chi & đối soát Dòng tiền vs P&L
        Route::get('/', [D08_ExpenseIncomeController::class, 'index'])->name('index');

        // Danh mục khoản thu / khoản chi (D08.01, D08.02)
        Route::get('/categories', [D08_ExpenseIncomeController::class, 'categories'])->name('categories.index');
        Route::post('/categories', [D08_ExpenseIncomeController::class, 'storeCategory'])->name('categories.store');
        Route::post('/categories/seed-defaults', [D08_ExpenseIncomeController::class, 'seedDefaultCategories'])->name('categories.seed');
        Route::post('/categories/{id}', [D08_ExpenseIncomeController::class, 'updateCategory'])->whereNumber('id')->name('categories.update');
        Route::post('/categories/{id}/toggle', [D08_ExpenseIncomeController::class, 'toggleCategory'])->whereNumber('id')->name('categories.toggle');

        // Phiếu thu / phiếu chi, phê duyệt theo hạn mức, đảo chứng từ & đính kèm (D08.03..D08.16, D08.18..D08.22)
        Route::get('/vouchers', [D08_ExpenseIncomeController::class, 'vouchers'])->name('vouchers.index');
        Route::post('/vouchers', [D08_ExpenseIncomeController::class, 'storeVoucher'])->name('vouchers.store');
        Route::get('/vouchers/{id}', [D08_ExpenseIncomeController::class, 'showVoucher'])->whereNumber('id')->name('vouchers.show');
        Route::match(['post', 'put', 'patch'], '/vouchers/{id}', [D08_ExpenseIncomeController::class, 'updateVoucher'])->whereNumber('id')->name('vouchers.update');
        Route::delete('/vouchers/{id}', [D08_ExpenseIncomeController::class, 'destroyVoucher'])->whereNumber('id')->name('vouchers.delete');
        Route::match(['post', 'delete'], '/vouchers/{id}/delete', [D08_ExpenseIncomeController::class, 'destroyVoucher'])->whereNumber('id')->name('vouchers.destroy');
        Route::post('/vouchers/{id}/submit', [D08_ExpenseIncomeController::class, 'submitVoucher'])->whereNumber('id')->name('vouchers.submit');
        Route::post('/vouchers/{id}/post', [D08_ExpenseIncomeController::class, 'postVoucher'])->whereNumber('id')->name('vouchers.post');
        Route::post('/vouchers/{id}/reject', [D08_ExpenseIncomeController::class, 'rejectVoucher'])->whereNumber('id')->name('vouchers.reject');
        Route::post('/vouchers/{id}/reverse', [D08_ExpenseIncomeController::class, 'reverseVoucher'])->whereNumber('id')->name('vouchers.reverse');
        Route::post('/vouchers/{id}/attachments', [D08_ExpenseIncomeController::class, 'uploadAttachment'])->whereNumber('id')->name('vouchers.attachments.store');

        // Tải hóa đơn / chứng từ đính kèm riêng tư (D08.18)
        Route::get('/documents/{id}/download', [D08_ExpenseIncomeController::class, 'downloadDocument'])->whereNumber('id')->name('documents.download');

        // Quản lý khoản thu chi định kỳ (D08.17)
        Route::get('/recurring', [D08_ExpenseIncomeController::class, 'recurring'])->name('recurring.index');
        Route::post('/recurring', [D08_ExpenseIncomeController::class, 'storeRecurring'])->name('recurring.store');
        Route::post('/recurring/generate-due', [D08_ExpenseIncomeController::class, 'generateDueRecurring'])->name('recurring.generate-due');
        Route::post('/recurring/{id}/toggle', [D08_ExpenseIncomeController::class, 'toggleRecurring'])->whereNumber('id')->name('recurring.toggle');
        Route::post('/recurring/{id}/generate', [D08_ExpenseIncomeController::class, 'generateRecurringDraft'])->whereNumber('id')->name('recurring.generate');

        // Tổng hợp thu chi & xuất báo cáo CSV (D08.05..D08.08, D08.23)
        Route::get('/summary', [D08_ExpenseIncomeController::class, 'summary'])->name('summary');
        Route::get('/summary/export', [D08_ExpenseIncomeController::class, 'exportSummary'])->name('summary.export');
    });

    // ---- D09 (ghép từ docs/routes-proposals/D09.php) ----
    // Đề xuất route cho Module D09 — Quản lý sổ quỹ và dòng tiền (D09.01..D09.13).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d09')->name('d09.')->group(function (): void {
        // Quỹ tiền mặt, tài khoản ngân hàng, cảnh báo số dư thấp (D09.01, D09.02, D09.12)
        Route::get('/', [D09_CashbookController::class, 'index'])->name('index');
        Route::post('/accounts', [D09_CashbookController::class, 'storeAccount'])->name('accounts.store');
        Route::post('/accounts/defaults', [D09_CashbookController::class, 'defaultAccounts'])->name('accounts.defaults');
        Route::post('/accounts/{id}', [D09_CashbookController::class, 'updateAccount'])->whereNumber('id')->name('accounts.update');

        // Số dư đầu kỳ có duyệt (D09.03)
        Route::post('/accounts/{id}/opening', [D09_CashbookController::class, 'requestOpening'])->whereNumber('id')->name('opening.request');
        Route::post('/accounts/{id}/opening/decide', [D09_CashbookController::class, 'decideOpening'])->whereNumber('id')->name('opening.decide');

        // Tiền vào / tiền ra (D09.04, D09.05)
        Route::get('/entries', [D09_CashbookController::class, 'entries'])->name('entries');

        // Chuyển tiền giữa các quỹ (D09.06)
        Route::get('/transfers', [D09_CashbookController::class, 'transfersIndex'])->name('transfers.index');
        Route::post('/transfers', [D09_CashbookController::class, 'storeTransfer'])->name('transfers.store');
        Route::post('/transfers/{id}/reverse', [D09_CashbookController::class, 'reverseTransfer'])->whereNumber('id')->name('transfers.reverse');

        // Đối soát tiền mặt / chuyển khoản / chênh lệch (D09.07, D09.08, D09.09)
        Route::get('/cash-count', [D09_CashbookController::class, 'cashCount'])->name('cash.index');
        Route::post('/cash-count', [D09_CashbookController::class, 'storeCashCount'])->name('cash.store');
        Route::get('/bank-reconcile', [D09_CashbookController::class, 'bankReconcile'])->name('bank.index');
        Route::post('/bank-reconcile', [D09_CashbookController::class, 'storeBankReconcile'])->name('bank.store');
        Route::get('/discrepancies', [D09_CashbookController::class, 'discrepancies'])->name('discrepancies.index');
        Route::post('/discrepancies/{id}/resolve', [D09_CashbookController::class, 'resolveDiscrepancy'])->whereNumber('id')->name('discrepancies.resolve');

        // Dòng tiền theo ngày / tháng, cảnh báo, xuất sổ quỹ (D09.10..D09.13)
        Route::get('/flow/daily', [D09_CashbookController::class, 'dailyFlow'])->name('flow.daily');
        Route::get('/flow/monthly', [D09_CashbookController::class, 'monthlyFlow'])->name('flow.monthly');
        Route::post('/alerts/notify', [D09_CashbookController::class, 'notifyLowBalance'])->name('alerts.notify');
        Route::get('/export', [D09_CashbookController::class, 'export'])->name('export');
    });

    // ---- D10 (ghép từ docs/routes-proposals/D10.php) ----
    // Đề xuất route cho Module D10 — Quản lý công nợ (D10.01..D10.12).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d10')->name('d10.')->group(function (): void {
        // Tổng quan, phải thu / phải trả, cảnh báo đến hạn & quá hạn (D10.01, D10.08, D10.09)
        Route::get('/', [D10_DebtController::class, 'index'])->name('index');

        // Khoản công nợ ngoài NCC: ghi nhận, duyệt, hạn trả, thanh toán, đảo, lịch sử (D10.01, D10.03, D10.05..D10.07, D10.10)
        Route::post('/debts', [D10_DebtController::class, 'store'])->name('debts.store');
        Route::get('/debts/{id}', [D10_DebtController::class, 'show'])->whereNumber('id')->name('debts.show');
        Route::post('/debts/{id}/approve', [D10_DebtController::class, 'approve'])->whereNumber('id')->name('debts.approve');
        Route::post('/debts/{id}/reject', [D10_DebtController::class, 'reject'])->whereNumber('id')->name('debts.reject');
        Route::post('/debts/{id}/cancel', [D10_DebtController::class, 'cancel'])->whereNumber('id')->name('debts.cancel');
        Route::post('/debts/{id}/due-date', [D10_DebtController::class, 'dueDate'])->whereNumber('id')->name('debts.due-date');
        Route::post('/debts/{id}/payments', [D10_DebtController::class, 'pay'])->whereNumber('id')->name('debts.pay');
        Route::post('/debts/{id}/payments/{paymentId}/reverse', [D10_DebtController::class, 'reversePayment'])
            ->whereNumber('id')->whereNumber('paymentId')->name('debts.payments.reverse');

        // Công nợ nhà cung cấp dùng lại sổ C05/C06 (D10.02, D10.04, D10.05, D10.06, D10.10)
        Route::get('/suppliers', [D10_DebtController::class, 'suppliers'])->name('suppliers.index');
        Route::get('/suppliers/{supplierId}', [D10_DebtController::class, 'supplier'])->whereNumber('supplierId')->name('suppliers.show');
        Route::post('/suppliers/{supplierId}/payments', [D10_DebtController::class, 'paySupplier'])->whereNumber('supplierId')->name('suppliers.pay');

        // Đối chiếu & xuất báo cáo công nợ (D10.11, D10.12)
        Route::get('/reconciliation', [D10_DebtController::class, 'reconciliation'])->name('reconciliation');
        Route::get('/export', [D10_DebtController::class, 'export'])->name('export');
    });

    // ---- D11 (ghép từ docs/routes-proposals/D11.php) ----
    // Đề xuất route cho Module D11 — Quản lý tài sản và thiết bị (D11.01..D11.17).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d11')->name('d11.')->group(function (): void {
        // Danh mục, danh sách, tình trạng, cảnh báo bảo trì, tổng giá trị (D11.01, D11.11, D11.13, D11.16)
        Route::get('/', [D11_AssetController::class, 'index'])->name('index');

        // Tài sản: thêm, hồ sơ, sửa, giá trị, phiếu chi mua, tình trạng, chứng từ, thanh lý (D11.02..D11.11, D11.16, D11.17)
        Route::post('/assets', [D11_AssetController::class, 'store'])->name('assets.store');
        Route::get('/assets/{id}', [D11_AssetController::class, 'show'])->whereNumber('id')->name('assets.show');
        Route::post('/assets/{id}', [D11_AssetController::class, 'update'])->whereNumber('id')->name('assets.update');
        Route::post('/assets/{id}/value', [D11_AssetController::class, 'value'])->whereNumber('id')->name('assets.value');
        Route::post('/assets/{id}/purchase-payment', [D11_AssetController::class, 'purchasePayment'])->whereNumber('id')->name('assets.purchase-payment');
        Route::post('/assets/{id}/status', [D11_AssetController::class, 'status'])->whereNumber('id')->name('assets.status');
        Route::post('/assets/{id}/documents', [D11_AssetController::class, 'attach'])->whereNumber('id')->name('assets.documents.store');
        Route::get('/assets/{id}/documents/{docId}', [D11_AssetController::class, 'document'])->whereNumber('id')->whereNumber('docId')->name('assets.documents.show');
        Route::post('/assets/{id}/dispose', [D11_AssetController::class, 'dispose'])->whereNumber('id')->name('assets.dispose');

        // Bảo trì / vệ sinh / sửa chữa và chi phí (D11.03, D11.05, D11.12, D11.14, D11.15)
        Route::post('/assets/{id}/maintenances', [D11_AssetController::class, 'scheduleMaintenance'])->whereNumber('id')->name('maintenances.store');
        Route::post('/maintenances/{maintenanceId}/complete', [D11_AssetController::class, 'completeMaintenance'])->whereNumber('maintenanceId')->name('maintenances.complete');
        Route::post('/maintenances/{maintenanceId}/cancel', [D11_AssetController::class, 'cancelMaintenance'])->whereNumber('maintenanceId')->name('maintenances.cancel');
        Route::post('/maintenances/{maintenanceId}/cost', [D11_AssetController::class, 'maintenanceCost'])->whereNumber('maintenanceId')->name('maintenances.cost');
    });

    // ---- D12 (ghép từ docs/routes-proposals/D12.php) ----
    // Đề xuất route cho Module D12 — Dashboard tổng quan (D12.01..D12.28). Chỉ có route GET (module chỉ đọc).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('mgmt/d12')->name('d12.')->group(function (): void {
        // Toàn bộ dashboard theo kỳ / cơ sở / kênh (D12.01..D12.27), HTML hoặc JSON
        Route::get('/', [D12_DashboardController::class, 'index'])->name('index');

        // Số liệu hiện tại để điện thoại làm mới định kỳ (D12.22..D12.25, D12.28)
        Route::get('/live', [D12_DashboardController::class, 'live'])->name('live');
    });

    // ---- D13 (ghép từ docs/routes-proposals/D13.php) ----
    // Đề xuất route cho Module D13 — Báo cáo và thống kê (D13.01..D13.45).
    // Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    // Module CHỈ ĐỌC TUYỆT ĐỐI: chỉ khai báo route GET, không có route POST/PUT/PATCH/DELETE.
    Route::prefix('mgmt/d13')->name('d13.')->group(function (): void {
        Route::get('/', [D13_ReportController::class, 'index'])->name('index');
        Route::get('/compare', [D13_ReportController::class, 'compare'])->name('compare');
        Route::get('/export', [D13_ReportController::class, 'export'])->name('export');
        Route::get('/print', [D13_ReportController::class, 'print'])->name('print');
        Route::get('/sections/{section}', [D13_ReportController::class, 'section'])
            ->where('section', '[a-z0-9_]+')
            ->name('section');
    });
});
