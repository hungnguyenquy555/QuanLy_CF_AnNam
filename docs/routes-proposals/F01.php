<?php

use App\Domains\System\Controllers\F01_AuthController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module F01 — Xác thực và quản lý tài khoản.
// Đăng nhập, thử thách 2FA, cài 2FA, đổi mật khẩu, đăng xuất: dùng route chuẩn trong web.php
// (/login, /login/two-factor, /account/two-factor, /account/password, /logout). Không mở lại ở đây.

Route::middleware(['web'])->prefix('sys/f01')->name('f01.')->group(function (): void {
    // Công khai: quên mật khẩu nhân viên (F01.04), có throttle và không lộ email tồn tại hay không.
    Route::get('/forgot-password', [F01_AuthController::class, 'forgotPasswordForm'])->name('password.forgot');
    Route::post('/forgot-password', [F01_AuthController::class, 'sendPasswordResetLink'])->middleware('throttle:10,1')->name('password.forgot.send');
    Route::get('/reset-password/{token}', [F01_AuthController::class, 'resetPasswordForm'])->where('token', '[A-Za-z0-9]{64}')->name('password.reset');
    Route::post('/reset-password', [F01_AuthController::class, 'resetPassword'])->middleware('throttle:10,1')->name('password.reset.submit');
});

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('sys/f01')->name('f01.')->group(function (): void {
    Route::get('/', [F01_AuthController::class, 'profile'])->name('index');
    Route::get('/profile', [F01_AuthController::class, 'profile'])->name('profile');
    Route::post('/profile', [F01_AuthController::class, 'updateProfile'])->middleware('throttle:10,1')->name('profile.update');
    Route::get('/profile/avatar', [F01_AuthController::class, 'showAvatar'])->name('profile.avatar');

    Route::get('/sessions', [F01_AuthController::class, 'sessions'])->name('sessions');
    Route::post('/sessions/revoke-others', [F01_AuthController::class, 'revokeOtherSessions'])->name('sessions.revoke-others');
    Route::post('/sessions/{sessionId}/revoke', [F01_AuthController::class, 'revokeSession'])->where('sessionId', '[A-Za-z0-9]+')->name('sessions.revoke');

    Route::get('/login-history', [F01_AuthController::class, 'loginHistory'])->name('login-history');

    Route::get('/security', [F01_AuthController::class, 'securityIndex'])->name('security');
    Route::post('/security/users/{id}/lock', [F01_AuthController::class, 'lockUser'])->whereNumber('id')->name('security.lock');
    Route::post('/security/users/{id}/unlock', [F01_AuthController::class, 'unlockUser'])->whereNumber('id')->name('security.unlock');
    Route::post('/security/users/{id}/revoke-sessions', [F01_AuthController::class, 'revokeUserSessions'])->whereNumber('id')->name('security.revoke-sessions');
});
