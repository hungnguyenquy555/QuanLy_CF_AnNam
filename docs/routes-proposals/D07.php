<?php

use App\Domains\Management\Controllers\D07_PayrollController;
use Illuminate\Support\Facades\Route;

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
