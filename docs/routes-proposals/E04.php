<?php

use App\Domains\Crm\Controllers\E04_VoucherController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module E04 — Quản lý voucher (E04.01..E04.17).
// app/routes/domain_ef.php nạp trực tiếp file này KHÔNG kèm middleware, nên tự bọc web + auth:web + 2FA chủ quán.
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e04')->name('e04.')->group(function (): void {
    // Danh sách, tạo mới, thống kê và danh sách chưa dùng/sắp hết hạn (route tĩnh đặt trước {id})
    Route::get('/', [E04_VoucherController::class, 'index'])->name('index');
    Route::get('/create', [E04_VoucherController::class, 'create'])->name('create');
    Route::get('/stats', [E04_VoucherController::class, 'stats'])->name('stats');
    Route::get('/unused', [E04_VoucherController::class, 'unused'])->name('unused');

    // Tạo đơn lẻ, tạo hàng loạt và phát hành tự động (E04.01, E04.02, E04.11)
    Route::post('/', [E04_VoucherController::class, 'store'])->name('store');
    Route::post('/batch', [E04_VoucherController::class, 'batchStore'])->name('batch.store');
    Route::post('/auto-issue', [E04_VoucherController::class, 'autoIssue'])->name('auto-issue');

    // Kiểm tra hợp lệ và vòng đời giữ chỗ -> chốt dùng -> giải phóng -> xử lý hủy/hoàn đơn (E04.12, E04.14)
    Route::post('/validate', [E04_VoucherController::class, 'validateCode'])->name('validate');
    Route::post('/orders/{orderId}/hold', [E04_VoucherController::class, 'hold'])->whereNumber('orderId')->name('orders.hold');
    Route::post('/orders/{orderId}/commit', [E04_VoucherController::class, 'commit'])->whereNumber('orderId')->name('orders.commit');
    Route::post('/orders/{orderId}/release', [E04_VoucherController::class, 'release'])->whereNumber('orderId')->name('orders.release');
    Route::post('/orders/{orderId}/cancel-handle', [E04_VoucherController::class, 'cancelHandle'])->whereNumber('orderId')->name('orders.cancel-handle');

    // Chi tiết, cập nhật và thu hồi voucher (E04.13, E04.15)
    Route::get('/{id}', [E04_VoucherController::class, 'show'])->whereNumber('id')->name('show');
    Route::put('/{id}', [E04_VoucherController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/revoke', [E04_VoucherController::class, 'revoke'])->whereNumber('id')->name('revoke');
});
