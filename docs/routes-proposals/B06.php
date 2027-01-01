<?php

use App\Domains\Pos\Controllers\B06_CashShiftController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module B06 — Ca bán & Két tiền (nạp trong domain_b.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('pos/b06')->name('b06.')->group(function () {
    Route::get('/', [B06_CashShiftController::class, 'index'])->name('index');
    Route::get('/history', [B06_CashShiftController::class, 'history'])->name('history');
    Route::get('/alerts', [B06_CashShiftController::class, 'alerts'])->name('alerts');
    Route::post('/open', [B06_CashShiftController::class, 'open'])->name('open');
    Route::get('/{id}', [B06_CashShiftController::class, 'show'])->whereNumber('id')->name('show');
    Route::get('/{id}/print', [B06_CashShiftController::class, 'print'])->whereNumber('id')->name('print');
    Route::post('/{id}/movement', [B06_CashShiftController::class, 'movement'])->whereNumber('id')->name('movement');
    Route::post('/{id}/movement/{movementId}/cancel', [B06_CashShiftController::class, 'cancelExpense'])->whereNumber(['id', 'movementId'])->name('movement.cancel');
    Route::post('/{id}/handover', [B06_CashShiftController::class, 'handover'])->whereNumber('id')->name('handover');
    Route::post('/{id}/close', [B06_CashShiftController::class, 'close'])->whereNumber('id')->name('close');
    Route::post('/{id}/review', [B06_CashShiftController::class, 'review'])->whereNumber('id')->name('review');
    Route::post('/{id}/explain', [B06_CashShiftController::class, 'explain'])->whereNumber('id')->name('explain');
    Route::post('/{id}/adjustments', [B06_CashShiftController::class, 'storeAdjustment'])->whereNumber('id')->name('adjustments.store');
    Route::post('/adjustments/{adjustmentId}', [B06_CashShiftController::class, 'decideAdjustment'])->whereNumber('adjustmentId')->name('adjustments.decide');
});
