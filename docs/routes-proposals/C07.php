<?php

use App\Domains\Operations\Controllers\C07_BookingOpsController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module C07 — Quản lý đặt bàn và tiếp nhận khách (nạp trong domain_c.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('ops/c07')->name('c07.')->group(function () {
    Route::get('/', [C07_BookingOpsController::class, 'index'])->name('index');
    Route::get('/capacity', [C07_BookingOpsController::class, 'capacity'])->name('capacity');
    Route::get('/stats', [C07_BookingOpsController::class, 'stats'])->name('stats');
    Route::get('/bookings/{id}', [C07_BookingOpsController::class, 'show'])->whereNumber('id')->name('show');
    Route::post('/bookings', [C07_BookingOpsController::class, 'store'])->name('store');
    Route::post('/bookings/{id}/confirm', [C07_BookingOpsController::class, 'confirm'])->whereNumber('id')->name('confirm');
    Route::post('/bookings/{id}/reject', [C07_BookingOpsController::class, 'reject'])->whereNumber('id')->name('reject');
    Route::post('/bookings/{id}/tables', [C07_BookingOpsController::class, 'assignTables'])->whereNumber('id')->name('tables');
    Route::post('/bookings/{id}/reschedule', [C07_BookingOpsController::class, 'reschedule'])->whereNumber('id')->name('reschedule');
    Route::post('/bookings/{id}/cancel', [C07_BookingOpsController::class, 'cancel'])->whereNumber('id')->name('cancel');
    Route::post('/bookings/{id}/force-cancel', [C07_BookingOpsController::class, 'forceCancel'])->whereNumber('id')->name('force-cancel');
    Route::post('/bookings/{id}/check-in', [C07_BookingOpsController::class, 'checkIn'])->whereNumber('id')->name('check-in');
    Route::post('/bookings/{id}/no-show', [C07_BookingOpsController::class, 'noShow'])->whereNumber('id')->name('no-show');
    Route::post('/bookings/{id}/deposit', [C07_BookingOpsController::class, 'collectDeposit'])->whereNumber('id')->name('deposit.collect');
    Route::post('/bookings/{id}/deposit/refund', [C07_BookingOpsController::class, 'refundDeposit'])->whereNumber('id')->name('deposit.refund');
    Route::post('/waiting', [C07_BookingOpsController::class, 'waitingStore'])->name('waiting.store');
    Route::post('/waiting/{id}', [C07_BookingOpsController::class, 'waitingUpdate'])->whereNumber('id')->name('waiting.update');
});
