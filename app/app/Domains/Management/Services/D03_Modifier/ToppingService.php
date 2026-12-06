<?php

namespace App\Domains\Management\Services\D03_Modifier;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\OutboxService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * D03.04..D03.09 & D03.18: Quản lý nhóm topping, topping, giá phụ thu (BIGINT VND),
 * gán topping theo sản phẩm, giới hạn số lượng tối đa, định lượng nguyên liệu và đồng bộ tồn kho.
 * Tắt topping không làm mất snapshot trên order_items cũ.
 */
class ToppingService
{
    public const GROUP_CODE_PREFIX = 'TOP_';

    /**
     * Tổng quan nhóm topping, danh sách topping theo sản phẩm và định mức nguyên liệu topping.
     *
     * @return array{
     *     topping_groups: Collection<int, object>,
     *     group_items: Collection<int, Collection<int, object>>,
     *     toppings_by_product: Collection<int, Collection<int, object>>,
     *     topping_recipes: Collection<int, Collection<int, object>>
     * }
     */
    public function overview(): array
    {
        $toppingGroups = DB::table('option_groups')
            ->where('code', 'like', self::GROUP_CODE_PREFIX.'%')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $groupItems = $toppingGroups->isEmpty()
            ? collect()
            : DB::table('option_values as v')
                ->leftJoin('ingredients as i', 'i.id', '=', 'v.ingredient_id')
                ->whereIn('v.option_group_id', $toppingGroups->pluck('id'))
                ->orderBy('v.sort_order')
                ->orderBy('v.id')
                ->get([
                    'v.*',
                    'i.name as ingredient_name',
                    'i.unit as ingredient_unit',
                    'i.stock_milli as ingredient_stock_milli',
                    'i.reserved_milli as ingredient_reserved_milli',
                    'i.active as ingredient_active',
                ])
                ->groupBy('option_group_id');

        $toppingsByProduct = DB::table('product_toppings')
            ->orderBy('product_id')
            ->orderBy('name')
            ->get()
            ->groupBy('product_id');

        $toppingRecipes = DB::table('topping_recipes as r')
            ->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->get([
                'r.id',
                'r.product_topping_id',
                'r.ingredient_id',
                'r.quantity_milli',
                'i.name as ingredient_name',
                'i.unit as ingredient_unit',
                'i.stock_milli',
                'i.reserved_milli',
                'i.active as ingredient_active',
            ])
            ->groupBy('product_topping_id');

        return [
            'topping_groups' => $toppingGroups,
            'group_items' => $groupItems,
            'toppings_by_product' => $toppingsByProduct,
            'topping_recipes' => $toppingRecipes,
        ];
    }

    /**
     * D03.04: Tạo nhóm topping với giới hạn chọn (min_select, max_select, required).
     *
     * @param  array<string, mixed>  $data
     */
    public function createGroup(array $data, ?int $actorId = null, ?string $idempotencyKey = null): object
    {
        $code = $this->normalizeGroupCode((string) ($data['code'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));
        $required = (bool) ($data['required'] ?? false);
        $minSelect = (int) ($data['min_select'] ?? ($required ? 1 : 0));
        $maxSelect = (int) ($data['max_select'] ?? 3);
        $sortOrder = isset($data['sort_order']) ? max(0, (int) $data['sort_order']) : ((int) DB::table('option_groups')->max('sort_order') + 1);

        $this->validateGroupBounds($name, $required, $minSelect, $maxSelect);

        $payload = compact('code', 'name', 'required', 'minSelect', 'maxSelect', 'sortOrder');

        $execute = function () use ($code, $name, $required, $minSelect, $maxSelect, $sortOrder, $actorId): array {
            abort_if(DB::table('option_groups')->where('code', $code)->exists(), 422, 'Mã nhóm topping “'.$code.'” đã tồn tại.');
            abort_if(DB::table('option_groups')->where('name', $name)->exists(), 422, 'Tên nhóm topping “'.$name.'” đã tồn tại.');

            $now = now();
            $id = (int) DB::table('option_groups')->insertGetId([
                'code' => $code,
                'name' => $name,
                'required' => $required,
                'min_select' => $minSelect,
                'max_select' => $maxSelect,
                'sort_order' => $sortOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $group = DB::table('option_groups')->find($id);
            AuditService::record('d03.topping_group.created', 'option_group', $id, ['code' => $code], null, (array) $group, null, null, $actorId);

            return ['resource_type' => 'option_group', 'resource_id' => $id];
        };

        $res = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? IdempotencyService::run('d03.topping_group.create', $idempotencyKey, $payload, $execute, $actorId)
            : DB::transaction($execute, 3);

        return DB::table('option_groups')->find((int) $res['resource_id']);
    }

    /**
     * D03.04 & D03.09: Cập nhật giới hạn chọn của nhóm topping.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateGroup(int $groupId, array $data, ?int $actorId = null): object
    {
        return DB::transaction(function () use ($groupId, $data, $actorId): object {
            $before = DB::table('option_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($before && str_starts_with((string) $before->code, self::GROUP_CODE_PREFIX), 404, 'Không tìm thấy nhóm topping.');

            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $before->name;
            $required = array_key_exists('required', $data) ? (bool) $data['required'] : (bool) $before->required;
            $minSelect = array_key_exists('min_select', $data) ? (int) $data['min_select'] : (int) $before->min_select;
            $maxSelect = array_key_exists('max_select', $data) ? (int) $data['max_select'] : (int) $before->max_select;
            $sortOrder = array_key_exists('sort_order', $data) ? max(0, (int) $data['sort_order']) : (int) $before->sort_order;

            $this->validateGroupBounds($name, $required, $minSelect, $maxSelect);
            abort_if(
                DB::table('option_groups')->where('name', $name)->where('id', '!=', $groupId)->exists(),
                422,
                'Tên nhóm topping “'.$name.'” đã tồn tại.'
            );

            DB::table('option_groups')->where('id', $groupId)->update([
                'name' => $name,
                'required' => $required,
                'min_select' => $minSelect,
                'max_select' => $maxSelect,
                'sort_order' => $sortOrder,
                'updated_at' => now(),
            ]);

            $after = DB::table('option_groups')->find($groupId);
            AuditService::record(
                'd03.topping_group.updated',
                'option_group',
                $groupId,
                ['changes' => AuditService::diff($before, (array) $after)],
                (array) $before,
                (array) $after,
                null,
                null,
                $actorId
            );

            return $after;
        }, 3);
    }

    /**
     * D03.05, D03.07, D03.08, D03.09: Thêm topping vào nhóm (lưu mẫu trong option_values)
     * và tùy chọn gán ngay cho một hoặc nhiều sản phẩm (product_toppings + topping_recipes).
     *
     * @param  array<string, mixed>  $data
     * @return array{template: object|null, product_toppings: list<object>}
     */
    public function createTopping(array $data, ?int $actorId = null, ?string $idempotencyKey = null): array
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));
        $price = (int) ($data['price'] ?? 0);
        $maxQuantity = (int) ($data['max_quantity'] ?? 5);
        $available = array_key_exists('available', $data) ? (bool) $data['available'] : true;
        $groupId = isset($data['topping_group_id']) && $data['topping_group_id'] !== '' ? (int) $data['topping_group_id'] : null;
        $ingredientId = isset($data['ingredient_id']) && $data['ingredient_id'] !== '' ? (int) $data['ingredient_id'] : null;
        $quantityMilli = $this->resolvePositiveQuantityMilli(
            $ingredientId,
            $data['quantity_decimal'] ?? null,
            isset($data['quantity_milli']) ? (int) $data['quantity_milli'] : null
        );

        $productIds = collect($data['product_ids'] ?? [])
            ->when(isset($data['product_id']) && $data['product_id'] !== '', fn ($c) => $c->push($data['product_id']))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        abort_if($name === '' || mb_strlen($name) > 60, 422, 'Tên topping không hợp lệ (1–60 ký tự).');
        if ($code === '') {
            $code = 'TP_'.Str::upper(Str::slug($name, '_'));
        }
        $code = mb_substr($code, 0, 40);
        abort_if($price < 0 || $price > 100000000, 422, 'Giá topping phải là số nguyên từ 0 đến 100.000.000 ₫.');
        abort_if($maxQuantity < 1 || $maxQuantity > 20, 422, 'Số lượng topping tối đa mỗi lần chọn phải từ 1 đến 20.');

        $payload = [
            'topping_group_id' => $groupId,
            'code' => $code,
            'name' => $name,
            'price' => $price,
            'max_quantity' => $maxQuantity,
            'available' => $available,
            'ingredient_id' => $ingredientId,
            'quantity_milli' => $quantityMilli,
            'product_ids' => $productIds,
        ];

        $execute = function () use ($payload, $actorId): array {
            $resolvedGroupId = $payload['topping_group_id'];
            if ($resolvedGroupId !== null) {
                $group = DB::table('option_groups')->find($resolvedGroupId);
                abort_unless($group && str_starts_with((string) $group->code, self::GROUP_CODE_PREFIX), 422, 'Nhóm topping không hợp lệ.');
            } else {
                $resolvedGroupId = $this->ensureDefaultToppingGroup();
            }

            if ($payload['ingredient_id'] !== null) {
                abort_unless(DB::table('ingredients')->where('id', $payload['ingredient_id'])->exists(), 422, 'Nguyên liệu liên kết không tồn tại.');
            }

            $now = now();
            // Upsert template in option_values under the TOP_* group (max 40 chars in option_values.name).
            $templateName = mb_substr($payload['name'], 0, 40);
            $existingTemplate = DB::table('option_values')
                ->where('option_group_id', $resolvedGroupId)
                ->where('name', $templateName)
                ->first();

            if ($existingTemplate) {
                $templateId = (int) $existingTemplate->id;
                DB::table('option_values')->where('id', $templateId)->update([
                    'price_delta' => $payload['price'],
                    'ingredient_id' => $payload['ingredient_id'],
                    'quantity_milli' => $payload['quantity_milli'],
                    'available' => $payload['available'],
                    'updated_at' => $now,
                ]);
            } else {
                $templateId = (int) DB::table('option_values')->insertGetId([
                    'option_group_id' => $resolvedGroupId,
                    'name' => $templateName,
                    'price_delta' => $payload['price'],
                    'ingredient_id' => $payload['ingredient_id'],
                    'quantity_milli' => $payload['quantity_milli'],
                    'is_default' => false,
                    'available' => $payload['available'],
                    'sort_order' => (int) DB::table('option_values')->where('option_group_id', $resolvedGroupId)->max('sort_order') + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $createdToppingIds = [];
            if ($payload['product_ids'] !== []) {
                $validProducts = DB::table('products')->whereIn('id', $payload['product_ids'])->pluck('id')->all();
                abort_unless(count($validProducts) === count($payload['product_ids']), 422, 'Có sản phẩm không tồn tại trong danh sách gán topping.');

                foreach ($payload['product_ids'] as $productId) {
                    abort_if(
                        DB::table('product_toppings')->where('product_id', $productId)->where('name', $payload['name'])->exists(),
                        422,
                        'Topping “'.$payload['name'].'” đã được gán cho sản phẩm #'.$productId.'.'
                    );

                    $toppingId = (int) DB::table('product_toppings')->insertGetId([
                        'product_id' => $productId,
                        'code' => $payload['code'],
                        'name' => $payload['name'],
                        'price' => $payload['price'],
                        'max_quantity' => $payload['max_quantity'],
                        'available' => $payload['available'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    if ($payload['ingredient_id'] !== null && $payload['quantity_milli'] > 0) {
                        DB::table('topping_recipes')->insert([
                            'product_topping_id' => $toppingId,
                            'ingredient_id' => $payload['ingredient_id'],
                            'quantity_milli' => $payload['quantity_milli'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    AuditService::record(
                        'd03.topping.created',
                        'product_topping',
                        $toppingId,
                        ['product_id' => $productId, 'topping_group_id' => $resolvedGroupId, 'code' => $payload['code']],
                        null,
                        (array) DB::table('product_toppings')->find($toppingId),
                        null,
                        null,
                        $actorId
                    );
                    $createdToppingIds[] = $toppingId;
                }
            } else {
                AuditService::record(
                    'd03.topping_template.created',
                    'option_value',
                    $templateId,
                    ['topping_group_id' => $resolvedGroupId, 'code' => $payload['code'], 'max_quantity' => $payload['max_quantity']],
                    null,
                    (array) DB::table('option_values')->find($templateId),
                    null,
                    null,
                    $actorId
                );
            }

            return [
                'resource_type' => $createdToppingIds !== [] ? 'product_topping' : 'option_value',
                'resource_id' => $createdToppingIds[0] ?? $templateId,
                'template_id' => $templateId,
                'topping_ids' => $createdToppingIds,
            ];
        };

        $res = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? IdempotencyService::run('d03.topping.create', $idempotencyKey, $payload, $execute, $actorId)
            : DB::transaction($execute, 3);

        return [
            'template' => isset($res['template_id']) ? DB::table('option_values')->find((int) $res['template_id']) : null,
            'product_toppings' => DB::table('product_toppings')->whereIn('id', $res['topping_ids'] ?? [])->get()->all(),
        ];
    }

    /**
     * D03.06, D03.07, D03.09: Chỉnh sửa thông tin topping, giá phụ thu, số lượng tối đa và thời điểm hiệu lực.
     * Tuyệt đối không sửa snapshot trên order_items cũ.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateTopping(int $toppingId, array $data, ?int $actorId = null): object
    {
        return DB::transaction(function () use ($toppingId, $data, $actorId): object {
            $before = DB::table('product_toppings')->where('id', $toppingId)->lockForUpdate()->first();
            abort_unless($before, 404, 'Không tìm thấy topping.');

            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $before->name;
            $code = array_key_exists('code', $data) ? mb_substr(strtoupper(trim((string) $data['code'])), 0, 40) : (string) ($before->code ?? '');
            $price = array_key_exists('price', $data) ? (int) $data['price'] : (int) $before->price;
            $maxQuantity = array_key_exists('max_quantity', $data) ? (int) $data['max_quantity'] : (int) ($before->max_quantity ?? 5);
            $available = array_key_exists('available', $data) ? (bool) $data['available'] : (bool) $before->available;
            $effectiveAt = ! empty($data['effective_at']) ? (string) $data['effective_at'] : now()->toDateTimeString();
            $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;

            abort_if($name === '' || mb_strlen($name) > 60, 422, 'Tên topping không hợp lệ (1–60 ký tự).');
            abort_if($price < 0 || $price > 100000000, 422, 'Giá topping phải từ 0 đến 100.000.000 ₫.');
            abort_if($maxQuantity < 1 || $maxQuantity > 20, 422, 'Số lượng topping tối đa phải từ 1 đến 20.');
            abort_if(
                DB::table('product_toppings')
                    ->where('product_id', $before->product_id)
                    ->where('name', $name)
                    ->where('id', '!=', $toppingId)
                    ->exists(),
                422,
                'Topping “'.$name.'” đã tồn tại cho sản phẩm này.'
            );

            DB::table('product_toppings')->where('id', $toppingId)->update([
                'code' => $code !== '' ? $code : null,
                'name' => $name,
                'price' => $price,
                'max_quantity' => $maxQuantity,
                'available' => $available,
                'updated_at' => now(),
            ]);

            $after = DB::table('product_toppings')->find($toppingId);
            AuditService::record(
                'd03.topping.updated',
                'product_topping',
                $toppingId,
                [
                    'product_id' => $before->product_id,
                    'effective_at' => $effectiveAt,
                    'changes' => AuditService::diff($before, (array) $after),
                    'historical_snapshots_preserved' => true,
                ],
                (array) $before,
                (array) $after,
                $reason,
                null,
                $actorId
            );

            return $after;
        }, 3);
    }

    /**
     * D03.08: Gán topping cho danh sách sản phẩm từ mẫu nhóm topping hoặc từ một product_topping có sẵn.
     *
     * @param  array<int, int>  $productIds
     * @param  array<string, mixed>  $data
     * @return list<object>
     */
    public function assignToProducts(array $productIds, array $data, ?int $actorId = null): array
    {
        $productIds = collect($productIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
        abort_if($productIds === [], 422, 'Vui lòng chọn ít nhất một sản phẩm để gán topping.');

        return DB::transaction(function () use ($productIds, $data, $actorId): array {
            $validCount = DB::table('products')->whereIn('id', $productIds)->count();
            abort_unless($validCount === count($productIds), 422, 'Có sản phẩm không hợp lệ trong danh sách.');

            $sourceName = null;
            $sourceCode = isset($data['code']) ? mb_substr(strtoupper(trim((string) $data['code'])), 0, 40) : null;
            $sourcePrice = isset($data['price']) ? (int) $data['price'] : null;
            $maxQuantity = isset($data['max_quantity']) ? (int) $data['max_quantity'] : 5;
            $available = array_key_exists('available', $data) ? (bool) $data['available'] : true;
            $ingredientId = null;
            $quantityMilli = 0;

            if (! empty($data['source_topping_id'])) {
                $src = DB::table('product_toppings')->find((int) $data['source_topping_id']);
                abort_unless($src, 404, 'Không tìm thấy topping nguồn.');
                $sourceName = (string) $src->name;
                $sourceCode = $sourceCode ?: ($src->code ?: ('TP_'.Str::upper(Str::slug($sourceName, '_'))));
                $sourcePrice = $sourcePrice ?? (int) $src->price;
                $maxQuantity = isset($data['max_quantity']) ? (int) $data['max_quantity'] : (int) ($src->max_quantity ?? 5);
                $recipe = DB::table('topping_recipes')->where('product_topping_id', $src->id)->first();
                if ($recipe) {
                    $ingredientId = (int) $recipe->ingredient_id;
                    $quantityMilli = (int) $recipe->quantity_milli;
                }
            } elseif (! empty($data['template_value_id'])) {
                $tpl = DB::table('option_values')->find((int) $data['template_value_id']);
                abort_unless($tpl, 404, 'Không tìm thấy mẫu topping.');
                $sourceName = (string) $tpl->name;
                $sourceCode = $sourceCode ?: ('TP_'.Str::upper(Str::slug($sourceName, '_')));
                $sourcePrice = $sourcePrice ?? (int) $tpl->price_delta;
                $ingredientId = $tpl->ingredient_id ? (int) $tpl->ingredient_id : null;
                $quantityMilli = (int) $tpl->quantity_milli;
            } else {
                $sourceName = trim((string) ($data['name'] ?? ''));
                $sourceCode = $sourceCode ?: ('TP_'.Str::upper(Str::slug($sourceName, '_')));
                $sourcePrice = $sourcePrice ?? 0;
            }

            abort_if($sourceName === '' || mb_strlen($sourceName) > 60, 422, 'Tên topping không hợp lệ.');
            abort_if($sourcePrice < 0 || $sourcePrice > 100000000, 422, 'Giá topping không hợp lệ.');
            abort_if($maxQuantity < 1 || $maxQuantity > 20, 422, 'Số lượng topping tối đa phải từ 1 đến 20.');

            $now = now();
            $assignedIds = [];
            foreach ($productIds as $productId) {
                $existing = DB::table('product_toppings')
                    ->where('product_id', $productId)
                    ->where('name', $sourceName)
                    ->first();

                if ($existing) {
                    DB::table('product_toppings')->where('id', $existing->id)->update([
                        'code' => mb_substr((string) $sourceCode, 0, 40),
                        'price' => $sourcePrice,
                        'max_quantity' => $maxQuantity,
                        'available' => $available,
                        'updated_at' => $now,
                    ]);
                    $toppingId = (int) $existing->id;
                } else {
                    $toppingId = (int) DB::table('product_toppings')->insertGetId([
                        'product_id' => $productId,
                        'code' => mb_substr((string) $sourceCode, 0, 40),
                        'name' => $sourceName,
                        'price' => $sourcePrice,
                        'max_quantity' => $maxQuantity,
                        'available' => $available,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                if ($ingredientId !== null && $quantityMilli > 0) {
                    DB::table('topping_recipes')->updateOrInsert(
                        ['product_topping_id' => $toppingId, 'ingredient_id' => $ingredientId],
                        ['quantity_milli' => $quantityMilli, 'updated_at' => $now, 'created_at' => $now]
                    );
                }
                $assignedIds[] = $toppingId;
            }

            AuditService::record(
                'd03.topping.assigned',
                'product_topping',
                $assignedIds[0],
                ['product_ids' => $productIds, 'name' => $sourceName, 'code' => $sourceCode, 'price' => $sourcePrice],
                null,
                null,
                null,
                null,
                $actorId
            );

            return DB::table('product_toppings')->whereIn('id', $assignedIds)->orderBy('id')->get()->all();
        }, 3);
    }

    /**
     * Liên kết định mức nguyên liệu cho topping (topping_recipes) dùng InventoryService::decimalToMilli.
     */
    public function saveToppingRecipe(int $toppingId, int $ingredientId, string|int $quantityDecimal, ?int $actorId = null): object
    {
        $qtyMilli = InventoryService::decimalToMilli($quantityDecimal);
        abort_if($qtyMilli <= 0, 422, 'Định lượng nguyên liệu cho topping phải lớn hơn 0.');

        return DB::transaction(function () use ($toppingId, $ingredientId, $qtyMilli, $actorId): object {
            $topping = DB::table('product_toppings')->where('id', $toppingId)->lockForUpdate()->first();
            abort_unless($topping, 404, 'Không tìm thấy topping.');
            $ingredient = DB::table('ingredients')->find($ingredientId);
            abort_unless($ingredient, 404, 'Không tìm thấy nguyên liệu.');

            $now = now();
            DB::table('topping_recipes')->updateOrInsert(
                ['product_topping_id' => $toppingId, 'ingredient_id' => $ingredientId],
                ['quantity_milli' => $qtyMilli, 'updated_at' => $now, 'created_at' => $now]
            );

            $recipe = DB::table('topping_recipes')
                ->where('product_topping_id', $toppingId)
                ->where('ingredient_id', $ingredientId)
                ->first();

            AuditService::record(
                'd03.topping_recipe.saved',
                'product_topping',
                $toppingId,
                ['ingredient_id' => $ingredientId, 'quantity_milli' => $qtyMilli],
                null,
                (array) $recipe,
                null,
                null,
                $actorId
            );

            return $recipe;
        }, 3);
    }

    /**
     * D03.18: Bật/tắt thủ công trạng thái còn/hết topping; đồng bộ kênh qua outbox, giữ nguyên order_items cũ.
     */
    public function setAvailability(int $toppingId, bool $available, bool $syncSameCode = false, ?string $reason = null, ?int $actorId = null): object
    {
        return DB::transaction(function () use ($toppingId, $available, $syncSameCode, $reason, $actorId): object {
            $before = DB::table('product_toppings')->where('id', $toppingId)->lockForUpdate()->first();
            abort_unless($before, 404, 'Không tìm thấy topping.');

            $now = now();
            if ($syncSameCode && ! empty($before->code)) {
                DB::table('product_toppings')->where('code', $before->code)->update([
                    'available' => $available,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('product_toppings')->where('id', $toppingId)->update([
                    'available' => $available,
                    'updated_at' => $now,
                ]);
            }

            $after = DB::table('product_toppings')->find($toppingId);

            OutboxService::publish(
                'topping.availability_changed',
                'product_topping',
                $toppingId,
                [
                    'product_id' => (int) $after->product_id,
                    'code' => $after->code,
                    'name' => $after->name,
                    'available' => (bool) $after->available,
                    'channels' => ['pos', 'qr', 'web'],
                    'reason' => $reason,
                ]
            );

            AuditService::record(
                $available ? 'd03.topping.enabled' : 'd03.topping.disabled',
                'product_topping',
                $toppingId,
                ['sync_same_code' => $syncSameCode, 'channels_synced' => ['pos', 'qr', 'web']],
                (array) $before,
                (array) $after,
                $reason,
                null,
                $actorId
            );

            return $after;
        }, 3);
    }

    /**
     * D03.18: Tự động đồng bộ trạng thái còn/hết topping theo tồn kho khả dụng (available = on_hand - reserved).
     * Mặc định tự động tắt topping thiếu nguyên liệu; nếu $autoEnable = true sẽ bật lại topping đủ tồn.
     *
     * @return array{disabled: list<int>, enabled: list<int>}
     */
    public function syncAvailabilityByStock(bool $autoEnable = false, ?int $actorId = null, ?string $idempotencyKey = null): array
    {
        $payload = ['auto_enable' => $autoEnable];

        $execute = function () use ($autoEnable, $actorId): array {
            $recipes = DB::table('topping_recipes as r')
                ->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
                ->select([
                    'r.product_topping_id',
                    'r.quantity_milli',
                    'i.stock_milli',
                    'i.reserved_milli',
                    'i.active as ingredient_active',
                ])
                ->get()
                ->groupBy('product_topping_id');

            $disabled = [];
            $enabled = [];
            $now = now();

            foreach ($recipes as $toppingId => $lines) {
                $topping = DB::table('product_toppings')->where('id', $toppingId)->lockForUpdate()->first();
                if (! $topping) {
                    continue;
                }

                $hasStock = true;
                foreach ($lines as $line) {
                    $availableMilli = (int) $line->stock_milli - (int) $line->reserved_milli;
                    if (! (bool) $line->ingredient_active || $availableMilli < (int) $line->quantity_milli) {
                        $hasStock = false;
                        break;
                    }
                }

                if (! $hasStock && (bool) $topping->available) {
                    DB::table('product_toppings')->where('id', $toppingId)->update(['available' => false, 'updated_at' => $now]);
                    OutboxService::publish('topping.availability_changed', 'product_topping', (int) $toppingId, [
                        'product_id' => (int) $topping->product_id,
                        'available' => false,
                        'reason' => 'auto_stock_sync',
                        'channels' => ['pos', 'qr', 'web'],
                    ]);
                    $disabled[] = (int) $toppingId;
                } elseif ($hasStock && $autoEnable && ! (bool) $topping->available) {
                    DB::table('product_toppings')->where('id', $toppingId)->update(['available' => true, 'updated_at' => $now]);
                    OutboxService::publish('topping.availability_changed', 'product_topping', (int) $toppingId, [
                        'product_id' => (int) $topping->product_id,
                        'available' => true,
                        'reason' => 'auto_stock_sync',
                        'channels' => ['pos', 'qr', 'web'],
                    ]);
                    $enabled[] = (int) $toppingId;
                }
            }

            AuditService::record(
                'd03.topping.stock_synced',
                'product_topping',
                0,
                ['disabled_ids' => $disabled, 'enabled_ids' => $enabled, 'auto_enable' => $autoEnable],
                null,
                null,
                'Đồng bộ trạng thái topping theo tồn kho',
                null,
                $actorId
            );

            return [
                'resource_type' => 'topping_stock_sync',
                'resource_id' => 0,
                'disabled' => $disabled,
                'enabled' => $enabled,
            ];
        };

        $res = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? IdempotencyService::run('d03.topping.stock_sync', $idempotencyKey, $payload, $execute, $actorId)
            : DB::transaction($execute, 3);

        return [
            'disabled' => $res['disabled'] ?? [],
            'enabled' => $res['enabled'] ?? [],
        ];
    }

    private function normalizeGroupCode(string $raw): string
    {
        $clean = Str::upper(preg_replace('/[^A-Za-z0-9_]+/', '_', trim($raw)) ?? '');
        $clean = trim($clean, '_');
        abort_if($clean === '', 422, 'Mã nhóm topping không hợp lệ.');
        if (! str_starts_with($clean, self::GROUP_CODE_PREFIX)) {
            $clean = self::GROUP_CODE_PREFIX.$clean;
        }

        return mb_substr($clean, 0, 40);
    }

    private function validateGroupBounds(string $name, bool $required, int $minSelect, int $maxSelect): void
    {
        abort_if($name === '' || mb_strlen($name) > 60, 422, 'Tên nhóm topping không hợp lệ (1–60 ký tự).');
        abort_if($minSelect < 0, 422, 'Số lựa chọn tối thiểu không được âm.');
        abort_if($maxSelect < 1, 422, 'Số lựa chọn tối đa phải lớn hơn hoặc bằng 1.');
        abort_if($minSelect > $maxSelect, 422, 'Số lựa chọn tối thiểu không được lớn hơn tối đa.');
        abort_if($required && $minSelect < 1, 422, 'Nhóm bắt buộc phải có số lựa chọn tối thiểu >= 1.');
    }

    private function ensureDefaultToppingGroup(): int
    {
        $existing = DB::table('option_groups')->where('code', 'TOP_CHUNG')->first();
        if ($existing) {
            return (int) $existing->id;
        }

        return (int) DB::table('option_groups')->insertGetId([
            'code' => 'TOP_CHUNG',
            'name' => 'Topping chung',
            'required' => false,
            'min_select' => 0,
            'max_select' => 5,
            'sort_order' => (int) DB::table('option_groups')->max('sort_order') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resolvePositiveQuantityMilli(?int $ingredientId, mixed $decimalRaw, ?int $milliRaw): int
    {
        if ($ingredientId === null) {
            return 0;
        }
        if ($decimalRaw !== null && $decimalRaw !== '') {
            $str = trim((string) $decimalRaw);
            abort_unless((bool) preg_match('/^\d+(\.\d{1,3})?$/', $str), 422, 'Định lượng nguyên liệu phải là số dương tối đa 3 chữ số thập phân.');
            $milli = InventoryService::decimalToMilli($str);
            abort_if($milli <= 0, 422, 'Định lượng nguyên liệu cho topping phải lớn hơn 0.');

            return $milli;
        }
        abort_if($milliRaw === null || $milliRaw <= 0, 422, 'Vui lòng nhập định lượng nguyên liệu (> 0) khi liên kết topping.');

        return $milliRaw;
    }
}
