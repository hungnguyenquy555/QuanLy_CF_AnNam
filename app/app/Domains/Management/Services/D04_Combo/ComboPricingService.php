<?php

namespace App\Domains\Management\Services\D04_Combo;

use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use Illuminate\Support\Facades\DB;

/**
 * Nghiệp vụ định giá, phân bổ doanh thu/giảm giá, tính hoàn 1 món và giá vốn cho Combo (D04.05, D04.10, D04.11).
 * Tuân thủ BR-02: Mọi phép tính tiền VND dùng số nguyên int/BIGINT và bcmath; cấm float/double.
 */
final class ComboPricingService
{
    /**
     * Tính giá bán lẻ hiệu lực (VND int) của một sản phẩm/biến thể theo kênh bán.
     */
    public function resolveRetailUnitPrice(object $product, ?object $size = null, ?string $channel = null): int
    {
        if ($size !== null) {
            return max(0, (int) $size->price);
        }

        if ($channel !== null && ! empty($product->channel_prices)) {
            $channelMap = json_decode((string) $product->channel_prices, true) ?: [];
            $normalized = $channel === 'pickup' ? 'takeaway' : $channel;
            if (isset($channelMap[$normalized]) && $channelMap[$normalized] !== '') {
                return max(0, (int) $channelMap[$normalized]);
            }
            if ($normalized === 'takeaway' && isset($channelMap['pickup']) && $channelMap['pickup'] !== '') {
                return max(0, (int) $channelMap['pickup']);
            }
        }

        return max(0, (int) $product->price);
    }

    /**
     * Phân bổ doanh thu (allocated_price) và giảm giá (discount_allocated) cho từng thành phần combo (D04.05).
     * Dùng bcmath chia lấy phần nguyên và bù toàn bộ số dư vào món cuối cùng sao cho:
     *   - sum(allocated_price) === combo_total
     *   - sum(discount_allocated) === total_retail - combo_total (khi total_retail >= combo_total)
     *
     * @param  list<array<string, mixed>>  $components
     * @return array{
     *     combo_total: int,
     *     total_retail: int,
     *     total_discount: int,
     *     lines: list<array<string, mixed>>
     * }
     */
    public function allocateComponents(int $comboTotal, array $components): array
    {
        $comboTotal = max(0, $comboTotal);
        $count = count($components);

        if ($count === 0) {
            return [
                'combo_total' => $comboTotal,
                'total_retail' => 0,
                'total_discount' => 0,
                'lines' => [],
            ];
        }

        $totalRetail = 0;
        $weights = [];
        $hasCustomWeights = false;

        foreach ($components as $idx => $line) {
            $qty = max(1, (int) ($line['quantity'] ?? 1));
            $retailUnit = max(0, (int) ($line['retail_unit_price'] ?? 0));
            $retailTotal = $retailUnit * $qty;
            $components[$idx]['quantity'] = $qty;
            $components[$idx]['retail_unit_price'] = $retailUnit;
            $components[$idx]['retail_price'] = $retailTotal;
            $totalRetail += $retailTotal;

            if (isset($line['weight']) && (int) $line['weight'] > 0) {
                $hasCustomWeights = true;
                $weights[$idx] = (int) $line['weight'];
            } else {
                $weights[$idx] = $retailTotal;
            }
        }

        if (! $hasCustomWeights) {
            $totalWeight = $totalRetail;
        } else {
            $totalWeight = array_sum($weights);
        }

        $allocatedSum = 0;
        $lines = [];

        foreach ($components as $idx => $line) {
            $isLast = ($idx === $count - 1);
            $qty = (int) $line['quantity'];
            $retailTotal = (int) $line['retail_price'];

            if ($isLast) {
                $allocated = $comboTotal - $allocatedSum;
            } elseif ($totalWeight > 0) {
                $allocated = (int) bcdiv(
                    bcmul((string) $comboTotal, (string) $weights[$idx], 0),
                    (string) $totalWeight,
                    0
                );
                $allocatedSum += $allocated;
            } else {
                $allocated = (int) bcdiv((string) $comboTotal, (string) $count, 0);
                $allocatedSum += $allocated;
            }

            $discountAllocated = $totalRetail >= $comboTotal
                ? ($retailTotal - $allocated)
                : 0;

            $allocatedUnit = $qty > 0
                ? (int) bcdiv((string) $allocated, (string) $qty, 0)
                : $allocated;

            $refundPerUnit = $qty === 1 ? $allocated : $allocatedUnit;

            $lines[] = array_merge($line, [
                'allocated_price' => $allocated,
                'allocated_unit_price' => $allocatedUnit,
                'discount_allocated' => $discountAllocated,
                'refund_amount_per_unit' => $refundPerUnit,
                'refund_amount_full_line' => $allocated,
                'formatted_retail_price' => MoneyService::formatVnd($retailTotal),
                'formatted_allocated_price' => MoneyService::formatVnd($allocated),
                'formatted_discount_allocated' => MoneyService::formatVnd($discountAllocated),
                'formatted_refund_per_unit' => MoneyService::formatVnd($refundPerUnit),
            ]);
        }

        return [
            'combo_total' => $comboTotal,
            'total_retail' => $totalRetail,
            'total_discount' => max(0, $totalRetail - $comboTotal),
            'lines' => $lines,
        ];
    }

    /**
     * Tính số tiền hoàn trả chính xác khi hoàn $refundUnits đơn vị của một dòng thành phần trong combo (D04.05).
     *
     * @param  array<string, mixed>  $allocatedLine
     */
    public function calculateRefundForLine(array $allocatedLine, int $refundUnits = 1): int
    {
        $totalQty = max(1, (int) ($allocatedLine['quantity'] ?? 1));
        $refundUnits = max(1, min($totalQty, $refundUnits));
        $allocatedPrice = max(0, (int) ($allocatedLine['allocated_price'] ?? 0));

        if ($refundUnits === $totalQty) {
            return $allocatedPrice;
        }

        return (int) bcdiv(
            bcmul((string) $allocatedPrice, (string) $refundUnits, 0),
            (string) $totalQty,
            0
        );
    }

    /**
     * Tính giá vốn ước tính và biên lợi nhuận của combo từ BOM qua InventoryService::estimatedCost() (D04.11).
     *
     * @param  list<object>  $fixedItems
     * @param  list<array<string, mixed>>  $choiceGroups
     * @param  list<array<string, mixed>>|null  $selectedChoices
     * @return array<string, mixed>
     */
    public function calculateComboCost(
        object $combo,
        array $fixedItems,
        array $choiceGroups,
        ?array $selectedChoices = null
    ): array {
        $productIds = [];
        foreach ($fixedItems as $item) {
            $productIds[] = (int) $item->product_id;
        }
        foreach ($choiceGroups as $group) {
            foreach ($group['options'] ?? [] as $option) {
                $productIds[] = (int) ($option['product_id'] ?? 0);
            }
        }
        $productIds = array_values(array_unique(array_filter($productIds)));

        $products = $productIds === []
            ? collect()
            : DB::table('products')->whereIn('id', $productIds)->get()->keyBy('id');

        $recipeProductIds = $productIds === []
            ? []
            : DB::table('product_recipes')->whereIn('product_id', $productIds)->distinct()->pluck('product_id')->map(fn ($id) => (int) $id)->all();
        $recipeLookup = array_flip($recipeProductIds);

        $fixedCost = 0;
        $hasAnyRecipe = false;
        $componentCosts = [];

        foreach ($fixedItems as $item) {
            $pid = (int) $item->product_id;
            $sizeId = isset($item->product_size_id) && $item->product_size_id !== null ? (int) $item->product_size_id : null;
            $qty = max(1, (int) $item->quantity);
            $hasRecipe = isset($recipeLookup[$pid]);
            if ($hasRecipe) {
                $hasAnyRecipe = true;
            }

            $unitCost = $hasRecipe ? InventoryService::estimatedCost($pid, $sizeId) : 0;
            $lineCost = $unitCost * $qty;
            $fixedCost += $lineCost;

            $product = $products->get($pid);
            $componentCosts[] = [
                'source' => 'fixed',
                'product_id' => $pid,
                'product_name' => $product?->name ?? ('Món #'.$pid),
                'product_size_id' => $sizeId,
                'quantity' => $qty,
                'has_recipe' => $hasRecipe,
                'unit_cost' => $hasRecipe ? $unitCost : null,
                'total_cost' => $hasRecipe ? $lineCost : null,
            ];
        }

        $minChoiceCost = 0;
        $maxChoiceCost = 0;
        $choiceGroupCosts = [];
        $extraPriceSum = 0;

        if ($selectedChoices !== null) {
            foreach ($selectedChoices as $choice) {
                $pid = (int) ($choice['product_id'] ?? 0);
                $sizeId = isset($choice['product_size_id']) && $choice['product_size_id'] !== null ? (int) $choice['product_size_id'] : null;
                $qty = max(1, (int) ($choice['quantity'] ?? 1));
                $extra = max(0, (int) ($choice['extra_price'] ?? 0));
                $extraPriceSum += $extra * $qty;

                $hasRecipe = isset($recipeLookup[$pid]);
                if ($hasRecipe) {
                    $hasAnyRecipe = true;
                }
                $unitCost = $hasRecipe ? InventoryService::estimatedCost($pid, $sizeId) : 0;
                $lineCost = $unitCost * $qty;
                $minChoiceCost += $lineCost;
                $maxChoiceCost += $lineCost;

                $product = $products->get($pid);
                $componentCosts[] = [
                    'source' => 'choice',
                    'choice_group_code' => $choice['choice_group_code'] ?? null,
                    'product_id' => $pid,
                    'product_name' => $product?->name ?? ('Món #'.$pid),
                    'product_size_id' => $sizeId,
                    'quantity' => $qty,
                    'extra_price' => $extra,
                    'has_recipe' => $hasRecipe,
                    'unit_cost' => $hasRecipe ? $unitCost : null,
                    'total_cost' => $hasRecipe ? $lineCost : null,
                ];
            }
        } else {
            foreach ($choiceGroups as $group) {
                $minSelect = max(0, (int) ($group['min_select'] ?? 0));
                $maxSelect = max(1, (int) ($group['max_select'] ?? 1));
                $optionCosts = [];
                $optionDetails = [];

                foreach ($group['options'] ?? [] as $opt) {
                    $pid = (int) ($opt['product_id'] ?? 0);
                    $sizeId = isset($opt['product_size_id']) && $opt['product_size_id'] !== null ? (int) $opt['product_size_id'] : null;
                    $hasRecipe = isset($recipeLookup[$pid]);
                    if ($hasRecipe) {
                        $hasAnyRecipe = true;
                    }
                    $unitCost = $hasRecipe ? InventoryService::estimatedCost($pid, $sizeId) : 0;
                    $optionCosts[] = $unitCost;
                    $product = $products->get($pid);
                    $optionDetails[] = [
                        'product_id' => $pid,
                        'product_name' => $product?->name ?? ('Món #'.$pid),
                        'product_size_id' => $sizeId,
                        'extra_price' => max(0, (int) ($opt['extra_price'] ?? 0)),
                        'has_recipe' => $hasRecipe,
                        'unit_cost' => $hasRecipe ? $unitCost : null,
                    ];
                }

                sort($optionCosts);
                $groupMin = $minSelect > 0 ? array_sum(array_slice($optionCosts, 0, $minSelect)) : 0;
                $descCosts = array_reverse($optionCosts);
                $groupMax = array_sum(array_slice($descCosts, 0, min($maxSelect, count($descCosts))));

                $minChoiceCost += $groupMin;
                $maxChoiceCost += $groupMax;

                $choiceGroupCosts[] = [
                    'code' => $group['code'] ?? '',
                    'name' => $group['name'] ?? '',
                    'min_select' => $minSelect,
                    'max_select' => $maxSelect,
                    'min_cost' => $hasAnyRecipe ? $groupMin : null,
                    'max_cost' => $hasAnyRecipe ? $groupMax : null,
                    'options' => $optionDetails,
                ];
            }
        }

        $comboSellingPrice = (int) $combo->price + $extraPriceSum;
        $estimatedCost = $hasAnyRecipe ? ($fixedCost + $minChoiceCost) : null;
        $maxEstimatedCost = $hasAnyRecipe ? ($fixedCost + $maxChoiceCost) : null;
        $grossProfit = $estimatedCost !== null ? ($comboSellingPrice - $estimatedCost) : null;
        $grossMarginPct = ($estimatedCost !== null && $comboSellingPrice > 0)
            ? bcdiv(bcmul((string) ($comboSellingPrice - $estimatedCost), '100', 4), (string) $comboSellingPrice, 1)
            : null;

        return [
            'combo_id' => (int) $combo->id,
            'combo_code' => $combo->code,
            'combo_name' => $combo->name,
            'combo_price' => $comboSellingPrice,
            'has_recipe' => $hasAnyRecipe,
            'fixed_estimated_cost' => $hasAnyRecipe ? $fixedCost : null,
            'estimated_cost' => $estimatedCost,
            'min_estimated_cost' => $estimatedCost,
            'max_estimated_cost' => $maxEstimatedCost,
            'estimated_gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'formatted_combo_price' => MoneyService::formatVnd($comboSellingPrice),
            'formatted_estimated_cost' => $estimatedCost !== null ? MoneyService::formatVnd($estimatedCost) : 'Chưa có dữ liệu',
            'formatted_gross_profit' => $grossProfit !== null ? MoneyService::formatVnd($grossProfit) : 'Chưa có dữ liệu',
            'components' => $componentCosts,
            'choice_group_costs' => $choiceGroupCosts,
        ];
    }
}
