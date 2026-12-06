<?php

use App\Domains\Management\Controllers\D01_CategoryController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module D01 — Quản lý danh mục sản phẩm (nạp trong domain_d.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('mgmt/d01')->name('d01.')->group(function () {
    Route::get('/', [D01_CategoryController::class, 'index'])->name('index');
    Route::get('/{id}/edit', [D01_CategoryController::class, 'edit'])->whereNumber('id')->name('edit');
    Route::post('/', [D01_CategoryController::class, 'store'])->name('store');
    Route::post('/reorder', [D01_CategoryController::class, 'reorder'])->name('reorder');
    Route::post('/{id}', [D01_CategoryController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/delete', [D01_CategoryController::class, 'destroy'])->whereNumber('id')->name('destroy');
    Route::post('/{id}/toggle-active', [D01_CategoryController::class, 'toggleActive'])->whereNumber('id')->name('toggle-active');
    Route::post('/{id}/toggle-featured', [D01_CategoryController::class, 'toggleFeatured'])->whereNumber('id')->name('toggle-featured');
    Route::post('/{id}/channels', [D01_CategoryController::class, 'updateChannels'])->whereNumber('id')->name('channels');
    Route::post('/{id}/parent', [D01_CategoryController::class, 'updateParent'])->whereNumber('id')->name('parent');
});
