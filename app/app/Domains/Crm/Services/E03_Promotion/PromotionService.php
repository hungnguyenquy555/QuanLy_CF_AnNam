<?php

namespace App\Domains\Crm\Services\E03_Promotion;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Support\Stock;
use App\Support\StockLots;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * E03.01..E03.04 & E03.20..E03.24 — Vòng đời chương trình khuyến mãi & áp dụng nguyên tử lên đơn hàng.
 *
 * - Tiền tệ VND là số nguyên BIGINT/int (BR-02).
 * - Khuyến mãi đã kích hoạt hoặc đã sử dụng khi sửa sẽ tăng version và không sửa hồi tố đơn cũ (BR-04).
 * - Không xóa cứng CT đang chạy/tạm dừng/đã phát sinh lượt dùng (409).
 * - Tạo và áp dụng đơn bọc IdempotencyService::run() + DB::transaction() + lockForUpdate() (BR-06).
 */
final class PromotionService
{
    public const STATUSES = [
        'draft' => 'Bản nháp',
        'active' => 'Đang chạy',
        'paused' => 'Tạm dừng',
    ];

    public function __construct(
        private readonly PromotionRuleEngine $ruleEngine,
    ) {}

    /**
     * @param  array{q?: string|null, status?: string|null, kind?: string|null}  $filters
     * @return array{promotions: Collection<int, object>, stats: array<string, int>, filters: array<string, string>}
     */
    public function list(array $filters = []): array
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $kind = trim((string) ($filters['kind'] ?? ''));

        $all = DB::table('promotions')->orderByDesc('priority')->orderByDesc('id')->get()
            ->map(fn (object $row): object => $this->hydrate($row));

        $stats = [
            'total' => $all->count(),
            'active' => $all->where('status', 'active')->count(),
            'draft' => $all->where('status', 'draft')->count(),
            'paused' => $all->where('status', 'paused')->count(),
        ];

        $filtered = $all->filter(function (object $promo) use ($q, $status, $kind): bool {
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $hay = mb_strtolower(($promo->code ?? '').' '.($promo->name ?? ''));
                if (! str_contains($hay, $needle)) {
                    return false;
                }
            }
            if ($status !== '' && $promo->status !== $status) {
                return false;
            }
            if ($kind !== '' && $promo->kind !== $kind) {
                return false;
            }

            return true;
        })->values();

        return [
            'promotions' => $filtered,
            'stats' => $stats,
            'filters' => [
                'q' => $q,
                'status' => $status,
                'kind' => $kind,
            ],
        ];
    }

    public function findOrFail(int $id): object
    {
        $row = DB::table('promotions')->find($id);
        abort_unless($row !== null, 404, 'Không tìm thấy chương trình khuyến mãi.');

        $promo = $this->hydrate($row);
        $promo->was_activated = $this->wasPreviouslyActivated($id);
        $promo->can_delete = $promo->status === 'draft'
            && (int) $promo->usage_count === 0
            && (int) $promo->budget_used === 0
            && ! $promo->was_activated
            && ! $this->wasPreviouslyApplied($id);

        $promo->audit_logs = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.subject_type', 'promotion')
            ->where('a.subject_id', $id)
            ->orderByDesc('a.id')
            ->limit(30)
            ->get(['a.*', 'u.name as actor_name']);

        return $promo;
    }

    /**
     * E03.01 — Tạo chương trình khuyến mãi ở trạng thái `draft`, version = 1, idempotency theo `request_key`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createDraft(array $data, string $requestKey, object $actor): array
    {
        $normalized = $this->normalizeInput($data);

        return IdempotencyService::run(
            'e03.promotion.create',
            $requestKey,
            $normalized,
            function () use ($normalized, $actor): array {
                $code = $normalized['code'] !== ''
                    ? $normalized['code']
                    : $this->generateUniqueCode();

                abort_if(
                    DB::table('promotions')->where('code', $code)->exists(),
                    422,
                    'Mã khuyến mãi "'.$code.'" đã tồn tại.'
                );

                $now = now();
                $conditionsJson = json_encode($normalized['conditions'], JSON_UNESCAPED_UNICODE);

                $id = (int) DB::table('promotions')->insertGetId([
                    'code' => $code,
                    'name' => $normalized['name'],
                    'kind' => $normalized['kind'],
                    'value' => $normalized['value'],
                    'max_discount' => $normalized['max_discount'],
                    'min_order' => $normalized['min_order'],
                    'budget_limit' => $normalized['budget_limit'],
                    'budget_used' => 0,
                    'usage_limit' => $normalized['usage_limit'],
                    'usage_count' => 0,
                    'stackable' => $normalized['stackable'],
                    'priority' => $normalized['priority'],
                    'conditions' => $conditionsJson,
                    'status' => 'draft',
                    'starts_at' => $normalized['starts_at'],
                    'ends_at' => $normalized['ends_at'],
                    'version' => 1,
                    'created_by' => (int) $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $after = $this->flatSnapshot((array) DB::table('promotions')->find($id));
                AuditService::record(
                    'e03.promotion.created',
                    'promotion',
                    $id,
                    ['code' => $code, 'status' => 'draft', 'version' => 1],
                    null,
                    $after,
                    actorId: (int) $actor->id
                );

                return [
                    'resource_type' => 'promotion',
                    'resource_id' => $id,
                    'code' => $code,
                    'status' => 'draft',
                    'version' => 1,
                    'status_code' => 201,
                ];
            },
            actorId: (int) $actor->id
        );
    }

    /**
     * E03.02 — Chỉnh sửa chương trình. Nếu đã có lượt dùng hoặc đã kích hoạt trước đó thì tăng `version`.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, object $actor): object
    {
        $normalized = $this->normalizeInput($data);

        DB::transaction(function () use ($id, $normalized, $data, $actor): void {
            $before = DB::table('promotions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($before !== null, 404, 'Không tìm thấy chương trình khuyến mãi.');

            $code = $normalized['code'] !== '' ? $normalized['code'] : (string) $before->code;
            abort_if(
                DB::table('promotions')->where('code', $code)->where('id', '!=', $id)->exists(),
                422,
                'Mã khuyến mãi "'.$code.'" đã tồn tại.'
            );

            $conditionsJson = json_encode($normalized['conditions'], JSON_UNESCAPED_UNICODE);

            if ($before->status === 'active') {
                $this->validateForActivation((object) [
                    'id' => $id,
                    'code' => $code,
                    'name' => $normalized['name'],
                    'kind' => $normalized['kind'],
                    'value' => $normalized['value'],
                    'max_discount' => $normalized['max_discount'],
                    'min_order' => $normalized['min_order'],
                    'budget_limit' => $normalized['budget_limit'],
                    'budget_used' => (int) $before->budget_used,
                    'usage_limit' => $normalized['usage_limit'],
                    'usage_count' => (int) $before->usage_count,
                    'starts_at' => $normalized['starts_at'],
                    'ends_at' => $normalized['ends_at'],
                ], $normalized['conditions']);
            }

            $mustVersion = (int) $before->usage_count > 0
                || $before->status !== 'draft'
                || $this->wasPreviouslyActivated($id);

            $currentVersion = max(1, (int) $before->version);
            $newVersion = $mustVersion ? ($currentVersion + 1) : $currentVersion;

            $updateRow = [
                'code' => $code,
                'name' => $normalized['name'],
                'kind' => $normalized['kind'],
                'value' => $normalized['value'],
                'max_discount' => $normalized['max_discount'],
                'min_order' => $normalized['min_order'],
                'budget_limit' => $normalized['budget_limit'],
                'usage_limit' => $normalized['usage_limit'],
                'stackable' => $normalized['stackable'],
                'priority' => $normalized['priority'],
                'conditions' => $conditionsJson,
                'starts_at' => $normalized['starts_at'],
                'ends_at' => $normalized['ends_at'],
                'version' => $newVersion,
                'updated_at' => now(),
            ];

            DB::table('promotions')->where('id', $id)->update($updateRow);

            $afterRow = DB::table('promotions')->find($id);
            $beforeFlat = $this->flatSnapshot((array) $before);
            $afterFlat = $this->flatSnapshot((array) $afterRow);
            $diff = AuditService::diff($beforeFlat, $afterFlat);
            $reason = isset($data['reason']) ? mb_substr(trim((string) $data['reason']), 0, 255) : null;

            if ($newVersion > $currentVersion) {
                $this->recordVersionSnapshot($afterRow, (int) $actor->id, $reason);
            }

            AuditService::record(
                'e03.promotion.updated',
                'promotion',
                $id,
                [
                    'code' => $code,
                    'version_before' => $currentVersion,
                    'version_after' => $newVersion,
                    'version_incremented' => $newVersion > $currentVersion,
                    'changes' => $diff,
                ],
                $beforeFlat,
                $afterFlat,
                $reason !== '' ? $reason : null,
                actorId: (int) $actor->id
            );
        }, 3);

        return $this->findOrFail($id);
    }

    /**
     * E03.03 — Kiểm tra toàn bộ điều kiện trước khi chuyển trạng thái sang `active`.
     */
    public function activate(int $id, object $actor): object
    {
        DB::transaction(function () use ($id, $actor): void {
            $promo = DB::table('promotions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($promo !== null, 404, 'Không tìm thấy chương trình khuyến mãi.');

            $conditions = PromotionRuleEngine::decodeConditions($promo->conditions ?? null);
            $this->validateForActivation($promo, $conditions);

            $beforeFlat = $this->flatSnapshot((array) $promo);

            DB::table('promotions')->where('id', $id)->update([
                'status' => 'active',
                'updated_at' => now(),
            ]);

            $afterRow = DB::table('promotions')->find($id);
            $afterFlat = $this->flatSnapshot((array) $afterRow);

            $this->recordVersionSnapshot($afterRow, (int) $actor->id, 'Kích hoạt chương trình');

            AuditService::record(
                'e03.promotion.activated',
                'promotion',
                $id,
                ['code' => $promo->code, 'version' => (int) $promo->version],
                $beforeFlat,
                $afterFlat,
                actorId: (int) $actor->id
            );
        }, 3);

        return $this->findOrFail($id);
    }

    /**
     * E03.04 — Tạm dừng chương trình (chặn áp dụng mới, giữ nguyên đơn cũ và lịch sử).
     */
    public function pause(int $id, object $actor, ?string $reason = null): object
    {
        DB::transaction(function () use ($id, $actor, $reason): void {
            $promo = DB::table('promotions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($promo !== null, 404, 'Không tìm thấy chương trình khuyến mãi.');

            $beforeFlat = $this->flatSnapshot((array) $promo);
            DB::table('promotions')->where('id', $id)->update([
                'status' => 'paused',
                'updated_at' => now(),
            ]);

            $afterFlat = $this->flatSnapshot((array) DB::table('promotions')->find($id));
            $cleanReason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;

            AuditService::record(
                'e03.promotion.paused',
                'promotion',
                $id,
                ['code' => $promo->code, 'version' => (int) $promo->version],
                $beforeFlat,
                $afterFlat,
                $cleanReason !== '' ? $cleanReason : null,
                actorId: (int) $actor->id
            );
        }, 3);

        return $this->findOrFail($id);
    }

    /**
     * E03.04 — Không xóa cứng CT đang chạy/tạm dừng/đã từng sử dụng (409). Chỉ cho xóa bản nháp chưa dùng.
     */
    public function delete(int $id, object $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $promo = DB::table('promotions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($promo !== null, 404, 'Không tìm thấy chương trình khuyến mãi.');

            $usedOrActive = $promo->status !== 'draft'
                || (int) $promo->usage_count > 0
                || (int) $promo->budget_used > 0
                || $this->wasPreviouslyActivated($id)
                || $this->wasPreviouslyApplied($id);

            abort_if(
                $usedOrActive,
                409,
                'Không thể xóa chương trình khuyến mãi đã kích hoạt hoặc đã phát sinh lượt sử dụng. Hãy sử dụng chức năng Tạm dừng.'
            );

            $beforeFlat = $this->flatSnapshot((array) $promo);
            DB::table('promotions')->where('id', $id)->delete();

            AuditService::record(
                'e03.promotion.deleted',
                'promotion',
                $id,
                ['code' => $promo->code],
                $beforeFlat,
                null,
                actorId: (int) $actor->id
            );
        }, 3);
    }

    /**
     * E03.24 — Áp dụng tự động các khuyến mãi hợp lệ lên đơn hàng đang mở một cách nguyên tử.
     *
     * @return array<string, mixed>
     */
    public function applyToOrder(int $orderId, string $requestKey, object $actor, ?CarbonImmutable $at = null): array
    {
        $payload = [
            'order_id' => $orderId,
            'at' => $at?->toIso8601String(),
        ];

        return IdempotencyService::run(
            'e03.order.apply_promotion',
            $requestKey,
            $payload,
            function () use ($orderId, $actor, $at): array {
                $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
                abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
                abort_unless($order->status === 'open', 409, 'Chỉ áp dụng khuyến mãi cho đơn hàng đang mở.');
                abort_if($order->voucher_id !== null, 409, 'Đơn đang áp dụng voucher, không thể áp khuyến mãi cùng lúc.');

                $hasManualDiscount = (int) $order->discount_amount > 0 && ! DB::table('audit_logs')
                    ->where('action', 'e03.promotion.applied')
                    ->where('subject_type', 'order')
                    ->where('subject_id', $orderId)
                    ->exists();
                abort_if($hasManualDiscount, 409, 'Đơn hàng đã có giảm giá thủ công.');

                $lockedPromos = DB::table('promotions')
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $evaluation = $this->ruleEngine->evaluateOrder($orderId, $at, $lockedPromos);
                if ($evaluation['applied'] === []) {
                    return [
                        'resource_type' => 'order',
                        'resource_id' => $orderId,
                        'applied' => [],
                        'rejected' => $evaluation['rejected'],
                        'gift_items' => [],
                        'subtotal' => $evaluation['subtotal'],
                        'total_discount' => 0,
                        'subtotal_after_discount' => $evaluation['subtotal'],
                        'status_code' => 200,
                    ];
                }

                $now = now();
                $insertedGiftItems = [];
                $confirmedBatchId = DB::table('order_batches')
                    ->where('order_id', $orderId)
                    ->where('status', 'confirmed')
                    ->orderByDesc('id')
                    ->value('id');

                foreach ($evaluation['applied'] as $appliedItem) {
                    foreach ($appliedItem['gift_items'] ?? [] as $gift) {
                        if (! empty($gift['already_in_order'])) {
                            continue;
                        }
                        abort_unless($confirmedBatchId !== null, 409, 'Đơn hàng chưa có lượt gọi món đã xác nhận để thêm quà tặng.');
                        $giftOrderItemId = $this->insertGiftOrderItem(
                            (int) $confirmedBatchId,
                            $gift,
                            (string) $appliedItem['code'],
                            (string) ($order->channel ?? 'dine_in'),
                            $now
                        );
                        $gift['order_item_id'] = $giftOrderItemId;
                        $insertedGiftItems[] = $gift;
                    }
                }

                $activeLines = DB::table('order_items as i')
                    ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                    ->where('b.order_id', $orderId)
                    ->where('b.status', 'confirmed')
                    ->where('i.status', '!=', 'cancelled')
                    ->orderBy('i.id')
                    ->get(['i.id', 'i.line_total']);

                $newSubtotal = (int) $activeLines->sum('line_total');
                $newDiscount = min((int) $order->discount_amount + (int) $evaluation['total_discount'], $newSubtotal);
                $reasonString = $this->buildOrderDiscountReason($order->discount_reason ?? null, $evaluation['applied'], $newDiscount);

                $orderUpdate = [
                    'discount_amount' => $newDiscount,
                    'discount_reason' => $reasonString,
                    'discount_by' => (int) $actor->id,
                    'updated_at' => $now,
                ];
                if (Schema::hasColumn('orders', 'promotion_id') && empty($order->promotion_id)) {
                    $orderUpdate['promotion_id'] = (int) $evaluation['applied'][0]['promotion_id'];
                }

                DB::table('orders')->where('id', $orderId)->update($orderUpdate);

                // Cập nhật discount_allocated trên từng dòng món theo MoneyService (BR-02).
                if (Schema::hasColumn('order_items', 'discount_allocated') && $activeLines->isNotEmpty()) {
                    $shares = MoneyService::allocateDiscount($activeLines, $newDiscount);
                    foreach ($shares as $lineId => $share) {
                        DB::table('order_items')->where('id', $lineId)->update([
                            'discount_allocated' => $share,
                            'updated_at' => $now,
                        ]);
                    }
                }

                // Cập nhật nguyên tử usage_count & budget_used trên promotions.
                foreach ($evaluation['applied'] as $appliedItem) {
                    $promoId = (int) $appliedItem['promotion_id'];
                    $promoDiscount = (int) $appliedItem['discount_amount'];
                    DB::table('promotions')->where('id', $promoId)->update([
                        'usage_count' => DB::raw('usage_count + 1'),
                        'budget_used' => DB::raw('budget_used + ' . $promoDiscount),
                        'updated_at' => $now,
                    ]);
                }

                AuditService::record(
                    'e03.promotion.applied',
                    'order',
                    $orderId,
                    [
                        'order_id' => $orderId,
                        'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
                        'branch_id' => $order->branch_id !== null ? (int) $order->branch_id : null,
                        'subtotal_before' => $evaluation['subtotal'],
                        'subtotal_after_gifts' => $newSubtotal,
                        'discount_added' => (int) $evaluation['total_discount'],
                        'order_discount_total' => $newDiscount,
                        'applied' => array_map(static fn (array $item): array => [
                            'promotion_id' => $item['promotion_id'],
                            'code' => $item['code'],
                            'name' => $item['name'],
                            'version' => $item['version'],
                            'kind' => $item['kind'],
                            'discount_amount' => $item['discount_amount'],
                            'gift_items' => $item['gift_items'],
                        ], $evaluation['applied']),
                        'inserted_gift_items' => $insertedGiftItems,
                    ],
                    ['discount_amount' => (int) $order->discount_amount, 'discount_reason' => $order->discount_reason],
                    ['discount_amount' => $newDiscount, 'discount_reason' => $reasonString],
                    $reasonString,
                    $order->branch_id !== null ? (int) $order->branch_id : null,
                    (int) $actor->id
                );

                return [
                    'resource_type' => 'order',
                    'resource_id' => $orderId,
                    'applied' => $evaluation['applied'],
                    'rejected' => $evaluation['rejected'],
                    'gift_items' => $evaluation['gift_items'],
                    'subtotal' => $newSubtotal,
                    'total_discount' => (int) $evaluation['total_discount'],
                    'order_discount_total' => $newDiscount,
                    'subtotal_after_discount' => max(0, $newSubtotal - $newDiscount),
                    'discount_reason' => $reasonString,
                    'status_code' => 200,
                ];
            },
            actorId: (int) $actor->id
        );
    }

    /**
     * Thêm dòng quà tặng (buy_x_get_y) vào batch đã xác nhận và giữ kho BOM nguyên tử (BR-03).
     *
     * @param  array<string, mixed>  $gift
     */
    private function insertGiftOrderItem(int $batchId, array $gift, string $promoCode, string $channel, mixed $now): int
    {
        $productId = (int) $gift['product_id'];
        $qty = max(1, (int) $gift['quantity']);
        $unitPrice = max(0, (int) $gift['unit_price']);
        $lineTotal = $unitPrice * $qty;

        $requirements = InventoryService::requirementsForItem((object) [
            'product_id' => $productId,
            'product_size_id' => null,
            'topping_ids' => '[]',
            'option_value_ids' => '[]',
            'quantity' => $qty,
            'channel' => $channel,
        ]);

        ksort($requirements);
        foreach ($requirements as $ingredientId => $milli) {
            $ingredient = DB::table('ingredients')->where('id', $ingredientId)->lockForUpdate()->first();
            abort_unless($ingredient !== null && (int) $ingredient->active === 1, 409, 'Nguyên liệu của món tặng hiện không khả dụng.');

            $hasLots = DB::table('stock_lots')->where('ingredient_id', $ingredientId)->exists();
            $usableStock = $hasLots ? min((int) $ingredient->stock_milli, StockLots::usable($ingredient)) : (int) $ingredient->stock_milli;
            $available = $usableStock - (int) $ingredient->reserved_milli;

            abort_if(
                $available < $milli,
                409,
                sprintf(
                    'Không đủ %s cho món tặng: còn %s %s, cần %s %s.',
                    $ingredient->name,
                    Stock::format($available),
                    $ingredient->unit,
                    Stock::format($milli),
                    $ingredient->unit
                )
            );

            DB::table('ingredients')->where('id', $ingredientId)->update([
                'reserved_milli' => (int) $ingredient->reserved_milli + $milli,
                'updated_at' => $now,
            ]);
        }

        $product = DB::table('products')->find($productId);
        $itemId = (int) DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'product_size_id' => null,
            'name_snapshot' => (string) ($product->name ?? $gift['product_name'] ?? 'Quà tặng KM'),
            'size_name_snapshot' => null,
            'unit_price' => $unitPrice,
            'quantity' => $qty,
            'line_total' => $lineTotal,
            'discount_allocated' => $lineTotal,
            'topping_ids' => '[]',
            'toppings_snapshot' => '[]',
            'option_value_ids' => '[]',
            'options_snapshot' => '[]',
            'note' => 'Quà tặng KM: '.$promoCode,
            'status' => 'pending',
            'station_code' => $product->station_code ?? 'bar',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($requirements as $ingredientId => $milli) {
            DB::table('stock_reservations')->insert([
                'order_item_id' => $itemId,
                'ingredient_id' => $ingredientId,
                'quantity_milli' => $milli,
                'status' => 'reserved',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $itemId;
    }

    /**
     * Validate toàn bộ điều kiện trước khi kích hoạt (E03.03).
     *
     * @param  array<string, mixed>  $conditions
     */
    public function validateForActivation(object $promo, array $conditions): void
    {
        abort_if(trim((string) $promo->name) === '', 422, 'Tên chương trình khuyến mãi không được để trống.');

        if (! empty($promo->starts_at) && ! empty($promo->ends_at)) {
            $startsAt = CarbonImmutable::parse((string) $promo->starts_at, PromotionRuleEngine::TIMEZONE);
            $endsAt = CarbonImmutable::parse((string) $promo->ends_at, PromotionRuleEngine::TIMEZONE);
            abort_if($startsAt->gte($endsAt), 422, 'Thời gian bắt đầu phải nhỏ hơn thời gian kết thúc.');
        }

        $kind = (string) $promo->kind;
        $value = (int) $promo->value;

        if ($kind === 'percent') {
            abort_if($value < 1 || $value > 100, 422, 'Khuyến mãi phần trăm phải có giá trị từ 1 đến 100.');
        } elseif ($kind === 'fixed_amount') {
            abort_if($value < 1, 422, 'Khuyến mãi giảm số tiền phải có giá trị lớn hơn 0.');
        } elseif ($kind === 'buy_x_get_y') {
            $cfg = $conditions['buy_x_get_y'] ?? [];
            $buyQty = (int) ($cfg['buy_qty'] ?? 0);
            $getQty = (int) ($cfg['get_qty'] ?? 0);
            abort_if($buyQty < 1 || $getQty < 1, 422, 'Số lượng mua X và tặng Y phải lớn hơn hoặc bằng 1.');

            $targetIds = array_values(array_filter(array_map('intval', $cfg['target_product_ids'] ?? [])));
            if ($targetIds !== []) {
                $count = DB::table('products')->whereIntegerInRaw('id', $targetIds)->count();
                abort_unless($count === count($targetIds), 422, 'Sản phẩm điều kiện mua X không tồn tại.');
            }

            $giftId = ! empty($cfg['gift_product_id']) ? (int) $cfg['gift_product_id'] : null;
            if ($giftId !== null) {
                $gift = DB::table('products')->find($giftId);
                abort_unless($gift !== null && (bool) $gift->available, 422, 'Sản phẩm tặng Y không tồn tại hoặc đang ngừng bán.');
            } elseif ($targetIds === [] && empty($conditions['category_ids'])) {
                abort(422, 'Vui lòng chọn sản phẩm/danh mục mua X hoặc sản phẩm tặng Y.');
            }
        } elseif ($kind === 'combo') {
            $comboIds = array_values(array_filter(array_map('intval', $conditions['combo_ids'] ?? [])));
            abort_if($comboIds === [], 422, 'Vui lòng chọn ít nhất một combo áp dụng.');
            $comboCount = DB::table('combo_deals')->whereIntegerInRaw('id', $comboIds)->count();
            abort_unless($comboCount === count($comboIds), 422, 'Có combo đã chọn không tồn tại.');

            $mode = ($conditions['combo_discount_mode'] ?? 'fixed_amount') === 'percent' ? 'percent' : 'fixed_amount';
            if ($mode === 'percent') {
                abort_if($value < 1 || $value > 100, 422, 'Phần trăm giảm combo phải từ 1 đến 100.');
            } else {
                abort_if($value < 1, 422, 'Số tiền giảm combo phải lớn hơn 0.');
            }
        } else {
            abort(422, 'Loại khuyến mãi không hợp lệ.');
        }

        if ($promo->max_discount !== null) {
            abort_if((int) $promo->max_discount < 0, 422, 'Mức giảm tối đa không hợp lệ.');
        }
        if ($promo->budget_limit !== null) {
            abort_if((int) $promo->budget_limit < 1, 422, 'Ngân sách khuyến mãi phải lớn hơn 0.');
            abort_if((int) $promo->budget_limit < (int) $promo->budget_used, 422, 'Ngân sách mới không được nhỏ hơn phần đã sử dụng.');
        }
        if ($promo->usage_limit !== null) {
            abort_if((int) $promo->usage_limit < 1, 422, 'Giới hạn lượt dùng phải lớn hơn hoặc bằng 1.');
            abort_if((int) $promo->usage_limit < (int) $promo->usage_count, 422, 'Giới hạn lượt dùng không được nhỏ hơn số lượt đã dùng.');
        }

        // Validate Happy Hour.
        $hh = $conditions['happy_hour'] ?? [];
        if (! empty($hh['enabled'])) {
            $startHm = (string) ($hh['start_hm'] ?? '');
            $endHm = (string) ($hh['end_hm'] ?? '');
            abort_unless(
                preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startHm) === 1
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $endHm) === 1
                && $startHm !== $endHm,
                422,
                'Khung giờ Happy Hour không hợp lệ (định dạng HH:MM và giờ bắt đầu khác giờ kết thúc).'
            );
        }

        // Validate days_of_week.
        foreach ($conditions['days_of_week'] ?? [] as $day) {
            abort_if(! is_numeric($day) || (int) $day < 1 || (int) $day > 7, 422, 'Ngày trong tuần phải từ 1 (Thứ 2) đến 7 (Chủ nhật).');
        }

        // Validate holiday dates.
        $holiday = $conditions['holiday'] ?? [];
        if (! empty($holiday['enabled'])) {
            foreach ($holiday['dates'] ?? [] as $dateStr) {
                $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $dateStr);
                abort_unless($parsed !== false && $parsed->format('Y-m-d') === (string) $dateStr, 422, 'Ngày lễ phải theo định dạng YYYY-MM-DD.');
            }
        }

        // Validate product_ids, category_ids, branch_ids, channels, tiers.
        $productIds = array_values(array_filter(array_map('intval', $conditions['product_ids'] ?? [])));
        if ($productIds !== []) {
            abort_unless(DB::table('products')->whereIntegerInRaw('id', $productIds)->count() === count($productIds), 422, 'Có sản phẩm áp dụng không tồn tại.');
        }

        $categoryIds = array_values(array_filter(array_map('intval', $conditions['category_ids'] ?? [])));
        if ($categoryIds !== []) {
            abort_unless(DB::table('categories')->whereIntegerInRaw('id', $categoryIds)->count() === count($categoryIds), 422, 'Có danh mục áp dụng không tồn tại.');
        }

        $branchIds = array_values(array_filter(array_map('intval', $conditions['branch_ids'] ?? [])));
        if ($branchIds !== []) {
            abort_unless(DB::table('branches')->whereIntegerInRaw('id', $branchIds)->count() === count($branchIds), 422, 'Có chi nhánh áp dụng không tồn tại.');
        }

        foreach ($conditions['channels'] ?? [] as $ch) {
            abort_unless(array_key_exists((string) $ch, PromotionRuleEngine::CHANNELS), 422, 'Kênh bán hàng không hợp lệ.');
        }

        $tiers = array_values(array_filter(array_map(static fn ($t): string => mb_strtolower(trim((string) $t)), $conditions['tiers'] ?? [])));
        if ($tiers !== []) {
            $knownTiers = array_unique(array_merge(
                ['standard', 'silver', 'gold', 'vip', 'diamond', 'platinum'],
                DB::table('membership_tiers')->pluck('code')->map(static fn ($c): string => mb_strtolower((string) $c))->all()
            ));
            foreach ($tiers as $t) {
                abort_unless(in_array($t, $knownTiers, true), 422, 'Hạng thành viên "' . $t . '" không hợp lệ.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeInput(array $data): array
    {
        $rawConditions = is_array($data['conditions'] ?? null) ? $data['conditions'] : [];
        $defaults = PromotionRuleEngine::defaultConditions();

        $days = array_values(array_unique(array_filter(
            array_map('intval', (array) ($rawConditions['days_of_week'] ?? [])),
            static fn (int $d): bool => $d >= 1 && $d <= 7
        )));
        sort($days);

        $holidayDates = $rawConditions['holiday']['dates'] ?? [];
        if (is_string($holidayDates)) {
            $holidayDates = preg_split('/[\s,;]+/', $holidayDates, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $holidayDates = array_values(array_unique(array_filter(array_map('trim', (array) $holidayDates))));

        $allowStack = $rawConditions['allow_stack_with'] ?? [];
        if (is_string($allowStack)) {
            $allowStack = preg_split('/[\s,;]+/', $allowStack, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $conditions = [
            'happy_hour' => [
                'enabled' => ! empty($rawConditions['happy_hour']['enabled']),
                'start_hm' => trim((string) ($rawConditions['happy_hour']['start_hm'] ?? '')),
                'end_hm' => trim((string) ($rawConditions['happy_hour']['end_hm'] ?? '')),
            ],
            'days_of_week' => $days,
            'holiday' => [
                'enabled' => ! empty($rawConditions['holiday']['enabled']),
                'dates' => $holidayDates,
                'name' => mb_substr(trim((string) ($rawConditions['holiday']['name'] ?? '')), 0, 80),
            ],
            'birthday' => [
                'enabled' => ! empty($rawConditions['birthday']['enabled']),
                'window_days' => max(0, (int) ($rawConditions['birthday']['window_days'] ?? 0)),
                'limit_per_year' => max(1, (int) ($rawConditions['birthday']['limit_per_year'] ?? 1)),
            ],
            'new_customer' => ! empty($rawConditions['new_customer']),
            'tiers' => array_values(array_unique(array_filter(array_map(
                static fn ($v): string => mb_strtolower(trim((string) $v)),
                (array) ($rawConditions['tiers'] ?? [])
            )))),
            'product_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($rawConditions['product_ids'] ?? []))))),
            'category_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($rawConditions['category_ids'] ?? []))))),
            'combo_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($rawConditions['combo_ids'] ?? []))))),
            'combo_discount_mode' => ($rawConditions['combo_discount_mode'] ?? 'fixed_amount') === 'percent' ? 'percent' : 'fixed_amount',
            'buy_x_get_y' => [
                'buy_qty' => max(1, (int) ($rawConditions['buy_x_get_y']['buy_qty'] ?? $defaults['buy_x_get_y']['buy_qty'])),
                'get_qty' => max(1, (int) ($rawConditions['buy_x_get_y']['get_qty'] ?? $defaults['buy_x_get_y']['get_qty'])),
                'target_product_ids' => array_values(array_unique(array_filter(array_map(
                    'intval',
                    (array) ($rawConditions['buy_x_get_y']['target_product_ids'] ?? [])
                )))),
                'gift_product_id' => ! empty($rawConditions['buy_x_get_y']['gift_product_id'])
                    ? (int) $rawConditions['buy_x_get_y']['gift_product_id']
                    : null,
            ],
            'min_order_basis' => ($rawConditions['min_order_basis'] ?? 'before_discount') === 'after_discount' ? 'after_discount' : 'before_discount',
            'branch_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($rawConditions['branch_ids'] ?? []))))),
            'channels' => array_values(array_unique(array_filter(array_map('strval', (array) ($rawConditions['channels'] ?? []))))),
            'per_customer_limit' => isset($rawConditions['per_customer_limit']) && $rawConditions['per_customer_limit'] !== ''
                ? max(1, (int) $rawConditions['per_customer_limit'])
                : null,
            'per_order_limit' => isset($rawConditions['per_order_limit']) && $rawConditions['per_order_limit'] !== ''
                ? max(1, (int) $rawConditions['per_order_limit'])
                : null,
            'allow_stack_with' => array_values(array_unique(array_filter(array_map('strval', (array) $allowStack)))),
            'strict_budget' => array_key_exists('strict_budget', $rawConditions) ? (bool) $rawConditions['strict_budget'] : true,
            'budget_overflow_action' => ($rawConditions['budget_overflow_action'] ?? 'cap') === 'block' ? 'block' : 'cap',
            'description' => mb_substr(trim((string) ($rawConditions['description'] ?? '')), 0, 500),
        ];

        $startsAt = ! empty($data['starts_at'])
            ? CarbonImmutable::parse((string) $data['starts_at'], PromotionRuleEngine::TIMEZONE)->toDateTimeString()
            : null;
        $endsAt = ! empty($data['ends_at'])
            ? CarbonImmutable::parse((string) $data['ends_at'], PromotionRuleEngine::TIMEZONE)->toDateTimeString()
            : null;

        return [
            'code' => strtoupper(trim((string) ($data['code'] ?? ''))),
            'name' => trim((string) $data['name']),
            'kind' => (string) $data['kind'],
            'value' => max(0, (int) ($data['value'] ?? 0)),
            'max_discount' => isset($data['max_discount']) && $data['max_discount'] !== '' ? max(0, (int) $data['max_discount']) : null,
            'min_order' => max(0, (int) ($data['min_order'] ?? 0)),
            'budget_limit' => isset($data['budget_limit']) && $data['budget_limit'] !== '' ? max(0, (int) $data['budget_limit']) : null,
            'usage_limit' => isset($data['usage_limit']) && $data['usage_limit'] !== '' ? max(1, (int) $data['usage_limit']) : null,
            'stackable' => ! empty($data['stackable']),
            'priority' => (int) ($data['priority'] ?? 0),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'conditions' => $conditions,
        ];
    }

    private function hydrate(object $row): object
    {
        $row->conditions_decoded = PromotionRuleEngine::decodeConditions($row->conditions ?? null);
        $row->kind_label = PromotionRuleEngine::KINDS[$row->kind] ?? (string) $row->kind;
        $row->status_label = self::STATUSES[$row->status] ?? (string) $row->status;

        return $row;
    }

    private function generateUniqueCode(): string
    {
        do {
            $code = DocumentSequenceService::next('KM', period: 'global', pad: 5);
        } while (DB::table('promotions')->where('code', $code)->exists());

        return $code;
    }

    private function wasPreviouslyActivated(int $promotionId): bool
    {
        return DB::table('audit_logs')
            ->where('subject_type', 'promotion')
            ->where('subject_id', $promotionId)
            ->where('action', 'e03.promotion.activated')
            ->exists();
    }

    private function wasPreviouslyApplied(int $promotionId): bool
    {
        $logs = DB::table('audit_logs')
            ->where('action', 'e03.promotion.applied')
            ->where('subject_type', 'order')
            ->get(['details']);

        foreach ($logs as $log) {
            $details = json_decode((string) $log->details, true) ?: [];
            foreach ($details['applied'] ?? [] as $item) {
                if ((int) ($item['promotion_id'] ?? 0) === $promotionId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Đảm bảo toàn bộ giá trị là scalar/string trước khi truyền vào AuditService::diff().
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function flatSnapshot(array $row): array
    {
        $flat = [];
        foreach ($row as $key => $val) {
            $flat[$key] = is_array($val) || is_object($val)
                ? json_encode($val, JSON_UNESCAPED_UNICODE)
                : $val;
        }

        return $flat;
    }

    private function recordVersionSnapshot(?object $promo, int $actorId, ?string $reason): void
    {
        if ($promo === null || ! Schema::hasTable('promotion_versions')) {
            return;
        }

        $columns = Schema::getColumnListing('promotion_versions');
        $payload = json_encode([
            'code' => $promo->code,
            'name' => $promo->name,
            'kind' => $promo->kind,
            'value' => (int) $promo->value,
            'max_discount' => $promo->max_discount !== null ? (int) $promo->max_discount : null,
            'min_order' => (int) $promo->min_order,
            'budget_limit' => $promo->budget_limit !== null ? (int) $promo->budget_limit : null,
            'usage_limit' => $promo->usage_limit !== null ? (int) $promo->usage_limit : null,
            'stackable' => (bool) $promo->stackable,
            'priority' => (int) $promo->priority,
            'conditions' => PromotionRuleEngine::decodeConditions($promo->conditions ?? null),
            'starts_at' => $promo->starts_at,
            'ends_at' => $promo->ends_at,
        ], JSON_UNESCAPED_UNICODE);

        $candidate = [
            'promotion_id' => (int) $promo->id,
            'version' => (int) $promo->version,
            'snapshot' => $payload,
            'payload' => $payload,
            'conditions' => $promo->conditions,
            'code' => $promo->code,
            'name' => $promo->name,
            'kind' => $promo->kind,
            'value' => (int) $promo->value,
            'reason' => $reason,
            'created_by' => $actorId,
            'changed_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $insert = array_intersect_key($candidate, array_flip($columns));
        if ($insert !== [] && isset($insert['promotion_id'], $insert['version'])) {
            $exists = DB::table('promotion_versions')
                ->where('promotion_id', (int) $promo->id)
                ->where('version', (int) $promo->version)
                ->exists();
            if (! $exists) {
                DB::table('promotion_versions')->insert($insert);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $applied
     */
    private function buildOrderDiscountReason(?string $existingReason, array $applied, int $totalDiscount): string
    {
        $tags = [];
        foreach ($applied as $item) {
            $tags[] = $item['code'].'#v'.$item['version'].':-'.$item['discount_amount'];
        }
        $prefix = 'KM ['.implode(';', $tags).']';
        $summary = 'Tổng giảm '.MoneyService::formatVnd($totalDiscount);
        $base = $existingReason ? trim($existingReason).' · '.$prefix : $prefix.' · '.$summary;

        return Str::limit($base, 250, '');
    }
}
