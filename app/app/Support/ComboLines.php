<?php

namespace App\Support;

use App\Domains\Management\Services\D04_Combo\ComboService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Selling combos on every ordering screen (SRS D04.06, D04.09, D04.10, A03.19). A combo is one line in the cart but is
 * saved as one order line per dish, so the bar tickets, the stock, the reports and refunding one dish work as for any
 * other dish. The lines of a combo always add up to exactly its price.
 */
final class ComboLines
{
    public const TABLE = 'table';

    public const QR = 'qr';

    public const TAKEAWAY = 'takeaway';

    public const DELIVERY = 'delivery';

    public const WEB = 'web';

    /**
     * The "Kênh áp dụng" boxes on the combo form that open each kind of order.
     */
    private const CHANNELS = [
        self::TABLE => ['dine_in', 'pos'],
        self::QR => ['dine_in'],
        self::TAKEAWAY => ['takeaway'],
        self::DELIVERY => ['delivery'],
        self::WEB => ['web'],
    ];

    /**
     * Where a chosen dish comes from: "GROUP|product id|size id", with no size id when the combo leaves the size open.
     */
    public const CHOICE_PATTERN = '/^[A-Za-z0-9_-]{1,80}\|[0-9]{1,18}\|[0-9]{0,18}$/';

    /**
     * The kind of order for a counter channel (dine_in, takeaway, delivery).
     */
    public static function placeOf(string $channel): string
    {
        return in_array($channel, [self::TAKEAWAY, self::DELIVERY], true) ? $channel : self::TABLE;
    }

    /**
     * Combos that can be ordered right now, as the ordering screens need them.
     *
     * @return Collection<int, array{id: int, name: string, description: string|null, price: int, savings: int, image: string|null, summary: string, items: list<array{name: string, quantity: int}>, groups: list<array{code: string, name: string, min: int, max: int, options: list<array{key: string, name: string, extra: int}>}>, product_ids: list<int>}>
     */
    public static function catalog(string $place, bool $isDemo = false): Collection
    {
        $channels = self::CHANNELS[$place];
        $service = app(ComboService::class);
        $combos = $service->catalogForPos(count($channels) === 1 ? $channels[0] : null);
        $productIds = $combos->flatMap(fn (array $combo) => collect($combo['fixed_items'])
            ->merge(collect($combo['choice_groups'])->flatMap(fn (array $group) => $group['options']))->pluck('product_id'))->unique()->values();
        if ($productIds->isEmpty()) {
            return collect();
        }
        $products = DB::table('products')->whereIn('id', $productIds)->where('available', true)->whereNull('discontinued_at')
            ->where('is_demo', $isDemo)->get(['id', 'name', 'price', 'image_path'])->keyBy('id');
        $sizes = self::sizes($productIds->all());

        return $combos->map(function (array $combo) use ($products, $sizes, $service): ?array {
            $retail = 0;
            $items = [];
            $toMake = [];
            foreach ($combo['fixed_items'] as $item) {
                $dish = self::dish($products->get($item['product_id']), $sizes, $item['product_size_id']);
                if (! $dish) {
                    return null;
                }
                $retail += $dish['price'] * $item['quantity'];
                $items[] = ['name' => $dish['name'], 'quantity' => $item['quantity']];
                $toMake[] = ['product_id' => $item['product_id'], 'product_size_id' => $dish['size_id'], 'quantity' => $item['quantity']];
            }
            if (! $service->hasStockFor($toMake)) {
                return null;
            }
            $groups = [];
            foreach ($combo['choice_groups'] as $group) {
                $options = [];
                foreach ($group['options'] as $option) {
                    $dish = self::dish($products->get($option['product_id']), $sizes, $option['product_size_id']);
                    if ($dish && $service->hasStockFor([['product_id' => $option['product_id'], 'product_size_id' => $dish['size_id'], 'quantity' => 1]])) {
                        $options[] = ['key' => self::choiceKey($group['code'], $option), 'name' => $dish['name'], 'extra' => $option['extra_price'], 'price' => $dish['price']];
                    }
                }
                if ($options === [] && $group['min_select'] > 0) {
                    return null;
                }
                if ($options === []) {
                    continue;
                }
                $retail += collect($options)->sortBy('price')->take($group['min_select'])->sum('price');
                $groups[] = [
                    'code' => $group['code'], 'name' => $group['name'], 'min' => $group['min_select'], 'max' => $group['max_select'],
                    'options' => array_map(fn (array $option) => ['key' => $option['key'], 'name' => $option['name'], 'extra' => $option['extra']], $options),
                ];
            }
            $dishIds = collect($combo['fixed_items'])->pluck('product_id');

            return [
                'id' => $combo['id'], 'name' => $combo['name'], 'description' => $combo['description'],
                'price' => $combo['price'], 'savings' => max(0, $retail - $combo['price']),
                'image' => $dishIds->map(fn (int $id) => ProductImage::url($products->get($id)?->image_path))->filter()->first(),
                'summary' => collect($items)->map(fn (array $item) => ($item['quantity'] > 1 ? $item['quantity'].' × ' : '').$item['name'])
                    ->merge(collect($groups)->map(fn (array $group) => 'món tự chọn ('.$group['name'].')'))->implode(' + '),
                'items' => $items, 'groups' => $groups, 'product_ids' => $dishIds->all(),
            ];
        })->filter()->values();
    }

    /**
     * Order lines for one combo in a request: one line per dish, priced as the dish's share of the combo.
     *
     * @param  array<string, mixed>  $line  combo_id, combo_choices, quantity, note
     * @return list<array<string, mixed>>
     */
    public static function expand(array $line, string $place, bool $isDemo): array
    {
        $service = app(ComboService::class);
        abort_unless(DB::table('combo_deals')->where('id', (int) $line['combo_id'])->exists(), 422, 'Combo vừa chọn không còn bán.');
        $combo = $service->findComboOrFail((int) $line['combo_id'], withCost: false);
        $quantity = (int) $line['quantity'];
        $choices = self::choices($line['combo_choices'] ?? []);
        $allowed = collect($combo->choice_groups_list)->flatMap(fn (array $group) => collect($group['options'])
            ->mapWithKeys(fn (array $option) => [self::choiceKey($group['code'], $option) => ['group_code' => $group['code']] + $option]));
        abort_unless(collect($choices)->every(fn (string $key) => $allowed->has($key)), 422, 'Món tự chọn trong combo “'.$combo->name.'” đã thay đổi. Hãy chọn lại combo.');
        $sizes = self::sizes(collect($combo->fixed_items)->pluck('product_id')->merge($allowed->pluck('product_id'))->unique()->all());
        $defaultSize = fn (int $productId): ?int => $sizes->get($productId)?->firstWhere('available', true)?->id;
        $channels = array_values(array_intersect(self::CHANNELS[$place], $combo->channels_list)) ?: self::CHANNELS[$place];

        try {
            $split = $service->validateAndSplitSelection((int) $combo->id, [
                'channel' => $channels[0], 'quantity' => $quantity,
                'fixed_size_overrides' => collect($combo->fixed_items)->mapWithKeys(fn (object $item) => [$item->product_id => $defaultSize($item->product_id)])->filter()->all(),
                'selections' => array_map(fn (string $key) => [
                    'group_code' => $allowed[$key]['group_code'], 'product_id' => $allowed[$key]['product_id'],
                    'product_size_id' => $allowed[$key]['product_size_id'] ?? $defaultSize($allowed[$key]['product_id']),
                ], $choices),
            ]);
        } catch (HttpExceptionInterface $exception) {
            // Stock figures are for the staff; a guest only needs to know the combo cannot be made now.
            abort_if(in_array($place, [self::QR, self::WEB], true) && str_contains($exception->getMessage(), 'tồn kho'), 422, 'Combo “'.$combo->name.'” đang tạm hết nguyên liệu. Hãy chọn món khác nhé.');
            throw $exception;
        }

        $label = [
            'group' => 'Combo', 'value' => $split['combo_name'], 'combo_id' => $split['combo_id'], 'code' => $split['combo_code'],
            'version' => $split['combo_version'], 'quantity' => $quantity, 'choices' => $choices, 'key' => Str::random(12),
        ];
        $rows = [];
        foreach (self::shares($split['kds_tickets'], $split['combo_total'], $quantity) as $index => $shares) {
            $ticket = $split['kds_tickets'][$index];
            [$dish] = OrderItems::price([[
                'product_id' => $ticket['product_id'], 'size_id' => $ticket['product_size_id'], 'quantity' => $ticket['quantity'], 'note' => $line['note'] ?? null,
            ]], $isDemo);
            $dish['options_snapshot'] = json_encode([...json_decode($dish['options_snapshot'], true), $label], JSON_UNESCAPED_UNICODE);
            foreach ($shares as [$units, $unitPrice]) {
                $rows[] = ['quantity' => $units, 'unit_price' => $unitPrice, 'line_total' => $units * $unitPrice] + $dish;
            }
        }

        return $rows;
    }

    /**
     * The combo an order line was sold in, from its saved options, or null for a dish sold on its own. "key" is shared
     * by the lines of the same combo and "quantity" is how many combos were ordered.
     *
     * @return array{value: string, combo_id: int, code: string, version: int, quantity: int, choices: list<string>, key: string}|null
     */
    public static function of(?string $optionsSnapshot): ?array
    {
        if (! str_contains((string) $optionsSnapshot, '"combo_id"')) {
            return null;
        }
        foreach (json_decode((string) $optionsSnapshot, true) ?: [] as $option) {
            if (isset($option['combo_id'], $option['key'])) {
                return $option;
            }
        }

        return null;
    }

    /**
     * The dishes in one combo as text, for example ["2 × Bạc xỉu (M)", "Trà đào"].
     *
     * @param  list<array<string, mixed>>  $rows  lines made by expand()
     * @return list<string>
     */
    public static function dishNames(array $rows, int $quantity): array
    {
        return collect($rows)->groupBy(fn (array $row) => $row['name_snapshot'].($row['size_name_snapshot'] ? ' ('.$row['size_name_snapshot'].')' : ''))
            ->map(fn (Collection $same, string $name) => (($count = intdiv((int) $same->sum('quantity'), $quantity)) > 1 ? $count.' × ' : '').$name)->values()->all();
    }

    /**
     * Whether a guest's combo can still be made and sold as it was priced: same version, still on, dishes still on sale.
     */
    public static function stillOnSale(array $combo, object $item): bool
    {
        $size = $item->product_size_id ? DB::table('product_sizes')->where('id', $item->product_size_id)->where('product_id', $item->product_id)->first() : null;

        return DB::table('combo_deals')->where('id', $combo['combo_id'])->where('active', true)->where('version', $combo['version'])->exists()
            && DB::table('products')->where('id', $item->product_id)->where('available', true)->whereNull('discontinued_at')->exists()
            && ($item->product_size_id ? (bool) $size?->available : true);
    }

    /**
     * Chosen dishes in a steady order, so the same choices always compare equal.
     *
     * @param  array<int, string>  $choices
     * @return list<string>
     */
    public static function choices(array $choices): array
    {
        return collect($choices)->map(fn ($key) => (string) $key)->sort()->values()->all();
    }

    /**
     * @param  array{product_id: int, product_size_id: int|null}  $option
     */
    private static function choiceKey(string $groupCode, array $option): string
    {
        return $groupCode.'|'.$option['product_id'].'|'.($option['product_size_id'] ?? '');
    }

    /**
     * Sizes per product, the one used by default first (same order as every menu).
     *
     * @param  array<int, int>  $productIds
     * @return Collection<int, Collection<int, object>>
     */
    private static function sizes(array $productIds): Collection
    {
        return DB::table('product_sizes')->whereIn('product_id', $productIds)->orderBy('sort_order')->orderBy('price')
            ->get(['id', 'product_id', 'name', 'price', 'available'])->groupBy('product_id');
    }

    /**
     * Name and price of a combo dish in the size it is made in, or null when it cannot be sold now. A combo that leaves
     * the size open is made in the default size.
     *
     * @param  Collection<int, Collection<int, object>>  $sizes
     * @return array{name: string, price: int, size_id: int|null}|null
     */
    private static function dish(?object $product, Collection $sizes, ?int $sizeId): ?array
    {
        if (! $product) {
            return null;
        }
        $productSizes = $sizes->get($product->id, collect());
        if ($productSizes->isEmpty()) {
            return $sizeId === null ? ['name' => $product->name, 'price' => (int) $product->price, 'size_id' => null] : null;
        }
        $onSale = $productSizes->where('available', true);
        $size = $sizeId === null ? $onSale->first() : $onSale->firstWhere('id', $sizeId);

        return $size ? ['name' => $product->name.' ('.$size->name.')', 'price' => (int) $size->price, 'size_id' => (int) $size->id] : null;
    }

    /**
     * What each dish costs inside the combo. Every dish gets its share of the price rounded down to a round amount, and
     * one dish takes the rest, so the lines read well on the receipt and still add up to the combo price.
     *
     * @param  list<array{quantity: int, allocated_price: int}>  $tickets
     * @return list<list<array{0: int, 1: int}>> for each ticket: number of dishes and the price of one
     */
    private static function shares(array $tickets, int $comboTotal, int $quantity): array
    {
        $perCombo = array_map(fn (array $ticket) => intdiv($ticket['quantity'], $quantity), $tickets);
        $prices = array_map(fn (array $ticket) => intdiv($ticket['allocated_price'], $ticket['quantity']), $tickets);
        $step = min($prices) >= 10000 ? 1000 : (min($prices) >= 1000 ? 100 : 1);
        $rest = 0;
        foreach ($tickets as $index => $ticket) {
            // Prefer a dish served once per combo, then the most expensive one.
            if ([$perCombo[$index] === 1, $prices[$index]] > [$perCombo[$rest] === 1, $prices[$rest]]) {
                $rest = $index;
            }
        }
        $left = intdiv($comboTotal, $quantity);
        foreach ($tickets as $index => $ticket) {
            $prices[$index] = intdiv($prices[$index], $step) * $step;
            $left -= $index === $rest ? 0 : $prices[$index] * $perCombo[$index];
        }
        $shares = array_map(fn (array $ticket, int $price) => [[$ticket['quantity'], $price]], $tickets, $prices);
        $odd = $left % $perCombo[$rest];
        $price = intdiv($left, $perCombo[$rest]);
        $shares[$rest] = array_values(array_filter([[($perCombo[$rest] - $odd) * $quantity, $price], [$odd * $quantity, $price + 1]], fn (array $share) => $share[0] > 0));

        return $shares;
    }
}
