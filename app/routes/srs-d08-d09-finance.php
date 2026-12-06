<?php

// Routes for one SRS work package (srs-d08-d09-finance). Staff and owner routes go in the group below;
// public website routes, if any, go outside it. Required from routes/web.php.

use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:web', EnsureOwnerTwoFactor::class])->group(function () {
    Route::get('/admin/finance', [App\Http\Controllers\FinanceController::class, 'index'])->name('admin.finance');
});