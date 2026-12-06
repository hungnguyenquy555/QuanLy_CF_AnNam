<?php

use App\Domains\Operations\Controllers\C02_IngredientController;
use Illuminate\Support\Facades\Route;

// Module C02 — Quản lý nguyên vật liệu (prefix /ops/c02, name c02.*)
Route::prefix('ops/c02')->name('c02.')->group(function (): void {
    Route::get('/', [C02_IngredientController::class, 'index'])->name('index');

    Route::get('/categories', [C02_IngredientController::class, 'categories'])->name('categories.index');
    Route::post('/categories', [C02_IngredientController::class, 'storeCategory'])->name('categories.store');
    Route::put('/categories/{code}', [C02_IngredientController::class, 'updateCategory'])
        ->where('code', '[A-Za-z0-9_-]+')
        ->name('categories.update');
    Route::delete('/categories/{code}', [C02_IngredientController::class, 'destroyCategory'])
        ->where('code', '[A-Za-z0-9_-]+')
        ->name('categories.destroy');

    Route::post('/ingredients', [C02_IngredientController::class, 'store'])->name('ingredients.store');
    Route::get('/ingredients/{id}', [C02_IngredientController::class, 'show'])
        ->whereNumber('id')
        ->name('ingredients.show');
    Route::put('/ingredients/{id}', [C02_IngredientController::class, 'update'])
        ->whereNumber('id')
        ->name('ingredients.update');
    Route::post('/ingredients/{id}/image', [C02_IngredientController::class, 'uploadImage'])
        ->whereNumber('id')
        ->name('ingredients.image');
    Route::post('/ingredients/{id}/toggle-active', [C02_IngredientController::class, 'toggleActive'])
        ->whereNumber('id')
        ->name('ingredients.toggle');
    Route::post('/ingredients/{id}/opening-stock', [C02_IngredientController::class, 'openingStock'])
        ->whereNumber('id')
        ->name('ingredients.opening');
    Route::post('/ingredients/{id}/purchase', [C02_IngredientController::class, 'purchase'])
        ->whereNumber('id')
        ->name('ingredients.purchase');
    Route::post('/ingredients/{id}/thresholds', [C02_IngredientController::class, 'updateWarehouseThresholds'])
        ->whereNumber('id')
        ->name('ingredients.thresholds');
    Route::post('/ingredients/{id}/semi-finished-recipe', [C02_IngredientController::class, 'saveSemiFinishedRecipe'])
        ->whereNumber('id')
        ->name('ingredients.semi_finished');
});
