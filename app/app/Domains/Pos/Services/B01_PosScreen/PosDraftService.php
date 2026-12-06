<?php

namespace App\Domains\Pos\Services\B01_PosScreen;

use App\Domains\Shared\MoneyService;
use Illuminate\Support\Facades\DB;

/**
 * Dòng đơn nháp: gộp dòng giống hệt, tính giá ở server, lưu/khôi phục nháp theo nhân viên (SRS B01.09, B01.11, B01.12, B01.18, B01.19).
 */
final class PosDraftService
{
    public const MAX_LINES = 30;

    public const MAX_QUANTITY = 99;

    public function __construct(private readonly PosCatalogService $catalog)
    {
    }

    /**
     * B01.09 — Chuẩn hóa dòng và gộp các dòng giống hệt (cùng món, size, topping, tùy chọn, ghi chú) chưa gửi KDS.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{product_id: int, size_id: ?int, topping_ids: list<int>, option_value_ids: list<int>, quantity: int, note: ?string}>
     */
    public function normalize(array $lines): array
    {
        $merged = [];
        foreach ($lines as $line) {
            $toppings = collect($line['topping_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $options = collect($line['option_value_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $note = isset($line['note']) ? trim((string) $line['note']) : '';
            $note = $note === '' ? null : $note;
            $sizeId = isset($line['size_id']) && $line['size_id'] !== '' ? (int) $line['size_id'] : null;
            $canonical = [
                'product_id' => (int) $line['product_id'],
                'size_id' => $sizeId,
                'topping_ids' => $toppings,
                'option_value_ids' => $options,
                'quantity' => (int) $line['quantity'],
                'note' => $note,
            ];
            $key = md5(json_encode([$canonical['product_id'], $sizeId, $toppings, $options, $note], JSON_UNESCAPED_UNICODE));
            if (isset($merged[$key])) {
                $merged[$key]['quantity'] += $canonical['quantity'];
            } else {
                $merged[$key] = $canonical;
            }
        }
        $result = array_values($merged);
        abort_if(count($result) > self::MAX_LINES, 422, 'Đơn nháp tối đa '.self::MAX_LINES.' dòng.');
        foreach ($result as $line) {
            abort_if($line['quantity'] < 1 || $line['quantity'] > self::MAX_QUANTITY, 422, 'Số lượng mỗi dòng từ 1 đến '.self::MAX_QUANTITY.'.');
        }

        return $result;
    }

    /**
     * B01.18 — Tính giá hoàn toàn ở server từ giá hiện hành; từ chối món hết, size/topping/tùy chọn không còn bán.
     * Khuyến mãi, voucher, điểm thưởng (B01.15..17) hoãn nên giảm giá = 0.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{lines: list<array<string, mixed>>, subtotal: int, discount: int, surcharge: int, tax: int, delivery_fee: int, total: int}
     */
    public function price(array $lines, string $channel, bool $isDemo, ?int $branchId, ?int $deliveryZoneId = null): array
    {
        $normalized = $this->normalize($lines);
        foreach ($normalized as $line) {
            $product = DB::table('products')->find($line['product_id']);
            abort_unless($product, 422, 'Món vừa chọn hiện không còn bán.');
            $state = $this->catalog->sellability($product);
            abort_unless($state['sellable'], 422, $product->name.': '.($state['reason'] ?? 'không còn bán').'.');
        }
        $rows = $normalized === [] ? [] : MoneyService::priceLines($normalized, $isDemo, $channel, $branchId);

        $deliveryFee = 0;
        if ($channel === 'delivery') {
            abort_unless($deliveryZoneId, 422, 'Vui lòng chọn khu vực giao hàng.');
            $zone = DB::table('delivery_zones')->where('id', $deliveryZoneId)->where('active', true)->first();
            abort_unless($zone, 422, 'Khu vực giao hàng không còn hoạt động.');
            $deliveryFee = (int) $zone->fee;
        }
        $subtotal = (int) array_sum(array_column($rows, 'line_total'));

        return [
            'lines' => array_map(fn (array $row, array $line) => [
                'product_id' => (int) $row['product_id'],
                'name' => $row['name_snapshot'],
                'size' => $row['size_name_snapshot'],
                'toppings' => json_decode((string) $row['toppings_snapshot'], true) ?: [],
                'options' => json_decode((string) $row['options_snapshot'], true) ?: [],
                'quantity' => (int) $row['quantity'],
                'unit_price' => (int) $row['unit_price'],
                'line_total' => (int) $row['line_total'],
                'note' => $row['note'],
            ] + ['input' => $line], $rows, $normalized),
            'subtotal' => $subtotal,
            'discount' => 0,
            'surcharge' => 0,
            'tax' => 0,
            'delivery_fee' => $deliveryFee,
            'total' => $subtotal + $deliveryFee,
        ];
    }

    /**
     * B01.19 — Lưu nháp theo (nhân viên, khóa giỏ). Gửi lại cùng khóa chỉ ghi đè một bản; nháp đã gửi bếp không bị khôi phục lại.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function save(int $userId, string $cartKey, array $lines, string $requestKey): array
    {
        $sent = DB::table('order_batches')->where('request_key', $requestKey)->first();
        if ($sent) {
            return ['saved' => false, 'already_sent' => true, 'order_id' => (int) $sent->order_id];
        }
        $normalized = $this->normalize($lines);
        if ($normalized === []) {
            DB::table('pos_drafts')->where('user_id', $userId)->where('cart_key', $cartKey)->delete();

            return ['saved' => true, 'cleared' => true, 'code' => null];
        }
        foreach ($normalized as $line) {
            abort_unless(DB::table('products')->where('id', $line['product_id'])->exists(), 422, 'Món trong đơn nháp không tồn tại.');
        }

        DB::transaction(function () use ($userId, $cartKey, $normalized, $requestKey): void {
            $existing = DB::table('pos_drafts')->where('user_id', $userId)->where('cart_key', $cartKey)->lockForUpdate()->first();
            $payload = [
                'lines' => json_encode($this->toStored($normalized), JSON_UNESCAPED_UNICODE),
                'request_key' => $requestKey,
                'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('pos_drafts')->where('id', $existing->id)->update($payload);
            } else {
                DB::table('pos_drafts')->insert($payload + ['user_id' => $userId, 'cart_key' => $cartKey, 'created_at' => now()]);
            }
        }, 3);

        return ['saved' => true, 'cleared' => false, 'code' => $this->draftCode($requestKey), 'lines' => $normalized];
    }

    /**
     * B01.19 — Khôi phục nháp của chính nhân viên theo khóa giỏ; nháp đã gửi bếp được coi như không còn.
     *
     * @return array<string, mixed>|null
     */
    public function restore(int $userId, string $cartKey): ?array
    {
        $draft = DB::table('pos_drafts')->where('user_id', $userId)->where('cart_key', $cartKey)->first();
        if (! $draft || DB::table('order_batches')->where('request_key', $draft->request_key)->exists()) {
            return null;
        }

        return [
            'cart_key' => $cartKey,
            'code' => $this->draftCode((string) $draft->request_key),
            'request_key' => (string) $draft->request_key,
            'updated_at' => (string) $draft->updated_at,
            'lines' => $this->fromStored(json_decode((string) $draft->lines, true) ?: []),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFor(int $userId): array
    {
        $drafts = DB::table('pos_drafts')->where('user_id', $userId)->orderByDesc('updated_at')->get();

        return $drafts->reject(fn ($draft) => DB::table('order_batches')->where('request_key', $draft->request_key)->exists())
            ->map(fn ($draft) => [
                'cart_key' => $draft->cart_key,
                'code' => $this->draftCode((string) $draft->request_key),
                'lines_count' => count(json_decode((string) $draft->lines, true) ?: []),
                'updated_at' => (string) $draft->updated_at,
            ])->values()->all();
    }

    public function draftCode(string $requestKey): string
    {
        return 'ND-'.strtoupper(substr(str_replace('-', '', $requestKey), 0, 8));
    }

    /**
     * Lưu cùng định dạng với màn gọi món cũ (productId, sizeId, toppingIds, options{nhóm: giá trị}) để hai màn dùng chung bảng nháp.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function toStored(array $lines): array
    {
        $groupOf = DB::table('option_values')->whereIn('id', collect($lines)->pluck('option_value_ids')->flatten())->pluck('option_group_id', 'id');

        return array_map(fn (array $line) => [
            'productId' => $line['product_id'],
            'sizeId' => $line['size_id'],
            'toppingIds' => $line['topping_ids'],
            'options' => collect($line['option_value_ids'])->mapWithKeys(fn ($id) => [(string) ($groupOf[$id] ?? $id) => $id])->all(),
            'quantity' => $line['quantity'],
            'note' => $line['note'],
        ], $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $stored
     * @return list<array<string, mixed>>
     */
    private function fromStored(array $stored): array
    {
        return array_map(fn (array $line) => [
            'product_id' => (int) ($line['productId'] ?? 0),
            'size_id' => isset($line['sizeId']) ? (int) $line['sizeId'] : null,
            'topping_ids' => array_map('intval', $line['toppingIds'] ?? []),
            'option_value_ids' => array_values(array_map('intval', (array) ($line['options'] ?? []))),
            'quantity' => (int) ($line['quantity'] ?? 1),
            'note' => $line['note'] ?? null,
        ], $stored);
    }
}
