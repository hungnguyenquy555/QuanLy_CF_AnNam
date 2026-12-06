<?php

use App\Domains\Pos\Controllers\B04_PaymentController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module B04 — Thanh toán (nạp trong domain_b.php với auth:web + EnsureOwnerTwoFactor).
// Webhook provider cần route công khai ngoài nhóm này: xem docs/contract-requests/B04.md.
Route::prefix('pos/b04')->name('b04.')->group(function () {
    Route::get('/reconcile', [B04_PaymentController::class, 'reconcile'])->name('reconcile');
    Route::get('/orders/{orderId}', [B04_PaymentController::class, 'show'])->whereNumber('orderId')->name('show');
    Route::post('/orders/{orderId}/collect', [B04_PaymentController::class, 'collect'])->whereNumber('orderId')->name('collect');
    Route::post('/orders/{orderId}/attempts', [B04_PaymentController::class, 'createAttempt'])->whereNumber('orderId')->name('attempts.store');
    Route::get('/orders/{orderId}/attempts/{paymentId}/qr', [B04_PaymentController::class, 'qr'])->whereNumber(['orderId', 'paymentId'])->name('attempts.qr');
    Route::post('/orders/{orderId}/attempts/{paymentId}/confirm', [B04_PaymentController::class, 'confirm'])->whereNumber(['orderId', 'paymentId'])->name('attempts.confirm');
    Route::post('/orders/{orderId}/attempts/{paymentId}/fail', [B04_PaymentController::class, 'fail'])->whereNumber(['orderId', 'paymentId'])->name('attempts.fail');
    Route::post('/orders/{orderId}/discount', [B04_PaymentController::class, 'discount'])->whereNumber('orderId')->name('discount');
    Route::post('/orders/{orderId}/surcharge', [B04_PaymentController::class, 'surcharge'])->whereNumber('orderId')->name('surcharge');
    Route::post('/orders/{orderId}/voucher', [B04_PaymentController::class, 'voucher'])->whereNumber('orderId')->name('voucher');
    Route::post('/orders/{orderId}/split', [B04_PaymentController::class, 'split'])->whereNumber('orderId')->name('split');
    Route::post('/orders/{orderId}/refund', [B04_PaymentController::class, 'refund'])->whereNumber('orderId')->name('refund');
});
