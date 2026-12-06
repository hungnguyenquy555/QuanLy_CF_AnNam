<?php

use App\Domains\Management\Controllers\D05_EmployeeController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho Module D05 — Quản lý nhân viên (D05.01..D05.20)
// Được bọc bởi middleware ['web', 'auth:web', EnsureOwnerTwoFactor::class] trong app/routes/domain_d.php.

Route::prefix('mgmt/d05')->name('d05.')->group(function (): void {
    Route::get('/', [D05_EmployeeController::class, 'index'])->name('index');
    Route::get('/export', [D05_EmployeeController::class, 'export'])->name('export');
    Route::post('/employees', [D05_EmployeeController::class, 'store'])->name('employees.store');

    Route::prefix('employees/{id}')->whereNumber('id')->name('employees.')->group(function (): void {
        Route::get('/', [D05_EmployeeController::class, 'show'])->name('show');
        Route::post('/', [D05_EmployeeController::class, 'update'])->name('update');
        Route::post('/avatar', [D05_EmployeeController::class, 'uploadAvatar'])->name('avatar.upload');
        Route::get('/avatar', [D05_EmployeeController::class, 'showAvatar'])->name('avatar.show');
        Route::post('/contracts', [D05_EmployeeController::class, 'storeContract'])->name('contracts.store');
        Route::get('/contracts/{docId}', [D05_EmployeeController::class, 'downloadContract'])->whereNumber('docId')->name('contracts.download');
        Route::post('/account', [D05_EmployeeController::class, 'createAccount'])->name('account.create');
        Route::post('/roles', [D05_EmployeeController::class, 'assignRoles'])->name('roles.assign');
        Route::post('/branch', [D05_EmployeeController::class, 'assignBranch'])->name('branch.assign');
        Route::post('/lock', [D05_EmployeeController::class, 'lockAccount'])->name('lock');
        Route::post('/unlock', [D05_EmployeeController::class, 'unlockAccount'])->name('unlock');
        Route::post('/resign', [D05_EmployeeController::class, 'resign'])->name('resign');
    });
});
