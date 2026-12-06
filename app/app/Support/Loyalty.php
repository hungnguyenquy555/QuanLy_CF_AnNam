<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class Loyalty
{
    public const POINTS_PER_VND = 1000;

    public static function awardForCompletedOrder(int $orderId): int
    {
        $order = DB::table('orders')->find($orderId);
        if (! $order || ! $order->customer_id || $order->is_demo) {
            return 0;
        }
        $sourceKey = 'order:'.$orderId.':loyalty-award';
        $existing = DB::table('loyalty_transactions')->where('source_key', $sourceKey)->value('points');
        if ($existing !== null) {
            return (int) $existing;
        }
        $summary = OrderLedger::summary($order);
        $points = intdiv(max(0, $summary['net_paid'] + $summary['deposit']), self::POINTS_PER_VND);
        if ($points === 0) {
            return 0;
        }
        DB::transaction(function () use ($order, $points, $sourceKey): void {
            $loyalty = DB::table('customer_loyalty')->where('customer_id', $order->customer_id)->lockForUpdate()->first();
            $current = (int) ($loyalty->points ?? 0);
            $lifetime = (int) ($loyalty->lifetime_points ?? 0) + $points;
            $tier = $lifetime >= 10000 ? 'gold' : ($lifetime >= 3000 ? 'silver' : 'standard');
            if ($loyalty) {
                DB::table('customer_loyalty')->where('customer_id', $order->customer_id)->update([
                    'points' => $current + $points, 'lifetime_points' => $lifetime, 'tier' => $tier, 'updated_at' => now(),
                ]);
            } else {
                DB::table('customer_loyalty')->insert([
                    'customer_id' => $order->customer_id, 'points' => $points, 'lifetime_points' => $points,
                    'tier' => $tier, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('loyalty_transactions')->insert([
                'customer_id' => $order->customer_id, 'kind' => 'earn', 'points' => $points,
                'note' => 'Cộng từ đơn #'.$order->id, 'source_key' => $sourceKey,
                'created_by' => Auth::guard('web')->id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('orders')->where('id', $order->id)->update(['loyalty_points_awarded' => $points, 'updated_at' => now()]);
        }, 3);

        return $points;
    }

    public static function reverseForRefund(int $refundId, int $customerId, int $revenueAdjustment): int
    {
        $sourceKey = 'refund:'.$refundId.':loyalty-reverse';
        if (DB::table('loyalty_transactions')->where('source_key', $sourceKey)->exists()) {
            return 0;
        }
        $points = intdiv(max(0, $revenueAdjustment), self::POINTS_PER_VND);
        if ($points === 0) {
            return 0;
        }
        DB::transaction(function () use ($customerId, $points, $sourceKey, $refundId): void {
            $loyalty = DB::table('customer_loyalty')->where('customer_id', $customerId)->lockForUpdate()->first();
            if (! $loyalty) {
                return;
            }
            $newPoints = max(0, (int) $loyalty->points - $points);
            $newLifetime = max(0, (int) $loyalty->lifetime_points - $points);
            $tier = $newLifetime >= 10000 ? 'gold' : ($newLifetime >= 3000 ? 'silver' : 'standard');
            DB::table('customer_loyalty')->where('customer_id', $customerId)->update([
                'points' => $newPoints, 'lifetime_points' => $newLifetime, 'tier' => $tier, 'updated_at' => now(),
            ]);
            DB::table('loyalty_transactions')->insert([
                'customer_id' => $customerId, 'kind' => 'refund', 'points' => -$points,
                'note' => 'Trừ khi hoàn tiền lần hoàn #'.$refundId, 'source_key' => $sourceKey,
                'created_by' => Auth::guard('web')->id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return $points;
    }
}
