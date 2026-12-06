<?php

use App\Domains\Management\Controllers\D09_CashbookController;
use Illuminate\Support\Facades\Route;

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
