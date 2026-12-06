<?php

use App\Domains\Operations\Controllers\C06_PurchaseController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module C06 — Quản lý mua hàng và nhập hàng (C06.01..C06.16).
// Được app/routes/domain_c.php nạp sẵn trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
Route::prefix('ops/c06')->name('c06.')->group(function () {
    Route::get('/', [C06_PurchaseController::class, 'index'])->name('index');
    Route::get('/export', [C06_PurchaseController::class, 'export'])->name('export');

    Route::get('/requests', [C06_PurchaseController::class, 'requestsIndex'])->name('requests.index');
    Route::post('/requests', [C06_PurchaseController::class, 'requestsStore'])->name('requests.store');
    Route::post('/requests/{id}/approve', [C06_PurchaseController::class, 'requestsApprove'])->whereNumber('id')->name('requests.approve');
    Route::post('/requests/{id}/reject', [C06_PurchaseController::class, 'requestsReject'])->whereNumber('id')->name('requests.reject');
    Route::get('/suggestions', [C06_PurchaseController::class, 'suggestions'])->name('suggestions');

    Route::post('/orders', [C06_PurchaseController::class, 'ordersStore'])->name('orders.store');
    Route::get('/orders/{id}', [C06_PurchaseController::class, 'ordersShow'])->whereNumber('id')->name('orders.show');
    Route::post('/orders/{id}/approve', [C06_PurchaseController::class, 'ordersApprove'])->whereNumber('id')->name('orders.approve');
    Route::post('/orders/{id}/cancel', [C06_PurchaseController::class, 'ordersCancel'])->whereNumber('id')->name('orders.cancel');

    Route::post('/orders/{id}/receipts', [C06_PurchaseController::class, 'receiptsStore'])->whereNumber('id')->name('receipts.store');
    Route::post('/receipts/{id}/post', [C06_PurchaseController::class, 'receiptsPost'])->whereNumber('id')->name('receipts.post');

    Route::get('/returns', [C06_PurchaseController::class, 'returnsIndex'])->name('returns.index');
    Route::post('/returns', [C06_PurchaseController::class, 'returnsStore'])->name('returns.store');

    Route::get('/debts', [C06_PurchaseController::class, 'debtsIndex'])->name('debts.index');
    Route::post('/payments', [C06_PurchaseController::class, 'paymentsStore'])->name('payments.store');
});
