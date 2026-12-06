<?php

namespace App\Domains\Operations\Services\C01_Kds;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\OutboxService;
use App\Support\OrderLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * C01.10..C01.21: state changes of a line on the bar. Every change runs once per idempotency key inside a
 * transaction; starting a line consumes its reserved ingredients exactly once (BR-03), a remake consumes a
 * separate, idempotent extra quantity, and nothing here ever puts stock back.
 */
class KdsWorkflowService
{
    /**
     * C01.11: pending → preparing and consume the reserved ingredients.
     *
     * @return array<string, mixed>
     */
    public function start(int $itemId, string $key): array
    {
        return IdempotencyService::run('c01.item.start', $key, ['item_id' => $itemId], function () use ($itemId): array {
            $item = $this->lockActiveItem($itemId);
            abort_unless($item->status === 'pending', 409, 'Món này không còn ở trạng thái chờ pha.');
            $this->startLocked($item);

            return ['resource_type' => 'order_item', 'resource_id' => $itemId, 'status' => 'preparing', 'message' => 'Đã bắt đầu pha '.$item->name_snapshot.'.'];
        });
    }

    /**
     * Start every pending line of one confirmed batch at once.
     *
     * @return array<string, mixed>
     */
    public function startBatch(int $batchId, string $key): array
    {
        return IdempotencyService::run('c01.batch.start', $key, ['batch_id' => $batchId], function () use ($batchId): array {
            $this->lockConfirmedBatch($batchId);
            $items = DB::table('order_items')->where('order_batch_id', $batchId)->where('status', 'pending')->orderBy('id')->lockForUpdate()->get();
            abort_if($items->isEmpty(), 409, 'Không còn món nào chờ pha trong lượt này.');
            foreach ($items as $item) {
                $this->startLocked($this->lockActiveItem((int) $item->id));
            }

            return ['resource_type' => 'order_batch', 'resource_id' => $batchId, 'count' => $items->count(), 'message' => 'Đã bắt đầu pha '.$items->count().' món.'];
        });
    }

    /**
     * C01.12, C01.14: preparing → ready, store time and staff, notify service staff.
     *
     * @return array<string, mixed>
     */
    public function complete(int $itemId, string $key): array
    {
        return IdempotencyService::run('c01.item.ready', $key, ['item_id' => $itemId], function () use ($itemId): array {
            $item = $this->lockActiveItem($itemId);
            abort_unless($item->status === 'preparing', 409, 'Chỉ món đang pha mới được báo xong.');
            $this->completeLocked($item);

            return ['resource_type' => 'order_item', 'resource_id' => $itemId, 'status' => 'ready', 'message' => 'Đã pha xong '.$item->name_snapshot.'.'];
        });
    }

    /**
     * C01.13: finish only the lines of the batch that are still being prepared.
     *
     * @return array<string, mixed>
     */
    public function completeBatch(int $batchId, string $key): array
    {
        return IdempotencyService::run('c01.batch.ready', $key, ['batch_id' => $batchId], function () use ($batchId): array {
            $this->lockConfirmedBatch($batchId);
            $items = DB::table('order_items')->where('order_batch_id', $batchId)->where('status', 'preparing')->orderBy('id')->lockForUpdate()->get();
            abort_if($items->isEmpty(), 409, 'Không còn món nào đang pha trong lượt này.');
            foreach ($items as $item) {
                $this->completeLocked($this->lockActiveItem((int) $item->id));
            }

            return ['resource_type' => 'order_batch', 'resource_id' => $batchId, 'count' => $items->count(), 'message' => 'Đã pha xong '.$items->count().' món.'];
        });
    }

    /**
     * C01.15: ready → served with staff and time; completes the order when it is fully paid.
     *
     * @return array<string, mixed>
     */
    public function serve(int $itemId, string $key): array
    {
        return IdempotencyService::run('c01.item.serve', $key, ['item_id' => $itemId], function () use ($itemId): array {
            $item = $this->lockActiveItem($itemId);
            abort_unless($item->status === 'ready', 409, 'Chỉ món đã pha xong mới được xác nhận giao.');
            DB::table('order_items')->where('id', $itemId)->update([
                'status' => 'served', 'served_by' => Auth::id(), 'served_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($itemId, 'served', null, $this->secondsSince($item->ready_at));
            AuditService::record('kds.item.served', 'order_item', $itemId, ['order_id' => (int) $item->order_id]);
            $completed = OrderLedger::tryComplete((int) $item->order_id);

            return ['resource_type' => 'order_item', 'resource_id' => $itemId, 'status' => 'served', 'order_completed' => $completed, 'message' => 'Đã xác nhận giao '.$item->name_snapshot.'.'];
        });
    }

    /**
     * C01.21: remake a ready/served line. The extra ingredients are consumed once per idempotency key; the
     * original consumption is untouched. The acting user (who holds kitchen rights) is recorded as approver.
     *
     * @return array<string, mixed>
     */
    public function reprepare(int $itemId, string $reason, string $key): array
    {
        return IdempotencyService::run('c01.item.reprepare', $key, ['item_id' => $itemId, 'reason' => $reason], function () use ($itemId, $reason, $key): array {
            $item = $this->lockActiveItem($itemId);
            abort_unless(in_array($item->status, ['ready', 'served'], true), 409, 'Chỉ món đã pha xong hoặc đã giao mới được yêu cầu pha lại.');
            InventoryService::consumeReprepareForItem($itemId, $reason, 'c01-remake:'.$key);
            $count = (int) ($item->reprepare_count ?? 0) + 1;
            DB::table('order_items')->where('id', $itemId)->update([
                'status' => 'preparing',
                'reprepare_count' => $count,
                'reprepare_reason' => mb_substr($reason, 0, 255),
                'reprepare_at' => now(),
                'ready_at' => null,
                'served_by' => null,
                'served_at' => null,
                'updated_at' => now(),
            ]);
            $this->event($itemId, 'remake', $reason);
            AuditService::record('kds.item.remake', 'order_item', $itemId, [
                'reason' => $reason, 'previous_status' => $item->status, 'remake_no' => $count, 'approved_by' => Auth::id(),
            ], null, null, $reason);

            return ['resource_type' => 'order_item', 'resource_id' => $itemId, 'status' => 'preparing', 'remake_no' => $count, 'message' => 'Đã tạo phiếu pha lại và trừ kho bổ sung.'];
        });
    }

    /**
     * C01.18 (unable) and C01.19 (out of stock): open an incident on the line, notify managers (and the
     * warehouse for missing stock), optionally mark the dish sold out. The line keeps its status so a manager
     * decides to replace or cancel it through order management.
     *
     * @param  array{type: string, reason: string, ingredient_id?: int|null, mark_sold_out?: bool}  $data
     * @return array<string, mixed>
     */
    public function reportIssue(int $itemId, array $data, string $key): array
    {
        return IdempotencyService::run('c01.item.issue', $key, ['item_id' => $itemId] + $data, function () use ($itemId, $data): array {
            $item = $this->lockActiveItem($itemId);
            abort_unless(in_array($item->status, ['pending', 'preparing'], true), 409, 'Chỉ báo sự cố cho món chưa pha xong.');
            $type = $data['type'];
            $ingredient = ! empty($data['ingredient_id']) ? DB::table('ingredients')->find($data['ingredient_id']) : null;
            $reason = $data['reason'].($ingredient ? ' · Nguyên liệu: '.$ingredient->name : '');
            $this->event($itemId, $type, $reason);

            $soldOut = false;
            if ($type === 'out_of_stock' && ! empty($data['mark_sold_out'])) {
                $soldOut = DB::table('products')->where('id', $item->product_id)->where('available', true)
                    ->update(['available' => false, 'sold_out_reason' => mb_substr('Hết nguyên liệu: '.$data['reason'], 0, 255), 'updated_at' => now()]) > 0;
            }

            $title = $type === 'out_of_stock' ? 'Pha chế báo hết nguyên liệu' : 'Pha chế báo không thể làm món';
            $message = $item->quantity.' × '.$item->name_snapshot.' ('.KdsBoardService::placeLabel($item).'): '.$reason;
            $roles = $type === 'out_of_stock' ? ['owner', 'manager', 'warehouse'] : ['owner', 'manager'];
            $this->notifyRoles($roles, $title, $message, 'warning');
            OutboxService::publish('kds.item_issue', 'order_item', $itemId, [
                'type' => $type, 'order_id' => (int) $item->order_id, 'reason' => $reason, 'ingredient_id' => $ingredient?->id,
            ]);
            AuditService::record('kds.item.'.$type, 'order_item', $itemId, [
                'reason' => $data['reason'], 'ingredient_id' => $ingredient?->id, 'product_sold_out' => $soldOut,
            ], null, null, $data['reason']);

            return ['resource_type' => 'order_item', 'resource_id' => $itemId, 'product_sold_out' => $soldOut, 'message' => $title.'. Quản lý đã được thông báo.'];
        });
    }

    /**
     * A manager closes an incident after replacing or deciding on the line.
     */
    public function resolveIssue(int $itemId, string $note): void
    {
        DB::transaction(function () use ($itemId, $note): void {
            $this->lockItemAnyStatus($itemId);
            $open = (new KdsBoardService)->openIssues([$itemId]);
            abort_unless(isset($open[$itemId]), 409, 'Món này không có sự cố đang mở.');
            $this->event($itemId, 'issue_resolved', $note);
            AuditService::record('kds.item.issue_resolved', 'order_item', $itemId, ['note' => $note], null, null, $note);
        }, 3);
    }

    /**
     * C01.10: a manager changes a line's priority with a reason.
     */
    public function setPriority(int $itemId, int $priority, string $reason): void
    {
        DB::transaction(function () use ($itemId, $priority, $reason): void {
            $item = $this->lockActiveItem($itemId);
            abort_unless(in_array($item->status, ['pending', 'preparing'], true), 409, 'Chỉ đổi ưu tiên cho món chưa pha xong.');
            DB::table('order_items')->where('id', $itemId)->update(['priority' => $priority, 'updated_at' => now()]);
            $this->event($itemId, 'priority', 'Ưu tiên '.$item->priority.' → '.$priority.': '.$reason);
            AuditService::record('kds.item.priority', 'order_item', $itemId, ['reason' => $reason],
                ['priority' => (int) $item->priority], ['priority' => $priority], $reason);
        }, 3);
    }

    /**
     * C01.16: the barista confirms having read a change notice. Acknowledging twice is harmless.
     */
    public function acknowledgeChange(int $historyId): bool
    {
        return DB::transaction(function () use ($historyId): bool {
            $change = DB::table('order_status_histories')->where('id', $historyId)
                ->whereIn('action', KdsBoardService::CHANGE_ACTIONS)->whereNotNull('order_item_id')->lockForUpdate()->first();
            abort_unless($change, 404, 'Không tìm thấy thông báo thay đổi món.');
            $reason = KdsBoardService::changeAckReason($historyId);
            if (DB::table('kitchen_events')->where('event_type', 'change_ack')->where('reason', $reason)->exists()) {
                return false;
            }
            $this->event((int) $change->order_item_id, 'change_ack', $reason);

            return true;
        }, 3);
    }

    private function startLocked(object $item): void
    {
        DB::table('order_items')->where('id', $item->id)->update([
            'status' => 'preparing', 'started_by' => Auth::id(), 'started_at' => now(), 'updated_at' => now(),
        ]);
        InventoryService::consumeForItem((int) $item->id);
        $this->event((int) $item->id, 'start', null, $this->secondsSince($item->confirmed_at ?? $item->batch_created_at));
        AuditService::record('kds.item.started', 'order_item', (int) $item->id, ['order_batch_id' => (int) $item->order_batch_id]);
    }

    private function completeLocked(object $item): void
    {
        $since = $item->reprepare_at && $item->reprepare_at > ($item->started_at ?? '') ? $item->reprepare_at : $item->started_at;
        DB::table('order_items')->where('id', $item->id)->update(['status' => 'ready', 'ready_at' => now(), 'updated_at' => now()]);
        $this->event((int) $item->id, 'ready', null, $this->secondsSince($since));
        AuditService::record('kds.item.ready', 'order_item', (int) $item->id, ['order_batch_id' => (int) $item->order_batch_id]);

        $place = KdsBoardService::placeLabel($item);
        OutboxService::publish('kds.item_ready', 'order', (int) $item->order_id, [
            'order_item_id' => (int) $item->id, 'order_batch_id' => (int) $item->order_batch_id,
            'name' => $item->name_snapshot, 'quantity' => (int) $item->quantity, 'place' => $place,
        ]);
        if (! empty($item->waiter_id)) {
            DB::table('system_notifications')->insert([
                'user_id' => $item->waiter_id, 'title' => 'Món đã sẵn sàng',
                'message' => mb_substr($item->quantity.' × '.$item->name_snapshot.' · '.$place, 0, 500),
                'level' => 'info', 'link' => route('c01.index'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Lock a line of a confirmed batch of an open order, joined with the data the workflow needs.
     */
    private function lockActiveItem(int $itemId): object
    {
        $item = $this->lockItemAnyStatus($itemId);
        abort_unless($item->batch_status === 'confirmed', 409, 'Lượt gọi món này chưa được xác nhận.');
        abort_unless($item->order_status === 'open', 409, 'Đơn này đã đóng hoặc đã bị hủy.');
        abort_if($item->status === 'cancelled', 409, 'Món này đã bị hủy.');

        return $item;
    }

    private function lockItemAnyStatus(int $itemId): object
    {
        $item = DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('i.id', $itemId)
            ->select('i.*', 'b.order_id', 'b.status as batch_status', 'b.confirmed_at', 'b.created_at as batch_created_at',
                'o.status as order_status', 'o.channel', 'o.source', 'o.pickup_number', 'o.order_code', 'o.waiter_id', 't.name as table_name')
            ->lockForUpdate()
            ->first();
        abort_unless($item, 404, 'Không tìm thấy món.');

        return $item;
    }

    private function lockConfirmedBatch(int $batchId): object
    {
        $batch = DB::table('order_batches')->where('id', $batchId)->lockForUpdate()->first();
        abort_unless($batch, 404, 'Không tìm thấy lượt gọi món.');
        abort_unless($batch->status === 'confirmed', 409, 'Lượt gọi món này không còn ở màn pha chế.');

        return $batch;
    }

    private function event(int $itemId, string $type, ?string $reason = null, ?int $durationSeconds = null): void
    {
        DB::table('kitchen_events')->insert([
            'order_item_id' => $itemId,
            'actor_id' => Auth::id(),
            'event_type' => $type,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'duration_seconds' => $durationSeconds,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function secondsSince(?string $moment): ?int
    {
        return $moment ? max(0, (int) Carbon::parse($moment)->diffInSeconds(now())) : null;
    }

    /**
     * @param  list<string>  $roles
     */
    private function notifyRoles(array $roles, string $title, string $message, string $level): void
    {
        $userIds = DB::table('users')->whereIn('role', $roles)->where('active', true)->pluck('id')
            ->merge(DB::table('user_roles')->whereIn('role_code', $roles)->pluck('user_id'))
            ->unique()->values();
        $now = now();
        $rows = $userIds->map(fn ($userId): array => [
            'user_id' => $userId, 'title' => $title, 'message' => mb_substr($message, 0, 500), 'level' => $level,
            'link' => route('c01.index'), 'created_at' => $now, 'updated_at' => $now,
        ])->all();
        if ($rows !== []) {
            DB::table('system_notifications')->insert($rows);
        }
    }
}
