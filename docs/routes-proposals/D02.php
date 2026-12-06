<?php

use App\Domains\Management\Controllers\D02_ProductController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D02 — Quản lý sản phẩm (Phân hệ D).
// Đã được app/routes/domain_d.php bọc sẵn ['web', 'auth:web', EnsureOwnerTwoFactor::class].
Route::prefix('mgmt/d02')->name('d02.')->group(function () {
    Route::get('/', [D02_ProductController::class, 'index'])->name('index');
    Route::get('/create', [D02_ProductController::class, 'create'])->name('create');
    Route::post('/', [D02_ProductController::class, 'store'])->name('store');

    Route::get('/export', [D02_ProductController::class, 'export'])->name('export');
    Route::get('/import', [D02_ProductController::class, 'importForm'])->name('import');
    Route::get('/import/template', [D02_ProductController::class, 'importTemplate'])->name('import.template');
    Route::post('/import/preview', [D02_ProductController::class, 'importPreview'])->name('import.preview');
    Route::post('/import/commit', [D02_ProductController::class, 'importCommit'])->name('import.commit');

    Route::get('/bulk', [D02_ProductController::class, 'bulkForm'])->name('bulk');
    Route::post('/bulk/preview', [D02_ProductController::class, 'bulkPreview'])->name('bulk.preview');
    Route::post('/bulk/commit', [D02_ProductController::class, 'bulkCommit'])->name('bulk.commit');

    Route::get('/{id}', [D02_ProductController::class, 'edit'])->whereNumber('id')->name('edit');
    Route::post('/{id}', [D02_ProductController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/publish', [D02_ProductController::class, 'publish'])->whereNumber('id')->name('publish');
    Route::post('/{id}/duplicate', [D02_ProductController::class, 'duplicate'])->whereNumber('id')->name('duplicate');
    Route::post('/{id}/discontinue', [D02_ProductController::class, 'discontinue'])->whereNumber('id')->name('discontinue');
    Route::post('/{id}/restore', [D02_ProductController::class, 'restore'])->whereNumber('id')->name('restore');
    Route::delete('/{id}', [D02_ProductController::class, 'destroy'])->whereNumber('id')->name('destroy');

    Route::post('/{id}/availability', [D02_ProductController::class, 'toggleAvailability'])->whereNumber('id')->name('availability');
    Route::post('/{id}/sizes', [D02_ProductController::class, 'saveSizes'])->whereNumber('id')->name('sizes.save');
    Route::post('/{id}/channel-prices', [D02_ProductController::class, 'saveChannelPrices'])->whereNumber('id')->name('channel_prices.save');
    Route::post('/{id}/recipe-link', [D02_ProductController::class, 'updateRecipeLink'])->whereNumber('id')->name('recipe_link.update');

    Route::post('/{id}/images', [D02_ProductController::class, 'storeImages'])->whereNumber('id')->name('images.store');
    Route::post('/{id}/images/reorder', [D02_ProductController::class, 'reorderImages'])->whereNumber('id')->name('images.reorder');
    Route::post('/{id}/images/{imageId}/primary', [D02_ProductController::class, 'setPrimaryImage'])->whereNumber(['id', 'imageId'])->name('images.primary');
    Route::delete('/{id}/images/{imageId}', [D02_ProductController::class, 'deleteImage'])->whereNumber(['id', 'imageId'])->name('images.delete');

    Route::get('/{id}/cost', [D02_ProductController::class, 'costAnalysis'])->whereNumber('id')->name('cost');
    Route::get('/{id}/price-histories', [D02_ProductController::class, 'priceHistories'])->whereNumber('id')->name('price_histories');
});
