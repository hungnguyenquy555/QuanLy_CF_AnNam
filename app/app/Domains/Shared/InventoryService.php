<?php

namespace App\Domains\Shared;

use App\Support\Stock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Unified BOM & Inventory Ledger Service (BR-03, C02..C04).
 * Quantities use exact milli-units (BIGINT) <-> DECIMAL(12,3) via bcmath.
 * State transitions: confirm -> reserve | start prep -> consume (once) | cancel pre-prep -> release | cancel post-prep -> waste classification (no stock return, no double deduction).
 */
final class InventoryService
{
    public static function decimalToMilli(string|int $decimal): int
    {
        return (int) bcmul((string) $decimal, '1000', 0);
    }

    public static function milliToDecimal(int $milli): string
    {
        return bcdiv((string) $milli, '1000', 3);
    }

    public static function format(int $milli): string
    {
        return Stock::format($milli);
    }

    /**
     * Compute required milli-units per ingredient for an order item (including size, toppings, and option BOM deltas).
     *
     * @return array<int, int>
     */
    public static function requirementsForItem(object $item): array
    {
        // Option deltas and channel packaging live in Stock::requirementsForItem so reserve, consume and remake all agree (CR-C03-1/2).
        return Stock::requirementsForItem($item);
    }

    /**
     * Round a bcmath VND amount to whole đồng, half away from zero, without passing through float (BR-02, CR-C03-4).
     */
    public static function roundVnd(string $amount): int
    {
        $offset = str_starts_with($amount, '-') ? '-0.5' : '0.5';

        return (int) bcadd($amount, $offset, 0);
    }

    public static function reserveForBatch(int $batchId): void
    {
        Stock::reserveForBatch($batchId);
    }

    /**
     * Consume reserved ingredients exactly once when item moves to preparing.
     * Also snapshots actual COGS on order_items.cogs_amount.
     */
    public static function consumeForItem(int $itemId): void
    {
        Stock::consumeForItem($itemId);

        $consumedMovements = DB::table('stock_movements')
            ->where('order_item_id', $itemId)
            ->where('type', 'consume')
            ->get(['change_milli', 'unit_cost']);

        $totalCost = '0';
        foreach ($consumedMovements as $mv) {
            $qty = bcdiv((string) abs((int) $mv->change_milli), '1000', 3);
            $totalCost = bcadd($totalCost, bcmul($qty, (string) ($mv->unit_cost ?? '0'), 4), 4);
        }
        DB::table('order_items')->where('id', $itemId)->update([
            'cogs_amount' => self::roundVnd($totalCost),
            'updated_at' => now(),
        ]);
    }

    public static function releaseForItem(int $itemId): bool
    {
        return Stock::releaseForItem($itemId);
    }

    /**
     * Classify already-consumed ingredients of a post-prep cancelled item as waste (BR-03, C04.24, E2E-06).
     * Never restores on_hand and never deducts stock a second time.
     */
    public static function classifyCancelledAfterPrep(int $itemId, string $reason, ?int $actorId = null): int
    {
        $actorId ??= Auth::guard('web')->id();
        $movements = DB::table('stock_movements')
            ->where('order_item_id', $itemId)
            ->whereIn('type', ['consume', 'reprepare'])
            ->get();

        $recorded = 0;
        foreach ($movements as $mv) {
            $sourceKey = 'cancel-waste:item:'.$itemId.':mv:'.$mv->id;
            if (DB::table('waste_classifications')->where('source_key', $sourceKey)->exists()) {
                continue;
            }
            $qtyMilli = abs((int) $mv->change_milli);
            $cost = self::roundVnd(bcmul(bcdiv((string) $qtyMilli, '1000', 3), (string) ($mv->unit_cost ?? '0'), 4));

            DB::table('waste_classifications')->insert([
                'order_item_id' => $itemId,
                'ingredient_id' => $mv->ingredient_id,
                'stock_movement_id' => $mv->id,
                'kind' => 'cancelled_after_prep',
                'quantity_milli' => $qtyMilli,
                'cost_amount' => $cost,
                'reason' => mb_substr($reason, 0, 255),
                'source_key' => $sourceKey,
                'recorded_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $recorded++;
        }

        return $recorded;
    }

    /**
     * Remake / re-prepare an item with idempotency protection (BR-03, C01.21, E2E-07).
     */
    public static function consumeReprepareForItem(int $itemId, string $reason = 'Pha lại món', ?string $idempotencyKey = null): void
    {
        if ($idempotencyKey !== null) {
            IdempotencyService::run(
                'inventory.reprepare',
                $idempotencyKey,
                ['item_id' => $itemId, 'reason' => $reason],
                function () use ($itemId, $reason): array {
                    Stock::consumeReprepareForItem($itemId, $reason);

                    return ['resource_type' => 'order_item', 'resource_id' => $itemId];
                }
            );

            return;
        }

        Stock::consumeReprepareForItem($itemId, $reason);
    }

    /**
     * @param  array<string, int|null>  $links
     */
    public static function recordPurchase(object $ingredient, int $quantityMilli, int $totalCost, string $reason, array $links = []): string
    {
        $newAvg = Stock::purchase($ingredient, $quantityMilli, $totalCost, $reason, $links);
        $updated = DB::table('ingredients')->find($ingredient->id);
        if ($updated) {
            DB::table('ingredients')->where('id', $ingredient->id)->update([
                'stock_decimal' => self::milliToDecimal((int) $updated->stock_milli),
            ]);
        }

        return $newAvg;
    }

    /**
     * @param  array<int, int>  $toppingIds
     */
    public static function estimatedCost(int $productId, ?int $sizeId = null, array $toppingIds = []): int
    {
        return Stock::estimatedCost($productId, $sizeId, $toppingIds);
    }
}
