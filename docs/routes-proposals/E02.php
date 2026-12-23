<?php

use App\Domains\Crm\Controllers\E02_LoyaltyController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module E02 — Quản lý thành viên và tích điểm (E02.01..E02.20).
// app/routes/domain_ef.php nạp trực tiếp file này (không có nhóm middleware) nên tự bọc web + auth:web + 2FA chủ quán.
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e02')->name('e02.')->group(function (): void {
    // Tổng quan: quy tắc, hạng, thống kê, danh sách thành viên (E02.02–E02.06, E02.20)
    Route::get('/', [E02_LoyaltyController::class, 'index'])->name('index');
    Route::get('/stats', [E02_LoyaltyController::class, 'stats'])->name('stats');

    // Hạng thành viên, điều kiện lên/duy trì hạng, quyền lợi (E02.02–E02.05)
    Route::post('/tiers', [E02_LoyaltyController::class, 'storeTier'])->name('tiers.store');
    Route::post('/tiers/review', [E02_LoyaltyController::class, 'reviewTiers'])->name('tiers.review');
    Route::put('/tiers/{id}', [E02_LoyaltyController::class, 'updateTier'])->whereNumber('id')->name('tiers.update');
    Route::post('/tiers/{id}/toggle', [E02_LoyaltyController::class, 'toggleTier'])->whereNumber('id')->name('tiers.toggle');

    // Thẻ, QR, lịch sử, điều chỉnh, đổi điểm lấy voucher (E02.08, E02.13, E02.15–E02.17)
    Route::get('/members/{customerId}', [E02_LoyaltyController::class, 'member'])->whereNumber('customerId')->name('members.show');
    Route::get('/members/{customerId}/qr', [E02_LoyaltyController::class, 'qr'])->whereNumber('customerId')->name('members.qr');
    Route::post('/members/{customerId}/adjust', [E02_LoyaltyController::class, 'adjust'])->whereNumber('customerId')->middleware('throttle:30,1')->name('members.adjust');
    Route::post('/members/{customerId}/redeem-voucher', [E02_LoyaltyController::class, 'redeemVoucher'])->whereNumber('customerId')->middleware('throttle:30,1')->name('members.redeem-voucher');
    Route::post('/qr/resolve', [E02_LoyaltyController::class, 'resolveQr'])->middleware('throttle:60,1')->name('qr.resolve');

    // Dùng điểm giảm giá trên đơn / hoàn điểm giữ (E02.10)
    Route::post('/orders/{orderId}/points', [E02_LoyaltyController::class, 'applyOrderPoints'])->whereNumber('orderId')->name('orders.points.apply');
    Route::post('/orders/{orderId}/points/release', [E02_LoyaltyController::class, 'releaseOrderPoints'])->whereNumber('orderId')->name('orders.points.release');

    // Thẻ thành viên trả phí: bán tại quầy, áp / gỡ giảm giá mỗi ngày trên đơn đang mở
    Route::get('/paid-cards', [E02_LoyaltyController::class, 'paidCards'])->name('paid-cards');
    Route::post('/paid-cards', [E02_LoyaltyController::class, 'sellPaidCard'])->middleware('throttle:30,1')->name('paid-cards.sell');
    Route::post('/orders/{orderId}/paid-card', [E02_LoyaltyController::class, 'applyPaidCard'])->whereNumber('orderId')->middleware('throttle:60,1')->name('orders.paid-card.apply');
    Route::post('/orders/{orderId}/paid-card/release', [E02_LoyaltyController::class, 'releasePaidCard'])->whereNumber('orderId')->name('orders.paid-card.release');

    // Hết hạn, thu hồi đơn hủy, thưởng sinh nhật / sự kiện (E02.12, E02.14, E02.18, E02.19)
    Route::post('/expire', [E02_LoyaltyController::class, 'expire'])->name('expire');
    Route::post('/reconcile-cancellations', [E02_LoyaltyController::class, 'reconcileCancellations'])->name('reconcile-cancellations');
    Route::post('/bonus/birthday', [E02_LoyaltyController::class, 'birthdayBonus'])->name('bonus.birthday');
    Route::post('/bonus/event', [E02_LoyaltyController::class, 'eventBonus'])->name('bonus.event');
});
