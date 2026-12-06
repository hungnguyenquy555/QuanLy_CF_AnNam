<?php

use App\Domains\Operations\Controllers\C01_KdsController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module C01 — Pha chế KDS (nạp trong domain_c.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('ops/c01')->name('c01.')->group(function () {
    Route::get('/', [C01_KdsController::class, 'index'])->name('index');
    Route::get('/sync', [C01_KdsController::class, 'sync'])->name('sync');
    Route::get('/history', [C01_KdsController::class, 'history'])->name('history');
    Route::get('/stats', [C01_KdsController::class, 'stats'])->name('stats');
    Route::get('/stations', [C01_KdsController::class, 'stations'])->name('stations');
    Route::post('/stations', [C01_KdsController::class, 'saveStation'])->name('stations.save');
    Route::post('/items/{itemId}/start', [C01_KdsController::class, 'start'])->whereNumber('itemId')->name('items.start');
    Route::post('/items/{itemId}/ready', [C01_KdsController::class, 'complete'])->whereNumber('itemId')->name('items.ready');
    Route::post('/items/{itemId}/serve', [C01_KdsController::class, 'serve'])->whereNumber('itemId')->name('items.serve');
    Route::post('/items/{itemId}/remake', [C01_KdsController::class, 'remake'])->whereNumber('itemId')->name('items.remake');
    Route::post('/items/{itemId}/issue', [C01_KdsController::class, 'issue'])->whereNumber('itemId')->name('items.issue');
    Route::post('/items/{itemId}/resolve', [C01_KdsController::class, 'resolve'])->whereNumber('itemId')->name('items.resolve');
    Route::post('/items/{itemId}/priority', [C01_KdsController::class, 'priority'])->whereNumber('itemId')->name('items.priority');
    Route::post('/batches/{batchId}/start', [C01_KdsController::class, 'startBatch'])->whereNumber('batchId')->name('batches.start');
    Route::post('/batches/{batchId}/ready', [C01_KdsController::class, 'completeBatch'])->whereNumber('batchId')->name('batches.ready');
    Route::post('/changes/{historyId}/ack', [C01_KdsController::class, 'acknowledge'])->whereNumber('historyId')->name('changes.ack');
});
