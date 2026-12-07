<?php

use App\Domains\Crm\Controllers\E03_PromotionController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module E03 — Quản lý khuyến mãi (E03.01..E03.25).
// app/routes/domain_ef.php nạp trực tiếp file này không tự bọc middleware nên nhóm middleware được khai báo ngay tại đây.
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e03')->name('e03.')->group(function (): void {
    // Route tĩnh đặt trước các route {id}
    Route::get('/', [E03_PromotionController::class, 'index'])->name('index');
    Route::get('/create', [E03_PromotionController::class, 'create'])->name('create');
    Route::post('/', [E03_PromotionController::class, 'store'])->name('store');
    Route::get('/stats', [E03_PromotionController::class, 'stats'])->name('stats');
    Route::post('/evaluate', [E03_PromotionController::class, 'evaluate'])->name('evaluate');
    Route::post('/orders/{orderId}/apply', [E03_PromotionController::class, 'applyToOrder'])
        ->whereNumber('orderId')
        ->name('orders.apply');

    // Route chi tiết / vòng đời theo {id}
    Route::get('/{id}/edit', [E03_PromotionController::class, 'edit'])->whereNumber('id')->name('edit');
    Route::put('/{id}', [E03_PromotionController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/activate', [E03_PromotionController::class, 'activate'])->whereNumber('id')->name('activate');
    Route::post('/{id}/pause', [E03_PromotionController::class, 'pause'])->whereNumber('id')->name('pause');
    Route::delete('/{id}', [E03_PromotionController::class, 'destroy'])->whereNumber('id')->name('destroy');
});
