<?php

use App\Domains\Management\Controllers\D08_ExpenseIncomeController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D08 — Quản lý thu chi (D08.01..D08.23).
// Được app/routes/domain_d.php tự động nạp trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
Route::prefix('mgmt/d08')->name('d08.')->group(function (): void {
    // Tổng quan thu chi & đối soát Dòng tiền vs P&L
    Route::get('/', [D08_ExpenseIncomeController::class, 'index'])->name('index');

    // Danh mục khoản thu / khoản chi (D08.01, D08.02)
    Route::get('/categories', [D08_ExpenseIncomeController::class, 'categories'])->name('categories.index');
    Route::post('/categories', [D08_ExpenseIncomeController::class, 'storeCategory'])->name('categories.store');
    Route::post('/categories/seed-defaults', [D08_ExpenseIncomeController::class, 'seedDefaultCategories'])->name('categories.seed');
    Route::post('/categories/{id}', [D08_ExpenseIncomeController::class, 'updateCategory'])->whereNumber('id')->name('categories.update');
    Route::post('/categories/{id}/toggle', [D08_ExpenseIncomeController::class, 'toggleCategory'])->whereNumber('id')->name('categories.toggle');

    // Phiếu thu / phiếu chi, phê duyệt theo hạn mức, đảo chứng từ & đính kèm (D08.03..D08.16, D08.18..D08.22)
    Route::get('/vouchers', [D08_ExpenseIncomeController::class, 'vouchers'])->name('vouchers.index');
    Route::post('/vouchers', [D08_ExpenseIncomeController::class, 'storeVoucher'])->name('vouchers.store');
    Route::get('/vouchers/{id}', [D08_ExpenseIncomeController::class, 'showVoucher'])->whereNumber('id')->name('vouchers.show');
    Route::match(['post', 'put', 'patch'], '/vouchers/{id}', [D08_ExpenseIncomeController::class, 'updateVoucher'])->whereNumber('id')->name('vouchers.update');
    Route::delete('/vouchers/{id}', [D08_ExpenseIncomeController::class, 'destroyVoucher'])->whereNumber('id')->name('vouchers.delete');
    Route::match(['post', 'delete'], '/vouchers/{id}/delete', [D08_ExpenseIncomeController::class, 'destroyVoucher'])->whereNumber('id')->name('vouchers.destroy');
    Route::post('/vouchers/{id}/submit', [D08_ExpenseIncomeController::class, 'submitVoucher'])->whereNumber('id')->name('vouchers.submit');
    Route::post('/vouchers/{id}/post', [D08_ExpenseIncomeController::class, 'postVoucher'])->whereNumber('id')->name('vouchers.post');
    Route::post('/vouchers/{id}/reject', [D08_ExpenseIncomeController::class, 'rejectVoucher'])->whereNumber('id')->name('vouchers.reject');
    Route::post('/vouchers/{id}/reverse', [D08_ExpenseIncomeController::class, 'reverseVoucher'])->whereNumber('id')->name('vouchers.reverse');
    Route::post('/vouchers/{id}/attachments', [D08_ExpenseIncomeController::class, 'uploadAttachment'])->whereNumber('id')->name('vouchers.attachments.store');

    // Tải hóa đơn / chứng từ đính kèm riêng tư (D08.18)
    Route::get('/documents/{id}/download', [D08_ExpenseIncomeController::class, 'downloadDocument'])->whereNumber('id')->name('documents.download');

    // Quản lý khoản thu chi định kỳ (D08.17)
    Route::get('/recurring', [D08_ExpenseIncomeController::class, 'recurring'])->name('recurring.index');
    Route::post('/recurring', [D08_ExpenseIncomeController::class, 'storeRecurring'])->name('recurring.store');
    Route::post('/recurring/generate-due', [D08_ExpenseIncomeController::class, 'generateDueRecurring'])->name('recurring.generate-due');
    Route::post('/recurring/{id}/toggle', [D08_ExpenseIncomeController::class, 'toggleRecurring'])->whereNumber('id')->name('recurring.toggle');
    Route::post('/recurring/{id}/generate', [D08_ExpenseIncomeController::class, 'generateRecurringDraft'])->whereNumber('id')->name('recurring.generate');

    // Tổng hợp thu chi & xuất báo cáo CSV (D08.05..D08.08, D08.23)
    Route::get('/summary', [D08_ExpenseIncomeController::class, 'summary'])->name('summary');
    Route::get('/summary/export', [D08_ExpenseIncomeController::class, 'exportSummary'])->name('summary.export');
});
