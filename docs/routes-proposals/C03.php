<?php

use App\Domains\Operations\Controllers\C03_BomController;
use Illuminate\Support\Facades\Route;

// Module C03 — Công thức pha chế BOM (prefix /ops/c03, name c03.*)
Route::prefix('ops/c03')->name('c03.')->group(function (): void {
    Route::get('/', [C03_BomController::class, 'index'])->name('index');
    Route::post('/costs/recalculate', [C03_BomController::class, 'recalculate'])->name('costs.recalculate');

    Route::get('/products/{productId}', [C03_BomController::class, 'show'])->whereNumber('productId')->name('products.show');
    Route::post('/products/{productId}/drafts', [C03_BomController::class, 'storeDraft'])->whereNumber('productId')->name('products.drafts.store');
    Route::post('/products/{productId}/copy', [C03_BomController::class, 'copy'])->whereNumber('productId')->name('products.copy');
    Route::get('/products/{productId}/estimate', [C03_BomController::class, 'estimate'])->whereNumber('productId')->name('products.estimate');
    Route::get('/products/{productId}/instructions', [C03_BomController::class, 'instructions'])->whereNumber('productId')->name('instructions');

    Route::put('/versions/{versionId}', [C03_BomController::class, 'updateDraft'])->whereNumber('versionId')->name('versions.update');
    Route::post('/versions/{versionId}/discard', [C03_BomController::class, 'discardDraft'])->whereNumber('versionId')->name('versions.discard');
    Route::post('/versions/{versionId}/activate', [C03_BomController::class, 'activate'])->whereNumber('versionId')->name('versions.activate');
    Route::post('/versions/{versionId}/media', [C03_BomController::class, 'attachMedia'])->whereNumber('versionId')->name('versions.media');
    Route::get('/versions/{versionId}/media/{index}', [C03_BomController::class, 'media'])->whereNumber('versionId')->whereNumber('index')->name('versions.media.show');

    Route::post('/toppings/{toppingId}', [C03_BomController::class, 'saveTopping'])->whereNumber('toppingId')->name('toppings.save');
    Route::post('/options/{optionValueId}', [C03_BomController::class, 'saveOption'])->whereNumber('optionValueId')->name('options.save');
    Route::post('/semi-finished/{ingredientId}', [C03_BomController::class, 'saveSemiFinished'])->whereNumber('ingredientId')->name('semi.save');
});
