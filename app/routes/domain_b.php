<?php

// Phân hệ B — Bán hàng POS (B01..B06).
// Tự động nạp đề xuất route của từng module phân hệ B; mặc định bọc middleware nhân viên + 2FA owner.

use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->group(function () {
    foreach (['B01', 'B02', 'B03', 'B04', 'B05', 'B06'] as $moduleCode) {
        $proposalFile = base_path('../docs/routes-proposals/'.$moduleCode.'.php');
        if (is_file($proposalFile)) {
            require $proposalFile;
        }
    }
});
