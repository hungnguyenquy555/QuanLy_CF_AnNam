<?php

use App\Domains\Operations\Controllers\C04_InventoryController;
use Illuminate\Support\Facades\Route;

// Module C04 — Quản lý kho (prefix /ops/c04, name c04.*)
Route::prefix('ops/c04')->name('c04.')->group(function (): void {
    Route::get('/', [C04_InventoryController::class, 'index'])->name('index');

    Route::get('/warehouses', [C04_InventoryController::class, 'warehouseIndex'])->name('warehouses.index');
    Route::post('/warehouses', [C04_InventoryController::class, 'warehouseStore'])->name('warehouses.store');
    Route::put('/warehouses/{id}', [C04_InventoryController::class, 'warehouseUpdate'])->whereNumber('id')->name('warehouses.update');
    Route::post('/warehouses/{id}/toggle', [C04_InventoryController::class, 'warehouseToggle'])->whereNumber('id')->name('warehouses.toggle');

    Route::get('/documents', [C04_InventoryController::class, 'documentIndex'])->name('documents.index');
    Route::post('/documents', [C04_InventoryController::class, 'documentStore'])->name('documents.store');
    Route::get('/documents/{id}', [C04_InventoryController::class, 'documentShow'])->whereNumber('id')->name('documents.show');
    Route::post('/documents/{id}/post', [C04_InventoryController::class, 'documentPost'])->whereNumber('id')->name('documents.post');
    Route::post('/documents/{id}/cancel', [C04_InventoryController::class, 'documentCancel'])->whereNumber('id')->name('documents.cancel');
    Route::post('/documents/{id}/reverse', [C04_InventoryController::class, 'documentReverse'])->whereNumber('id')->name('documents.reverse');
    Route::post('/lots/{lotId}/dispose', [C04_InventoryController::class, 'lotDispose'])->whereNumber('lotId')->name('lots.dispose');

    Route::get('/stocktakes', [C04_InventoryController::class, 'stocktakeIndex'])->name('stocktakes.index');
    Route::post('/stocktakes', [C04_InventoryController::class, 'stocktakeStore'])->name('stocktakes.store');
    Route::post('/adjustments', [C04_InventoryController::class, 'adjustmentStore'])->name('adjustments.store');
    Route::get('/stocktakes/{id}', [C04_InventoryController::class, 'stocktakeShow'])->whereNumber('id')->name('stocktakes.show');
    Route::post('/stocktakes/{id}/counts', [C04_InventoryController::class, 'stocktakeCount'])->whereNumber('id')->name('stocktakes.count');
    Route::post('/stocktakes/{id}/submit', [C04_InventoryController::class, 'stocktakeSubmit'])->whereNumber('id')->name('stocktakes.submit');
    Route::post('/stocktakes/{id}/approve', [C04_InventoryController::class, 'stocktakeApprove'])->whereNumber('id')->name('stocktakes.approve');
    Route::post('/stocktakes/{id}/reject', [C04_InventoryController::class, 'stocktakeReject'])->whereNumber('id')->name('stocktakes.reject');

    Route::get('/movements', [C04_InventoryController::class, 'movements'])->name('movements');
    Route::get('/reports', [C04_InventoryController::class, 'reports'])->name('reports');
    Route::post('/production', [C04_InventoryController::class, 'produce'])->name('production.store');
    Route::post('/settings/expiry', [C04_InventoryController::class, 'expirySettings'])->name('settings.expiry');
    Route::get('/export/{type}', [C04_InventoryController::class, 'export'])->where('type', 'balances|lots|movements')->name('export');
});
