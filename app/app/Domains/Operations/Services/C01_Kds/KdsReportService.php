<?php

namespace App\Domains\Operations\Services\C01_Kds;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C01.22..C01.24: bar history and statistics, read from kitchen_events and order_items.
 */
class KdsReportService
{
    /**
     * Human labels of kitchen event types.
     *
     * @var array<string, string>
     */
    public const EVENT_LABELS = [
        'start' => 'Bắt đầu pha',
        'ready' => 'Pha xong',
        'served' => 'Đã giao khách',
        'remake' => 'Pha lại',
        'unable' => 'Không thể làm',
        'out_of_stock' => 'Hết nguyên liệu',
        'issue_resolved' => 'Đã xử lý sự cố',
        'priority' => 'Đổi ưu tiên',
        'change_ack' => 'Đã đọc thay đổi',
    ];

    /**
     * @return array{from: Carbon, to: Carbon}
     */
    public function range(?string $from, ?string $to): array
    {
        $start = $from ? Carbon::parse($from)->startOfDay() : now()->startOfDay();
        $end = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();
        if ($end->lt($start)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return ['from' => $start, 'to' => $end];
    }

    /**
     * C01.22: who did what to which line and when, including incidents.
     *
     * @param  array{q?: string|null, event?: string|null, actor_id?: int|string|null}  $filters
     * @return Collection<int, object>
     */
    public function history(Carbon $from, Carbon $to, array $filters = []): Collection
    {
        return DB::table('kitchen_events as e')
            ->join('order_items as i', 'i.id', '=', 'e.order_item_id')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->whereBetween('e.created_at', [$from, $to])
            ->when(! empty($filters['q']), fn ($query) => $query->where('i.name_snapshot', 'like', '%'.$filters['q'].'%'))
            ->when(! empty($filters['event']), fn ($query) => $query->where('e.event_type', $filters['event']))
            ->when(! empty($filters['actor_id']), fn ($query) => $query->where('e.actor_id', (int) $filters['actor_id']))
            ->select('e.*', 'i.name_snapshot', 'i.quantity', 'i.size_name_snapshot', 'b.order_id', 'u.name as actor_name')
            ->orderByDesc('e.id')
            ->limit(300)
            ->get()
            ->map(function (object $event): object {
                $event->event_label = self::EVENT_LABELS[$event->event_type] ?? $event->event_type;

                return $event;
            });
    }

    /**
     * C01.23, C01.24: wait time (confirm → start) and making time (start → ready) kept apart, and counts of
     * served, cancelled and remade lines.
     *
     * @return array{wait_avg_seconds: ?int, make_avg_seconds: ?int, wait_samples: int, make_samples: int, served_quantity: int, cancelled_quantity: int, cancelled_after_prep: int, remake_count: int, by_product: Collection<int, object>, by_staff: Collection<int, object>}
     */
    public function stats(Carbon $from, Carbon $to): array
    {
        $timed = DB::table('kitchen_events as e')
            ->join('order_items as i', 'i.id', '=', 'e.order_item_id')
            ->whereBetween('e.created_at', [$from, $to])
            ->whereIn('e.event_type', ['start', 'ready'])
            ->whereNotNull('e.duration_seconds')
            ->select('e.event_type', 'e.duration_seconds', 'e.actor_id', 'i.product_id', 'i.name_snapshot')
            ->get();
        $waits = $timed->where('event_type', 'start');
        $makes = $timed->where('event_type', 'ready');

        $served = DB::table('order_items')->where('status', 'served')->whereBetween('served_at', [$from, $to])->get(['product_id', 'name_snapshot', 'quantity']);
        $cancelled = DB::table('order_items')->where('status', 'cancelled')->whereBetween('cancelled_at', [$from, $to])->get(['id', 'product_id', 'name_snapshot', 'quantity', 'started_at']);
        $wasted = DB::table('waste_classifications')->whereIn('order_item_id', $cancelled->pluck('id'))->pluck('order_item_id')->unique()->flip();
        $remakes = DB::table('kitchen_events as e')->join('order_items as i', 'i.id', '=', 'e.order_item_id')
            ->where('e.event_type', 'remake')->whereBetween('e.created_at', [$from, $to])
            ->get(['i.product_id', 'i.name_snapshot', 'i.quantity']);

        $names = $served->pluck('name_snapshot', 'product_id')
            ->union($cancelled->pluck('name_snapshot', 'product_id'))
            ->union($remakes->pluck('name_snapshot', 'product_id'))
            ->union($timed->pluck('name_snapshot', 'product_id'));
        $byProduct = $names->map(fn ($name, $productId): object => (object) [
            'product_id' => (int) $productId,
            'name' => $name,
            'served' => (int) $served->where('product_id', $productId)->sum('quantity'),
            'cancelled' => (int) $cancelled->where('product_id', $productId)->sum('quantity'),
            'remakes' => $remakes->where('product_id', $productId)->count(),
            'make_avg_seconds' => self::avg($makes->where('product_id', $productId)->pluck('duration_seconds')),
        ])->sortByDesc('served')->values();

        $staffNames = DB::table('users')->whereIn('id', $makes->pluck('actor_id')->filter()->unique())->pluck('name', 'id');
        $byStaff = $makes->groupBy('actor_id')->map(fn (Collection $rows, $actorId): object => (object) [
            'name' => $staffNames[$actorId] ?? 'Không rõ',
            'lines' => $rows->count(),
            'make_avg_seconds' => self::avg($rows->pluck('duration_seconds')),
        ])->sortByDesc('lines')->values();

        return [
            'wait_avg_seconds' => self::avg($waits->pluck('duration_seconds')),
            'make_avg_seconds' => self::avg($makes->pluck('duration_seconds')),
            'wait_samples' => $waits->count(),
            'make_samples' => $makes->count(),
            'served_quantity' => (int) $served->sum('quantity'),
            'cancelled_quantity' => (int) $cancelled->sum('quantity'),
            'cancelled_after_prep' => $cancelled->filter(fn (object $item): bool => $wasted->has($item->id) || ! empty($item->started_at))->count(),
            'remake_count' => $remakes->count(),
            'by_product' => $byProduct,
            'by_staff' => $byStaff,
        ];
    }

    /**
     * @param  Collection<int, mixed>  $values
     */
    private static function avg(Collection $values): ?int
    {
        return $values->isEmpty() ? null : intdiv((int) $values->sum(), $values->count());
    }

    public static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return 'Chưa có dữ liệu';
        }

        return intdiv($seconds, 60).' phút '.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT).' giây';
    }
}
