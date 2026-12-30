<?php

namespace App\Domains\Management\Services\D08_ExpenseIncome;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Đối soát & Tổng hợp Thu Chi: Phân tách Dòng tiền (Cash Flow) vs Doanh thu / Chi phí / Lợi nhuận (P&L) (D08.05..D08.16, D08.23).
 * Chống cộng trùng nguồn POS (payments - refunds), nhập kho vs tiêu hao, chi lương D07, và loại trừ góp/rút vốn khỏi P&L.
 */
final class FinanceReconciliationService
{
    public function __construct(
        private readonly FinanceCategoryService $categories,
        private readonly VoucherService $vouchers,
    ) {}

    /**
     * Chi phí hoạt động và hao hụt của nhiều khoảng ngày (D12.15): đọc dữ liệu một lần rồi chia theo khoảng. Mỗi khoảng
     * cho đúng số của summarize() với riêng khoảng đó.
     *
     * @param  list<array{from: CarbonImmutable, to: CarbonImmutable}>  $periods
     * @return list<array{operating_total: int, waste: int}>
     */
    public function costsByPeriod(array $periods): array
    {
        if ($periods === []) {
            return [];
        }
        $first = min(array_map(fn (array $period): string => $period['from']->toDateString(), $periods));
        $last = max(array_map(fn (array $period): string => $period['to']->toDateString(), $periods));
        $range = [CarbonImmutable::parse($first)->startOfDay(), CarbonImmutable::parse($last)->endOfDay()];
        $movements = $this->stockMovements(...$range);
        $wasteClassifications = $this->wasteClassifications(...$range);
        $vouchers = $this->vouchers->listAllFilteredVouchers([
            'status' => 'posted',
            'from_date' => $first,
            'to_date' => $last,
            'date_field' => 'occurred_at',
        ]);

        return array_map(function (array $period) use ($movements, $wasteClassifications, $vouchers): array {
            [$from, $to] = [$period['from']->toDateString(), $period['to']->toDateString()];
            $inPeriod = fn (string $day): bool => strcmp($day, $from) >= 0 && strcmp($day, $to) <= 0;
            $within = fn (object $row): bool => $inPeriod(substr((string) $row->created_at, 0, 10));
            $posted = $vouchers->filter(fn (object $voucher): bool => $inPeriod($voucher->occurred_date));

            return [
                'operating_total' => (int) array_sum($this->voucherTotals($posted)['operating']),
                'waste' => $this->stockCosts($movements->filter($within), $wasteClassifications->filter($within))['waste'],
            ];
        }, $periods);
    }

    /**
     * Phiếu kho tiêu hao, hao hụt và nhập hàng trong khoảng ngày (loại đơn demo). Lấy đến trước 0:00 hôm sau, để giờ có
     * phần lẻ giây hoặc dạng ISO không bị rơi khỏi ngày cuối.
     *
     * @return Collection<int, object>
     */
    private function stockMovements(CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return DB::table('stock_movements as m')
            ->leftJoin('order_items as i', 'i.id', '=', 'm.order_item_id')
            ->leftJoin('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->leftJoin('orders as o', 'o.id', '=', 'b.order_id')
            ->whereIn('m.type', ['consume', 'reprepare', 'waste', 'purchase'])
            ->where('m.created_at', '>=', $start)
            ->where('m.created_at', '<', $end->addDay()->startOfDay())
            ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.is_demo', false))
            ->get(['m.id', 'm.type', 'm.change_milli', 'm.unit_cost', 'm.created_at', 'i.status as item_status']);
    }

    /**
     * Hao hụt đã phân loại trong khoảng ngày, cùng cách tính ngày với phiếu kho.
     *
     * @return Collection<int, object>
     */
    private function wasteClassifications(CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return DB::table('waste_classifications')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end->addDay()->startOfDay())
            ->get(['stock_movement_id', 'cost_amount', 'created_at']);
    }

    /**
     * @param  Collection<int, object>  $movements
     * @param  Collection<int, object>  $wasteClassifications
     * @return array{material: int, waste: int, received: int}
     */
    private function stockCosts(Collection $movements, Collection $wasteClassifications): array
    {
        $wasteMovementMap = [];
        $standaloneWasteCost = 0;
        foreach ($wasteClassifications as $wc) {
            if ($wc->stock_movement_id !== null) {
                $wasteMovementMap[(int) $wc->stock_movement_id] = true;
            } else {
                $standaloneWasteCost += (int) $wc->cost_amount;
            }
        }

        $cogsMaterial = 0;
        $wasteCost = $standaloneWasteCost;
        $inventoryReceivedValue = 0;

        foreach ($movements as $mv) {
            $absMilli = abs((int) $mv->change_milli);
            $cost = InventoryService::roundVnd(
                bcmul(bcdiv((string) $absMilli, '1000', 3), (string) ($mv->unit_cost ?? '0'), 4)
            );

            if ($mv->type === 'purchase') {
                $inventoryReceivedValue += $cost;

                continue;
            }

            if ($mv->type === 'waste' || isset($wasteMovementMap[(int) $mv->id]) || $mv->item_status === 'cancelled') {
                $wasteCost += $cost;
            } else {
                $cogsMaterial += $cost;
            }
        }

        return ['material' => $cogsMaterial, 'waste' => $wasteCost, 'received' => $inventoryReceivedValue];
    }

    /**
     * Cộng các phiếu thu chi đã ghi sổ theo quỹ và theo nhóm; phiếu đảo ngược chiều bị trừ đi.
     *
     * @param  Collection<int, object>  $postedVouchers
     * @return array<string, mixed>
     */
    private function voucherTotals(Collection $postedVouchers): array
    {
        $voucherCashIn = ['cash' => 0, 'bank' => 0];
        $voucherCashOut = ['cash' => 0, 'bank' => 0];

        $otherIncome = 0;
        $capitalIn = 0;
        $capitalOut = 0;
        $inventoryPurchasePaid = 0;
        $assetPaid = 0;
        $debtPaid = 0;

        $operatingByNature = [
            'payroll' => 0,
            'rent' => 0,
            'utilities' => 0,
            'marketing' => 0,
            'maintenance' => 0,
            'shipping_ops' => 0,
            'other_expense' => 0,
        ];

        $cashOutByBucket = [
            'operating' => 0,
            'inventory_purchase' => 0,
            'asset' => 0,
            'debt_payment' => 0,
            'capital_out' => 0,
        ];

        $cashInByBucket = [
            'other_income' => 0,
            'capital_in' => 0,
        ];

        foreach ($postedVouchers as $v) {
            $amount = (int) $v->amount;
            $fund = (string) $v->fund;
            if (isset($voucherCashIn[$fund])) {
                if ($v->direction === 'in') {
                    $voucherCashIn[$fund] += $amount;
                } else {
                    $voucherCashOut[$fund] += $amount;
                }
            }

            $nature = (string) $v->nature;
            if ($nature === 'shipping_ops' && $v->shipping_scope === 'purchase') {
                $nature = 'inventory_purchase';
            }

            $isReversalOpposite = $v->reversal_of_id !== null
                && ! empty($v->original_direction)
                && $v->original_direction !== $v->direction;
            $signed = $isReversalOpposite ? -$amount : $amount;

            if ($nature === 'capital_in') {
                $capitalIn += $signed;
                $cashInByBucket['capital_in'] += $signed;
            } elseif ($nature === 'capital_out') {
                $capitalOut += $signed;
                $cashOutByBucket['capital_out'] += $signed;
            } elseif ($nature === 'other_income') {
                $otherIncome += $signed;
                $cashInByBucket['other_income'] += $signed;
            } elseif ($nature === 'inventory_purchase') {
                $inventoryPurchasePaid += $signed;
                $cashOutByBucket['inventory_purchase'] += $signed;
            } elseif ($nature === 'asset') {
                $assetPaid += $signed;
                $cashOutByBucket['asset'] += $signed;
            } elseif ($nature === 'debt_payment') {
                $debtPaid += $signed;
                $cashOutByBucket['debt_payment'] += $signed;
            } elseif (array_key_exists($nature, $operatingByNature)) {
                $operatingByNature[$nature] += $signed;
                $cashOutByBucket['operating'] += $signed;
            } elseif ($v->direction === 'in') {
                $otherIncome += $signed;
                $cashInByBucket['other_income'] += $signed;
            } else {
                $operatingByNature['other_expense'] += $signed;
                $cashOutByBucket['operating'] += $signed;
            }
        }

        return [
            'cash_in' => $voucherCashIn,
            'cash_out' => $voucherCashOut,
            'other_income' => $otherIncome,
            'capital_in' => $capitalIn,
            'capital_out' => $capitalOut,
            'inventory_purchase' => $inventoryPurchasePaid,
            'asset' => $assetPaid,
            'debt' => $debtPaid,
            'operating' => $operatingByNature,
            'out_buckets' => $cashOutByBucket,
            'in_buckets' => $cashInByBucket,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summarize(array $filters = []): array
    {
        $fromDate = ! empty($filters['from_date'])
            ? CarbonImmutable::parse((string) $filters['from_date'])->toDateString()
            : now()->startOfMonth()->toDateString();
        $toDate = ! empty($filters['to_date'])
            ? CarbonImmutable::parse((string) $filters['to_date'])->toDateString()
            : now()->toDateString();

        if ($toDate < $fromDate) {
            $toDate = $fromDate;
        }

        $fundFilter = in_array(($filters['fund'] ?? ''), ['cash', 'bank'], true)
            ? (string) $filters['fund']
            : '';

        $start = CarbonImmutable::parse($fromDate)->startOfDay();
        $end = CarbonImmutable::parse($toDate)->endOfDay();

        // 1. Nguồn POS duy nhất (D08.05): payments succeeded trừ refunds (loại đơn demo).
        $posPayments = DB::table('payments as p')
            ->leftJoin('orders as o', 'o.id', '=', 'p.order_id')
            ->where('p.status', 'succeeded')
            ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.is_demo', false))
            ->whereBetween('p.created_at', [$start, $end])
            ->get(['p.method', 'p.amount']);

        $posRefunds = DB::table('refunds as r')
            ->leftJoin('orders as o', 'o.id', '=', 'r.order_id')
            ->where(fn ($q) => $q->where('r.status', 'succeeded')->orWhereNull('r.status'))
            ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.is_demo', false))
            ->whereBetween('r.created_at', [$start, $end])
            ->get(['r.method', 'r.amount', 'r.revenue_adjustment']);

        $posCashIn = 0;
        $posBankIn = 0;
        foreach ($posPayments as $p) {
            if ($p->method === 'cash') {
                $posCashIn += (int) $p->amount;
            } else {
                $posBankIn += (int) $p->amount;
            }
        }

        $posCashRefund = 0;
        $posBankRefund = 0;
        foreach ($posRefunds as $r) {
            if ($r->method === 'cash') {
                $posCashRefund += (int) $r->amount;
            } else {
                $posBankRefund += (int) $r->amount;
            }
        }

        $posGrossIn = $posCashIn + $posBankIn;
        $posRefundTotal = $posCashRefund + $posBankRefund;
        $posSalesRevenue = $posGrossIn - $posRefundTotal;

        // 2. Chi phí nguyên liệu từ tiêu hao & hao hụt kho (D08.07), tách riêng với nhập kho (tài sản).
        $movements = $this->stockMovements($start, $end);

        $wasteClassifications = $this->wasteClassifications($start, $end);

        ['material' => $cogsMaterial, 'waste' => $wasteCost, 'received' => $inventoryReceivedValue] = $this->stockCosts($movements, $wasteClassifications);

        // 3. Phiếu thu / chi đã ghi sổ (status = posted) - KHÔNG tính draft / pending_approval / rejected.
        $postedVouchers = $this->vouchers->listAllFilteredVouchers([
            'status' => 'posted',
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'date_field' => 'occurred_at',
            'fund' => $fundFilter,
        ]);

        [
            'cash_in' => $voucherCashIn,
            'cash_out' => $voucherCashOut,
            'other_income' => $otherIncome,
            'capital_in' => $capitalIn,
            'capital_out' => $capitalOut,
            'inventory_purchase' => $inventoryPurchasePaid,
            'asset' => $assetPaid,
            'debt' => $debtPaid,
            'operating' => $operatingByNature,
            'out_buckets' => $cashOutByBucket,
            'in_buckets' => $cashInByBucket,
        ] = $this->voucherTotals($postedVouchers);

        // Áp dụng lọc quỹ cho POS nếu người dùng lọc theo cash hoặc bank
        $effectivePosCashIn = $fundFilter === 'bank' ? 0 : $posCashIn;
        $effectivePosBankIn = $fundFilter === 'cash' ? 0 : $posBankIn;
        $effectivePosCashRefund = $fundFilter === 'bank' ? 0 : $posCashRefund;
        $effectivePosBankRefund = $fundFilter === 'cash' ? 0 : $posBankRefund;

        $cashFundIn = $effectivePosCashIn + $voucherCashIn['cash'];
        $cashFundOut = $effectivePosCashRefund + $voucherCashOut['cash'];
        $bankFundIn = $effectivePosBankIn + $voucherCashIn['bank'];
        $bankFundOut = $effectivePosBankRefund + $voucherCashOut['bank'];

        $totalCashFlowIn = $cashFundIn + $bankFundIn;
        $totalCashFlowOut = $cashFundOut + $bankFundOut;
        $netCashFlow = $totalCashFlowIn - $totalCashFlowOut;

        $operatingExpensesTotal = array_sum($operatingByNature);
        $grossProfit = $posSalesRevenue - $cogsMaterial - $wasteCost;
        $operatingProfit = $grossProfit - $operatingExpensesTotal + $otherIncome;

        // Phiếu nháp / chờ duyệt (chỉ để theo dõi, KHÔNG cộng vào sổ quỹ hay P&L)
        $pendingVouchers = $this->vouchers->listAllFilteredVouchers([
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'date_field' => 'occurred_at',
            'fund' => $fundFilter,
        ])->whereIn('status', ['draft', 'pending_approval'])->values();

        // Đối chiếu bảng salary_payments (tham khảo)
        $salaryPaymentsTotal = (int) DB::table('salary_payments')
            ->whereBetween('paid_at', [$start, $end])
            ->sum('amount');

        $accounts = DB::table('finance_accounts')->where('active', true)->orderBy('kind')->orderBy('name')->get();

        $hasData = $posPayments->isNotEmpty()
            || $posRefunds->isNotEmpty()
            || $movements->isNotEmpty()
            || $postedVouchers->isNotEmpty();

        return [
            'filters' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'fund' => $fundFilter,
            ],
            'has_data' => $hasData,
            'cash_flow' => [
                'pos_in' => $effectivePosCashIn + $effectivePosBankIn,
                'pos_refund_out' => $effectivePosCashRefund + $effectivePosBankRefund,
                'other_income_in' => $cashInByBucket['other_income'],
                'capital_in' => $capitalIn,
                'operating_out' => $cashOutByBucket['operating'],
                'inventory_purchase_out' => $inventoryPurchasePaid,
                'asset_out' => $assetPaid,
                'debt_payment_out' => $debtPaid,
                'capital_out' => $capitalOut,
                'total_in' => $totalCashFlowIn,
                'total_out' => $totalCashFlowOut,
                'net' => $netCashFlow,
                'by_fund' => [
                    'cash' => [
                        'in' => $cashFundIn,
                        'out' => $cashFundOut,
                        'net' => $cashFundIn - $cashFundOut,
                    ],
                    'bank' => [
                        'in' => $bankFundIn,
                        'out' => $bankFundOut,
                        'net' => $bankFundIn - $bankFundOut,
                    ],
                ],
            ],
            'pnl' => [
                'sales_revenue' => $posSalesRevenue,
                'pos_gross_collected' => $posGrossIn,
                'pos_refunds' => $posRefundTotal,
                'cogs_material' => $cogsMaterial,
                'waste_cost' => $wasteCost,
                'material_cost_total' => $cogsMaterial + $wasteCost,
                'gross_profit' => $grossProfit,
                'operating_expenses' => $operatingByNature,
                'operating_expenses_total' => $operatingExpensesTotal,
                'other_income' => $otherIncome,
                'operating_profit' => $operatingProfit,
            ],
            'non_pnl' => [
                'capital_in' => $capitalIn,
                'capital_out' => $capitalOut,
                'net_capital' => $capitalIn - $capitalOut,
                'inventory_purchase_paid' => $inventoryPurchasePaid,
                'inventory_received_value' => $inventoryReceivedValue,
                'asset_paid' => $assetPaid,
                'debt_paid' => $debtPaid,
                'salary_payments_ref' => $salaryPaymentsTotal,
            ],
            'posted_vouchers' => $postedVouchers,
            'pending_vouchers' => $pendingVouchers,
            'accounts' => $accounts,
            'nature_labels' => $this->categories->natureLabels(),
        ];
    }

    /**
     * D08.23: Chuẩn bị dữ liệu xuất CSV UTF-8 BOM (chỉ gồm chứng từ đã ghi sổ `posted`, tách rõ Dòng tiền vs P&L).
     *
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, headers: list<string>, rows: list<list<string>>}
     */
    public function exportCsvData(array $filters, object $actor): array
    {
        $summary = $this->summarize($filters);
        $from = $summary['filters']['from_date'];
        $to = $summary['filters']['to_date'];

        $headers = [
            'Mã phiếu',
            'Ngày phát sinh',
            'Ngày ghi sổ',
            'Loại',
            'Quỹ',
            'Mã danh mục',
            'Tên danh mục',
            'Bản chất tài chính',
            'Số tiền (VND)',
            'Ảnh hưởng Dòng tiền',
            'Ảnh hưởng P&L',
            'Đối tượng / Nguồn',
            'Diễn giải',
            'Người tạo',
            'Người duyệt',
            'Chứng từ gốc (nếu đảo/bù)',
        ];

        $rows = [];
        foreach ($summary['posted_vouchers'] as $v) {
            $pnlImpact = match (true) {
                $this->categories->isCapitalNature($v->nature) => 'Không tính vào P&L (Vốn chủ sở hữu)',
                in_array($v->nature, ['inventory_purchase', 'asset', 'debt_payment'], true)
                    || ($v->nature === 'shipping_ops' && $v->shipping_scope === 'purchase') => 'Không tính vào P&L (Tài sản / Công nợ)',
                $v->nature === 'other_income' => 'Thu nhập khác (P&L)',
                default => 'Chi phí hoạt động (P&L)',
            };

            $cashFlowImpact = $v->direction === 'in' ? 'Tiền vào (+)' : 'Tiền ra (-)';

            $rows[] = [
                (string) $v->voucher_code,
                (string) $v->occurred_date,
                (string) ($v->paid_date ?? ''),
                (string) $v->direction_label,
                (string) $v->fund_label,
                (string) $v->category_code,
                (string) $v->category_name,
                (string) $v->nature_label,
                (string) ((int) $v->amount),
                $cashFlowImpact,
                $pnlImpact,
                (string) ($v->counterparty ?? ''),
                (string) $v->description,
                (string) ($v->creator_name ?? ''),
                (string) ($v->approved_by_name ?? ''),
                (string) ($v->reversal_of_code ?? ''),
            ];
        }

        // Dòng tổng hợp đối chiếu cuối file (chỉ từ số liệu đã chốt)
        $rows[] = [];
        $rows[] = ['TỔNG HỢP ĐỐI CHIẾU KỲ '.$from.' ĐẾN '.$to.' (CHỈ SỐ LIỆU ĐÃ GHI SỔ)'];
        $rows[] = ['Doanh thu bán hàng POS (ròng)', (string) $summary['pnl']['sales_revenue'], 'VND', 'Nguồn POS (payments - refunds), không cộng trùng phiếu thu'];
        $rows[] = ['Giá vốn tiêu hao nguyên liệu (COGS)', (string) $summary['pnl']['cogs_material'], 'VND', 'Nguồn tiêu hao kho (consume/reprepare)'];
        $rows[] = ['Hao hụt / Hủy sau pha', (string) $summary['pnl']['waste_cost'], 'VND', 'Nguồn hao hụt kho & waste_classifications'];
        $rows[] = ['Chi phí hoạt động (P&L)', (string) $summary['pnl']['operating_expenses_total'], 'VND', 'Không gồm nhập kho, tài sản, trả nợ, rút vốn'];
        $rows[] = ['Thu nhập khác (P&L)', (string) $summary['pnl']['other_income'], 'VND', 'Không gồm góp vốn'];
        $rows[] = ['Lợi nhuận hoạt động ước tính', (string) $summary['pnl']['operating_profit'], 'VND', 'Lợi nhuận gộp - Chi phí hoạt động + Thu nhập khác'];
        $rows[] = ['Tổng tiền vào (Dòng tiền)', (string) $summary['cash_flow']['total_in'], 'VND', 'Gồm POS + Thu khác + Góp vốn'];
        $rows[] = ['Tổng tiền ra (Dòng tiền)', (string) $summary['cash_flow']['total_out'], 'VND', 'Gồm Hoàn POS + Chi phí + Mua hàng/Tài sản + Rút vốn'];
        $rows[] = ['Dòng tiền ròng', (string) $summary['cash_flow']['net'], 'VND', 'Tiền vào - Tiền ra'];
        $rows[] = ['Góp vốn (Không vào doanh thu)', (string) $summary['non_pnl']['capital_in'], 'VND', 'Vốn chủ sở hữu'];
        $rows[] = ['Rút vốn (Không vào chi phí)', (string) $summary['non_pnl']['capital_out'], 'VND', 'Vốn chủ sở hữu'];
        $rows[] = ['Chi nhập hàng / Tài sản (Không vào chi phí P&L)', (string) ($summary['non_pnl']['inventory_purchase_paid'] + $summary['non_pnl']['asset_paid']), 'VND', 'Tăng tài sản kho / TSCĐ'];

        AuditService::record(
            action: 'd08.summary_exported',
            subjectType: 'finance_report',
            subjectId: 0,
            details: [
                'from_date' => $from,
                'to_date' => $to,
                'fund' => $summary['filters']['fund'],
                'posted_voucher_count' => $summary['posted_vouchers']->count(),
            ],
            branchId: RbacService::defaultBranchId(),
            actorId: (int) $actor->id,
        );

        return [
            'filename' => sprintf('bao-cao-thu-chi-%s-den-%s.csv', $from, $to),
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * Chống CSV Formula Injection (=, +, -, @, \t, \r).
     */
    public static function escapeCsvCell(string $cell): string
    {
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    public static function formatVnd(int $amount): string
    {
        return MoneyService::formatVnd($amount);
    }
}
