<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Stock flow: confirmed items reserve ingredients, starting preparation consumes them at the
 * current average cost, cancelling an unprepared item releases the reservation.
 */
class Stock
{
    /**
     * Human labels for stock movement types.
     *
     * @var array<string, string>
     */
    public const MOVEMENT_LABELS = [
        'purchase' => 'Nhập hàng',
        'consume' => 'Pha chế',
        'waste' => 'Hao hụt / hủy',
        'stocktake' => 'Kiểm kê',
        'adjustment' => 'Điều chỉnh',
    ];

    /**
     * Ingredient quantities (milli-units) needed for one order line, including its size, toppings and option deltas.
     * Size-specific recipe lines replace the product-wide line of the same ingredient.
     * Takeaway-only packaging lines are skipped for dine-in orders (C03.08, CR-C03-2); option values with an
     * ingredient delta (e.g. "Ít sữa") adjust the per-unit quantity, never below zero (C03.08, CR-C03-1).
     *
     * @param  Collection<int, object>|null  $recipeLines  product_recipes rows when a list has already read them
     * @return array<int, int>
     */
    public static function requirementsForItem(object $item, ?Collection $recipeLines = null): array
    {
        $sizeId = $item->product_size_id ?? null;
        $channel = $item->channel ?? null;
        if ($channel === null && ! empty($item->order_batch_id)) {
            $channel = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
                ->where('b.id', $item->order_batch_id)->value('o.channel');
        }
        $lines = $recipeLines === null
            ? DB::table('product_recipes')->where('product_id', $item->product_id)
                ->where(fn ($query) => $query->whereNull('product_size_id')->when($sizeId, fn ($query) => $query->orWhere('product_size_id', $sizeId)))
                ->when($channel === 'dine_in', fn ($query) => $query->where('takeaway', false))
                ->get()
            : $recipeLines->filter(fn (object $line): bool => (int) $line->product_id === (int) $item->product_id
                && ($line->product_size_id === null || ($sizeId && (int) $line->product_size_id === (int) $sizeId))
                && ($channel !== 'dine_in' || ! (bool) $line->takeaway));
        $perUnit = [];
        foreach ($lines->whereNull('product_size_id') as $line) {
            $perUnit[$line->ingredient_id] = (int) $line->quantity_milli;
        }
        foreach ($lines->whereNotNull('product_size_id') as $line) {
            $perUnit[$line->ingredient_id] = (int) $line->quantity_milli;
        }
        $toppingIds = json_decode($item->topping_ids ?? '[]', true) ?: [];
        if ($toppingIds !== []) {
            foreach (DB::table('topping_recipes')->whereIn('product_topping_id', $toppingIds)->get() as $line) {
                $perUnit[$line->ingredient_id] = ($perUnit[$line->ingredient_id] ?? 0) + (int) $line->quantity_milli;
            }
        }
        $optionIds = json_decode((string) ($item->option_value_ids ?? '[]'), true) ?: [];
        if ($optionIds !== []) {
            $deltas = DB::table('option_values')->whereIn('id', $optionIds)->whereNotNull('ingredient_id')
                ->where('quantity_milli', '!=', 0)->get(['ingredient_id', 'quantity_milli']);
            foreach ($deltas as $delta) {
                $perUnit[$delta->ingredient_id] = max(0, ($perUnit[$delta->ingredient_id] ?? 0) + (int) $delta->quantity_milli);
            }
        }
        $quantity = (int) ($item->quantity ?? 1);

        return array_filter(array_map(fn (int $milli): int => $milli * $quantity, $perUnit));
    }

    /**
     * Reserve ingredients for every pending item of a batch, refusing when available stock is short.
     */
    public static function reserveForBatch(int $batchId): void
    {
        $items = DB::table('order_items')->where('order_batch_id', $batchId)->where('status', 'pending')->orderBy('id')->get();
        $perItem = [];
        $totals = [];
        foreach ($items as $item) {
            $perItem[$item->id] = self::requirementsForItem($item);
            foreach ($perItem[$item->id] as $ingredientId => $milli) {
                $totals[$ingredientId] = ($totals[$ingredientId] ?? 0) + $milli;
            }
        }
        ksort($totals);
        foreach ($totals as $ingredientId => $milli) {
            $ingredient = DB::table('ingredients')->where('id', $ingredientId)->lockForUpdate()->first();
            $available = min((int) $ingredient->stock_milli, StockLots::usable($ingredient)) - (int) $ingredient->reserved_milli;
            abort_if($available < $milli, 409, sprintf(
                'Không đủ %s trong kho: còn dùng được %s %s, cần %s %s.',
                $ingredient->name, self::format($available), $ingredient->unit, self::format($milli), $ingredient->unit,
            ));
            DB::table('ingredients')->where('id', $ingredientId)->update(['reserved_milli' => $ingredient->reserved_milli + $milli, 'updated_at' => now()]);
        }
        foreach ($perItem as $itemId => $requirements) {
            foreach ($requirements as $ingredientId => $milli) {
                DB::table('stock_reservations')->insert([
                    'order_item_id' => $itemId, 'ingredient_id' => $ingredientId, 'quantity_milli' => $milli,
                    'status' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Turn an item's reservations into real stock usage at the current average cost.
     */
    public static function consumeForItem(int $itemId): void
    {
        $item = DB::table('order_items')->find($itemId);
        $reservations = DB::table('stock_reservations')->where('order_item_id', $itemId)->where('status', 'reserved')->orderBy('ingredient_id')->get();
        foreach ($reservations as $reservation) {
            $ingredient = DB::table('ingredients')->where('id', $reservation->ingredient_id)->lockForUpdate()->first();
            DB::table('ingredients')->where('id', $ingredient->id)->update([
                'stock_milli' => $ingredient->stock_milli - $reservation->quantity_milli,
                'reserved_milli' => max(0, $ingredient->reserved_milli - $reservation->quantity_milli),
                'updated_at' => now(),
            ]);
            self::movement($ingredient->id, 'consume', -1 * (int) $reservation->quantity_milli, 'Pha chế: '.$item->quantity.' × '.$item->name_snapshot, (string) $ingredient->avg_cost, [
                'order_batch_id' => $item->order_batch_id, 'order_item_id' => $itemId,
            ]);
        }
        DB::table('stock_reservations')->whereIn('id', $reservations->pluck('id'))->update(['status' => 'consumed', 'updated_at' => now()]);
    }

    /**
     * Consume ingredients again for an explicit re-preparation of an already prepared item.
     * This is deliberately separate from the original consume movement.
     */
    public static function consumeReprepareForItem(int $itemId, string $reason = 'Pha lại món'): void
    {
        $item = DB::table('order_items')->find($itemId);
        abort_unless($item, 404);
        foreach (self::requirementsForItem($item) as $ingredientId => $milli) {
            $ingredient = DB::table('ingredients')->where('id', $ingredientId)->lockForUpdate()->first();
            abort_if(! $ingredient || (int) $ingredient->active !== 1, 409, 'Nguyên liệu không còn hoạt động.');
            abort_if((int) $ingredient->stock_milli - (int) $ingredient->reserved_milli < $milli, 409,
                'Không đủ '.$ingredient->name.' để pha lại; cần '.self::format($milli).' '.$ingredient->unit.'.');
            DB::table('ingredients')->where('id', $ingredientId)->update([
                'stock_milli' => $ingredient->stock_milli - $milli,
                'updated_at' => now(),
            ]);
            self::movement($ingredientId, 'reprepare', -$milli, mb_substr($reason, 0, 200).' · '.$item->name_snapshot,
                (string) $ingredient->avg_cost, ['order_batch_id' => $item->order_batch_id, 'order_item_id' => $itemId]);
        }
    }

    /**
     * Give back an unprepared item's reservations. Returns whether anything was released.
     */
    public static function releaseForItem(int $itemId): bool
    {
        $reservations = DB::table('stock_reservations')->where('order_item_id', $itemId)->where('status', 'reserved')->orderBy('ingredient_id')->get();
        foreach ($reservations as $reservation) {
            $ingredient = DB::table('ingredients')->where('id', $reservation->ingredient_id)->lockForUpdate()->first();
            DB::table('ingredients')->where('id', $ingredient->id)->update([
                'reserved_milli' => max(0, $ingredient->reserved_milli - $reservation->quantity_milli), 'updated_at' => now(),
            ]);
        }
        DB::table('stock_reservations')->whereIn('id', $reservations->pluck('id'))->update(['status' => 'released', 'updated_at' => now()]);

        return $reservations->isNotEmpty();
    }

    /**
     * Record a purchase and update the moving-average cost per base unit.
     *
     * @return string The new average cost.
     */
    public static function purchase(object $ingredient, int $quantityMilli, int $totalCost, string $reason, array $links = []): string
    {
        $currentStock = bcdiv((string) max(0, (int) $ingredient->stock_milli), '1000', 3);
        $added = bcdiv((string) $quantityMilli, '1000', 3);
        $newAverage = bccomp($currentStock, '0', 3) === 0
            ? bcdiv((string) $totalCost, $added, 4)
            : bcdiv(bcadd(bcmul($currentStock, (string) $ingredient->avg_cost, 8), (string) $totalCost, 8), bcadd($currentStock, $added, 3), 4);
        DB::table('ingredients')->where('id', $ingredient->id)->update([
            'stock_milli' => $ingredient->stock_milli + $quantityMilli, 'avg_cost' => $newAverage, 'updated_at' => now(),
        ]);
        self::movement($ingredient->id, 'purchase', $quantityMilli, $reason, bcdiv((string) $totalCost, $added, 4), $links);

        return $newAverage;
    }

    /**
     * Insert a stock movement row.
     *
     * @param  array<string, int|null>  $links
     */
    public static function movement(int $ingredientId, string $type, int $changeMilli, string $reason, ?string $unitCost = null, array $links = []): void
    {
        StockLots::record($ingredientId, $changeMilli, $type, $links);
        DB::table('stock_movements')->insert([
            'ingredient_id' => $ingredientId, 'user_id' => Auth::id(), 'type' => $type, 'change_milli' => $changeMilli,
            'unit_cost' => $unitCost, 'reason' => mb_substr($reason, 0, 200), 'created_at' => now(), 'updated_at' => now(),
            'order_batch_id' => $links['order_batch_id'] ?? null, 'order_item_id' => $links['order_item_id'] ?? null,
            'stock_document_id' => $links['stock_document_id'] ?? null, 'warehouse_id' => $links['warehouse_id'] ?? null,
        ]);
    }

    /**
     * Estimated ingredient cost (VND) of one unit of a product, size and toppings at average cost.
     *
     * @param  array<int, int>  $toppingIds
     * @param  Collection<int, object>|null  $recipeLines  product_recipes rows when a list has already read them
     * @param  Collection<int, object>|null  $ingredients  ingredients of those rows, keyed by id
     */
    public static function estimatedCost(int $productId, ?int $sizeId = null, array $toppingIds = [], ?Collection $recipeLines = null, ?Collection $ingredients = null): int
    {
        $requirements = self::requirementsForItem((object) [
            'product_id' => $productId, 'product_size_id' => $sizeId, 'topping_ids' => json_encode($toppingIds), 'quantity' => 1,
        ], $recipeLines);
        if ($requirements === []) {
            return 0;
        }
        $costs = $ingredients === null
            ? DB::table('ingredients')->whereIn('id', array_keys($requirements))->pluck('avg_cost', 'id')
            : $ingredients->map(fn (object $ingredient) => $ingredient->avg_cost);
        $total = '0';
        foreach ($requirements as $ingredientId => $milli) {
            $total = bcadd($total, bcmul(bcdiv((string) $milli, '1000', 3), (string) ($costs[$ingredientId] ?? 0), 4), 4);
        }

        return (int) round((float) $total);
    }

    /**
     * Format milli-units as a human quantity without trailing zeros.
     */
    public static function format(int $milli): string
    {
        $formatted = number_format($milli / 1000, 3, ',', '.');

        return rtrim(rtrim($formatted, '0'), ',');
    }
}
