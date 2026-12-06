<?php

// Phân hệ D — Quản trị kinh doanh & Báo cáo (D01..D13).
// Tự động nạp đề xuất route của từng module phân hệ D; mặc định bọc middleware nhân viên + 2FA owner.

use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->group(function () {
    foreach (['D01', 'D02', 'D03', 'D04', 'D05', 'D06', 'D07', 'D08', 'D09', 'D10', 'D11', 'D12', 'D13'] as $moduleCode) {
        $proposalFile = base_path('../docs/routes-proposals/'.$moduleCode.'.php');
        if (is_file($proposalFile)) {
            require $proposalFile;
        }
    }
});
