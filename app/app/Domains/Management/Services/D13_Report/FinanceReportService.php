<?php

namespace App\Domains\Management\Services\D13_Report;

use App\Domains\Management\Services\D08_ExpenseIncome\FinanceCategoryService;
use App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService;
use App\Domains\Operations\Services\C05_Supplier\SupplierDebtService;
use App\Domains\Shared\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D13.13..D13.18 — Báo cáo tài chính: giá vốn, lợi nhuận SP, lợi nhuận toàn quán, chi phí, dòng tiền, công nợ.
 *
 * CHỈ ĐỌC. Chỉ được gọi khi người dùng là Chủ quán / Kế toán có quyền `reports.profit`.
 */
final class FinanceReportService
{
    public const COGS_MOVEMENT_TYPES = ['consume', 'reprepare'];

    public const AGING_BUCKETS = [
        'overdue' => 'Quá hạn',
        '0_7' => 'Đến hạn 0–7 ngày',
        '8_30' => 'Đến hạn 8–30 ngày',
        'over_30' => 'Trên 30 ngày',
        'no_due_date' => 'Chưa đặt hạn',
    ];

    public function __construct(
        private readonly FinanceCategoryService $categories,
        private readonly CashbookLedgerService $cashbook,
        private readonly SupplierDebtService $supplierDebts,
    ) {}

    /**
     * D13.13 — Giá vốn thực tế (từ stock_movements consume/reprepare hoặc snapshot cogs_amount)
     * và đối chiếu ước tính (InventoryService::estimatedCost) cho các dòng thiếu giá vốn thực tế.
     *
     * @param  Collection<int, object>  $lines
     * @return array{actual_total: int, estimated_fallback_total: int, total_with_estimate: int, actual_count: int, estimated_count: int, by_line_actual: array<int, int>, by_line_effective: array<int, int>, by_line_is_estimated: array<int, bool>}
     */
    public function cogs(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [
                'actual_total' => 0,
                'estimated_fallback_total' => 0,
                'total_with_estimate' => 0,
                'actual_count' => 0,
                'estimated_count' => 0,
                'by_line_actual' => [],
                'by_line_effective' => [],
                'by_line_is_estimated' => [],
            ];
        }

        $byLineMovements = [];
        foreach ($lines->pluck('id')->chunk(500) as $ids) {
            $movements = DB::table('stock_movements')
                ->whereIn('order_item_id', $ids->all())
                ->whereIn('type', self::COGS_MOVEMENT_TYPES)
                ->get(['order_item_id', 'change_milli', 'unit_cost']);
            foreach ($movements as $mv) {
                $cost = InventoryService::roundVnd(
                    bcmul(bcdiv((string) abs((int) $mv->change_milli), '1000', 3), (string) ($mv->unit_cost ?? '0'), 4)
                );
                $byLineMovements[(int) $mv->order_item_id] = ($byLineMovements[(int) $mv->order_item_id] ?? 0) + $cost;
            }
        }

        $byLineActual = [];
        $byLineEffective = [];
        $byLineIsEstimated = [];
        $estimateCache = [];
        $actualTotal = 0;
        $estimatedFallbackTotal = 0;
        $actualCount = 0;
        $estimatedCount = 0;

        foreach ($lines as $line) {
            $id = (int) $line->id;
            if (array_key_exists($id, $byLineMovements)) {
                $cost = $byLineMovements[$id];
                $byLineActual[$id] = $cost;
                $byLineEffective[$id] = $cost;
                $byLineIsEstimated[$id] = false;
                $actualTotal += $cost;
                $actualCount++;

                continue;
            }

            if (isset($line->cogs_amount) && $line->cogs_amount !== null && (int) $line->cogs_amount > 0) {
                $cost = (int) $line->cogs_amount;
                $byLineActual[$id] = $cost;
                $byLineEffective[$id] = $cost;
                $byLineIsEstimated[$id] = false;
                $actualTotal += $cost;
                $actualCount++;

                continue;
            }

            $toppings = json_decode((string) ($line->topping_ids ?? '[]'), true) ?: [];
            $toppings = array_values(array_map('intval', $toppings));
            sort($toppings);
            $sizeId = ! empty($line->product_size_id) ? (int) $line->product_size_id : null;
            $cacheKey = (int) $line->product_id.':'.($sizeId ?? '0').':'.implode(',', $toppings);

            if (! array_key_exists($cacheKey, $estimateCache)) {
                $estimateCache[$cacheKey] = InventoryService::estimatedCost((int) $line->product_id, $sizeId, $toppings);
            }

            $est = $estimateCache[$cacheKey] * (int) $line->quantity;
            $byLineEffective[$id] = $est;
            $byLineIsEstimated[$id] = true;
            $estimatedFallbackTotal += $est;
            $estimatedCount++;
        }

        return [
            'actual_total' => $actualTotal,
            'estimated_fallback_total' => $estimatedFallbackTotal,
            'total_with_estimate' => $actualTotal + $estimatedFallbackTotal,
            'actual_count' => $actualCount,
            'estimated_count' => $estimatedCount,
            'by_line_actual' => $byLineActual,
            'by_line_effective' => $byLineEffective,
            'by_line_is_estimated' => $byLineIsEstimated,
        ];
    }

    /**
     * D13.14 — Lợi nhuận từng sản phẩm (doanh thu thuần dòng trừ giá vốn dòng).
     *
     * @param  list<array<string, mixed>>  $productRows
     * @param  array<string, mixed>  $cogsData
     * @return list<array<string, mixed>>
     */
    public function productProfit(array $productRows, array $cogsData): array
    {
        $byLineActual = $cogsData['by_line_actual'];
        $byLineEffective = $cogsData['by_line_effective'];
        $byLineEst = $cogsData['by_line_is_estimated'];

        $rows = [];
        foreach ($productRows as $row) {
            $actual = 0;
            $effective = 0;
            $estCount = 0;
            foreach ($row['line_ids'] as $lineId) {
                $actual += $byLineActual[$lineId] ?? 0;
                $effective += $byLineEffective[$lineId] ?? 0;
                if (! empty($byLineEst[$lineId])) {
                    $estCount++;
                }
            }
            $grossProfit = $row['net_revenue'] - $actual;
            $rows[] = [
                'product_id' => $row['product_id'],
                'name' => $row['name'],
                'category' => $row['category'],
                'quantity' => $row['net_quantity'],
                'net_revenue' => $row['net_revenue'],
                'actual_cogs' => $actual,
                'cogs_with_estimate' => $effective,
                'estimated_lines' => $estCount,
                'gross_profit' => $grossProfit,
                'margin_bp' => ReportScope::basisPoints($grossProfit, $row['net_revenue']),
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['gross_profit'], $a['name']] <=> [$a['gross_profit'], $b['name']]);

        return $rows;
    }

    /**
     * D13.16 — Báo cáo chi phí theo danh mục, kỳ phát sinh và trạng thái chứng từ (`finance_vouchers`).
     *
     * @return array<string, mixed>
     */
    public function expenses(CarbonImmutable $from, CarbonImmutable $to, ?int $branchId = null): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $catNames = ReportScope::hasTable('finance_categories')
            ? DB::table('finance_categories')->pluck('name', 'code')->mapWithKeys(fn ($v, $k) => [strtolower((string) $k) => (string) $v])->all()
            : [];
        $natureLabels = $this->categories->natureLabels();

        $rows = DB::table('finance_vouchers as v')
            ->leftJoin('users as u', 'u.id', '=', 'v.user_id')
            ->select('v.*', 'u.name as creator_name')
            ->orderBy('v.id')
            ->get();

        $directionById = $rows->pluck('direction', 'id');
        $defaultBranchId = ReportScope::defaultBranchId();

        $operatingTotal = 0;
        $otherIncomeTotal = 0;
        $nonPnlOutTotal = 0;
        $capitalIn = 0;
        $capitalOut = 0;
        $byCategory = [];
        $byPeriod = [];
        $byStatus = [
            'posted' => ['status' => 'posted', 'label' => 'Đã ghi sổ', 'count' => 0, 'amount' => 0],
            'pending_approval' => ['status' => 'pending_approval', 'label' => 'Chờ duyệt', 'count' => 0, 'amount' => 0],
            'draft' => ['status' => 'draft', 'label' => 'Nháp', 'count' => 0, 'amount' => 0],
            'rejected' => ['status' => 'rejected', 'label' => 'Từ chối', 'count' => 0, 'amount' => 0],
        ];
        $vouchers = [];
        $hasUnposted = false;

        foreach ($rows as $row) {
            $extra = json_decode((string) ($row->extra ?? '{}'), true) ?: [];
            $occurredDate = substr((string) ($row->occurred_at ?? $extra['occurred_at'] ?? $row->created_at), 0, 10);
            if ($occurredDate < $fromDate || $occurredDate > $toDate) {
                continue;
            }

            $vBranch = $row->branch_id ?? $extra['branch_id'] ?? null;
            $resolvedBranch = $vBranch !== null ? (int) $vBranch : $defaultBranchId;
            if ($branchId !== null && $resolvedBranch !== $branchId) {
                continue;
            }

            $status = (string) ($row->status ?? 'posted');
            $direction = (string) $row->direction;
            $amount = (int) $row->amount;
            $code = (string) $row->category_code;
            $nature = (string) ($row->nature ?? $extra['nature'] ?? $this->categories->resolveNature($code, $direction));
            $shippingScope = (string) ($row->shipping_scope ?? $extra['shipping_scope'] ?? '');

            if ($nature === 'shipping_ops' && $shippingScope === 'purchase') {
                $nature = 'inventory_purchase';
            }

            $reversalOfId = $row->reversal_of_id ?? $extra['reversal_of_id'] ?? null;
            $origDirection = $reversalOfId !== null ? ($directionById[(int) $reversalOfId] ?? null) : null;
            $isReversalOpposite = $reversalOfId !== null && $origDirection !== null && $origDirection !== $direction;
            $signed = $isReversalOpposite ? -$amount : $amount;

            $catKey = strtolower($code);
            $catLabel = $catNames[$catKey] ?? ($natureLabels[$nature] ?? $code);

            if ($direction === 'out') {
                if (! isset($byStatus[$status])) {
                    $byStatus[$status] = ['status' => $status, 'label' => $status, 'count' => 0, 'amount' => 0];
                }
                $byStatus[$status]['count']++;
                $byStatus[$status]['amount'] += $signed;
            }

            if (in_array($status, ['draft', 'pending_approval'], true)) {
                $hasUnposted = true;
            }

            if ($status !== 'posted') {
                continue;
            }

            $isOperating = $direction === 'out' && $this->categories->isOperatingExpenseNature($nature);
            if ($nature === 'capital_in') {
                $capitalIn += $signed;
            } elseif ($nature === 'capital_out') {
                $capitalOut += $signed;
            } elseif ($nature === 'other_income' || ($direction === 'in' && $nature !== 'capital_in')) {
                $otherIncomeTotal += $signed;
            } elseif ($isOperating || ($isReversalOpposite && $this->categories->isOperatingExpenseNature($nature))) {
                $operatingTotal += $signed;
                if (! isset($byCategory[$catKey])) {
                    $byCategory[$catKey] = [
                        'category_code' => $code,
                        'category_name' => $catLabel,
                        'nature' => $nature,
                        'nature_label' => $natureLabels[$nature] ?? $nature,
                        'count' => 0,
                        'amount' => 0,
                    ];
                }
                $byCategory[$catKey]['count']++;
                $byCategory[$catKey]['amount'] += $signed;

                $monthKey = substr($occurredDate, 0, 7);
                if (! isset($byPeriod[$monthKey])) {
                    $byPeriod[$monthKey] = ['period' => $monthKey, 'count' => 0, 'amount' => 0];
                }
                $byPeriod[$monthKey]['count']++;
                $byPeriod[$monthKey]['amount'] += $signed;

                $vouchers[] = [
                    'id' => (int) $row->id,
                    'voucher_code' => (string) ($row->voucher_code ?? $extra['voucher_code'] ?? ('PC-'.$row->id)),
                    'occurred_at' => $occurredDate,
                    'paid_at' => substr((string) ($row->paid_at ?? $extra['paid_at'] ?? ''), 0, 10) ?: null,
                    'category_code' => $code,
                    'category_name' => $catLabel,
                    'nature' => $nature,
                    'nature_label' => $natureLabels[$nature] ?? $nature,
                    'fund' => (string) $row->fund,
                    'status' => $status,
                    'amount' => $signed,
                    'description' => (string) $row->description,
                    'creator_name' => (string) ($row->creator_name ?? ''),
                    'is_reversal' => $reversalOfId !== null,
                ];
            } else {
                $nonPnlOutTotal += $signed;
            }
        }

        $categoryRows = array_values($byCategory);
        usort($categoryRows, fn (array $a, array $b): int => [$b['amount'], $a['category_name']] <=> [$a['amount'], $b['category_name']]);
        ksort($byPeriod);

        return [
            'operating_total' => $operatingTotal,
            'other_income' => $otherIncomeTotal,
            'non_pnl_out' => $nonPnlOutTotal,
            'capital_in' => $capitalIn,
            'capital_out' => $capitalOut,
            'by_category' => $categoryRows,
            'by_period' => array_values($byPeriod),
            'by_status' => array_values($byStatus),
            'vouchers' => $vouchers,
            'has_unposted' => $hasUnposted,
        ];
    }

    /**
     * Tổng hao hụt không trùng lặp (dùng chung cho P&L D13.15).
     */
    public function wasteCost(CarbonImmutable $from, CarbonImmutable $to, array $filters = []): int
    {
        $wasteRows = DB::table('waste_classifications')
            ->whereBetween('created_at', [$from, $to])
            ->get(['stock_movement_id', 'cost_amount']);

        $wcMovementIds = [];
        $total = 0;
        foreach ($wasteRows as $wc) {
            $total += (int) $wc->cost_amount;
            if ($wc->stock_movement_id !== null) {
                $wcMovementIds[(int) $wc->stock_movement_id] = true;
            }
        }

        $movements = DB::table('stock_movements as m')
            ->leftJoin('order_items as i', 'i.id', '=', 'm.order_item_id')
            ->leftJoin('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->leftJoin('orders as o', 'o.id', '=', 'b.order_id')
            ->whereIn('m.type', ['waste', 'damaged', 'loss', 'consume'])
            ->whereBetween('m.created_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.is_demo', false))
            ->when(! empty($filters['branch_id']), function ($q) use ($filters): void {
                $branchId = (int) $filters['branch_id'];
                $isDefault = $branchId === ReportScope::defaultBranchId();
                $q->where(function ($sub) use ($branchId, $isDefault): void {
                    $sub->whereNull('o.id')->orWhere('o.branch_id', $branchId);
                    if ($isDefault) {
                        $sub->orWhereNull('o.branch_id');
                    }
                });
            })
            ->get(['m.id', 'm.type', 'm.change_milli', 'm.unit_cost', 'i.status as item_status']);

        foreach ($movements as $mv) {
            if (isset($wcMovementIds[(int) $mv->id])) {
                continue;
            }
            $isCancelledConsume = $mv->type === 'consume' && $mv->item_status === 'cancelled';
            if ($mv->type === 'consume' && ! $isCancelledConsume) {
                continue;
            }
            $total += InventoryService::roundVnd(
                bcmul(bcdiv((string) abs((int) $mv->change_milli), '1000', 3), (string) ($mv->unit_cost ?? '0'), 4)
            );
        }

        return $total;
    }

    /**
     * D13.15 — Lợi nhuận toàn quán (gross, chi phí hoạt động, hao hụt và operating profit).
     *
     * @param  array<string, mixed>  $cogsData
     * @param  array<string, mixed>  $expensesData
     * @return array<string, int|null>
     */
    public function storeProfit(int $netRevenue, array $cogsData, array $expensesData, int $wasteCost): array
    {
        $cogs = (int) $cogsData['actual_total'];
        $operatingExpenses = (int) $expensesData['operating_total'];
        $otherIncome = (int) $expensesData['other_income'];
        $grossProfit = $netRevenue - $cogs;
        $operatingProfit = $grossProfit - $operatingExpenses - $wasteCost;

        return [
            'net_revenue' => $netRevenue,
            'cogs' => $cogs,
            'cogs_estimated_fallback' => (int) $cogsData['estimated_fallback_total'],
            'cogs_estimated_count' => (int) $cogsData['estimated_count'],
            'gross_profit' => $grossProfit,
            'operating_expenses' => $operatingExpenses,
            'waste' => $wasteCost,
            'operating_profit' => $operatingProfit,
            'other_income' => $otherIncome,
            'net_profit' => $operatingProfit + $otherIncome,
            'gross_margin_bp' => ReportScope::basisPoints($grossProfit, $netRevenue),
            'operating_margin_bp' => ReportScope::basisPoints($operatingProfit, $netRevenue),
        ];
    }

    /**
     * D13.17 — Báo cáo dòng tiền (thu/chi thực, chuyển nội bộ tách riêng, số dư đầu/cuối kỳ theo quỹ).
     *
     * @return array<string, mixed>
     */
    public function cashflow(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $cFrom = Carbon::parse($from->toDateTimeString());
        $cTo = Carbon::parse($to->toDateTimeString());

        $daily = $this->cashbook->dailyFlow($cFrom, $cTo);
        $monthly = $this->cashbook->monthlyFlow($cFrom, $cTo);

        $accounts = DB::table('finance_accounts')->orderBy('kind')->orderBy('name')->get();
        $openBalances = $this->cashbook->balances($cFrom->copy()->subSecond());
        $closeBalances = $this->cashbook->balances($cTo);

        $fundMeta = [];
        foreach ($accounts as $acc) {
            $fundMeta[(string) $acc->code] = [
                'code' => (string) $acc->code,
                'name' => (string) $acc->name,
                'kind' => (string) $acc->kind,
                'active' => (bool) $acc->active,
            ];
        }

        $allFundCodes = array_unique(array_merge(
            array_keys($fundMeta),
            array_keys($openBalances),
            array_keys($closeBalances),
            array_keys($monthly['by_fund'])
        ));

        $entriesByFund = $this->cashbook->entries($cFrom, $cTo)->groupBy('fund');
        $byFund = [];
        foreach ($allFundCodes as $code) {
            $meta = $fundMeta[$code] ?? ['code' => $code, 'name' => CashbookLedgerService::KINDS[$code] ?? $code, 'kind' => $code, 'active' => true];
            $fundRows = $entriesByFund->get($code, collect());
            $in = (int) $fundRows->where('is_internal', false)->where('is_opening', false)->where('direction', 'in')->sum('amount');
            $out = (int) $fundRows->where('is_internal', false)->where('is_opening', false)->where('direction', 'out')->sum('amount');
            $internalIn = (int) $fundRows->where('is_internal', true)->where('direction', 'in')->sum('amount');
            $internalOut = (int) $fundRows->where('is_internal', true)->where('direction', 'out')->sum('amount');
            $opening = (int) ($openBalances[$code] ?? 0);
            $closing = (int) ($closeBalances[$code] ?? 0);

            $byFund[] = [
                'code' => $code,
                'name' => $meta['name'],
                'kind' => $meta['kind'],
                'opening' => $opening,
                'in' => $in,
                'out' => $out,
                'internal_in' => $internalIn,
                'internal_out' => $internalOut,
                'net' => $in - $out,
                'closing' => $closing,
            ];
        }

        $byCategory = [];
        foreach ($monthly['by_category'] as $code => $vals) {
            $byCategory[] = [
                'category' => (string) $code,
                'label' => $this->cashbook->categoryLabel((string) $code),
                'in' => (int) $vals['in'],
                'out' => (int) $vals['out'],
                'net' => (int) $vals['in'] - (int) $vals['out'],
            ];
        }

        return [
            'totals' => $daily['totals'],
            'by_fund' => $byFund,
            'by_day' => $daily['days'],
            'by_category' => $byCategory,
        ];
    }

    /**
     * D13.18 — Báo cáo công nợ: dư phải thu/phải trả, tuổi nợ (overdue, 0–7, 8–30, >30 ngày) và thanh toán (tách reversal).
     *
     * @return array<string, mixed>
     */
    public function debts(CarbonImmutable $from, CarbonImmutable $to, ?int $branchId = null): array
    {
        $today = CarbonImmutable::now(ReportScope::TIMEZONE)->startOfDay();

        $receivableBuckets = array_fill_keys(array_keys(self::AGING_BUCKETS), 0);
        $payableBuckets = $receivableBuckets;
        $openItems = [];

        $debtsQuery = DB::table('business_debts')->where('status', 'open')->orderBy('due_on')->orderBy('id');
        if ($branchId !== null && ReportScope::hasColumn('business_debts', 'branch_id')) {
            ReportScope::applyBranchScope($debtsQuery, $branchId);
        }

        foreach ($debtsQuery->get() as $debt) {
            $remaining = max(0, (int) $debt->amount - (int) $debt->paid_amount);
            if ($remaining <= 0) {
                continue;
            }
            [$bucket, $daysToDue] = $this->classifyAging($debt->due_on ? (string) $debt->due_on : null, $today);
            if ($debt->kind === 'receivable') {
                $receivableBuckets[$bucket] += $remaining;
            } else {
                $payableBuckets[$bucket] += $remaining;
            }
            $openItems[] = [
                'source' => 'business_debt',
                'id' => (int) $debt->id,
                'kind' => (string) $debt->kind,
                'kind_label' => $debt->kind === 'receivable' ? 'Phải thu' : 'Phải trả',
                'party_name' => (string) $debt->party_name,
                'amount' => (int) $debt->amount,
                'paid_amount' => (int) $debt->paid_amount,
                'remaining' => $remaining,
                'due_on' => $debt->due_on ? (string) $debt->due_on : null,
                'days_to_due' => $daysToDue,
                'bucket' => $bucket,
                'bucket_label' => self::AGING_BUCKETS[$bucket],
            ];
        }

        $includeSuppliers = $branchId === null || $branchId === ReportScope::defaultBranchId();
        if ($includeSuppliers) {
            $schedule = $this->supplierDebts->dueSchedule(null, $today->toDateString());
            foreach ($schedule['schedules'] as $row) {
                $remaining = (int) $row['remaining'];
                if ($remaining <= 0) {
                    continue;
                }
                [$bucket, $daysToDue] = $this->classifyAging((string) $row['due_on'], $today);
                $payableBuckets[$bucket] += $remaining;
                $openItems[] = [
                    'source' => 'supplier',
                    'id' => (int) $row['stock_document_id'],
                    'kind' => 'payable',
                    'kind_label' => 'Phải trả NCC',
                    'party_name' => $row['supplier_code'].' · '.$row['supplier_name'],
                    'amount' => (int) $row['total_cost'],
                    'paid_amount' => (int) $row['total_cost'] - $remaining,
                    'remaining' => $remaining,
                    'due_on' => (string) $row['due_on'],
                    'days_to_due' => $daysToDue,
                    'bucket' => $bucket,
                    'bucket_label' => self::AGING_BUCKETS[$bucket],
                ];
            }
        }

        // Thanh toán công nợ trong kỳ (tách reversal_of_id / method = 'reversal')
        $debtPaymentQuery = DB::table('debt_payments as p')
            ->join('business_debts as d', 'd.id', '=', 'p.business_debt_id')
            ->whereBetween('p.created_at', [$from, $to]);
        if ($branchId !== null && ReportScope::hasColumn('business_debts', 'branch_id')) {
            ReportScope::applyBranchScope($debtPaymentQuery, $branchId, 'd.branch_id');
        }
        $hasReversalCol = ReportScope::hasColumn('debt_payments', 'reversal_of_id');
        $debtPayRows = $debtPaymentQuery->orderBy('p.id')->get([
            'p.id', 'p.business_debt_id', 'p.amount', 'p.method', 'p.created_at',
            'd.kind', 'd.party_name',
            ...($hasReversalCol ? ['p.reversal_of_id'] : []),
        ]);

        $receivablePaidGross = 0;
        $receivableReversed = 0;
        $payablePaidGross = 0;
        $payableReversed = 0;
        $payments = [];

        foreach ($debtPayRows as $pay) {
            $isReversal = (string) $pay->method === 'reversal' || (! empty($pay->reversal_of_id));
            $amt = (int) $pay->amount;
            if ($pay->kind === 'receivable') {
                if ($isReversal) {
                    $receivableReversed += $amt;
                } else {
                    $receivablePaidGross += $amt;
                }
            } else {
                if ($isReversal) {
                    $payableReversed += $amt;
                } else {
                    $payablePaidGross += $amt;
                }
            }
            $payments[] = [
                'source' => 'debt_payment',
                'id' => (int) $pay->id,
                'kind' => (string) $pay->kind,
                'party_name' => (string) $pay->party_name,
                'method' => (string) $pay->method,
                'amount' => $amt,
                'is_reversal' => $isReversal,
                'signed_amount' => $isReversal ? -$amt : $amt,
                'created_at' => (string) $pay->created_at,
            ];
        }

        $supplierPaidOut = 0;
        $supplierRefundIn = 0;
        if ($includeSuppliers) {
            $supPays = DB::table('supplier_payments as sp')
                ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
                ->whereBetween('sp.created_at', [$from, $to])
                ->orderBy('sp.id')
                ->get(['sp.id', 'sp.amount', 'sp.method', 'sp.direction', 'sp.created_at', 's.code', 's.name']);
            foreach ($supPays as $sp) {
                $amt = (int) $sp->amount;
                if ($sp->direction === 'out') {
                    $supplierPaidOut += $amt;
                } else {
                    $supplierRefundIn += $amt;
                }
                $payments[] = [
                    'source' => 'supplier_payment',
                    'id' => (int) $sp->id,
                    'kind' => 'payable',
                    'party_name' => $sp->code.' · '.$sp->name,
                    'method' => (string) $sp->method,
                    'amount' => $amt,
                    'is_reversal' => $sp->direction === 'in',
                    'signed_amount' => $sp->direction === 'in' ? -$amt : $amt,
                    'created_at' => (string) $sp->created_at,
                ];
            }
        }

        return [
            'receivable_total' => array_sum($receivableBuckets),
            'payable_total' => array_sum($payableBuckets),
            'overdue_receivable' => $receivableBuckets['overdue'],
            'overdue_payable' => $payableBuckets['overdue'],
            'overdue_total' => $receivableBuckets['overdue'] + $payableBuckets['overdue'],
            'aging' => [
                'buckets' => self::AGING_BUCKETS,
                'receivable' => $receivableBuckets,
                'payable' => $payableBuckets,
            ],
            'payments_summary' => [
                'receivable_gross' => $receivablePaidGross,
                'receivable_reversed' => $receivableReversed,
                'receivable_net' => $receivablePaidGross - $receivableReversed,
                'payable_other_gross' => $payablePaidGross,
                'payable_other_reversed' => $payableReversed,
                'payable_other_net' => $payablePaidGross - $payableReversed,
                'supplier_paid_out' => $supplierPaidOut,
                'supplier_refund_in' => $supplierRefundIn,
                'supplier_net' => $supplierPaidOut - $supplierRefundIn,
            ],
            'open_items' => $openItems,
            'payments' => $payments,
        ];
    }

    /**
     * @return array{0: string, 1: int|null}
     */
    private function classifyAging(?string $dueOn, CarbonImmutable $today): array
    {
        if ($dueOn === null || $dueOn === '') {
            return ['no_due_date', null];
        }
        $due = CarbonImmutable::parse($dueOn, ReportScope::TIMEZONE)->startOfDay();
        $daysToDue = (int) $today->diffInDays($due, false);

        $bucket = match (true) {
            $daysToDue < 0 => 'overdue',
            $daysToDue <= 7 => '0_7',
            $daysToDue <= 30 => '8_30',
            default => 'over_30',
        };

        return [$bucket, $daysToDue];
    }
}
