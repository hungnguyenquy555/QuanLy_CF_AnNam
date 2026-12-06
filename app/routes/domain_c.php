<?php

// Phân hệ C — Quản lý vận hành KDS & Kho (C01..C08).
// Route đã được chief ghép trực tiếp từ docs/routes-proposals/ (2026-12-06). Sửa route của phân hệ này tại đây; file đề xuất chỉ còn là lưu trữ.

use App\Domains\Operations\Controllers\C01_KdsController;
use App\Domains\Operations\Controllers\C02_IngredientController;
use App\Domains\Operations\Controllers\C03_BomController;
use App\Domains\Operations\Controllers\C04_InventoryController;
use App\Domains\Operations\Controllers\C05_SupplierController;
use App\Domains\Operations\Controllers\C06_PurchaseController;
use App\Domains\Operations\Controllers\C07_BookingOpsController;
use App\Domains\Operations\Controllers\C08_DeliveryController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->group(function (): void {
    // ---- C01 (ghép từ docs/routes-proposals/C01.php) ----
    // Đề xuất route cho module C01 — Pha chế KDS (nạp trong domain_c.php với auth:web + EnsureOwnerTwoFactor).
    Route::prefix('ops/c01')->name('c01.')->group(function () {
        Route::get('/', [C01_KdsController::class, 'index'])->name('index');
        Route::get('/sync', [C01_KdsController::class, 'sync'])->name('sync');
        Route::get('/history', [C01_KdsController::class, 'history'])->name('history');
        Route::get('/stats', [C01_KdsController::class, 'stats'])->name('stats');
        Route::get('/stations', [C01_KdsController::class, 'stations'])->name('stations');
        Route::post('/stations', [C01_KdsController::class, 'saveStation'])->name('stations.save');
        Route::post('/items/{itemId}/start', [C01_KdsController::class, 'start'])->whereNumber('itemId')->name('items.start');
        Route::post('/items/{itemId}/ready', [C01_KdsController::class, 'complete'])->whereNumber('itemId')->name('items.ready');
        Route::post('/items/{itemId}/serve', [C01_KdsController::class, 'serve'])->whereNumber('itemId')->name('items.serve');
        Route::post('/items/{itemId}/remake', [C01_KdsController::class, 'remake'])->whereNumber('itemId')->name('items.remake');
        Route::post('/items/{itemId}/issue', [C01_KdsController::class, 'issue'])->whereNumber('itemId')->name('items.issue');
        Route::post('/items/{itemId}/resolve', [C01_KdsController::class, 'resolve'])->whereNumber('itemId')->name('items.resolve');
        Route::post('/items/{itemId}/priority', [C01_KdsController::class, 'priority'])->whereNumber('itemId')->name('items.priority');
        Route::post('/batches/{batchId}/start', [C01_KdsController::class, 'startBatch'])->whereNumber('batchId')->name('batches.start');
        Route::post('/batches/{batchId}/ready', [C01_KdsController::class, 'completeBatch'])->whereNumber('batchId')->name('batches.ready');
        Route::post('/changes/{historyId}/ack', [C01_KdsController::class, 'acknowledge'])->whereNumber('historyId')->name('changes.ack');
    });

    // ---- C02 (ghép từ docs/routes-proposals/C02.php) ----
    // Module C02 — Quản lý nguyên vật liệu (prefix /ops/c02, name c02.*)
    Route::prefix('ops/c02')->name('c02.')->group(function (): void {
        Route::get('/', [C02_IngredientController::class, 'index'])->name('index');

        Route::get('/categories', [C02_IngredientController::class, 'categories'])->name('categories.index');
        Route::post('/categories', [C02_IngredientController::class, 'storeCategory'])->name('categories.store');
        Route::put('/categories/{code}', [C02_IngredientController::class, 'updateCategory'])
            ->where('code', '[A-Za-z0-9_-]+')
            ->name('categories.update');
        Route::delete('/categories/{code}', [C02_IngredientController::class, 'destroyCategory'])
            ->where('code', '[A-Za-z0-9_-]+')
            ->name('categories.destroy');

        Route::post('/ingredients', [C02_IngredientController::class, 'store'])->name('ingredients.store');
        Route::get('/ingredients/{id}', [C02_IngredientController::class, 'show'])
            ->whereNumber('id')
            ->name('ingredients.show');
        Route::put('/ingredients/{id}', [C02_IngredientController::class, 'update'])
            ->whereNumber('id')
            ->name('ingredients.update');
        Route::post('/ingredients/{id}/image', [C02_IngredientController::class, 'uploadImage'])
            ->whereNumber('id')
            ->name('ingredients.image');
        Route::post('/ingredients/{id}/toggle-active', [C02_IngredientController::class, 'toggleActive'])
            ->whereNumber('id')
            ->name('ingredients.toggle');
        Route::post('/ingredients/{id}/opening-stock', [C02_IngredientController::class, 'openingStock'])
            ->whereNumber('id')
            ->name('ingredients.opening');
        Route::post('/ingredients/{id}/purchase', [C02_IngredientController::class, 'purchase'])
            ->whereNumber('id')
            ->name('ingredients.purchase');
        Route::post('/ingredients/{id}/thresholds', [C02_IngredientController::class, 'updateWarehouseThresholds'])
            ->whereNumber('id')
            ->name('ingredients.thresholds');
        Route::post('/ingredients/{id}/semi-finished-recipe', [C02_IngredientController::class, 'saveSemiFinishedRecipe'])
            ->whereNumber('id')
            ->name('ingredients.semi_finished');
    });

    // ---- C03 (ghép từ docs/routes-proposals/C03.php) ----
    // Module C03 — Công thức pha chế BOM (prefix /ops/c03, name c03.*)
    Route::prefix('ops/c03')->name('c03.')->group(function (): void {
        Route::get('/', [C03_BomController::class, 'index'])->name('index');
        Route::post('/costs/recalculate', [C03_BomController::class, 'recalculate'])->name('costs.recalculate');

        Route::get('/products/{productId}', [C03_BomController::class, 'show'])->whereNumber('productId')->name('products.show');
        Route::post('/products/{productId}/drafts', [C03_BomController::class, 'storeDraft'])->whereNumber('productId')->name('products.drafts.store');
        Route::post('/products/{productId}/copy', [C03_BomController::class, 'copy'])->whereNumber('productId')->name('products.copy');
        Route::get('/products/{productId}/estimate', [C03_BomController::class, 'estimate'])->whereNumber('productId')->name('products.estimate');
        Route::get('/products/{productId}/instructions', [C03_BomController::class, 'instructions'])->whereNumber('productId')->name('instructions');

        Route::put('/versions/{versionId}', [C03_BomController::class, 'updateDraft'])->whereNumber('versionId')->name('versions.update');
        Route::post('/versions/{versionId}/discard', [C03_BomController::class, 'discardDraft'])->whereNumber('versionId')->name('versions.discard');
        Route::post('/versions/{versionId}/activate', [C03_BomController::class, 'activate'])->whereNumber('versionId')->name('versions.activate');
        Route::post('/versions/{versionId}/media', [C03_BomController::class, 'attachMedia'])->whereNumber('versionId')->name('versions.media');
        Route::get('/versions/{versionId}/media/{index}', [C03_BomController::class, 'media'])->whereNumber('versionId')->whereNumber('index')->name('versions.media.show');

        Route::post('/toppings/{toppingId}', [C03_BomController::class, 'saveTopping'])->whereNumber('toppingId')->name('toppings.save');
        Route::post('/options/{optionValueId}', [C03_BomController::class, 'saveOption'])->whereNumber('optionValueId')->name('options.save');
        Route::post('/semi-finished/{ingredientId}', [C03_BomController::class, 'saveSemiFinished'])->whereNumber('ingredientId')->name('semi.save');
    });

    // ---- C04 (ghép từ docs/routes-proposals/C04.php) ----
    // Module C04 — Quản lý kho (prefix /ops/c04, name c04.*)
    Route::prefix('ops/c04')->name('c04.')->group(function (): void {
        Route::get('/', [C04_InventoryController::class, 'index'])->name('index');

        Route::get('/warehouses', [C04_InventoryController::class, 'warehouseIndex'])->name('warehouses.index');
        Route::post('/warehouses', [C04_InventoryController::class, 'warehouseStore'])->name('warehouses.store');
        Route::put('/warehouses/{id}', [C04_InventoryController::class, 'warehouseUpdate'])->whereNumber('id')->name('warehouses.update');
        Route::post('/warehouses/{id}/toggle', [C04_InventoryController::class, 'warehouseToggle'])->whereNumber('id')->name('warehouses.toggle');

        Route::get('/documents', [C04_InventoryController::class, 'documentIndex'])->name('documents.index');
        Route::post('/documents', [C04_InventoryController::class, 'documentStore'])->name('documents.store');
        Route::get('/documents/{id}', [C04_InventoryController::class, 'documentShow'])->whereNumber('id')->name('documents.show');
        Route::post('/documents/{id}/post', [C04_InventoryController::class, 'documentPost'])->whereNumber('id')->name('documents.post');
        Route::post('/documents/{id}/cancel', [C04_InventoryController::class, 'documentCancel'])->whereNumber('id')->name('documents.cancel');
        Route::post('/documents/{id}/reverse', [C04_InventoryController::class, 'documentReverse'])->whereNumber('id')->name('documents.reverse');
        Route::post('/lots/{lotId}/dispose', [C04_InventoryController::class, 'lotDispose'])->whereNumber('lotId')->name('lots.dispose');

        Route::get('/stocktakes', [C04_InventoryController::class, 'stocktakeIndex'])->name('stocktakes.index');
        Route::post('/stocktakes', [C04_InventoryController::class, 'stocktakeStore'])->name('stocktakes.store');
        Route::post('/adjustments', [C04_InventoryController::class, 'adjustmentStore'])->name('adjustments.store');
        Route::post('/stocktake-schedules', [C04_InventoryController::class, 'scheduleStore'])->name('schedules.store');
        Route::post('/stocktake-schedules/{id}/deactivate', [C04_InventoryController::class, 'scheduleDeactivate'])->whereNumber('id')->name('schedules.deactivate');
        Route::get('/stocktakes/{id}', [C04_InventoryController::class, 'stocktakeShow'])->whereNumber('id')->name('stocktakes.show');
        Route::post('/stocktakes/{id}/counts', [C04_InventoryController::class, 'stocktakeCount'])->whereNumber('id')->name('stocktakes.count');
        Route::post('/stocktakes/{id}/submit', [C04_InventoryController::class, 'stocktakeSubmit'])->whereNumber('id')->name('stocktakes.submit');
        Route::post('/stocktakes/{id}/approve', [C04_InventoryController::class, 'stocktakeApprove'])->whereNumber('id')->name('stocktakes.approve');
        Route::post('/stocktakes/{id}/reject', [C04_InventoryController::class, 'stocktakeReject'])->whereNumber('id')->name('stocktakes.reject');

        Route::get('/movements', [C04_InventoryController::class, 'movements'])->name('movements');
        Route::get('/reports', [C04_InventoryController::class, 'reports'])->name('reports');
        Route::post('/production', [C04_InventoryController::class, 'produce'])->name('production.store');
        Route::post('/settings/expiry', [C04_InventoryController::class, 'expirySettings'])->name('settings.expiry');
        Route::get('/export/{type}', [C04_InventoryController::class, 'export'])->where('type', 'balances|lots|movements')->name('export');
    });

    // ---- C05 (ghép từ docs/routes-proposals/C05.php) ----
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

    // ---- C06 (ghép từ docs/routes-proposals/C06.php) ----
    // Đề xuất route cho module C06 — Quản lý mua hàng và nhập hàng (C06.01..C06.16).
    // Được app/routes/domain_c.php nạp sẵn trong nhóm ['web', 'auth:web', EnsureOwnerTwoFactor::class].
    Route::prefix('ops/c06')->name('c06.')->group(function () {
        Route::get('/', [C06_PurchaseController::class, 'index'])->name('index');
        Route::get('/export', [C06_PurchaseController::class, 'export'])->name('export');

        Route::get('/requests', [C06_PurchaseController::class, 'requestsIndex'])->name('requests.index');
        Route::post('/requests', [C06_PurchaseController::class, 'requestsStore'])->name('requests.store');
        Route::post('/requests/{id}/approve', [C06_PurchaseController::class, 'requestsApprove'])->whereNumber('id')->name('requests.approve');
        Route::post('/requests/{id}/reject', [C06_PurchaseController::class, 'requestsReject'])->whereNumber('id')->name('requests.reject');
        Route::get('/suggestions', [C06_PurchaseController::class, 'suggestions'])->name('suggestions');

        Route::post('/orders', [C06_PurchaseController::class, 'ordersStore'])->name('orders.store');
        Route::get('/orders/{id}', [C06_PurchaseController::class, 'ordersShow'])->whereNumber('id')->name('orders.show');
        Route::post('/orders/{id}/approve', [C06_PurchaseController::class, 'ordersApprove'])->whereNumber('id')->name('orders.approve');
        Route::post('/orders/{id}/cancel', [C06_PurchaseController::class, 'ordersCancel'])->whereNumber('id')->name('orders.cancel');

        Route::post('/orders/{id}/receipts', [C06_PurchaseController::class, 'receiptsStore'])->whereNumber('id')->name('receipts.store');
        Route::post('/receipts/{id}/post', [C06_PurchaseController::class, 'receiptsPost'])->whereNumber('id')->name('receipts.post');

        Route::get('/returns', [C06_PurchaseController::class, 'returnsIndex'])->name('returns.index');
        Route::post('/returns', [C06_PurchaseController::class, 'returnsStore'])->name('returns.store');

        Route::get('/debts', [C06_PurchaseController::class, 'debtsIndex'])->name('debts.index');
        Route::post('/payments', [C06_PurchaseController::class, 'paymentsStore'])->name('payments.store');
    });

    // ---- C07 (ghép từ docs/routes-proposals/C07.php) ----
    // Đề xuất route cho module C07 — Quản lý đặt bàn và tiếp nhận khách (nạp trong domain_c.php với auth:web + EnsureOwnerTwoFactor).
    Route::prefix('ops/c07')->name('c07.')->group(function () {
        Route::get('/', [C07_BookingOpsController::class, 'index'])->name('index');
        Route::get('/capacity', [C07_BookingOpsController::class, 'capacity'])->name('capacity');
        Route::get('/stats', [C07_BookingOpsController::class, 'stats'])->name('stats');
        Route::get('/bookings/{id}', [C07_BookingOpsController::class, 'show'])->whereNumber('id')->name('show');
        Route::post('/bookings', [C07_BookingOpsController::class, 'store'])->name('store');
        Route::post('/bookings/{id}/confirm', [C07_BookingOpsController::class, 'confirm'])->whereNumber('id')->name('confirm');
        Route::post('/bookings/{id}/reject', [C07_BookingOpsController::class, 'reject'])->whereNumber('id')->name('reject');
        Route::post('/bookings/{id}/tables', [C07_BookingOpsController::class, 'assignTables'])->whereNumber('id')->name('tables');
        Route::post('/bookings/{id}/reschedule', [C07_BookingOpsController::class, 'reschedule'])->whereNumber('id')->name('reschedule');
        Route::post('/bookings/{id}/cancel', [C07_BookingOpsController::class, 'cancel'])->whereNumber('id')->name('cancel');
        Route::post('/bookings/{id}/force-cancel', [C07_BookingOpsController::class, 'forceCancel'])->whereNumber('id')->name('force-cancel');
        Route::post('/bookings/{id}/check-in', [C07_BookingOpsController::class, 'checkIn'])->whereNumber('id')->name('check-in');
        Route::post('/bookings/{id}/no-show', [C07_BookingOpsController::class, 'noShow'])->whereNumber('id')->name('no-show');
        Route::post('/bookings/{id}/deposit', [C07_BookingOpsController::class, 'collectDeposit'])->whereNumber('id')->name('deposit.collect');
        Route::post('/bookings/{id}/deposit/refund', [C07_BookingOpsController::class, 'refundDeposit'])->whereNumber('id')->name('deposit.refund');
        Route::post('/waiting', [C07_BookingOpsController::class, 'waitingStore'])->name('waiting.store');
        Route::post('/waiting/{id}', [C07_BookingOpsController::class, 'waitingUpdate'])->whereNumber('id')->name('waiting.update');
    });

    // ---- C08 (ghép từ docs/routes-proposals/C08.php) ----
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
});
