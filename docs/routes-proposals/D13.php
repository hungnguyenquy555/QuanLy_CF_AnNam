<?php

use App\Domains\Management\Controllers\D13_ReportController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D13 — Báo cáo và thống kê (D13.01..D13.45).
// Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
// Module CHỈ ĐỌC TUYỆT ĐỐI: chỉ khai báo route GET, không có route POST/PUT/PATCH/DELETE.
Route::prefix('mgmt/d13')->name('d13.')->group(function (): void {
    Route::get('/', [D13_ReportController::class, 'index'])->name('index');
    Route::get('/compare', [D13_ReportController::class, 'compare'])->name('compare');
    Route::get('/export', [D13_ReportController::class, 'export'])->name('export');
    Route::get('/print', [D13_ReportController::class, 'print'])->name('print');
    Route::get('/sections/{section}', [D13_ReportController::class, 'section'])
        ->where('section', '[a-z0-9_]+')
        ->name('section');
});
