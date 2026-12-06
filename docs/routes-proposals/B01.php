<?php

use App\Domains\Pos\Controllers\B01_PosScreenController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module B01 — Màn hình POS (nạp trong domain_b.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('pos/b01')->name('b01.')->group(function () {
    Route::get('/', [B01_PosScreenController::class, 'index'])->name('index');
    Route::get('/products', [B01_PosScreenController::class, 'products'])->name('products');
    Route::get('/products/{id}', [B01_PosScreenController::class, 'productDetail'])->whereNumber('id')->name('products.show');
    Route::post('/price', [B01_PosScreenController::class, 'price'])->name('price');
    Route::post('/drafts', [B01_PosScreenController::class, 'saveDraft'])->name('drafts.save');
    Route::get('/drafts/{cartKey}', [B01_PosScreenController::class, 'showDraft'])->name('drafts.show');
    Route::post('/send', [B01_PosScreenController::class, 'send'])->name('send');
});
