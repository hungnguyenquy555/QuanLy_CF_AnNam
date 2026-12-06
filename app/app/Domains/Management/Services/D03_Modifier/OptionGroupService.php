<?php

namespace App\Domains\Management\Services\D03_Modifier;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * D03.10..D03.17: Quản lý nhóm tùy chọn (Đường, Đá, Nhiệt độ, Sữa, Shot, tùy chỉnh),
 * quy định bắt buộc/min/max, mặc định nằm trong giới hạn nhóm, phụ thu server (price_delta BIGINT),
 * và liên kết nguyên liệu BOM delta (ingredient_id, quantity_milli).
 */
class OptionGroupService
{
    /**
     * Tổng quan các nhóm tùy chọn (không bao gồm nhóm topping TOP_*), giá trị và ma trận gán món.
     *
     * @return array{
     *     groups: Collection<int, object>,
     *     values_by_group: Collection<int, Collection<int, object>>,
     *     assigned: Collection<int, list<int>>
     * }
     */
    public function overview(): array
    {
        $groups = DB::table('option_groups')
            ->where(fn ($q) => $q->whereNull('code')->orWhere('code', 'not like', ToppingService::GROUP_CODE_PREFIX.'%'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $valuesByGroup = $groups->isEmpty()
            ? collect()
            : DB::table('option_values as v')
                ->leftJoin('ingredients as i', 'i.id', '=', 'v.ingredient_id')
                ->whereIn('v.option_group_id', $groups->pluck('id'))
                ->orderBy('v.sort_order')
                ->orderBy('v.id')
                ->get(['v.*', 'i.name as ingredient_name', 'i.unit as ingredient_unit'])
                ->groupBy('option_group_id');

        $assigned = DB::table('product_option_groups')
            ->whereIn('option_group_id', $groups->pluck('id'))
            ->get()
            ->groupBy('product_id')
            ->map(fn ($links) => $links->pluck('option_group_id')->map(fn ($id) => (int) $id)->all());

        return [
            'groups' => $groups,
            'values_by_group' => $valuesByGroup,
            'assigned' => $assigned,
        ];
    }

    /**
     * D03.10..D03.15: Tạo nhóm tùy chọn mới (hoặc nhóm tùy chọn riêng) kèm danh sách giá trị ban đầu.
     * Kiểm tra chặt min_select, max_select, required và mặc định nằm trong giới hạn nhóm.
     *
     * @param  array<string, mixed>  $data
     */
    public function createGroup(array $data, ?int $actorId = null, ?string $idempotencyKey = null): object
    {
        $name = trim((string) ($data['name'] ?? ''));
        $rawCode = trim((string) ($data['code'] ?? ''));
        $code = $rawCode !== '' ? mb_substr(Str::upper(preg_replace('/[^A-Za-z0-9_]+/', '_', $rawCode) ?? ''), 0, 40) : ('OPT_'.mb_substr(Str::upper(Str::slug($name, '_')), 0, 35));
        abort_if(str_starts_with($code, ToppingService::GROUP_CODE_PREFIX), 422, 'Mã nhóm tùy chọn không được bắt đầu bằng TOP_.');

        $required = (bool) ($data['required'] ?? false);
        $minSelect = (int) ($data['min_select'] ?? ($required ? 1 : 0));
        $maxSelect = (int) ($data['max_select'] ?? 1);
        $sortOrder = isset($data['sort_order']) ? max(0, (int) $data['sort_order']) : ((int) DB::table('option_groups')->max('sort_order') + 1);

        $this->validateGroupConstraints($name, $required, $minSelect, $maxSelect);

        $isStringValues = is_string($data['values'] ?? null);
        $values = $this->normalizeInitialValues($data['values'] ?? [], $isStringValues ? max(1, $minSelect) : 1);
        abort_if($values === [], 422, 'Nhập ít nhất một lựa chọn cho nhóm.');
        $availableCount = count(array_filter($values, fn (array $v) => $v['available']));
        abort_if($availableCount < $minSelect, 422, 'Số lựa chọn đang bật phải lớn hơn hoặc bằng số chọn tối thiểu ('.$minSelect.').');

        $defaultIndexes = collect($values)->filter(fn (array $v) => $v['is_default'])->keys()->all();
        if ($defaultIndexes === [] && $minSelect > 0) {
            // Gán mặc định đầu tiên nằm trong giới hạn [min_select, max_select]
            $autoCount = 0;
            foreach ($values as &$val) {
                if ($val['available'] && $autoCount < $minSelect) {
                    $val['is_default'] = true;
                    $autoCount++;
                }
            }
            unset($val);
            $defaultIndexes = collect($values)->filter(fn (array $v) => $v['is_default'])->keys()->all();
        }

        abort_if(count($defaultIndexes) > $maxSelect, 422, 'Số lựa chọn mặc định không được vượt quá giới hạn tối đa ('.$maxSelect.').');
        $minRequiredDefaults = $required ? max(1, $minSelect) : $minSelect;
        if (count($defaultIndexes) < $minRequiredDefaults) {
            abort(422, 'Nhóm cần số lựa chọn mặc định tối thiểu là '.$minRequiredDefaults.'.');
        }

        $payload = compact('code', 'name', 'required', 'minSelect', 'maxSelect', 'sortOrder', 'values');

        $execute = function () use ($code, $name, $required, $minSelect, $maxSelect, $sortOrder, $values, $actorId): array {
            abort_if(DB::table('option_groups')->where('name', $name)->exists(), 422, 'Tên nhóm tùy chọn “'.$name.'” đã tồn tại.');
            abort_if(DB::table('option_groups')->where('code', $code)->exists(), 422, 'Mã nhóm tùy chọn “'.$code.'” đã tồn tại.');

            $now = now();
            $groupId = (int) DB::table('option_groups')->insertGetId([
                'code' => $code,
                'name' => $name,
                'required' => $required,
                'min_select' => $minSelect,
                'max_select' => $maxSelect,
                'sort_order' => $sortOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($values as $idx => $val) {
                if ($val['ingredient_id'] !== null) {
                    abort_unless(DB::table('ingredients')->where('id', $val['ingredient_id'])->exists(), 422, 'Nguyên liệu liên kết không tồn tại.');
                }
                DB::table('option_values')->insert([
                    'option_group_id' => $groupId,
                    'name' => $val['name'],
                    'price_delta' => $val['price_delta'],
                    'ingredient_id' => $val['ingredient_id'],
                    'quantity_milli' => $val['quantity_milli'],
                    'is_default' => $val['is_default'],
                    'available' => $val['available'],
                    'sort_order' => $idx,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $group = DB::table('option_groups')->find($groupId);
            AuditService::record('d03.option_group.created', 'option_group', $groupId, ['code' => $code, 'values_count' => count($values)], null, (array) $group, null, null, $actorId);

            return ['resource_type' => 'option_group', 'resource_id' => $groupId];
        };

        $res = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? IdempotencyService::run('d03.option_group.create', $idempotencyKey, $payload, $execute, $actorId)
            : DB::transaction($execute, 3);

        return DB::table('option_groups')->find((int) $res['resource_id']);
    }

    /**
     * D03.14 & D03.15: Cập nhật ràng buộc bắt buộc, min_select, max_select của nhóm tùy chọn.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateGroup(int $groupId, array $data, ?int $actorId = null): object
    {
        return DB::transaction(function () use ($groupId, $data, $actorId): object {
            $before = DB::table('option_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($before && ! str_starts_with((string) $before->code, ToppingService::GROUP_CODE_PREFIX), 404, 'Không tìm thấy nhóm tùy chọn.');

            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $before->name;
            $code = array_key_exists('code', $data) && trim((string) $data['code']) !== ''
                ? mb_substr(Str::upper(preg_replace('/[^A-Za-z0-9_]+/', '_', trim((string) $data['code'])) ?? ''), 0, 40)
                : $before->code;
            abort_if($code !== null && str_starts_with($code, ToppingService::GROUP_CODE_PREFIX), 422, 'Mã nhóm tùy chọn không được bắt đầu bằng TOP_.');

            $required = array_key_exists('required', $data) ? (bool) $data['required'] : (bool) $before->required;
            $minSelect = array_key_exists('min_select', $data) ? (int) $data['min_select'] : (int) $before->min_select;
            $maxSelect = array_key_exists('max_select', $data) ? (int) $data['max_select'] : (int) $before->max_select;
            $sortOrder = array_key_exists('sort_order', $data) ? max(0, (int) $data['sort_order']) : (int) $before->sort_order;

            $this->validateGroupConstraints($name, $required, $minSelect, $maxSelect);

            abort_if(DB::table('option_groups')->where('name', $name)->where('id', '!=', $groupId)->exists(), 422, 'Tên nhóm tùy chọn đã tồn tại.');
            if ($code !== null) {
                abort_if(DB::table('option_groups')->where('code', $code)->where('id', '!=', $groupId)->exists(), 422, 'Mã nhóm tùy chọn đã tồn tại.');
            }

            $values = DB::table('option_values')->where('option_group_id', $groupId)->get();
            $availableCount = $values->where('available', true)->count();
            $defaultCount = $values->where('is_default', true)->count();

            if ($values->isNotEmpty()) {
                abort_if($availableCount < $minSelect, 422, 'Số lựa chọn đang bật ('.$availableCount.') nhỏ hơn mức tối thiểu ('.$minSelect.').');
                abort_if($defaultCount > $maxSelect, 422, 'Số lựa chọn mặc định hiện tại ('.$defaultCount.') vượt quá tối đa ('.$maxSelect.').');
            }

            DB::table('option_groups')->where('id', $groupId)->update([
                'code' => $code,
                'name' => $name,
                'required' => $required,
                'min_select' => $minSelect,
                'max_select' => $maxSelect,
                'sort_order' => $sortOrder,
                'updated_at' => now(),
            ]);

            $after = DB::table('option_groups')->find($groupId);
            AuditService::record(
                'd03.option_group.updated',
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
     * D03.10..D03.13, D03.16, D03.17: Thêm lựa chọn mới vào nhóm (kèm price_delta BIGINT và BOM delta).
     *
     * @param  array<string, mixed>  $data
     */
    public function addValue(int $groupId, array $data, ?int $actorId = null): object
    {
        $name = trim((string) ($data['name'] ?? ''));
        $priceDelta = (int) ($data['price_delta'] ?? 0);
        $isDefault = (bool) ($data['is_default'] ?? false);
        $available = array_key_exists('available', $data) ? (bool) $data['available'] : true;
        $ingredientId = isset($data['ingredient_id']) && $data['ingredient_id'] !== '' ? (int) $data['ingredient_id'] : null;
        $quantityMilli = $this->resolveSignedQuantityMilli($ingredientId, $data['quantity_decimal'] ?? null, isset($data['quantity_milli']) ? (int) $data['quantity_milli'] : null);

        abort_if($name === '' || mb_strlen($name) > 40, 422, 'Tên lựa chọn không hợp lệ (1–40 ký tự).');
        abort_if($priceDelta < 0 || $priceDelta > 100000000, 422, 'Phụ thu lựa chọn phải là số nguyên từ 0 đến 100.000.000 ₫.');
        abort_if($isDefault && ! $available, 422, 'Lựa chọn mặc định phải ở trạng thái đang bật.');

        return DB::transaction(function () use ($groupId, $name, $priceDelta, $isDefault, $available, $ingredientId, $quantityMilli, $actorId): object {
            $group = DB::table('option_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group && ! str_starts_with((string) $group->code, ToppingService::GROUP_CODE_PREFIX), 404, 'Không tìm thấy nhóm tùy chọn.');
            abort_if(DB::table('option_values')->where('option_group_id', $groupId)->where('name', $name)->exists(), 422, 'Lựa chọn “'.$name.'” đã tồn tại trong nhóm.');
            if ($ingredientId !== null) {
                abort_unless(DB::table('ingredients')->where('id', $ingredientId)->exists(), 422, 'Nguyên liệu liên kết không tồn tại.');
            }

            if ($isDefault) {
                if ((int) $group->max_select === 1) {
                    DB::table('option_values')->where('option_group_id', $groupId)->update(['is_default' => false, 'updated_at' => now()]);
                } else {
                    $currentDefaults = DB::table('option_values')->where('option_group_id', $groupId)->where('is_default', true)->count();
                    abort_if($currentDefaults + 1 > (int) $group->max_select, 422, 'Số lựa chọn mặc định không được vượt quá '.$group->max_select.'.');
                }
            }

            $now = now();
            $id = (int) DB::table('option_values')->insertGetId([
                'option_group_id' => $groupId,
                'name' => $name,
                'price_delta' => $priceDelta,
                'ingredient_id' => $ingredientId,
                'quantity_milli' => $quantityMilli,
                'is_default' => $isDefault,
                'available' => $available,
                'sort_order' => (int) DB::table('option_values')->where('option_group_id', $groupId)->max('sort_order') + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $value = DB::table('option_values')->find($id);
            AuditService::record('d03.option_value.created', 'option_value', $id, ['option_group_id' => $groupId], null, (array) $value, null, null, $actorId);

            return $value;
        }, 3);
    }

    /**
     * D03.15, D03.16, D03.17: Cập nhật lựa chọn (tên, phụ thu server, liên kết nguyên liệu, mặc định, bật/tắt).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateValue(int $valueId, array $data, ?int $actorId = null): object
    {
        return DB::transaction(function () use ($valueId, $data, $actorId): object {
            $before = DB::table('option_values')->where('id', $valueId)->lockForUpdate()->first();
            abort_unless($before, 404, 'Không tìm thấy lựa chọn.');

            $group = DB::table('option_groups')->where('id', $before->option_group_id)->lockForUpdate()->first();
            abort_unless($group && ! str_starts_with((string) $group->code, ToppingService::GROUP_CODE_PREFIX), 404, 'Không tìm thấy nhóm tùy chọn.');

            $action = $data['action'] ?? 'update';
            if ($action === 'default') {
                abort_unless((bool) $before->available, 409, 'Hãy bật lựa chọn này trước khi đặt làm mặc định.');
                if ((int) $group->max_select <= 1) {
                    DB::table('option_values')->where('option_group_id', $group->id)->update(['is_default' => false, 'updated_at' => now()]);
                    DB::table('option_values')->where('id', $valueId)->update(['is_default' => true, 'updated_at' => now()]);
                } else {
                    $newDefault = ! (bool) $before->is_default;
                    $currentDefaults = DB::table('option_values')->where('option_group_id', $group->id)->where('is_default', true)->count();
                    if ($newDefault) {
                        abort_if($currentDefaults + 1 > (int) $group->max_select, 422, 'Số lựa chọn mặc định không được vượt quá '.$group->max_select.'.');
                    } elseif ((bool) $group->required && $currentDefaults - 1 < max(1, (int) $group->min_select)) {
                        abort(422, 'Nhóm bắt buộc cần ít nhất '.max(1, (int) $group->min_select).' lựa chọn mặc định.');
                    }
                    DB::table('option_values')->where('id', $valueId)->update(['is_default' => $newDefault, 'updated_at' => now()]);
                }

                $after = DB::table('option_values')->find($valueId);
                AuditService::record('d03.option_value.default', 'option_value', $valueId, ['option_group_id' => $group->id], (array) $before, (array) $after, null, null, $actorId);

                return $after;
            }

            if ($action === 'toggle') {
                $nextAvailable = ! (bool) $before->available;
                abort_if(! $nextAvailable && (bool) $before->is_default, 409, 'Không tắt được lựa chọn mặc định. Hãy chọn mặc định khác trước.');
                if (! $nextAvailable) {
                    $otherActive = DB::table('option_values')
                        ->where('option_group_id', $group->id)
                        ->where('id', '!=', $valueId)
                        ->where('available', true)
                        ->count();
                    $minNeeded = max(1, (int) $group->min_select);
                    abort_if($otherActive < $minNeeded, 409, 'Nhóm cần ít nhất '.$minNeeded.' lựa chọn đang bật.');
                }
                DB::table('option_values')->where('id', $valueId)->update(['available' => $nextAvailable, 'updated_at' => now()]);
                $after = DB::table('option_values')->find($valueId);
                AuditService::record($nextAvailable ? 'd03.option_value.enabled' : 'd03.option_value.disabled', 'option_value', $valueId, [], (array) $before, (array) $after, null, null, $actorId);

                return $after;
            }

            // Full update (name, price_delta, ingredient_id, quantity_milli, available, is_default)
            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $before->name;
            $priceDelta = array_key_exists('price_delta', $data) ? (int) $data['price_delta'] : (int) $before->price_delta;
            $available = array_key_exists('available', $data) ? (bool) $data['available'] : (bool) $before->available;
            $isDefault = array_key_exists('is_default', $data) ? (bool) $data['is_default'] : (bool) $before->is_default;

            abort_if($name === '' || mb_strlen($name) > 40, 422, 'Tên lựa chọn không hợp lệ (1–40 ký tự).');
            abort_if($priceDelta < 0 || $priceDelta > 100000000, 422, 'Phụ thu lựa chọn phải là số nguyên từ 0 đến 100.000.000 ₫.');
            abort_if(
                DB::table('option_values')->where('option_group_id', $group->id)->where('name', $name)->where('id', '!=', $valueId)->exists(),
                422,
                'Lựa chọn “'.$name.'” đã tồn tại trong nhóm.'
            );
            abort_if($isDefault && ! $available, 422, 'Không thể tắt lựa chọn đang là mặc định.');

            if (! $available && (bool) $before->available) {
                $otherActive = DB::table('option_values')
                    ->where('option_group_id', $group->id)
                    ->where('id', '!=', $valueId)
                    ->where('available', true)
                    ->count();
                $minNeeded = max(1, (int) $group->min_select);
                abort_if($otherActive < $minNeeded, 409, 'Nhóm cần ít nhất '.$minNeeded.' lựa chọn đang bật.');
            }

            $ingredientId = array_key_exists('ingredient_id', $data)
                ? ($data['ingredient_id'] !== '' && $data['ingredient_id'] !== null ? (int) $data['ingredient_id'] : null)
                : ($before->ingredient_id ? (int) $before->ingredient_id : null);

            $quantityMilli = (array_key_exists('ingredient_id', $data) || array_key_exists('quantity_decimal', $data) || array_key_exists('quantity_milli', $data))
                ? $this->resolveSignedQuantityMilli(
                    $ingredientId,
                    $data['quantity_decimal'] ?? null,
                    isset($data['quantity_milli']) ? (int) $data['quantity_milli'] : ($ingredientId === $before->ingredient_id ? (int) $before->quantity_milli : null)
                )
                : (int) $before->quantity_milli;

            if ($ingredientId !== null) {
                abort_unless(DB::table('ingredients')->where('id', $ingredientId)->exists(), 422, 'Nguyên liệu liên kết không tồn tại.');
            }

            if ($isDefault && ! (bool) $before->is_default) {
                if ((int) $group->max_select <= 1) {
                    DB::table('option_values')->where('option_group_id', $group->id)->where('id', '!=', $valueId)->update(['is_default' => false, 'updated_at' => now()]);
                } else {
                    $otherDefaults = DB::table('option_values')->where('option_group_id', $group->id)->where('id', '!=', $valueId)->where('is_default', true)->count();
                    abort_if($otherDefaults + 1 > (int) $group->max_select, 422, 'Số lựa chọn mặc định không được vượt quá '.$group->max_select.'.');
                }
            }

            DB::table('option_values')->where('id', $valueId)->update([
                'name' => $name,
                'price_delta' => $priceDelta,
                'ingredient_id' => $ingredientId,
                'quantity_milli' => $quantityMilli,
                'is_default' => $isDefault,
                'available' => $available,
                'updated_at' => now(),
            ]);

            $after = DB::table('option_values')->find($valueId);
            AuditService::record(
                'd03.option_value.updated',
                'option_value',
                $valueId,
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
     * D03.15: Thiết lập tập lựa chọn mặc định của nhóm nằm đúng trong giới hạn [min_select, max_select].
     *
     * @param  array<int, int>  $defaultValueIds
     */
    public function setGroupDefaults(int $groupId, array $defaultValueIds, ?int $actorId = null): Collection
    {
        $ids = collect($defaultValueIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();

        return DB::transaction(function () use ($groupId, $ids, $actorId): Collection {
            $group = DB::table('option_groups')->where('id', $groupId)->lockForUpdate()->first();
            abort_unless($group && ! str_starts_with((string) $group->code, ToppingService::GROUP_CODE_PREFIX), 404, 'Không tìm thấy nhóm tùy chọn.');

            abort_if(count($ids) > (int) $group->max_select, 422, 'Số lựa chọn mặc định không được vượt quá giới hạn tối đa ('.$group->max_select.').');
            $minRequiredDefaults = (bool) $group->required ? max(1, (int) $group->min_select) : (int) $group->min_select;
            abort_if(count($ids) < $minRequiredDefaults, 422, 'Nhóm yêu cầu tối thiểu '.$minRequiredDefaults.' lựa chọn mặc định.');

            if ($ids !== []) {
                $validValues = DB::table('option_values')
                    ->where('option_group_id', $groupId)
                    ->whereIn('id', $ids)
                    ->where('available', true)
                    ->pluck('id')
                    ->all();
                abort_unless(count($validValues) === count($ids), 422, 'Lựa chọn mặc định phải thuộc nhóm và đang ở trạng thái bật.');
            }

            $beforeIds = DB::table('option_values')->where('option_group_id', $groupId)->where('is_default', true)->pluck('id')->all();
            DB::table('option_values')->where('option_group_id', $groupId)->update(['is_default' => false, 'updated_at' => now()]);
            if ($ids !== []) {
                DB::table('option_values')->where('option_group_id', $groupId)->whereIn('id', $ids)->update(['is_default' => true, 'updated_at' => now()]);
            }

            AuditService::record(
                'd03.option_group.defaults_updated',
                'option_group',
                $groupId,
                ['before_defaults' => $beforeIds, 'after_defaults' => $ids],
                ['default_ids' => $beforeIds],
                ['default_ids' => $ids],
                null,
                null,
                $actorId
            );

            return DB::table('option_values')->where('option_group_id', $groupId)->orderBy('sort_order')->orderBy('id')->get();
        }, 3);
    }

    /**
     * Gán nhóm tùy chọn (Đường, Đá, Nhiệt độ, Sữa, Shot...) cho từng sản phẩm.
     *
     * @param  array<int|string, array<int, int|string>>  $assignments
     */
    public function assignToProducts(array $assignments, ?int $actorId = null): int
    {
        return DB::transaction(function () use ($assignments, $actorId): int {
            $productIds = DB::table('products')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $allowedGroupIds = DB::table('option_groups')
                ->where(fn ($q) => $q->whereNull('code')->orWhere('code', 'not like', ToppingService::GROUP_CODE_PREFIX.'%'))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $wanted = collect($assignments)
                ->mapWithKeys(fn ($groupIds, $productId) => [
                    (int) $productId => collect($groupIds)
                        ->map(fn ($id) => (int) $id)
                        ->filter(fn ($id) => in_array($id, $allowedGroupIds, true))
                        ->unique()
                        ->values()
                        ->all(),
                ])
                ->only($productIds);

            DB::table('product_option_groups')
                ->whereIn('product_id', $productIds)
                ->whereIn('option_group_id', $allowedGroupIds)
                ->delete();

            foreach ($wanted as $productId => $groupIds) {
                foreach ($groupIds as $groupId) {
                    DB::table('product_option_groups')->insert([
                        'product_id' => $productId,
                        'option_group_id' => $groupId,
                    ]);
                }
            }

            AuditService::record(
                'd03.option_group.assigned',
                'product_option_groups',
                0,
                ['products_count' => $wanted->filter()->count()],
                null,
                null,
                null,
                null,
                $actorId
            );

            return $wanted->filter()->count();
        }, 3);
    }

    private function validateGroupConstraints(string $name, bool $required, int $minSelect, int $maxSelect): void
    {
        abort_if($name === '' || mb_strlen($name) > 60, 422, 'Tên nhóm tùy chọn không hợp lệ (1–60 ký tự).');
        abort_if($minSelect < 0, 422, 'Số lựa chọn tối thiểu không được âm.');
        abort_if($maxSelect < 1 || $maxSelect > 20, 422, 'Số lựa chọn tối đa phải từ 1 đến 20.');
        abort_if($minSelect > $maxSelect, 422, 'Số lựa chọn tối thiểu không được lớn hơn tối đa.');
        abort_if($required && $minSelect < 1, 422, 'Nhóm tùy chọn bắt buộc phải có tối thiểu >= 1.');
    }

    /**
     * @param  string|array<int, array<string, mixed>|string>  $rawValues
     * @return list<array{name: string, price_delta: int, ingredient_id: int|null, quantity_milli: int, is_default: bool, available: bool}>
     */
    private function normalizeInitialValues(string|array $rawValues, int $stringDefaultCount = 1): array
    {
        if (is_string($rawValues)) {
            $names = collect(preg_split('/[\r\n,]+/', $rawValues) ?: [])
                ->map(fn ($name) => trim((string) $name))
                ->filter()
                ->unique()
                ->values();

            return $names->map(function (string $name, int $index) use ($stringDefaultCount): array {
                abort_if(mb_strlen($name) > 40, 422, 'Mỗi lựa chọn tối đa 40 ký tự.');

                return [
                    'name' => $name,
                    'price_delta' => 0,
                    'ingredient_id' => null,
                    'quantity_milli' => 0,
                    'is_default' => $index < $stringDefaultCount,
                    'available' => true,
                ];
            })->all();
        }

        $result = [];
        $seen = [];
        foreach ($rawValues as $item) {
            if (is_string($item)) {
                $name = trim($item);
                $item = ['name' => $name];
            }
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            abort_if(mb_strlen($name) > 40, 422, 'Mỗi lựa chọn tối đa 40 ký tự.');
            abort_if(in_array($name, $seen, true), 422, 'Các lựa chọn trong cùng nhóm không được trùng tên.');
            $seen[] = $name;

            $rawDelta = $item['price_delta'] ?? 0;
            abort_if(is_bool($rawDelta) || filter_var($rawDelta, FILTER_VALIDATE_INT) === false, 422, 'Phụ thu lựa chọn phải là số nguyên VND hợp lệ.');
            $priceDelta = (int) $rawDelta;
            abort_if($priceDelta < 0 || $priceDelta > 100000000, 422, 'Phụ thu lựa chọn phải từ 0 đến 100.000.000 ₫.');

            $rawMilli = $item['quantity_milli'] ?? null;
            if ($rawMilli !== null && $rawMilli !== '') {
                abort_if(is_bool($rawMilli) || filter_var($rawMilli, FILTER_VALIDATE_INT) === false, 422, 'Định lượng nguyên liệu milli phải là số nguyên.');
            }
            $ingredientId = isset($item['ingredient_id']) && $item['ingredient_id'] !== '' ? (int) $item['ingredient_id'] : null;
            $qtyMilli = $this->resolveSignedQuantityMilli(
                $ingredientId,
                $item['quantity_decimal'] ?? null,
                $rawMilli !== null && $rawMilli !== '' ? (int) $rawMilli : null
            );

            $available = array_key_exists('available', $item) ? (bool) $item['available'] : true;
            $isDefault = (bool) ($item['is_default'] ?? false);
            abort_if($isDefault && ! $available, 422, 'Lựa chọn mặc định phải ở trạng thái bật.');

            $result[] = [
                'name' => $name,
                'price_delta' => $priceDelta,
                'ingredient_id' => $ingredientId,
                'quantity_milli' => $qtyMilli,
                'is_default' => $isDefault,
                'available' => $available,
            ];
        }

        return $result;
    }

    private function resolveSignedQuantityMilli(?int $ingredientId, mixed $decimalRaw, ?int $milliRaw): int
    {
        if ($ingredientId === null) {
            return 0;
        }
        if ($decimalRaw !== null && $decimalRaw !== '') {
            $str = trim((string) $decimalRaw);
            abort_unless((bool) preg_match('/^-?\d+(\.\d{1,3})?$/', $str), 422, 'Định lượng nguyên liệu phải là số tối đa 3 chữ số thập phân.');
            $milli = InventoryService::decimalToMilli($str);
            abort_if($milli === 0, 422, 'Định lượng nguyên liệu liên kết phải khác 0.');

            return $milli;
        }
        abort_if($milliRaw === null || $milliRaw === 0, 422, 'Định lượng nguyên liệu liên kết phải khác 0.');

        return $milliRaw;
    }
}
