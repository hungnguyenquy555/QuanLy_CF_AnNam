<?php

namespace App\Domains\Management\Services\D03_Modifier;

use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use Illuminate\Support\Facades\DB;

/**
 * D03: Kiểm thử & xác thực lựa chọn size, topping, nhóm tùy chọn ở phía server:
 * - Bắt buộc, min_select, max_select, max_quantity, mặc định nằm trong giới hạn nhóm.
 * - Chỉ cho phép size/topping/nhóm tùy chọn khả dụng và đã gán cho sản phẩm.
 * - Tính giá và phụ thu hoàn toàn trên server bằng số nguyên VND (BR-02), bỏ qua giá từ client.
 */
class ModifierValidationService
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateAndPrice(int $productId, array $input): array
    {
        $product = DB::table('products')->where('id', $productId)->first();
        abort_unless($product, 404, 'Không tìm thấy sản phẩm.');
        abort_unless((bool) $product->available, 422, 'Sản phẩm hiện không còn bán.');

        $quantity = max(1, (int) ($input['quantity'] ?? 1));
        abort_if($quantity > 100, 422, 'Số lượng mỗi dòng tối đa 100.');

        // 1. Size validation & base unit price
        $hasConfiguredSizes = DB::table('product_sizes')->where('product_id', $productId)->exists();
        $sizeId = isset($input['size_id']) && $input['size_id'] !== '' ? (int) $input['size_id'] : null;
        $size = null;

        if ($sizeId !== null) {
            $size = DB::table('product_sizes')
                ->where('id', $sizeId)
                ->where('product_id', $productId)
                ->where('available', true)
                ->first();
            abort_unless($size, 422, 'Size đã chọn không tồn tại hoặc đã ngừng bán.');
        } elseif ($hasConfiguredSizes) {
            abort(422, 'Sản phẩm này bắt buộc chọn size.');
        }

        $basePrice = $size ? (int) $size->price : (int) $product->price;

        // 2. Topping validation (assigned to product, available, per-topping max_quantity & optional group max_select)
        $requestedToppings = $this->normalizeToppingRequests($input);
        $toppingsSnapshot = [];
        $toppingIdsExpanded = [];
        $toppingSurcharge = 0;
        $totalToppingQty = 0;

        if ($requestedToppings !== []) {
            $ids = array_keys($requestedToppings);
            $toppingRows = DB::table('product_toppings')
                ->where('product_id', $productId)
                ->whereIn('id', $ids)
                ->get()
                ->keyBy('id');

            foreach ($requestedToppings as $toppingId => $qty) {
                $row = $toppingRows->get($toppingId);
                abort_unless($row, 422, 'Topping không được gán cho sản phẩm này.');
                abort_unless((bool) $row->available, 422, 'Topping “'.$row->name.'” hiện đã hết hoặc tạm tắt.');
                $maxQty = max(1, (int) ($row->max_quantity ?? 5));
                abort_if($qty > $maxQty, 422, 'Topping “'.$row->name.'” chỉ được chọn tối đa '.$maxQty.' phần.');

                $lineToppingPrice = (int) $row->price * $qty;
                $toppingSurcharge += $lineToppingPrice;
                $totalToppingQty += $qty;
                for ($i = 0; $i < $qty; $i++) {
                    $toppingIdsExpanded[] = (int) $row->id;
                }
                $toppingsSnapshot[] = [
                    'id' => (int) $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'unit_price' => (int) $row->price,
                    'quantity' => $qty,
                    'subtotal' => $lineToppingPrice,
                ];
            }
        }

        if (! empty($input['topping_group_id'])) {
            $topGroup = DB::table('option_groups')->find((int) $input['topping_group_id']);
            abort_unless($topGroup && str_starts_with((string) $topGroup->code, ToppingService::GROUP_CODE_PREFIX), 422, 'Nhóm topping không hợp lệ.');
            $minTop = (bool) $topGroup->required ? max(1, (int) $topGroup->min_select) : (int) $topGroup->min_select;
            $maxTop = (int) $topGroup->max_select;
            abort_if($totalToppingQty < $minTop, 422, 'Nhóm topping “'.$topGroup->name.'” yêu cầu chọn tối thiểu '.$minTop.' topping.');
            abort_if($totalToppingQty > $maxTop, 422, 'Nhóm topping “'.$topGroup->name.'” chỉ được chọn tối đa '.$maxTop.' topping.');
        }

        // 3. Option groups validation (assigned to product, min_select, max_select, required, defaults)
        $rawOptionIds = array_values(array_map('intval', $input['option_value_ids'] ?? []));
        abort_if(count($rawOptionIds) !== count(array_unique($rawOptionIds)), 422, 'Không được gửi trùng lựa chọn tùy chọn.');

        $assignedGroups = DB::table('product_option_groups as p')
            ->join('option_groups as g', 'g.id', '=', 'p.option_group_id')
            ->where('p.product_id', $productId)
            ->orderBy('g.sort_order')
            ->orderBy('g.id')
            ->get(['g.*']);

        $assignedGroupIds = $assignedGroups->pluck('id')->map(fn ($id) => (int) $id)->all();
        $valuesByGroup = $assignedGroupIds === []
            ? collect()
            : DB::table('option_values')
                ->whereIn('option_group_id', $assignedGroupIds)
                ->where('available', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->groupBy('option_group_id');

        $allAvailableAssignedValues = $valuesByGroup->flatten(1)->keyBy('id');
        foreach ($rawOptionIds as $optId) {
            abort_unless($allAvailableAssignedValues->has($optId), 422, 'Tùy chọn đã chọn không khả dụng hoặc không áp dụng cho sản phẩm này.');
        }

        $optionsSnapshot = [];
        $resolvedOptionIds = [];
        $optionSurcharge = 0;

        foreach ($assignedGroups as $group) {
            $groupValues = $valuesByGroup->get($group->id, collect());
            $minRequired = (bool) $group->required ? max(1, (int) $group->min_select) : (int) $group->min_select;
            $maxAllowed = max(1, (int) $group->max_select);

            $chosen = $groupValues->whereIn('id', $rawOptionIds)->values();

            if ($chosen->isEmpty()) {
                $defaults = $groupValues->where('is_default', true)->take($maxAllowed)->values();
                if ($defaults->isEmpty() && $minRequired > 0) {
                    $defaults = $groupValues->take($minRequired)->values();
                }
                abort_if($defaults->count() < $minRequired, 422, 'Vui lòng chọn tối thiểu '.$minRequired.' lựa chọn cho nhóm “'.$group->name.'”.');
                $effective = $defaults;
            } else {
                abort_if($chosen->count() > $maxAllowed, 422, 'Nhóm “'.$group->name.'” chỉ được chọn tối đa '.$maxAllowed.' lựa chọn.');
                abort_if($chosen->count() < $minRequired, 422, 'Nhóm “'.$group->name.'” yêu cầu chọn tối thiểu '.$minRequired.' lựa chọn.');
                $effective = $chosen;
            }

            foreach ($effective as $val) {
                $delta = (int) $val->price_delta;
                $optionSurcharge += $delta;
                $resolvedOptionIds[] = (int) $val->id;
                $optionsSnapshot[] = [
                    'group_id' => (int) $group->id,
                    'group' => $group->name,
                    'value_id' => (int) $val->id,
                    'value' => $val->name,
                    'price_delta' => $delta,
                ];
            }
        }

        $unitPrice = $basePrice + $toppingSurcharge + $optionSurcharge;
        $lineTotal = $unitPrice * $quantity;

        // 4. BOM impact preview via InventoryService (including size, toppings, option BOM deltas)
        $virtualItem = (object) [
            'product_id' => $productId,
            'product_size_id' => $size?->id,
            'topping_ids' => json_encode($toppingIdsExpanded),
            'option_value_ids' => json_encode($resolvedOptionIds),
            'quantity' => $quantity,
        ];
        $bomMilli = InventoryService::requirementsForItem($virtualItem);
        $ingredients = $bomMilli === []
            ? collect()
            : DB::table('ingredients')->whereIn('id', array_keys($bomMilli))->get()->keyBy('id');

        $bomPreview = [];
        foreach ($bomMilli as $ingId => $milli) {
            $ing = $ingredients->get($ingId);
            $bomPreview[] = [
                'ingredient_id' => (int) $ingId,
                'ingredient_name' => $ing?->name ?? ('NL #'.$ingId),
                'unit' => $ing?->unit ?? '',
                'quantity_milli' => (int) $milli,
                'quantity_decimal' => InventoryService::milliToDecimal((int) $milli),
            ];
        }

        return [
            'product_id' => (int) $product->id,
            'product_name' => $product->name,
            'size_id' => $size?->id,
            'size_name' => $size?->name,
            'quantity' => $quantity,
            'base_price' => $basePrice,
            'topping_surcharge' => $toppingSurcharge,
            'option_surcharge' => $optionSurcharge,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'formatted_unit_price' => MoneyService::formatVnd($unitPrice),
            'formatted_line_total' => MoneyService::formatVnd($lineTotal),
            'topping_ids' => $toppingIdsExpanded,
            'toppings_snapshot' => $toppingsSnapshot,
            'option_value_ids' => $resolvedOptionIds,
            'options_snapshot' => $optionsSnapshot,
            'bom_preview' => $bomPreview,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, int> map of product_topping_id => quantity
     */
    private function normalizeToppingRequests(array $input): array
    {
        $counts = [];
        if (! empty($input['toppings']) && is_array($input['toppings'])) {
            foreach ($input['toppings'] as $key => $item) {
                if (is_array($item)) {
                    $rawId = $item['id'] ?? 0;
                    $rawQty = $item['quantity'] ?? 1;
                } else {
                    $rawId = $key;
                    $rawQty = $item;
                }
                abort_if(
                    is_bool($rawId) || is_bool($rawQty)
                    || filter_var($rawId, FILTER_VALIDATE_INT) === false
                    || filter_var($rawQty, FILTER_VALIDATE_INT) === false,
                    422,
                    'Dữ liệu số lượng topping không hợp lệ.'
                );
                $id = (int) $rawId;
                $qty = (int) $rawQty;
                abort_if($id <= 0 || $qty < 1, 422, 'Dữ liệu số lượng topping không hợp lệ.');
                $counts[$id] = ($counts[$id] ?? 0) + $qty;
            }

            return $counts;
        }

        foreach ($input['topping_ids'] ?? [] as $rawId) {
            $id = (int) $rawId;
            abort_if($id <= 0, 422, 'Mã topping không hợp lệ.');
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        return $counts;
    }
}
