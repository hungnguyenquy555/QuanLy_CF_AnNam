<?php

namespace App\Domains\Management\Services\D03_Modifier;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D03.01..D03.03: Quản lý kích thước sản phẩm (size) và mô hình giá chênh lệch.
 * Tiền VND sử dụng hoàn toàn số nguyên BIGINT; lịch sử giá lưu tại product_price_histories.
 * Không xóa cứng size đã có trên đơn hàng; giữ nguyên snapshot trên order_items.
 */
class SizeService
{
    /**
     * Danh sách sản phẩm kèm các size và lịch sử đổi giá gần nhất.
     *
     * @return array{products: Collection<int, object>, sizes_by_product: Collection<int, Collection<int, object>>, price_histories: Collection<int, object>}
     */
    public function overview(): array
    {
        $products = DB::table('products')
            ->orderBy('is_demo')
            ->orderBy('category')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'category', 'price', 'available', 'is_demo']);

        $sizesByProduct = DB::table('product_sizes')
            ->orderBy('sort_order')
            ->orderBy('price')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $priceHistories = DB::table('product_price_histories as h')
            ->join('products as p', 'p.id', '=', 'h.product_id')
            ->leftJoin('product_sizes as s', 's.id', '=', 'h.product_size_id')
            ->leftJoin('users as u', 'u.id', '=', 'h.changed_by')
            ->whereNotNull('h.product_size_id')
            ->orderByDesc('h.id')
            ->limit(30)
            ->get([
                'h.id', 'h.product_id', 'h.product_size_id', 'h.old_price', 'h.new_price',
                'h.reason', 'h.effective_at', 'h.created_at',
                'p.name as product_name', 's.name as size_name', 'u.name as changed_by_name',
            ]);

        return [
            'products' => $products,
            'sizes_by_product' => $sizesByProduct,
            'price_histories' => $priceHistories,
        ];
    }

    /**
     * D03.01 & D03.03: Tạo size mới cho sản phẩm với mô hình giá cố định hoặc chênh lệch (delta).
     *
     * @param  array<string, mixed>  $data
     */
    public function createSize(int $productId, array $data, ?int $actorId = null, ?string $idempotencyKey = null): object
    {
        $payload = [
            'product_id' => $productId,
            'name' => trim((string) $data['name']),
            'code' => isset($data['code']) ? strtoupper(trim((string) $data['code'])) : null,
            'pricing_mode' => (string) ($data['pricing_mode'] ?? 'fixed'),
            'price' => isset($data['price']) ? (int) $data['price'] : null,
            'price_delta' => isset($data['price_delta']) ? (int) $data['price_delta'] : null,
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : null,
            'available' => array_key_exists('available', $data) ? (bool) $data['available'] : true,
            'reason' => isset($data['reason']) ? trim((string) $data['reason']) : null,
        ];

        $execute = function () use ($productId, $payload, $actorId): array {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404, 'Không tìm thấy sản phẩm.');

            $name = $payload['name'];
            abort_if($name === '' || mb_strlen($name) > 40, 422, 'Tên size không hợp lệ (1–40 ký tự).');
            abort_if(
                DB::table('product_sizes')->where('product_id', $productId)->where('name', $name)->exists(),
                422,
                'Size “'.$name.'” đã tồn tại cho sản phẩm này.'
            );

            $resolvedPrice = $this->resolveSizePrice(
                (int) $product->price,
                $payload['pricing_mode'],
                $payload['price'],
                $payload['price_delta']
            );

            $sortOrder = $payload['sort_order'] ?? ((int) DB::table('product_sizes')->where('product_id', $productId)->max('sort_order') + 1);
            $sortOrder = max(0, $sortOrder);

            $now = now();
            $sizeId = (int) DB::table('product_sizes')->insertGetId([
                'product_id' => $productId,
                'name' => $name,
                'price' => $resolvedPrice,
                'available' => $payload['available'],
                'sort_order' => $sortOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $reason = $payload['reason'] ?: ('Khởi tạo size ('.$payload['pricing_mode'].')');
            DB::table('product_price_histories')->insert([
                'product_id' => $productId,
                'product_size_id' => $sizeId,
                'old_price' => (int) $product->price,
                'new_price' => $resolvedPrice,
                'reason' => mb_substr($reason, 0, 255),
                'changed_by' => $actorId,
                'effective_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $size = DB::table('product_sizes')->find($sizeId);
            AuditService::record(
                'd03.size.created',
                'product_size',
                $sizeId,
                [
                    'product_id' => $productId,
                    'size_code' => $payload['code'] ?: $name,
                    'pricing_mode' => $payload['pricing_mode'],
                    'price_delta' => $payload['pricing_mode'] === 'delta' ? $payload['price_delta'] : ($resolvedPrice - (int) $product->price),
                ],
                null,
                (array) $size,
                $reason,
                null,
                $actorId
            );

            return ['resource_type' => 'product_size', 'resource_id' => $sizeId];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run('d03.size.create', $idempotencyKey, $payload, $execute, $actorId);

            return DB::table('product_sizes')->find((int) $res['resource_id']);
        }

        $res = DB::transaction($execute, 3);

        return DB::table('product_sizes')->find((int) $res['resource_id']);
    }

    /**
     * D03.02 & D03.03: Cập nhật tên, thứ tự, trạng thái, giá size; giữ nguyên snapshot trên đơn hàng cũ.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSize(int $sizeId, array $data, ?int $actorId = null): object
    {
        return DB::transaction(function () use ($sizeId, $data, $actorId): object {
            $before = DB::table('product_sizes')->where('id', $sizeId)->lockForUpdate()->first();
            abort_unless($before, 404, 'Không tìm thấy kích thước sản phẩm.');

            $product = DB::table('products')->find($before->product_id);
            abort_unless($product, 404, 'Không tìm thấy sản phẩm.');

            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $before->name;
            abort_if($name === '' || mb_strlen($name) > 40, 422, 'Tên size không hợp lệ (1–40 ký tự).');
            abort_if(
                DB::table('product_sizes')
                    ->where('product_id', $before->product_id)
                    ->where('name', $name)
                    ->where('id', '!=', $sizeId)
                    ->exists(),
                422,
                'Size “'.$name.'” đã tồn tại cho sản phẩm này.'
            );

            $pricingMode = (string) ($data['pricing_mode'] ?? 'fixed');
            $resolvedPrice = (int) $before->price;
            if (array_key_exists('price', $data) || array_key_exists('price_delta', $data)) {
                $resolvedPrice = $this->resolveSizePrice(
                    (int) $product->price,
                    $pricingMode,
                    isset($data['price']) ? (int) $data['price'] : null,
                    isset($data['price_delta']) ? (int) $data['price_delta'] : null
                );
            }

            $available = array_key_exists('available', $data) ? (bool) $data['available'] : (bool) $before->available;
            $sortOrder = array_key_exists('sort_order', $data) ? max(0, (int) $data['sort_order']) : (int) $before->sort_order;
            $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
            $effectiveAt = ! empty($data['effective_at']) ? $data['effective_at'] : now();

            DB::table('product_sizes')->where('id', $sizeId)->update([
                'name' => $name,
                'price' => $resolvedPrice,
                'available' => $available,
                'sort_order' => $sortOrder,
                'updated_at' => now(),
            ]);

            if ((int) $before->price !== $resolvedPrice) {
                DB::table('product_price_histories')->insert([
                    'product_id' => $before->product_id,
                    'product_size_id' => $sizeId,
                    'old_price' => (int) $before->price,
                    'new_price' => $resolvedPrice,
                    'reason' => mb_substr($reason ?: ('Cập nhật giá size ('.$pricingMode.')'), 0, 255),
                    'changed_by' => $actorId,
                    'effective_at' => $effectiveAt,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $after = DB::table('product_sizes')->find($sizeId);
            AuditService::record(
                'd03.size.updated',
                'product_size',
                $sizeId,
                [
                    'product_id' => $before->product_id,
                    'pricing_mode' => $pricingMode,
                    'effective_at' => (string) $effectiveAt,
                    'changes' => AuditService::diff($before, (array) $after),
                    'historical_snapshots_preserved' => true,
                ],
                (array) $before,
                (array) $after,
                $reason,
                null,
                $actorId
            );

            return $after;
        }, 3);
    }

    /**
     * D03.03: Áp dụng nhất quán mô hình giá (fixed hoặc delta so với giá gốc sản phẩm) cho nhiều size cùng lúc.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return list<object>
     */
    public function applySizePricingModel(
        int $productId,
        string $pricingMode,
        array $entries,
        ?string $reason = null,
        ?int $actorId = null,
        ?string $idempotencyKey = null
    ): array {
        abort_unless(in_array($pricingMode, ['fixed', 'delta'], true), 422, 'Mô hình giá không hợp lệ.');
        abort_if($entries === [], 422, 'Chưa có danh sách size để cập nhật.');

        $payload = [
            'product_id' => $productId,
            'pricing_mode' => $pricingMode,
            'entries' => $entries,
            'reason' => $reason,
        ];

        $execute = function () use ($productId, $pricingMode, $entries, $reason, $actorId): array {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            abort_unless($product, 404, 'Không tìm thấy sản phẩm.');

            $updatedIds = [];
            $now = now();
            foreach ($entries as $entry) {
                $sizeId = (int) ($entry['size_id'] ?? 0);
                $size = DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $productId)->lockForUpdate()->first();
                abort_unless($size, 422, 'Size không thuộc sản phẩm được chọn.');

                $newPrice = $this->resolveSizePrice(
                    (int) $product->price,
                    $pricingMode,
                    isset($entry['price']) ? (int) $entry['price'] : null,
                    isset($entry['price_delta']) ? (int) $entry['price_delta'] : null
                );

                if ((int) $size->price !== $newPrice) {
                    DB::table('product_sizes')->where('id', $sizeId)->update([
                        'price' => $newPrice,
                        'updated_at' => $now,
                    ]);
                    DB::table('product_price_histories')->insert([
                        'product_id' => $productId,
                        'product_size_id' => $sizeId,
                        'old_price' => (int) $size->price,
                        'new_price' => $newPrice,
                        'reason' => mb_substr($reason ?: ('Đồng bộ mô hình giá '.$pricingMode), 0, 255),
                        'changed_by' => $actorId,
                        'effective_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    AuditService::record(
                        'd03.size.pricing_updated',
                        'product_size',
                        $sizeId,
                        ['product_id' => $productId, 'pricing_mode' => $pricingMode, 'old_price' => (int) $size->price, 'new_price' => $newPrice],
                        ['price' => (int) $size->price],
                        ['price' => $newPrice],
                        $reason,
                        null,
                        $actorId
                    );
                }
                $updatedIds[] = $sizeId;
            }

            return ['resource_type' => 'product', 'resource_id' => $productId, 'updated_ids' => $updatedIds];
        };

        $res = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? IdempotencyService::run('d03.size.pricing', $idempotencyKey, $payload, $execute, $actorId)
            : DB::transaction($execute, 3);

        return DB::table('product_sizes')
            ->whereIn('id', $res['updated_ids'] ?? [])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function resolveSizePrice(int $basePrice, string $pricingMode, ?int $fixedPrice, ?int $priceDelta): int
    {
        abort_unless(in_array($pricingMode, ['fixed', 'delta'], true), 422, 'Mô hình giá phải là fixed hoặc delta.');

        if ($pricingMode === 'delta') {
            abort_if($priceDelta === null, 422, 'Vui lòng nhập mức chênh lệch giá theo size.');
            $computed = $basePrice + $priceDelta;
            abort_if($computed < 0 || $computed > 100000000, 422, 'Giá sau chênh lệch phải nằm trong khoảng 0 – 100.000.000 ₫.');

            return $computed;
        }

        abort_if($fixedPrice === null || $fixedPrice < 0 || $fixedPrice > 100000000, 422, 'Giá size phải là số nguyên từ 0 đến 100.000.000 ₫.');

        return $fixedPrice;
    }
}
