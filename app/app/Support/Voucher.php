<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class Voucher
{
    public static function calculate(object $voucher, int $subtotal): int
    {
        if ($voucher->type === 'percent') {
            $discount = intdiv(max(0, $subtotal) * max(0, (int) $voucher->value) + 50, 100);
            if (! empty($voucher->max_discount)) {
                $discount = min($discount, (int) $voucher->max_discount);
            }
        } else {
            $discount = (int) $voucher->value;
        }

        return min($subtotal, max(0, $discount));
    }

    public static function validateCode(string $code, int $subtotal, ?int $customerId = null): array
    {
        $voucher = DB::table('marketing_vouchers')->where('code', strtoupper(trim($code)))->where('active', true)->first();
        if (! $voucher) {
            return ['ok' => false, 'message' => 'Mã ưu đãi không tồn tại hoặc đã tạm dừng.', 'voucher' => null, 'discount' => 0];
        }
        $now = now();
        if (($voucher->starts_at && $now->lt($voucher->starts_at)) || ($voucher->expires_at && $now->gt($voucher->expires_at))) {
            return ['ok' => false, 'message' => 'Mã ưu đãi chưa bắt đầu hoặc đã hết hạn.', 'voucher' => null, 'discount' => 0];
        }
        if ($voucher->assigned_customer_id !== null) {
            if ($customerId === null || (int) $voucher->assigned_customer_id !== $customerId) {
                return ['ok' => false, 'message' => 'Mã ưu đãi này chỉ áp dụng cho khách hàng được cấp.', 'voucher' => null, 'discount' => 0];
            }
        }
        if ($voucher->assigned_segment_id !== null) {
            if ($customerId === null || ! DB::table('crm_segment_members')->where('segment_id', (int) $voucher->assigned_segment_id)->where('customer_id', $customerId)->exists()) {
                return ['ok' => false, 'message' => 'Mã ưu đãi này chỉ áp dụng cho nhóm khách hàng được chỉ định.', 'voucher' => null, 'discount' => 0];
            }
        }
        if ($subtotal < (int) $voucher->min_order) {
            return ['ok' => false, 'message' => 'Đơn chưa đạt giá trị tối thiểu.', 'voucher' => null, 'discount' => 0];
        }
        $used = DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->count();
        if ($voucher->usage_limit !== null && $used >= (int) $voucher->usage_limit) {
            return ['ok' => false, 'message' => 'Mã ưu đãi đã hết lượt sử dụng.', 'voucher' => null, 'discount' => 0];
        }
        if ($customerId) {
            $customerUsed = DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->where('customer_id', $customerId)->count();
            if ($customerUsed >= (int) $voucher->per_customer_limit) {
                return ['ok' => false, 'message' => 'Khách đã dùng hết lượt cho phép của mã này.', 'voucher' => null, 'discount' => 0];
            }
        }

        return ['ok' => true, 'voucher' => $voucher, 'discount' => self::calculate($voucher, $subtotal), 'message' => ''];
    }

    public static function applyToOrder(int $orderId, string $code): int
    {
        $order = DB::table('orders')->find($orderId);
        abort_unless($order && $order->status === 'open', 409, 'Đơn không còn mở.');
        abort_if((int) $order->discount_amount > 0, 409, 'Đơn đã có giảm giá. Hãy bỏ giảm giá thủ công trước khi dùng voucher.');
        $summary = OrderLedger::summary($order);
        $validation = self::validateCode($code, $summary['subtotal'], $order->customer_id ? (int) $order->customer_id : null);
        abort_unless($validation['ok'], 422, $validation['message']);
        $voucher = $validation['voucher'];
        $discount = (int) $validation['discount'];
        DB::table('orders')->where('id', $orderId)->update([
            'voucher_id' => $voucher->id,
            'voucher_code' => $voucher->code,
            'voucher_discount' => $discount,
            'discount_amount' => $discount,
            'discount_reason' => 'Voucher '.$voucher->code,
            'discount_by' => Auth::guard('web')->id(),
            'updated_at' => now(),
        ]);

        return $discount;
    }

    public static function redeemForOrder(int $orderId): void
    {
        $order = DB::table('orders')->find($orderId);
        if (! $order || ! $order->voucher_id) {
            return;
        }
        $sourceKey = 'order:'.$orderId.':voucher-redemption';
        DB::table('voucher_redemptions')->insertOrIgnore([
            'voucher_id' => $order->voucher_id,
            'customer_id' => $order->customer_id,
            'order_id' => $orderId,
            'discount_amount' => (int) $order->voucher_discount,
            'source_key' => $sourceKey,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
