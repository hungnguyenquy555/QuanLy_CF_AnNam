<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Validation and creation of order lines shared by QR, counter and takeaway orders.
 */
class OrderItems
{
    /**
     * Validation rules for an order request with its lines. Repeated ids inside one line are refused in price();
     * a "distinct" rule here would also wrongly refuse two lines that share a topping or an option such as "Ít đá".
     *
     * @return array<string, string>
     */
    public static function rules(): array
    {
        return [
            'request_key' => 'required|uuid',
            'items' => 'required|array|min:1|max:30',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.size_id' => 'nullable|integer',
            'items.*.topping_ids' => 'nullable|array|max:5',
            'items.*.topping_ids.*' => 'integer',
            'items.*.option_value_ids' => 'nullable|array|max:10',
            'items.*.option_value_ids.*' => 'integer',
            'items.*.quantity' => 'required|integer|min:1|max:20',
            'items.*.note' => 'nullable|string|max:300',
        ];
    }

    /**
     * Products on sale with their sizes and toppings, as the counter order screen needs them.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function catalog(bool $isDemo): Collection
    {
        $products = DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.available', true)->where('p.is_demo', $isDemo)
            ->orderByRaw('c.sort_order is null')->orderBy('c.sort_order')->orderBy('p.sort_order')->orderBy('p.name')
            ->get(['p.id', 'p.name', 'p.category', 'p.price', 'p.image_path', 'c.icon as category_icon']);
        $configuredSizes = DB::table('product_sizes')->whereIn('product_id', $products->pluck('id'))->orderBy('sort_order')->orderBy('price')->get();
        $sizes = $configuredSizes->where('available', true)->groupBy('product_id');
        $products = $products->reject(fn ($product) => $configuredSizes->contains('product_id', $product->id) && ! isset($sizes[$product->id]))->values();
        $toppings = DB::table('product_toppings')->whereIn('product_id', $products->pluck('id'))->where('available', true)->orderBy('name')->get()->groupBy('product_id');
        $options = self::optionGroups($products->pluck('id'));

        return $products->map(fn ($product) => [
            'id' => $product->id, 'name' => $product->name, 'category' => $product->category, 'price' => $product->price,
            'image' => ProductImage::url($product->image_path), 'icon' => $product->category_icon,
            'sizes' => ($sizes[$product->id] ?? collect())->map(fn ($size) => ['id' => $size->id, 'name' => $size->name, 'price' => $size->price])->values(),
            'toppings' => ($toppings[$product->id] ?? collect())->map(fn ($topping) => ['id' => $topping->id, 'name' => $topping->name, 'price' => $topping->price])->values(),
            'options' => $options->get($product->id, collect()),
        ])->values();
    }

    /**
     * Free option groups (sugar, ice, temperature...) with their available values, keyed by product id.
     *
     * @param  iterable<int, int>  $productIds
     * @return Collection<int, Collection<int, array{id: int, name: string, values: Collection<int, array{id: int, name: string, is_default: bool}>}>>
     */
    public static function optionGroups(iterable $productIds): Collection
    {
        $links = DB::table('product_option_groups as p')->join('option_groups as g', 'g.id', '=', 'p.option_group_id')
            ->whereIn('p.product_id', collect($productIds)->all())->orderBy('g.sort_order')->orderBy('g.id')
            ->get(['p.product_id', 'g.id', 'g.name']);
        $values = DB::table('option_values')->whereIn('option_group_id', $links->pluck('id')->unique())->where('available', true)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'option_group_id', 'name', 'is_default'])->groupBy('option_group_id');

        return $links->filter(fn ($link) => isset($values[$link->id]))->groupBy('product_id')->map(fn ($groups) => $groups->map(fn ($group) => [
            'id' => (int) $group->id,
            'name' => $group->name,
            'values' => $values[$group->id]->map(fn ($value) => ['id' => (int) $value->id, 'name' => $value->name, 'is_default' => (bool) $value->is_default])->values(),
        ])->values());
    }

    /**
     * Short "50% đường · Ít đá" label from an options snapshot.
     */
    public static function optionsLabel(?string $snapshot): string
    {
        return collect(json_decode($snapshot ?? '[]', true) ?: [])->pluck('value')->filter()->implode(' · ');
    }

    /**
     * Insert order lines with server-side prices, rejecting anything no longer on sale.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function insert(int $batchId, array $lines, bool $isDemo): void
    {
        foreach (self::price($lines, $isDemo) as $row) {
            DB::table('order_items')->insert(['order_batch_id' => $batchId] + $row + ['status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Price order lines on the server from what is on sale now, without saving them. Stops the request with the
     * reason when a dish, size, topping or option is no longer on sale.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function price(array $lines, bool $isDemo): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $product = DB::table('products')->where('id', $line['product_id'])->where('available', true)->where('is_demo', $isDemo)->first();
            abort_unless($product, 422, 'Món vừa chọn hiện không còn bán.');
            $sizeId = isset($line['size_id']) ? (int) $line['size_id'] : null;
            $size = $sizeId ? DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $product->id)->where('available', true)->first() : null;
            abort_if($sizeId !== null && ! $size, 422, 'Size đã chọn không còn bán.');
            abort_if($sizeId === null && DB::table('product_sizes')->where('product_id', $product->id)->exists(), 422, 'Vui lòng chọn size.');
            $toppingIds = collect($line['topping_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $toppings = DB::table('product_toppings')->where('product_id', $product->id)->where('available', true)->whereIn('id', $toppingIds)->orderBy('id')->get();
            abort_unless($toppings->count() === count($toppingIds), 422, 'Topping đã chọn không còn bán.');
            $unitPrice = (int) ($size?->price ?? $product->price) + (int) $toppings->sum('price');
            $requestedOptionIds = collect($line['option_value_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $optionsSnapshot = [];
            $matchedOptionIds = [];
            foreach (self::optionGroups([$product->id])->get($product->id, collect()) as $group) {
                $chosen = $group['values']->whereIn('id', $requestedOptionIds);
                abort_if($chosen->count() > 1, 422, 'Chỉ chọn một lựa chọn cho mục '.$group['name'].'.');
                $value = $chosen->first() ?? $group['values']->firstWhere('is_default', true) ?? $group['values']->first();
                $matchedOptionIds = array_merge($matchedOptionIds, $chosen->pluck('id')->all());
                $optionsSnapshot[] = ['group' => $group['name'], 'value' => $value['name']];
            }
            abort_unless(count($matchedOptionIds) === count($requestedOptionIds), 422, 'Tùy chọn đã chọn không còn áp dụng cho món này.');
            $rows[] = [
                'product_id' => $product->id, 'product_size_id' => $size?->id,
                'name_snapshot' => $product->name, 'size_name_snapshot' => $size?->name, 'unit_price' => $unitPrice,
                'topping_ids' => json_encode($toppingIds),
                'toppings_snapshot' => json_encode($toppings->map(fn ($topping) => ['name' => $topping->name, 'price' => $topping->price])->all()),
                'option_value_ids' => json_encode($requestedOptionIds),
                'options_snapshot' => json_encode($optionsSnapshot),
                'quantity' => (int) $line['quantity'], 'line_total' => $unitPrice * (int) $line['quantity'],
                'note' => $line['note'] ?? null,
            ];
        }

        return $rows;
    }
}
