<?php

namespace App\Domains\Crm\Services\E03_Promotion;

use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E03.25 — Thống kê hiệu quả khuyến mãi từ dữ liệu thật (`orders`, `order_items`, `promotions`, `audit_logs`).
 *
 * - CHỈ ĐỌC 100%, không gọi `RbacService::defaultBranchId()`.
 * - CHỈ `owner` và `accountant` (`reports.profit` / `inventory.cost_view`) mới nhận được số liệu `cogs` & `gross_profit`.
 *   Các vai trò khác (`marketing`, `manager`, ...) bị loại bỏ hoàn toàn ở server.
 */
final class PromotionStatsService
{
    public static function canViewProfit(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'accountant'], $user)
            && (RbacService::allowed('reports.profit', $user) || RbacService::allowed('inventory.cost_view', $user));
    }

    /**
     * @param  array{from?: string|null, to?: string|null, branch_id?: int|null, channel?: string|null, promotion_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function summarize(array $filters, bool $includeProfitMetrics): array
    {
        $tz = PromotionRuleEngine::TIMEZONE;
        $today = CarbonImmutable::now($tz)->toDateString();
        $from = ! empty($filters['from']) ? (string) $filters['from'] : CarbonImmutable::now($tz)->startOfMonth()->toDateString();
        $to = ! empty($filters['to']) ? (string) $filters['to'] : $today;

        $startAt = CarbonImmutable::parse($from, $tz)->startOfDay()->toDateTimeString();
        $endAt = CarbonImmutable::parse($to, $tz)->endOfDay()->toDateTimeString();
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $channel = ! empty($filters['channel']) ? (string) $filters['channel'] : null;
        $promotionFilterId = ! empty($filters['promotion_id']) ? (int) $filters['promotion_id'] : null;

        $defaultBranchId = $this->readDefaultBranchId();

        $ordersQuery = DB::table('orders as o')
            ->where('o.is_demo', false)
            ->where('o.status', 'completed')
            ->where(function ($q) use ($startAt, $endAt): void {
                $q->whereBetween('o.completed_at', [$startAt, $endAt])
                    ->orWhere(function ($sub) use ($startAt, $endAt): void {
                        $sub->whereNull('o.completed_at')
                            ->whereBetween('o.updated_at', [$startAt, $endAt]);
                    });
            });

        if ($channel !== null && $channel !== '') {
            $ordersQuery->where('o.channel', $channel);
        }

        if ($branchId !== null) {
            $isDefault = $branchId === $defaultBranchId;
            $ordersQuery->where(function ($q) use ($branchId, $isDefault): void {
                $q->where('o.branch_id', $branchId);
                if ($isDefault) {
                    $q->orWhereNull('o.branch_id');
                }
            });
        }

        $orders = $ordersQuery->orderBy('o.id')->get();
        $catalog = DB::table('promotions')->orderByDesc('id')->get()->keyBy('id');
        $catalogByCode = $catalog->keyBy('code');

        if ($orders->isEmpty()) {
            return $this->emptyResult($from, $to, $filters, $includeProfitMetrics, $catalog);
        }

        $orderIds = $orders->pluck('id')->all();

        // Lấy snapshot áp dụng khuyến mãi theo từng đơn từ audit_logs.
        $promoLogs = DB::table('audit_logs')
            ->where('action', 'e03.promotion.applied')
            ->where('subject_type', 'order')
            ->whereIntegerInRaw('subject_id', $orderIds)
            ->orderBy('id')
            ->get(['subject_id', 'details']);

        $appliedByOrder = [];
        foreach ($promoLogs as $log) {
            $oid = (int) $log->subject_id;
            $details = json_decode((string) $log->details, true) ?: [];
            foreach ($details['applied'] ?? [] as $item) {
                $pid = (int) ($item['promotion_id'] ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                if (! isset($appliedByOrder[$oid][$pid])) {
                    $appliedByOrder[$oid][$pid] = [
                        'promotion_id' => $pid,
                        'code' => (string) ($item['code'] ?? ''),
                        'name' => (string) ($item['name'] ?? ''),
                        'kind' => (string) ($item['kind'] ?? ''),
                        'discount_amount' => 0,
                    ];
                }
                $appliedByOrder[$oid][$pid]['discount_amount'] += (int) ($item['discount_amount'] ?? 0);
            }
        }

        // Fallback cho đơn gắn promotion_id trực tiếp hoặc chuỗi KM [...] trong discount_reason mà chưa có log.
        $hasPromoIdCol = Schema::hasColumn('orders', 'promotion_id');
        foreach ($orders as $order) {
            $oid = (int) $order->id;
            if (isset($appliedByOrder[$oid])) {
                continue;
            }
            if ($hasPromoIdCol && ! empty($order->promotion_id) && (int) $order->discount_amount > 0) {
                $pid = (int) $order->promotion_id;
                $cat = $catalog->get($pid);
                $appliedByOrder[$oid][$pid] = [
                    'promotion_id' => $pid,
                    'code' => (string) ($cat->code ?? 'KM-'.$pid),
                    'name' => (string) ($cat->name ?? 'Khuyến mãi #'.$pid),
                    'kind' => (string) ($cat->kind ?? 'fixed_amount'),
                    'discount_amount' => (int) $order->discount_amount,
                ];
            } elseif (! empty($order->discount_reason) && preg_match('/KM\s*\[([^\]]+)\]/', (string) $order->discount_reason, $m)) {
                foreach (explode(';', $m[1]) as $part) {
                    if (preg_match('/^([^#]+)#v\d+:-(\d+)$/', trim($part), $pm)) {
                        $cat = $catalogByCode->get($pm[1]);
                        if ($cat) {
                            $pid = (int) $cat->id;
                            $appliedByOrder[$oid][$pid] = [
                                'promotion_id' => $pid,
                                'code' => (string) $cat->code,
                                'name' => (string) $cat->name,
                                'kind' => (string) $cat->kind,
                                'discount_amount' => (int) $pm[2],
                            ];
                        }
                    }
                }
            }
        }

        $matchedOrderIds = array_keys($appliedByOrder);
        if ($matchedOrderIds === []) {
            return $this->emptyResult($from, $to, $filters, $includeProfitMetrics, $catalog);
        }

        $itemsByOrder = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIntegerInRaw('b.order_id', $matchedOrderIds)
            ->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')
            ->get([
                'b.order_id',
                'i.product_id',
                'i.product_size_id',
                'i.topping_ids',
                'i.quantity',
                'i.line_total',
                'i.cogs_amount',
            ])
            ->groupBy('order_id');

        $refundsByOrder = DB::table('refunds')
            ->whereIntegerInRaw('order_id', $matchedOrderIds)
            ->selectRaw('order_id, COALESCE(SUM(revenue_adjustment), 0) as rev_adj')
            ->groupBy('order_id')
            ->pluck('rev_adj', 'order_id');

        $orderFinancials = [];
        foreach ($orders as $order) {
            $oid = (int) $order->id;
            if (! isset($appliedByOrder[$oid])) {
                continue;
            }
            $lines = $itemsByOrder->get($oid, collect());
            $subtotal = (int) $lines->sum('line_total');
            $discount = min((int) $order->discount_amount + (int) ($order->points_discount ?? 0) + (int) ($order->member_card_discount ?? 0), $subtotal);
            $payable = max(0, $subtotal - $discount + (int) ($order->delivery_fee ?? 0) + (int) ($order->surcharge_amount ?? 0) + (int) ($order->tax_amount ?? 0));
            $revAdj = min((int) ($refundsByOrder[$oid] ?? 0), $payable);
            $netRevenue = max(0, $subtotal - $discount - $revAdj);

            $cogs = 0;
            if ($includeProfitMetrics) {
                foreach ($lines as $line) {
                    $lineCogs = (int) ($line->cogs_amount ?? 0);
                    if ($lineCogs > 0) {
                        $cogs += $lineCogs;
                    } else {
                        $toppingIds = json_decode((string) ($line->topping_ids ?? '[]'), true) ?: [];
                        $unitEst = InventoryService::estimatedCost((int) $line->product_id, $line->product_size_id !== null ? (int) $line->product_size_id : null, $toppingIds);
                        $cogs += $unitEst * max(1, (int) $line->quantity);
                    }
                }
            }

            $orderFinancials[$oid] = [
                'subtotal' => $subtotal,
                'net_revenue' => $netRevenue,
                'cogs' => $cogs,
            ];
        }

        $byPromo = [];
        $countedOrderIds = [];
        $summaryDiscount = 0;
        $summaryGross = 0;
        $summaryNet = 0;
        $summaryCogs = 0;

        foreach ($appliedByOrder as $oid => $promosMap) {
            if (! isset($orderFinancials[$oid])) {
                continue;
            }
            $fin = $orderFinancials[$oid];
            $orderMatchedFilter = false;

            foreach ($promosMap as $pid => $entry) {
                if ($promotionFilterId !== null && $pid !== $promotionFilterId) {
                    continue;
                }
                $orderMatchedFilter = true;
                $cat = $catalog->get($pid);

                if (! isset($byPromo[$pid])) {
                    $byPromo[$pid] = [
                        'promotion_id' => $pid,
                        'code' => (string) ($cat->code ?? $entry['code']),
                        'name' => (string) ($cat->name ?? $entry['name']),
                        'kind' => (string) ($cat->kind ?? $entry['kind']),
                        'kind_label' => PromotionRuleEngine::KINDS[$cat->kind ?? $entry['kind']] ?? (string) $entry['kind'],
                        'status' => (string) ($cat->status ?? 'paused'),
                        'status_label' => PromotionService::STATUSES[$cat->status ?? 'paused'] ?? 'Tạm dừng',
                        'orders_count' => 0,
                        'gross_revenue' => 0,
                        'discount_total' => 0,
                        'net_revenue' => 0,
                        '_cogs' => 0,
                    ];
                }

                $byPromo[$pid]['orders_count']++;
                $byPromo[$pid]['gross_revenue'] += $fin['subtotal'];
                $byPromo[$pid]['discount_total'] += $entry['discount_amount'];
                $byPromo[$pid]['net_revenue'] += $fin['net_revenue'];
                $byPromo[$pid]['_cogs'] += $fin['cogs'];

                $summaryDiscount += $entry['discount_amount'];
            }

            if ($orderMatchedFilter && ! isset($countedOrderIds[$oid])) {
                $countedOrderIds[$oid] = true;
                $summaryGross += $fin['subtotal'];
                $summaryNet += $fin['net_revenue'];
                $summaryCogs += $fin['cogs'];
            }
        }

        $rows = [];
        foreach ($byPromo as $row) {
            $formatted = [
                'promotion_id' => $row['promotion_id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'kind' => $row['kind'],
                'kind_label' => $row['kind_label'],
                'status' => $row['status'],
                'status_label' => $row['status_label'],
                'orders_count' => $row['orders_count'],
                'gross_revenue' => $row['gross_revenue'],
                'discount_total' => $row['discount_total'],
                'net_revenue' => $row['net_revenue'],
                'formatted_gross_revenue' => MoneyService::formatVnd($row['gross_revenue']),
                'formatted_discount_total' => MoneyService::formatVnd($row['discount_total']),
                'formatted_net_revenue' => MoneyService::formatVnd($row['net_revenue']),
            ];

            if ($includeProfitMetrics) {
                $rowCogs = (int) $row['_cogs'];
                $rowGrossProfit = $row['net_revenue'] - $rowCogs;
                $formatted['cogs'] = $rowCogs;
                $formatted['gross_profit'] = $rowGrossProfit;
                $formatted['formatted_cogs'] = MoneyService::formatVnd($rowCogs);
                $formatted['formatted_gross_profit'] = MoneyService::formatVnd($rowGrossProfit);
            }

            $rows[] = $formatted;
        }

        usort($rows, static fn (array $a, array $b): int => [$b['discount_total'], $b['orders_count']] <=> [$a['discount_total'], $a['orders_count']]);

        $summary = [
            'orders_count' => count($countedOrderIds),
            'gross_revenue' => $summaryGross,
            'discount_total' => $summaryDiscount,
            'net_revenue' => $summaryNet,
            'formatted_gross_revenue' => MoneyService::formatVnd($summaryGross),
            'formatted_discount_total' => MoneyService::formatVnd($summaryDiscount),
            'formatted_net_revenue' => MoneyService::formatVnd($summaryNet),
        ];

        if ($includeProfitMetrics) {
            $summaryGrossProfit = $summaryNet - $summaryCogs;
            $summary['cogs'] = $summaryCogs;
            $summary['gross_profit'] = $summaryGrossProfit;
            $summary['formatted_cogs'] = MoneyService::formatVnd($summaryCogs);
            $summary['formatted_gross_profit'] = MoneyService::formatVnd($summaryGrossProfit);
        }

        return [
            'has_data' => $rows !== [],
            'empty_message' => 'Chưa có dữ liệu',
            'can_view_profit' => $includeProfitMetrics,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'branch_id' => $branchId,
                'channel' => $channel,
                'promotion_id' => $promotionFilterId,
            ],
            'summary' => $summary,
            'rows' => $rows,
            'promotions_list' => $catalog->values(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function emptyResult(string $from, string $to, array $filters, bool $includeProfitMetrics, mixed $catalog): array
    {
        $summary = [
            'orders_count' => 0,
            'gross_revenue' => 0,
            'discount_total' => 0,
            'net_revenue' => 0,
            'formatted_gross_revenue' => MoneyService::formatVnd(0),
            'formatted_discount_total' => MoneyService::formatVnd(0),
            'formatted_net_revenue' => MoneyService::formatVnd(0),
        ];
        if ($includeProfitMetrics) {
            $summary['cogs'] = 0;
            $summary['gross_profit'] = 0;
            $summary['formatted_cogs'] = MoneyService::formatVnd(0);
            $summary['formatted_gross_profit'] = MoneyService::formatVnd(0);
        }

        return [
            'has_data' => false,
            'empty_message' => 'Chưa có dữ liệu',
            'can_view_profit' => $includeProfitMetrics,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'branch_id' => ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null,
                'channel' => ! empty($filters['channel']) ? (string) $filters['channel'] : null,
                'promotion_id' => ! empty($filters['promotion_id']) ? (int) $filters['promotion_id'] : null,
            ],
            'summary' => $summary,
            'rows' => [],
            'promotions_list' => $catalog->values(),
        ];
    }

    private function readDefaultBranchId(): ?int
    {
        $id = DB::table('branches')->where('is_default', true)->value('id')
            ?? DB::table('branches')->where('active', true)->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }
}
