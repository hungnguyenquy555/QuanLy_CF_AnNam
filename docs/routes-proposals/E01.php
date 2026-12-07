<?php

use App\Domains\Crm\Controllers\E01_CrmController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module E01 — Quản lý khách hàng / CRM (E01.01..E01.23).
// app/routes/domain_ef.php nạp file này KHÔNG kèm middleware, nên nhóm middleware được khai báo ngay tại đây.
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e01')->name('e01.')->group(function (): void {
    // Danh sách, tìm kiếm, lọc, phân loại (E01.12..E01.15, E01.19) và tra cứu tại quầy (E01.04, E01.05)
    Route::get('/', [E01_CrmController::class, 'index'])->name('index');
    Route::get('/lookup', [E01_CrmController::class, 'lookup'])->name('lookup');

    // Hồ sơ khách: tạo, xem, sửa, nhãn, ghi chú, đồng ý quảng cáo, cấp mã (E01.01..E01.11, E01.16, E01.18, E01.21)
    Route::post('/customers', [E01_CrmController::class, 'store'])->name('customers.store');
    Route::post('/customers/assign-codes', [E01_CrmController::class, 'assignCodes'])->name('customers.assign-codes');
    Route::get('/customers/{id}', [E01_CrmController::class, 'show'])->whereNumber('id')->name('customers.show');
    Route::put('/customers/{id}', [E01_CrmController::class, 'update'])->whereNumber('id')->name('customers.update');
    Route::post('/customers/{id}/tags', [E01_CrmController::class, 'tags'])->whereNumber('id')->name('customers.tags');
    Route::post('/customers/{id}/notes', [E01_CrmController::class, 'addNote'])->whereNumber('id')->name('customers.notes');
    Route::post('/customers/{id}/consent', [E01_CrmController::class, 'consent'])->whereNumber('id')->name('customers.consent');

    // Nhóm khách hàng tĩnh / VIP / điều kiện động (E01.14, E01.17)
    Route::get('/groups', [E01_CrmController::class, 'groups'])->name('groups.index');
    Route::post('/groups', [E01_CrmController::class, 'storeGroup'])->name('groups.store');
    Route::post('/groups/{groupId}/members', [E01_CrmController::class, 'addGroupMembers'])->whereNumber('groupId')->name('groups.members.add');
    Route::delete('/groups/{groupId}/members/{customerId}', [E01_CrmController::class, 'removeGroupMember'])
        ->whereNumber('groupId')->whereNumber('customerId')->name('groups.members.remove');

    // Phát hiện và hợp nhất hồ sơ trùng (E01.20)
    Route::get('/duplicates', [E01_CrmController::class, 'duplicates'])->name('duplicates');
    Route::get('/merge/preview', [E01_CrmController::class, 'mergePreview'])->name('merge.preview');
    Route::post('/merge', [E01_CrmController::class, 'merge'])->name('merge');

    // Nhập / xuất danh sách khách (E01.22, E01.23)
    Route::get('/import', [E01_CrmController::class, 'importForm'])->name('import.form');
    Route::post('/import/preview', [E01_CrmController::class, 'importPreview'])->name('import.preview');
    Route::post('/import', [E01_CrmController::class, 'importCommit'])->name('import.commit');
    Route::get('/export', [E01_CrmController::class, 'export'])->name('export');
});
