<?php

namespace App\Domains\Operations\Services\C05_Supplier;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use App\Support\CashDrawer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Supplier payables/receivables ledger, idempotent payments, and payment due tracking (C05.09, C05.13, BR-02, BR-06).
 * All monetary amounts are strictly integer VND (BIGINT).
 */
final class SupplierDebtService
{
    /**
     * Compute supplier balance from posted stock_documents (receipt - return) minus net supplier_payments (out - in).
     * Positive balance = cafe owes supplier; negative balance = supplier owes cafe a refund.
     *
     * @return array{
     *   supplier_id: int,
     *   receipt_total: int,
     *   return_total: int,
     *   net_purchased: int,
     *   paid_out: int,
     *   refunded_in: int,
     *   net_paid: int,
     *   balance: int,
     *   balance_formatted: string
     * }
     */
    public function balance(int $supplierId): array
    {
        $docTotals = DB::table('stock_document_lines as l')
            ->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->where('d.supplier_id', $supplierId)
            ->where('d.status', 'posted')
            ->whereIn('d.kind', ['receipt', 'return'])
            ->selectRaw("COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN l.total_cost ELSE 0 END), 0) as receipt_total")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.kind = 'return' THEN l.total_cost ELSE 0 END), 0) as return_total")
            ->first();

        $payTotals = DB::table('supplier_payments')
            ->where('supplier_id', $supplierId)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END), 0) as paid_out")
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END), 0) as refunded_in")
            ->first();

        return $this->formatBalance(
            $supplierId,
            (int) ($docTotals->receipt_total ?? 0),
            (int) ($docTotals->return_total ?? 0),
            (int) ($payTotals->paid_out ?? 0),
            (int) ($payTotals->refunded_in ?? 0),
        );
    }

    /**
     * @return array{
     *   supplier_id: int,
     *   receipt_total: int,
     *   return_total: int,
     *   net_purchased: int,
     *   paid_out: int,
     *   refunded_in: int,
     *   net_paid: int,
     *   balance: int,
     *   balance_formatted: string
     * }
     */
    private function formatBalance(int $supplierId, int $receiptTotal, int $returnTotal, int $paidOut, int $refundedIn): array
    {
        $netPurchased = $receiptTotal - $returnTotal;
        $netPaid = $paidOut - $refundedIn;
        $balance = $netPurchased - $netPaid;

        return [
            'supplier_id' => $supplierId,
            'receipt_total' => $receiptTotal,
            'return_total' => $returnTotal,
            'net_purchased' => $netPurchased,
            'paid_out' => $paidOut,
            'refunded_in' => $refundedIn,
            'net_paid' => $netPaid,
            'balance' => $balance,
            'balance_formatted' => MoneyService::formatVnd($balance),
        ];
    }

    /**
     * Record a payment to supplier (direction = out) or refund from supplier (direction = in) with full idempotency (C05.09).
     *
     * @param  array{supplier_id: int, amount: int, method: string, direction: string, reference: string, request_key: string, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function recordPayment(array $data): array
    {
        $supplierId = (int) $data['supplier_id'];
        $amount = (int) $data['amount'];
        $method = (string) $data['method'];
        $direction = (string) $data['direction'];
        $reference = trim((string) $data['reference']);
        $requestKey = trim((string) $data['request_key']);
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;
        $actorId = Auth::guard('web')->id();

        abort_if($amount <= 0, 422, 'Số tiền thanh toán phải lớn hơn 0.');
        abort_unless(in_array($method, ['cash', 'transfer'], true), 422, 'Phương thức thanh toán không hợp lệ.');
        abort_unless(in_array($direction, ['out', 'in'], true), 422, 'Loại giao dịch thanh toán không hợp lệ.');

        $payload = [
            'supplier_id' => $supplierId,
            'amount' => $amount,
            'method' => $method,
            'direction' => $direction,
            'reference' => $reference,
            'note' => $note,
        ];

        return IdempotencyService::run(
            'c05.supplier_payment',
            $requestKey,
            $payload,
            function () use ($supplierId, $amount, $method, $direction, $reference, $requestKey, $note, $actorId): array {
                $supplier = DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
                abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

                // Guard against replay if the same request_key was already inserted by legacy SupplierController.
                $existing = DB::table('supplier_payments')->where('request_key', $requestKey)->first();
                if ($existing) {
                    abort_unless(
                        (int) $existing->supplier_id === $supplierId
                        && (int) $existing->amount === $amount
                        && (string) $existing->direction === $direction
                        && (string) $existing->method === $method,
                        409,
                        'Khóa chống trùng lặp thanh toán đã dùng cho dữ liệu khác.'
                    );

                    $current = $this->balance($supplierId);

                    return [
                        'payment_id' => (int) $existing->id,
                        'supplier_id' => $supplierId,
                        'amount' => $amount,
                        'direction' => $direction,
                        'method' => $method,
                        'reference' => (string) $existing->reference,
                        'new_balance' => $current['balance'],
                        'resource_type' => 'supplier_payment',
                        'resource_id' => (int) $existing->id,
                        'status_code' => 201,
                    ];
                }

                $beforeBalance = $this->balance($supplierId)['balance'];
                if ($direction === 'out') {
                    abort_if(
                        $amount > max(0, $beforeBalance),
                        409,
                        'Số tiền thanh toán vượt dư nợ hiện tại với nhà cung cấp.'
                    );
                } else {
                    abort_if(
                        $amount > max(0, -$beforeBalance),
                        409,
                        'Số tiền nhận hoàn vượt số dư nhà cung cấp cần hoàn lại.'
                    );
                }

                $shift = $method === 'cash' ? CashDrawer::requireOpen() : null;
                if ($shift && $direction === 'out') {
                    abort_if(
                        CashDrawer::summary($shift)['expected'] < $amount,
                        409,
                        'Két tiền mặt hiện tại không đủ để chi thanh toán nhà cung cấp.'
                    );
                }

                $paymentId = (int) DB::table('supplier_payments')->insertGetId([
                    'supplier_id' => $supplierId,
                    'amount' => $amount,
                    'method' => $method,
                    'direction' => $direction,
                    'reference' => $reference,
                    'request_key' => $requestKey,
                    'user_id' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($shift) {
                    DB::table('cash_movements')->insert([
                        'cash_shift_id' => $shift->id,
                        'user_id' => $actorId,
                        'type' => $direction,
                        'amount' => $amount,
                        'reason' => 'NCC '.$supplier->code.' · thanh toán #'.$paymentId.($note ? ' · '.$note : ''),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $afterBalance = $this->balance($supplierId)['balance'];

                AuditService::record(
                    action: 'supplier.payment_recorded',
                    subjectType: 'supplier',
                    subjectId: $supplierId,
                    details: [
                        'payment_id' => $paymentId,
                        'direction' => $direction,
                        'method' => $method,
                        'amount' => $amount,
                        'reference' => $reference,
                        'note' => $note,
                    ],
                    before: ['balance' => $beforeBalance],
                    after: ['balance' => $afterBalance],
                    reason: $note ?? $reference,
                    actorId: $actorId,
                );

                return [
                    'payment_id' => $paymentId,
                    'supplier_id' => $supplierId,
                    'amount' => $amount,
                    'direction' => $direction,
                    'method' => $method,
                    'reference' => $reference,
                    'new_balance' => $afterBalance,
                    'resource_type' => 'supplier_payment',
                    'resource_id' => $paymentId,
                    'status_code' => 201,
                ];
            },
            actorId: $actorId,
        );
    }

    /**
     * Payment history for a supplier or all suppliers.
     *
     * @return list<object>
     */
    public function paymentHistory(?int $supplierId = null, int $limit = 100): array
    {
        return DB::table('supplier_payments as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->when($supplierId !== null, fn ($q) => $q->where('p.supplier_id', $supplierId))
            ->select('p.*', 's.code as supplier_code', 's.name as supplier_name', 'u.name as actor_name')
            ->orderByDesc('p.id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * Save payment terms & credit limits for a supplier (C05.13).
     *
     * @param  array{term_days: int, credit_limit?: int|null, due_warning_days?: int|null, description?: string|null}  $terms
     * @return array{term_days: int, credit_limit: int|null, due_warning_days: int, description: string|null}
     */
    public function updatePaymentTerms(int $supplierId, array $terms): array
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $profile = SupplierSettingsStore::getProfile($supplierId);
        $before = $profile['payment_terms'];

        $updated = [
            'term_days' => max(0, (int) $terms['term_days']),
            'credit_limit' => isset($terms['credit_limit']) && $terms['credit_limit'] !== null && $terms['credit_limit'] !== ''
                ? max(0, (int) $terms['credit_limit'])
                : null,
            'due_warning_days' => max(1, min(90, (int) ($terms['due_warning_days'] ?? 3))),
            'description' => isset($terms['description']) && trim((string) $terms['description']) !== ''
                ? trim((string) $terms['description'])
                : null,
        ];

        $profile['payment_terms'] = $updated;
        SupplierSettingsStore::saveProfile($supplierId, $profile);

        AuditService::record(
            action: 'supplier.payment_terms_updated',
            subjectType: 'supplier',
            subjectId: $supplierId,
            before: $before,
            after: $updated,
        );

        return $updated;
    }

    /**
     * Compute payable aging & due-date schedule per supplier or across all suppliers (C05.09, C05.13).
     *
     * @return array{
     *   today: string,
     *   total_payable: int,
     *   total_receivable: int,
     *   overdue_amount: int,
     *   due_soon_amount: int,
     *   overdue_count: int,
     *   due_soon_count: int,
     *   suppliers: list<array<string, mixed>>,
     *   schedules: list<array<string, mixed>>
     * }
     */
    public function dueSchedule(?int $supplierId = null, ?string $today = null): array
    {
        $todayDate = $today ? Carbon::parse($today)->startOfDay() : now()->startOfDay();
        $todayStr = $todayDate->toDateString();

        $supplierRows = DB::table('suppliers')
            ->when($supplierId !== null, fn ($q) => $q->where('id', $supplierId))
            ->orderBy('name')
            ->get();

        if ($supplierRows->isEmpty()) {
            return [
                'today' => $todayStr,
                'total_payable' => 0,
                'total_receivable' => 0,
                'overdue_amount' => 0,
                'due_soon_amount' => 0,
                'overdue_count' => 0,
                'due_soon_count' => 0,
                'suppliers' => [],
                'schedules' => [],
            ];
        }

        $supplierIds = $supplierRows->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        $docTotalsBySupplier = DB::table('stock_document_lines as l')
            ->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->whereIntegerInRaw('d.supplier_id', $supplierIds)
            ->where('d.status', 'posted')
            ->whereIn('d.kind', ['receipt', 'return'])
            ->groupBy('d.supplier_id')
            ->select('d.supplier_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN l.total_cost ELSE 0 END), 0) as receipt_total")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.kind = 'return' THEN l.total_cost ELSE 0 END), 0) as return_total")
            ->get()
            ->keyBy('supplier_id');

        $payTotalsBySupplier = DB::table('supplier_payments')
            ->whereIntegerInRaw('supplier_id', $supplierIds)
            ->groupBy('supplier_id')
            ->select('supplier_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END), 0) as paid_out")
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END), 0) as refunded_in")
            ->get()
            ->keyBy('supplier_id');

        $profiles = SupplierSettingsStore::allProfiles();
        $defaultProfile = SupplierSettingsStore::normalizeProfile([]);

        $receiptsBySupplier = DB::table('stock_documents as d')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'd.purchase_order_id')
            ->join('stock_document_lines as l', 'l.stock_document_id', '=', 'd.id')
            ->whereIntegerInRaw('d.supplier_id', $supplierIds)
            ->where('d.status', 'posted')
            ->where('d.kind', 'receipt')
            ->groupBy('d.id', 'd.supplier_id', 'd.purchase_order_id', 'd.posted_at', 'd.created_at', 'd.reason', 'po.due_on')
            ->select(
                'd.id',
                'd.supplier_id',
                'd.purchase_order_id',
                'd.posted_at',
                'd.created_at',
                'd.reason',
                'po.due_on as po_due_on',
                DB::raw('COALESCE(SUM(l.total_cost), 0) as total_cost')
            )
            ->orderBy('d.posted_at')
            ->orderBy('d.id')
            ->get()
            ->groupBy('supplier_id');

        $totalPayable = 0;
        $totalReceivable = 0;
        $overdueAmount = 0;
        $dueSoonAmount = 0;
        $overdueCount = 0;
        $dueSoonCount = 0;
        $supplierSummaries = [];
        $allSchedules = [];

        foreach ($supplierRows as $supplier) {
            $sid = (int) $supplier->id;
            $docTotals = $docTotalsBySupplier->get($sid);
            $payTotals = $payTotalsBySupplier->get($sid);
            $bal = $this->formatBalance(
                $sid,
                (int) ($docTotals->receipt_total ?? 0),
                (int) ($docTotals->return_total ?? 0),
                (int) ($payTotals->paid_out ?? 0),
                (int) ($payTotals->refunded_in ?? 0),
            );
            $profile = $profiles[$sid] ?? $defaultProfile;
            $terms = $profile['payment_terms'];
            $warningDays = $terms['due_warning_days'];
            $termDays = $terms['term_days'];

            if ($bal['balance'] > 0) {
                $totalPayable += $bal['balance'];
            } elseif ($bal['balance'] < 0) {
                $totalReceivable += abs($bal['balance']);
            }

            // FIFO allocation of returns + net payments across posted receipts.
            $receipts = $receiptsBySupplier->get($sid, collect());

            $creditsToApply = max(0, $bal['return_total'] + $bal['net_paid']);
            $supplierOverdue = 0;
            $supplierDueSoon = 0;
            $nearestDueOn = null;
            $supplierAlertStatus = $bal['balance'] > 0 ? 'upcoming' : 'settled';

            foreach ($receipts as $receipt) {
                $docCost = (int) $receipt->total_cost;
                $settled = min($docCost, $creditsToApply);
                $creditsToApply -= $settled;
                $remaining = $docCost - $settled;

                $baseDateStr = $receipt->posted_at ?: $receipt->created_at;
                $baseDate = Carbon::parse((string) $baseDateStr)->startOfDay();
                $dueOnDate = $receipt->po_due_on
                    ? Carbon::parse((string) $receipt->po_due_on)->startOfDay()
                    : $baseDate->copy()->addDays($termDays);
                $dueOnStr = $dueOnDate->toDateString();

                $daysDiff = (int) $todayDate->diffInDays($dueOnDate, false);
                $status = 'settled';
                if ($remaining > 0) {
                    if ($daysDiff < 0) {
                        $status = 'overdue';
                        $supplierOverdue += $remaining;
                        $overdueAmount += $remaining;
                        $overdueCount++;
                    } elseif ($daysDiff <= $warningDays) {
                        $status = 'due_soon';
                        $supplierDueSoon += $remaining;
                        $dueSoonAmount += $remaining;
                        $dueSoonCount++;
                    } else {
                        $status = 'upcoming';
                    }

                    if ($nearestDueOn === null || $dueOnStr < $nearestDueOn) {
                        $nearestDueOn = $dueOnStr;
                    }
                }

                $allSchedules[] = [
                    'supplier_id' => $sid,
                    'supplier_code' => $supplier->code,
                    'supplier_name' => $supplier->name,
                    'stock_document_id' => (int) $receipt->id,
                    'purchase_order_id' => $receipt->purchase_order_id ? (int) $receipt->purchase_order_id : null,
                    'posted_at' => (string) $baseDateStr,
                    'due_on' => $dueOnStr,
                    'total_cost' => $docCost,
                    'remaining' => $remaining,
                    'days_diff' => $daysDiff,
                    'status' => $status,
                    'reason' => (string) ($receipt->reason ?? ''),
                ];
            }

            if ($supplierOverdue > 0) {
                $supplierAlertStatus = 'overdue';
            } elseif ($supplierDueSoon > 0) {
                $supplierAlertStatus = 'due_soon';
            }

            $creditLimit = $terms['credit_limit'];
            $overCreditLimit = $creditLimit !== null && $bal['balance'] > $creditLimit;

            $supplierSummaries[] = [
                'supplier' => $supplier,
                'balance' => $bal,
                'payment_terms' => $terms,
                'overdue_amount' => $supplierOverdue,
                'due_soon_amount' => $supplierDueSoon,
                'nearest_due_on' => $nearestDueOn,
                'alert_status' => $supplierAlertStatus,
                'over_credit_limit' => $overCreditLimit,
            ];
        }

        return [
            'today' => $todayStr,
            'total_payable' => $totalPayable,
            'total_receivable' => $totalReceivable,
            'overdue_amount' => $overdueAmount,
            'due_soon_amount' => $dueSoonAmount,
            'overdue_count' => $overdueCount,
            'due_soon_count' => $dueSoonCount,
            'suppliers' => $supplierSummaries,
            'schedules' => $allSchedules,
        ];
    }
}
