<?php

namespace App\Domains\Operations\Services\C08_Delivery;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * C08.12 — Thống kê hiệu quả giao hàng từ dữ liệu thật trong DB (tỷ lệ thành công, hoàn/thất bại, thời gian giao, phí & COD).
 */
final class DeliveryStatsService
{
    /**
     * @return array<string, mixed>
     */
    public function summary(?string $fromDate = null, ?string $toDate = null): array
    {
        $from = $fromDate ? CarbonImmutable::parse($fromDate)->startOfDay() : null;
        $to = $toDate ? CarbonImmutable::parse($toDate)->endOfDay() : null;

        $rows = DB::table('deliveries as d')
            ->join('orders as o', 'o.id', '=', 'd.order_id')
            ->join('delivery_zones as z', 'z.id', '=', 'd.delivery_zone_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.assigned_to')
            ->where('o.is_demo', false)
            ->when($from !== null, fn ($q) => $q->where('d.created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('d.created_at', '<=', $to))
            ->select(
                'd.id',
                'd.status',
                'd.cod_received',
                'd.dispatched_at',
                'd.delivered_at',
                'd.reconciled_at',
                'd.assigned_to',
                'o.delivery_fee',
                'z.id as zone_id',
                'z.name as zone_name',
                'u.name as courier_name'
            )
            ->get();

        if ($rows->isEmpty()) {
            return [
                'has_data' => false,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
                'total' => 0,
                'waiting' => 0,
                'dispatched' => 0,
                'delivered' => 0,
                'failed' => 0,
                'returned' => 0,
                'finished_count' => 0,
                'success_rate' => null,
                'failure_rate' => null,
                'avg_delivery_minutes' => null,
                'duration_samples' => 0,
                'total_delivery_fee' => 0,
                'total_cod_received' => 0,
                'total_cod_reconciled' => 0,
                'total_cod_pending' => 0,
                'by_zone' => collect(),
                'by_courier' => collect(),
            ];
        }

        $deliveredCount = $rows->where('status', 'delivered')->count();
        $failedCount = $rows->where('status', 'failed')->count();
        $returnedCount = $rows->where('status', 'returned')->count();
        $finishedCount = $deliveredCount + $failedCount + $returnedCount;

        $successRate = $finishedCount > 0 ? round(($deliveredCount * 100) / $finishedCount, 1) : null;
        $failureRate = $finishedCount > 0 ? round((($failedCount + $returnedCount) * 100) / $finishedCount, 1) : null;

        $durations = [];
        foreach ($rows->where('status', 'delivered') as $row) {
            if ($row->dispatched_at && $row->delivered_at) {
                $seconds = abs(CarbonImmutable::parse($row->dispatched_at)->diffInSeconds(CarbonImmutable::parse($row->delivered_at), false));
                $durations[] = $seconds / 60;
            }
        }
        $avgMinutes = count($durations) > 0 ? round(array_sum($durations) / count($durations), 1) : null;

        $totalFee = (int) $rows->where('status', '!=', 'returned')->sum(fn ($r): int => (int) ($r->delivery_fee ?? 0));
        $totalCod = (int) $rows->sum(fn ($r): int => (int) ($r->cod_received ?? 0));
        $reconciledCod = (int) $rows->whereNotNull('reconciled_at')->sum(fn ($r): int => (int) ($r->cod_received ?? 0));
        $pendingCod = (int) $rows->whereNull('reconciled_at')->sum(fn ($r): int => (int) ($r->cod_received ?? 0));

        $byZone = $rows->groupBy('zone_id')->map(function ($group): object {
            $first = $group->first();

            return (object) [
                'zone_id' => (int) $first->zone_id,
                'zone_name' => (string) $first->zone_name,
                'total' => $group->count(),
                'delivered' => $group->where('status', 'delivered')->count(),
                'failed' => $group->where('status', 'failed')->count(),
                'returned' => $group->where('status', 'returned')->count(),
                'total_fee' => (int) $group->where('status', '!=', 'returned')->sum(fn ($r): int => (int) ($r->delivery_fee ?? 0)),
                'cod_received' => (int) $group->sum(fn ($r): int => (int) ($r->cod_received ?? 0)),
            ];
        })->sortByDesc('total')->values();

        $byCourier = $rows->whereNotNull('assigned_to')->groupBy('assigned_to')->map(function ($group): object {
            $first = $group->first();
            $courierDurations = [];
            foreach ($group->where('status', 'delivered') as $row) {
                if ($row->dispatched_at && $row->delivered_at) {
                    $courierDurations[] = abs(CarbonImmutable::parse($row->dispatched_at)->diffInSeconds(CarbonImmutable::parse($row->delivered_at), false)) / 60;
                }
            }

            return (object) [
                'user_id' => (int) $first->assigned_to,
                'courier_name' => (string) ($first->courier_name ?? 'Nhân viên #'.$first->assigned_to),
                'total' => $group->count(),
                'delivered' => $group->where('status', 'delivered')->count(),
                'failed' => $group->whereIn('status', ['failed', 'returned'])->count(),
                'avg_minutes' => count($courierDurations) > 0 ? round(array_sum($courierDurations) / count($courierDurations), 1) : null,
                'cod_received' => (int) $group->sum(fn ($r): int => (int) ($r->cod_received ?? 0)),
            ];
        })->sortByDesc('delivered')->values();

        return [
            'has_data' => true,
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
            'total' => $rows->count(),
            'waiting' => $rows->where('status', 'waiting')->count(),
            'dispatched' => $rows->where('status', 'dispatched')->count(),
            'delivered' => $deliveredCount,
            'failed' => $failedCount,
            'returned' => $returnedCount,
            'finished_count' => $finishedCount,
            'success_rate' => $successRate,
            'failure_rate' => $failureRate,
            'avg_delivery_minutes' => $avgMinutes,
            'duration_samples' => count($durations),
            'total_delivery_fee' => $totalFee,
            'total_cod_received' => $totalCod,
            'total_cod_reconciled' => $reconciledCod,
            'total_cod_pending' => $pendingCod,
            'by_zone' => $byZone,
            'by_courier' => $byCourier,
        ];
    }
}
