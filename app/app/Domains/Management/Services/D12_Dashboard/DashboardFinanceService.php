<?php

namespace App\Domains\Management\Services\D12_Dashboard;

use App\Domains\Management\Services\D08_ExpenseIncome\FinanceCategoryService;
use App\Domains\Management\Services\D08_ExpenseIncome\FinanceReconciliationService;
use App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService;
use App\Domains\Management\Services\D10_Debt\DebtReportService;
use App\Domains\Shared\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D12 — Giá vốn, chi phí, lợi nhuận, số dư quỹ, công nợ (D12.07..D12.11, D12.14, D12.15, D12.17). CHỈ ĐỌC.
 * Chỉ được gọi cho Chủ quán / Kế toán (DashboardService kiểm quyền trước khi gọi).
 *
 * - Giá vốn (D12.07) = tiêu hao kho (stock_movements consume/reprepare) gắn đúng các dòng món đã ghi nhận doanh thu trong
 *   kỳ; định giá từng phiếu giống D08 (bcmath, InventoryService::roundVnd).
 * - Chi phí hoạt động, hao hụt, thu nhập khác (D12.08) đọc từ D08 FinanceReconciliationService::summarize (chỉ phiếu đã
 *   ghi sổ; góp/rút vốn, nhập kho, mua tài sản, trả nợ và chuyển quỹ không phải chi phí P&L).
 * - Số dư quỹ đọc từ D09 CashbookLedgerService::balances (sổ hợp nhất, không cộng trùng cọc đặt bàn).
 * - Công nợ đọc từ D10 DebtReportService.
 */
final class DashboardFinanceService
{
    public const COGS_MOVEMENT_TYPES = ['consume', 'reprepare'];

    public function __construct(
        private readonly FinanceReconciliationService $reconciliation,
        private readonly FinanceCategoryService $categories,
        private readonly CashbookLedgerService $cashbook,
        private readonly DebtReportService $debts,
    ) {}

    /**
     * Giá vốn theo từng dòng món.
     *
     * @param  Collection<int, object>  $lines
     * @return array{total: int, by_line: array<int, int>, lines_without_cost: int}
     */
    public function cogsForLines(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return ['total' => 0, 'by_line' => [], 'lines_without_cost' => 0];
        }

        $byLine = [];
        foreach ($lines->pluck('id')->chunk(500) as $ids) {
            $movements = DB::table('stock_movements')
                ->whereIntegerInRaw('order_item_id', $ids->all())
                ->whereIn('type', self::COGS_MOVEMENT_TYPES)
                ->get(['order_item_id', 'change_milli', 'unit_cost']);
            foreach ($movements as $movement) {
                $cost = InventoryService::roundVnd(
                    bcmul(bcdiv((string) abs((int) $movement->change_milli), '1000', 3), (string) ($movement->unit_cost ?? '0'), 4)
                );
                $byLine[(int) $movement->order_item_id] = ($byLine[(int) $movement->order_item_id] ?? 0) + $cost;
            }
        }

        $withoutCost = $lines->filter(fn (object $line): bool => ! isset($byLine[(int) $line->id]))->count();

        return ['total' => (int) array_sum($byLine), 'by_line' => $byLine, 'lines_without_cost' => $withoutCost];
    }

    /**
     * D12.08 + D12.14: chi phí hoạt động theo nhóm, hao hụt tách riêng, chứng từ để drill-down.
     *
     * @return array{operating_total: int, by_nature: list<array{nature: string, label: string, amount: int}>, waste: int, other_income: int, capital_in: int, capital_out: int, vouchers: list<array<string, mixed>>}
     */
    public function expenses(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $summary = $this->reconciliation->summarize([
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
        ]);
        $labels = $this->categories->natureLabels('out');

        $byNature = [];
        foreach ($summary['pnl']['operating_expenses'] as $nature => $amount) {
            if ((int) $amount === 0) {
                continue;
            }
            $byNature[] = ['nature' => (string) $nature, 'label' => $labels[$nature] ?? (string) $nature, 'amount' => (int) $amount];
        }
        usort($byNature, fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        $vouchers = collect($summary['posted_vouchers'])
            ->filter(fn (object $voucher): bool => $voucher->direction === 'out' && $this->categories->isOperatingExpenseNature((string) $voucher->nature)
                && ! ($voucher->nature === 'shipping_ops' && $voucher->shipping_scope === 'purchase'))
            ->sortByDesc('amount')
            ->take(20)
            ->map(fn (object $voucher): array => [
                'id' => (int) $voucher->id,
                'code' => (string) $voucher->voucher_code,
                'date' => (string) $voucher->occurred_date,
                'nature' => (string) $voucher->nature,
                'nature_label' => (string) $voucher->nature_label,
                'category' => (string) $voucher->category_name,
                'description' => (string) $voucher->description,
                'amount' => (int) $voucher->amount,
                'is_reversal' => $voucher->reversal_of_id !== null,
            ])
            ->values()
            ->all();

        return [
            'operating_total' => (int) $summary['pnl']['operating_expenses_total'],
            'by_nature' => $byNature,
            'waste' => (int) $summary['pnl']['waste_cost'],
            'other_income' => (int) $summary['pnl']['other_income'],
            'capital_in' => (int) $summary['non_pnl']['capital_in'],
            'capital_out' => (int) $summary['non_pnl']['capital_out'],
            'vouchers' => $vouchers,
        ];
    }

    /**
     * D12.09..D12.11: lợi nhuận gộp, lợi nhuận hoạt động, biên lợi nhuận (basis point, null khi doanh thu ≤ 0).
     *
     * @return array{gross_profit: int, operating_profit: int, gross_margin_bp: int|null, operating_margin_bp: int|null}
     */
    public function profit(int $netRevenue, int $cogs, int $operatingExpenses, int $waste): array
    {
        $gross = $netRevenue - $cogs;
        $operating = $gross - $operatingExpenses - $waste;

        return [
            'gross_profit' => $gross,
            'operating_profit' => $operating,
            'gross_margin_bp' => DashboardScope::basisPoints($gross, $netRevenue),
            'operating_margin_bp' => DashboardScope::basisPoints($operating, $netRevenue),
        ];
    }

    /**
     * D12.15: lợi nhuận gộp và lợi nhuận hoạt động theo ngày (kỳ ≤ 31 ngày) hoặc theo tháng.
     *
     * @param  array{orders: Collection<int, object>, lines: Collection<int, object>, refunds: Collection<int, object>}  $sales
     * @param  array<int, int>  $cogsByLine
     * @return array{granularity: string, series: list<array{key: string, label: string, revenue: int, cogs: int, expenses: int, gross_profit: int, operating_profit: int}>}
     */
    public function profitSeries(array $sales, array $cogsByLine, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $granularity = DashboardScope::days($from, $to) <= 31 ? 'day' : 'month';
        $buckets = DashboardScope::buckets($from, $to, $granularity);
        $revenue = array_fill_keys(array_column($buckets, 'key'), 0);
        $cogs = $revenue;

        $orderAt = $sales['orders']->keyBy('id');
        foreach ($sales['orders'] as $order) {
            $key = DashboardScope::bucketKey($order->at, $granularity);
            if (array_key_exists($key, $revenue)) {
                $revenue[$key] += (int) $order->revenue;
            }
        }
        foreach ($sales['refunds'] as $refund) {
            $key = DashboardScope::bucketKey(CarbonImmutable::parse((string) $refund->created_at), $granularity);
            if (array_key_exists($key, $revenue)) {
                $revenue[$key] -= (int) $refund->revenue_adjustment;
            }
        }
        foreach ($sales['lines'] as $line) {
            $order = $orderAt->get($line->order_id);
            $key = $order ? DashboardScope::bucketKey($order->at, $granularity) : null;
            if ($key !== null && array_key_exists($key, $cogs)) {
                $cogs[$key] += $cogsByLine[(int) $line->id] ?? 0;
            }
        }

        $series = [];
        $costsByBucket = $this->reconciliation->costsByPeriod(array_values($buckets));
        foreach (array_values($buckets) as $index => $bucket) {
            $costs = $costsByBucket[$index]['operating_total'] + $costsByBucket[$index]['waste'];
            $gross = $revenue[$bucket['key']] - $cogs[$bucket['key']];
            $series[] = [
                'key' => $bucket['key'],
                'label' => $bucket['label'],
                'revenue' => $revenue[$bucket['key']],
                'cogs' => $cogs[$bucket['key']],
                'expenses' => $costs,
                'gross_profit' => $gross,
                'operating_profit' => $gross - $costs,
            ];
        }

        return ['granularity' => $granularity, 'series' => $series];
    }

    /**
     * D12.17: món có tổng lãi gộp cao nhất (xếp theo số tiền lãi, không theo biên %).
     *
     * @param  Collection<int, array<string, mixed>>  $products
     * @param  array<int, int>  $cogsByLine
     * @return list<array{product_id: int, name: string, quantity: int, revenue: int, cogs: int, gross_profit: int, margin_bp: int|null}>
     */
    public function topProfitProducts(Collection $products, array $cogsByLine, int $limit = 10): array
    {
        return $products
            ->map(function (array $row) use ($cogsByLine): array {
                $cogs = (int) array_sum(array_map(fn (int $id): int => $cogsByLine[$id] ?? 0, $row['line_ids']));
                $profit = $row['revenue'] - $cogs;

                return [
                    'product_id' => $row['product_id'],
                    'name' => $row['name'],
                    'quantity' => $row['quantity'],
                    'revenue' => $row['revenue'],
                    'cogs' => $cogs,
                    'gross_profit' => $profit,
                    'margin_bp' => DashboardScope::basisPoints($profit, $row['revenue']),
                ];
            })
            ->sort(fn (array $a, array $b): int => [$b['gross_profit'], $a['name']] <=> [$a['gross_profit'], $b['name']])
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Số dư quỹ tiền mặt / ngân hàng hiện tại theo sổ quỹ hợp nhất D09.
     *
     * @return array{total: int, funds: list<array{code: string, label: string, balance: int}>}
     */
    public function balances(): array
    {
        $balances = $this->cashbook->balances();
        $names = DB::table('finance_accounts')->pluck('name', 'code');
        $funds = [];
        foreach ($balances as $code => $balance) {
            $funds[] = [
                'code' => (string) $code,
                'label' => (string) ($names[$code] ?? CashbookLedgerService::KINDS[$code] ?? $code),
                'balance' => (int) $balance,
            ];
        }

        return ['total' => (int) array_sum($balances), 'funds' => $funds];
    }

    /**
     * Tổng phải thu, phải trả, quá hạn (D10).
     *
     * @return array{receivable_total: int, payable_total: int, overdue_total: int, overdue_count: int}
     */
    public function debts(): array
    {
        $openItems = $this->debts->openItems();
        $aging = $this->debts->agingSummary(null, $openItems);
        $alerts = $this->debts->alerts(null, null, $openItems);

        return [
            'receivable_total' => (int) $aging['receivable_total'],
            'payable_total' => (int) $aging['payable_total'],
            'overdue_total' => (int) $alerts['overdue_total'],
            'overdue_count' => count($alerts['overdue']),
        ];
    }
}
