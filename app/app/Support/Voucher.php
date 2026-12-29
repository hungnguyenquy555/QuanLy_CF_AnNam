<?php

namespace App\Support;

use App\Domains\Crm\Services\E04_Voucher\VoucherService;
use App\Domains\Shared\AuditService;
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

    /**
     * Put a voucher on an open order. The counter, the website and the payment form all come through here, so a
     * code obeys the same rules everywhere (E04.11): uses held by other open orders count too.
     *
     * @param  int|null  $subtotal  money of the dishes when they still wait for the shop's confirmation (website orders)
     */
    public static function applyToOrder(int $orderId, string $code, ?int $subtotal = null, ?int $customerId = null): int
    {
        return (int) app(VoucherService::class)
            ->holdOnOrder($orderId, $code, $customerId, Auth::guard('web')->id(), pendingSubtotal: $subtotal)['discount'];
    }

    /**
     * Work out an open order's voucher again after its dishes changed, as long as no money was collected. When the
     * order falls below the voucher's minimum the code comes off, so it is not used up, and a note for the staff is
     * returned. Call inside a transaction.
     */
    public static function refresh(int $orderId): ?string
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
        if (! $order || $order->status !== 'open' || ! $order->voucher_id) {
            return null;
        }
        $voucher = DB::table('marketing_vouchers')->find($order->voucher_id);
        $summary = OrderLedger::summary($order);
        if (! $voucher || $summary['net_paid'] !== 0) {
            return null;
        }
        if ($summary['subtotal'] < (int) $voucher->min_order) {
            app(VoucherService::class)->releaseHold($orderId, 'Đơn xuống dưới mức tối thiểu của voucher', Auth::guard('web')->id());

            return 'Đơn còn dưới mức tối thiểu '.number_format((int) $voucher->min_order, 0, ',', '.').' ₫ của voucher '.$voucher->code.' nên mã đã được gỡ.';
        }
        $discount = self::calculate($voucher, $summary['subtotal']);
        if ($discount !== (int) $order->voucher_discount) {
            DB::table('orders')->where('id', $orderId)->update([
                'voucher_discount' => $discount, 'discount_amount' => $discount, 'updated_at' => now(),
            ]);
            AuditService::record('e04.voucher.recalculated', 'order', $orderId, ['voucher_code' => $voucher->code, 'subtotal' => $summary['subtotal']],
                ['discount' => (int) $order->voucher_discount], ['discount' => $discount]);
        }

        return null;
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
