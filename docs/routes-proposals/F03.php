<?php

use App\Domains\System\Controllers\F03_NotificationController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module F03 — Quản lý thông báo. Mọi nhân viên có chuông và trang thông báo của riêng mình;
// phần cài đặt chỉ dành cho chủ quán (kiểm tra trong controller).

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('sys/f03')->name('f03.')->group(function (): void {
    Route::get('/', [F03_NotificationController::class, 'index'])->name('index');
    Route::get('/feed', [F03_NotificationController::class, 'feed'])->name('feed');
    Route::post('/read-all', [F03_NotificationController::class, 'readAll'])->name('read-all');
    Route::post('/{id}/open', [F03_NotificationController::class, 'open'])->whereNumber('id')->name('open');
    Route::get('/settings', [F03_NotificationController::class, 'settings'])->name('settings');
    Route::post('/settings', [F03_NotificationController::class, 'saveSettings'])->name('settings.save');
});
