<?php

namespace App\Domains\Operations\Services\C03_Bom;

use App\Domains\Operations\Services\C02_Ingredient\IngredientService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use App\Support\StockLots;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C03.06..C03.08, C03.11, C03.12, C03.16, C03.17: requirements, estimated cost, expected margin,
 * stock-based availability and cost recalculation. Quantities are integer milli-units, money is integer VND,
 * all intermediate arithmetic uses bcmath (no float).
 */
class RecipeCostingService
{
    public const COST_SNAPSHOT_KEY = 'c03.estimated_costs';

    public const CHANNELS = [
        'dine_in' => 'Tại quán',
        'takeaway' => 'Mang đi',
        'delivery' => 'Giao hàng',
    ];

    /**
     * Per-unit ingredient requirements (milli) of the ACTIVE recipe for a variant:
     * product-wide lines, overridden per ingredient by size lines, plus topping lines and option deltas.
     * Packaging lines flagged `takeaway` are only counted for takeaway / delivery channels.
     *
     * @param  list<int>  $toppingIds
     * @param  list<int>  $optionValueIds
     * @return array<int, int>
     */
    public function requirements(int $productId, ?int $sizeId, array $toppingIds = [], array $optionValueIds = [], string $channel = 'dine_in'): array
    {
        $withPackaging = in_array($channel, ['takeaway', 'delivery'], true);
        $lines = DB::table('product_recipes')
            ->where('product_id', $productId)
            ->where(fn ($query) => $query->whereNull('product_size_id')->when($sizeId, fn ($q) => $q->orWhere('product_size_id', $sizeId)))
            ->get();

        $perUnit = $this->perUnitOf($lines, $withPackaging);

        $toppingIds = array_values(array_unique(array_map('intval', $toppingIds)));
        if ($toppingIds !== []) {
            foreach (DB::table('topping_recipes')->whereIn('product_topping_id', $toppingIds)->get() as $line) {
                $perUnit[(int) $line->ingredient_id] = ($perUnit[(int) $line->ingredient_id] ?? 0) + (int) $line->quantity_milli;
            }
        }

        $optionValueIds = array_values(array_unique(array_map('intval', $optionValueIds)));
        if ($optionValueIds !== []) {
            $deltas = DB::table('option_values')->whereIn('id', $optionValueIds)
                ->whereNotNull('ingredient_id')->where('quantity_milli', '!=', 0)
                ->get(['ingredient_id', 'quantity_milli']);
            foreach ($deltas as $delta) {
                $perUnit[(int) $delta->ingredient_id] = max(0, ($perUnit[(int) $delta->ingredient_id] ?? 0) + (int) $delta->quantity_milli);
            }
        }

        ksort($perUnit);

        return array_filter($perUnit, fn (int $milli): bool => $milli > 0);
    }

    /**
     * Quantity of each ingredient in one portion: product-wide lines, replaced per ingredient by the lines of the size.
     *
     * @param  Collection<int, object>  $lines
     * @return array<int, int>
     */
    private function perUnitOf(Collection $lines, bool $withPackaging): array
    {
        $perUnit = [];
        foreach ([$lines->whereNull('product_size_id'), $lines->whereNotNull('product_size_id')] as $group) {
            foreach ($group as $line) {
                if ((bool) $line->takeaway && ! $withPackaging) {
                    continue;
                }
                $perUnit[(int) $line->ingredient_id] = (int) $line->quantity_milli;
            }
        }

        return $perUnit;
    }

    /**
     * C03.16 for a whole list: the portions left of many variants, reading recipes and stock once. Every variant gets
     * the same number as availability(requirements(...))['portions'].
     *
     * @param  list<array{key: string, product_id: int, size_id: int|null}>  $variants
     * @return array<string, int|null>
     */
    public function portionsOf(array $variants): array
    {
        $lines = DB::table('product_recipes')
            ->whereIntegerInRaw('product_id', array_values(array_unique(array_column($variants, 'product_id'))))
            ->get()->groupBy('product_id');
        $requirements = [];
        foreach ($variants as $variant) {
            $own = $lines->get($variant['product_id'], collect())->filter(
                fn (object $line): bool => $line->product_size_id === null || (int) $line->product_size_id === $variant['size_id']
            );
            $perUnit = $this->perUnitOf($own, false);
            ksort($perUnit);
            $requirements[$variant['key']] = array_filter($perUnit, fn (int $milli): bool => $milli > 0);
        }
        $stock = $this->stockOf(array_keys(array_replace([], ...array_values($requirements))));

        return array_map(fn (array $needs): ?int => $this->availability($needs, $stock)['portions'], $requirements);
    }

    /**
     * Unit cost (VND per base unit, decimal string) used for estimates: moving-average cost,
     * or for a semi-finished ingredient without own cost, the cost of its formula divided by yield.
     *
     * @param  array<int, bool>  $visiting
     */
    public function unitCost(int $ingredientId, array $visiting = []): string
    {
        $ingredient = DB::table('ingredients')->find($ingredientId);
        if (! $ingredient) {
            return '0';
        }
        $avg = (string) ($ingredient->avg_cost ?? '0');
        if (bccomp($avg, '0', 4) > 0 || ! (bool) ($ingredient->is_semi_finished ?? false) || isset($visiting[$ingredientId])) {
            return $avg;
        }

        $formula = $this->semiFinishedFormulas()[(string) $ingredientId] ?? null;
        $yield = (int) ($formula['yield_milli'] ?? 0);
        if (! is_array($formula) || $yield <= 0) {
            return $avg;
        }
        $visiting[$ingredientId] = true;
        $batchCost = '0';
        foreach ((array) ($formula['components'] ?? []) as $component) {
            $qty = bcdiv((string) (int) ($component['quantity_milli'] ?? 0), '1000', 3);
            $batchCost = bcadd($batchCost, bcmul($qty, $this->unitCost((int) ($component['ingredient_id'] ?? 0), $visiting), 8), 8);
        }

        return bcdiv($batchCost, bcdiv((string) $yield, '1000', 3), 4);
    }

    /**
     * C03.11: estimated cost (VND, int) of a requirement set at current stock unit costs.
     *
     * @param  array<int, int>  $requirements
     * @return array{cost: int, lines: list<array{ingredient_id: int, name: string, unit: string, quantity_milli: int, unit_cost: string, cost: int}>}
     */
    public function costOf(array $requirements): array
    {
        $ingredients = DB::table('ingredients')->whereIn('id', array_keys($requirements))->get()->keyBy('id');
        $total = '0';
        $lines = [];
        foreach ($requirements as $ingredientId => $milli) {
            $unitCost = $this->unitCost((int) $ingredientId);
            $lineCost = bcmul(bcdiv((string) $milli, '1000', 3), $unitCost, 8);
            $total = bcadd($total, $lineCost, 8);
            $ingredient = $ingredients->get($ingredientId);
            $lines[] = [
                'ingredient_id' => (int) $ingredientId,
                'name' => (string) ($ingredient->name ?? '#'.$ingredientId),
                'unit' => (string) ($ingredient->unit ?? ''),
                'quantity_milli' => $milli,
                'unit_cost' => $unitCost,
                'cost' => self::roundVnd($lineCost),
            ];
        }

        return ['cost' => self::roundVnd($total), 'lines' => $lines];
    }

    /**
     * C03.11 + C03.12: estimate for one sold unit of a variant (with toppings / options / channel).
     *
     * @param  list<int>  $toppingIds
     * @param  list<int>  $optionValueIds
     * @return array<string, mixed>
     */
    public function estimate(int $productId, ?int $sizeId, array $toppingIds = [], array $optionValueIds = [], string $channel = 'dine_in'): array
    {
        $product = DB::table('products')->find($productId);
        abort_unless($product, 404, 'Không tìm thấy sản phẩm.');
        if ($sizeId !== null) {
            abort_unless(DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $productId)->exists(), 422, 'Size không thuộc sản phẩm này.');
        }
        $toppingIds = DB::table('product_toppings')->where('product_id', $productId)->whereIn('id', $toppingIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $requirements = $this->requirements($productId, $sizeId, $toppingIds, $optionValueIds, $channel);
        $costing = $this->costOf($requirements);
        $netPrice = $this->netPrice($product, $sizeId, $toppingIds, $optionValueIds, $channel);
        $margin = $this->margin($netPrice, $costing['cost']);

        return [
            'product_id' => $productId,
            'product_size_id' => $sizeId,
            'channel' => $channel,
            'topping_ids' => $toppingIds,
            'option_value_ids' => array_values(array_map('intval', $optionValueIds)),
            'requirements' => $requirements,
            'cost_lines' => $costing['lines'],
            'estimated_cost' => $costing['cost'],
            'net_price' => $netPrice,
            'margin' => $margin['amount'],
            'margin_bp' => $margin['bp'],
            'availability' => $this->availability($requirements),
            'is_estimate' => true,
        ];
    }

    /**
     * Selling price used for margin (prices are VAT-free in V1 settings): size price or channel override of the
     * product price, plus topping prices and option price deltas. Integer VND.
     *
     * @param  list<int>  $toppingIds
     * @param  list<int>  $optionValueIds
     */
    public function netPrice(object $product, ?int $sizeId, array $toppingIds = [], array $optionValueIds = [], string $channel = 'dine_in'): int
    {
        $price = (int) $product->price;
        if ($sizeId !== null) {
            $price = (int) (DB::table('product_sizes')->where('id', $sizeId)->value('price') ?? $price);
        } elseif (! empty($product->channel_prices)) {
            $map = json_decode((string) $product->channel_prices, true) ?: [];
            if (isset($map[$channel]) && $map[$channel] !== '' && $map[$channel] !== null) {
                $price = max(0, (int) $map[$channel]);
            }
        }
        if ($toppingIds !== []) {
            $price += (int) DB::table('product_toppings')->whereIn('id', $toppingIds)->sum('price');
        }
        if ($optionValueIds !== []) {
            $price += (int) DB::table('option_values')->whereIn('id', $optionValueIds)->sum('price_delta');
        }

        return $price;
    }

    /**
     * C03.12: margin = net price - estimated cost; ratio (basis points) only when net price is positive.
     *
     * @return array{amount: int, bp: int|null}
     */
    public function margin(int $netPrice, int $cost): array
    {
        $amount = $netPrice - $cost;
        if ($netPrice <= 0) {
            return ['amount' => $amount, 'bp' => null];
        }
        $scaled = $amount * 10000;
        $bp = intdiv($scaled + ($scaled >= 0 ? intdiv($netPrice, 2) : -intdiv($netPrice, 2)), $netPrice);

        return ['amount' => $amount, 'bp' => $bp];
    }

    /**
     * C03.16: number of portions that can be served from limited ingredients, net of reservations
     * and excluding expired lots / inactive warehouses. Read-only (never writes lots).
     *
     * @param  array<int, int>  $requirements
     * @param  array{ingredients: Collection<int, object>, usable: array<int, int>}|null  $stock  result of stockOf() when a list already has it
     * @return array{portions: int|null, limiting: list<array{ingredient_id: int, name: string, available_milli: int, required_milli: int, portions: int}>}
     */
    public function availability(array $requirements, ?array $stock = null): array
    {
        if ($requirements === []) {
            return ['portions' => null, 'limiting' => []];
        }
        $stock ??= $this->stockOf(array_keys($requirements));
        $portions = null;
        $rows = [];
        foreach ($requirements as $ingredientId => $milli) {
            $ingredient = $stock['ingredients']->get($ingredientId);
            $available = $ingredient && (bool) ($ingredient->active ?? true)
                ? max(0, $stock['usable'][$ingredientId] - (int) $ingredient->reserved_milli)
                : 0;
            $count = intdiv($available, max(1, $milli));
            $rows[] = [
                'ingredient_id' => (int) $ingredientId,
                'name' => (string) ($ingredient->name ?? '#'.$ingredientId),
                'available_milli' => $available,
                'required_milli' => $milli,
                'portions' => $count,
            ];
            $portions = $portions === null ? $count : min($portions, $count);
        }
        usort($rows, fn (array $a, array $b): int => $a['portions'] <=> $b['portions']);

        return ['portions' => $portions, 'limiting' => $rows];
    }

    /**
     * C03.17: recalculate expected costs of every active recipe variant at current ingredient costs.
     * Stores a snapshot (previous vs new) for display; never modifies order_items.cogs_amount or stock movements.
     *
     * @return array{recalculated: int, changed: int, rows: list<array<string, mixed>>}
     */
    public function recalculateAll(): array
    {
        return DB::transaction(function (): array {
            $snapshots = $this->costSnapshots();
            $variants = DB::table('product_recipes')->select('product_id', 'product_size_id')->distinct()->get();
            $rows = [];
            $changed = 0;
            $next = $snapshots;
            foreach ($variants as $variant) {
                $sizeId = $variant->product_size_id !== null ? (int) $variant->product_size_id : null;
                $key = self::variantKey((int) $variant->product_id, $sizeId);
                $cost = $this->costOf($this->requirements((int) $variant->product_id, $sizeId))['cost'];
                $previous = isset($snapshots[$key]['cost']) ? (int) $snapshots[$key]['cost'] : null;
                if ($previous !== null && $previous !== $cost) {
                    $changed++;
                }
                $next[$key] = ['cost' => $cost, 'previous' => $previous, 'calculated_at' => now()->toIso8601String()];
                $rows[] = ['product_id' => (int) $variant->product_id, 'product_size_id' => $sizeId, 'previous' => $previous, 'cost' => $cost];
            }
            DB::table('settings')->updateOrInsert(
                ['key' => self::COST_SNAPSHOT_KEY],
                ['value' => json_encode($next, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]
            );
            AuditService::record('recipe.cost_recalculated', 'recipe', 0, [
                'variants' => count($rows), 'changed' => $changed,
            ], branchId: RbacService::defaultBranchId());

            return ['recalculated' => count($rows), 'changed' => $changed, 'rows' => $rows];
        }, 3);
    }

    /**
     * @return array<string, array{cost: int, previous: int|null, calculated_at: string}>
     */
    public function costSnapshots(): array
    {
        $raw = DB::table('settings')->where('key', self::COST_SNAPSHOT_KEY)->value('value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function semiFinishedFormulas(): array
    {
        $raw = DB::table('settings')->where('key', IngredientService::SEMI_FINISHED_RECIPES_KEY)->value('value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    public static function variantKey(int $productId, ?int $sizeId): string
    {
        return $productId.':'.($sizeId ?? 0);
    }

    /**
     * Round a non-negative bcmath decimal string half-up to integer VND.
     */
    public static function roundVnd(string $value): int
    {
        if (bccomp($value, '0', 8) < 0) {
            return -1 * (int) bcadd(bcmul($value, '-1', 8), '0.5', 0);
        }

        return (int) bcadd($value, '0.5', 0);
    }

    public static function formatBp(?int $bp): string
    {
        if ($bp === null) {
            return '—';
        }
        $sign = $bp < 0 ? '-' : '';
        $abs = abs($bp);

        return $sign.intdiv($abs, 100).','.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT).'%';
    }

    /**
     * Ingredients and how much of each can really be used: lots in active warehouses that are not expired, or the plain
     * stock while an ingredient has no lots.
     *
     * @param  list<int>  $ingredientIds
     * @return array{ingredients: Collection<int, object>, usable: array<int, int>}
     */
    private function stockOf(array $ingredientIds): array
    {
        $ingredients = DB::table('ingredients')->whereIntegerInRaw('id', $ingredientIds)->get()->keyBy('id');
        $lots = StockLots::usableByIngredient($ingredientIds);
        $usable = [];
        foreach ($ingredients as $ingredient) {
            $onHand = (int) $ingredient->stock_milli;
            $usable[(int) $ingredient->id] = min($onHand, $lots[(int) $ingredient->id] ?? $onHand);
        }

        return ['ingredients' => $ingredients, 'usable' => $usable];
    }
}
