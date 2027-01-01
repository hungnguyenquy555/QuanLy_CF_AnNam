<?php

// Phân hệ B — Bán hàng POS (B01..B06).
// Route đã được chief ghép trực tiếp từ docs/routes-proposals/ (2026-12-06). Sửa route của phân hệ này tại đây; file đề xuất chỉ còn là lưu trữ.

use App\Domains\Pos\Controllers\B01_PosScreenController;
use App\Domains\Pos\Controllers\B02_TableAreaController;
use App\Domains\Pos\Controllers\B04_PaymentController;
use App\Domains\Pos\Controllers\B05_InvoiceController;
use App\Domains\Pos\Controllers\B06_CashShiftController;
use App\Domains\Pos\Services\B04_Payment\PaymentCollectionService;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// B04 — Webhook provider thanh toán: công khai, không CSRF, xác minh chữ ký HMAC trong PaymentCollectionService (contract-request B04).
Route::post('/pos/b04/webhook/{provider}', function (Request $request, string $provider): JsonResponse {
    return response()->json(app(PaymentCollectionService::class)
        ->handleWebhook($provider, $request->getContent(), (string) $request->header('X-Signature')));
})->where('provider', '[a-z0-9_-]{1,40}')
    ->middleware(['web', 'throttle:60,1'])
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('b04.webhook');

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->group(function (): void {
    // ---- B01 (ghép từ docs/routes-proposals/B01.php) ----
    // Đề xuất route cho module B01 — Màn hình POS (nạp trong domain_b.php với auth:web + EnsureOwnerTwoFactor).
    Route::prefix('pos/b01')->name('b01.')->group(function () {
        Route::get('/', [B01_PosScreenController::class, 'index'])->name('index');
        Route::get('/products', [B01_PosScreenController::class, 'products'])->name('products');
        Route::get('/products/{id}', [B01_PosScreenController::class, 'productDetail'])->whereNumber('id')->name('products.show');
        Route::post('/price', [B01_PosScreenController::class, 'price'])->name('price');
        Route::post('/drafts', [B01_PosScreenController::class, 'saveDraft'])->name('drafts.save');
        Route::get('/drafts/{cartKey}', [B01_PosScreenController::class, 'showDraft'])->name('drafts.show');
        Route::post('/send', [B01_PosScreenController::class, 'send'])->name('send');
    });

    // ---- B02 (ghép từ docs/routes-proposals/B02.php) ----
    // Đề xuất route cho module B02 — Bàn & Khu vực (nạp bởi app/routes/domain_b.php trong nhóm auth:web + EnsureOwnerTwoFactor).
    Route::prefix('pos/b02')->name('b02.')->group(function () {
        // B02.10, B02.16, B02.20 - Sơ đồ bàn trực quan theo khu vực/tầng
        Route::get('/', [B02_TableAreaController::class, 'index'])->name('index');
        Route::get('/manage', [B02_TableAreaController::class, 'manage'])->name('manage');

        // B02.01..B02.04 - Khu vực & Tầng
        Route::post('/areas', [B02_TableAreaController::class, 'storeArea'])->name('areas.store');
        Route::post('/areas/{id}', [B02_TableAreaController::class, 'updateArea'])->whereNumber('id')->name('areas.update');
        Route::post('/areas/{id}/toggle', [B02_TableAreaController::class, 'toggleArea'])->whereNumber('id')->name('areas.toggle');
        Route::post('/floors', [B02_TableAreaController::class, 'updateFloors'])->name('floors.update');

        // B02.05..B02.09 - Bàn, sức chứa & sơ đồ tọa độ
        Route::post('/tables', [B02_TableAreaController::class, 'storeTable'])->name('tables.store');
        Route::post('/tables/positions', [B02_TableAreaController::class, 'savePositions'])->name('tables.positions');
        Route::post('/tables/{id}', [B02_TableAreaController::class, 'updateTable'])->whereNumber('id')->name('tables.update');
        Route::post('/tables/{id}/toggle', [B02_TableAreaController::class, 'toggleTable'])->whereNumber('id')->name('tables.toggle');
        Route::post('/tables/{id}/delete', [B02_TableAreaController::class, 'archiveTable'])->whereNumber('id')->name('tables.delete');

        // B02.15 - Khóa / mở khóa bàn tạm thời
        Route::post('/tables/{id}/lock', [B02_TableAreaController::class, 'lockTable'])->whereNumber('id')->name('tables.lock');
        Route::post('/tables/{id}/unlock', [B02_TableAreaController::class, 'unlockTable'])->whereNumber('id')->name('tables.unlock');

        // B02.17..B02.19 - Mã QR bàn
        Route::get('/tables/{id}/qr.svg', [B02_TableAreaController::class, 'qrSvg'])->whereNumber('id')->name('tables.qr.svg');
        Route::get('/tables/{id}/qr-print', [B02_TableAreaController::class, 'qrPrint'])->whereNumber('id')->name('tables.qr.print');
        Route::post('/tables/{id}/regenerate-qr', [B02_TableAreaController::class, 'regenerateQr'])->whereNumber('id')->name('tables.qr.regenerate');

        // B02.10, B02.16, B02.21, B02.22 - Chi tiết bàn, hóa đơn hiện tại & lịch sử phục vụ
        Route::get('/tables/{id}', [B02_TableAreaController::class, 'show'])->whereNumber('id')->name('tables.show');
        Route::get('/tables/{id}/history', [B02_TableAreaController::class, 'history'])->whereNumber('id')->name('tables.history');

        // B02.11..B02.14, B02.23 - Mở, chuyển, ghép/gộp, tách, đóng phiên bàn
        Route::post('/tables/{id}/open', [B02_TableAreaController::class, 'openSession'])->whereNumber('id')->name('tables.open');
        Route::post('/tables/{id}/transfer', [B02_TableAreaController::class, 'transfer'])->whereNumber('id')->name('tables.transfer');
        Route::post('/tables/{id}/join', [B02_TableAreaController::class, 'join'])->whereNumber('id')->name('tables.join');
        Route::post('/tables/{id}/merge', [B02_TableAreaController::class, 'merge'])->whereNumber('id')->name('tables.merge');
        Route::post('/tables/{id}/unjoin', [B02_TableAreaController::class, 'unjoin'])->whereNumber('id')->name('tables.unjoin');
        Route::post('/tables/{id}/split', [B02_TableAreaController::class, 'split'])->whereNumber('id')->name('tables.split');
        Route::post('/tables/{id}/close', [B02_TableAreaController::class, 'closeSession'])->whereNumber('id')->name('tables.close');

        // B02.20 - Quản lý bàn đặt trước (lát cắt V1)
        Route::post('/reservations/{id}/assign', [B02_TableAreaController::class, 'assignReservation'])->whereNumber('id')->name('reservations.assign');
    });

    // ---- B04 (ghép từ docs/routes-proposals/B04.php) ----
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
        Route::post('/orders/{orderId}/voucher/remove', [B04_PaymentController::class, 'removeVoucher'])->whereNumber('orderId')->name('voucher.remove');
        Route::post('/orders/{orderId}/split', [B04_PaymentController::class, 'split'])->whereNumber('orderId')->name('split');
        Route::post('/orders/{orderId}/refund', [B04_PaymentController::class, 'refund'])->whereNumber('orderId')->name('refund');
    });

    // ---- B05 (ghép từ docs/routes-proposals/B05.php) ----
    // Đề xuất route cho module B05 — Hóa đơn & phiếu in (nạp trong domain_b.php với auth:web + EnsureOwnerTwoFactor).
    Route::prefix('pos/b05')->name('b05.')->group(function () {
        Route::get('/', [B05_InvoiceController::class, 'index'])->name('index');
        Route::get('/export', [B05_InvoiceController::class, 'export'])->name('export');
        Route::get('/template', [B05_InvoiceController::class, 'template'])->name('template');
        Route::post('/template', [B05_InvoiceController::class, 'saveTemplate'])->name('template.save');
        Route::post('/orders/{orderId}/issue', [B05_InvoiceController::class, 'issue'])->whereNumber('orderId')->name('issue');
        Route::get('/{id}', [B05_InvoiceController::class, 'show'])->whereNumber('id')->name('show');
        Route::get('/{id}/receipt', [B05_InvoiceController::class, 'receipt'])->whereNumber('id')->name('receipt');
        Route::post('/{id}/print', [B05_InvoiceController::class, 'print'])->whereNumber('id')->name('print');
        Route::post('/{id}/email', [B05_InvoiceController::class, 'email'])->whereNumber('id')->name('email');
        Route::post('/{id}/replace', [B05_InvoiceController::class, 'replace'])->whereNumber('id')->name('replace');
        Route::post('/{id}/einvoice', [B05_InvoiceController::class, 'einvoice'])->whereNumber('id')->name('einvoice');
    });

    // ---- B06 (ghép từ docs/routes-proposals/B06.php) ----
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
});
