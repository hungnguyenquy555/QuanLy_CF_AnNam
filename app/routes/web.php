<?php

use App\Http\Controllers\CafeController;
use App\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/login'));
Route::get('/login', [CafeController::class, 'loginPage'])->name('login');
Route::post('/login', [CafeController::class, 'login'])->middleware('throttle:8,1');
Route::post('/logout', [CafeController::class, 'logout'])->middleware('auth');
Route::get('/account/password', [CafeController::class, 'passwordPage'])->middleware('auth')->name('account.password');
Route::post('/account/password', [CafeController::class, 'changePassword'])->middleware(['auth', 'throttle:5,1']);
Route::get('/qr/{token}', [CafeController::class, 'menu'])->name('qr.menu');
Route::get('/qr/{token}/cart', [CafeController::class, 'cart'])->name('qr.cart');
Route::post('/qr/{token}/order', [CafeController::class, 'submitOrder'])->middleware('throttle:6,1');
Route::get('/request/{receipt}', [CafeController::class, 'receipt'])->name('qr.receipt');
Route::middleware('auth')->prefix('staff')->group(function () {
    Route::get('/', [CafeController::class, 'dashboard'])->name('staff.dashboard');
    Route::get('/tables/{id}', [CafeController::class, 'tableDetail'])->name('staff.table');
    Route::get('/batches/{id}/print', [CafeController::class, 'printTicket'])->name('staff.print-ticket');
    Route::get('/orders/{id}/print', [CafeController::class, 'printReceipt'])->name('staff.print-receipt');
    Route::post('/tables/{id}/close-empty', [CafeController::class, 'closeEmptyTable']);
    Route::post('/batches/{id}/confirm', [CafeController::class, 'confirmBatch']);
    Route::post('/batches/{id}/reject', [CafeController::class, 'rejectBatch']);
    Route::post('/items/{id}/status', [CafeController::class, 'itemStatus']);
    Route::post('/orders/{id}/pay', [CafeController::class, 'pay']);
});
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::get('/', [CafeController::class, 'admin'])->name('admin.dashboard');
    Route::post('/tables', [CafeController::class, 'addTable']);
    Route::get('/tables/{id}/qr.svg', [CafeController::class, 'tableQr'])->name('admin.tableQr');
    Route::post('/tables/{id}/toggle', [CafeController::class, 'toggleTable']);
    Route::post('/tables/{id}/delete', [CafeController::class, 'deleteTable'])->name('admin.tables.delete');
    Route::post('/products', [CafeController::class, 'addProduct']);
    Route::post('/products/{id}/update', [CafeController::class, 'updateProduct']);
    Route::post('/products/{productId}/sizes', [CafeController::class, 'addSize'])->name('admin.sizes.add');
    Route::post('/sizes/{id}/update', [CafeController::class, 'updateSize'])->name('admin.sizes.update');
    Route::post('/products/{productId}/toppings', [CafeController::class, 'addTopping'])->name('admin.toppings.add');
    Route::post('/toppings/{id}/update', [CafeController::class, 'updateTopping'])->name('admin.toppings.update');
    Route::post('/users', [CafeController::class, 'addUser']);
    Route::get('/inventory', [InventoryController::class, 'index'])->name('admin.inventory');
    Route::post('/ingredients', [InventoryController::class, 'addIngredient'])->name('admin.ingredients.add');
    Route::post('/ingredients/{id}/adjust', [InventoryController::class, 'adjustStock'])->name('admin.ingredients.adjust');
    Route::post('/recipes', [InventoryController::class, 'setRecipe'])->name('admin.recipes.set');
});
