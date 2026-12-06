<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use App\Support\CashDrawer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C06.11 (Thanh toán tiền nhập hàng), C06.12 (Ghi nhận công nợ từ phiếu nhận đã post),
 * C06.14 (Ghi nhận khoản hoàn tiền từ NCC).
 *
 * BẤT BIẾN (BR-04):
 * - Công nợ chỉ hình thành từ phiếu nhận/trả đã post (không từ đơn mua nháp/chưa nhận).
 * - Không thanh toán vượt dư nợ và không nhận hoàn vượt khoản NCC phải hoàn.
 * - Tiền mặt đi qua CashDrawer (cash_movements); chuyển khoản đi qua PaymentService::postFinanceVoucher (category supplier_debt, source_key duy nhất) — không ghi chi phí lần hai!
 */
final class SupplierDebtPaymentService
{
    /**
     * Exact net supplier debt balance (VND integer).
     * > 0: quán còn nợ NCC (payable).
     * < 0: NCC cần hoàn lại tiền cho quán (refundable).
     */
    public static function balance(int $supplierId): int
    {
        $docNet = (int) DB::table('stock_document_lines as dl')
            ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
            ->where('d.supplier_id', $supplierId)
            ->where('d.status', 'posted')
            ->selectRaw("COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN dl.total_cost WHEN d.kind = 'return' THEN -dl.total_cost ELSE 0 END), 0) as total")
            ->value('total');

        $payNet = (int) DB::table('supplier_payments')
            ->where('supplier_id', $supplierId)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE -amount END), 0) as total")
            ->value('total');

        return $docNet - $payNet;
    }

    /**
     * Detailed debt breakdown for a single supplier.
     *
     * @return array{receipts_total: int, returns_total: int, net_purchased: int, paid_out: int, refund_in: int, balance: int, payable: int, refundable: int}
     */
    public static function summaryForSupplier(int $supplierId): array
    {
        $docs = DB::table('stock_document_lines as dl')
            ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
            ->where('d.supplier_id', $supplierId)
            ->where('d.status', 'posted')
            ->selectRaw("
                COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN dl.total_cost ELSE 0 END), 0) as receipts_total,
                COALESCE(SUM(CASE WHEN d.kind = 'return' THEN dl.total_cost ELSE 0 END), 0) as returns_total
            ")
            ->first();

        $pays = DB::table('supplier_payments')
            ->where('supplier_id', $supplierId)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END), 0) as paid_out,
                COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END), 0) as refund_in
            ")
            ->first();

        $receiptsTotal = (int) ($docs->receipts_total ?? 0);
        $returnsTotal = (int) ($docs->returns_total ?? 0);
        $netPurchased = $receiptsTotal - $returnsTotal;
        $paidOut = (int) ($pays->paid_out ?? 0);
        $refundIn = (int) ($pays->refund_in ?? 0);
        $balance = $netPurchased - ($paidOut - $refundIn);

        return [
            'receipts_total' => $receiptsTotal,
            'returns_total' => $returnsTotal,
            'net_purchased' => $netPurchased,
            'paid_out' => $paidOut,
            'refund_in' => $refundIn,
            'balance' => $balance,
            'payable' => max(0, $balance),
            'refundable' => max(0, -$balance),
        ];
    }

    /**
     * Overview of all supplier debts and recent payments (finance-only).
     *
     * @return array{suppliers: Collection<int, object>, payments: Collection<int, object>, totals: array{payable: int, refundable: int, receipts: int, returns: int, paid_out: int, refund_in: int}}
     */
    public function overview(?int $supplierId = null): array
    {
        $suppliers = DB::table('suppliers')
            ->when($supplierId !== null, fn ($q) => $q->where('id', $supplierId))
            ->orderBy('name')
            ->get();

        $totalPayable = 0;
        $totalRefundable = 0;
        $totalReceipts = 0;
        $totalReturns = 0;
        $totalPaidOut = 0;
        $totalRefundIn = 0;

        $hydrated = $suppliers->map(function (object $supplier) use (
            &$totalPayable,
            &$totalRefundable,
            &$totalReceipts,
            &$totalReturns,
            &$totalPaidOut,
            &$totalRefundIn
        ): object {
            $sum = self::summaryForSupplier((int) $supplier->id);
            $supplier->receipts_total = $sum['receipts_total'];
            $supplier->returns_total = $sum['returns_total'];
            $supplier->paid_out = $sum['paid_out'];
            $supplier->refund_in = $sum['refund_in'];
            $supplier->balance = $sum['balance'];
            $supplier->payable = $sum['payable'];
            $supplier->refundable = $sum['refundable'];

            $totalPayable += $sum['payable'];
            $totalRefundable += $sum['refundable'];
            $totalReceipts += $sum['receipts_total'];
            $totalReturns += $sum['returns_total'];
            $totalPaidOut += $sum['paid_out'];
            $totalRefundIn += $sum['refund_in'];

            return $supplier;
        });

        $payments = DB::table('supplier_payments as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->when($supplierId !== null, fn ($q) => $q->where('p.supplier_id', $supplierId))
            ->select('p.*', 's.name as supplier_name', 's.code as supplier_code', 'u.name as user_name')
            ->orderByDesc('p.id')
            ->limit(100)
            ->get();

        return [
            'suppliers' => $hydrated,
            'payments' => $payments,
            'totals' => [
                'payable' => $totalPayable,
                'refundable' => $totalRefundable,
                'receipts' => $totalReceipts,
                'returns' => $totalReturns,
                'paid_out' => $totalPaidOut,
                'refund_in' => $totalRefundIn,
            ],
        ];
    }

    /**
     * C06.11 (direction='out') & C06.14 (direction='in'): Record supplier payment or refund with idempotency.
     *
     * @param  array<string, mixed>  $data
     * @return array{payment_id: int, supplier_id: int, direction: string, method: string, amount: int, balance_after: int, finance_voucher_id: int|null, _replayed: bool, message: string}
     */
    public function recordPayment(array $data, int $actorId, string $requestKey): array
    {
        $supplierId = (int) $data['supplier_id'];
        $amount = (int) $data['amount'];
        $method = (string) $data['method'];
        $direction = (string) $data['direction'];
        $reference = trim((string) $data['reference']);

        abort_unless(in_array($method, ['cash', 'transfer'], true), 422, 'Phương thức thanh toán phải là tiền mặt hoặc chuyển khoản.');
        abort_unless(in_array($direction, ['out', 'in'], true), 422, 'Loại giao dịch không hợp lệ.');
        abort_if($amount <= 0, 422, 'Số tiền phải lớn hơn 0.');

        $payload = [
            'supplier_id' => $supplierId,
            'amount' => $amount,
            'method' => $method,
            'direction' => $direction,
            'reference' => $reference,
        ];

        $result = IdempotencyService::run(
            'c06.supplier_payment',
            $requestKey,
            $payload,
            function () use ($supplierId, $amount, $method, $direction, $reference, $actorId, $requestKey): array {
                $supplier = DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
                abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

                $existing = DB::table('supplier_payments')->where('request_key', $requestKey)->first();
                if ($existing !== null) {
                    abort_unless(
                        (int) $existing->supplier_id === $supplierId
                        && (int) $existing->amount === $amount
                        && (string) $existing->direction === $direction,
                        409,
                        'Khóa thanh toán trùng nhưng dữ liệu không khớp.'
                    );

                    return [
                        'resource_type' => 'supplier_payment',
                        'resource_id' => (int) $existing->id,
                        'payment_id' => (int) $existing->id,
                        'supplier_id' => $supplierId,
                        'direction' => $direction,
                        'method' => (string) $existing->method,
                        'amount' => (int) $existing->amount,
                        'balance_after' => self::balance($supplierId),
                        'finance_voucher_id' => null,
                        'status_code' => 200,
                        'message' => 'Giao dịch thanh toán NCC đã được ghi nhận trước đó.',
                    ];
                }

                $balance = self::balance($supplierId);
                if ($direction === 'out') {
                    abort_if(
                        $amount > max(0, $balance),
                        409,
                        'Số tiền thanh toán vượt quá dư nợ hiện tại của nhà cung cấp.'
                    );
                } else {
                    abort_if(
                        $amount > max(0, -$balance),
                        409,
                        'Số tiền hoàn vượt quá số tiền nhà cung cấp cần hoàn lại.'
                    );
                }

                $shift = null;
                if ($method === 'cash') {
                    $shift = CashDrawer::requireOpen();
                    if ($direction === 'out') {
                        abort_if(
                            CashDrawer::summary($shift)['expected'] < $amount,
                            409,
                            'Két tiền mặt hiện tại không đủ tiền để thanh toán.'
                        );
                    }
                }

                $now = now();
                $paymentId = (int) DB::table('supplier_payments')->insertGetId([
                    'supplier_id' => $supplierId,
                    'amount' => $amount,
                    'method' => $method,
                    'direction' => $direction,
                    'reference' => mb_substr($reference, 0, 100),
                    'request_key' => $requestKey,
                    'user_id' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $financeVoucherId = null;
                $label = 'NCC '.$supplier->code.' · '.($direction === 'out' ? 'Thanh toán công nợ' : 'Nhận hoàn tiền').' #'.$paymentId;

                if ($shift !== null) {
                    DB::table('cash_movements')->insert([
                        'cash_shift_id' => $shift->id,
                        'user_id' => $actorId,
                        'type' => $direction,
                        'amount' => $amount,
                        'reason' => mb_substr($label, 0, 200),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $financeVoucherId = PaymentService::postFinanceVoucher(
                        $direction,
                        'supplier_debt',
                        $amount,
                        'bank',
                        $label.' ('.$reference.')',
                        'c06:supplier_payment:'.$paymentId,
                        $actorId
                    );
                }

                $balanceAfter = self::balance($supplierId);
                AuditService::record(
                    $direction === 'out' ? 'purchase.payment_recorded' : 'purchase.refund_recorded',
                    'supplier_payment',
                    $paymentId,
                    [
                        'supplier_id' => $supplierId,
                        'direction' => $direction,
                        'method' => $method,
                        'amount' => $amount,
                        'reference' => $reference,
                        'finance_voucher_id' => $financeVoucherId,
                        'balance_before' => $balance,
                        'balance_after' => $balanceAfter,
                    ],
                    branchId: RbacService::defaultBranchId(),
                    actorId: $actorId
                );

                return [
                    'resource_type' => 'supplier_payment',
                    'resource_id' => $paymentId,
                    'payment_id' => $paymentId,
                    'supplier_id' => $supplierId,
                    'direction' => $direction,
                    'method' => $method,
                    'amount' => $amount,
                    'balance_after' => $balanceAfter,
                    'finance_voucher_id' => $financeVoucherId,
                    'status_code' => 201,
                    'message' => $direction === 'out'
                        ? 'Đã ghi nhận thanh toán công nợ nhà cung cấp #'.$paymentId.'.'
                        : 'Đã ghi nhận khoản hoàn tiền từ nhà cung cấp #'.$paymentId.'.',
                ];
            },
            actorId: $actorId
        );

        return [
            'payment_id' => (int) $result['payment_id'],
            'supplier_id' => (int) $result['supplier_id'],
            'direction' => (string) $result['direction'],
            'method' => (string) $result['method'],
            'amount' => (int) $result['amount'],
            'balance_after' => (int) $result['balance_after'],
            'finance_voucher_id' => isset($result['finance_voucher_id']) ? (int) $result['finance_voucher_id'] : null,
            '_replayed' => (bool) ($result['_replayed'] ?? false),
            'message' => (bool) ($result['_replayed'] ?? false)
                ? 'Giao dịch thanh toán NCC #'.$result['payment_id'].' đã được ghi nhận trước đó.'
                : (string) $result['message'],
        ];
    }
}
