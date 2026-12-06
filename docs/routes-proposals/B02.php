<?php

use App\Domains\Pos\Controllers\B02_TableAreaController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module B02 — Bàn & Khu vực (nạp bởi app/routes/domain_b.php trong nhóm auth:web + EnsureOwnerTwoFactor).
Route::prefix('pos/b02')->name('b02.')->group(function () {
    // B02.10, B02.16, B02.20 - Sơ đồ bàn trực quan theo khu vực/tầng
    Route::get('/', [B02_TableAreaController::class, 'index'])->name('index');
    Route::get('/manage', [B02_TableAreaController::class, 'manage'])->name('manage');

    // B02.01..B02.04 - Khu vực & Tầng
    Route::post('/areas', [B02_TableAreaController::class, 'storeArea'])->name('areas.store');
    Route::post('/areas/{id}', [B02_TableAreaController::class, 'updateArea'])->whereNumber('id')->name('areas.update');
    Route::post('/areas/{id}/toggle', [B02_TableAreaController::class, 'toggleArea'])->whereNumber('id')->name('areas.toggle');
    Route::post('/floors', [B02_TableAreaController::class, 'updateFloors'])->name('floors.update');

    // B02.05..B02.09 - Bàn, sức chứa & sơ đồ tọa độ
    Route::post('/tables', [B02_TableAreaController::class, 'storeTable'])->name('tables.store');
    Route::post('/tables/positions', [B02_TableAreaController::class, 'savePositions'])->name('tables.positions');
    Route::post('/tables/{id}', [B02_TableAreaController::class, 'updateTable'])->whereNumber('id')->name('tables.update');
    Route::post('/tables/{id}/toggle', [B02_TableAreaController::class, 'toggleTable'])->whereNumber('id')->name('tables.toggle');
    Route::post('/tables/{id}/delete', [B02_TableAreaController::class, 'archiveTable'])->whereNumber('id')->name('tables.delete');

    // B02.15 - Khóa / mở khóa bàn tạm thời
    Route::post('/tables/{id}/lock', [B02_TableAreaController::class, 'lockTable'])->whereNumber('id')->name('tables.lock');
    Route::post('/tables/{id}/unlock', [B02_TableAreaController::class, 'unlockTable'])->whereNumber('id')->name('tables.unlock');

    // B02.17..B02.19 - Mã QR bàn
    Route::get('/tables/{id}/qr.svg', [B02_TableAreaController::class, 'qrSvg'])->whereNumber('id')->name('tables.qr.svg');
    Route::get('/tables/{id}/qr-print', [B02_TableAreaController::class, 'qrPrint'])->whereNumber('id')->name('tables.qr.print');
    Route::post('/tables/{id}/regenerate-qr', [B02_TableAreaController::class, 'regenerateQr'])->whereNumber('id')->name('tables.qr.regenerate');

    // B02.10, B02.16, B02.21, B02.22 - Chi tiết bàn, hóa đơn hiện tại & lịch sử phục vụ
    Route::get('/tables/{id}', [B02_TableAreaController::class, 'show'])->whereNumber('id')->name('tables.show');
    Route::get('/tables/{id}/history', [B02_TableAreaController::class, 'history'])->whereNumber('id')->name('tables.history');

    // B02.11..B02.14, B02.23 - Mở, chuyển, ghép/gộp, tách, đóng phiên bàn
    Route::post('/tables/{id}/open', [B02_TableAreaController::class, 'openSession'])->whereNumber('id')->name('tables.open');
    Route::post('/tables/{id}/transfer', [B02_TableAreaController::class, 'transfer'])->whereNumber('id')->name('tables.transfer');
    Route::post('/tables/{id}/join', [B02_TableAreaController::class, 'join'])->whereNumber('id')->name('tables.join');
    Route::post('/tables/{id}/merge', [B02_TableAreaController::class, 'merge'])->whereNumber('id')->name('tables.merge');
    Route::post('/tables/{id}/unjoin', [B02_TableAreaController::class, 'unjoin'])->whereNumber('id')->name('tables.unjoin');
    Route::post('/tables/{id}/split', [B02_TableAreaController::class, 'split'])->whereNumber('id')->name('tables.split');
    Route::post('/tables/{id}/close', [B02_TableAreaController::class, 'closeSession'])->whereNumber('id')->name('tables.close');

    // B02.20 - Quản lý bàn đặt trước (lát cắt V1)
    Route::post('/reservations/{id}/assign', [B02_TableAreaController::class, 'assignReservation'])->whereNumber('id')->name('reservations.assign');
});
