<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C02_Ingredient\IngredientCategoryService;
use App\Domains\Operations\Services\C02_Ingredient\IngredientService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Module C02 — Ingredient Master, Categories, Units, Opening Stock, Moving-Average Cost, Lots & Search.
 */
class C02_IngredientController extends DomainController
{
    public function __construct(
        private readonly IngredientService $ingredients,
        private readonly IngredientCategoryService $categories,
    ) {}

    /**
     * C02.01, C02.05, C02.10, C02.11, C02.14, C02.20: List, search & filter ingredients and categories.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->authorizeView();

        $filters = $request->only([
            'q', 'category', 'warehouse_id', 'status', 'stock_state', 'expiry', 'type',
        ]);
        $data = $this->ingredients->listAndFilter($filters);
        $canViewCost = $this->canViewCost();

        if (! $canViewCost) {
            $data['ingredients'] = $data['ingredients']->map(fn (object $ing): object => $this->redactIngredient($ing));
            $data['summary']['total_value_vnd'] = null;
        }

        if ($request->expectsJson()) {
            return response()->json([
                'summary' => $data['summary'],
                'categories' => $data['categories']->values(),
                'warehouses' => $data['warehouses']->values(),
                'ingredients' => $data['ingredients']->values(),
            ]);
        }

        return view('ops.c02.index', $data + ['filters' => $filters, 'canViewCost' => $canViewCost]);
    }

    /**
     * C02.01: List ingredient categories (JSON).
     */
    public function categories(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeView();

        if ($request->expectsJson()) {
            return response()->json(['categories' => $this->categories->listAll()->values()]);
        }

        return redirect()->route('c02.index', ['#danh-muc']);
    }

    /**
     * C02.01: Create a new ingredient category.
     */
    public function storeCategory(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);

        $created = $this->categories->create($data);

        if ($request->expectsJson()) {
            return response()->json(['category' => $created, 'message' => 'Đã tạo danh mục nguyên liệu.'], 201);
        }

        return back()->with('success', 'Đã tạo danh mục nguyên liệu "'.$created['name'].'".');
    }

    /**
     * C02.01: Update an ingredient category.
     */
    public function updateCategory(Request $request, string $code): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);

        $updated = $this->categories->update($code, $data);

        if ($request->expectsJson()) {
            return response()->json(['category' => $updated, 'message' => 'Đã cập nhật danh mục nguyên liệu.']);
        }

        return back()->with('success', 'Đã cập nhật danh mục nguyên liệu "'.$updated['name'].'".');
    }

    /**
     * C02.01: Delete an unused ingredient category.
     */
    public function destroyCategory(Request $request, string $code): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $this->categories->delete($code);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa danh mục nguyên liệu.']);
        }

        return back()->with('success', 'Đã xóa danh mục nguyên liệu.');
    }

    /**
     * C02.02, C02.05..C02.08, C02.10..C02.11, C02.14, C02.16..C02.19: Create ingredient.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:60'],
            'unit' => ['required', 'string', 'max:20'],
            'purchase_unit' => ['nullable', 'string', 'max:20', 'required_with:purchase_factor'],
            'purchase_factor' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3', 'required_with:purchase_unit'],
            'low_stock' => ['nullable', 'numeric', 'min:0', 'max:100000', 'decimal:0,3'],
            'max_stock' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,3'],
            'storage_location' => ['nullable', 'string', 'max:80'],
            'storage_condition' => ['nullable', 'string', 'max:160'],
            'shelf_life_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'is_packaging' => ['nullable', 'boolean'],
            'is_semi_finished' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $data['is_packaging'] = $request->boolean('is_packaging');
        $data['is_semi_finished'] = $request->boolean('is_semi_finished');
        $data['active'] = $request->has('active') ? $request->boolean('active') : true;

        $created = $this->ingredients->create($data, $request->file('image'));

        if ($request->expectsJson()) {
            return response()->json(['ingredient' => $this->costSafeIngredient($created), 'message' => 'Đã thêm nguyên liệu.'], 201);
        }

        return redirect()->route('c02.ingredients.show', $created->id)
            ->with('success', 'Đã thêm nguyên liệu "'.$created->name.'" (mã '.$created->code.').');
    }

    /**
     * C02.03, C02.12..C02.19: Ingredient detail with lots, warehouse stocks, purchase price history, dependent recipes.
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->authorizeView();

        $detail = $this->ingredients->findDetail($id);
        $canViewCost = $this->canViewCost();

        if (! $canViewCost) {
            $detail = $this->redactDetail($detail);
        }

        if ($request->expectsJson()) {
            return response()->json($detail);
        }

        return view('ops.c02.show', $detail + ['canViewCost' => $canViewCost]);
    }

    /**
     * C02.03, C02.05..C02.08, C02.10..C02.11, C02.14, C02.16..C02.19: Update ingredient attributes.
     */
    public function update(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:60'],
            'unit' => ['required', 'string', 'max:20'],
            'purchase_unit' => ['nullable', 'string', 'max:20', 'required_with:purchase_factor'],
            'purchase_factor' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3', 'required_with:purchase_unit'],
            'low_stock' => ['nullable', 'numeric', 'min:0', 'max:100000', 'decimal:0,3'],
            'max_stock' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,3'],
            'storage_location' => ['nullable', 'string', 'max:80'],
            'storage_condition' => ['nullable', 'string', 'max:160'],
            'shelf_life_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'is_packaging' => ['nullable', 'boolean'],
            'is_semi_finished' => ['nullable', 'boolean'],
            'remove_image' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $data['is_packaging'] = $request->boolean('is_packaging');
        $data['is_semi_finished'] = $request->boolean('is_semi_finished');

        $updated = $this->ingredients->update(
            $id,
            $data,
            $request->file('image'),
            $request->boolean('remove_image')
        );

        if ($request->expectsJson()) {
            return response()->json(['ingredient' => $this->costSafeIngredient($updated), 'message' => 'Đã cập nhật nguyên liệu.']);
        }

        return back()->with('success', 'Đã cập nhật nguyên liệu "'.$updated->name.'".');
    }

    /**
     * C02.06: Upload, replace, or remove ingredient identification image.
     */
    public function uploadImage(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $request->validate([
            'remove_image' => ['nullable', 'boolean'],
            'image' => ['required_unless:remove_image,1,true', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $updated = $this->ingredients->updateImage($id, $request->file('image'), $request->boolean('remove_image'));

        if ($request->expectsJson()) {
            return response()->json(['ingredient' => $this->costSafeIngredient($updated), 'message' => 'Đã cập nhật hình ảnh nguyên liệu.']);
        }

        return back()->with('success', 'Đã cập nhật hình ảnh nguyên liệu.');
    }

    /**
     * C02.04: Deactivate (preserving history & warning dependent recipes) or reactivate an ingredient.
     */
    public function toggleActive(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'active' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $targetActive = $request->has('active') ? $request->boolean('active') : null;
        $result = $this->ingredients->toggleActive($id, $targetActive, $data['reason'] ?? null);
        $result['ingredient'] = $this->costSafeIngredient($result['ingredient']);

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        $redirect = back()->with('success', $result['message']);
        if ($result['warning'] !== null) {
            $redirect->with('warning', $result['warning']);
        }

        return $redirect;
    }

    /**
     * C02.09: Set opening stock once per period with IdempotencyService + DB::transaction.
     */
    public function openingStock(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'min:0', 'max:1000000', 'decimal:0,3'],
            'total_cost' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'lot_code' => ['nullable', 'string', 'max:80'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:150'],
        ]);

        $result = $this->costSafeStockResult(
            $this->ingredients->setOpeningStock($id, $data, $this->resolveIdempotencyKey($request))
        );

        if ($request->expectsJson()) {
            return response()->json($result, 200);
        }

        return back()->with('success', $result['message']);
    }

    /**
     * C02.08, C02.11..C02.15: Record purchase with unit conversion, max-stock check, lot & moving-average cost.
     */
    public function purchase(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'unit_choice' => ['required', 'in:base,purchase'],
            'total_cost' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'lot_code' => ['nullable', 'string', 'max:80'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'auto_expiry' => ['nullable', 'boolean'],
            'allow_over_max' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:150'],
        ]);

        $data['auto_expiry'] = $request->boolean('auto_expiry');
        $data['allow_over_max'] = $request->boolean('allow_over_max');

        $result = $this->costSafeStockResult(
            $this->ingredients->recordPurchase($id, $data, $this->resolveIdempotencyKey($request))
        );

        if ($request->expectsJson()) {
            return response()->json($result, 200);
        }

        return back()->with('success', $result['message']);
    }

    /**
     * C02.10, C02.11: Set per-warehouse min/max alert thresholds.
     */
    public function updateWarehouseThresholds(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'low_stock' => ['required', 'numeric', 'min:0', 'max:100000', 'decimal:0,3'],
            'max_stock' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,3'],
        ]);

        $saved = $this->ingredients->saveWarehouseThresholds(
            $id,
            (int) $data['warehouse_id'],
            (string) $data['low_stock'],
            isset($data['max_stock']) ? (string) $data['max_stock'] : null
        );

        if ($request->expectsJson()) {
            return response()->json(['thresholds' => $saved, 'message' => 'Đã cập nhật ngưỡng tồn kho theo kho.']);
        }

        return back()->with('success', 'Đã cập nhật ngưỡng tồn kho theo kho.');
    }

    /**
     * C02.19: Save semi-finished ingredient component formula.
     */
    public function saveSemiFinishedRecipe(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'yield_quantity' => ['required', 'numeric', 'gt:0', 'max:100000', 'decimal:0,3'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'components' => ['required', 'array', 'min:1', 'max:30'],
            'components.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'components.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000', 'decimal:0,3'],
        ]);

        $saved = $this->ingredients->saveSemiFinishedRecipe(
            $id,
            (string) $data['yield_quantity'],
            $data['components'],
            $data['instructions'] ?? null
        );

        if ($request->expectsJson()) {
            return response()->json(['semi_finished_recipe' => $saved, 'message' => 'Đã lưu công thức bán thành phẩm.']);
        }

        return back()->with('success', 'Đã lưu công thức bán thành phẩm.');
    }

    private function authorizeView(): void
    {
        $this->requireRoles(['owner', 'manager', 'warehouse', 'accountant']);
        abort_unless(
            RbacService::allowed('inventory.view') || RbacService::allowed('inventory.cost_view'),
            403,
            'Tài khoản không có quyền xem danh mục nguyên vật liệu.'
        );
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeManage(): void
    {
        $this->requireRoles(['owner', 'manager', 'warehouse']);
        $this->requirePermission('inventory.manage');
        $this->requireBranch($this->defaultBranchId());
    }

    /**
     * Cost figures (avg cost, unit cost, stock value) are only visible with inventory.cost_view.
     */
    private function canViewCost(): bool
    {
        return RbacService::allowed('inventory.cost_view');
    }

    private function costSafeIngredient(object $ingredient): object
    {
        return $this->canViewCost() ? $ingredient : $this->redactIngredient($ingredient);
    }

    private function redactIngredient(object $ingredient): object
    {
        $copy = clone $ingredient;
        unset($copy->avg_cost, $copy->stock_value_vnd);

        return $copy;
    }

    private function redactMovement(object $movement): object
    {
        $copy = clone $movement;
        unset($copy->unit_cost);
        if (isset($copy->reason)) {
            $copy->reason = $this->stripMoneyText((string) $copy->reason);
        }

        return $copy;
    }

    /**
     * Remove "· 500.000 ₫" style money fragments that stock movement reasons embed.
     */
    private function stripMoneyText(string $text): string
    {
        return trim((string) preg_replace('/\s*·?\s*[\d.,]+\s*₫(\/\S+)?/u', '', $text));
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function redactDetail(array $detail): array
    {
        $detail['ingredient'] = $this->redactIngredient($detail['ingredient']);
        $detail['movements'] = $detail['movements']->map(fn (object $m): object => $this->redactMovement($m));
        $detail['purchaseHistory'] = $detail['purchaseHistory']->map(fn (object $m): object => $this->redactMovement($m))->values();
        $detail['activeIngredientsForSemi'] = $detail['activeIngredientsForSemi']->map(fn (object $i): object => $this->redactIngredient($i));

        if (is_array($detail['semiFinishedRecipe'])) {
            unset($detail['semiFinishedRecipe']['batch_cost_vnd']);
            $detail['semiFinishedRecipe']['components'] = array_map(function (array $component): array {
                unset($component['line_cost_vnd']);

                return $component;
            }, $detail['semiFinishedRecipe']['components']);
        }

        return $detail;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function costSafeStockResult(array $result): array
    {
        if ($this->canViewCost()) {
            return $result;
        }

        unset($result['avg_cost']);
        if (isset($result['message'])) {
            $result['message'] = trim((string) preg_replace('/\s*Giá vốn bình quân mới:.*$/u', '', (string) $result['message']));
        }

        return $result;
    }

    private function resolveIdempotencyKey(Request $request): string
    {
        return trim((string) (
            $request->input('idempotency_key')
            ?? $request->input('request_key')
            ?? $request->header('Idempotency-Key')
            ?? ''
        ));
    }
}
