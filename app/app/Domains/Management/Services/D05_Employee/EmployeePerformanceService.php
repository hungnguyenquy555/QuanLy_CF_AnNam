<?php

namespace App\Domains\Management\Services\D05_Employee;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Employee audit trail, sales performance and barista performance stats (D05.17..D05.19).
 */
class EmployeePerformanceService
{
    /**
     * Query audit trail related to the employee profile or linked user account (D05.17).
     *
     * @param  array<string, mixed>  $filters
     */
    public function auditHistory(int $employeeId, ?int $userId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = DB::table('audit_logs as a')
            ->leftJoin('users as actor', 'actor.id', '=', 'a.user_id')
            ->select([
                'a.*',
                'actor.name as actor_name',
                'actor.email as actor_email',
            ])
            ->where(function ($sub) use ($employeeId, $userId): void {
                $sub->where(function ($emp) use ($employeeId): void {
                    $emp->where('a.subject_type', 'employee')->where('a.subject_id', $employeeId);
                });

                if ($userId !== null) {
                    $sub->orWhere('a.user_id', $userId)
                        ->orWhere(function ($usr) use ($userId): void {
                            $usr->where('a.subject_type', 'user')->where('a.subject_id', $userId);
                        });
                }
            });

        if (! empty($filters['action'])) {
            $query->where('a.action', 'like', '%'.trim((string) $filters['action']).'%');
        }

        if (! empty($filters['from_date'])) {
            $query->whereDate('a.created_at', '>=', (string) $filters['from_date']);
        }

        if (! empty($filters['to_date'])) {
            $query->whereDate('a.created_at', '<=', (string) $filters['to_date']);
        }

        return $query->orderByDesc('a.id')
            ->paginate($perPage, ['*'], 'audit_page')
            ->withQueryString();
    }

    /**
     * Compute real sales performance metrics for a linked user account (D05.18).
     * Returns has_data=false when no real records exist so UI displays "chưa có dữ liệu".
     *
     * @return array{has_data: bool, orders_count: int|null, items_count: int|null, revenue_vnd: int|null, payments_count: int|null, collected_vnd: int|null}
     */
    public function salesPerformance(?int $userId): array
    {
        if ($userId === null) {
            return $this->emptySalesStats();
        }

        $orderIdsFromWaiter = DB::table('orders')
            ->where('waiter_id', $userId)
            ->where('status', '!=', 'cancelled')
            ->pluck('id')
            ->all();

        $orderIdsFromBatch = DB::table('order_batches as ob')
            ->join('orders as o', 'o.id', '=', 'ob.order_id')
            ->where('ob.confirmed_by', $userId)
            ->where('o.status', '!=', 'cancelled')
            ->pluck('o.id')
            ->all();

        $orderIds = array_values(array_unique(array_merge($orderIdsFromWaiter, $orderIdsFromBatch)));

        $ordersCount = count($orderIds);
        $itemsCount = 0;
        $revenueVnd = 0;

        if ($ordersCount > 0) {
            $agg = DB::table('order_items as oi')
                ->join('order_batches as ob', 'ob.id', '=', 'oi.order_batch_id')
                ->whereIntegerInRaw('ob.order_id', $orderIds)
                ->where('oi.status', '!=', 'cancelled')
                ->selectRaw('COALESCE(SUM(oi.quantity), 0) as total_qty, COALESCE(SUM(oi.line_total - oi.discount_allocated), 0) as net_total')
                ->first();

            $itemsCount = (int) ($agg->total_qty ?? 0);
            $revenueVnd = (int) ($agg->net_total ?? 0);
        }

        $paymentAgg = DB::table('payments')
            ->where('user_id', $userId)
            ->where('status', 'succeeded')
            ->selectRaw('COUNT(*) as pay_cnt, COALESCE(SUM(amount), 0) as pay_sum')
            ->first();

        $paymentsCount = (int) ($paymentAgg->pay_cnt ?? 0);
        $collectedVnd = (int) ($paymentAgg->pay_sum ?? 0);

        if ($ordersCount === 0 && $paymentsCount === 0) {
            return $this->emptySalesStats();
        }

        return [
            'has_data' => true,
            'orders_count' => $ordersCount,
            'items_count' => $itemsCount,
            'revenue_vnd' => $revenueVnd,
            'payments_count' => $paymentsCount,
            'collected_vnd' => $collectedVnd,
        ];
    }

    /**
     * Compute real barista/KDS performance metrics for a linked user account (D05.19).
     * Returns has_data=false when no real records exist so UI displays "chưa có dữ liệu".
     *
     * @return array{has_data: bool, items_prepared: int|null, items_completed: int|null, avg_duration_seconds: int|null, remake_count: int|null, cancelled_after_prep_count: int|null}
     */
    public function baristaPerformance(?int $userId): array
    {
        if ($userId === null) {
            return $this->emptyBaristaStats();
        }

        $itemsPrepared = (int) DB::table('order_items')
            ->where('started_by', $userId)
            ->count();

        $itemsCompleted = (int) DB::table('order_items')
            ->where('started_by', $userId)
            ->whereIn('status', ['ready', 'served'])
            ->count();

        $itemRemakeSum = (int) DB::table('order_items')
            ->where('started_by', $userId)
            ->sum('reprepare_count');

        $eventsAgg = DB::table('kitchen_events')
            ->where('actor_id', $userId)
            ->selectRaw('COUNT(*) as total_events, SUM(CASE WHEN duration_seconds IS NOT NULL THEN duration_seconds ELSE 0 END) as sum_dur, SUM(CASE WHEN duration_seconds IS NOT NULL THEN 1 ELSE 0 END) as cnt_dur')
            ->first();

        $eventsCount = (int) ($eventsAgg->total_events ?? 0);
        $durationCount = (int) ($eventsAgg->cnt_dur ?? 0);
        $avgDuration = $durationCount > 0 ? intdiv((int) $eventsAgg->sum_dur, $durationCount) : null;

        $eventRemakeCount = (int) DB::table('kitchen_events')
            ->where('actor_id', $userId)
            ->where('event_type', 'remake')
            ->count();

        $cancelledErrorCount = (int) DB::table('kitchen_events')
            ->where('actor_id', $userId)
            ->whereIn('event_type', ['cancelled_after_prep', 'error'])
            ->count();

        if ($itemsPrepared === 0 && $eventsCount === 0) {
            return $this->emptyBaristaStats();
        }

        return [
            'has_data' => true,
            'items_prepared' => $itemsPrepared,
            'items_completed' => $itemsCompleted,
            'avg_duration_seconds' => $avgDuration,
            'remake_count' => max($itemRemakeSum, $eventRemakeCount),
            'cancelled_after_prep_count' => $cancelledErrorCount,
        ];
    }

    /**
     * @return array{has_data: false, orders_count: null, items_count: null, revenue_vnd: null, payments_count: null, collected_vnd: null}
     */
    private function emptySalesStats(): array
    {
        return [
            'has_data' => false,
            'orders_count' => null,
            'items_count' => null,
            'revenue_vnd' => null,
            'payments_count' => null,
            'collected_vnd' => null,
        ];
    }

    /**
     * @return array{has_data: false, items_prepared: null, items_completed: null, avg_duration_seconds: null, remake_count: null, cancelled_after_prep_count: null}
     */
    private function emptyBaristaStats(): array
    {
        return [
            'has_data' => false,
            'items_prepared' => null,
            'items_completed' => null,
            'avg_duration_seconds' => null,
            'remake_count' => null,
            'cancelled_after_prep_count' => null,
        ];
    }
}
