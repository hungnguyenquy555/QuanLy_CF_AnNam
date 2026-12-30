<?php

namespace App\Domains\Management\Services\D02_Product;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Support\ProductImage;
use App\Support\Stock;
use App\Support\StockLots;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Core Product Catalog Service for Module D02 (D02.01..D02.29).
 * Enforces integer VND money rules, non-retroactive price histories,
 * separation between manual availability and BOM stock availability, and audit trail.
 */
final class ProductCatalogService
{
    public const CHANNELS = [
        'dine_in' => 'Tại quán',
        'takeaway' => 'Mang đi',
        'delivery' => 'Giao hàng (Delivery)',
    ];

    /**
     * List products with filters, counts, BOM stock status and optional cost/margin.
     *
     * @param  array{q?: ?string, category_id?: ?int, status?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function listProducts(array $filters = [], bool $withCost = false): array
    {
        $categories = DB::table('categories')->orderBy('sort_order')->orderBy('name')->get();
        $categoryCounts = DB::table('products')
            ->selectRaw('category_id, count(*) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        $query = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id');

        if (! empty($filters['q'])) {
            $needle = trim((string) $filters['q']);
            $query->where(function ($sub) use ($needle): void {
                $sub->where('p.name', 'like', '%'.$needle.'%')
                    ->orWhere('p.sku', 'like', '%'.$needle.'%');
            });
        }

        if (! empty($filters['category_id'])) {
            $query->where('p.category_id', (int) $filters['category_id']);
        }

        $status = $filters['status'] ?? null;
        if ($status === 'available') {
            $query->where('p.available', true)->whereNull('p.discontinued_at');
        } elseif ($status === 'sold_out') {
            $query->where('p.available', false)->whereNull('p.discontinued_at');
        } elseif ($status === 'draft') {
            $query->where('p.available', false)
                ->whereNull('p.discontinued_at')
                ->where('p.sold_out_reason', 'Bản nháp');
        } elseif ($status === 'discontinued') {
            $query->whereNotNull('p.discontinued_at');
        } elseif ($status === 'featured') {
            $query->where('p.is_featured', true)->whereNull('p.discontinued_at');
        } elseif ($status === 'new') {
            $query->whereNotNull('p.new_until')->where('p.new_until', '>=', now()->toDateString());
        } elseif ($status === 'seasonal') {
            $query->where(function ($sub): void {
                $sub->whereNotNull('p.season_start')->orWhereNotNull('p.season_end');
            });
        }

        $products = $query
            ->select('p.*', 'c.icon as category_icon')
            ->orderByRaw('c.sort_order is null')
            ->orderBy('c.sort_order')
            ->orderBy('p.sort_order')
            ->orderBy('p.name')
            ->get();

        $productIds = $products->pluck('id')->all();
        $sizeCounts = $productIds === [] ? collect() : DB::table('product_sizes')->whereIntegerInRaw('product_id', $productIds)->selectRaw('product_id, count(*) as total')->groupBy('product_id')->pluck('total', 'product_id');
        $imageCounts = $productIds === [] ? collect() : DB::table('product_images')->whereIntegerInRaw('product_id', $productIds)->selectRaw('product_id, count(*) as total')->groupBy('product_id')->pluck('total', 'product_id');
        $orderItemCounts = $productIds === [] ? collect() : DB::table('order_items')->whereIntegerInRaw('product_id', $productIds)->selectRaw('product_id, count(*) as total')->groupBy('product_id')->pluck('total', 'product_id');

        $soldCosts = $withCost ? $this->soldCosts($productIds) : null;
        $context = $this->bomContext($productIds);
        if ($withCost) {
            $context['products'] = $products->keyBy('id');
            $context['sizes'] = DB::table('product_sizes')->whereIntegerInRaw('product_id', $productIds)->orderBy('sort_order')->get()->groupBy('product_id');
        }

        $bomMap = [];
        $costMap = [];
        foreach ($products as $product) {
            $pid = (int) $product->id;
            $bomMap[$pid] = $this->checkBomAvailability($pid, context: $context);
            if ($withCost) {
                $costMap[$pid] = $this->calculateCostAndMargin($pid, $soldCosts, $context);
            }
        }

        return [
            'products' => $products,
            'categories' => $categories,
            'categoryCounts' => $categoryCounts,
            'sizeCounts' => $sizeCounts,
            'imageCounts' => $imageCounts,
            'orderItemCounts' => $orderItemCounts,
            'bomMap' => $bomMap,
            'costMap' => $costMap,
            'totalProducts' => DB::table('products')->count(),
            'stations' => DB::table('kitchen_stations')->where('active', true)->orderBy('name')->get(),
        ];
    }

    /**
     * Full detail for product edit page.
     *
     * @return array<string, mixed>
     */
    public function getProductDetail(int $id, bool $withCost = false): array
    {
        $product = DB::table('products')->find($id);
        abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

        $categories = DB::table('categories')->orderBy('sort_order')->orderBy('name')->get();
        $sizes = DB::table('product_sizes')->where('product_id', $id)->orderBy('sort_order')->orderBy('price')->get();
        $images = DB::table('product_images')->where('product_id', $id)->orderBy('sort_order')->orderBy('id')->get();
        $priceHistories = DB::table('product_price_histories as h')
            ->leftJoin('users as u', 'u.id', '=', 'h.changed_by')
            ->leftJoin('product_sizes as s', 's.id', '=', 'h.product_size_id')
            ->where('h.product_id', $id)
            ->orderByDesc('h.id')
            ->get(['h.*', 'u.name as changed_by_name', 's.name as size_name']);

        $recipes = DB::table('product_recipes as r')
            ->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->leftJoin('product_sizes as s', 's.id', '=', 'r.product_size_id')
            ->where('r.product_id', $id)
            ->select('r.*', 'i.name as ingredient_name', 'i.unit', 'i.stock_milli', 'i.reserved_milli', 's.name as size_name')
            ->orderBy('s.sort_order')
            ->orderBy('i.name')
            ->get();

        $recipeVersions = DB::table('recipe_versions')
            ->where('product_id', $id)
            ->orderByDesc('version')
            ->get();

        $stations = DB::table('kitchen_stations')->where('active', true)->orderBy('name')->get();

        $relatedIds = array_values(array_filter(
            array_map('intval', json_decode((string) ($product->related_product_ids ?? '[]'), true) ?: []),
            fn (int $rid): bool => $rid > 0 && $rid !== $id
        ));

        $candidateRelated = DB::table('products')
            ->where('id', '!=', $id)
            ->whereNull('discontinued_at')
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'price', 'available']);

        $relatedProducts = $relatedIds === []
            ? collect()
            : DB::table('products')
                ->whereIntegerInRaw('id', $relatedIds)
                ->whereNull('discontinued_at')
                ->orderBy('name')
                ->get(['id', 'sku', 'name', 'price', 'available', 'image_path']);

        $bomStatus = $this->checkBomAvailability($id);
        $sizeBomStatus = [];
        foreach ($sizes as $size) {
            $sizeBomStatus[(int) $size->id] = $this->checkBomAvailability($id, (int) $size->id);
        }

        $sellability = $this->isSellableNow($product);
        $hasOrders = DB::table('order_items')->where('product_id', $id)->exists();
        $costAnalysis = $withCost ? $this->calculateCostAndMargin($id) : null;

        return [
            'product' => $product,
            'categories' => $categories,
            'sizes' => $sizes,
            'images' => $images,
            'priceHistories' => $priceHistories,
            'recipes' => $recipes,
            'recipeVersions' => $recipeVersions,
            'stations' => $stations,
            'relatedIds' => $relatedProducts->pluck('id')->all(),
            'relatedProducts' => $relatedProducts,
            'candidateRelated' => $candidateRelated,
            'bomStatus' => $bomStatus,
            'sizeBomStatus' => $sizeBomStatus,
            'sellability' => $sellability,
            'hasOrders' => $hasOrders,
            'costAnalysis' => $costAnalysis,
            'channelPrices' => json_decode((string) ($product->channel_prices ?? '{}'), true) ?: [],
            'saleHours' => json_decode((string) ($product->sale_hours ?? '{}'), true) ?: [],
        ];
    }

    /**
     * D02.01: Create a new product (defaults to draft status unless publish requested).
     *
     * @param  array<string, mixed>  $data
     */
    public function createProduct(array $data, ?UploadedFile $image = null, ?int $actorId = null): int
    {
        $actorId ??= Auth::guard('web')->id();
        $idempotencyKey = isset($data['idempotency_key']) ? trim((string) $data['idempotency_key']) : '';

        $execute = function () use ($data, $image, $actorId): array {
            $category = DB::table('categories')->find((int) $data['category_id']);
            abort_unless($category !== null, 422, 'Danh mục không tồn tại.');

            $sku = $this->normalizeSku($data['sku'] ?? null);
            if ($sku === null) {
                $sku = $this->generateUniqueSku();
            } else {
                abort_if(DB::table('products')->where('sku', $sku)->exists(), 422, 'Mã SKU đã tồn tại.');
            }

            $status = (string) ($data['status'] ?? 'draft');
            $isPublished = $status === 'published';
            $price = max(0, (int) $data['price']);
            $imagePath = $image ? ProductImage::store($image) : null;
            $sortOrder = isset($data['sort_order']) ? max(0, (int) $data['sort_order']) : ((int) DB::table('products')->max('sort_order') + 1);

            $saleHours = $this->normalizeSaleHours($data['sale_hours'] ?? []);
            $channelPrices = $this->normalizeChannelPrices($data['channel_prices'] ?? []);

            $insert = [
                'sku' => $sku,
                'category_id' => (int) $category->id,
                'category' => $category->name,
                'name' => trim((string) $data['name']),
                'short_description' => $this->cleanText($data['short_description'] ?? null, 255),
                'description' => $this->sanitizeDescription($data['description'] ?? null),
                'ingredients' => $this->cleanText($data['ingredients'] ?? null, 500),
                'allergens' => $this->cleanText($data['allergens'] ?? null, 255),
                'price' => $price,
                'available' => $isPublished,
                'sold_out_reason' => $isPublished ? null : 'Bản nháp',
                'is_featured' => ! empty($data['is_featured']),
                'new_until' => ! empty($data['new_until']) ? (string) $data['new_until'] : null,
                'season_start' => ! empty($data['season_start']) ? (string) $data['season_start'] : null,
                'season_end' => ! empty($data['season_end']) ? (string) $data['season_end'] : null,
                'sale_hours' => $saleHours !== [] ? json_encode($saleHours, JSON_UNESCAPED_UNICODE) : null,
                'channel_prices' => $channelPrices !== [] ? json_encode($channelPrices, JSON_UNESCAPED_UNICODE) : null,
                'station_code' => $this->cleanText($data['station_code'] ?? null, 30),
                'image_path' => $imagePath,
                'sort_order' => $sortOrder,
                'is_demo' => false,
                'discontinued_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $id = (int) DB::table('products')->insertGetId($insert);

            if ($imagePath !== null) {
                DB::table('product_images')->insert([
                    'product_id' => $id,
                    'path' => $imagePath,
                    'alt_text' => $this->cleanText($data['image_alt'] ?? $insert['name'], 160),
                    'sort_order' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd02.product.created',
                'product',
                $id,
                ['sku' => $sku, 'name' => $insert['name'], 'price' => $price, 'status' => $status],
                null,
                $insert,
                null,
                null,
                $actorId
            );

            return ['resource_type' => 'product', 'resource_id' => $id];
        };

        if ($idempotencyKey !== '') {
            $payload = $data;
            unset($payload['image'], $payload['_token'], $payload['idempotency_key']);
            $result = IdempotencyService::run('d02.product.create', $idempotencyKey, $payload, $execute, $actorId);

            return (int) $result['resource_id'];
        }

        $result = DB::transaction($execute);

        return (int) $result['resource_id'];
    }

    /**
     * D02.02, D02.05..D02.09, D02.11..D02.13, D02.15, D02.19..D02.23, D02.25, D02.27, D02.28:
     * Update product attributes, record price history without altering old order_items.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateProduct(
        int $id,
        array $data,
        ?UploadedFile $image = null,
        bool $removeImage = false,
        ?int $actorId = null
    ): void {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($id, $data, $image, $removeImage, $actorId): void {
            $product = DB::table('products')->where('id', $id)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $category = DB::table('categories')->find((int) $data['category_id']);
            abort_unless($category !== null, 422, 'Danh mục không tồn tại.');

            $sku = $this->normalizeSku($data['sku'] ?? $product->sku);
            if ($sku === null) {
                $sku = $product->sku ?: $this->generateUniqueSku();
            } else {
                $conflict = DB::table('products')->where('sku', $sku)->where('id', '!=', $id)->exists();
                abort_if($conflict, 422, 'Mã SKU đã được sử dụng bởi sản phẩm khác.');
            }

            $available = (bool) ($data['available'] ?? false);
            if ($available && $product->discontinued_at !== null) {
                abort(422, 'Sản phẩm đã ngừng kinh doanh. Vui lòng khôi phục trước khi mở bán lại.');
            }

            $newPrice = max(0, (int) $data['price']);
            $oldPrice = (int) $product->price;

            $existingSaleHours = json_decode((string) ($product->sale_hours ?? '{}'), true) ?: [];
            $saleHours = $this->normalizeSaleHours($data['sale_hours'] ?? $existingSaleHours);
            if (! $available && ! empty($data['sold_out_until'])) {
                $saleHours['sold_out_until'] = (string) $data['sold_out_until'];
            } elseif ($available) {
                unset($saleHours['sold_out_until']);
            }

            $channelPrices = array_key_exists('channel_prices', $data)
                ? $this->normalizeChannelPrices($data['channel_prices'] ?? [])
                : (json_decode((string) ($product->channel_prices ?? '{}'), true) ?: []);

            $relatedIds = array_key_exists('related_product_ids', $data)
                ? $this->filterRelatedIds($id, (array) ($data['related_product_ids'] ?? []))
                : (json_decode((string) ($product->related_product_ids ?? '[]'), true) ?: []);

            $soldOutReason = $available
                ? null
                : ($this->cleanText($data['sold_out_reason'] ?? null, 255) ?? ($product->sold_out_reason ?: 'Tạm hết món'));

            $update = [
                'sku' => $sku,
                'category_id' => (int) $category->id,
                'category' => $category->name,
                'name' => trim((string) $data['name']),
                'short_description' => $this->cleanText($data['short_description'] ?? null, 255),
                'description' => $this->sanitizeDescription($data['description'] ?? null),
                'ingredients' => $this->cleanText($data['ingredients'] ?? null, 500),
                'allergens' => $this->cleanText($data['allergens'] ?? null, 255),
                'price' => $newPrice,
                'available' => $available,
                'sold_out_reason' => $soldOutReason,
                'is_featured' => ! empty($data['is_featured']),
                'new_until' => ! empty($data['new_until']) ? (string) $data['new_until'] : null,
                'season_start' => ! empty($data['season_start']) ? (string) $data['season_start'] : null,
                'season_end' => ! empty($data['season_end']) ? (string) $data['season_end'] : null,
                'sale_hours' => $saleHours !== [] ? json_encode($saleHours, JSON_UNESCAPED_UNICODE) : null,
                'channel_prices' => $channelPrices !== [] ? json_encode($channelPrices, JSON_UNESCAPED_UNICODE) : null,
                'related_product_ids' => $relatedIds !== [] ? json_encode($relatedIds) : null,
                'station_code' => $this->cleanText($data['station_code'] ?? null, 30),
                'sort_order' => isset($data['sort_order']) ? max(0, (int) $data['sort_order']) : (int) $product->sort_order,
                'updated_at' => now(),
            ];

            if ($image !== null) {
                $newPath = ProductImage::store($image);
                $this->forgetImageIfUnreferenced($product->image_path, $id);
                $update['image_path'] = $newPath;
            } elseif ($removeImage) {
                $this->forgetImageIfUnreferenced($product->image_path, $id);
                $update['image_path'] = null;
            }

            DB::table('products')->where('id', $id)->update($update);

            if ($newPrice !== $oldPrice) {
                $this->recordPriceHistory(
                    $id,
                    null,
                    $oldPrice,
                    $newPrice,
                    $this->cleanText($data['price_change_reason'] ?? 'Cập nhật giá bán', 255),
                    $actorId,
                    $data['effective_at'] ?? null
                );
            }

            AuditService::record(
                'd02.product.updated',
                'product',
                $id,
                ['changes' => AuditService::diff($product, $update)],
                (array) $product,
                $update,
                $this->cleanText($data['price_change_reason'] ?? null, 255),
                null,
                $actorId
            );
        });
    }

    /**
     * D02.02: Publish a draft or sold-out non-discontinued product.
     */
    public function publishProduct(int $id, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();
        DB::transaction(function () use ($id, $actorId): void {
            $product = DB::table('products')->where('id', $id)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');
            abort_if($product->discontinued_at !== null, 422, 'Sản phẩm đã ngừng kinh doanh, không thể xuất bản.');

            DB::table('products')->where('id', $id)->update([
                'available' => true,
                'sold_out_reason' => null,
                'updated_at' => now(),
            ]);

            AuditService::record('d02.product.published', 'product', $id, ['sku' => $product->sku, 'name' => $product->name], null, null, null, null, $actorId);
        });
    }

    /**
     * D02.03: Duplicate a product as a new draft with a fresh SKU and no history/orders copied.
     */
    public function duplicateProduct(int $id, ?string $newSku = null, ?int $actorId = null): int
    {
        $actorId ??= Auth::guard('web')->id();

        return DB::transaction(function () use ($id, $newSku, $actorId): int {
            $source = DB::table('products')->find($id);
            abort_unless($source !== null, 404, 'Không tìm thấy sản phẩm nguồn.');

            $sku = $this->normalizeSku($newSku);
            if ($sku === null) {
                $sku = $this->generateUniqueSku();
            } else {
                abort_if(DB::table('products')->where('sku', $sku)->exists(), 422, 'Mã SKU mới đã tồn tại.');
            }

            $copyName = Str::limit(trim($source->name).' (Bản sao)', 120, '');

            $newId = (int) DB::table('products')->insertGetId([
                'sku' => $sku,
                'category_id' => $source->category_id,
                'category' => $source->category,
                'name' => $copyName,
                'short_description' => $source->short_description,
                'description' => $source->description,
                'ingredients' => $source->ingredients,
                'allergens' => $source->allergens,
                'price' => (int) $source->price,
                'available' => false,
                'sold_out_reason' => 'Bản nháp',
                'is_featured' => false,
                'new_until' => null,
                'season_start' => $source->season_start,
                'season_end' => $source->season_end,
                'sale_hours' => $source->sale_hours,
                'channel_prices' => $source->channel_prices,
                'branch_prices' => null,
                'related_product_ids' => $source->related_product_ids,
                'station_code' => $source->station_code,
                'image_path' => null,
                'sort_order' => (int) DB::table('products')->max('sort_order') + 1,
                'is_demo' => false,
                'discontinued_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sizes = DB::table('product_sizes')->where('product_id', $id)->orderBy('sort_order')->get();
            foreach ($sizes as $size) {
                DB::table('product_sizes')->insert([
                    'product_id' => $newId,
                    'name' => $size->name,
                    'price' => (int) $size->price,
                    'available' => (bool) $size->available,
                    'sort_order' => (int) $size->sort_order,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd02.product.duplicated',
                'product',
                $newId,
                ['source_product_id' => $id, 'new_sku' => $sku],
                null,
                ['id' => $newId, 'sku' => $sku, 'name' => $copyName],
                null,
                null,
                $actorId
            );

            return $newId;
        });
    }

    /**
     * D02.04: Discontinue a product (preserve order references, disable new sales).
     */
    public function discontinueProduct(int $id, ?string $reason = null, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();
        DB::transaction(function () use ($id, $reason, $actorId): void {
            $product = DB::table('products')->where('id', $id)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $cleanReason = $this->cleanText($reason, 255) ?: 'Ngừng kinh doanh';
            DB::table('products')->where('id', $id)->update([
                'discontinued_at' => $product->discontinued_at ?? now(),
                'available' => false,
                'sold_out_reason' => $cleanReason,
                'is_featured' => false,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd02.product.discontinued',
                'product',
                $id,
                ['sku' => $product->sku, 'name' => $product->name],
                ['available' => $product->available, 'discontinued_at' => $product->discontinued_at],
                ['available' => false, 'sold_out_reason' => $cleanReason],
                $cleanReason,
                null,
                $actorId
            );
        });
    }

    /**
     * Restore a discontinued product back into draft state.
     */
    public function restoreProduct(int $id, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();
        DB::transaction(function () use ($id, $actorId): void {
            $product = DB::table('products')->where('id', $id)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            DB::table('products')->where('id', $id)->update([
                'discontinued_at' => null,
                'available' => false,
                'sold_out_reason' => 'Bản nháp',
                'updated_at' => now(),
            ]);

            AuditService::record('d02.product.restored', 'product', $id, ['sku' => $product->sku], null, null, null, null, $actorId);
        });
    }

    /**
     * D02.04 / BR-04: Hard delete is strictly blocked if product has order history or combo usage.
     */
    public function deleteProduct(int $id, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();
        $filesToForget = DB::transaction(function () use ($id, $actorId): array {
            $product = DB::table('products')->where('id', $id)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $hasOrders = DB::table('order_items')->where('product_id', $id)->exists();
            $hasCombos = DB::table('combo_items')->where('product_id', $id)->exists();
            $hasPriceHistory = DB::table('product_price_histories')->where('product_id', $id)->exists();
            abort_if(
                $hasOrders || $hasCombos || $hasPriceHistory,
                409,
                'Sản phẩm đã có lịch sử đơn hàng, lịch sử giá hoặc nằm trong combo, không thể xóa cứng. Vui lòng dùng Ngừng kinh doanh.'
            );

            $galleryPaths = DB::table('product_images')->where('product_id', $id)->pluck('path')->all();
            if ($product->image_path) {
                $galleryPaths[] = $product->image_path;
            }

            DB::table('products')->where('id', $id)->delete();

            AuditService::record(
                'd02.product.deleted',
                'product',
                $id,
                ['sku' => $product->sku, 'name' => $product->name],
                (array) $product,
                null,
                null,
                null,
                $actorId
            );

            return array_values(array_unique($galleryPaths));
        });

        // Files are removed only after the DB delete has committed, so a rollback never loses images.
        foreach ($filesToForget as $path) {
            ProductImage::forget($path);
        }
    }

    /**
     * D02.23: Toggle manual sold-out / available status with optional reason and time limit.
     */
    public function toggleAvailability(
        int $id,
        bool $available,
        ?string $reason = null,
        ?string $until = null,
        ?int $actorId = null
    ): void {
        $actorId ??= Auth::guard('web')->id();
        DB::transaction(function () use ($id, $available, $reason, $until, $actorId): void {
            $product = DB::table('products')->where('id', $id)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');
            if ($available && $product->discontinued_at !== null) {
                abort(422, 'Sản phẩm đã ngừng kinh doanh, không thể mở bán.');
            }

            $saleHours = json_decode((string) ($product->sale_hours ?? '{}'), true) ?: [];
            if (! $available && $until !== null && trim($until) !== '') {
                $saleHours['sold_out_until'] = trim($until);
            } else {
                unset($saleHours['sold_out_until']);
            }

            $soldOutReason = $available ? null : ($this->cleanText($reason, 255) ?: 'Tạm hết món');

            DB::table('products')->where('id', $id)->update([
                'available' => $available,
                'sold_out_reason' => $soldOutReason,
                'sale_hours' => $saleHours !== [] ? json_encode($saleHours, JSON_UNESCAPED_UNICODE) : null,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd02.product.availability_toggled',
                'product',
                $id,
                ['available' => $available, 'sold_out_reason' => $soldOutReason, 'sold_out_until' => $until],
                ['available' => (bool) $product->available, 'sold_out_reason' => $product->sold_out_reason],
                ['available' => $available, 'sold_out_reason' => $soldOutReason],
                $soldOutReason,
                null,
                $actorId
            );
        });
    }

    /**
     * D02.14 & D02.28: Save product sizes (absolute price or delta vs base price) and record price histories.
     *
     * @param  array<int, array<string, mixed>>  $sizes
     */
    public function saveSizes(int $productId, array $sizes, ?string $reason = null, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();
        DB::transaction(function () use ($productId, $sizes, $reason, $actorId): void {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $seenNames = [];
            foreach ($sizes as $idx => $row) {
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $lower = mb_strtolower($name);
                abort_if(isset($seenNames[$lower]), 422, 'Tên size bị trùng: '.$name);
                $seenNames[$lower] = true;

                $mode = (string) ($row['price_mode'] ?? 'absolute');
                if ($mode === 'delta') {
                    $deltaRaw = $row['price_delta'] ?? null;
                    if ($deltaRaw === null || $deltaRaw === '') {
                        $deltaRaw = $row['price'] ?? 0;
                    }
                    $delta = (int) $deltaRaw;
                    $price = (int) $product->price + $delta;
                    abort_if($price < 0, 422, 'Giá size sau chênh lệch không được âm.');
                } else {
                    $rawPrice = $row['price'] ?? null;
                    abort_if($rawPrice === null || $rawPrice === '', 422, 'Vui lòng nhập giá bán cho size '.$name.'.');
                    $price = (int) $rawPrice;
                    abort_if($price < 0, 422, 'Giá size không được âm.');
                }

                $sizeId = isset($row['id']) && (int) $row['id'] > 0 ? (int) $row['id'] : null;
                $available = array_key_exists('available', $row) ? (bool) $row['available'] : true;
                $sortOrder = isset($row['sort_order']) ? max(0, (int) $row['sort_order']) : ($idx + 1);

                if ($sizeId !== null) {
                    $existing = DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $productId)->first();
                    abort_unless($existing !== null, 404, 'Không tìm thấy size cần cập nhật.');

                    DB::table('product_sizes')->where('id', $sizeId)->update([
                        'name' => $name,
                        'price' => $price,
                        'available' => $available,
                        'sort_order' => $sortOrder,
                        'updated_at' => now(),
                    ]);

                    if ((int) $existing->price !== $price) {
                        $this->recordPriceHistory(
                            $productId,
                            $sizeId,
                            (int) $existing->price,
                            $price,
                            $this->cleanText($reason ?: 'Cập nhật giá size '.$name, 255),
                            $actorId
                        );
                    }
                } else {
                    $conflict = DB::table('product_sizes')->where('product_id', $productId)->where('name', $name)->exists();
                    abort_if($conflict, 422, 'Size '.$name.' đã tồn tại trên sản phẩm này.');

                    $newSizeId = (int) DB::table('product_sizes')->insertGetId([
                        'product_id' => $productId,
                        'name' => $name,
                        'price' => $price,
                        'available' => $available,
                        'sort_order' => $sortOrder,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    AuditService::record('d02.size.created', 'product_size', $newSizeId, ['product_id' => $productId, 'name' => $name, 'price' => $price], null, null, null, null, $actorId);
                }
            }

            AuditService::record('d02.sizes.updated', 'product', $productId, ['count' => count($seenNames)], null, null, $reason, null, $actorId);
        });
    }

    /**
     * D02.15: Save channel price overrides (dine_in, takeaway, delivery).
     *
     * @param  array<string, mixed>  $channels
     */
    public function saveChannelPrices(int $productId, array $channels, ?int $actorId = null): void
    {
        $actorId ??= Auth::guard('web')->id();
        DB::transaction(function () use ($productId, $channels, $actorId): void {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $normalized = $this->normalizeChannelPrices($channels);
            DB::table('products')->where('id', $productId)->update([
                'channel_prices' => $normalized !== [] ? json_encode($normalized, JSON_UNESCAPED_UNICODE) : null,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd02.channel_prices.updated',
                'product',
                $productId,
                ['channel_prices' => $normalized],
                ['channel_prices' => json_decode((string) ($product->channel_prices ?? '{}'), true)],
                ['channel_prices' => $normalized],
                null,
                null,
                $actorId
            );
        });
    }

    /**
     * D02.13..D02.16: Server-side effective price resolution with priority:
     * Size price (if sizeId given) -> Branch override (D02.16 fallback) -> Channel override -> Base price.
     */
    public function resolveEffectivePrice(
        object $product,
        ?int $sizeId = null,
        string $channel = 'dine_in',
        ?int $branchId = null
    ): int {
        if ($sizeId !== null) {
            $size = DB::table('product_sizes')
                ->where('id', $sizeId)
                ->where('product_id', $product->id)
                ->first();
            if ($size) {
                return max(0, (int) $size->price);
            }
        }

        if ($branchId !== null && ! empty($product->branch_prices)) {
            $branchMap = json_decode((string) $product->branch_prices, true) ?: [];
            if (isset($branchMap[(string) $branchId]) && $branchMap[(string) $branchId] !== '') {
                return max(0, (int) $branchMap[(string) $branchId]);
            }
        }

        $normalizedChannel = $channel === 'pickup' ? 'takeaway' : $channel;
        if (! empty($product->channel_prices)) {
            $channelMap = json_decode((string) $product->channel_prices, true) ?: [];
            if (isset($channelMap[$normalizedChannel]) && $channelMap[$normalizedChannel] !== '') {
                return max(0, (int) $channelMap[$normalizedChannel]);
            }
            if ($normalizedChannel === 'takeaway' && isset($channelMap['pickup']) && $channelMap['pickup'] !== '') {
                return max(0, (int) $channelMap['pickup']);
            }
        }

        return max(0, (int) $product->price);
    }

    /**
     * D02.17 & D02.18: Calculate estimated BOM cost, actual historical COGS (or null if none),
     * gross profit (VND int) and gross margin (%) using bcmath (no floating point for VND).
     *
     * @param  Collection<int, object>|null  $soldCosts  result of soldCosts() when a list already has it
     * @param  array<string, mixed>|null  $context  result of bomContext() plus the products and sizes of a list
     * @return array<string, mixed>
     */
    public function calculateCostAndMargin(int $productId, ?Collection $soldCosts = null, ?array $context = null): array
    {
        $product = isset($context['products']) ? $context['products']->get($productId) : DB::table('products')->find($productId);
        abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

        $context ??= $this->bomContext([$productId]);
        $lines = $context['lines']->get($productId, collect());
        $hasRecipe = $lines->isNotEmpty();
        $estimatedCost = $hasRecipe ? Stock::estimatedCost($productId, null, [], $lines, $context['ingredients']) : null;
        $price = (int) $product->price;

        $grossProfit = $estimatedCost !== null ? ($price - $estimatedCost) : null;
        $grossMarginPct = ($estimatedCost !== null && $price > 0)
            ? bcdiv(bcmul((string) ($price - $estimatedCost), '100', 4), (string) $price, 1)
            : null;

        $actualQuery = ($soldCosts ?? $this->soldCosts([$productId]))->get($productId);

        $actualAvgCost = ($actualQuery && (int) $actualQuery->total_qty > 0)
            ? (int) bcdiv((string) $actualQuery->total_cogs, (string) $actualQuery->total_qty, 0)
            : null;

        $sizes = isset($context['sizes'])
            ? $context['sizes']->get($productId, collect())
            : DB::table('product_sizes')->where('product_id', $productId)->orderBy('sort_order')->get();
        $sizeMetrics = [];
        foreach ($sizes as $size) {
            $sizeCost = $hasRecipe ? Stock::estimatedCost($productId, (int) $size->id, [], $lines, $context['ingredients']) : null;
            $sizePrice = (int) $size->price;
            $sizeProfit = $sizeCost !== null ? ($sizePrice - $sizeCost) : null;
            $sizeMargin = ($sizeCost !== null && $sizePrice > 0)
                ? bcdiv(bcmul((string) ($sizePrice - $sizeCost), '100', 4), (string) $sizePrice, 1)
                : null;

            $sizeMetrics[] = [
                'id' => (int) $size->id,
                'name' => $size->name,
                'price' => $sizePrice,
                'estimated_cost' => $sizeCost,
                'gross_profit' => $sizeProfit,
                'gross_margin_pct' => $sizeMargin,
            ];
        }

        return [
            'product_id' => $productId,
            'price' => $price,
            'has_recipe' => $hasRecipe,
            'estimated_cost' => $estimatedCost,
            'actual_avg_cost' => $actualAvgCost,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'sizes' => $sizeMetrics,
        ];
    }

    /**
     * Cost of what was really sold, per product (total_cogs, total_qty).
     *
     * @param  list<int>  $productIds
     * @return Collection<int, object>
     */
    private function soldCosts(array $productIds): Collection
    {
        return DB::table('order_items')
            ->whereIntegerInRaw('product_id', $productIds)
            ->where('cogs_amount', '>', 0)
            ->selectRaw('product_id, sum(cogs_amount) as total_cogs, sum(quantity) as total_qty')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Recipe lines, their ingredients and the usable lots of many dishes, read once for a whole list.
     *
     * @param  list<int>  $productIds
     * @return array{lines: Collection<int, Collection<int, object>>, ingredients: Collection<int, object>, usable: array<int, int>}
     */
    private function bomContext(array $productIds): array
    {
        $lines = DB::table('product_recipes')->whereIntegerInRaw('product_id', $productIds)->get();
        if ($lines->isEmpty()) {
            return ['lines' => collect(), 'ingredients' => collect(), 'usable' => []];
        }
        $ingredientIds = $lines->pluck('ingredient_id')->unique()->values()->all();

        return [
            'lines' => $lines->groupBy('product_id'),
            'ingredients' => DB::table('ingredients')->whereIntegerInRaw('id', $ingredientIds)->get()->keyBy('id'),
            'usable' => DB::table('warehouses')->where('active', true)->exists() ? StockLots::usableByIngredient($ingredientIds) : [],
        ];
    }

    /**
     * D02.24: Compute dynamic BOM ingredient availability for a product/size/quantity.
     *
     * @param  array<string, mixed>|null  $context  result of bomContext() when a list already has it
     * @return array{has_recipe: bool, available: bool, max_servable: ?int, missing: list<array<string, mixed>>}
     */
    public function checkBomAvailability(int $productId, ?int $sizeId = null, int $quantity = 1, ?array $context = null): array
    {
        $qty = max(1, $quantity);
        $context ??= $this->bomContext([$productId]);
        $reqsPerUnit = Stock::requirementsForItem((object) [
            'product_id' => $productId,
            'product_size_id' => $sizeId,
            'topping_ids' => '[]',
            'quantity' => 1,
        ], $context['lines']->get($productId, collect()));

        if ($reqsPerUnit === []) {
            return [
                'has_recipe' => false,
                'available' => true,
                'max_servable' => null,
                'missing' => [],
            ];
        }

        $ingredients = $context['ingredients'];

        $missing = [];
        $maxServable = null;

        foreach ($reqsPerUnit as $ingredientId => $perUnitMilli) {
            $ing = $ingredients->get($ingredientId);
            if (! $ing || ! (bool) ($ing->active ?? true)) {
                $missing[] = [
                    'ingredient_id' => (int) $ingredientId,
                    'name' => $ing?->name ?? 'Nguyên liệu #'.$ingredientId,
                    'required_milli' => $perUnitMilli * $qty,
                    'available_milli' => 0,
                    'unit' => $ing?->unit ?? '',
                ];
                $maxServable = 0;

                continue;
            }

            $baseAvailable = (int) $ing->stock_milli - (int) $ing->reserved_milli;
            if (isset($context['usable'][$ingredientId])) {
                $baseAvailable = min((int) $ing->stock_milli, $context['usable'][$ingredientId]) - (int) $ing->reserved_milli;
            }
            $baseAvailable = max(0, $baseAvailable);

            $servable = $perUnitMilli > 0 ? intdiv($baseAvailable, $perUnitMilli) : 0;
            $maxServable = $maxServable === null ? $servable : min($maxServable, $servable);

            $requiredMilli = $perUnitMilli * $qty;
            if ($baseAvailable < $requiredMilli) {
                $missing[] = [
                    'ingredient_id' => (int) $ingredientId,
                    'name' => $ing->name,
                    'required_milli' => $requiredMilli,
                    'available_milli' => $baseAvailable,
                    'unit' => $ing->unit,
                ];
            }
        }

        return [
            'has_recipe' => true,
            'available' => $missing === [],
            'max_servable' => $maxServable ?? 0,
            'missing' => $missing,
        ];
    }

    /**
     * D02.21, D02.22, D02.23, D02.24: Evaluate whether a product can currently be ordered.
     *
     * @return array{sellable: bool, reasons: list<string>, bom: array<string, mixed>}
     */
    public function isSellableNow(object $product, ?Carbon $at = null, ?string $channel = null): array
    {
        $now = $at ?? now();
        $today = $now->toDateString();
        $reasons = [];

        if ($product->discontinued_at !== null) {
            $reasons[] = 'Đã ngừng kinh doanh';
        }
        if (! (bool) $product->available) {
            $reasons[] = $product->sold_out_reason ?: 'Đang tạm hết / bản nháp';
        }
        if (! empty($product->season_start) && $today < (string) $product->season_start) {
            $reasons[] = 'Chưa tới mùa bán (từ '.$product->season_start.')';
        }
        if (! empty($product->season_end) && $today > (string) $product->season_end) {
            $reasons[] = 'Đã hết mùa bán (đến '.$product->season_end.')';
        }

        $saleHours = json_decode((string) ($product->sale_hours ?? '{}'), true) ?: [];
        if ($channel !== null && ! empty($saleHours['channels']) && is_array($saleHours['channels'])) {
            $normChannel = $channel === 'pickup' ? 'takeaway' : $channel;
            if (! in_array($normChannel, $saleHours['channels'], true)) {
                $reasons[] = 'Không bán trên kênh '.$normChannel;
            }
        }
        if (! empty($saleHours['exceptions']) && is_array($saleHours['exceptions']) && in_array($today, $saleHours['exceptions'], true)) {
            $reasons[] = 'Ngày ngoại lệ ngừng bán ('.$today.')';
        }
        if (! empty($saleHours['days']) && is_array($saleHours['days'])) {
            $isoDay = (int) $now->dayOfWeekIso;
            if (! in_array($isoDay, array_map('intval', $saleHours['days']), true)) {
                $reasons[] = 'Không bán vào thứ '.($isoDay === 7 ? 'CN' : (string) ($isoDay + 1));
            }
        }
        if (! empty($saleHours['start']) && ! empty($saleHours['end'])) {
            $hhmm = $now->format('H:i');
            if ($hhmm < (string) $saleHours['start'] || $hhmm > (string) $saleHours['end']) {
                $reasons[] = 'Ngoài khung giờ bán ('.$saleHours['start'].' - '.$saleHours['end'].')';
            }
        }

        $bom = $this->checkBomAvailability((int) $product->id);
        if (! $bom['available']) {
            $first = $bom['missing'][0] ?? null;
            $reasons[] = $first
                ? 'Thiếu nguyên liệu: '.$first['name'].' (còn '.InventoryService::format($first['available_milli']).' '.$first['unit'].')'
                : 'Thiếu nguyên liệu theo công thức';
        }

        return [
            'sellable' => $reasons === [],
            'reasons' => $reasons,
            'bom' => $bom,
        ];
    }

    /**
     * D02.26 & D02.27: Link active recipe version and kitchen station to product.
     */
    public function updateRecipeAndStationLink(
        int $productId,
        ?string $stationCode,
        ?int $recipeVersionId = null,
        ?int $actorId = null
    ): void {
        $actorId ??= Auth::guard('web')->id();

        DB::transaction(function () use ($productId, $stationCode, $recipeVersionId, $actorId): void {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product !== null, 404, 'Không tìm thấy sản phẩm.');

            $cleanStation = $this->cleanText($stationCode, 30);
            if ($cleanStation !== null && DB::table('kitchen_stations')->exists()) {
                $exists = DB::table('kitchen_stations')->where('code', $cleanStation)->where('active', true)->exists();
                abort_unless($exists, 422, 'Quầy pha chế không tồn tại hoặc đã ngừng hoạt động.');
            }

            DB::table('products')->where('id', $productId)->update([
                'station_code' => $cleanStation,
                'updated_at' => now(),
            ]);

            if ($recipeVersionId !== null) {
                $versionRow = DB::table('recipe_versions')
                    ->where('id', $recipeVersionId)
                    ->where('product_id', $productId)
                    ->first();
                abort_unless($versionRow !== null, 404, 'Không tìm thấy phiên bản công thức.');

                $payload = json_decode((string) $versionRow->payload, true);
                if (is_array($payload)) {
                    $delQuery = DB::table('product_recipes')->where('product_id', $productId);
                    if ($versionRow->product_size_id !== null) {
                        $delQuery->where('product_size_id', $versionRow->product_size_id);
                    } else {
                        $delQuery->whereNull('product_size_id');
                    }
                    $delQuery->delete();

                    foreach ($payload as $line) {
                        if (empty($line['ingredient_id']) || (int) ($line['quantity_milli'] ?? 0) <= 0) {
                            continue;
                        }
                        $qtyMilli = (int) $line['quantity_milli'];
                        DB::table('product_recipes')->insert([
                            'product_id' => $productId,
                            'product_size_id' => $versionRow->product_size_id,
                            'ingredient_id' => (int) $line['ingredient_id'],
                            'quantity_milli' => $qtyMilli,
                            'quantity_decimal' => InventoryService::milliToDecimal($qtyMilli),
                            'version' => (int) $versionRow->version,
                            'takeaway' => (bool) ($line['takeaway'] ?? false),
                            'waste_percent' => (float) ($line['waste_percent'] ?? 0),
                            'instructions' => $line['instructions'] ?? null,
                            'sla_seconds' => isset($line['sla_seconds']) ? (int) $line['sla_seconds'] : null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            AuditService::record(
                'd02.recipe_station.linked',
                'product',
                $productId,
                ['station_code' => $cleanStation, 'recipe_version_id' => $recipeVersionId],
                ['station_code' => $product->station_code],
                ['station_code' => $cleanStation],
                null,
                null,
                $actorId
            );
        });
    }

    /**
     * D02.29: Preview bulk updates with per-item validation before committing.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function bulkPreview(array $input): array
    {
        $productIds = array_values(array_unique(array_map('intval', (array) ($input['product_ids'] ?? []))));
        $action = (string) ($input['action'] ?? '');
        $products = $productIds === []
            ? collect()
            : DB::table('products')->whereIntegerInRaw('id', $productIds)->orderBy('id')->get()->keyBy('id');

        $category = null;
        if ($action === 'change_category' && ! empty($input['category_id'])) {
            $category = DB::table('categories')->find((int) $input['category_id']);
        }

        $items = [];
        $validCount = 0;
        $errorCount = 0;

        foreach ($productIds as $pid) {
            $product = $products->get($pid);
            if (! $product) {
                $items[] = [
                    'product_id' => $pid,
                    'sku' => '-',
                    'name' => 'Sản phẩm #'.$pid,
                    'valid' => false,
                    'error' => 'Không tìm thấy sản phẩm.',
                    'before' => '-',
                    'after' => '-',
                ];
                $errorCount++;

                continue;
            }

            $eval = $this->evaluateBulkItem($product, $action, $input, $category);
            $items[] = $eval;
            if ($eval['valid']) {
                $validCount++;
            } else {
                $errorCount++;
            }
        }

        return [
            'action' => $action,
            'input' => $input,
            'items' => $items,
            'valid_count' => $validCount,
            'error_count' => $errorCount,
        ];
    }

    /**
     * D02.29: Commit bulk update atomically with IdempotencyService + DB::transaction().
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function bulkCommit(array $input, string $idempotencyKey, ?int $actorId = null): array
    {
        $actorId ??= Auth::guard('web')->id();

        return IdempotencyService::run(
            'd02.bulk',
            $idempotencyKey,
            $input,
            function () use ($input, $actorId): array {
                $preview = $this->bulkPreview($input);
                $updatedIds = [];
                $errors = [];
                $reason = $this->cleanText($input['reason'] ?? null, 255) ?: 'Cập nhật hàng loạt';

                foreach ($preview['items'] as $item) {
                    if (! $item['valid']) {
                        $errors[] = $item;

                        continue;
                    }

                    $pid = (int) $item['product_id'];
                    $product = DB::table('products')->where('id', $pid)->lockForUpdate()->first();
                    if (! $product) {
                        continue;
                    }

                    $action = $preview['action'];
                    if ($action === 'set_available') {
                        DB::table('products')->where('id', $pid)->update(['available' => true, 'sold_out_reason' => null, 'updated_at' => now()]);
                    } elseif ($action === 'set_sold_out') {
                        $soldReason = $this->cleanText($input['sold_out_reason'] ?? null, 255) ?: 'Tạm hết món';
                        DB::table('products')->where('id', $pid)->update(['available' => false, 'sold_out_reason' => $soldReason, 'updated_at' => now()]);
                    } elseif ($action === 'discontinue') {
                        DB::table('products')->where('id', $pid)->update([
                            'discontinued_at' => $product->discontinued_at ?? now(),
                            'available' => false,
                            'sold_out_reason' => $reason,
                            'is_featured' => false,
                            'updated_at' => now(),
                        ]);
                    } elseif ($action === 'change_category') {
                        $category = DB::table('categories')->find((int) $input['category_id']);
                        DB::table('products')->where('id', $pid)->update([
                            'category_id' => $category->id,
                            'category' => $category->name,
                            'updated_at' => now(),
                        ]);
                    } elseif ($action === 'change_station') {
                        DB::table('products')->where('id', $pid)->update([
                            'station_code' => $this->cleanText($input['station_code'] ?? null, 30),
                            'updated_at' => now(),
                        ]);
                    } elseif (in_array($action, ['adjust_price_fixed', 'adjust_price_delta', 'adjust_price_percent'], true)) {
                        $newPrice = (int) $item['new_price'];
                        $oldPrice = (int) $product->price;
                        DB::table('products')->where('id', $pid)->update(['price' => $newPrice, 'updated_at' => now()]);
                        if ($newPrice !== $oldPrice) {
                            $this->recordPriceHistory($pid, null, $oldPrice, $newPrice, $reason, $actorId);
                        }
                    }

                    $updatedIds[] = $pid;
                }

                AuditService::record(
                    'd02.products.bulk_updated',
                    'product',
                    $updatedIds[0] ?? 0,
                    ['action' => $preview['action'], 'updated_ids' => $updatedIds, 'error_count' => count($errors)],
                    null,
                    null,
                    $reason,
                    null,
                    $actorId
                );

                return [
                    'resource_type' => 'product_bulk',
                    'resource_id' => count($updatedIds),
                    'updated_count' => count($updatedIds),
                    'errors' => $errors,
                ];
            },
            $actorId
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function evaluateBulkItem(object $product, string $action, array $input, ?object $category): array
    {
        $base = [
            'product_id' => (int) $product->id,
            'sku' => $product->sku ?: '#'.$product->id,
            'name' => $product->name,
            'valid' => true,
            'error' => null,
            'before' => '',
            'after' => '',
            'new_price' => null,
        ];

        switch ($action) {
            case 'set_available':
                if ($product->discontinued_at !== null) {
                    $base['valid'] = false;
                    $base['error'] = 'Sản phẩm đã ngừng kinh doanh, không thể mở bán.';
                }
                $base['before'] = $product->available ? 'Đang bán' : 'Tạm hết';
                $base['after'] = 'Đang bán';
                break;

            case 'set_sold_out':
                $base['before'] = $product->available ? 'Đang bán' : 'Tạm hết';
                $base['after'] = 'Tạm hết';
                break;

            case 'discontinue':
                $base['before'] = $product->discontinued_at ? 'Ngừng bán' : 'Còn kinh doanh';
                $base['after'] = 'Ngừng kinh doanh';
                break;

            case 'change_category':
                if (! $category) {
                    $base['valid'] = false;
                    $base['error'] = 'Danh mục đích không hợp lệ.';
                }
                $base['before'] = (string) $product->category;
                $base['after'] = $category ? $category->name : '-';
                break;

            case 'change_station':
                $stationCode = $this->cleanText($input['station_code'] ?? null, 30);
                if ($stationCode !== null && DB::table('kitchen_stations')->exists()) {
                    $ok = DB::table('kitchen_stations')->where('code', $stationCode)->where('active', true)->exists();
                    if (! $ok) {
                        $base['valid'] = false;
                        $base['error'] = 'Quầy pha chế không hợp lệ.';
                    }
                }
                $base['before'] = $product->station_code ?: 'Chưa gán';
                $base['after'] = $stationCode ?: 'Chưa gán';
                break;

            case 'adjust_price_fixed':
                $rawFixed = trim((string) ($input['price_value'] ?? ''));
                $newPrice = preg_match('/^\d+$/', $rawFixed) ? (int) $rawFixed : -1;
                if ($newPrice < 0 || $newPrice > 100000000) {
                    $base['valid'] = false;
                    $base['error'] = 'Giá mới không hợp lệ.';
                }
                $base['new_price'] = max(0, $newPrice);
                $base['before'] = MoneyService::formatVnd((int) $product->price);
                $base['after'] = MoneyService::formatVnd((int) $base['new_price']);
                break;

            case 'adjust_price_delta':
                $rawDelta = trim((string) ($input['price_value'] ?? ''));
                if (! preg_match('/^-?\d+$/', $rawDelta)) {
                    $base['valid'] = false;
                    $base['error'] = 'Số tiền điều chỉnh phải là số nguyên VND.';
                    break;
                }
                $newPrice = (int) $product->price + (int) $rawDelta;
                if ($newPrice < 0 || $newPrice > 100000000) {
                    $base['valid'] = false;
                    $base['error'] = 'Giá sau điều chỉnh bị âm hoặc vượt giới hạn.';
                }
                $base['new_price'] = $newPrice;
                $base['before'] = MoneyService::formatVnd((int) $product->price);
                $base['after'] = MoneyService::formatVnd(max(0, $newPrice));
                break;

            case 'adjust_price_percent':
                $pct = trim((string) ($input['price_value'] ?? '0'));
                if (! preg_match('/^-?\d{1,4}(\.\d{1,4})?$/', $pct)) {
                    $base['valid'] = false;
                    $base['error'] = 'Phần trăm điều chỉnh không hợp lệ.';
                    break;
                }
                $factor = bcadd('1', bcdiv($pct, '100', 6), 6);
                $exact = bcmul((string) (int) $product->price, $factor, 6);
                // Round half-up to whole VND (BR-02: integer VND, no float); negative results are rejected below.
                $newPrice = bccomp($exact, '0', 6) >= 0
                    ? (int) bcadd($exact, '0.5', 0)
                    : (int) bcsub($exact, '0.5', 0);
                if ($newPrice < 0 || $newPrice > 100000000) {
                    $base['valid'] = false;
                    $base['error'] = 'Giá sau phần trăm bị âm hoặc vượt giới hạn.';
                }
                $base['new_price'] = $newPrice;
                $base['before'] = MoneyService::formatVnd((int) $product->price);
                $base['after'] = MoneyService::formatVnd(max(0, $newPrice));
                break;

            default:
                $base['valid'] = false;
                $base['error'] = 'Thao tác hàng loạt không hợp lệ.';
        }

        return $base;
    }

    public function recordPriceHistory(
        int $productId,
        ?int $sizeId,
        int $oldPrice,
        int $newPrice,
        ?string $reason = null,
        ?int $actorId = null,
        ?string $effectiveAt = null
    ): int {
        return (int) DB::table('product_price_histories')->insertGetId([
            'product_id' => $productId,
            'product_size_id' => $sizeId,
            'old_price' => max(0, $oldPrice),
            'new_price' => max(0, $newPrice),
            'reason' => $reason ?: 'Điều chỉnh giá bán',
            'changed_by' => $actorId ?? Auth::guard('web')->id(),
            'effective_at' => $effectiveAt ? Carbon::parse($effectiveAt) : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function generateUniqueSku(): string
    {
        do {
            $candidate = DocumentSequenceService::next('SP', 0, 'global', 5);
        } while (DB::table('products')->where('sku', $candidate)->exists());

        return $candidate;
    }

    public function normalizeSku(?string $sku): ?string
    {
        $clean = strtoupper(trim((string) $sku));

        return $clean !== '' ? mb_substr($clean, 0, 40) : null;
    }

    /**
     * D02.08: Strip dangerous HTML (script/iframe/event handlers/javascript:) while preserving clean formatting.
     */
    public function sanitizeDescription(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = preg_replace('#<(script|style|iframe|object|embed)[^>]*>.*?</\1>#is', '', $raw) ?? $raw;
        $clean = strip_tags($clean, '<p><br><b><strong><i><em><ul><ol><li>');
        $clean = preg_replace('/\s+on\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/javascript\s*:/i', '', $clean) ?? $clean;
        $trimmed = trim($clean);

        return $trimmed !== '' ? mb_substr($trimmed, 0, 5000) : null;
    }

    private function cleanText(?string $value, int $maxLength): ?string
    {
        $trimmed = trim(strip_tags((string) $value));

        return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLength) : null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, int>
     */
    private function normalizeChannelPrices(array $raw): array
    {
        $out = [];
        foreach (['dine_in', 'takeaway', 'delivery'] as $channel) {
            if (isset($raw[$channel]) && $raw[$channel] !== '' && $raw[$channel] !== null) {
                $val = (int) $raw[$channel];
                abort_if($val < 0, 422, 'Giá kênh bán hàng không được âm.');
                $out[$channel] = $val;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeSaleHours(array $raw): array
    {
        $out = [];
        if (! empty($raw['start'])) {
            $out['start'] = trim((string) $raw['start']);
        }
        if (! empty($raw['end'])) {
            $out['end'] = trim((string) $raw['end']);
        }
        if (! empty($raw['days']) && is_array($raw['days'])) {
            $days = array_values(array_unique(array_filter(array_map('intval', $raw['days']), fn (int $d): bool => $d >= 1 && $d <= 7)));
            sort($days);
            if ($days !== []) {
                $out['days'] = $days;
            }
        }
        if (! empty($raw['channels']) && is_array($raw['channels'])) {
            $channels = array_values(array_intersect(['dine_in', 'takeaway', 'delivery'], array_map('strval', $raw['channels'])));
            if ($channels !== []) {
                $out['channels'] = $channels;
            }
        }
        if (! empty($raw['exceptions'])) {
            $list = is_array($raw['exceptions'])
                ? $raw['exceptions']
                : preg_split('/[\s,;]+/', (string) $raw['exceptions']);
            $dates = array_values(array_unique(array_filter(array_map(fn (mixed $day): ?string => $this->storedDay((string) $day), (array) $list))));
            if ($dates !== []) {
                $out['exceptions'] = $dates;
            }
        }
        if (! empty($raw['sold_out_until'])) {
            $out['sold_out_until'] = trim((string) $raw['sold_out_until']);
        }

        return $out;
    }

    /**
     * A day typed as 31/12/2026 or 2026-12-31, the way it is stored; null when there is no such day.
     */
    private function storedDay(string $typed): ?string
    {
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', trim($typed), $parts) === 1) {
            [, $day, $month, $year] = $parts;
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($typed), $parts) === 1) {
            [, $year, $month, $day] = $parts;
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * D02.25: Filter related product IDs to existing non-discontinued products excluding self.
     *
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function filterRelatedIds(int $selfId, array $ids): array
    {
        $candidateIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $rid): bool => $rid > 0 && $rid !== $selfId)));
        if ($candidateIds === []) {
            return [];
        }

        return DB::table('products')
            ->whereIntegerInRaw('id', $candidateIds)
            ->whereNull('discontinued_at')
            ->pluck('id')
            ->map(fn ($v): int => (int) $v)
            ->values()
            ->all();
    }

    private function forgetImageIfUnreferenced(?string $path, int $productId): void
    {
        if (! $path) {
            return;
        }
        $usedInGallery = DB::table('product_images')->where('product_id', $productId)->where('path', $path)->exists();
        if (! $usedInGallery) {
            ProductImage::forget($path);
        }
    }
}
