<?php

// Phân hệ C — Quản lý vận hành KDS & Kho (C01..C08).
// Tự động nạp đề xuất route của từng module phân hệ C; mặc định bọc middleware nhân viên + 2FA owner.

use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->group(function () {
    foreach (['C01', 'C02', 'C03', 'C04', 'C05', 'C06', 'C07', 'C08'] as $moduleCode) {
        $proposalFile = base_path('../docs/routes-proposals/'.$moduleCode.'.php');
        if (is_file($proposalFile)) {
            require $proposalFile;
        }
    }
});
