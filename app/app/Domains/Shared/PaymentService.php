<?php

namespace App\Domains\Shared;

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Support\CashDrawer;
use App\Support\Finance;
use App\Support\Loyalty;
use App\Support\OrderLedger;
use App\Support\Voucher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Shared Payment, Refund, Cash Shift and Cashbook posting service (BR-02, BR-04, B04, B06, D08, D09).
 */
final class PaymentService
{
    public const ALLOWED_METHODS = ['cash', 'transfer', 'card', 'ewallet'];

    /**
     * Record a payment atomically with idempotency, shift check, change calculation and auto-completion.
     *
     * @param  array{method: string, amount: int, request_key: string, tendered?: int|null, reference?: string|null, voucher_code?: string|null}  $data
     * @return array{payment_id: int, completed: bool, change: int|null, outstanding: int}
     */
    public static function recordPayment(int $orderId, array $data, ?int $actorId = null): array
    {
        $actorId ??= Auth::guard('web')->id();
        $method = (string) $data['method'];
        abort_unless(in_array($method, self::ALLOWED_METHODS, true), 422, 'Phương thức thanh toán không hợp lệ.');

        return DB::transaction(function () use ($orderId, $data, $method, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

            $existing = DB::table('payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless(
                    (int) $existing->order_id === $orderId
                    && (int) $existing->amount === (int) $data['amount']
                    && (string) $existing->method === $method,
                    409,
                    'Khóa thanh toán trùng nhưng dữ liệu không khớp.'
                );
                if ($existing->status === 'succeeded') {
                    $sum = OrderLedger::summary($order);

                    return [
                        'payment_id' => (int) $existing->id,
                        'completed' => $order->status === 'completed',
                        'change' => $existing->change_given !== null ? (int) $existing->change_given : null,
                        'outstanding' => $sum['outstanding'],
                    ];
                }
                abort_unless($existing->status === 'pending', 409, 'Giao dịch đã kết thúc, hãy tạo yêu cầu mới.');
            }

            abort_unless($order->status === 'open', 409, 'Đơn hàng đã đóng, không thể thu thêm.');
            abort_if(
                DB::table('order_batches')->where('order_id', $orderId)->where('status', 'pending')->exists(),
                409,
                'Đơn còn lượt gọi món chờ xác nhận.'
            );

            $shift = CashDrawer::requireOpen();

            if (! empty($data['voucher_code'])) {
                Voucher::applyToOrder($orderId, (string) $data['voucher_code']);
                $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            }

            $summary = OrderLedger::summary($order);
            $amount = (int) $data['amount'];
            abort_if($amount <= 0, 422, 'Số tiền thanh toán phải lớn hơn 0.');
            abort_if($summary['outstanding'] === 0, 409, 'Đơn hàng không còn số dư cần thu.');
            abort_if($amount > $summary['outstanding'], 422, 'Số tiền thu vượt quá số dư còn phải trả.');

            $tendered = null;
            $change = null;
            if ($method === 'cash') {
                $tendered = isset($data['tendered']) ? (int) $data['tendered'] : $amount;
                abort_if($tendered < $amount, 422, 'Tiền khách đưa nhỏ hơn số tiền cần thu.');
                $change = $tendered - $amount;
            }

            $reference = isset($data['reference']) && trim((string) $data['reference']) !== '' ? trim((string) $data['reference']) : null;
            if ($method !== 'cash' && $reference !== null) {
                $dupRef = DB::table('payments')
                    ->where('bank_transaction_id', $reference)
                    ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
                    ->exists();
                abort_if($dupRef, 409, 'Mã tham chiếu giao dịch đã được ghi nhận.');
            }

            $values = [
                'order_id' => $orderId,
                'user_id' => $actorId,
                'cash_shift_id' => $shift->id,
                'method' => $method,
                'amount' => $amount,
                'tendered' => $tendered,
                'change_given' => $change,
                'reference' => $reference,
                'bank_transaction_id' => $method !== 'cash' ? $reference : null,
                'request_key' => $data['request_key'],
                'status' => 'succeeded',
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('payments')->where('id', $existing->id)->update($values);
                $paymentId = (int) $existing->id;
            } else {
                $paymentId = (int) DB::table('payments')->insertGetId($values + ['created_at' => now()]);
            }

            AuditService::record('order.paid', 'order', $orderId, [
                'payment_id' => $paymentId,
                'method' => $method,
                'amount' => $amount,
                'tendered' => $tendered,
                'change' => $change,
            ], actorId: $actorId);

            $completed = OrderLedger::tryComplete($orderId);
            ReceiptPrinter::queueAfterPayment($paymentId);
            $freshOrder = DB::table('orders')->find($orderId);
            $outstanding = OrderLedger::summary($freshOrder)['outstanding'];

            return [
                'payment_id' => $paymentId,
                'completed' => $completed,
                'change' => $change,
                'outstanding' => $outstanding,
            ];
        }, 3);
    }

    /**
     * Record a full or partial refund with credit vs revenue-adjustment calculation and loyalty reversal.
     *
     * @param  array{method: string, amount: int, reason: string, request_key: string, order_item_id?: int|null, approved_by?: int|null}  $data
     */
    public static function recordRefund(int $orderId, array $data, ?int $actorId = null): int
    {
        $actorId ??= Auth::guard('web')->id();
        $method = (string) $data['method'];
        abort_unless(in_array($method, self::ALLOWED_METHODS, true), 422, 'Phương thức hoàn tiền không hợp lệ.');

        return DB::transaction(function () use ($orderId, $data, $method, $actorId): int {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

            $existing = DB::table('refunds')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless(
                    (int) $existing->order_id === $orderId
                    && (int) $existing->amount === (int) $data['amount']
                    && (string) $existing->method === $method,
                    409,
                    'Khóa hoàn tiền trùng nhưng dữ liệu không khớp.'
                );

                return (int) $existing->id;
            }

            abort_if($order->status === 'cancelled', 409, 'Đơn hàng đã hủy.');
            $summary = OrderLedger::summary($order);
            $refundable = $order->status === 'open' ? $summary['credit'] : $summary['net_paid'];
            abort_if($refundable <= 0, 409, 'Đơn hàng không còn số dư hợp lệ để hoàn tiền.');
            $amount = (int) $data['amount'];
            abort_if($amount <= 0 || $amount > $refundable, 422, 'Số tiền hoàn không hợp lệ hoặc vượt quá số có thể hoàn.');

            $shift = $method === 'cash' ? CashDrawer::requireOpen() : CashDrawer::current(true);
            $revenueAdjustment = max(0, $amount - $summary['credit']);

            $refundId = (int) DB::table('refunds')->insertGetId([
                'order_id' => $orderId,
                'order_item_id' => $data['order_item_id'] ?? null,
                'cash_shift_id' => $shift?->id,
                'user_id' => $actorId,
                'approved_by' => $data['approved_by'] ?? $actorId,
                'method' => $method,
                'amount' => $amount,
                'revenue_adjustment' => $revenueAdjustment,
                'reason' => mb_substr((string) $data['reason'], 0, 255),
                'status' => 'succeeded',
                'request_key' => $data['request_key'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ((int) ($order->customer_id ?? 0) > 0 && $revenueAdjustment > 0) {
                Loyalty::reverseForRefund($refundId, (int) $order->customer_id, $revenueAdjustment);
            }

            AuditService::record('order.refunded', 'order', $orderId, [
                'refund_id' => $refundId,
                'method' => $method,
                'amount' => $amount,
                'revenue_adjustment' => $revenueAdjustment,
            ], reason: (string) $data['reason'], actorId: $actorId);

            return $refundId;
        }, 3);
    }

    public static function postFinanceVoucher(
        string $direction,
        string $categoryCode,
        int $amount,
        string $fund,
        string $description,
        string $sourceKey,
        ?int $userId = null
    ): int {
        return Finance::postVoucher($direction, $categoryCode, $amount, $fund, $description, $sourceKey, $userId);
    }
}
