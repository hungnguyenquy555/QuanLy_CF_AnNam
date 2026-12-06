<?php

use App\Domains\Pos\Controllers\B05_InvoiceController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module B05 — Hóa đơn & phiếu in (nạp trong domain_b.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('pos/b05')->name('b05.')->group(function () {
    Route::get('/', [B05_InvoiceController::class, 'index'])->name('index');
    Route::get('/export', [B05_InvoiceController::class, 'export'])->name('export');
    Route::get('/template', [B05_InvoiceController::class, 'template'])->name('template');
    Route::post('/template', [B05_InvoiceController::class, 'saveTemplate'])->name('template.save');
    Route::post('/orders/{orderId}/issue', [B05_InvoiceController::class, 'issue'])->whereNumber('orderId')->name('issue');
    Route::get('/{id}', [B05_InvoiceController::class, 'show'])->whereNumber('id')->name('show');
    Route::get('/{id}/receipt', [B05_InvoiceController::class, 'receipt'])->whereNumber('id')->name('receipt');
    Route::post('/{id}/print', [B05_InvoiceController::class, 'print'])->whereNumber('id')->name('print');
    Route::post('/{id}/email', [B05_InvoiceController::class, 'email'])->whereNumber('id')->name('email');
    Route::post('/{id}/replace', [B05_InvoiceController::class, 'replace'])->whereNumber('id')->name('replace');
    Route::post('/{id}/einvoice', [B05_InvoiceController::class, 'einvoice'])->whereNumber('id')->name('einvoice');
});