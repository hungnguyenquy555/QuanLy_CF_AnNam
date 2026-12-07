<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

        $program = self::activeProgram();
        $vndPerPoint = max(1, (int) ($program->earn_vnd_per_point ?? self::POINTS_PER_VND));
        $rounding = (string) ($program->earn_rounding ?? 'down');
        $earnBase = (string) ($program->earn_base ?? 'net_paid');
        $validMonths = isset($program->points_valid_months) ? (int) $program->points_valid_months : 0;

        $summary = OrderLedger::summary($order);
        $baseAmount = $earnBase === 'subtotal'
            ? max(0, (int) $summary['subtotal'])
            : max(0, (int) $summary['net_paid'] + (int) $summary['deposit']);

        if (Schema::hasColumn('products', 'loyalty_excluded')) {
            $excludedAmount = self::excludedItemsAmount($orderId);
            if ($excludedAmount > 0) {
                $baseAmount = max(0, $baseAmount - $excludedAmount);
            }
        }

        $points = $rounding === 'nearest'
            ? intdiv($baseAmount + intdiv($vndPerPoint, 2), $vndPerPoint)
            : intdiv($baseAmount, $vndPerPoint);

        if ($points <= 0) {
            return 0;
        }

        $expiresAt = $validMonths > 0 ? now()->addMonthsNoOverflow($validMonths) : null;

        DB::transaction(function () use ($order, $points, $sourceKey, $expiresAt): void {
            $loyalty = DB::table('customer_loyalty')->where('customer_id', $order->customer_id)->lockForUpdate()->first();
            $current = (int) ($loyalty->points ?? 0);
            $lifetime = (int) ($loyalty->lifetime_points ?? 0) + $points;

            if ($loyalty) {
                // Giữ nguyên tier do E02 TierService quản lý, tuyệt đối không ghi đè cứng.
                DB::table('customer_loyalty')->where('customer_id', $order->customer_id)->update([
                    'points' => $current + $points,
                    'lifetime_points' => $lifetime,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('customer_loyalty')->insert([
                    'customer_id' => $order->customer_id,
                    'points' => $points,
                    'lifetime_points' => $points,
                    'tier' => 'standard',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $txPayload = [
                'customer_id' => $order->customer_id,
                'kind' => 'earn',
                'points' => $points,
                'note' => 'Cộng từ đơn #'.$order->id,
                'source_key' => $sourceKey,
                'created_by' => Auth::guard('web')->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('loyalty_transactions', 'order_id')) {
                $txPayload['order_id'] = $order->id;
            }
            if ($expiresAt !== null && Schema::hasColumn('loyalty_transactions', 'expires_at')) {
                $txPayload['expires_at'] = $expiresAt;
            }

            DB::table('loyalty_transactions')->insert($txPayload);
            DB::table('orders')->where('id', $order->id)->update(['loyalty_points_awarded' => $points, 'updated_at' => now()]);
        }, 3);

        return $points;
    }

    public static function reverseForRefund(int $refundId, int $customerId, int $revenueAdjustment): int
    {
        $sourceKey = 'refund:'.$refundId.':loyalty-reverse';
        $existingPoints = DB::table('loyalty_transactions')->where('source_key', $sourceKey)->value('points');
        if ($existingPoints !== null) {
            return abs((int) $existingPoints);
        }

        $program = self::activeProgram();
        $vndPerPoint = max(1, (int) ($program->earn_vnd_per_point ?? self::POINTS_PER_VND));
        $rounding = (string) ($program->earn_rounding ?? 'down');
        $rawBase = max(0, $revenueAdjustment);

        $points = $rounding === 'nearest'
            ? intdiv($rawBase + intdiv($vndPerPoint, 2), $vndPerPoint)
            : intdiv($rawBase, $vndPerPoint);

        if ($points <= 0) {
            return 0;
        }

        $refundOrderId = DB::table('refunds')->where('id', $refundId)->value('order_id');
        $deducted = 0;

        DB::transaction(function () use ($customerId, $points, $sourceKey, $refundId, $refundOrderId, &$deducted): void {
            $loyalty = DB::table('customer_loyalty')->where('customer_id', $customerId)->lockForUpdate()->first();
            if (! $loyalty) {
                return;
            }

            $currentBalance = max(0, (int) $loyalty->points);
            $deducted = min($points, $currentBalance);
            $shortfall = $points - $deducted;

            $newPoints = $currentBalance - $deducted;
            $newLifetime = max(0, (int) $loyalty->lifetime_points - $deducted);

            // Không ghi đè tier và luôn trừ đúng số điểm khớp giữa balance và ledger.
            DB::table('customer_loyalty')->where('customer_id', $customerId)->update([
                'points' => $newPoints,
                'lifetime_points' => $newLifetime,
                'updated_at' => now(),
            ]);

            $note = 'Trừ khi hoàn tiền lần hoàn #'.$refundId;
            if ($shortfall > 0) {
                $note .= " (thiếu {$shortfall} điểm so với {$points} điểm cần thu hồi)";
            }

            $txPayload = [
                'customer_id' => $customerId,
                'kind' => 'refund',
                'points' => -$deducted,
                'note' => mb_substr($note, 0, 255),
                'source_key' => $sourceKey,
                'created_by' => Auth::guard('web')->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($refundOrderId !== null && Schema::hasColumn('loyalty_transactions', 'order_id')) {
                $txPayload['order_id'] = (int) $refundOrderId;
            }

            DB::table('loyalty_transactions')->insert($txPayload);
        }, 3);

        return $deducted;
    }

    private static function activeProgram(): ?object
    {
        if (! Schema::hasTable('loyalty_programs')) {
            return null;
        }

        $today = now()->toDateString();

        return DB::table('loyalty_programs')
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->orderByDesc('id')
            ->first();
    }

    private static function excludedItemsAmount(int $orderId): int
    {
        $rows = DB::table('order_items as oi')
            ->join('order_batches as ob', 'ob.id', '=', 'oi.order_batch_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->where('ob.order_id', $orderId)
            ->where('ob.status', 'confirmed')
            ->where('oi.status', '!=', 'cancelled')
            ->where('p.loyalty_excluded', true)
            ->select(['oi.line_total', 'oi.discount_allocated'])
            ->get();

        $total = 0;
        foreach ($rows as $row) {
            $total += max(0, (int) $row->line_total - (int) ($row->discount_allocated ?? 0));
        }

        return $total;
    }
}
