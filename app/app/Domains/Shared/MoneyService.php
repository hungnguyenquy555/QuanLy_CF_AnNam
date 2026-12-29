<?php

namespace App\Domains\Shared;

use App\Support\ComboLines;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use Illuminate\Support\Facades\DB;

/**
 * Authoritative server-side integer VND pricing, discount allocation and order money ledger (BR-02).
 * Floating-point arithmetic is strictly forbidden for VND calculations.
 */
final class MoneyService
{
    /**
     * Price order lines exclusively on the server using current DB prices, size/channel/branch overrides,
     * topping fees and option deltas. Rejects tampered or unavailable items with 422.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function priceLines(
        array $lines,
        bool $isDemo = false,
        string $channel = 'dine_in',
        ?int $branchId = null
    ): array {
        $rows = OrderItems::price($lines, $isDemo, ComboLines::placeOf($channel));

        foreach ($rows as $idx => &$row) {
            // A combo dish already carries its share of the combo price.
            if (ComboLines::of($row['options_snapshot'])) {
                continue;
            }
            $product = DB::table('products')->find($row['product_id']);
            if ($product && $row['product_size_id'] === null) {
                $overridePrice = self::resolveOverridePrice($product, $channel, $branchId);
                if ($overridePrice !== null) {
                    $toppingSum = collect(json_decode((string) $row['toppings_snapshot'], true) ?: [])->sum(fn ($t) => (int) ($t['price'] ?? 0));
                    $row['unit_price'] = $overridePrice + $toppingSum;
                }
            }

            $optionIds = json_decode((string) ($row['option_value_ids'] ?? '[]'), true) ?: [];
            if ($optionIds !== []) {
                $optionDelta = (int) DB::table('option_values')->whereIn('id', $optionIds)->sum('price_delta');
                $row['unit_price'] = (int) $row['unit_price'] + $optionDelta;
            }

            $row['line_total'] = (int) $row['unit_price'] * (int) $row['quantity'];
        }
        unset($row);

        return $rows;
    }

    /**
     * Proportionally allocate an integer VND discount across eligible lines with deterministic remainder rounding.
     * Sum of returned shares always equals min($discount, sum(line_total)).
     *
     * @param  iterable<object>  $lines
     * @return array<int, int>
     */
    public static function allocateDiscount(iterable $lines, int $discount): array
    {
        return OrderLedger::allocateDiscount($lines, $discount);
    }

    /**
     * Compute full money breakdown of an order.
     *
     * @return array{subtotal: int, discount: int, delivery_fee: int, surcharge: int, tax: int, points_discount: int, payable: int, revenue_refunds: int, paid: int, refunded: int, net_paid: int, outstanding: int, credit: int, status: string}
     */
    public static function summarizeOrder(object|int $order): array
    {
        $orderRow = is_int($order) ? DB::table('orders')->find($order) : $order;
        abort_unless($orderRow !== null, 404, 'Không tìm thấy đơn hàng.');

        return OrderLedger::summary($orderRow);
    }

    /**
     * Attempt to close/complete an order if all items are settled and outstanding == 0.
     */
    public static function tryCompleteOrder(int $orderId): bool
    {
        return OrderLedger::tryComplete($orderId);
    }

    public static function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.').' ₫';
    }

    private static function resolveOverridePrice(object $product, string $channel, ?int $branchId): ?int
    {
        if ($branchId !== null && ! empty($product->branch_prices)) {
            $branchMap = json_decode((string) $product->branch_prices, true) ?: [];
            if (isset($branchMap[(string) $branchId])) {
                return max(0, (int) $branchMap[(string) $branchId]);
            }
        }
        if (! empty($product->channel_prices)) {
            $channelMap = json_decode((string) $product->channel_prices, true) ?: [];
            if (isset($channelMap[$channel])) {
                return max(0, (int) $channelMap[$channel]);
            }
        }

        return null;
    }
}
