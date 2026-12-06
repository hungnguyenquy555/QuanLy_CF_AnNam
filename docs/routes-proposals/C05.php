<?php

use App\Domains\Operations\Controllers\C05_SupplierController;
use Illuminate\Support\Facades\Route;

// Module C05 — Quản lý nhà cung cấp (prefix /ops/c05, tên c05.*, đã bọc auth:web + EnsureOwnerTwoFactor trong domain_c.php).
Route::prefix('ops/c05')->name('c05.')->group(function (): void {
    Route::get('/', [C05_SupplierController::class, 'index'])->name('index');
    Route::post('/', [C05_SupplierController::class, 'store'])->name('store');

    Route::get('/compare', [C05_SupplierController::class, 'compare'])->name('compare');
    Route::get('/debts', [C05_SupplierController::class, 'debts'])->name('debts');
    Route::post('/quotes', [C05_SupplierController::class, 'storeQuote'])->name('quotes.store');
    Route::post('/payments', [C05_SupplierController::class, 'storePayment'])->name('payments.store');
    Route::get('/documents/{docId}/download', [C05_SupplierController::class, 'downloadDocument'])->whereNumber('docId')->name('documents.download');

    Route::get('/{id}', [C05_SupplierController::class, 'show'])->whereNumber('id')->name('show');
    Route::post('/{id}', [C05_SupplierController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/deactivate', [C05_SupplierController::class, 'deactivate'])->whereNumber('id')->name('deactivate');
    Route::post('/{id}/activate', [C05_SupplierController::class, 'activate'])->whereNumber('id')->name('activate');
    Route::post('/{id}/delete', [C05_SupplierController::class, 'destroy'])->whereNumber('id')->name('destroy');

    Route::post('/{id}/contacts', [C05_SupplierController::class, 'saveContact'])->whereNumber('id')->name('contacts.store');
    Route::post('/{id}/contacts/{contactId}/delete', [C05_SupplierController::class, 'deleteContact'])->whereNumber('id')->name('contacts.destroy');
    Route::post('/{id}/bank', [C05_SupplierController::class, 'updateBank'])->whereNumber('id')->name('bank.update');
    Route::post('/{id}/terms', [C05_SupplierController::class, 'updateTerms'])->whereNumber('id')->name('terms.update');

    Route::post('/{id}/ingredients', [C05_SupplierController::class, 'syncIngredient'])->whereNumber('id')->name('ingredients.store');
    Route::post('/{id}/ingredients/{ingredientId}/delete', [C05_SupplierController::class, 'removeIngredient'])->whereNumber('id')->whereNumber('ingredientId')->name('ingredients.destroy');

    Route::post('/{id}/documents', [C05_SupplierController::class, 'storeDocument'])->whereNumber('id')->name('documents.store');
    Route::post('/{id}/evaluations', [C05_SupplierController::class, 'storeEvaluation'])->whereNumber('id')->name('evaluations.store');
});
