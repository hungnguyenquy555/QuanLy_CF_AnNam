<?php

namespace App\Domains\Operations\Services\C01_Kds;

use App\Support\OrderItems;
use App\Support\ShopSettings;
use App\Support\TableGroup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C01.01..C01.10, C01.16, C01.17, C01.20: live barista board built from confirmed batches.
 * The board only shows what the barista needs: place, items, options, notes, timing and alerts.
 */
class KdsBoardService
{
    /**
     * How long a cancelled item stays visible as a stop-work warning, in minutes.
     */
    public const CANCELLED_VISIBLE_MINUTES = 15;

    /**
     * Order-history actions that count as a change the barista must read and acknowledge (C01.16).
     *
     * @var list<string>
     */
    public const CHANGE_ACTIONS = ['item.updated', 'item.changed', 'item.modified', 'item.note_changed', 'item.quantity_changed', 'item.options_changed'];

    /**
     * Kitchen event types that open an incident on an item until a manager resolves it (C01.18, C01.19).
     *
     * @var list<string>
     */
    public const ISSUE_EVENTS = ['unable', 'out_of_stock'];

    /**
     * Polling only looks at the newest rows: older items are off the board, and reading a year of them every few seconds is slow.
     */
    private const RECENT_ROWS = 2000;

    /**
     * Build the board: tickets to make (only pending/preparing lines), ready lines waiting to be served,
     * recently cancelled lines and unacknowledged change notices.
     *
     * @return array{queue: Collection<int, object>, ready: Collection<int, object>, cancelled: Collection<int, object>, changes: Collection<int, object>, stations: Collection<int, object>, station: ?string, counts: array<string, int>, sync: array<string, mixed>}
     */
    public function board(?string $station = null): array
    {
        $items = $this->activeItems();
        if ($station !== null && $station !== '') {
            $items = $items->filter(fn (object $item): bool => $item->station === $station)->values();
        }

        $queue = $items->whereIn('status', ['pending', 'preparing'])
            ->groupBy('order_batch_id')
            ->map(fn (Collection $lines): object => $this->ticket($lines))
            ->sort(fn (object $a, object $b): int => [$b->priority, $a->confirmed_ts, $a->batch_id] <=> [$a->priority, $b->confirmed_ts, $b->batch_id])
            ->values();

        $ready = $items->where('status', 'ready')->sortBy('ready_at')->values();

        return [
            'queue' => $queue,
            'ready' => $ready,
            'cancelled' => $this->recentlyCancelled(),
            'changes' => $this->pendingChanges(),
            'stations' => DB::table('kitchen_stations')->where('active', true)->orderBy('name')->get(),
            'station' => $station ?: null,
            'counts' => [
                'pending' => (int) $items->where('status', 'pending')->sum('quantity'),
                'preparing' => (int) $items->where('status', 'preparing')->sum('quantity'),
                'ready' => (int) $ready->sum('quantity'),
                'overdue' => $items->where('is_overdue', true)->count(),
            ],
            'sync' => $this->syncState(),
        ];
    }

    /**
     * C01.01, C01.03: cheap state for polling and reconnect. `alert` changes once per new event that must beep
     * (new confirmed batch, cancellation, change notice); `state` changes on any visible change.
     * When the client passes the last batch id it saw, the confirmed batches it missed are listed so it reloads them.
     *
     * @return array{state: string, alert: string, last_batch_id: int, missed_batch_ids: list<int>, server_time: string}
     */
    public function syncState(?int $sinceBatchId = null): array
    {
        $batches = DB::table('order_batches')->where('status', 'confirmed')
            ->where('id', '>', (int) DB::table('order_batches')->max('id') - self::RECENT_ROWS)
            ->selectRaw('max(id) as max_id, max(confirmed_at) as confirmed, max(updated_at) as updated')->first();
        $items = DB::table('order_items')
            ->where('id', '>', (int) DB::table('order_items')->max('id') - self::RECENT_ROWS)
            ->selectRaw('max(updated_at) as updated, max(cancelled_at) as cancelled')->first();
        $lastChange = DB::table('order_status_histories')->whereIn('action', self::CHANGE_ACTIONS)->max('id');
        $lastEvent = DB::table('kitchen_events')->max('id');

        $alertKey = implode('|', [$batches->max_id, $batches->confirmed, $items->cancelled, $lastChange]);
        $state = implode('|', [$alertKey, $batches->updated, $items->updated, $lastEvent]);

        $missed = [];
        if ($sinceBatchId !== null) {
            $missed = DB::table('order_batches')->where('status', 'confirmed')->where('id', '>', $sinceBatchId)
                ->orderBy('id')->limit(200)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        return [
            'state' => md5($state),
            'alert' => md5($alertKey),
            'last_batch_id' => (int) ($batches->max_id ?? 0),
            'missed_batch_ids' => $missed,
            'server_time' => now()->toIso8601String(),
        ];
    }

    /**
     * Every line of a confirmed batch of an open order that the bar still has to make or hand over.
     *
     * @return Collection<int, object>
     */
    public function activeItems(): Collection
    {
        $rows = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'confirmed')
            ->where('o.status', 'open')
            ->whereIn('i.status', ['pending', 'preparing', 'ready'])
            ->select(
                'i.*',
                'b.order_id',
                'b.confirmed_at',
                'b.created_at as batch_created_at',
                'o.channel',
                'o.source',
                'o.pickup_number',
                'o.order_code',
                't.name as table_name',
                'p.station_code as product_station_code'
            )
            ->orderBy('b.confirmed_at')->orderBy('b.id')->orderBy('i.id')
            ->get();

        if ($rows->isEmpty()) {
            return $rows;
        }

        $firstBatchIds = DB::table('order_batches')->where('status', 'confirmed')
            ->whereIn('order_id', $rows->pluck('order_id')->unique())
            ->groupBy('order_id')->selectRaw('order_id, min(id) as first_id')->pluck('first_id', 'order_id');
        $stationSla = DB::table('kitchen_stations')->where('active', true)->pluck('sla_minutes', 'code');
        $recipeSla = DB::table('product_recipes')->whereIn('product_id', $rows->pluck('product_id')->unique())
            ->whereNotNull('sla_seconds')->groupBy('product_id')->selectRaw('product_id, max(sla_seconds) as sla')->pluck('sla', 'product_id');
        $openIssues = $this->openIssues($rows->pluck('id')->all());
        $defaultSla = max(1, ShopSettings::int('kds_warn_minutes')) * 60;

        return $rows->map(function (object $item) use ($firstBatchIds, $stationSla, $recipeSla, $openIssues, $defaultSla): object {
            $item->station = $item->station_code ?: ($item->product_station_code ?: null);
            $item->place = self::placeLabel($item);
            $item->is_add_on = (int) ($firstBatchIds[$item->order_id] ?? $item->order_batch_id) !== (int) $item->order_batch_id;
            $item->remaining_quantity = in_array($item->status, ['pending', 'preparing'], true) ? (int) $item->quantity : 0;
            $item->options_label = OrderItems::optionsLabel($item->options_snapshot ?? null);
            $item->topping_names = collect(json_decode((string) ($item->toppings_snapshot ?? '[]'), true) ?: [])
                ->map(fn ($topping): string => is_array($topping) ? (string) ($topping['name'] ?? '') : (string) $topping)
                ->filter()->values()->all();

            $sla = (int) ($recipeSla[$item->product_id] ?? 0);
            if ($sla <= 0 && $item->station && isset($stationSla[$item->station])) {
                $sla = (int) $stationSla[$item->station] * 60;
            }
            $item->sla_seconds = $sla > 0 ? $sla : $defaultSla;

            $since = $item->status === 'preparing'
                ? ($item->reprepare_at && $item->reprepare_at > ($item->started_at ?? '') ? $item->reprepare_at : $item->started_at)
                : ($item->confirmed_at ?? $item->batch_created_at);
            $item->elapsed_seconds = $since ? max(0, (int) Carbon::parse($since)->diffInSeconds(now())) : 0;
            $item->is_overdue = $item->status !== 'ready' && $item->elapsed_seconds > $item->sla_seconds;
            $item->open_issue = $openIssues[$item->id] ?? null;

            return $item;
        });
    }

    /**
     * C01.04: table name, otherwise pickup number or channel so a ticket without a table is still identifiable.
     */
    public static function placeLabel(object $row): string
    {
        $code = ! empty($row->order_code) ? ' · '.$row->order_code : '';
        if (! empty($row->table_name)) {
            return TableGroup::label($row->table_name).$code;
        }
        if (($row->channel ?? null) === 'takeaway' && ! empty($row->pickup_number)) {
            return 'Mang đi #'.$row->pickup_number.$code;
        }
        $channel = match ($row->channel ?? null) {
            'delivery' => 'Giao hàng',
            'takeaway' => 'Mang đi',
            default => ($row->source ?? null) === 'web' ? 'Đặt online' : 'Tại quầy',
        };

        return $channel.' · Đơn #'.($row->order_id ?? '?').$code;
    }

    /**
     * @param  Collection<int, object>  $lines
     */
    private function ticket(Collection $lines): object
    {
        $first = $lines->first();
        $confirmedAt = $first->confirmed_at ?? $first->batch_created_at;

        return (object) [
            'batch_id' => (int) $first->order_batch_id,
            'order_id' => (int) $first->order_id,
            'place' => $first->place,
            'channel' => $first->channel,
            'is_add_on' => (bool) $first->is_add_on,
            'confirmed_at' => $confirmedAt,
            'confirmed_ts' => $confirmedAt ? Carbon::parse($confirmedAt)->getTimestamp() : 0,
            'priority' => (int) $lines->max('priority'),
            'is_overdue' => $lines->contains('is_overdue', true),
            'items' => $lines->values(),
        ];
    }

    /**
     * C01.17: lines cancelled in the last minutes, with whether they had already been started (waste, no stock return).
     *
     * @return Collection<int, object>
     */
    public function recentlyCancelled(): Collection
    {
        $rows = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'confirmed')
            ->where('i.status', 'cancelled')
            ->where('i.cancelled_at', '>=', now()->subMinutes(self::CANCELLED_VISIBLE_MINUTES))
            ->select('i.*', 'b.order_id', 'o.channel', 'o.source', 'o.pickup_number', 'o.order_code', 't.name as table_name')
            ->orderByDesc('i.cancelled_at')
            ->get();
        $wasted = DB::table('waste_classifications')->whereIn('order_item_id', $rows->pluck('id'))->pluck('order_item_id')->unique()->flip();

        return $rows->map(function (object $item) use ($wasted): object {
            $item->place = self::placeLabel($item);
            $item->after_prep = $wasted->has($item->id) || ! empty($item->started_at);

            return $item;
        });
    }

    /**
     * C01.16: change notices on active lines that no barista has acknowledged yet.
     *
     * @return Collection<int, object>
     */
    public function pendingChanges(): Collection
    {
        $acknowledged = DB::table('kitchen_events')->where('event_type', 'change_ack')->pluck('reason')
            ->map(fn ($reason): string => (string) $reason)->flip();

        return DB::table('order_status_histories as h')
            ->join('order_items as i', 'i.id', '=', 'h.order_item_id')
            ->whereIn('h.action', self::CHANGE_ACTIONS)
            ->where('h.created_at', '>=', now()->subDay())
            ->select('h.*', 'i.name_snapshot', 'i.quantity', 'i.note as item_note', 'i.status as item_status')
            ->orderBy('h.id')
            ->get()
            ->reject(fn (object $change): bool => $acknowledged->has(self::changeAckReason((int) $change->id)))
            ->map(function (object $change): object {
                $snapshot = json_decode((string) ($change->snapshot ?? '{}'), true) ?: [];
                $change->delta = self::describeDelta($snapshot, $change);

                return $change;
            })
            ->values();
    }

    public static function changeAckReason(int $historyId): string
    {
        return 'history#'.$historyId;
    }

    /**
     * Human-readable "field: before → after" list from an order history snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function describeDelta(array $snapshot, object $change): string
    {
        $parts = [];
        $changes = is_array($snapshot['changes'] ?? null) ? $snapshot['changes'] : [];
        foreach ($changes as $field => $diff) {
            if (is_array($diff) && (array_key_exists('from', $diff) || array_key_exists('to', $diff))) {
                $parts[] = $field.': '.self::scalar($diff['from'] ?? null).' → '.self::scalar($diff['to'] ?? null);
            }
        }
        if ($parts === [] && ($change->from_status || $change->to_status)) {
            $parts[] = self::scalar($change->from_status).' → '.self::scalar($change->to_status);
        }
        if ($parts === [] && $change->reason) {
            $parts[] = (string) $change->reason;
        }

        return $parts === [] ? 'Món đã được thay đổi' : implode('; ', $parts);
    }

    private static function scalar(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Latest unresolved incident per item (an `issue_resolved` event closes earlier incidents).
     *
     * @param  list<int>  $itemIds
     * @return array<int, object>
     */
    public function openIssues(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $events = DB::table('kitchen_events')->whereIn('order_item_id', $itemIds)
            ->whereIn('event_type', [...self::ISSUE_EVENTS, 'issue_resolved'])
            ->orderBy('id')->get();
        $open = [];
        foreach ($events as $event) {
            if ($event->event_type === 'issue_resolved') {
                unset($open[$event->order_item_id]);

                continue;
            }
            $open[$event->order_item_id] = $event;
        }

        return $open;
    }
}
