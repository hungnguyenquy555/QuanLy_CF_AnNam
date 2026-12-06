<?php

// Đề xuất route cho module D03 — Quản lý size, topping và tùy chọn (D03.01..D03.18).
// Được nạp tự động bởi app/routes/domain_d.php trong nhóm middleware ['web', 'auth:web', EnsureOwnerTwoFactor::class].

use App\Domains\Management\Controllers\D03_ModifierController;
use Illuminate\Support\Facades\Route;

Route::prefix('mgmt/d03')->name('d03.')->group(function () {
    Route::get('/', [D03_ModifierController::class, 'index'])->name('index');

    // D03.01..D03.03: Kích thước sản phẩm (Size) & mô hình giá
    Route::post('/products/{productId}/sizes', [D03_ModifierController::class, 'storeSize'])->whereNumber('productId')->name('sizes.store');
    Route::post('/sizes/{sizeId}', [D03_ModifierController::class, 'updateSize'])->whereNumber('sizeId')->name('sizes.update');
    Route::post('/products/{productId}/sizes/pricing', [D03_ModifierController::class, 'applySizePricing'])->whereNumber('productId')->name('sizes.pricing');

    // D03.04..D03.09, D03.18: Nhóm topping, topping, gán sản phẩm, định lượng & đồng bộ tồn kho
    Route::post('/topping-groups', [D03_ModifierController::class, 'storeToppingGroup'])->name('topping-groups.store');
    Route::post('/topping-groups/{groupId}', [D03_ModifierController::class, 'updateToppingGroup'])->whereNumber('groupId')->name('topping-groups.update');
    Route::post('/toppings', [D03_ModifierController::class, 'storeTopping'])->name('toppings.store');
    Route::post('/toppings/assign', [D03_ModifierController::class, 'assignToppings'])->name('toppings.assign');
    Route::post('/toppings/sync-stock', [D03_ModifierController::class, 'syncToppingsByStock'])->name('toppings.sync-stock');
    Route::post('/toppings/{toppingId}', [D03_ModifierController::class, 'updateTopping'])->whereNumber('toppingId')->name('toppings.update');
    Route::post('/toppings/{toppingId}/availability', [D03_ModifierController::class, 'toggleToppingAvailability'])->whereNumber('toppingId')->name('toppings.availability');
    Route::post('/toppings/{toppingId}/recipe', [D03_ModifierController::class, 'saveToppingRecipe'])->whereNumber('toppingId')->name('toppings.recipe');

    // D03.10..D03.17: Nhóm tùy chọn (Đường, Đá, Nhiệt độ, tùy chỉnh), mặc định, phụ thu & liên kết nguyên liệu
    Route::post('/option-groups', [D03_ModifierController::class, 'storeOptionGroup'])->name('option-groups.store');
    Route::post('/option-groups/assign', [D03_ModifierController::class, 'assignOptionGroups'])->name('option-groups.assign');
    Route::post('/option-groups/{groupId}', [D03_ModifierController::class, 'updateOptionGroup'])->whereNumber('groupId')->name('option-groups.update');
    Route::post('/option-groups/{groupId}/defaults', [D03_ModifierController::class, 'setOptionDefaults'])->whereNumber('groupId')->name('option-groups.defaults');
    Route::post('/option-groups/{groupId}/values', [D03_ModifierController::class, 'storeOptionValue'])->whereNumber('groupId')->name('option-groups.values.store');
    Route::post('/option-values/{valueId}', [D03_ModifierController::class, 'updateOptionValue'])->whereNumber('valueId')->name('option-values.update');

    // Kiểm thử xác thực & tính phụ thu phía server
    Route::post('/validate-selection', [D03_ModifierController::class, 'validateSelection'])->name('validate');
});
