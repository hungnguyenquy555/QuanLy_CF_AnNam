<?php

namespace App\Domains\Management\Services\D10_Debt;

use App\Domains\Operations\Services\C05_Supplier\SupplierDebtService;
use App\Domains\Shared\MoneyService;
use App\Support\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cảnh báo đến hạn / quá hạn, tuổi nợ, đối chiếu và xuất báo cáo công nợ (D10.08, D10.09, D10.11, D10.12).
 * Công nợ NCC đọc từ C05/C06 (`stock_documents` đã post + `supplier_payments`), công nợ khác từ `business_debts`.
 */
final class DebtReportService
{
    public const AGING_BUCKETS = [
        'current' => 'Chưa đến hạn',
        '1_30' => 'Quá hạn 1–30 ngày',
        '31_60' => 'Quá hạn 31–60 ngày',
        '61_90' => 'Quá hạn 61–90 ngày',
        'over_90' => 'Quá hạn trên 90 ngày',
    ];

    public const PARTY_TYPES = [
        'receivable' => 'Khách hàng / đối tác phải thu',
        'payable' => 'Đối tác phải trả (ngoài NCC)',
        'supplier' => 'Nhà cung cấp',
    ];

    public function __construct(
        private readonly DebtService $debts,
        private readonly SupplierDebtService $suppliers,
    ) {}

    public static function agingBucket(int $overdueDays): string
    {
        return match (true) {
            $overdueDays <= 0 => 'current',
            $overdueDays <= 30 => '1_30',
            $overdueDays <= 60 => '31_60',
            $overdueDays <= 90 => '61_90',
            default => 'over_90',
        };
    }

    /**
     * Tất cả khoản còn dư nợ (công nợ khác + từng phiếu nhập NCC còn nợ), kèm tuổi nợ.
     *
     * @return list<array{source: string, debt_id: int|null, supplier_id: int|null, party: string, kind: string, kind_label: string, document: string, due_on: string|null, days_to_due: int|null, overdue_days: int, bucket: string, amount: int, remaining: int}>
     */
    public function openItems(?string $today = null): array
    {
        $items = [];
        foreach ($this->debts->list(['status' => 'open'], $today) as $debt) {
            if ($debt->remaining <= 0) {
                continue;
            }
            $items[] = [
                'source' => 'debt',
                'debt_id' => $debt->id,
                'supplier_id' => null,
                'party' => (string) $debt->party_name,
                'kind' => (string) $debt->kind,
                'kind_label' => $debt->kind_label,
                'document' => (string) ($debt->note ?? ''),
                'due_on' => $debt->due_on,
                'days_to_due' => $debt->days_to_due,
                'overdue_days' => $debt->overdue_days,
                'bucket' => self::agingBucket($debt->overdue_days),
                'amount' => $debt->amount,
                'remaining' => $debt->remaining,
            ];
        }

        $schedule = $this->suppliers->dueSchedule(null, $today);
        foreach ($schedule['schedules'] as $row) {
            if ((int) $row['remaining'] <= 0) {
                continue;
            }
            $overdue = (int) $row['days_diff'] < 0 ? -(int) $row['days_diff'] : 0;
            $items[] = [
                'source' => 'supplier',
                'debt_id' => null,
                'supplier_id' => (int) $row['supplier_id'],
                'party' => $row['supplier_code'].' · '.$row['supplier_name'],
                'kind' => 'payable',
                'kind_label' => 'Phải trả NCC',
                'document' => 'Phiếu nhập #'.$row['stock_document_id'].($row['purchase_order_id'] ? ' · PO #'.$row['purchase_order_id'] : ''),
                'due_on' => (string) $row['due_on'],
                'days_to_due' => (int) $row['days_diff'],
                'overdue_days' => $overdue,
                'bucket' => self::agingBucket($overdue),
                'amount' => (int) $row['total_cost'],
                'remaining' => (int) $row['remaining'],
            ];
        }

        return $items;
    }

    /**
     * D10.08 + D10.09: Khoản sắp đến hạn trong $warningDays ngày và khoản đã quá hạn (dư nợ + tuổi nợ).
     *
     * @param  list<array{source: string, debt_id: int|null, supplier_id: int|null, party: string, kind: string, kind_label: string, document: string, due_on: string|null, days_to_due: int|null, overdue_days: int, bucket: string, amount: int, remaining: int}>|null  $openItems
     * @return array{today: string, warning_days: int, due_soon: list<array<string, mixed>>, overdue: list<array<string, mixed>>, due_soon_total: int, overdue_total: int}
     */
    public function alerts(?int $warningDays = null, ?string $today = null, ?array $openItems = null): array
    {
        $warningDays = max(1, min(90, $warningDays ?? ShopSettings::int('debt_due_warning_days')));
        $dueSoon = [];
        $overdue = [];
        foreach ($openItems ?? $this->openItems($today) as $item) {
            if ($item['days_to_due'] === null) {
                continue;
            }
            if ($item['days_to_due'] < 0) {
                $overdue[] = $item;
            } elseif ($item['days_to_due'] <= $warningDays) {
                $dueSoon[] = $item;
            }
        }
        usort($overdue, fn (array $a, array $b): int => $b['overdue_days'] <=> $a['overdue_days']);
        usort($dueSoon, fn (array $a, array $b): int => $a['days_to_due'] <=> $b['days_to_due']);

        return [
            'today' => CarbonImmutable::parse($today ?? now()->toDateString())->toDateString(),
            'warning_days' => $warningDays,
            'due_soon' => $dueSoon,
            'overdue' => $overdue,
            'due_soon_total' => array_sum(array_column($dueSoon, 'remaining')),
            'overdue_total' => array_sum(array_column($overdue, 'remaining')),
        ];
    }

    /**
     * Tổng dư nợ phải thu / phải trả theo nhóm tuổi nợ.
     *
     * @param  list<array{source: string, debt_id: int|null, supplier_id: int|null, party: string, kind: string, kind_label: string, document: string, due_on: string|null, days_to_due: int|null, overdue_days: int, bucket: string, amount: int, remaining: int}>|null  $openItems
     * @return array{receivable: array<string, int>, payable: array<string, int>, receivable_total: int, payable_total: int}
     */
    public function agingSummary(?string $today = null, ?array $openItems = null): array
    {
        $receivable = array_fill_keys(array_keys(self::AGING_BUCKETS), 0);
        $payable = $receivable;
        foreach ($openItems ?? $this->openItems($today) as $item) {
            if ($item['kind'] === 'receivable') {
                $receivable[$item['bucket']] += $item['remaining'];
            } else {
                $payable[$item['bucket']] += $item['remaining'];
            }
        }

        return [
            'receivable' => $receivable,
            'payable' => $payable,
            'receivable_total' => array_sum($receivable),
            'payable_total' => array_sum($payable),
        ];
    }

    /**
     * Danh sách đối tác có thể đối chiếu theo loại.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function partyOptions(): array
    {
        $options = ['receivable' => [], 'payable' => [], 'supplier' => []];
        $parties = DB::table('business_debts')->whereIn('status', ['open', 'closed'])
            ->select('kind', 'party_name')->distinct()->orderBy('party_name')->get();
        foreach ($parties as $party) {
            if (isset($options[$party->kind])) {
                $options[$party->kind][] = ['value' => (string) $party->party_name, 'label' => (string) $party->party_name];
            }
        }
        foreach (DB::table('suppliers')->orderBy('name')->get(['id', 'code', 'name']) as $supplier) {
            $options['supplier'][] = ['value' => (string) $supplier->id, 'label' => $supplier->code.' · '.$supplier->name];
        }

        return $options;
    }

    /**
     * D10.11: Bảng đối chiếu công nợ theo đối tác và kỳ (số đầu kỳ, phát sinh tăng, thanh toán, số cuối kỳ).
     *
     * @return array{party_type: string, party: string, party_label: string, from: string, to: string, opening: int, increase: int, decrease: int, closing: int, lines: list<array{date: string, document: string, increase: int, decrease: int, balance: int}>}
     */
    public function reconcile(string $partyType, string $party, string $from, string $to): array
    {
        abort_unless(array_key_exists($partyType, self::PARTY_TYPES), 422, 'Loại đối tác đối chiếu không hợp lệ.');
        $fromStart = CarbonImmutable::parse($from)->startOfDay();
        $toEnd = CarbonImmutable::parse($to)->endOfDay();
        abort_if($toEnd->lt($fromStart), 422, 'Ngày kết thúc phải sau ngày bắt đầu.');

        $movements = $partyType === 'supplier'
            ? $this->supplierMovements((int) $party)
            : $this->debtMovements($partyType, $party);
        $label = $partyType === 'supplier'
            ? (string) (DB::table('suppliers')->where('id', (int) $party)->value('name') ?? abort(404, 'Không tìm thấy nhà cung cấp.'))
            : $party;

        usort($movements, fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        $opening = 0;
        $increase = 0;
        $decrease = 0;
        $lines = [];
        foreach ($movements as $movement) {
            $at = CarbonImmutable::parse($movement['at']);
            if ($at->lt($fromStart)) {
                $opening += $movement['increase'] - $movement['decrease'];

                continue;
            }
            if ($at->gt($toEnd)) {
                continue;
            }
            $increase += $movement['increase'];
            $decrease += $movement['decrease'];
            $lines[] = [
                'date' => $at->toDateString(),
                'document' => $movement['document'],
                'increase' => $movement['increase'],
                'decrease' => $movement['decrease'],
                'balance' => $opening + $increase - $decrease,
            ];
        }

        return [
            'party_type' => $partyType,
            'party' => $party,
            'party_label' => $label,
            'from' => $fromStart->toDateString(),
            'to' => $toEnd->toDateString(),
            'opening' => $opening,
            'increase' => $increase,
            'decrease' => $decrease,
            'closing' => $opening + $increase - $decrease,
            'lines' => $lines,
        ];
    }

    /**
     * D10.12: Dữ liệu xuất CSV — số dư & tuổi nợ, hoặc các khoản thanh toán.
     *
     * @return array{filename: string, headers: list<string>, rows: list<list<string>>}
     */
    public function exportData(string $type, ?string $today = null): array
    {
        $stamp = now()->format('Ymd_His');
        if ($type === 'payments') {
            $rows = [];
            $debtPayments = DB::table('debt_payments as p')
                ->join('business_debts as d', 'd.id', '=', 'p.business_debt_id')
                ->leftJoin('users as u', 'u.id', '=', 'p.paid_by')
                ->select('p.*', 'd.party_name', 'd.kind', 'u.name as actor_name')
                ->orderBy('p.id')
                ->get();
            foreach ($debtPayments as $p) {
                $isReversal = $p->method === DebtService::REVERSAL_METHOD;
                $rows[] = [
                    substr((string) $p->created_at, 0, 19),
                    DebtService::KINDS[$p->kind] ?? $p->kind,
                    (string) $p->party_name,
                    'Công nợ #'.$p->business_debt_id.' · TT #'.$p->id,
                    $isReversal ? 'Đảo thanh toán' : (DebtService::METHODS[$p->method] ?? $p->method),
                    (string) ($isReversal ? -(int) $p->amount : (int) $p->amount),
                    (string) ($p->actor_name ?? ''),
                    (string) ($p->note ?? ''),
                ];
            }
            foreach ($this->suppliers->paymentHistory(null, 10000) as $p) {
                $rows[] = [
                    substr((string) $p->created_at, 0, 19),
                    'Phải trả NCC',
                    $p->supplier_code.' · '.$p->supplier_name,
                    'Thanh toán NCC #'.$p->id,
                    ($p->direction === 'in' ? 'NCC hoàn tiền · ' : '').(DebtService::METHODS[$p->method] ?? $p->method),
                    (string) ($p->direction === 'in' ? -(int) $p->amount : (int) $p->amount),
                    (string) ($p->actor_name ?? ''),
                    (string) ($p->reference ?? ''),
                ];
            }
            usort($rows, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

            return [
                'filename' => 'cong-no-thanh-toan-'.$stamp.'.csv',
                'headers' => ['Thời điểm', 'Loại', 'Đối tác', 'Chứng từ', 'Hình thức', 'Số tiền (VND)', 'Người ghi', 'Ghi chú'],
                'rows' => $rows,
            ];
        }

        $rows = [];
        foreach ($this->openItems($today) as $item) {
            $rows[] = [
                $item['kind_label'],
                $item['party'],
                $item['document'],
                (string) $item['amount'],
                (string) $item['remaining'],
                (string) ($item['due_on'] ?? ''),
                (string) $item['overdue_days'],
                self::AGING_BUCKETS[$item['bucket']],
            ];
        }

        return [
            'filename' => 'cong-no-so-du-tuoi-no-'.$stamp.'.csv',
            'headers' => ['Loại', 'Đối tác', 'Chứng từ', 'Số phát sinh (VND)', 'Dư nợ (VND)', 'Hạn thanh toán', 'Số ngày quá hạn', 'Nhóm tuổi nợ'],
            'rows' => $rows,
        ];
    }

    /**
     * Chặn công thức trong ô CSV (giữ nguyên số nguyên âm).
     */
    public static function escapeCsvCell(string $cell): string
    {
        if (preg_match('/^-?\d+$/', $cell) === 1) {
            return $cell;
        }
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    public static function formatVnd(int $amount): string
    {
        return MoneyService::formatVnd($amount);
    }

    /**
     * @return list<array{at: string, document: string, increase: int, decrease: int}>
     */
    private function debtMovements(string $kind, string $partyName): array
    {
        $debts = DB::table('business_debts')->where('kind', $kind)->where('party_name', $partyName)
            ->whereIn('status', ['open', 'closed'])->orderBy('id')->get();
        $movements = [];
        foreach ($debts as $debt) {
            $movements[] = [
                'at' => (string) $debt->created_at,
                'document' => 'Công nợ #'.$debt->id.($debt->note ? ' · '.$debt->note : ''),
                'increase' => (int) $debt->amount,
                'decrease' => 0,
            ];
            $payments = DB::table('debt_payments')->where('business_debt_id', $debt->id)->orderBy('id')->get();
            $netRecorded = 0;
            foreach ($payments as $payment) {
                $isReversal = $payment->method === DebtService::REVERSAL_METHOD;
                $netRecorded += $isReversal ? -(int) $payment->amount : (int) $payment->amount;
                $movements[] = [
                    'at' => (string) $payment->created_at,
                    'document' => ($isReversal ? 'Đảo thanh toán' : 'Thanh toán').' #'.$payment->id.' (công nợ #'.$debt->id.')',
                    'increase' => $isReversal ? (int) $payment->amount : 0,
                    'decrease' => $isReversal ? 0 : (int) $payment->amount,
                ];
            }
            $openingPaid = (int) $debt->paid_amount - $netRecorded;
            if ($openingPaid > 0) {
                $movements[] = [
                    'at' => (string) $debt->created_at,
                    'document' => 'Đã thanh toán khi ghi nhận (công nợ #'.$debt->id.')',
                    'increase' => 0,
                    'decrease' => $openingPaid,
                ];
            }
        }

        return $movements;
    }

    /**
     * @return list<array{at: string, document: string, increase: int, decrease: int}>
     */
    private function supplierMovements(int $supplierId): array
    {
        $movements = [];
        $documents = DB::table('stock_documents as d')
            ->join('stock_document_lines as l', 'l.stock_document_id', '=', 'd.id')
            ->where('d.supplier_id', $supplierId)
            ->where('d.status', 'posted')
            ->whereIn('d.kind', ['receipt', 'return'])
            ->groupBy('d.id', 'd.kind', 'd.posted_at', 'd.created_at', 'd.purchase_order_id')
            ->select('d.id', 'd.kind', 'd.posted_at', 'd.created_at', 'd.purchase_order_id', DB::raw('COALESCE(SUM(l.total_cost), 0) as total'))
            ->get();
        foreach ($documents as $doc) {
            $isReceipt = $doc->kind === 'receipt';
            $movements[] = [
                'at' => (string) ($doc->posted_at ?: $doc->created_at),
                'document' => ($isReceipt ? 'Phiếu nhập #' : 'Phiếu trả NCC #').$doc->id.($doc->purchase_order_id ? ' · PO #'.$doc->purchase_order_id : ''),
                'increase' => $isReceipt ? (int) $doc->total : 0,
                'decrease' => $isReceipt ? 0 : (int) $doc->total,
            ];
        }
        foreach ($this->suppliers->paymentHistory($supplierId, 10000) as $payment) {
            $isOut = $payment->direction === 'out';
            $movements[] = [
                'at' => (string) $payment->created_at,
                'document' => ($isOut ? 'Thanh toán NCC #' : 'NCC hoàn tiền #').$payment->id.($payment->reference ? ' · '.$payment->reference : ''),
                'increase' => $isOut ? 0 : (int) $payment->amount,
                'decrease' => $isOut ? (int) $payment->amount : 0,
            ];
        }

        return $movements;
    }
}
