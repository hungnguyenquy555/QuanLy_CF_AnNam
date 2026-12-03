<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Live floor plan: every table grouped by area with one status that tells staff what to do next.
 */
class TableBoard
{
    /**
     * Statuses from most to least urgent: label, short tile label, Bootstrap icon and tile colour.
     *
     * @var array<string, array{label: string, short: string, icon: string, color: string}>
     */
    public const STATUSES = [
        'call' => ['label' => 'Gọi nhân viên', 'short' => 'Gọi nhân viên', 'icon' => 'bi-bell-fill', 'color' => '#dc3545'],
        'new_order' => ['label' => 'Món mới chờ xác nhận', 'short' => 'Món mới', 'icon' => 'bi-hourglass-split', 'color' => '#fd7e14'],
        'ready' => ['label' => 'Món chờ mang ra', 'short' => 'Chờ mang ra', 'icon' => 'bi-cup-straw', 'color' => '#0aa2c0'],
        'bill' => ['label' => 'Yêu cầu thanh toán', 'short' => 'Gọi thanh toán', 'icon' => 'bi-receipt', 'color' => '#0d6efd'],
        'preparing' => ['label' => 'Đang pha chế', 'short' => 'Đang pha', 'icon' => 'bi-fire', 'color' => '#6f42c1'],
        'serving' => ['label' => 'Đang phục vụ', 'short' => 'Có khách', 'icon' => 'bi-people-fill', 'color' => '#d39e00'],
        'joined' => ['label' => 'Đang ghép bàn', 'short' => 'Ghép bàn', 'icon' => 'bi-link-45deg', 'color' => '#a0522d'],
        'free' => ['label' => 'Bàn trống', 'short' => 'Trống', 'icon' => 'bi-check-circle', 'color' => '#198754'],
        'inactive' => ['label' => 'Tạm ngừng', 'short' => 'Tạm ngừng', 'icon' => 'bi-slash-circle', 'color' => '#8c959f'],
    ];

    /**
     * Areas (in display order) with their tables, plus a count per status.
     *
     * @return array{areas: Collection<int, object>, counts: array<string, int>, total: int}
     */
    public static function build(): array
    {
        $tables = DB::table('cafe_tables as t')
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->leftJoin('table_sessions as s', fn ($join) => $join->on('s.cafe_table_id', '=', 't.id')->whereNull('s.closed_at'))
            ->leftJoin('orders as o', 'o.table_session_id', '=', 's.id')
            ->whereNull('t.deleted_at')
            ->select('t.id', 't.name', 't.capacity', 't.active', 't.area_id', 't.joined_session_id', 's.id as session_id', 's.created_at as session_started_at', 'o.id as order_id', 'o.discount_amount')
            ->orderByRaw('a.sort_order is null')->orderBy('a.sort_order')->orderBy('t.name')->get();

        $sessionIds = $tables->pluck('session_id')->filter()->values();
        $orderIds = $tables->pluck('order_id')->filter()->values();
        $pendingBatches = DB::table('order_batches')->whereIn('order_id', $orderIds)->where('status', 'pending')
            ->groupBy('order_id')->selectRaw('order_id, count(*) as total')->pluck('total', 'order_id');
        $itemCounts = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIn('b.order_id', $orderIds)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->groupBy('b.order_id', 'i.status')->selectRaw('b.order_id, i.status, sum(i.quantity) as quantity, sum(i.line_total) as amount')->get()
            ->groupBy('order_id');
        $paid = DB::table('payments')->whereIn('order_id', $orderIds)->where('status', 'succeeded')
            ->groupBy('order_id')->selectRaw('order_id, sum(amount) as total')->pluck('total', 'order_id');
        $refunded = DB::table('refunds')->whereIn('order_id', $orderIds)
            ->groupBy('order_id')->selectRaw('order_id, sum(amount) as total')->pluck('total', 'order_id');
        $requests = DB::table('service_requests')->whereIn('table_session_id', $sessionIds)->where('status', 'open')
            ->get(['table_session_id', 'type', 'created_at'])->groupBy('table_session_id');

        $hostBySession = $tables->whereNotNull('session_id')->keyBy('session_id');
        $joinedBySession = $tables->filter(fn ($table) => ! $table->session_id && $hostBySession->has($table->joined_session_id))->groupBy('joined_session_id');
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($tables as $table) {
            $host = ! $table->session_id && $table->joined_session_id ? $hostBySession->get($table->joined_session_id) : null;
            $table->joined_host = $host?->name;
            $table->joined_names = $table->session_id ? ($joinedBySession[$table->session_id] ?? collect())->pluck('name')->sort()->values()->all() : [];
            $lines = $table->order_id ? ($itemCounts[$table->order_id] ?? collect())->keyBy('status') : collect();
            $quantity = fn (string $status): int => (int) ($lines[$status]->quantity ?? 0);
            $tableRequests = $table->session_id ? ($requests[$table->session_id] ?? collect()) : collect();
            $subtotal = (int) $lines->sum('amount');
            $payable = $subtotal - min((int) $table->discount_amount, $subtotal);
            $netPaid = (int) ($paid[$table->order_id] ?? 0) - (int) ($refunded[$table->order_id] ?? 0);

            $table->new_batches = (int) ($pendingBatches[$table->order_id] ?? 0);
            $table->items_open = $quantity('pending') + $quantity('preparing');
            $table->items_ready = $quantity('ready');
            $table->items_served = $quantity('served');
            $table->items_total = $table->items_open + $table->items_ready + $table->items_served;
            $table->outstanding = max(0, $payable - $netPaid);
            $table->status = match (true) {
                ! $table->active && ! $table->session_id => 'inactive',
                $host !== null => 'joined',
                $tableRequests->contains('type', 'call_staff') => 'call',
                $table->new_batches > 0 => 'new_order',
                $table->items_ready > 0 => 'ready',
                $tableRequests->contains('type', 'request_bill') => 'bill',
                $table->items_open > 0 => 'preparing',
                (bool) $table->session_id => 'serving',
                default => 'free',
            };
            $table->request_at = $tableRequests->min('created_at');
            $counts[$table->status]++;
        }

        $areas = DB::table('areas')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'description'])
            ->push((object) ['id' => null, 'name' => 'Chưa xếp khu vực', 'description' => null])
            ->map(function (object $area) use ($tables): object {
                $area->tables = $tables->where('area_id', $area->id)->values();
                $area->busy = $area->tables->whereNotIn('status', ['free', 'inactive'])->count();

                return $area;
            })
            ->filter(fn (object $area) => $area->tables->isNotEmpty())->values();

        return ['areas' => $areas, 'counts' => $counts, 'total' => $tables->count()];
    }
}
