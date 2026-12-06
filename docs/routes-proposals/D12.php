<?php

use App\Domains\Management\Controllers\D12_DashboardController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D12 — Dashboard tổng quan (D12.01..D12.28). Chỉ có route GET (module chỉ đọc).
// Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
Route::prefix('mgmt/d12')->name('d12.')->group(function (): void {
    // Toàn bộ dashboard theo kỳ / cơ sở / kênh (D12.01..D12.27), HTML hoặc JSON
    Route::get('/', [D12_DashboardController::class, 'index'])->name('index');

    // Số liệu hiện tại để điện thoại làm mới định kỳ (D12.22..D12.25, D12.28)
    Route::get('/live', [D12_DashboardController::class, 'live'])->name('live');
});
