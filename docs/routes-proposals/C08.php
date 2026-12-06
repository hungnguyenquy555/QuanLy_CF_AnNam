<?php

use App\Domains\Operations\Controllers\C08_DeliveryController;
use Illuminate\Support\Facades\Route;

// Đề xuất route cho module C08 — Quản lý giao hàng (nạp trong domain_c.php với auth:web + EnsureOwnerTwoFactor).
Route::prefix('ops/c08')->name('c08.')->group(function () {
    Route::get('/', [C08_DeliveryController::class, 'index'])->name('index');
    Route::get('/stats', [C08_DeliveryController::class, 'stats'])->name('stats');

    Route::get('/create', [C08_DeliveryController::class, 'create'])->name('create');
    Route::post('/orders', [C08_DeliveryController::class, 'storeOrder'])->name('orders.store');
    Route::post('/orders/{orderId}/attach', [C08_DeliveryController::class, 'attachOrder'])->whereNumber('orderId')->name('orders.attach');
    Route::post('/verify-address', [C08_DeliveryController::class, 'verifyAddress'])->name('verify-address');

    Route::get('/zones', [C08_DeliveryController::class, 'zones'])->name('zones');
    Route::post('/zones', [C08_DeliveryController::class, 'storeZone'])->name('zones.store');
    Route::post('/zones/{zoneId}', [C08_DeliveryController::class, 'updateZone'])->whereNumber('zoneId')->name('zones.update');
    Route::post('/zones/{zoneId}/toggle', [C08_DeliveryController::class, 'toggleZone'])->whereNumber('zoneId')->name('zones.toggle');
    Route::post('/zones/{zoneId}/fee-rules', [C08_DeliveryController::class, 'saveFeeRules'])->whereNumber('zoneId')->name('zones.fee-rules');

    Route::get('/integrations', [C08_DeliveryController::class, 'integrations'])->name('integrations');
    Route::post('/integrations', [C08_DeliveryController::class, 'saveIntegration'])->name('integrations.save');
    Route::post('/integrations/outbox/{outboxId}/retry', [C08_DeliveryController::class, 'retryOutbox'])->whereNumber('outboxId')->name('integrations.retry');

    Route::get('/{id}', [C08_DeliveryController::class, 'show'])->whereNumber('id')->name('show');
    Route::post('/{id}/assign', [C08_DeliveryController::class, 'assign'])->whereNumber('id')->name('assign');
    Route::post('/{id}/status', [C08_DeliveryController::class, 'updateStatus'])->whereNumber('id')->name('status');
    Route::post('/{id}/fail', [C08_DeliveryController::class, 'markFailed'])->whereNumber('id')->name('fail');
    Route::post('/{id}/return', [C08_DeliveryController::class, 'returnOrder'])->whereNumber('id')->name('return');
    Route::post('/{id}/complete-refund', [C08_DeliveryController::class, 'completePendingRefund'])->whereNumber('id')->name('complete-refund');
    Route::post('/{id}/reconcile', [C08_DeliveryController::class, 'reconcile'])->whereNumber('id')->name('reconcile');
    Route::post('/{id}/shipment', [C08_DeliveryController::class, 'createShipment'])->whereNumber('id')->name('shipment');
    Route::post('/{id}/provider-sync', [C08_DeliveryController::class, 'syncProviderStatus'])->whereNumber('id')->name('provider-sync');
});
