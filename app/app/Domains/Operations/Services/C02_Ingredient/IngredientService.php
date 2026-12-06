<?php

namespace App\Domains\Operations\Services\C02_Ingredient;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Core Ingredient Master, Unit Conversion, Opening Stock, Moving-Average Cost, Lot & Expiry Service (C02.02..C02.20).
 */
final class IngredientService
{
    public const WAREHOUSE_THRESHOLDS_KEY = 'c02.warehouse_thresholds';

    public const SEMI_FINISHED_RECIPES_KEY = 'c02.semi_finished_recipes';

    public function __construct(
        private readonly IngredientCategoryService $categories,
    ) {}

    /**
     * Resolve the default active warehouse (creating MAIN warehouse only if none exists yet).
     */
    public function defaultWarehouse(): object
    {
        $warehouse = DB::table('warehouses')->where('is_default', true)->where('active', true)->first()
            ?? DB::table('warehouses')->where('active', true)->orderBy('id')->first();

        if ($warehouse) {
            return $warehouse;
        }

        $id = DB::table('warehouses')->insertGetId([
            'code' => 'MAIN',
            'name' => 'Kho chính',
            'branch_id' => RbacService::defaultBranchId(),
            'is_default' => true,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('warehouses')->find($id);
    }

    /**
     * Search and filter ingredients with per-warehouse stocks, thresholds, lot expiry status and summary KPIs (C02.05, C02.10..C02.20).
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   ingredients: Collection<int, object>,
     *   summary: array<string, int>,
     *   warehouses: Collection<int, object>,
     *   categories: Collection<int, array<string, mixed>>,
     *   semi_finished_recipes: array<string, mixed>
     * }
     */
    public function listAndFilter(array $filters = []): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $category = trim((string) ($filters['category'] ?? ''));
        $warehouseId = isset($filters['warehouse_id']) && $filters['warehouse_id'] !== '' ? (int) $filters['warehouse_id'] : null;
        $status = (string) ($filters['status'] ?? 'all');
        $stockState = (string) ($filters['stock_state'] ?? '');
        $expiry = (string) ($filters['expiry'] ?? '');
        $type = (string) ($filters['type'] ?? '');

        $warehouses = DB::table('warehouses')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $warehouseThresholds = $this->readJsonSetting(self::WAREHOUSE_THRESHOLDS_KEY);
        $semiFinishedRecipes = $this->readJsonSetting(self::SEMI_FINISHED_RECIPES_KEY);

        $rows = DB::table('ingredients')
            ->when($q !== '', function ($query) use ($q): void {
                $like = '%'.$q.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->where('code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('storage_location', 'like', $like);
                });
            })
            ->when($category !== '', fn ($query) => $query->where('category', $category))
            ->when($status === 'active', fn ($query) => $query->where('active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('active', false))
            ->when($type === 'packaging', fn ($query) => $query->where('is_packaging', true))
            ->when($type === 'semi_finished', fn ($query) => $query->where('is_semi_finished', true))
            ->when($type === 'raw', fn ($query) => $query->where('is_packaging', false)->where('is_semi_finished', false))
            ->orderByDesc('active')
            ->orderBy('name')
            ->get();

        $ingredientIds = $rows->pluck('id')->all();
        $today = now()->toDateString();
        $soonDate = now()->addDays(7)->toDateString();

        $lotsByIngredient = $ingredientIds === []
            ? collect()
            : DB::table('stock_lots')
                ->whereIn('ingredient_id', $ingredientIds)
                ->where('quantity_milli', '>', 0)
                ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
                ->get()
                ->groupBy('ingredient_id');

        $openingExists = $ingredientIds === []
            ? []
            : DB::table('stock_movements')
                ->whereIn('ingredient_id', $ingredientIds)
                ->where('type', 'opening')
                ->distinct()
                ->pluck('ingredient_id')
                ->flip()
                ->all();

        $recipeUsageCounts = $ingredientIds === []
            ? []
            : DB::table('product_recipes')
                ->whereIn('ingredient_id', $ingredientIds)
                ->selectRaw('ingredient_id, count(*) as total')
                ->groupBy('ingredient_id')
                ->pluck('total', 'ingredient_id')
                ->all();

        $enriched = $rows->map(function (object $ing) use (
            $lotsByIngredient,
            $warehouseId,
            $warehouseThresholds,
            $today,
            $soonDate,
            $openingExists,
            $recipeUsageCounts,
            $semiFinishedRecipes
        ): object {
            $lots = $lotsByIngredient->get($ing->id, collect());
            $warehouseQtyMilli = $warehouseId !== null
                ? (int) $lots->sum('quantity_milli')
                : (int) $ing->stock_milli;

            $threshold = $warehouseId !== null
                ? $this->resolveThresholds((int) $ing->id, $warehouseId, $ing, $warehouseThresholds)
                : ['low_stock_milli' => (int) $ing->low_stock_milli, 'max_stock_milli' => $ing->max_stock_milli !== null ? (int) $ing->max_stock_milli : null];

            $availableMilli = $warehouseId !== null
                ? $warehouseQtyMilli
                : (int) $ing->stock_milli - (int) $ing->reserved_milli;

            $expiredMilli = (int) $lots->filter(fn ($lot) => $lot->expires_on !== null && $lot->expires_on < $today)->sum('quantity_milli');
            $expiringSoonMilli = (int) $lots->filter(fn ($lot) => $lot->expires_on !== null && $lot->expires_on >= $today && $lot->expires_on <= $soonDate)->sum('quantity_milli');
            $nearestExpiry = $lots->pluck('expires_on')->filter()->sort()->first();

            $qtyDecimal = IngredientUnitService::toDecimal($warehouseQtyMilli);
            $stockValueVnd = (int) bcadd(bcmul($qtyDecimal, (string) ($ing->avg_cost ?? '0'), 4), '0.5', 0);

            $ing->display_stock_milli = $warehouseQtyMilli;
            $ing->available_milli = $availableMilli;
            $ing->effective_low_milli = $threshold['low_stock_milli'];
            $ing->effective_max_milli = $threshold['max_stock_milli'];
            $ing->is_low_stock = (bool) $ing->active && $availableMilli <= $threshold['low_stock_milli'];
            $ing->is_over_max = $threshold['max_stock_milli'] !== null && $warehouseQtyMilli > $threshold['max_stock_milli'];
            $ing->is_out_of_stock = $availableMilli <= 0;
            $ing->expired_milli = $expiredMilli;
            $ing->expiring_soon_milli = $expiringSoonMilli;
            $ing->nearest_expiry = $nearestExpiry;
            $ing->lot_count = $lots->count();
            $ing->stock_value_vnd = max(0, $stockValueVnd);
            $ing->has_opening = isset($openingExists[$ing->id]);
            $ing->recipe_count = (int) ($recipeUsageCounts[$ing->id] ?? 0);
            $ing->has_semi_finished_recipe = isset($semiFinishedRecipes[(string) $ing->id]);

            return $ing;
        });

        // Apply post-computed filters (warehouse presence, threshold state, expiry state)
        $filtered = $enriched->filter(function (object $ing) use ($warehouseId, $stockState, $expiry): bool {
            if ($warehouseId !== null && $ing->lot_count === 0 && $stockState !== 'low' && $stockState !== 'out') {
                return false;
            }
            if ($stockState === 'low' && ! $ing->is_low_stock) {
                return false;
            }
            if ($stockState === 'over_max' && ! $ing->is_over_max) {
                return false;
            }
            if ($stockState === 'out' && ! $ing->is_out_of_stock) {
                return false;
            }
            if ($stockState === 'normal' && ($ing->is_low_stock || $ing->is_over_max || $ing->is_out_of_stock)) {
                return false;
            }
            if ($expiry === 'expired' && $ing->expired_milli <= 0) {
                return false;
            }
            if ($expiry === 'expiring_soon' && $ing->expiring_soon_milli <= 0) {
                return false;
            }
            if ($expiry === 'no_expiry' && ($ing->shelf_life_days !== null || $ing->nearest_expiry !== null)) {
                return false;
            }

            return true;
        })->values();

        $summary = [
            'total' => $filtered->count(),
            'active' => $filtered->where('active', true)->count(),
            'low_stock' => $filtered->where('is_low_stock', true)->count(),
            'over_max' => $filtered->where('is_over_max', true)->count(),
            'expiring_or_expired' => $filtered->filter(fn ($i) => $i->expired_milli > 0 || $i->expiring_soon_milli > 0)->count(),
            'total_value_vnd' => (int) $filtered->sum('stock_value_vnd'),
        ];

        return [
            'ingredients' => $filtered,
            'summary' => $summary,
            'warehouses' => $warehouses,
            'categories' => $this->categories->listAll(),
            'semi_finished_recipes' => $semiFinishedRecipes,
        ];
    }

    /**
     * Active ingredients list for new BOM/recipe selection (C02.04: hides deactivated ingredients).
     *
     * @return Collection<int, object>
     */
    public function activeForRecipes(): Collection
    {
        return DB::table('ingredients')
            ->where('active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * Create a new ingredient master record (C02.02, C02.05..C02.08, C02.10..C02.11, C02.14, C02.16..C02.19).
     */
    public function create(array $data, ?UploadedFile $image = null): object
    {
        $name = trim((string) $data['name']);
        $unit = trim((string) $data['unit']);
        $rawCode = isset($data['code']) ? strtoupper(trim((string) $data['code'])) : '';
        $code = $rawCode !== '' ? $rawCode : DocumentSequenceService::next('NL', period: 'global', pad: 5);

        $purchaseUnit = isset($data['purchase_unit']) && trim((string) $data['purchase_unit']) !== ''
            ? trim((string) $data['purchase_unit'])
            : null;
        $purchaseFactor = isset($data['purchase_factor']) && trim((string) $data['purchase_factor']) !== ''
            ? IngredientUnitService::normalizeDecimalString((string) $data['purchase_factor'])
            : null;

        IngredientUnitService::assertCompatibleUnits($unit, $purchaseUnit, $purchaseFactor);

        $lowMilli = IngredientUnitService::toMilli((string) ($data['low_stock'] ?? '0'));
        $maxMilli = isset($data['max_stock']) && trim((string) $data['max_stock']) !== ''
            ? IngredientUnitService::toMilli((string) $data['max_stock'])
            : null;
        abort_if($maxMilli !== null && $maxMilli < $lowMilli, 422, 'Tồn kho tối đa phải lớn hơn hoặc bằng tồn kho tối thiểu.');

        $storedImage = $image ? $this->storeImage($image) : null;

        try {
            return DB::transaction(function () use ($data, $name, $unit, $code, $purchaseUnit, $purchaseFactor, $lowMilli, $maxMilli, $storedImage): object {
                abort_if(
                    DB::table('ingredients')->whereRaw('UPPER(code) = ?', [$code])->exists(),
                    422,
                    'Mã nguyên liệu '.$code.' đã tồn tại.'
                );
                abort_if(
                    DB::table('ingredients')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists(),
                    422,
                    'Tên nguyên liệu "'.$name.'" đã tồn tại.'
                );

                $id = DB::table('ingredients')->insertGetId([
                    'code' => $code,
                    'name' => $name,
                    'category' => $this->nullableTrim($data['category'] ?? null),
                    'unit' => $unit,
                    'purchase_unit' => $purchaseUnit,
                    'purchase_factor' => $purchaseFactor !== null ? bcdiv($purchaseFactor, '1', 3) : null,
                    'stock_milli' => 0,
                    'stock_decimal' => '0.000',
                    'reserved_milli' => 0,
                    'low_stock_milli' => $lowMilli,
                    'max_stock_milli' => $maxMilli,
                    'avg_cost' => '0.0000',
                    'storage_location' => $this->nullableTrim($data['storage_location'] ?? null),
                    'storage_condition' => $this->nullableTrim($data['storage_condition'] ?? null),
                    'image_path' => $storedImage,
                    'is_packaging' => (bool) ($data['is_packaging'] ?? false),
                    'is_semi_finished' => (bool) ($data['is_semi_finished'] ?? false),
                    'shelf_life_days' => isset($data['shelf_life_days']) && $data['shelf_life_days'] !== '' ? (int) $data['shelf_life_days'] : null,
                    'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $created = DB::table('ingredients')->find($id);
                AuditService::record(
                    'ingredient.created',
                    'ingredient',
                    $id,
                    ['code' => $code, 'name' => $name, 'unit' => $unit],
                    null,
                    (array) $created,
                    branchId: RbacService::defaultBranchId()
                );

                return $created;
            }, 3);
        } catch (\Throwable $e) {
            if ($storedImage) {
                $this->forgetImage($storedImage);
            }
            throw $e;
        }
    }

    /**
     * Update ingredient master attributes without altering historical documents/movements (C02.03).
     * Blocks changing base unit once stock_movements or reservations/lots exist.
     */
    public function update(int $id, array $data, ?UploadedFile $image = null, bool $removeImage = false): object
    {
        $newImagePath = $image ? $this->storeImage($image) : null;

        try {
            return DB::transaction(function () use ($id, $data, $newImagePath, $removeImage): object {
                $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
                abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

                $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $ingredient->name;
                $unit = array_key_exists('unit', $data) ? trim((string) $data['unit']) : (string) $ingredient->unit;
                $code = array_key_exists('code', $data) && trim((string) $data['code']) !== ''
                    ? strtoupper(trim((string) $data['code']))
                    : (string) ($ingredient->code ?? '');

                if ($unit !== (string) $ingredient->unit) {
                    $hasHistory = DB::table('stock_movements')->where('ingredient_id', $id)->exists()
                        || DB::table('stock_lots')->where('ingredient_id', $id)->exists()
                        || DB::table('stock_reservations')->where('ingredient_id', $id)->exists();
                    abort_if(
                        $hasHistory,
                        409,
                        'Không thể đổi đơn vị cơ sở ('.$ingredient->unit.') khi nguyên liệu đã phát sinh giao dịch kho.'
                    );
                }

                if ($code !== '') {
                    abort_if(
                        DB::table('ingredients')->where('id', '!=', $id)->whereRaw('UPPER(code) = ?', [$code])->exists(),
                        422,
                        'Mã nguyên liệu '.$code.' đã được sử dụng.'
                    );
                }
                abort_if(
                    DB::table('ingredients')->where('id', '!=', $id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists(),
                    422,
                    'Tên nguyên liệu "'.$name.'" đã được sử dụng.'
                );

                $purchaseUnit = array_key_exists('purchase_unit', $data)
                    ? $this->nullableTrim($data['purchase_unit'])
                    : $ingredient->purchase_unit;
                $purchaseFactor = array_key_exists('purchase_factor', $data)
                    ? ($data['purchase_factor'] !== null && trim((string) $data['purchase_factor']) !== ''
                        ? IngredientUnitService::normalizeDecimalString((string) $data['purchase_factor'])
                        : null)
                    : ($ingredient->purchase_factor !== null ? (string) $ingredient->purchase_factor : null);

                IngredientUnitService::assertCompatibleUnits($unit, $purchaseUnit, $purchaseFactor);

                $lowMilli = array_key_exists('low_stock', $data)
                    ? IngredientUnitService::toMilli((string) $data['low_stock'])
                    : (int) $ingredient->low_stock_milli;
                $maxMilli = array_key_exists('max_stock', $data)
                    ? ($data['max_stock'] !== null && trim((string) $data['max_stock']) !== ''
                        ? IngredientUnitService::toMilli((string) $data['max_stock'])
                        : null)
                    : ($ingredient->max_stock_milli !== null ? (int) $ingredient->max_stock_milli : null);

                abort_if($maxMilli !== null && $maxMilli < $lowMilli, 422, 'Tồn kho tối đa phải lớn hơn hoặc bằng tồn kho tối thiểu.');

                $imagePath = $ingredient->image_path;
                if ($newImagePath !== null) {
                    $imagePath = $newImagePath;
                } elseif ($removeImage) {
                    $imagePath = null;
                }

                $updatePayload = [
                    'code' => $code !== '' ? $code : null,
                    'name' => $name,
                    'category' => array_key_exists('category', $data) ? $this->nullableTrim($data['category']) : $ingredient->category,
                    'unit' => $unit,
                    'purchase_unit' => $purchaseUnit,
                    'purchase_factor' => $purchaseFactor !== null ? bcdiv($purchaseFactor, '1', 3) : null,
                    'low_stock_milli' => $lowMilli,
                    'max_stock_milli' => $maxMilli,
                    'storage_location' => array_key_exists('storage_location', $data) ? $this->nullableTrim($data['storage_location']) : $ingredient->storage_location,
                    'storage_condition' => array_key_exists('storage_condition', $data) ? $this->nullableTrim($data['storage_condition']) : $ingredient->storage_condition,
                    'image_path' => $imagePath,
                    'is_packaging' => array_key_exists('is_packaging', $data) ? (bool) $data['is_packaging'] : (bool) $ingredient->is_packaging,
                    'is_semi_finished' => array_key_exists('is_semi_finished', $data) ? (bool) $data['is_semi_finished'] : (bool) $ingredient->is_semi_finished,
                    'shelf_life_days' => array_key_exists('shelf_life_days', $data)
                        ? ($data['shelf_life_days'] !== null && $data['shelf_life_days'] !== '' ? (int) $data['shelf_life_days'] : null)
                        : $ingredient->shelf_life_days,
                    'updated_at' => now(),
                ];

                DB::table('ingredients')->where('id', $id)->update($updatePayload);

                if ($newImagePath !== null || $removeImage) {
                    if ($ingredient->image_path && $ingredient->image_path !== $imagePath) {
                        $this->forgetImage($ingredient->image_path);
                    }
                }

                $updated = DB::table('ingredients')->find($id);
                $beforeArr = (array) $ingredient;
                $afterArr = (array) $updated;
                AuditService::record(
                    'ingredient.updated',
                    'ingredient',
                    $id,
                    ['diff' => AuditService::diff($beforeArr, $afterArr)],
                    $beforeArr,
                    $afterArr,
                    branchId: RbacService::defaultBranchId()
                );

                return $updated;
            }, 3);
        } catch (\Throwable $e) {
            if ($newImagePath) {
                $this->forgetImage($newImagePath);
            }
            throw $e;
        }
    }

    /**
     * Upload or replace/remove an ingredient's identification photo (C02.06).
     */
    public function updateImage(int $id, ?UploadedFile $image = null, bool $remove = false): object
    {
        $newPath = $image ? $this->storeImage($image) : null;

        try {
            return DB::transaction(function () use ($id, $newPath, $remove): object {
                $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
                abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

                $targetPath = $remove ? null : ($newPath ?? $ingredient->image_path);
                DB::table('ingredients')->where('id', $id)->update([
                    'image_path' => $targetPath,
                    'updated_at' => now(),
                ]);

                if ($ingredient->image_path && $ingredient->image_path !== $targetPath) {
                    $this->forgetImage($ingredient->image_path);
                }

                AuditService::record(
                    'ingredient.image_updated',
                    'ingredient',
                    $id,
                    ['from' => $ingredient->image_path, 'to' => $targetPath],
                    branchId: RbacService::defaultBranchId()
                );

                return DB::table('ingredients')->find($id);
            }, 3);
        } catch (\Throwable $e) {
            if ($newPath) {
                $this->forgetImage($newPath);
            }
            throw $e;
        }
    }

    /**
     * Deactivate or reactivate an ingredient without deleting history; warns about dependent recipes (C02.04).
     *
     * @return array{ingredient: object, dependent_recipes: list<array<string, mixed>>, warning: string|null, message: string}
     */
    public function toggleActive(int $id, ?bool $targetActive = null, ?string $reason = null): array
    {
        return DB::transaction(function () use ($id, $targetActive, $reason): array {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

            $nextState = $targetActive ?? ! (bool) $ingredient->active;
            $dependent = $this->dependentRecipes($id);

            DB::table('ingredients')->where('id', $id)->update([
                'active' => $nextState,
                'updated_at' => now(),
            ]);

            $updated = DB::table('ingredients')->find($id);
            $warning = null;
            if (! $nextState && $dependent !== []) {
                $labels = collect($dependent)->pluck('label')->unique()->take(5)->implode(', ');
                $more = count($dependent) > 5 ? ' và '.(count($dependent) - 5).' công thức khác' : '';
                $warning = 'Cảnh báo: nguyên liệu '.$ingredient->name.' đang được dùng trong '.count($dependent).' công thức ('.$labels.$more.'). Lịch sử kho và công thức cũ vẫn được giữ nguyên.';
            }

            AuditService::record(
                $nextState ? 'ingredient.reactivated' : 'ingredient.deactivated',
                'ingredient',
                $id,
                ['dependent_count' => count($dependent), 'dependent_recipes' => $dependent],
                ['active' => (bool) $ingredient->active],
                ['active' => $nextState],
                $reason,
                RbacService::defaultBranchId()
            );

            $message = $nextState
                ? 'Đã kích hoạt lại nguyên liệu '.$ingredient->name.'.'
                : 'Đã ngừng sử dụng nguyên liệu '.$ingredient->name.' (ẩn khỏi công thức mới, giữ nguyên lịch sử).';

            return [
                'ingredient' => $updated,
                'dependent_recipes' => $dependent,
                'warning' => $warning,
                'message' => $message,
            ];
        }, 3);
    }

    /**
     * Set opening stock balance once per initialization period with IdempotencyService + DB::transaction (C02.09).
     *
     * @return array<string, mixed>
     */
    public function setOpeningStock(int $id, array $data, string $idempotencyKey): array
    {
        $qtyDecimal = IngredientUnitService::normalizeDecimalString((string) $data['quantity']);
        $totalCost = (int) ($data['total_cost'] ?? 0);
        $warehouseId = isset($data['warehouse_id']) && $data['warehouse_id'] !== ''
            ? (int) $data['warehouse_id']
            : (int) $this->defaultWarehouse()->id;
        $lotCode = $this->nullableTrim($data['lot_code'] ?? null);
        $expiresOn = $this->nullableTrim($data['expires_on'] ?? null);
        $note = $this->nullableTrim($data['note'] ?? null);

        $payload = [
            'ingredient_id' => $id,
            'warehouse_id' => $warehouseId,
            'quantity' => bcdiv($qtyDecimal, '1', 3),
            'total_cost' => $totalCost,
            'lot_code' => $lotCode,
            'expires_on' => $expiresOn,
            'note' => $note,
        ];

        return IdempotencyService::run('c02.opening_stock', $idempotencyKey, $payload, function () use (
            $id, $qtyDecimal, $totalCost, $warehouseId, $lotCode, $expiresOn, $note
        ): array {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');
            abort_if(
                DB::table('stock_movements')->where('ingredient_id', $id)->where('type', 'opening')->exists(),
                409,
                'Tồn kho ban đầu của nguyên liệu '.$ingredient->name.' đã được thiết lập trước đó.'
            );

            $warehouse = DB::table('warehouses')->where('id', $warehouseId)->where('active', true)->first();
            abort_unless($warehouse, 409, 'Kho được chọn không tồn tại hoặc đang ngừng hoạt động.');

            if ($expiresOn !== null) {
                abort_if($expiresOn < now()->toDateString(), 422, 'Không thể thiết lập tồn đầu kỳ cho lô đã hết hạn.');
            }

            $qtyMilli = IngredientUnitService::toMilli($qtyDecimal);
            abort_if($qtyMilli < 0, 422, 'Số lượng tồn đầu kỳ không được âm.');
            abort_if($qtyMilli === 0 && $totalCost > 0, 422, 'Số lượng tồn đầu kỳ bằng 0 thì giá trị phải bằng 0.');

            $thresholds = $this->resolveThresholds($id, $warehouseId, $ingredient);
            $newStockMilli = (int) $ingredient->stock_milli + $qtyMilli;
            if ($thresholds['max_stock_milli'] !== null && $newStockMilli > $thresholds['max_stock_milli']) {
                abort(409, sprintf(
                    'Tồn đầu kỳ vượt ngưỡng tồn kho tối đa (%s %s).',
                    IngredientUnitService::format($thresholds['max_stock_milli']),
                    $ingredient->unit
                ));
            }

            $unitCost = '0.0000';
            $newAverage = (string) ($ingredient->avg_cost ?? '0.0000');

            if ($qtyMilli > 0) {
                $added = IngredientUnitService::toDecimal($qtyMilli);
                $unitCost = bcdiv((string) $totalCost, $added, 4);
                $currentStock = IngredientUnitService::toDecimal(max(0, (int) $ingredient->stock_milli));

                $newAverage = bccomp($currentStock, '0', 3) === 0
                    ? $unitCost
                    : bcdiv(
                        bcadd(bcmul($currentStock, (string) $ingredient->avg_cost, 8), (string) $totalCost, 8),
                        bcadd($currentStock, $added, 3),
                        4
                    );

                $resolvedLotCode = $lotCode ?: 'TON-DAU-'.($ingredient->code ?: $id);
                DB::table('stock_lots')->insert([
                    'ingredient_id' => $id,
                    'warehouse_id' => $warehouseId,
                    'stock_document_id' => null,
                    'code' => $resolvedLotCode,
                    'expires_on' => $expiresOn,
                    'quantity_milli' => $qtyMilli,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('ingredients')->where('id', $id)->update([
                'stock_milli' => $newStockMilli,
                'stock_decimal' => IngredientUnitService::toDecimal($newStockMilli),
                'avg_cost' => $newAverage,
                'updated_at' => now(),
            ]);

            $reason = 'Tồn kho ban đầu: '.IngredientUnitService::format($qtyMilli).' '.$ingredient->unit
                .' · '.number_format($totalCost, 0, ',', '.').' ₫'
                .($note ? ' · '.$note : '');

            $movementId = (int) DB::table('stock_movements')->insertGetId([
                'ingredient_id' => $id,
                'warehouse_id' => $warehouseId,
                'user_id' => Auth::guard('web')->id(),
                'type' => 'opening',
                'change_milli' => $qtyMilli,
                'unit_cost' => $unitCost,
                'reason' => mb_substr($reason, 0, 200),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'stock.opening_set',
                'ingredient',
                $id,
                [
                    'warehouse_id' => $warehouseId,
                    'quantity_milli' => $qtyMilli,
                    'total_cost' => $totalCost,
                    'unit_cost' => $unitCost,
                    'avg_cost' => $newAverage,
                    'movement_id' => $movementId,
                ],
                branchId: RbacService::defaultBranchId()
            );

            return [
                'resource_type' => 'ingredient',
                'resource_id' => $id,
                'status_code' => 200,
                'movement_id' => $movementId,
                'stock_milli' => $newStockMilli,
                'stock_decimal' => IngredientUnitService::toDecimal($newStockMilli),
                'avg_cost' => $newAverage,
                'message' => 'Đã thiết lập tồn đầu kỳ '.$ingredient->name.': '.IngredientUnitService::format($qtyMilli).' '.$ingredient->unit.'.',
            ];
        });
    }

    /**
     * Record an ingredient purchase in base or purchase unit, enforce max_stock_milli, create lot & update moving-average cost (C02.08, C02.11..C02.15).
     *
     * @return array<string, mixed>
     */
    public function recordPurchase(int $id, array $data, string $idempotencyKey): array
    {
        $qtyInput = IngredientUnitService::normalizeDecimalString((string) $data['quantity']);
        $unitChoice = (string) ($data['unit_choice'] ?? 'base');
        $totalCost = (int) $data['total_cost'];
        $warehouseId = isset($data['warehouse_id']) && $data['warehouse_id'] !== ''
            ? (int) $data['warehouse_id']
            : (int) $this->defaultWarehouse()->id;
        $lotCode = $this->nullableTrim($data['lot_code'] ?? null);
        $expiresOn = $this->nullableTrim($data['expires_on'] ?? null);
        $autoExpiry = (bool) ($data['auto_expiry'] ?? false);
        $note = $this->nullableTrim($data['note'] ?? null);
        $allowOverMax = (bool) ($data['allow_over_max'] ?? false);

        $payload = [
            'ingredient_id' => $id,
            'warehouse_id' => $warehouseId,
            'quantity' => $qtyInput,
            'unit_choice' => $unitChoice,
            'total_cost' => $totalCost,
            'lot_code' => $lotCode,
            'expires_on' => $expiresOn,
            'auto_expiry' => $autoExpiry,
            'note' => $note,
            'allow_over_max' => $allowOverMax,
        ];

        return IdempotencyService::run('c02.purchase', $idempotencyKey, $payload, function () use (
            $id, $qtyInput, $unitChoice, $totalCost, $warehouseId, $lotCode, $expiresOn, $autoExpiry, $note, $allowOverMax
        ): array {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');
            abort_unless((bool) $ingredient->active, 409, 'Nguyên liệu đã ngừng sử dụng, không thể nhập thêm hàng.');

            $warehouse = DB::table('warehouses')->where('id', $warehouseId)->where('active', true)->first();
            abort_unless($warehouse, 409, 'Kho được chọn không tồn tại hoặc đang ngừng hoạt động.');

            $quantityMilli = IngredientUnitService::inputToBaseMilli($qtyInput, $unitChoice, $ingredient);
            abort_if($quantityMilli <= 0, 422, 'Số lượng nhập quy đổi quá nhỏ.');

            $resolvedExpiry = $expiresOn;
            if ($resolvedExpiry === null && $autoExpiry && $ingredient->shelf_life_days) {
                $resolvedExpiry = now()->addDays((int) $ingredient->shelf_life_days)->toDateString();
            }
            if ($resolvedExpiry !== null) {
                abort_if($resolvedExpiry < now()->toDateString(), 422, 'Không thể nhập lô nguyên liệu đã hết hạn sử dụng.');
            }

            $thresholds = $this->resolveThresholds($id, $warehouseId, $ingredient);
            $projectedGlobal = (int) $ingredient->stock_milli + $quantityMilli;
            $warehouseCurrent = (int) DB::table('stock_lots')
                ->where('ingredient_id', $id)
                ->where('warehouse_id', $warehouseId)
                ->sum('quantity_milli');
            $projectedWarehouse = $warehouseCurrent + $quantityMilli;

            if ($thresholds['max_stock_milli'] !== null && ($projectedGlobal > $thresholds['max_stock_milli'] || $projectedWarehouse > $thresholds['max_stock_milli'])) {
                $canOverride = $allowOverMax && RbacService::hasAnyRole(['owner', 'manager']) && $note !== null;
                abort_if(! $canOverride, 409, sprintf(
                    'Số lượng nhập vượt tồn kho tối đa (%s %s). Hãy giảm lượng nhập hoặc yêu cầu Quản lý/Chủ quán xác nhận ghi chú ngoại lệ.',
                    IngredientUnitService::format($thresholds['max_stock_milli']),
                    $ingredient->unit
                ));
            }

            $unitLabel = $unitChoice === 'purchase' ? (string) $ingredient->purchase_unit : (string) $ingredient->unit;
            $resolvedLotCode = $lotCode ?: 'LO-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
            $reason = 'Nhập '.rtrim(rtrim(str_replace('.', ',', $qtyInput), '0'), ',').' '.$unitLabel
                .' (= '.IngredientUnitService::format($quantityMilli).' '.$ingredient->unit.')'
                .' · '.number_format($totalCost, 0, ',', '.').' ₫'
                .($note ? ' · '.$note : '');

            $newAvg = InventoryService::recordPurchase($ingredient, $quantityMilli, $totalCost, $reason, [
                'warehouse_id' => $warehouseId,
                'lot_code' => $resolvedLotCode,
                'expires_on' => $resolvedExpiry,
            ]);

            $updated = DB::table('ingredients')->find($id);
            AuditService::record(
                'stock.purchased',
                'ingredient',
                $id,
                [
                    'warehouse_id' => $warehouseId,
                    'unit_choice' => $unitChoice,
                    'input_quantity' => $qtyInput,
                    'quantity_milli' => $quantityMilli,
                    'total_cost' => $totalCost,
                    'lot_code' => $resolvedLotCode,
                    'expires_on' => $resolvedExpiry,
                    'avg_cost' => ['from' => (string) $ingredient->avg_cost, 'to' => $newAvg],
                ],
                branchId: RbacService::defaultBranchId()
            );

            return [
                'resource_type' => 'ingredient',
                'resource_id' => $id,
                'status_code' => 200,
                'quantity_milli' => $quantityMilli,
                'stock_milli' => (int) $updated->stock_milli,
                'stock_decimal' => IngredientUnitService::toDecimal((int) $updated->stock_milli),
                'avg_cost' => $newAvg,
                'lot_code' => $resolvedLotCode,
                'message' => sprintf(
                    'Đã nhập %s %s %s. Giá vốn bình quân mới: %s ₫/%s.',
                    IngredientUnitService::format($quantityMilli),
                    $ingredient->unit,
                    $ingredient->name,
                    number_format((int) bcadd($newAvg, '0.5', 0), 0, ',', '.'),
                    $ingredient->unit
                ),
            ];
        });
    }

    /**
     * Save per-warehouse min/max alert thresholds (C02.10, C02.11).
     *
     * @return array{low_stock_milli: int, max_stock_milli: int|null}
     */
    public function saveWarehouseThresholds(int $id, int $warehouseId, string $lowStock, ?string $maxStock): array
    {
        return DB::transaction(function () use ($id, $warehouseId, $lowStock, $maxStock): array {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

            $warehouse = DB::table('warehouses')->where('id', $warehouseId)->first();
            abort_unless($warehouse, 404, 'Không tìm thấy kho.');

            $lowMilli = IngredientUnitService::toMilli($lowStock);
            $maxMilli = $maxStock !== null && trim($maxStock) !== ''
                ? IngredientUnitService::toMilli($maxStock)
                : null;
            abort_if($lowMilli < 0, 422, 'Ngưỡng tồn kho tối thiểu không được âm.');
            abort_if($maxMilli !== null && $maxMilli < $lowMilli, 422, 'Tồn kho tối đa phải lớn hơn hoặc bằng tồn kho tối thiểu.');

            $all = $this->readJsonSetting(self::WAREHOUSE_THRESHOLDS_KEY);
            $key = $id.':'.$warehouseId;
            $before = $all[$key] ?? null;
            $after = ['low_stock_milli' => $lowMilli, 'max_stock_milli' => $maxMilli];
            $all[$key] = $after;
            $this->writeJsonSetting(self::WAREHOUSE_THRESHOLDS_KEY, $all);

            if ((bool) $warehouse->is_default || (int) $warehouse->id === (int) $this->defaultWarehouse()->id) {
                DB::table('ingredients')->where('id', $id)->update([
                    'low_stock_milli' => $lowMilli,
                    'max_stock_milli' => $maxMilli,
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'ingredient.thresholds_updated',
                'ingredient',
                $id,
                ['warehouse_id' => $warehouseId, 'warehouse_name' => $warehouse->name],
                $before,
                $after,
                branchId: RbacService::defaultBranchId()
            );

            return $after;
        }, 3);
    }

    /**
     * Save semi-finished ingredient component formula (C02.19).
     *
     * @param  list<array{ingredient_id: int, quantity: string}>  $components
     * @return array<string, mixed>
     */
    public function saveSemiFinishedRecipe(int $id, string $yieldQuantity, array $components, ?string $instructions = null): array
    {
        return DB::transaction(function () use ($id, $yieldQuantity, $components, $instructions): array {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');
            abort_unless((bool) $ingredient->is_semi_finished, 422, 'Chỉ nguyên liệu sơ chế / bán thành phẩm mới được khai báo công thức sản xuất.');

            $yieldMilli = IngredientUnitService::toMilli($yieldQuantity);
            abort_if($yieldMilli <= 0, 422, 'Sản lượng thành phẩm phải lớn hơn 0.');

            $normalizedComponents = [];
            $seen = [];
            foreach ($components as $row) {
                $compId = (int) ($row['ingredient_id'] ?? 0);
                abort_if($compId <= 0, 422, 'Nguyên liệu thành phần không hợp lệ.');
                abort_if($compId === $id, 422, 'Bán thành phẩm không thể tự làm thành phần của chính mình.');
                abort_if(isset($seen[$compId]), 422, 'Không được lặp cùng một nguyên liệu thành phần.');
                $seen[$compId] = true;

                $comp = DB::table('ingredients')->find($compId);
                abort_unless($comp, 422, 'Không tìm thấy nguyên liệu thành phần #'.$compId.'.');
                abort_unless((bool) $comp->active, 422, 'Nguyên liệu thành phần '.$comp->name.' đã ngừng sử dụng.');

                $qtyMilli = IngredientUnitService::toMilli((string) ($row['quantity'] ?? '0'));
                abort_if($qtyMilli <= 0, 422, 'Định lượng nguyên liệu thành phần phải lớn hơn 0.');

                $normalizedComponents[] = [
                    'ingredient_id' => $compId,
                    'quantity_milli' => $qtyMilli,
                ];
            }

            abort_if($normalizedComponents === [], 422, 'Công thức bán thành phẩm cần ít nhất 1 nguyên liệu thành phần.');

            $recipes = $this->readJsonSetting(self::SEMI_FINISHED_RECIPES_KEY);
            $before = $recipes[(string) $id] ?? null;
            $entry = [
                'yield_milli' => $yieldMilli,
                'instructions' => $this->nullableTrim($instructions),
                'components' => $normalizedComponents,
                'updated_at' => now()->toIso8601String(),
            ];
            $recipes[(string) $id] = $entry;
            $this->writeJsonSetting(self::SEMI_FINISHED_RECIPES_KEY, $recipes);

            AuditService::record(
                'ingredient.semi_finished_recipe_saved',
                'ingredient',
                $id,
                ['component_count' => count($normalizedComponents), 'yield_milli' => $yieldMilli],
                $before,
                $entry,
                branchId: RbacService::defaultBranchId()
            );

            return $entry;
        }, 3);
    }

    /**
     * Load complete ingredient detail including warehouses, lots, purchase price history, dependent recipes and semi-finished formula.
     *
     * @return array<string, mixed>
     */
    public function findDetail(int $id): array
    {
        $ingredient = DB::table('ingredients')->find($id);
        abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

        $warehouses = DB::table('warehouses')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $warehouseThresholds = $this->readJsonSetting(self::WAREHOUSE_THRESHOLDS_KEY);

        $lots = DB::table('stock_lots as l')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->leftJoin('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->where('l.ingredient_id', $id)
            ->select('l.*', 'w.name as warehouse_name', 'd.kind as document_kind', 'd.reason as document_reason')
            ->orderByRaw('l.quantity_milli <= 0')
            ->orderByRaw('l.expires_on is null')
            ->orderBy('l.expires_on')
            ->orderBy('l.id')
            ->get();

        $lotSumsByWarehouse = $lots->where('quantity_milli', '>', 0)->groupBy('warehouse_id');
        $warehouseBreakdown = $warehouses->map(function (object $w) use ($lotSumsByWarehouse, $id, $ingredient, $warehouseThresholds): array {
            $qty = (int) ($lotSumsByWarehouse->get($w->id)?->sum('quantity_milli') ?? 0);
            $thresholds = $this->resolveThresholds($id, (int) $w->id, $ingredient, $warehouseThresholds);

            return [
                'warehouse' => $w,
                'quantity_milli' => $qty,
                'low_stock_milli' => $thresholds['low_stock_milli'],
                'max_stock_milli' => $thresholds['max_stock_milli'],
                'is_low' => $qty <= $thresholds['low_stock_milli'],
                'is_over_max' => $thresholds['max_stock_milli'] !== null && $qty > $thresholds['max_stock_milli'],
            ];
        });

        $movements = DB::table('stock_movements as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->where('m.ingredient_id', $id)
            ->select('m.*', 'u.name as user_name', 'w.name as warehouse_name')
            ->orderByDesc('m.id')
            ->limit(100)
            ->get();

        $purchaseHistory = $movements->whereIn('type', ['purchase', 'opening'])->values();
        $dependentRecipes = $this->dependentRecipes($id);
        $hasMovements = DB::table('stock_movements')->where('ingredient_id', $id)->exists();
        $hasOpening = DB::table('stock_movements')->where('ingredient_id', $id)->where('type', 'opening')->exists();

        $semiFinishedRecipe = null;
        $semiFinishedCostVnd = 0;
        if ((bool) $ingredient->is_semi_finished) {
            $allSemi = $this->readJsonSetting(self::SEMI_FINISHED_RECIPES_KEY);
            $rawSemi = $allSemi[(string) $id] ?? null;
            if (is_array($rawSemi)) {
                $compIds = collect($rawSemi['components'] ?? [])->pluck('ingredient_id')->all();
                $compMap = $compIds === [] ? collect() : DB::table('ingredients')->whereIn('id', $compIds)->get()->keyBy('id');
                $enrichedComponents = [];
                $batchCostExact = '0';
                foreach ($rawSemi['components'] ?? [] as $comp) {
                    $compIng = $compMap->get((int) $comp['ingredient_id']);
                    $qtyDec = IngredientUnitService::toDecimal((int) $comp['quantity_milli']);
                    $lineCostExact = $compIng ? bcmul($qtyDec, (string) ($compIng->avg_cost ?? '0'), 4) : '0';
                    $batchCostExact = bcadd($batchCostExact, $lineCostExact, 4);
                    $enrichedComponents[] = [
                        'ingredient_id' => (int) $comp['ingredient_id'],
                        'name' => $compIng?->name ?? 'Nguyên liệu #'.$comp['ingredient_id'],
                        'unit' => $compIng?->unit ?? '',
                        'quantity_milli' => (int) $comp['quantity_milli'],
                        'line_cost_vnd' => (int) bcadd($lineCostExact, '0.5', 0),
                    ];
                }
                $semiFinishedCostVnd = (int) bcadd($batchCostExact, '0.5', 0);
                $semiFinishedRecipe = [
                    'yield_milli' => (int) ($rawSemi['yield_milli'] ?? 1000),
                    'instructions' => $rawSemi['instructions'] ?? null,
                    'components' => $enrichedComponents,
                    'batch_cost_vnd' => $semiFinishedCostVnd,
                ];
            }
        }

        $activeIngredientsForSemi = DB::table('ingredients')
            ->where('active', true)
            ->where('id', '!=', $id)
            ->orderBy('name')
            ->get();

        return [
            'ingredient' => $ingredient,
            'warehouses' => $warehouses,
            'warehouseBreakdown' => $warehouseBreakdown,
            'lots' => $lots,
            'movements' => $movements,
            'purchaseHistory' => $purchaseHistory,
            'dependentRecipes' => $dependentRecipes,
            'hasMovements' => $hasMovements,
            'hasOpening' => $hasOpening,
            'categories' => $this->categories->listAll(),
            'semiFinishedRecipe' => $semiFinishedRecipe,
            'activeIngredientsForSemi' => $activeIngredientsForSemi,
        ];
    }

    /**
     * Find all BOM/topping/option/semi-finished recipes referencing an ingredient (C02.04).
     *
     * @return list<array{kind: string, id: int, label: string}>
     */
    public function dependentRecipes(int $ingredientId): array
    {
        $result = [];

        $productLines = DB::table('product_recipes as r')
            ->join('products as p', 'p.id', '=', 'r.product_id')
            ->leftJoin('product_sizes as s', 's.id', '=', 'r.product_size_id')
            ->where('r.ingredient_id', $ingredientId)
            ->select('r.id', 'p.name as product_name', 's.name as size_name')
            ->get();

        foreach ($productLines as $line) {
            $result[] = [
                'kind' => 'product_recipe',
                'id' => (int) $line->id,
                'label' => $line->product_name.($line->size_name ? ' ('.$line->size_name.')' : ''),
            ];
        }

        $toppingLines = DB::table('topping_recipes as r')
            ->join('product_toppings as t', 't.id', '=', 'r.product_topping_id')
            ->join('products as p', 'p.id', '=', 't.product_id')
            ->where('r.ingredient_id', $ingredientId)
            ->select('r.id', 't.name as topping_name', 'p.name as product_name')
            ->get();

        foreach ($toppingLines as $line) {
            $result[] = [
                'kind' => 'topping_recipe',
                'id' => (int) $line->id,
                'label' => $line->product_name.' · Topping '.$line->topping_name,
            ];
        }

        $optionLines = DB::table('option_values as ov')
            ->join('option_groups as og', 'og.id', '=', 'ov.option_group_id')
            ->where('ov.ingredient_id', $ingredientId)
            ->select('ov.id', 'ov.name as value_name', 'og.name as group_name')
            ->get();

        foreach ($optionLines as $line) {
            $result[] = [
                'kind' => 'option_value',
                'id' => (int) $line->id,
                'label' => 'Tùy chọn '.$line->group_name.': '.$line->value_name,
            ];
        }

        $semiRecipes = $this->readJsonSetting(self::SEMI_FINISHED_RECIPES_KEY);
        foreach ($semiRecipes as $parentId => $recipe) {
            foreach ($recipe['components'] ?? [] as $comp) {
                if ((int) ($comp['ingredient_id'] ?? 0) === $ingredientId) {
                    $parentName = DB::table('ingredients')->where('id', (int) $parentId)->value('name');
                    $result[] = [
                        'kind' => 'semi_finished',
                        'id' => (int) $parentId,
                        'label' => 'Bán thành phẩm: '.($parentName ?: '#'.$parentId),
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     * @return array{low_stock_milli: int, max_stock_milli: int|null}
     */
    private function resolveThresholds(int $ingredientId, int $warehouseId, object $ingredient, ?array $preloaded = null): array
    {
        $all = $preloaded ?? $this->readJsonSetting(self::WAREHOUSE_THRESHOLDS_KEY);
        $entry = $all[$ingredientId.':'.$warehouseId] ?? null;

        return [
            'low_stock_milli' => isset($entry['low_stock_milli']) ? (int) $entry['low_stock_milli'] : (int) $ingredient->low_stock_milli,
            'max_stock_milli' => array_key_exists('max_stock_milli', (array) $entry)
                ? ($entry['max_stock_milli'] !== null ? (int) $entry['max_stock_milli'] : null)
                : ($ingredient->max_stock_milli !== null ? (int) $ingredient->max_stock_milli : null),
        ];
    }

    private function storeImage(UploadedFile $file): string
    {
        $stored = Storage::disk('public')->putFile('ingredients', $file);
        abort_unless(is_string($stored) && $stored !== '', 422, 'Không thể lưu ảnh nguyên liệu. Vui lòng thử lại.');

        return 'storage/'.$stored;
    }

    private function forgetImage(?string $path): void
    {
        if ($path && str_starts_with($path, 'storage/ingredients/') && ! str_contains($path, '..')) {
            Storage::disk('public')->delete(substr($path, strlen('storage/')));
        }
    }

    private function nullableTrim(mixed $value): ?string
    {
        $clean = trim((string) ($value ?? ''));

        return $clean === '' ? null : $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonSetting(string $key): array
    {
        $raw = DB::table('settings')->where('key', $key)->value('value');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeJsonSetting(string $key, array $data): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => $key],
            [
                'value' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
}
