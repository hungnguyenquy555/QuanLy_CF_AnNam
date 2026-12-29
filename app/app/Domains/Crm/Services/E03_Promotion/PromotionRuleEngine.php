<?php

namespace App\Domains\Crm\Services\E03_Promotion;

use App\Domains\Shared\InventoryService;
use App\Support\ComboLines;
use App\Support\StockLots;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E03.05..E03.24 — Rule engine đánh giá điều kiện, ưu tiên, xung đột và cộng dồn khuyến mãi.
 *
 * Quy ước ưu tiên & cộng dồn (BR-02, E03.23):
 * - Các khuyến mãi `active` đạt điều kiện được sắp theo: `priority` GIẢM DẦN (số lớn hơn ưu tiên trước),
 *   nếu bằng nhau xét mức giảm tiềm năng trên đơn GIẢM DẦN, nếu vẫn bằng nhau xét `id` TĂNG DẦN.
 * - Khuyến mãi có `stackable = false` chặn các khuyến mãi xếp sau (không cộng dồn).
 * - Khuyến mãi có `stackable = true` áp dụng nối tiếp trên phần tiền còn lại (`subtotal - previous_discounts`),
 *   tuân thủ `allow_stack_with` (nếu khai báo) và tuyệt đối không giảm tổng đơn xuống dưới 0.
 * - Lớp này CHỈ ĐỌC (không ghi DB).
 */
final class PromotionRuleEngine
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /**
     * @var array<string, string>
     */
    public const KINDS = [
        'percent' => 'Giảm theo phần trăm (%)',
        'fixed_amount' => 'Giảm số tiền cố định (VND)',
        'buy_x_get_y' => 'Mua X tặng Y',
        'combo' => 'Khuyến mãi theo Combo',
    ];

    /**
     * @var array<string, string>
     */
    public const CHANNELS = [
        'dine_in' => 'Tại bàn',
        'takeaway' => 'Mang đi',
        'delivery' => 'Giao hàng',
    ];

    /**
     * @var array<string, string>
     */
    public const DAYS_OF_WEEK = [
        1 => 'Thứ 2',
        2 => 'Thứ 3',
        3 => 'Thứ 4',
        4 => 'Thứ 5',
        5 => 'Thứ 6',
        6 => 'Thứ 7',
        7 => 'Chủ nhật',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function defaultConditions(): array
    {
        return [
            'happy_hour' => ['enabled' => false, 'start_hm' => '', 'end_hm' => ''],
            'days_of_week' => [],
            'holiday' => ['enabled' => false, 'dates' => [], 'name' => ''],
            'birthday' => ['enabled' => false, 'window_days' => 0, 'limit_per_year' => 1],
            'new_customer' => false,
            'tiers' => [],
            'product_ids' => [],
            'category_ids' => [],
            'combo_ids' => [],
            'combo_discount_mode' => 'fixed_amount',
            'buy_x_get_y' => [
                'buy_qty' => 1,
                'get_qty' => 1,
                'target_product_ids' => [],
                'gift_product_id' => null,
            ],
            'min_order_basis' => 'before_discount',
            'branch_ids' => [],
            'channels' => [],
            'per_customer_limit' => null,
            'per_order_limit' => null,
            'allow_stack_with' => [],
            'strict_budget' => true,
            'budget_overflow_action' => 'cap',
            'description' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeConditions(?string $raw): array
    {
        $defaults = self::defaultConditions();
        if ($raw === null || trim($raw) === '') {
            return $defaults;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $defaults;
        }

        $merged = array_replace_recursive($defaults, $decoded);

        // Preserve list arrays without numeric-key merging surprises from array_replace_recursive.
        foreach (['days_of_week', 'tiers', 'product_ids', 'category_ids', 'combo_ids', 'branch_ids', 'channels', 'allow_stack_with'] as $listKey) {
            if (isset($decoded[$listKey]) && is_array($decoded[$listKey])) {
                $merged[$listKey] = array_values($decoded[$listKey]);
            }
        }
        if (isset($decoded['holiday']['dates']) && is_array($decoded['holiday']['dates'])) {
            $merged['holiday']['dates'] = array_values($decoded['holiday']['dates']);
        }
        if (isset($decoded['buy_x_get_y']['target_product_ids']) && is_array($decoded['buy_x_get_y']['target_product_ids'])) {
            $merged['buy_x_get_y']['target_product_ids'] = array_values($decoded['buy_x_get_y']['target_product_ids']);
        }

        return $merged;
    }

    /**
     * Đánh giá khuyến mãi cho một đơn hàng thật trong DB.
     *
     * @param  Collection<int, object>|null  $promotionsOverride
     * @return array<string, mixed>
     */
    public function evaluateOrder(int $orderId, ?CarbonImmutable $at = null, ?Collection $promotionsOverride = null): array
    {
        $order = DB::table('orders')->find($orderId);
        abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

        $items = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('b.order_id', $orderId)
            ->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')
            ->get([
                'i.id',
                'i.product_id',
                'i.product_size_id',
                'i.name_snapshot',
                'i.unit_price',
                'i.quantity',
                'i.line_total',
                'i.note',
                'i.options_snapshot',
                'p.category_id',
                ...(Schema::hasColumn('order_items', 'combo_id') ? ['i.combo_id'] : []),
            ])
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'product_id' => (int) $row->product_id,
                'product_size_id' => $row->product_size_id !== null ? (int) $row->product_size_id : null,
                'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
                'name' => (string) $row->name_snapshot,
                'unit_price' => (int) $row->unit_price,
                'quantity' => (int) $row->quantity,
                'line_total' => (int) $row->line_total,
                'note' => (string) ($row->note ?? ''),
                'combo_id' => isset($row->combo_id) ? (int) $row->combo_id : (ComboLines::of($row->options_snapshot)['combo_id'] ?? null),
                'combo_sale' => ComboLines::of($row->options_snapshot),
            ])
            ->all();

        $branchId = $order->branch_id !== null
            ? (int) $order->branch_id
            : $this->readDefaultBranchId();

        return $this->evaluateContext([
            'order_id' => (int) $order->id,
            'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
            'branch_id' => $branchId,
            'channel' => (string) ($order->channel ?? 'dine_in'),
            'items' => $items,
        ], $at, $promotionsOverride);
    }

    /**
     * Đánh giá khuyến mãi từ payload xem trước (giỏ hàng / POS chưa tạo hoặc đã có order_id).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function evaluatePreview(array $input, ?CarbonImmutable $at = null): array
    {
        if (! empty($input['order_id'])) {
            return $this->evaluateOrder((int) $input['order_id'], $at);
        }

        $rawItems = $input['items'] ?? [];
        $productIds = array_values(array_unique(array_filter(array_map(
            fn (array $row): int => (int) ($row['product_id'] ?? 0),
            $rawItems
        ))));
        $products = $productIds !== []
            ? DB::table('products')->whereIntegerInRaw('id', $productIds)->get()->keyBy('id')
            : collect();

        $items = [];
        foreach ($rawItems as $idx => $row) {
            $pid = (int) ($row['product_id'] ?? 0);
            $product = $products->get($pid);
            abort_unless($product !== null, 422, 'Sản phẩm #'.$pid.' không tồn tại.');

            $qty = max(1, (int) ($row['quantity'] ?? 1));
            $sizeId = isset($row['product_size_id']) && $row['product_size_id'] !== '' ? (int) $row['product_size_id'] : null;
            $unitPrice = (int) $product->price;
            if ($sizeId !== null) {
                $size = DB::table('product_sizes')->where('id', $sizeId)->where('product_id', $pid)->first();
                abort_unless($size !== null, 422, 'Size #'.$sizeId.' không hợp lệ cho sản phẩm.');
                $unitPrice = (int) $size->price;
            }

            $items[] = [
                'id' => $idx + 1,
                'product_id' => $pid,
                'product_size_id' => $sizeId,
                'category_id' => $product->category_id !== null ? (int) $product->category_id : null,
                'name' => (string) $product->name,
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'line_total' => $unitPrice * $qty,
                'note' => (string) ($row['note'] ?? ''),
                'combo_id' => isset($row['combo_id']) ? (int) $row['combo_id'] : null,
            ];
        }

        $branchId = isset($input['branch_id']) && $input['branch_id'] !== ''
            ? (int) $input['branch_id']
            : $this->readDefaultBranchId();

        return $this->evaluateContext([
            'order_id' => null,
            'customer_id' => ! empty($input['customer_id']) ? (int) $input['customer_id'] : null,
            'branch_id' => $branchId,
            'channel' => (string) ($input['channel'] ?? 'dine_in'),
            'items' => $items,
        ], $at);
    }

    /**
     * Lõi rule engine đánh giá toàn bộ chương trình đang active.
     *
     * @param  array{order_id: int|null, customer_id: int|null, branch_id: int|null, channel: string, items: list<array<string, mixed>>}  $ctx
     * @param  Collection<int, object>|null  $promotionsOverride
     * @return array<string, mixed>
     */
    public function evaluateContext(array $ctx, ?CarbonImmutable $at = null, ?Collection $promotionsOverride = null): array
    {
        $now = ($at ?? CarbonImmutable::now(self::TIMEZONE))->setTimezone(self::TIMEZONE);
        $items = $ctx['items'] ?? [];
        $subtotal = 0;
        $lineRemaining = [];
        foreach ($items as $item) {
            $lt = max(0, (int) $item['line_total']);
            $subtotal += $lt;
            $lineRemaining[(int) $item['id']] = $lt;
        }

        $promotions = $promotionsOverride
            ? $promotionsOverride->where('status', 'active')->values()
            : DB::table('promotions')->where('status', 'active')->orderByDesc('priority')->orderBy('id')->get();

        $customerInfo = $this->loadCustomerInfo($ctx['customer_id'], $ctx['order_id'], $now);
        $orderPromoCounts = $ctx['order_id'] !== null ? $this->orderApplicationCounts((int) $ctx['order_id']) : [];

        $eligibleCandidates = [];
        $rejected = [];

        foreach ($promotions as $promo) {
            $conditions = self::decodeConditions($promo->conditions ?? null);
            $check = $this->checkStandaloneEligibility(
                $promo,
                $conditions,
                $ctx,
                $items,
                $subtotal,
                $lineRemaining,
                $now,
                $customerInfo,
                $orderPromoCounts
            );

            if (! $check['ok']) {
                $rejected[] = [
                    'promotion_id' => (int) $promo->id,
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'kind' => (string) $promo->kind,
                    'priority' => (int) $promo->priority,
                    'reason' => $check['reason'],
                ];

                continue;
            }

            $eligibleCandidates[] = [
                'promo' => $promo,
                'conditions' => $conditions,
                'standalone_discount' => $check['discount_amount'],
                'preview' => $check,
            ];
        }

        // Sắp xếp theo: priority DESC, mức giảm tiềm năng DESC, id ASC.
        usort($eligibleCandidates, static function (array $a, array $b): int {
            return [(int) $b['promo']->priority, (int) $b['standalone_discount'], (int) $a['promo']->id]
                <=> [(int) $a['promo']->priority, (int) $a['standalone_discount'], (int) $b['promo']->id];
        });

        $applied = [];
        $appliedGiftItems = [];
        $totalDiscount = 0;
        $remainingSubtotal = $subtotal;
        $hasNonStackableWinner = false;
        $nonStackableWinner = null;

        foreach ($eligibleCandidates as $candidate) {
            $promo = $candidate['promo'];
            $conditions = $candidate['conditions'];

            if ($hasNonStackableWinner) {
                $rejected[] = [
                    'promotion_id' => (int) $promo->id,
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'kind' => (string) $promo->kind,
                    'priority' => (int) $promo->priority,
                    'reason' => sprintf(
                        'Xung đột với khuyến mãi không cộng dồn "%s" (ưu tiên %d).',
                        $nonStackableWinner['name'],
                        $nonStackableWinner['priority']
                    ),
                ];

                continue;
            }

            if ($applied !== [] && ! (bool) $promo->stackable) {
                $rejected[] = [
                    'promotion_id' => (int) $promo->id,
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'kind' => (string) $promo->kind,
                    'priority' => (int) $promo->priority,
                    'reason' => 'Không thể cộng dồn vì khuyến mãi này không cho phép cộng dồn.',
                ];

                continue;
            }

            if ($applied !== [] && ! $this->canStackWithApplied($promo, $conditions, $applied)) {
                $rejected[] = [
                    'promotion_id' => (int) $promo->id,
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'kind' => (string) $promo->kind,
                    'priority' => (int) $promo->priority,
                    'reason' => 'Không nằm trong danh sách được phép cộng dồn cùng ưu đãi đã chọn.',
                ];

                continue;
            }

            // Nếu đã có ưu đãi áp dụng trước đó, tính lại trên phần còn lại ($remainingSubtotal / $lineRemaining).
            $calc = $applied === []
                ? $candidate['preview']
                : $this->calculateDiscountOnRemaining($promo, $conditions, $ctx, $items, $subtotal, $remainingSubtotal, $lineRemaining);

            if (! $calc['ok']) {
                $rejected[] = [
                    'promotion_id' => (int) $promo->id,
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'kind' => (string) $promo->kind,
                    'priority' => (int) $promo->priority,
                    'reason' => $calc['reason'],
                ];

                continue;
            }

            $discount = (int) $calc['discount_amount'];
            $addsGiftLine = ! empty($calc['adds_gift_line']);

            // Với giảm giá thông thường (không thêm dòng quà tặng mới), tổng giảm không vượt phần subtotal còn lại.
            if (! $addsGiftLine) {
                $discount = min($discount, $remainingSubtotal);
            }

            if ($discount <= 0) {
                $rejected[] = [
                    'promotion_id' => (int) $promo->id,
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'kind' => (string) $promo->kind,
                    'priority' => (int) $promo->priority,
                    'reason' => 'Giá trị đơn còn lại bằng 0, không thể giảm thêm.',
                ];

                continue;
            }

            $appliedEntry = [
                'promotion_id' => (int) $promo->id,
                'code' => (string) $promo->code,
                'name' => (string) $promo->name,
                'version' => (int) $promo->version,
                'kind' => (string) $promo->kind,
                'priority' => (int) $promo->priority,
                'stackable' => (bool) $promo->stackable,
                'allow_stack_with' => $conditions['allow_stack_with'] ?? [],
                'basis_amount' => (int) $calc['basis_amount'],
                'discount_amount' => $discount,
                'gift_items' => $calc['gift_items'] ?? [],
                'adds_gift_line' => $addsGiftLine,
            ];

            $applied[] = $appliedEntry;
            $totalDiscount += $discount;
            foreach ($calc['gift_items'] ?? [] as $gift) {
                $appliedGiftItems[] = $gift;
            }

            if (! $addsGiftLine) {
                $remainingSubtotal = max(0, $remainingSubtotal - $discount);
                $lineRemaining = $this->subtractDiscountFromLines($lineRemaining, $calc['eligible_line_ids'] ?? [], $discount);
            }

            if (! (bool) $promo->stackable) {
                $hasNonStackableWinner = true;
                $nonStackableWinner = $appliedEntry;
            }
        }

        $giftAddedSubtotal = 0;
        foreach ($appliedGiftItems as $gift) {
            if (empty($gift['already_in_order'])) {
                $giftAddedSubtotal += (int) ($gift['total_value'] ?? 0);
            }
        }

        $effectiveSubtotal = $subtotal + $giftAddedSubtotal;

        return [
            'order_id' => $ctx['order_id'],
            'evaluated_at' => $now->toIso8601String(),
            'subtotal' => $subtotal,
            'gift_added_subtotal' => $giftAddedSubtotal,
            'effective_subtotal' => $effectiveSubtotal,
            'total_discount' => $totalDiscount,
            'subtotal_after_discount' => max(0, $effectiveSubtotal - $totalDiscount),
            'applied' => $applied,
            'rejected' => $rejected,
            'gift_items' => $appliedGiftItems,
        ];
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @param  array{order_id: int|null, customer_id: int|null, branch_id: int|null, channel: string, items: list<array<string, mixed>>}  $ctx
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int>  $lineRemaining
     * @param  array<string, mixed>  $customerInfo
     * @param  array<int, int>  $orderPromoCounts
     * @return array<string, mixed>
     */
    private function checkStandaloneEligibility(
        object $promo,
        array $conditions,
        array $ctx,
        array $items,
        int $subtotal,
        array $lineRemaining,
        CarbonImmutable $now,
        array $customerInfo,
        array $orderPromoCounts
    ): array {
        if ($items === []) {
            return ['ok' => false, 'reason' => 'Đơn hàng chưa có món hợp lệ.'];
        }

        // E03.20 — Thời gian hiệu lực (starts_at <= now <= ends_at theo Asia/Ho_Chi_Minh).
        if (! empty($promo->starts_at)) {
            $startsAt = CarbonImmutable::parse((string) $promo->starts_at, self::TIMEZONE)->setTimezone(self::TIMEZONE);
            if ($now->lt($startsAt)) {
                return ['ok' => false, 'reason' => 'Chưa đến thời gian áp dụng khuyến mãi.'];
            }
        }
        if (! empty($promo->ends_at)) {
            $endsAt = CarbonImmutable::parse((string) $promo->ends_at, self::TIMEZONE)->setTimezone(self::TIMEZONE);
            if ($now->gt($endsAt)) {
                return ['ok' => false, 'reason' => 'Khuyến mãi đã hết thời gian áp dụng.'];
            }
        }

        // E03.19 — Kênh bán hàng.
        $allowedChannels = array_values(array_filter(array_map('strval', $conditions['channels'] ?? [])));
        if ($allowedChannels !== [] && ! in_array((string) $ctx['channel'], $allowedChannels, true)) {
            return ['ok' => false, 'reason' => 'Không áp dụng cho kênh bán "'.(self::CHANNELS[$ctx['channel']] ?? $ctx['channel']).'".'];
        }

        // E03.18 — Cơ sở / chi nhánh.
        $allowedBranches = array_values(array_filter(array_map('intval', $conditions['branch_ids'] ?? [])));
        if ($allowedBranches !== []) {
            $branchId = $ctx['branch_id'] !== null ? (int) $ctx['branch_id'] : null;
            if ($branchId === null || ! in_array($branchId, $allowedBranches, true)) {
                return ['ok' => false, 'reason' => 'Không áp dụng tại chi nhánh hiện tại.'];
            }
        }

        // E03.09 — Happy Hour & E03.10 — Ngày trong tuần (hỗ trợ khung giờ qua ngày start_hm > end_hm).
        $happyHour = $conditions['happy_hour'] ?? [];
        $hhEnabled = ! empty($happyHour['enabled']) && ! empty($happyHour['start_hm']) && ! empty($happyHour['end_hm']);
        $isOvernightTail = false;
        if ($hhEnabled) {
            $startHm = (string) $happyHour['start_hm'];
            $endHm = (string) $happyHour['end_hm'];
            $nowHm = $now->format('H:i');

            if ($startHm <= $endHm) {
                if ($nowHm < $startHm || $nowHm >= $endHm) {
                    return ['ok' => false, 'reason' => "Ngoài khung giờ Happy Hour ({$startHm}–{$endHm})."];
                }
            } else {
                // Khung giờ qua ngày (VD: 22:00 -> 02:00).
                if ($nowHm < $startHm && $nowHm >= $endHm) {
                    return ['ok' => false, 'reason' => "Ngoài khung giờ Happy Hour qua ngày ({$startHm}–{$endHm})."];
                }
                if ($nowHm < $endHm) {
                    $isOvernightTail = true;
                }
            }
        }

        $daysOfWeek = array_values(array_filter(array_map('intval', $conditions['days_of_week'] ?? [])));
        if ($daysOfWeek !== []) {
            $effectiveDay = $isOvernightTail
                ? $now->subDay()->dayOfWeekIso
                : $now->dayOfWeekIso;
            if (! in_array($effectiveDay, $daysOfWeek, true)) {
                return ['ok' => false, 'reason' => 'Không nằm trong ngày trong tuần được áp dụng.'];
            }
        }

        // E03.11 — Dịp lễ.
        $holiday = $conditions['holiday'] ?? [];
        if (! empty($holiday['enabled'])) {
            $dates = array_values(array_filter(array_map('strval', $holiday['dates'] ?? [])));
            if ($dates !== [] && ! in_array($now->toDateString(), $dates, true)) {
                return ['ok' => false, 'reason' => 'Không phải ngày lễ áp dụng khuyến mãi.'];
            }
        }

        // E03.12 — Sinh nhật.
        $birthdayCfg = $conditions['birthday'] ?? [];
        if (! empty($birthdayCfg['enabled'])) {
            if ($ctx['customer_id'] === null || $customerInfo['customer'] === null) {
                return ['ok' => false, 'reason' => 'Ưu đãi sinh nhật yêu cầu gắn khách hàng có ngày sinh.'];
            }
            $bdayRaw = $customerInfo['customer']->birthday ?? null;
            if (empty($bdayRaw)) {
                return ['ok' => false, 'reason' => 'Khách hàng chưa có thông tin ngày sinh.'];
            }
            $windowDays = max(0, (int) ($birthdayCfg['window_days'] ?? 0));
            if (! $this->isWithinBirthdayWindow((string) $bdayRaw, $now, $windowDays)) {
                return ['ok' => false, 'reason' => 'Không nằm trong khoảng ngày sinh nhật của khách hàng.'];
            }
            $limitPerYear = max(1, (int) ($birthdayCfg['limit_per_year'] ?? 1));
            $usedThisYear = $customerInfo['promo_uses_this_year'][(int) $promo->id] ?? 0;
            if ($usedThisYear >= $limitPerYear) {
                return ['ok' => false, 'reason' => 'Khách hàng đã sử dụng hết lượt ưu đãi sinh nhật trong năm nay.'];
            }
        }

        // E03.13 — Khách hàng mới.
        if (! empty($conditions['new_customer'])) {
            if ($ctx['customer_id'] === null || $customerInfo['customer'] === null) {
                return ['ok' => false, 'reason' => 'Ưu đãi khách mới yêu cầu gắn hồ sơ khách hàng.'];
            }
            if ($customerInfo['has_completed_order']) {
                return ['ok' => false, 'reason' => 'Chỉ áp dụng cho khách hàng mới chưa có đơn hoàn tất trước đó.'];
            }
        }

        // E03.14 — Hạng thành viên.
        $requiredTiers = array_values(array_filter(array_map(
            static fn ($t): string => mb_strtolower(trim((string) $t)),
            $conditions['tiers'] ?? []
        )));
        if ($requiredTiers !== []) {
            if ($ctx['customer_id'] === null || $customerInfo['tier'] === null) {
                return ['ok' => false, 'reason' => 'Ưu đãi theo hạng yêu cầu khách hàng thành viên.'];
            }
            if (! in_array(mb_strtolower((string) $customerInfo['tier']), $requiredTiers, true)) {
                return ['ok' => false, 'reason' => 'Hạng thành viên của khách chưa thuộc phạm vi khuyến mãi.'];
            }
        }

        // E03.22 — Giới hạn tổng, theo khách, theo đơn.
        if ($promo->usage_limit !== null && (int) $promo->usage_count >= (int) $promo->usage_limit) {
            return ['ok' => false, 'reason' => 'Khuyến mãi đã hết tổng lượt sử dụng.'];
        }

        $perCustomerLimit = isset($conditions['per_customer_limit']) && $conditions['per_customer_limit'] !== ''
            ? (int) $conditions['per_customer_limit']
            : null;
        if ($perCustomerLimit !== null && $perCustomerLimit > 0) {
            if ($ctx['customer_id'] === null) {
                return ['ok' => false, 'reason' => 'Khuyến mãi giới hạn theo khách hàng, cần chọn khách hàng.'];
            }
            $customerUsed = $customerInfo['promo_uses_total'][(int) $promo->id] ?? 0;
            if ($customerUsed >= $perCustomerLimit) {
                return ['ok' => false, 'reason' => 'Khách hàng đã hết lượt sử dụng khuyến mãi này.'];
            }
        }

        $perOrderLimit = isset($conditions['per_order_limit']) && $conditions['per_order_limit'] !== ''
            ? max(1, (int) $conditions['per_order_limit'])
            : null;
        $orderAppLimit = $perOrderLimit ?? 1;
        if (($orderPromoCounts[(int) $promo->id] ?? 0) >= $orderAppLimit) {
            return ['ok' => false, 'reason' => 'Đơn hàng đã đạt giới hạn áp dụng khuyến mãi này.'];
        }

        // E03.21 — Kiểm tra ngân sách còn lại.
        if ($promo->budget_limit !== null) {
            $remainingBudget = (int) $promo->budget_limit - (int) $promo->budget_used;
            if ($remainingBudget <= 0) {
                return ['ok' => false, 'reason' => 'Khuyến mãi đã hết ngân sách.'];
            }
        }

        return $this->calculateDiscountOnRemaining($promo, $conditions, $ctx, $items, $subtotal, $subtotal, $lineRemaining);
    }

    /**
     * Tính mức giảm trên phần giá trị còn lại (dùng cho cả lần đầu và khi cộng dồn).
     *
     * @param  array<string, mixed>  $conditions
     * @param  array<string, mixed>  $ctx
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int>  $lineRemaining
     * @return array<string, mixed>
     */
    private function calculateDiscountOnRemaining(
        object $promo,
        array $conditions,
        array $ctx,
        array $items,
        int $initialSubtotal,
        int $remainingSubtotal,
        array $lineRemaining
    ): array {
        // E03.17 — Giá trị đơn hàng tối thiểu (trước giảm hoặc sau giảm tùy cấu hình).
        $minOrder = max(0, (int) ($promo->min_order ?? 0));
        $minOrderBasis = ($conditions['min_order_basis'] ?? 'before_discount') === 'after_discount'
            ? $remainingSubtotal
            : $initialSubtotal;
        if ($minOrder > 0 && $minOrderBasis < $minOrder) {
            return [
                'ok' => false,
                'reason' => 'Giá trị đơn hàng chưa đạt tối thiểu '.number_format($minOrder, 0, ',', '.').' ₫.',
            ];
        }

        $kind = (string) $promo->kind;
        $eligibleLines = $this->filterEligibleLines($items, $conditions);

        if ($kind === 'percent' || $kind === 'fixed_amount') {
            if ($eligibleLines === []) {
                return ['ok' => false, 'reason' => 'Đơn hàng không có sản phẩm/danh mục thuộc phạm vi khuyến mãi.'];
            }

            $eligibleIds = array_map(static fn (array $row): int => (int) $row['id'], $eligibleLines);
            $basisAmount = 0;
            foreach ($eligibleIds as $lid) {
                $basisAmount += max(0, (int) ($lineRemaining[$lid] ?? 0));
            }
            $basisAmount = min($basisAmount, $remainingSubtotal);

            if ($basisAmount <= 0) {
                return ['ok' => false, 'reason' => 'Phần giá trị món hợp lệ còn lại bằng 0.'];
            }

            if ($kind === 'percent') {
                $pct = max(0, min(100, (int) $promo->value));
                $discount = intdiv($basisAmount * $pct, 100);
            } else {
                $discount = min((int) $promo->value, $basisAmount);
            }

            if ($promo->max_discount !== null && (int) $promo->max_discount > 0) {
                $discount = min($discount, (int) $promo->max_discount);
            }

            $discount = min($discount, $basisAmount, $remainingSubtotal);
            $budgetCheck = $this->applyBudgetLimit($promo, $conditions, $discount, false);
            if (! $budgetCheck['ok']) {
                return $budgetCheck;
            }

            return [
                'ok' => $budgetCheck['discount_amount'] > 0,
                'reason' => $budgetCheck['discount_amount'] > 0 ? '' : 'Số tiền giảm bằng 0.',
                'discount_amount' => $budgetCheck['discount_amount'],
                'basis_amount' => $basisAmount,
                'eligible_line_ids' => $eligibleIds,
                'gift_items' => [],
                'adds_gift_line' => false,
            ];
        }

        if ($kind === 'buy_x_get_y') {
            return $this->evaluateBuyXGetY($promo, $conditions, $ctx, $items, $remainingSubtotal);
        }

        if ($kind === 'combo') {
            return $this->evaluateComboPromo($promo, $conditions, $items, $remainingSubtotal, $lineRemaining);
        }

        return ['ok' => false, 'reason' => 'Loại khuyến mãi không được hỗ trợ.'];
    }

    /**
     * E03.07 — Mua X tặng Y: kiểm tra số lượng, trạng thái món tặng, tồn kho BOM và giới hạn/đơn.
     *
     * @param  array<string, mixed>  $conditions
     * @param  array<string, mixed>  $ctx
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function evaluateBuyXGetY(object $promo, array $conditions, array $ctx, array $items, int $remainingSubtotal): array
    {
        $cfg = $conditions['buy_x_get_y'] ?? [];
        $buyQty = max(1, (int) ($cfg['buy_qty'] ?? 1));
        $getQty = max(1, (int) ($cfg['get_qty'] ?? 1));
        $targetProductIds = array_values(array_filter(array_map('intval', $cfg['target_product_ids'] ?? [])));
        $categoryIds = array_values(array_filter(array_map('intval', $conditions['category_ids'] ?? [])));
        $giftProductId = ! empty($cfg['gift_product_id']) ? (int) $cfg['gift_product_id'] : null;

        $qualifyingItems = [];
        $qualifyingQty = 0;
        foreach ($items as $item) {
            $matchProduct = $targetProductIds === [] || in_array((int) $item['product_id'], $targetProductIds, true);
            $matchCategory = $categoryIds === [] || ($item['category_id'] !== null && in_array((int) $item['category_id'], $categoryIds, true));
            if ($targetProductIds !== [] && $categoryIds !== []) {
                $matched = $matchProduct || $matchCategory;
            } else {
                $matched = $matchProduct && $matchCategory;
            }
            if ($matched) {
                $qualifyingItems[] = $item;
                $qualifyingQty += (int) $item['quantity'];
            }
        }

        if ($qualifyingQty < $buyQty) {
            return ['ok' => false, 'reason' => "Chưa đủ số lượng mua tối thiểu ({$buyQty} món)."];
        }

        if ($giftProductId === null && $qualifyingItems !== []) {
            $giftProductId = (int) $qualifyingItems[0]['product_id'];
        }
        if ($giftProductId === null) {
            return ['ok' => false, 'reason' => 'Chưa cấu hình món tặng hợp lệ.'];
        }

        $giftProduct = DB::table('products')->find($giftProductId);
        if (! $giftProduct || ! (bool) $giftProduct->available || $giftProduct->discontinued_at !== null) {
            return ['ok' => false, 'reason' => 'Món tặng hiện ngừng bán hoặc không khả dụng.'];
        }

        $giftIsAlsoTarget = ($targetProductIds === [] && $categoryIds === [])
            || in_array($giftProductId, $targetProductIds, true)
            || ($categoryIds !== [] && $giftProduct->category_id !== null && in_array((int) $giftProduct->category_id, $categoryIds, true));

        $giftInOrderQty = 0;
        foreach ($items as $item) {
            if ((int) $item['product_id'] === $giftProductId) {
                $giftInOrderQty += (int) $item['quantity'];
            }
        }

        $perOrderLimit = isset($conditions['per_order_limit']) && $conditions['per_order_limit'] !== ''
            ? max(1, (int) $conditions['per_order_limit'])
            : null;

        if ($giftIsAlsoTarget && $qualifyingQty >= ($buyQty + $getQty)) {
            $alreadyInOrder = true;
            $sets = intdiv($qualifyingQty, $buyQty + $getQty);
        } elseif (! $giftIsAlsoTarget && $giftInOrderQty >= $getQty) {
            $alreadyInOrder = true;
            $sets = min(intdiv($qualifyingQty, $buyQty), intdiv($giftInOrderQty, $getQty));
        } else {
            $alreadyInOrder = false;
            $sets = intdiv($qualifyingQty, $buyQty);
        }

        if ($perOrderLimit !== null) {
            $sets = min($sets, $perOrderLimit);
        }

        if ($sets <= 0) {
            return ['ok' => false, 'reason' => 'Không đủ số lượng để nhận quà tặng.'];
        }

        $giftQty = $sets * $getQty;

        // Kiểm tra tồn kho/BOM món tặng (chỉ khi món tặng chưa có sẵn trong đơn thì mới cần kiểm tồn để xuất thêm,
        // hoặc luôn kiểm tra món tặng còn nguyên liệu khả dụng nếu cấu hình BOM).
        if (! $alreadyInOrder && ! $this->hasEnoughStockForGift($giftProductId, $giftQty, (string) $ctx['channel'])) {
            return ['ok' => false, 'reason' => 'Món tặng "'.$giftProduct->name.'" không đủ nguyên liệu tồn kho.'];
        }

        $giftUnitPrice = $this->resolveProductPrice($giftProduct, (string) $ctx['channel'], $ctx['branch_id']);
        $rawValue = $giftUnitPrice * $giftQty;
        if ($promo->max_discount !== null && (int) $promo->max_discount > 0) {
            $rawValue = min($rawValue, (int) $promo->max_discount);
        }
        if ($alreadyInOrder) {
            $rawValue = min($rawValue, $remainingSubtotal);
        }

        $budgetCheck = $this->applyBudgetLimit($promo, $conditions, $rawValue, ! $alreadyInOrder);
        if (! $budgetCheck['ok']) {
            return $budgetCheck;
        }

        $discount = $budgetCheck['discount_amount'];

        return [
            'ok' => $discount > 0,
            'reason' => $discount > 0 ? '' : 'Giá trị ưu đãi quà tặng bằng 0.',
            'discount_amount' => $discount,
            'basis_amount' => $rawValue,
            'eligible_line_ids' => $alreadyInOrder
                ? array_values(array_map(
                    static fn (array $r): int => (int) $r['id'],
                    array_filter($items, static fn (array $r): bool => (int) $r['product_id'] === $giftProductId)
                ))
                : [],
            'adds_gift_line' => ! $alreadyInOrder,
            'gift_items' => [[
                'product_id' => $giftProductId,
                'product_name' => (string) $giftProduct->name,
                'quantity' => $giftQty,
                'unit_price' => $giftUnitPrice,
                'total_value' => $giftUnitPrice * $giftQty,
                'already_in_order' => $alreadyInOrder,
            ]],
        ];
    }

    /**
     * E03.08 — Khuyến mãi theo combo: khớp combo_ids qua note COMBO:<CODE>, combo_id, hoặc đủ thành phần combo_items.
     *
     * @param  array<string, mixed>  $conditions
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int>  $lineRemaining
     * @return array<string, mixed>
     */
    private function evaluateComboPromo(
        object $promo,
        array $conditions,
        array $items,
        int $remainingSubtotal,
        array $lineRemaining
    ): array {
        $comboIds = array_values(array_filter(array_map('intval', $conditions['combo_ids'] ?? [])));
        if ($comboIds === []) {
            return ['ok' => false, 'reason' => 'Khuyến mãi combo chưa cấu hình gói combo áp dụng.'];
        }

        $combos = DB::table('combo_deals')->whereIntegerInRaw('id', $comboIds)->where('active', true)->get();
        if ($combos->isEmpty()) {
            return ['ok' => false, 'reason' => 'Các gói combo trong chương trình hiện không hoạt động.'];
        }

        $comboItemsByCombo = DB::table('combo_items')
            ->whereIntegerInRaw('combo_id', $combos->pluck('id')->all())
            ->get()
            ->groupBy('combo_id');

        $qtyByProduct = [];
        $lineIdsByProduct = [];
        foreach ($items as $item) {
            $pid = (int) $item['product_id'];
            $qtyByProduct[$pid] = ($qtyByProduct[$pid] ?? 0) + (int) $item['quantity'];
            $lineIdsByProduct[$pid][] = (int) $item['id'];
        }

        $matchedPackages = 0;
        $matchedLineIds = [];
        $comboBasisAmount = 0;

        foreach ($combos as $combo) {
            $taggedLines = array_filter($items, static function (array $item) use ($combo): bool {
                if (! empty($item['combo_id']) && (int) $item['combo_id'] === (int) $combo->id) {
                    return true;
                }

                return $item['note'] !== '' && str_contains($item['note'], 'COMBO:'.$combo->code);
            });

            if ($taggedLines !== []) {
                // Số combo đã đặt ghi sẵn trên từng món; dòng kiểu cũ tính là một combo.
                $sales = array_filter(array_column($taggedLines, 'combo_sale'));
                $matchedPackages += max(1, (int) array_sum(array_column($sales, 'quantity', 'key')));
                foreach ($taggedLines as $tl) {
                    $lid = (int) $tl['id'];
                    $matchedLineIds[$lid] = true;
                    $comboBasisAmount += max(0, (int) ($lineRemaining[$lid] ?? 0));
                }

                continue;
            }

            $reqItems = $comboItemsByCombo->get($combo->id, collect());
            if ($reqItems->isEmpty()) {
                continue;
            }

            $maxPkg = PHP_INT_MAX;
            foreach ($reqItems as $req) {
                $reqQty = max(1, (int) $req->quantity);
                $haveQty = $qtyByProduct[(int) $req->product_id] ?? 0;
                $maxPkg = min($maxPkg, intdiv($haveQty, $reqQty));
            }

            if ($maxPkg > 0 && $maxPkg !== PHP_INT_MAX) {
                $matchedPackages += $maxPkg;
                foreach ($reqItems as $req) {
                    foreach ($lineIdsByProduct[(int) $req->product_id] ?? [] as $lid) {
                        if (! isset($matchedLineIds[$lid])) {
                            $matchedLineIds[$lid] = true;
                            $comboBasisAmount += max(0, (int) ($lineRemaining[$lid] ?? 0));
                        }
                    }
                }
            }
        }

        if ($matchedPackages === 0 || $comboBasisAmount <= 0) {
            return ['ok' => false, 'reason' => 'Đơn hàng chưa có combo thuộc phạm vi khuyến mãi.'];
        }

        $comboBasisAmount = min($comboBasisAmount, $remainingSubtotal);
        $mode = ($conditions['combo_discount_mode'] ?? 'fixed_amount') === 'percent' ? 'percent' : 'fixed_amount';

        if ($mode === 'percent') {
            $pct = max(0, min(100, (int) $promo->value));
            $discount = intdiv($comboBasisAmount * $pct, 100);
        } else {
            $discount = min((int) $promo->value * $matchedPackages, $comboBasisAmount);
        }

        if ($promo->max_discount !== null && (int) $promo->max_discount > 0) {
            $discount = min($discount, (int) $promo->max_discount);
        }
        $discount = min($discount, $comboBasisAmount, $remainingSubtotal);

        $budgetCheck = $this->applyBudgetLimit($promo, $conditions, $discount, false);
        if (! $budgetCheck['ok']) {
            return $budgetCheck;
        }

        return [
            'ok' => $budgetCheck['discount_amount'] > 0,
            'reason' => $budgetCheck['discount_amount'] > 0 ? '' : 'Giá trị giảm combo bằng 0.',
            'discount_amount' => $budgetCheck['discount_amount'],
            'basis_amount' => $comboBasisAmount,
            'eligible_line_ids' => array_keys($matchedLineIds),
            'gift_items' => [],
            'adds_gift_line' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return array{ok: bool, discount_amount: int, reason: string}
     */
    private function applyBudgetLimit(object $promo, array $conditions, int $discount, bool $indivisibleGift): array
    {
        if ($promo->budget_limit === null) {
            return ['ok' => true, 'discount_amount' => max(0, $discount), 'reason' => ''];
        }

        $remainingBudget = max(0, (int) $promo->budget_limit - (int) $promo->budget_used);
        if ($remainingBudget <= 0) {
            return ['ok' => false, 'discount_amount' => 0, 'reason' => 'Khuyến mãi đã hết ngân sách.'];
        }

        $strictBudget = array_key_exists('strict_budget', $conditions) ? (bool) $conditions['strict_budget'] : true;
        if ($discount <= $remainingBudget) {
            return ['ok' => true, 'discount_amount' => $discount, 'reason' => ''];
        }

        if ($indivisibleGift || ($strictBudget && ($conditions['budget_overflow_action'] ?? 'cap') === 'block')) {
            return ['ok' => false, 'discount_amount' => 0, 'reason' => 'Ngân sách khuyến mãi còn lại không đủ.'];
        }

        return ['ok' => true, 'discount_amount' => $remainingBudget, 'reason' => ''];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $conditions
     * @return list<array<string, mixed>>
     */
    private function filterEligibleLines(array $items, array $conditions): array
    {
        $productIds = array_values(array_filter(array_map('intval', $conditions['product_ids'] ?? [])));
        $categoryIds = array_values(array_filter(array_map('intval', $conditions['category_ids'] ?? [])));

        if ($productIds === [] && $categoryIds === []) {
            return $items;
        }

        return array_values(array_filter($items, static function (array $item) use ($productIds, $categoryIds): bool {
            $inProd = $productIds !== [] && in_array((int) $item['product_id'], $productIds, true);
            $inCat = $categoryIds !== [] && $item['category_id'] !== null && in_array((int) $item['category_id'], $categoryIds, true);

            return $inProd || $inCat;
        }));
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @param  list<array<string, mixed>>  $applied
     */
    private function canStackWithApplied(object $candidate, array $conditions, array $applied): bool
    {
        $candAllow = array_values(array_filter(array_map('strval', $conditions['allow_stack_with'] ?? [])));

        foreach ($applied as $prev) {
            $prevAllow = array_values(array_filter(array_map('strval', $prev['allow_stack_with'] ?? [])));

            if ($candAllow !== [] && ! in_array((string) $prev['promotion_id'], $candAllow, true) && ! in_array((string) $prev['code'], $candAllow, true)) {
                return false;
            }
            if ($prevAllow !== [] && ! in_array((string) $candidate->id, $prevAllow, true) && ! in_array((string) $candidate->code, $prevAllow, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, int>  $lineRemaining
     * @param  list<int>  $eligibleLineIds
     * @return array<int, int>
     */
    private function subtractDiscountFromLines(array $lineRemaining, array $eligibleLineIds, int $discount): array
    {
        if ($discount <= 0 || $eligibleLineIds === []) {
            return $lineRemaining;
        }

        $total = 0;
        foreach ($eligibleLineIds as $lid) {
            $total += max(0, (int) ($lineRemaining[$lid] ?? 0));
        }
        if ($total <= 0) {
            return $lineRemaining;
        }

        $discount = min($discount, $total);
        $shares = [];
        $remainders = [];
        sort($eligibleLineIds);
        foreach ($eligibleLineIds as $lid) {
            $val = max(0, (int) ($lineRemaining[$lid] ?? 0));
            $exact = $discount * $val;
            $shares[$lid] = intdiv($exact, $total);
            $remainders[$lid] = $exact % $total;
        }
        $left = $discount - array_sum($shares);
        uksort($remainders, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice(array_keys($remainders), 0, $left) as $lid) {
            $shares[$lid]++;
        }

        foreach ($shares as $lid => $share) {
            $lineRemaining[$lid] = max(0, (int) ($lineRemaining[$lid] ?? 0) - $share);
        }

        return $lineRemaining;
    }

    private function hasEnoughStockForGift(int $productId, int $giftQty, string $channel): bool
    {
        $requirements = InventoryService::requirementsForItem((object) [
            'product_id' => $productId,
            'product_size_id' => null,
            'topping_ids' => '[]',
            'option_value_ids' => '[]',
            'quantity' => $giftQty,
            'channel' => $channel,
        ]);

        if ($requirements === []) {
            return true;
        }

        $ingredients = DB::table('ingredients')->whereIntegerInRaw('id', array_keys($requirements))->get()->keyBy('id');
        foreach ($requirements as $ingredientId => $requiredMilli) {
            $ing = $ingredients->get($ingredientId);
            if (! $ing || (int) $ing->active !== 1) {
                return false;
            }
            $hasLots = DB::table('stock_lots')->where('ingredient_id', $ingredientId)->exists();
            $usableStock = $hasLots ? min((int) $ing->stock_milli, StockLots::usable($ing)) : (int) $ing->stock_milli;
            $available = $usableStock - (int) $ing->reserved_milli;
            if ($available < $requiredMilli) {
                return false;
            }
        }

        return true;
    }

    private function resolveProductPrice(object $product, string $channel, ?int $branchId): int
    {
        if ($branchId !== null && ! empty($product->branch_prices)) {
            $branchMap = json_decode((string) $product->branch_prices, true) ?: [];
            if (isset($branchMap[(string) $branchId]) && $branchMap[(string) $branchId] !== '') {
                return max(0, (int) $branchMap[(string) $branchId]);
            }
        }
        if (! empty($product->channel_prices)) {
            $channelMap = json_decode((string) $product->channel_prices, true) ?: [];
            if (isset($channelMap[$channel]) && $channelMap[$channel] !== '') {
                return max(0, (int) $channelMap[$channel]);
            }
        }

        return max(0, (int) $product->price);
    }

    private function isWithinBirthdayWindow(string $birthdayRaw, CarbonImmutable $now, int $windowDays): bool
    {
        $bday = CarbonImmutable::parse($birthdayRaw, self::TIMEZONE);
        $today = $now->startOfDay();
        $month = $bday->month;
        $day = $bday->day;

        foreach ([$today->year - 1, $today->year, $today->year + 1] as $year) {
            $daysInMonth = CarbonImmutable::create($year, $month, 1, 0, 0, 0, self::TIMEZONE)->daysInMonth;
            $target = CarbonImmutable::create($year, $month, min($day, $daysInMonth), 0, 0, 0, self::TIMEZONE);
            if (intdiv(abs($today->timestamp - $target->timestamp), 86400) <= $windowDays) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{customer: object|null, tier: string|null, has_completed_order: bool, promo_uses_total: array<int, int>, promo_uses_this_year: array<int, int>}
     */
    private function loadCustomerInfo(?int $customerId, ?int $currentOrderId, CarbonImmutable $now): array
    {
        if ($customerId === null) {
            return [
                'customer' => null,
                'tier' => null,
                'has_completed_order' => false,
                'promo_uses_total' => [],
                'promo_uses_this_year' => [],
            ];
        }

        $customer = DB::table('customers')->find($customerId);
        if (! $customer) {
            return [
                'customer' => null,
                'tier' => null,
                'has_completed_order' => false,
                'promo_uses_total' => [],
                'promo_uses_this_year' => [],
            ];
        }

        $tier = DB::table('customer_loyalty')->where('customer_id', $customerId)->value('tier');
        if ($tier === null) {
            $tier = 'standard';
        }

        $hasCompletedOrder = DB::table('orders')
            ->where('customer_id', $customerId)
            ->where('status', 'completed')
            ->where('is_demo', false)
            ->when($currentOrderId !== null, fn ($q) => $q->where('id', '!=', $currentOrderId))
            ->where(function ($q) use ($now): void {
                $q->whereNull('completed_at')->orWhere('completed_at', '<=', $now->toDateTimeString());
            })
            ->exists();

        $promoUsesTotal = [];
        $promoUsesThisYear = [];
        $currentYearStart = $now->startOfYear()->toDateTimeString();

        $logs = DB::table('audit_logs as a')
            ->join('orders as o', 'o.id', '=', 'a.subject_id')
            ->where('a.action', 'e03.promotion.applied')
            ->where('a.subject_type', 'order')
            ->where('o.customer_id', $customerId)
            ->where('o.status', '!=', 'cancelled')
            ->where('o.is_demo', false)
            ->get(['a.details', 'a.created_at']);

        foreach ($logs as $log) {
            $details = json_decode((string) $log->details, true) ?: [];
            foreach ($details['applied'] ?? [] as $item) {
                $pid = (int) ($item['promotion_id'] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $promoUsesTotal[$pid] = ($promoUsesTotal[$pid] ?? 0) + 1;
                if ((string) $log->created_at >= $currentYearStart) {
                    $promoUsesThisYear[$pid] = ($promoUsesThisYear[$pid] ?? 0) + 1;
                }
            }
        }

        return [
            'customer' => $customer,
            'tier' => (string) $tier,
            'has_completed_order' => $hasCompletedOrder,
            'promo_uses_total' => $promoUsesTotal,
            'promo_uses_this_year' => $promoUsesThisYear,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function orderApplicationCounts(int $orderId): array
    {
        $counts = [];
        $logs = DB::table('audit_logs')
            ->where('action', 'e03.promotion.applied')
            ->where('subject_type', 'order')
            ->where('subject_id', $orderId)
            ->get(['details']);

        foreach ($logs as $log) {
            $details = json_decode((string) $log->details, true) ?: [];
            foreach ($details['applied'] ?? [] as $item) {
                $pid = (int) ($item['promotion_id'] ?? 0);
                if ($pid > 0) {
                    $counts[$pid] = ($counts[$pid] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    private function readDefaultBranchId(): ?int
    {
        $id = DB::table('branches')->where('is_default', true)->value('id')
            ?? DB::table('branches')->where('active', true)->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }
}
