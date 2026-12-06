<?php

use App\Domains\Management\Controllers\D04_ComboController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module D04 — Quản lý Combo (D04.01..D04.12).
// Được app/routes/domain_d.php nạp tự động trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
Route::prefix('mgmt/d04')->name('d04.')->group(function () {
    // Route tĩnh đặt trước route động /{id}
    Route::get('/', [D04_ComboController::class, 'index'])->name('index');
    Route::get('/create', [D04_ComboController::class, 'create'])->name('create');
    Route::get('/stats', [D04_ComboController::class, 'stats'])->name('stats');
    Route::get('/catalog/website', [D04_ComboController::class, 'catalogWebsite'])->name('catalog.website');
    Route::get('/catalog/pos', [D04_ComboController::class, 'catalogPos'])->name('catalog.pos');
    Route::post('/', [D04_ComboController::class, 'store'])->name('store');

    // Route chi tiết & thao tác theo ID combo
    Route::get('/{id}/edit', [D04_ComboController::class, 'edit'])->whereNumber('id')->name('edit');
    Route::get('/{id}/cost', [D04_ComboController::class, 'cost'])->whereNumber('id')->name('cost');
    Route::match(['post', 'put', 'patch'], '/{id}', [D04_ComboController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/toggle-active', [D04_ComboController::class, 'toggleActive'])->whereNumber('id')->name('toggle-active');
    Route::post('/{id}/validate-selection', [D04_ComboController::class, 'validateSelection'])->whereNumber('id')->name('validate-selection');
    Route::post('/{id}/delete', [D04_ComboController::class, 'destroy'])->whereNumber('id')->name('destroy');
    Route::delete('/{id}', [D04_ComboController::class, 'destroy'])->whereNumber('id')->name('destroy.delete');
});
