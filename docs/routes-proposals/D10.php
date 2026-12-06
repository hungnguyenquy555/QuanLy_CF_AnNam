<?php

use App\Domains\Management\Controllers\D10_DebtController;
use Illuminate\Support\Facades\Route;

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
