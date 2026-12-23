<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Money totals and completion rules of an order (BR-02: outstanding = payable − net payments).
 */
class OrderLedger
{
    public static function workflow(object $order): string
    {
        if ($order->status === 'completed') {
            return 'Hoàn tất';
        }
        if ($order->status === 'cancelled') {
            return 'Đã hủy';
        }
        $batches = DB::table('order_batches')->where('order_id', $order->id)->get();
        if ($batches->contains('status', 'pending')) {
            return 'Chờ xác nhận';
        }
        $confirmed = $batches->where('status', 'confirmed');
        if ($confirmed->isEmpty()) {
            return $batches->isNotEmpty() ? 'Đã từ chối' : 'Đơn nháp';
        }
        $states = DB::table('order_items')->whereIn('order_batch_id', $confirmed->pluck('id'))->where('status', '!=', 'cancelled')->pluck('status');
        if ($states->isNotEmpty() && $states->every(fn ($state) => $state === 'served')) {
            return 'Chờ thanh toán';
        }
        if ($states->contains('preparing') || $states->contains('ready') || $states->contains('served')) {
            return 'Đang phục vụ';
        }

        return 'Đã xác nhận';
    }

    /**
     * Labels for the aggregate payment status of an order.
     *
     * @var array<string, string>
     */
    public const PAYMENT_STATUS_LABELS = [
        'none' => 'Không có tiền cần thu',
        'unpaid' => 'Chưa thanh toán',
        'partial' => 'Thanh toán một phần',
        'paid' => 'Đã thanh toán',
        'partially_refunded' => 'Đã hoàn một phần',
        'refunded' => 'Đã hoàn tiền',
    ];

    /**
     * Money summary of an order.
     *
     * "payable" is the billed total (subtotal − discount) and never changes after a refund. A refund first gives back
     * money the guest paid beyond what they owe (credit); only the part above that is a revenue adjustment, which
     * lowers what the guest owes ("revenue_refunds") so the order stays settled (BR-02).
     *
     * A booking deposit (orders.deposit_amount, set at C07 check-in) was already taken into the cash drawer through
     * cash_movements, so it is not a payments row: it only covers what is still owed ("deposit", capped at the bill)
     * and never counts as net_paid, credit or refundable money. A deposit larger than the bill shows as
     * "deposit_unused" for the booking desk to refund or forfeit (C07.07, CR-C07).
     *
     * @return array{subtotal: int, discount: int, payable: int, revenue_refunds: int, paid: int, refunded: int, net_paid: int, outstanding: int, deposit: int, deposit_unused: int, credit: int, status: string}
     */
    public static function summary(object $order): array
    {
        $subtotal = (int) DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $order->id)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->sum('i.line_total');
        $discount = min((int) $order->discount_amount + (int) ($order->points_discount ?? 0) + (int) ($order->member_card_discount ?? 0), $subtotal);
        $surcharge = (int) ($order->surcharge_amount ?? 0);
        $tax = (int) ($order->tax_amount ?? 0);
        $payable = max(0, $subtotal - $discount + (int) ($order->delivery_fee ?? 0) + $surcharge + $tax);
        $paid = (int) DB::table('payments')->where('order_id', $order->id)->where('status', 'succeeded')->sum('amount');
        $refunds = DB::table('refunds')->where('order_id', $order->id)
            ->selectRaw('COALESCE(SUM(amount), 0) as amount, COALESCE(SUM(revenue_adjustment), 0) as adjustment')->first();
        $refunded = (int) $refunds->amount;
        $revenueRefunds = min((int) $refunds->adjustment, $payable);
        $owed = $payable - $revenueRefunds;
        $netPaid = $paid - $refunded;
        $depositHeld = (int) ($order->deposit_amount ?? 0);
        $deposit = min($depositHeld, max(0, $owed - max(0, $netPaid)));
        $outstanding = max(0, $owed - $netPaid - $deposit);
        $status = match (true) {
            $payable === 0 && $paid === 0 => 'none',
            $refunded > 0 && $netPaid + $deposit <= 0 => 'refunded',
            $netPaid + $deposit <= 0 => 'unpaid',
            $outstanding > 0 => 'partial',
            $refunded > 0 => 'partially_refunded',
            default => 'paid',
        };

        return [
            'subtotal' => $subtotal, 'discount' => $discount, 'delivery_fee' => (int) ($order->delivery_fee ?? 0),
            'surcharge' => $surcharge, 'tax' => $tax, 'points_discount' => (int) ($order->points_discount ?? 0),
            'member_card_discount' => (int) ($order->member_card_discount ?? 0),
            'payable' => $payable, 'revenue_refunds' => $revenueRefunds,
            'paid' => $paid, 'refunded' => $refunded, 'net_paid' => $netPaid, 'outstanding' => $outstanding,
            'deposit' => $deposit, 'deposit_unused' => $depositHeld - $deposit,
            'credit' => max(0, $netPaid - $owed), 'status' => $status,
        ];
    }

    /**
     * Split an order-level discount over its lines in proportion to each line total (BR-02). Shares are whole VND;
     * the rounding remainder goes to the lines with the largest fractional part (then the lowest id), so the shares
     * always add up to exactly the discount.
     *
     * @param  iterable<object>  $lines  objects with id and line_total
     * @return array<int, int> line id => discount share
     */
    public static function allocateDiscount(iterable $lines, int $discount): array
    {
        $lines = collect($lines)->sortBy('id')->values();
        $total = (int) $lines->sum('line_total');
        $discount = min(max(0, $discount), $total);
        if ($discount === 0 || $total === 0) {
            return $lines->mapWithKeys(fn ($line) => [(int) $line->id => 0])->all();
        }
        $shares = [];
        $remainders = [];
        foreach ($lines as $line) {
            $exact = $discount * (int) $line->line_total;
            $shares[(int) $line->id] = intdiv($exact, $total);
            $remainders[(int) $line->id] = $exact % $total;
        }
        $left = $discount - array_sum($shares);
        uksort($remainders, fn (int $a, int $b) => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice(array_keys($remainders), 0, $left) as $id) {
            $shares[$id]++;
        }

        return $shares;
    }

    /**
     * Everything the order screens need: batches, lines, payments, refunds and totals.
     *
     * @return array{batches: Collection, items: Collection, payments: Collection, refunds: Collection, summary: array<string, int|string>, canReleaseWithoutPayment: bool}
     */
    public static function context(object $order): array
    {
        $batches = DB::table('order_batches')->where('order_id', $order->id)->orderBy('created_at')->orderBy('id')->get();
        $items = DB::table('order_items')->whereIn('order_batch_id', $batches->pluck('id'))->orderBy('id')->get()->groupBy('order_batch_id');
        $payments = DB::table('payments as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.order_id', $order->id)
            ->select('p.*', 'u.name as user_name')->orderBy('p.id')->get();
        $refunds = DB::table('refunds as r')->join('users as u', 'u.id', '=', 'r.user_id')->where('r.order_id', $order->id)
            ->select('r.*', 'u.name as user_name')->orderBy('r.id')->get();
        $summary = self::summary($order);
        $confirmedItems = $batches->where('status', 'confirmed')->flatMap(fn ($batch) => $items[$batch->id] ?? collect());
        $canReleaseWithoutPayment = $order->status === 'open' && $summary['subtotal'] === 0 && $summary['net_paid'] === 0
            && ! $batches->contains('status', 'pending')
            && $confirmedItems->every(fn ($item) => in_array($item->status, ['served', 'cancelled'], true));

        return compact('batches', 'items', 'payments', 'refunds', 'summary', 'canReleaseWithoutPayment');
    }

    /**
     * Complete an open order once every item is finished and nothing is owed; frees its table.
     * Call inside a transaction after locking the order row.
     */
    public static function tryComplete(int $orderId): bool
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
        if (! $order || $order->status !== 'open') {
            return false;
        }
        if ($order->channel === 'delivery' && ! DB::table('deliveries')->where('order_id', $orderId)->where('status', 'delivered')->exists()) {
            return false;
        }
        $batches = DB::table('order_batches')->where('order_id', $orderId)->get();
        if ($batches->contains('status', 'pending')) {
            return false;
        }
        $items = DB::table('order_items')->whereIn('order_batch_id', $batches->where('status', 'confirmed')->pluck('id'))->get();
        if ($items->where('status', '!=', 'cancelled')->isEmpty()
            || $items->contains(fn ($item) => ! in_array($item->status, ['served', 'cancelled'], true))) {
            return false;
        }
        if (self::summary($order)['outstanding'] > 0) {
            return false;
        }
        DB::table('orders')->where('id', $orderId)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
        Voucher::redeemForOrder($orderId);
        Loyalty::awardForCompletedOrder($orderId);
        ReceiptSnapshot::capture($orderId);
        if ($order->table_session_id) {
            DB::table('table_sessions')->where('id', $order->table_session_id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            self::closeGuestRequests($order->table_session_id);
            TableGroup::release($order->table_session_id);
        }

        return true;
    }

    /**
     * Mark a finished table session's guest requests as handled.
     */
    public static function closeGuestRequests(int $sessionId): void
    {
        DB::table('service_requests')->where('table_session_id', $sessionId)->where('status', 'open')
            ->update(['status' => 'done', 'handled_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Human label for where an order is served: table name or takeaway pickup number.
     */
    public static function label(object $order, ?string $tableName = null): string
    {
        if ($order->channel === 'delivery') {
            return 'Giao hàng #'.$order->id;
        }
        if ($order->channel === 'takeaway') {
            return 'Mang đi #'.$order->pickup_number;
        }

        return $tableName ?? 'Tại bàn';
    }
}
