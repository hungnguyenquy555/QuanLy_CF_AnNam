<?php

namespace App\Domains\Pos\Services\B01_PosScreen;

use App\Support\ComboLines;
use App\Support\ProductImage;
use App\Support\TableGroup;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Danh mục, đồ uống, tìm kiếm, bán chạy, khả dụng, hình thức bán và bàn cho màn POS (SRS B01.01..B01.08, B01.10).
 */
final class PosCatalogService
{
    /**
     * B01.01 — Nhóm món đang bán kèm số món còn bán trong nhóm.
     *
     * @return list<array{id: int, name: string, icon: ?string, count: int}>
     */
    public function categories(bool $isDemo = false): array
    {
        $products = $this->loadProducts($isDemo);
        $categories = DB::table('categories')->where('active', true)->orderBy('sort_order')->orderBy('name')->get();

        return $categories->map(fn ($category) => [
            'id' => (int) $category->id,
            'name' => (string) $category->name,
            'icon' => $category->icon,
            'count' => $products->where('category_id', $category->id)->where('sold_out', false)->count(),
        ])->filter(fn (array $category) => $products->where('category_id', $category['id'])->isNotEmpty())->values()->all();
    }

    /**
     * B01.02..B01.04, B01.06 — Danh sách món theo nhóm và từ khóa (có dấu/không dấu, mã SKU).
     * Món hết vẫn hiển thị nhưng đánh dấu `sold_out` để chặn chọn.
     *
     * @return list<array<string, mixed>>
     */
    public function products(?int $categoryId = null, ?string $search = null, bool $isDemo = false, string $channel = 'dine_in', ?int $branchId = null): array
    {
        $products = $this->loadProducts($isDemo, $channel, $branchId);
        if ($categoryId !== null && $categoryId > 0) {
            $products = $products->where('category_id', $categoryId);
        }
        $needle = $this->fold((string) $search);
        if ($needle !== '') {
            $products = $products->filter(fn (array $product) => str_contains($this->fold($product['name']), $needle)
                || str_contains($this->fold((string) $product['sku']), $needle));
        }

        return $products->values()->all();
    }

    /**
     * D04.10 — Combo bán được ngay cho hình thức này; ẩn combo có món đang ngoài mùa hoặc ngoài khung giờ bán.
     *
     * @return list<array<string, mixed>>
     */
    public function combos(bool $isDemo = false, string $channel = 'dine_in'): array
    {
        $combos = ComboLines::catalog(ComboLines::placeOf($channel), $isDemo);
        $products = DB::table('products')->whereIn('id', $combos->pluck('product_ids')->flatten())->get()->keyBy('id');

        return $combos->filter(fn (array $combo) => collect($combo['product_ids'])->every(fn (int $id) => $this->sellability($products[$id])['sellable']))
            ->values()->all();
    }

    /**
     * B01.05 — Món bán chạy 30 ngày gần nhất từ đơn đã xác nhận; chưa có thống kê thì dùng món đánh dấu nổi bật.
     *
     * @return array{source: string, products: list<array<string, mixed>>}
     */
    public function bestSellers(bool $isDemo = false, int $limit = 8): array
    {
        $ranked = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->where('i.created_at', '>=', now()->subDays(30))
            ->groupBy('i.product_id')->orderByDesc(DB::raw('sum(i.quantity)'))->limit($limit * 2)
            ->pluck('i.product_id')->all();

        $products = $this->loadProducts($isDemo)->where('sold_out', false)->keyBy('id');
        if ($ranked !== []) {
            $list = collect($ranked)->map(fn ($id) => $products->get((int) $id))->filter()->take($limit)->values()->all();
            if ($list !== []) {
                return ['source' => 'statistics', 'products' => $list];
            }
        }

        $featured = $products->filter(fn (array $product) => $product['is_featured'])->take($limit)->values()->all();

        return ['source' => $featured === [] ? 'none' : 'configured', 'products' => $featured];
    }

    /**
     * B01.10 — Size, topping và nhóm tùy chọn (đường, đá...) còn bán của một món, kèm phụ thu.
     *
     * @return array<string, mixed>|null
     */
    public function productDetail(int $productId, bool $isDemo = false, string $channel = 'dine_in', ?int $branchId = null): ?array
    {
        $product = $this->loadProducts($isDemo, $channel, $branchId)->firstWhere('id', $productId);
        if (! $product) {
            return null;
        }
        $sizes = DB::table('product_sizes')->where('product_id', $productId)->where('available', true)->orderBy('sort_order')->orderBy('price')->get(['id', 'name', 'price']);
        $toppings = DB::table('product_toppings')->where('product_id', $productId)->where('available', true)->orderBy('name')->get(['id', 'name', 'price']);
        $groups = DB::table('product_option_groups as p')->join('option_groups as g', 'g.id', '=', 'p.option_group_id')
            ->where('p.product_id', $productId)->orderBy('g.sort_order')->orderBy('g.id')->get(['g.id', 'g.name']);
        $values = DB::table('option_values')->whereIn('option_group_id', $groups->pluck('id'))->where('available', true)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'option_group_id', 'name', 'price_delta', 'is_default'])->groupBy('option_group_id');

        return $product + [
            'sizes' => $sizes->map(fn ($size) => ['id' => (int) $size->id, 'name' => $size->name, 'price' => (int) $size->price])->all(),
            'toppings' => $toppings->map(fn ($topping) => ['id' => (int) $topping->id, 'name' => $topping->name, 'price' => (int) $topping->price])->all(),
            'option_groups' => $groups->filter(fn ($group) => isset($values[$group->id]))->map(fn ($group) => [
                'id' => (int) $group->id,
                'name' => $group->name,
                'values' => $values[$group->id]->map(fn ($value) => [
                    'id' => (int) $value->id, 'name' => $value->name, 'price_delta' => (int) $value->price_delta, 'is_default' => (bool) $value->is_default,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * B01.07 — Hình thức bán đang bật. Giao hàng chỉ bật khi có ít nhất một khu vực giao đang hoạt động.
     *
     * @return list<array{code: string, label: string}>
     */
    public function channels(): array
    {
        $channels = [
            ['code' => 'dine_in', 'label' => 'Tại bàn'],
            ['code' => 'takeaway', 'label' => 'Mang đi'],
        ];
        if (DB::table('delivery_zones')->where('active', true)->exists()) {
            $channels[] = ['code' => 'delivery', 'label' => 'Giao hàng'];
        }

        return $channels;
    }

    /**
     * @return list<array{id: int, name: string, fee: int}>
     */
    public function deliveryZones(): array
    {
        return DB::table('delivery_zones')->where('active', true)->orderBy('name')->get(['id', 'name', 'fee'])
            ->map(fn ($zone) => ['id' => (int) $zone->id, 'name' => $zone->name, 'fee' => (int) $zone->fee])->all();
    }

    /**
     * B01.08 — Bàn hợp lệ để gọi món: đang hoạt động, không khóa, không bị lưu trữ; kèm trạng thái phiên.
     *
     * @return list<array<string, mixed>>
     */
    public function tables(int $branchId): array
    {
        $tables = DB::table('cafe_tables as t')->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->whereNull('t.deleted_at')->where('t.active', true)->whereNull('t.locked_at')
            ->where(fn ($query) => $query->whereNull('t.branch_id')->orWhere('t.branch_id', $branchId))
            ->orderByRaw('a.sort_order is null')->orderBy('a.sort_order')->orderBy('t.name')
            ->get(['t.id', 't.name', 't.capacity', 't.is_demo', 'a.name as area_name']);

        return $tables->map(function ($table) {
            $session = TableGroup::openSessionFor((int) $table->id);

            return [
                'id' => (int) $table->id,
                'name' => $table->name,
                'area' => $table->area_name,
                'capacity' => $table->capacity !== null ? (int) $table->capacity : null,
                'is_demo' => (bool) $table->is_demo,
                'status' => $session ? 'serving' : 'free',
            ];
        })->all();
    }

    /**
     * Kiểm tra món có thể chọn ngay bây giờ (còn bán, đúng mùa, đúng khung giờ).
     *
     * @return array{sellable: bool, reason: ?string}
     */
    public function sellability(object $product, ?string $at = null): array
    {
        if (! (bool) $product->available) {
            return ['sellable' => false, 'reason' => $product->sold_out_reason ?: 'Hết món'];
        }
        if (! empty($product->discontinued_at)) {
            return ['sellable' => false, 'reason' => 'Ngừng kinh doanh'];
        }
        $today = ($at ? now()->parse($at) : now())->toDateString();
        if (! empty($product->season_start) && $today < substr((string) $product->season_start, 0, 10)) {
            return ['sellable' => false, 'reason' => 'Chưa đến mùa bán'];
        }
        if (! empty($product->season_end) && $today > substr((string) $product->season_end, 0, 10)) {
            return ['sellable' => false, 'reason' => 'Hết mùa bán'];
        }
        $hours = ! empty($product->sale_hours) ? json_decode((string) $product->sale_hours, true) : null;
        if (is_array($hours) && isset($hours['from'], $hours['to'])) {
            $time = ($at ? now()->parse($at) : now())->format('H:i');
            if ($time < $hours['from'] || $time > $hours['to']) {
                return ['sellable' => false, 'reason' => 'Ngoài khung giờ bán ('.$hours['from'].'–'.$hours['to'].')'];
            }
        }

        return ['sellable' => true, 'reason' => null];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function loadProducts(bool $isDemo, string $channel = 'dine_in', ?int $branchId = null): Collection
    {
        $rows = DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.is_demo', $isDemo)
            ->orderByRaw('c.sort_order is null')->orderBy('c.sort_order')->orderBy('p.sort_order')->orderBy('p.name')
            ->get(['p.*', 'c.name as category_name']);
        $sizes = DB::table('product_sizes')->whereIn('product_id', $rows->pluck('id'))->get()->groupBy('product_id');

        return $rows->reject(fn ($row) => ! empty($row->discontinued_at))->map(function ($row) use ($sizes, $channel, $branchId): array {
            $state = $this->sellability($row);
            $productSizes = $sizes->get($row->id, collect());
            $availableSizes = $productSizes->where('available', true);
            if ($state['sellable'] && $productSizes->isNotEmpty() && $availableSizes->isEmpty()) {
                $state = ['sellable' => false, 'reason' => 'Hết size'];
            }
            $price = $availableSizes->isNotEmpty() ? (int) $availableSizes->min('price') : $this->channelPrice($row, $channel, $branchId);

            return [
                'id' => (int) $row->id,
                'sku' => $row->sku,
                'name' => (string) $row->name,
                'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
                'category' => $row->category_name ?: $row->category,
                'price' => $price,
                'from_price' => $availableSizes->count() > 1,
                'image' => ProductImage::url($row->image_path),
                'is_featured' => (bool) ($row->is_featured ?? false),
                'sold_out' => ! $state['sellable'],
                'sold_out_reason' => $state['reason'],
            ];
        })->values();
    }

    private function channelPrice(object $row, string $channel, ?int $branchId): int
    {
        if ($branchId !== null && ! empty($row->branch_prices)) {
            $map = json_decode((string) $row->branch_prices, true) ?: [];
            if (isset($map[(string) $branchId])) {
                return max(0, (int) $map[(string) $branchId]);
            }
        }
        if (! empty($row->channel_prices)) {
            $map = json_decode((string) $row->channel_prices, true) ?: [];
            if (isset($map[$channel])) {
                return max(0, (int) $map[$channel]);
            }
        }

        return (int) $row->price;
    }

    private function fold(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }
}
