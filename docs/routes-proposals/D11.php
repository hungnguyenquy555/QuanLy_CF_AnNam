<?php

use App\Domains\Management\Controllers\D11_AssetController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D11 — Quản lý tài sản và thiết bị (D11.01..D11.17).
// Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
Route::prefix('mgmt/d11')->name('d11.')->group(function (): void {
    // Danh mục, danh sách, tình trạng, cảnh báo bảo trì, tổng giá trị (D11.01, D11.11, D11.13, D11.16)
    Route::get('/', [D11_AssetController::class, 'index'])->name('index');

    // Tài sản: thêm, hồ sơ, sửa, giá trị, phiếu chi mua, tình trạng, chứng từ, thanh lý (D11.02..D11.11, D11.16, D11.17)
    Route::post('/assets', [D11_AssetController::class, 'store'])->name('assets.store');
    Route::get('/assets/{id}', [D11_AssetController::class, 'show'])->whereNumber('id')->name('assets.show');
    Route::post('/assets/{id}', [D11_AssetController::class, 'update'])->whereNumber('id')->name('assets.update');
    Route::post('/assets/{id}/value', [D11_AssetController::class, 'value'])->whereNumber('id')->name('assets.value');
    Route::post('/assets/{id}/purchase-payment', [D11_AssetController::class, 'purchasePayment'])->whereNumber('id')->name('assets.purchase-payment');
    Route::post('/assets/{id}/status', [D11_AssetController::class, 'status'])->whereNumber('id')->name('assets.status');
    Route::post('/assets/{id}/documents', [D11_AssetController::class, 'attach'])->whereNumber('id')->name('assets.documents.store');
    Route::get('/assets/{id}/documents/{docId}', [D11_AssetController::class, 'document'])->whereNumber('id')->whereNumber('docId')->name('assets.documents.show');
    Route::post('/assets/{id}/dispose', [D11_AssetController::class, 'dispose'])->whereNumber('id')->name('assets.dispose');

    // Bảo trì / vệ sinh / sửa chữa và chi phí (D11.03, D11.05, D11.12, D11.14, D11.15)
    Route::post('/assets/{id}/maintenances', [D11_AssetController::class, 'scheduleMaintenance'])->whereNumber('id')->name('maintenances.store');
    Route::post('/maintenances/{maintenanceId}/complete', [D11_AssetController::class, 'completeMaintenance'])->whereNumber('maintenanceId')->name('maintenances.complete');
    Route::post('/maintenances/{maintenanceId}/cancel', [D11_AssetController::class, 'cancelMaintenance'])->whereNumber('maintenanceId')->name('maintenances.cancel');
    Route::post('/maintenances/{maintenanceId}/cost', [D11_AssetController::class, 'maintenanceCost'])->whereNumber('maintenanceId')->name('maintenances.cost');
});
