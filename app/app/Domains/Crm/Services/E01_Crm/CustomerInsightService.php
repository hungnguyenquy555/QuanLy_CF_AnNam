<?php

namespace App\Domains\Crm\Services\E01_Crm;

use App\Support\OrderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * E01.07..E01.15 — Lịch sử mua, tổng chi tiêu thuần, số lần mua, ngày mua gần nhất, món yêu thích và phân loại khách.
 *
 * Chỉ đọc. Giao dịch hợp lệ = đơn `completed`, không phải đơn demo. Doanh thu thuần của đơn = phải trả − hoàn doanh thu
 * (cùng công thức `App\Support\OrderLedger::summary`). Tiền luôn là số nguyên VND.
 */
final class CustomerInsightService
{
    /** Khách mới: đơn hợp lệ đầu tiên trong N ngày gần đây (E01.12). */
    public const NEW_DAYS = 30;

    /** Khách thân thiết: tối thiểu N đơn hợp lệ HOẶC tổng chi tiêu thuần tối thiểu (E01.13). */
    public const LOYAL_MIN_ORDERS = 5;

    public const LOYAL_MIN_SPEND = 1_000_000;

    /** Lâu chưa quay lại: không có giao dịch hợp lệ trong N ngày (E01.15). */
    public const LAPSED_DAYS = 60;

    /** Hạng được coi là VIP (E01.14); thêm nhóm khách loại `vip` do người có quyền sửa duyệt. */
    public const VIP_TIERS = ['gold', 'vip', 'diamond', 'platinum'];

    public const CLASSES = [
        'new' => 'Khách mới',
        'loyal' => 'Khách thân thiết',
        'vip' => 'Khách VIP',
        'lapsed' => 'Lâu chưa quay lại',
    ];

    public const TIER_LABELS = ['standard' => 'Chuẩn', 'silver' => 'Bạc', 'gold' => 'Vàng'];

    /**
     * Chỉ số mua hàng của nhiều khách cùng lúc (không N+1).
     *
     * @param  list<int>  $customerIds
     * @return array<int, array{orders_count: int, net_spend: int, refund_total: int, first_at: ?string, last_at: ?string}>
     */
    public function statsFor(array $customerIds, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $result = [];
        foreach ($customerIds as $id) {
            $result[(int) $id] = ['orders_count' => 0, 'net_spend' => 0, 'refund_total' => 0, 'first_at' => null, 'last_at' => null];
        }
        if ($customerIds === []) {
            return $result;
        }

        $orders = DB::table('orders')
            ->whereIntegerInRaw('customer_id', $customerIds)
            ->where('status', 'completed')
            ->where('is_demo', false)
            ->get();
        if ($orders->isEmpty()) {
            return $result;
        }

        $orderIds = $orders->pluck('id')->all();
        $subtotals = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIntegerInRaw('b.order_id', $orderIds)
            ->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')
            ->groupBy('b.order_id')
            ->selectRaw('b.order_id as order_id, COALESCE(SUM(i.line_total), 0) as subtotal')
            ->pluck('subtotal', 'order_id');
        $refunds = DB::table('refunds')->whereIntegerInRaw('order_id', $orderIds)->get(['order_id', 'revenue_adjustment', 'created_at'])->groupBy('order_id');

        foreach ($orders as $order) {
            $cid = (int) $order->customer_id;
            $doneAt = (string) ($order->completed_at ?? $order->updated_at ?? $order->created_at);
            $doneAtTime = CarbonImmutable::parse($doneAt);
            $payable = $this->payable($order, (int) ($subtotals[$order->id] ?? 0));
            $orderRefunds = $refunds->get($order->id, collect());

            $inPeriod = ($from === null || $doneAtTime->gte($from)) && ($to === null || $doneAtTime->lte($to));
            $refundInPeriod = (int) $orderRefunds
                ->filter(fn (object $r): bool => ($from === null || CarbonImmutable::parse((string) $r->created_at)->gte($from))
                    && ($to === null || CarbonImmutable::parse((string) $r->created_at)->lte($to)))
                ->sum('revenue_adjustment');
            $refundInPeriod = min($refundInPeriod, $payable);

            if ($inPeriod) {
                $result[$cid]['orders_count']++;
                $result[$cid]['net_spend'] += $payable;
            }
            $result[$cid]['net_spend'] -= $refundInPeriod;
            $result[$cid]['refund_total'] += $refundInPeriod;

            // Mốc đầu/cuối luôn tính trên toàn bộ lịch sử (E01.10, E01.12, E01.15).
            if ($result[$cid]['first_at'] === null || $doneAt < $result[$cid]['first_at']) {
                $result[$cid]['first_at'] = $doneAt;
            }
            if ($result[$cid]['last_at'] === null || $doneAt > $result[$cid]['last_at']) {
                $result[$cid]['last_at'] = $doneAt;
            }
        }

        return $result;
    }

    /**
     * E01.12..E01.15 — Phân loại một khách theo chỉ số mua, hạng và nhóm VIP được duyệt.
     *
     * @param  array{orders_count: int, net_spend: int, first_at: ?string, last_at: ?string}  $stats
     * @return list<string>
     */
    public function classify(array $stats, ?string $tier, bool $inVipGroup, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $classes = [];
        if ($stats['first_at'] !== null && CarbonImmutable::parse($stats['first_at'])->gte($now->subDays(self::NEW_DAYS))) {
            $classes[] = 'new';
        }
        if ($stats['orders_count'] >= self::LOYAL_MIN_ORDERS || $stats['net_spend'] >= self::LOYAL_MIN_SPEND) {
            $classes[] = 'loyal';
        }
        if ($inVipGroup || ($tier !== null && in_array($tier, $this->vipTiers(), true))) {
            $classes[] = 'vip';
        }
        if ($stats['last_at'] !== null && CarbonImmutable::parse($stats['last_at'])->lt($now->subDays(self::LAPSED_DAYS))) {
            $classes[] = 'lapsed';
        }

        return $classes;
    }

    /**
     * @return list<string>
     */
    public function vipTiers(): array
    {
        $top = DB::table('membership_tiers')->where('active', true)->orderByDesc('sort_order')->orderByDesc('min_points')->value('code');

        return array_values(array_unique(array_merge(self::VIP_TIERS, $top !== null ? [(string) $top] : [])));
    }

    /**
     * @param  list<int>  $customerIds
     * @return array<int, true>
     */
    public function vipGroupMembers(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return DB::table('crm_segment_members as m')
            ->join('crm_segments as s', 's.id', '=', 'm.segment_id')
            ->where('s.kind', 'vip')
            ->whereIntegerInRaw('m.customer_id', $customerIds)
            ->pluck('m.customer_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }

    public function tierLabel(?string $tier): string
    {
        if ($tier === null || $tier === '') {
            return 'Chưa có hạng';
        }
        $name = DB::table('membership_tiers')->where('code', $tier)->value('name');

        return $name !== null ? (string) $name : (self::TIER_LABELS[$tier] ?? $tier);
    }

    /**
     * E01.07 — Lịch sử mua: đơn của khách kèm số tiền thuần và các lần hoàn tiền.
     *
     * @return list<array<string, mixed>>
     */
    public function purchaseHistory(int $customerId, int $limit = 50): array
    {
        $orders = DB::table('orders')->where('customer_id', $customerId)->orderByDesc('id')->limit($limit)->get();
        $refunds = DB::table('refunds')->whereIntegerInRaw('order_id', $orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id');
        $rows = [];
        foreach ($orders as $order) {
            $summary = OrderLedger::summary($order);
            $valid = $order->status === 'completed' && ! $order->is_demo;
            $rows[] = [
                'id' => (int) $order->id,
                'code' => (string) ($order->order_code ?? ('#'.$order->id)),
                'channel' => (string) $order->channel,
                'status' => (string) $order->status,
                'status_label' => OrderLedger::workflow($order),
                'valid' => $valid,
                'date' => (string) ($order->completed_at ?? $order->created_at),
                'payable' => $summary['payable'],
                'revenue_refunds' => $summary['revenue_refunds'],
                'net' => $summary['payable'] - $summary['revenue_refunds'],
                'refunds' => $refunds->get($order->id, collect())->map(fn (object $r): array => [
                    'id' => (int) $r->id,
                    'amount' => (int) $r->amount,
                    'reason' => (string) $r->reason,
                    'created_at' => (string) $r->created_at,
                ])->values()->all(),
            ];
        }

        return $rows;
    }

    /**
     * E01.11 — Món yêu thích: thống kê tần suất mua trong đơn hợp lệ + danh sách khách tự lưu trên website.
     *
     * @return array{frequent: list<array{product_id: int, name: string, quantity: int}>, saved: list<array{product_id: int, name: string}>}
     */
    public function favorites(int $customerId, int $limit = 5): array
    {
        $frequent = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('o.customer_id', $customerId)
            ->where('o.status', 'completed')
            ->where('o.is_demo', false)
            ->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id as product_id, MAX(i.name_snapshot) as name, SUM(i.quantity) as quantity')
            ->orderByDesc('quantity')
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => ['product_id' => (int) $row->product_id, 'name' => (string) $row->name, 'quantity' => (int) $row->quantity])
            ->all();
        $saved = DB::table('customer_favorites as f')
            ->join('products as p', 'p.id', '=', 'f.product_id')
            ->where('f.customer_id', $customerId)
            ->orderBy('p.name')
            ->get(['p.id', 'p.name'])
            ->map(fn (object $row): array => ['product_id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        return ['frequent' => array_values($frequent), 'saved' => array_values($saved)];
    }

    private function payable(object $order, int $subtotal): int
    {
        $discount = min((int) ($order->discount_amount ?? 0) + (int) ($order->points_discount ?? 0) + (int) ($order->member_card_discount ?? 0), $subtotal);

        return max(0, $subtotal - $discount + (int) ($order->delivery_fee ?? 0) + (int) ($order->surcharge_amount ?? 0) + (int) ($order->tax_amount ?? 0));
    }
}
