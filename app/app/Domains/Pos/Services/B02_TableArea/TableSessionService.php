<?php

namespace App\Domains\Pos\Services\B02_TableArea;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\OutboxService;
use App\Domains\Shared\RbacService;
use App\Support\OrderLedger;
use App\Support\TableGroup;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Atomic table session lifecycle: open, transfer, join/merge, split, bill view, history, and close (SRS B02.11..B02.14, B02.16, B02.21..B02.23).
 */
final class TableSessionService
{
    public function __construct(
        private readonly TableManagementService $tableManagement
    ) {}

    /**
     * B02.11 — Open a single active session for a table atomically with idempotency protection.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function openSession(int $tableId, array $data, int $branchId, ?string $idempotencyKey = null): array
    {
        $key = $this->resolveKey($idempotencyKey);
        $guestsCount = isset($data['guests_count']) && $data['guests_count'] !== '' ? (int) $data['guests_count'] : 1;
        $allowOverCapacity = (bool) ($data['allow_over_capacity'] ?? false);
        $payload = [
            'table_id' => $tableId,
            'guests_count' => $guestsCount,
            'allow_over_capacity' => $allowOverCapacity,
        ];

        return IdempotencyService::run('b02.session.open', $key, $payload, function () use ($tableId, $guestsCount, $allowOverCapacity, $branchId): array {
            $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            abort_unless((bool) $table->active, 409, 'Bàn đang ngừng sử dụng.');
            abort_if($table->locked_at !== null, 409, 'Bàn đang bị khóa bảo trì: '.($table->lock_reason ?: 'Không rõ lý do'));
            abort_if(
                DB::table('table_sessions')->where('cafe_table_id', $tableId)->whereNull('closed_at')->exists(),
                409,
                'Bàn đang có phiên phục vụ mở.'
            );
            abort_if(TableGroup::isJoined($tableId), 409, 'Bàn đang ghép với bàn khác.');
            abort_if(
                $table->capacity !== null && $guestsCount > (int) $table->capacity && ! $allowOverCapacity,
                422,
                'Số khách ('.$guestsCount.') vượt quá sức chứa của bàn ('.$table->capacity.' chỗ).'
            );

            $actorId = Auth::guard('web')->id();
            $sessionToken = Str::random(48);
            $sessionId = DB::table('table_sessions')->insertGetId([
                'cafe_table_id' => $tableId,
                'opened_by' => $actorId,
                'session_token' => $sessionToken,
                'guests_count' => $guestsCount,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $orderCode = DocumentSequenceService::next('ORD', $resolvedBranch);
            $orderId = DB::table('orders')->insertGetId([
                'order_code' => $orderCode,
                'branch_id' => $resolvedBranch,
                'table_session_id' => $sessionId,
                'waiter_id' => $actorId,
                'channel' => 'dine_in',
                'source' => 'pos',
                'status' => 'open',
                'is_demo' => (bool) $table->is_demo,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'b02.session.opened',
                'table_session',
                $sessionId,
                ['cafe_table_id' => $tableId, 'order_id' => $orderId, 'guests_count' => $guestsCount],
                branchId: $resolvedBranch
            );
            OutboxService::publish('table.session_opened', 'table_session', $sessionId, [
                'table_id' => $tableId,
                'order_id' => $orderId,
            ], $resolvedBranch);

            return [
                'resource_type' => 'table_session',
                'resource_id' => $sessionId,
                'status_code' => 200,
                'session_id' => $sessionId,
                'order_id' => $orderId,
                'table_id' => $tableId,
            ];
        });
    }

    /**
     * B02.12 — Transfer an active session from table A to free table B and revoke the old session QR token.
     *
     * @return array<string, mixed>
     */
    public function transferTable(int $fromTableId, int $toTableId, int $branchId, ?string $idempotencyKey = null): array
    {
        abort_if($fromTableId === $toTableId, 422, 'Vui lòng chọn bàn đích khác bàn nguồn.');
        $key = $this->resolveKey($idempotencyKey);

        return IdempotencyService::run(
            'b02.table.transfer',
            $key,
            ['from_table_id' => $fromTableId, 'to_table_id' => $toTableId],
            function () use ($fromTableId, $toTableId, $branchId): array {
                $tables = DB::table('cafe_tables')
                    ->whereIn('id', [$fromTableId, $toTableId])
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                abort_unless($tables->has($fromTableId) && $tables->has($toTableId), 404, 'Không tìm thấy bàn nguồn hoặc bàn đích.');
                $source = $tables->get($fromTableId);
                $target = $tables->get($toTableId);

                $sourceBranch = (int) ($source->branch_id ?? $branchId);
                $targetBranch = (int) ($target->branch_id ?? $branchId);
                RbacService::requireBranchAccess($sourceBranch);
                RbacService::requireBranchAccess($targetBranch);
                abort_unless($sourceBranch === $targetBranch, 409, 'Không thể chuyển bàn khác chi nhánh.');
                abort_unless((bool) $source->is_demo === (bool) $target->is_demo, 409, 'Không thể chuyển giữa bàn mẫu và bàn thật.');

                abort_unless((bool) $target->active, 409, 'Bàn đích đang ngừng sử dụng.');
                abort_if($target->locked_at !== null, 409, 'Bàn đích đang bị khóa bảo trì.');

                $sourceSession = DB::table('table_sessions')
                    ->where('cafe_table_id', $fromTableId)
                    ->whereNull('closed_at')
                    ->lockForUpdate()
                    ->first();
                abort_unless($sourceSession, 409, 'Bàn nguồn không có phiên đang mở.');

                $targetHasSession = DB::table('table_sessions')
                    ->where('cafe_table_id', $toTableId)
                    ->whereNull('closed_at')
                    ->lockForUpdate()
                    ->exists();
                abort_if($targetHasSession, 409, 'Bàn đích đang có khách phục vụ. Hãy dùng chức năng Gộp bàn nếu muốn gộp.');
                abort_if(TableGroup::isJoined($toTableId), 409, 'Bàn đích đang ghép với bàn khác.');

                // Rotate session_token so any QR session link issued before transfer is revoked immediately.
                $newSessionToken = Str::random(48);
                DB::table('table_sessions')->where('id', $sourceSession->id)->update([
                    'cafe_table_id' => $toTableId,
                    'session_token' => $newSessionToken,
                    'updated_at' => now(),
                ]);

                DB::table('service_requests')
                    ->where('table_session_id', $sourceSession->id)
                    ->where('status', 'open')
                    ->update(['cafe_table_id' => $toTableId, 'updated_at' => now()]);

                DB::table('reservations')
                    ->where('table_session_id', $sourceSession->id)
                    ->update(['cafe_table_id' => $toTableId, 'updated_at' => now()]);

                AuditService::record(
                    'b02.table.transferred',
                    'table_session',
                    (int) $sourceSession->id,
                    [
                        'from_table_id' => $fromTableId,
                        'to_table_id' => $toTableId,
                        'session_token_rotated' => true,
                    ],
                    branchId: $sourceBranch
                );
                OutboxService::publish('table.transferred', 'table_session', (int) $sourceSession->id, [
                    'from_table_id' => $fromTableId,
                    'to_table_id' => $toTableId,
                ], $sourceBranch);

                return [
                    'resource_type' => 'table_session',
                    'resource_id' => (int) $sourceSession->id,
                    'status_code' => 200,
                    'from_table_id' => $fromTableId,
                    'to_table_id' => $toTableId,
                    'from_table_name' => $source->name,
                    'to_table_name' => $target->name,
                    'session_id' => (int) $sourceSession->id,
                ];
            }
        );
    }

    /**
     * B02.13 (join) — Attach free tables to a host table's open session so they share one bill.
     *
     * @param  array<int, int|string>  $tableIds
     * @return array<string, mixed>
     */
    public function joinTables(int $hostTableId, array $tableIds, int $branchId, ?string $idempotencyKey = null): array
    {
        $cleanIds = collect($tableIds)->map(fn ($v) => (int) $v)->unique()->reject(fn ($id) => $id <= 0)->values()->all();
        abort_if($cleanIds === [], 422, 'Vui lòng chọn ít nhất một bàn để ghép.');
        $key = $this->resolveKey($idempotencyKey);

        return IdempotencyService::run(
            'b02.table.join',
            $key,
            ['host_table_id' => $hostTableId, 'table_ids' => $cleanIds],
            function () use ($hostTableId, $cleanIds, $branchId): array {
                $resolvedHostId = TableGroup::hostTableId($hostTableId);
                $targetIds = array_values(array_diff($cleanIds, [$resolvedHostId]));
                abort_if($targetIds === [], 422, 'Hãy chọn bàn khác bàn chính để ghép.');

                $allIds = array_values(array_unique(array_merge([$resolvedHostId], $targetIds)));
                sort($allIds);

                $tables = DB::table('cafe_tables')
                    ->whereIn('id', $allIds)
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                abort_unless($tables->count() === count($allIds), 404, 'Có bàn không tồn tại.');
                $host = $tables->get($resolvedHostId);
                $hostBranch = (int) ($host->branch_id ?? $branchId);
                RbacService::requireBranchAccess($hostBranch);
                abort_unless((bool) $host->active && $host->locked_at === null, 409, 'Bàn chính không sẵn sàng phục vụ.');

                $session = TableGroup::openSessionFor($resolvedHostId, true);
                if (! $session) {
                    $actorId = Auth::guard('web')->id();
                    $sessionId = DB::table('table_sessions')->insertGetId([
                        'cafe_table_id' => $resolvedHostId,
                        'opened_by' => $actorId,
                        'session_token' => Str::random(48),
                        'guests_count' => 1,
                        'status' => 'active',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('orders')->insert([
                        'order_code' => DocumentSequenceService::next('ORD', $hostBranch),
                        'branch_id' => $hostBranch,
                        'table_session_id' => $sessionId,
                        'waiter_id' => $actorId,
                        'channel' => 'dine_in',
                        'source' => 'pos',
                        'status' => 'open',
                        'is_demo' => (bool) $host->is_demo,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $session = DB::table('table_sessions')->find($sessionId);
                }

                foreach ($targetIds as $tid) {
                    $candidate = $tables->get($tid);
                    $candidateBranch = (int) ($candidate->branch_id ?? $branchId);
                    abort_unless($candidateBranch === $hostBranch, 409, 'Không thể ghép bàn khác chi nhánh.');
                    abort_unless((bool) $candidate->active && $candidate->locked_at === null, 409, $candidate->name.' đang tạm ngừng hoặc khóa.');
                    abort_unless((bool) $candidate->is_demo === (bool) $host->is_demo, 409, 'Không thể ghép bàn mẫu với bàn thật.');
                    abort_if(
                        DB::table('table_sessions')->where('cafe_table_id', $tid)->whereNull('closed_at')->exists(),
                        409,
                        $candidate->name.' đang có khách. Hãy dùng Gộp bàn để gộp hai phiên.'
                    );
                    abort_if(
                        (int) $candidate->joined_session_id !== (int) $session->id && TableGroup::isJoined($tid),
                        409,
                        $candidate->name.' đang ghép với bàn khác.'
                    );
                }

                DB::table('cafe_tables')->whereIn('id', $targetIds)->update([
                    'joined_session_id' => $session->id,
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    'b02.table.joined',
                    'table_session',
                    (int) $session->id,
                    ['host_table_id' => $resolvedHostId, 'joined_table_ids' => $targetIds],
                    branchId: $hostBranch
                );
                OutboxService::publish('table.joined', 'table_session', (int) $session->id, [
                    'host_table_id' => $resolvedHostId,
                    'joined_table_ids' => $targetIds,
                ], $hostBranch);

                return [
                    'resource_type' => 'table_session',
                    'resource_id' => (int) $session->id,
                    'status_code' => 200,
                    'host_table_id' => $resolvedHostId,
                    'joined_table_ids' => $targetIds,
                    'session_id' => (int) $session->id,
                ];
            }
        );
    }

    /**
     * B02.13 (merge) — Merge two serving tables' sessions and orders atomically while preserving money totals.
     *
     * @return array<string, mixed>
     */
    public function mergeTables(int $sourceTableId, int $targetTableId, int $branchId, bool $keepJoined = false, ?string $idempotencyKey = null): array
    {
        abort_if($sourceTableId === $targetTableId, 422, 'Vui lòng chọn hai bàn khác nhau để gộp.');
        $key = $this->resolveKey($idempotencyKey);

        return IdempotencyService::run(
            'b02.table.merge',
            $key,
            ['source_table_id' => $sourceTableId, 'target_table_id' => $targetTableId, 'keep_joined' => $keepJoined],
            function () use ($sourceTableId, $targetTableId, $branchId, $keepJoined): array {
                $tables = DB::table('cafe_tables')
                    ->whereIn('id', [$sourceTableId, $targetTableId])
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                abort_unless($tables->has($sourceTableId) && $tables->has($targetTableId), 404, 'Không tìm thấy bàn cần gộp.');
                $source = $tables->get($sourceTableId);
                $target = $tables->get($targetTableId);

                $sourceBranch = (int) ($source->branch_id ?? $branchId);
                $targetBranch = (int) ($target->branch_id ?? $branchId);
                RbacService::requireBranchAccess($sourceBranch);
                abort_unless($sourceBranch === $targetBranch, 409, 'Không thể gộp bàn khác chi nhánh.');
                abort_unless((bool) $source->is_demo === (bool) $target->is_demo, 409, 'Không thể gộp bàn mẫu với bàn thật.');

                $sourceSession = DB::table('table_sessions')->where('cafe_table_id', $sourceTableId)->whereNull('closed_at')->lockForUpdate()->first();
                $targetSession = DB::table('table_sessions')->where('cafe_table_id', $targetTableId)->whereNull('closed_at')->lockForUpdate()->first();
                abort_unless($sourceSession && $targetSession, 409, 'Cả hai bàn phải đang có phiên phục vụ mở.');

                $sourceOrder = DB::table('orders')->where('table_session_id', $sourceSession->id)->lockForUpdate()->first();
                $targetOrder = DB::table('orders')->where('table_session_id', $targetSession->id)->lockForUpdate()->first();
                abort_unless($sourceOrder && $targetOrder && $sourceOrder->status === 'open' && $targetOrder->status === 'open', 409, 'Chỉ gộp được hai đơn hàng đang mở.');

                abort_if(
                    (int) $sourceOrder->discount_amount > 0 || (int) $targetOrder->discount_amount > 0
                    || (int) ($sourceOrder->points_discount ?? 0) > 0 || (int) ($targetOrder->points_discount ?? 0) > 0
                    || (int) ($sourceOrder->member_card_discount ?? 0) > 0 || (int) ($targetOrder->member_card_discount ?? 0) > 0
                    || $sourceOrder->voucher_id !== null || $targetOrder->voucher_id !== null,
                    409,
                    'Hãy gỡ giảm giá/voucher của hai bàn trước khi gộp rồi áp dụng lại trên bàn đích.'
                );

                DB::table('order_batches')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
                DB::table('payments')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
                DB::table('refunds')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
                DB::table('order_status_histories')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);

                DB::table('orders')->where('id', $sourceOrder->id)->update([
                    'status' => 'merged',
                    'version' => (int) ($sourceOrder->version ?? 1) + 1,
                    'updated_at' => now(),
                ]);
                DB::table('orders')->where('id', $targetOrder->id)->update([
                    'version' => (int) ($targetOrder->version ?? 1) + 1,
                    'updated_at' => now(),
                ]);

                DB::table('table_sessions')->where('id', $sourceSession->id)->update([
                    'status' => 'closed',
                    'closed_by' => Auth::guard('web')->id(),
                    'closed_at' => now(),
                    'session_token' => null,
                    'updated_at' => now(),
                ]);

                TableGroup::moveJoined((int) $sourceSession->id, (int) $targetSession->id);
                if ($keepJoined) {
                    DB::table('cafe_tables')->where('id', $sourceTableId)->update([
                        'joined_session_id' => $targetSession->id,
                        'updated_at' => now(),
                    ]);
                }

                DB::table('service_requests')
                    ->where('table_session_id', $sourceSession->id)
                    ->where('status', 'open')
                    ->update(['cafe_table_id' => $targetTableId, 'table_session_id' => $targetSession->id, 'updated_at' => now()]);

                AuditService::record(
                    'b02.table.merged',
                    'order',
                    (int) $targetOrder->id,
                    [
                        'source_table_id' => $sourceTableId,
                        'target_table_id' => $targetTableId,
                        'from_order_id' => (int) $sourceOrder->id,
                        'into_order_id' => (int) $targetOrder->id,
                        'keep_joined' => $keepJoined,
                    ],
                    branchId: $sourceBranch
                );
                OutboxService::publish('table.merged', 'order', (int) $targetOrder->id, [
                    'from_order_id' => (int) $sourceOrder->id,
                    'into_order_id' => (int) $targetOrder->id,
                ], $sourceBranch);

                return [
                    'resource_type' => 'order',
                    'resource_id' => (int) $targetOrder->id,
                    'status_code' => 200,
                    'target_table_id' => $targetTableId,
                    'target_order_id' => (int) $targetOrder->id,
                    'merged_order_id' => (int) $sourceOrder->id,
                ];
            }
        );
    }

    /**
     * B02.14 (unjoin) — Detach a joined table back to free state.
     *
     * @return array<string, mixed>
     */
    public function unjoinTable(int $tableId, int $branchId, ?string $idempotencyKey = null): array
    {
        $key = $this->resolveKey($idempotencyKey);

        return IdempotencyService::run(
            'b02.table.unjoin',
            $key,
            ['table_id' => $tableId],
            function () use ($tableId, $branchId): array {
                $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
                abort_unless($table, 404, 'Không tìm thấy bàn.');
                $resolvedBranch = (int) ($table->branch_id ?? $branchId);
                RbacService::requireBranchAccess($resolvedBranch);
                abort_unless($table->joined_session_id !== null, 409, 'Bàn này hiện không ghép với bàn nào.');

                $hostTableId = (int) DB::table('table_sessions')->where('id', $table->joined_session_id)->value('cafe_table_id');
                $oldSessionId = (int) $table->joined_session_id;

                DB::table('cafe_tables')->where('id', $tableId)->update([
                    'joined_session_id' => null,
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    'b02.table.unjoined',
                    'cafe_table',
                    $tableId,
                    ['previous_session_id' => $oldSessionId, 'host_table_id' => $hostTableId],
                    branchId: $resolvedBranch
                );

                return [
                    'resource_type' => 'cafe_table',
                    'resource_id' => $tableId,
                    'status_code' => 200,
                    'table_id' => $tableId,
                    'host_table_id' => $hostTableId,
                ];
            }
        );
    }

    /**
     * B02.14 (split) — Split selected order items or quantities from a serving table onto a free table without duplicating value.
     *
     * @param  array<int, array{order_item_id: int, quantity?: int|null}>  $splitLines
     * @return array<string, mixed>
     */
    public function splitTable(int $sourceTableId, int $targetTableId, array $splitLines, int $branchId, ?string $idempotencyKey = null): array
    {
        abort_if($sourceTableId === $targetTableId, 422, 'Bàn tách sang phải khác bàn nguồn.');
        abort_if($splitLines === [], 422, 'Vui lòng chọn ít nhất một món để tách bàn.');
        $key = $this->resolveKey($idempotencyKey);

        return IdempotencyService::run(
            'b02.table.split',
            $key,
            ['source_table_id' => $sourceTableId, 'target_table_id' => $targetTableId, 'items' => $splitLines],
            function () use ($sourceTableId, $targetTableId, $splitLines, $branchId): array {
                $tables = DB::table('cafe_tables')
                    ->whereIn('id', [$sourceTableId, $targetTableId])
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                abort_unless($tables->has($sourceTableId) && $tables->has($targetTableId), 404, 'Không tìm thấy bàn nguồn hoặc bàn đích.');
                $source = $tables->get($sourceTableId);
                $target = $tables->get($targetTableId);

                $resolvedBranch = (int) ($source->branch_id ?? $branchId);
                RbacService::requireBranchAccess($resolvedBranch);
                abort_unless((int) ($target->branch_id ?? $branchId) === $resolvedBranch, 409, 'Không thể tách bàn khác chi nhánh.');
                abort_unless((bool) $source->is_demo === (bool) $target->is_demo, 409, 'Không thể tách giữa bàn mẫu và bàn thật.');
                abort_unless((bool) $target->active && $target->locked_at === null, 409, 'Bàn đích không sẵn sàng.');

                $sourceSession = DB::table('table_sessions')->where('cafe_table_id', $sourceTableId)->whereNull('closed_at')->lockForUpdate()->first();
                abort_unless($sourceSession, 409, 'Bàn nguồn không có phiên mở.');
                abort_if(DB::table('table_sessions')->where('cafe_table_id', $targetTableId)->whereNull('closed_at')->exists(), 409, 'Bàn đích đang có khách.');
                abort_if(TableGroup::isJoined($targetTableId), 409, 'Bàn đích đang ghép với bàn khác.');

                $sourceOrder = DB::table('orders')->where('table_session_id', $sourceSession->id)->lockForUpdate()->first();
                abort_unless($sourceOrder && $sourceOrder->status === 'open', 409, 'Đơn nguồn không ở trạng thái mở.');
                abort_if(
                    (int) $sourceOrder->discount_amount > 0 || (int) ($sourceOrder->points_discount ?? 0) > 0 || (int) ($sourceOrder->member_card_discount ?? 0) > 0 || $sourceOrder->voucher_id !== null,
                    409,
                    'Hãy gỡ giảm giá/voucher trước khi tách bàn để tránh sai lệch phân bổ.'
                );

                $confirmedBatchIds = DB::table('order_batches')
                    ->where('order_id', $sourceOrder->id)
                    ->where('status', 'confirmed')
                    ->pluck('id');

                $sourceItems = DB::table('order_items')
                    ->whereIn('order_batch_id', $confirmedBatchIds)
                    ->where('status', '!=', 'cancelled')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $requestedByItem = [];
                foreach ($splitLines as $line) {
                    $itemId = (int) $line['order_item_id'];
                    $item = $sourceItems->get($itemId);
                    abort_unless($item, 422, 'Món được chọn không thuộc đơn hàng đang mở của bàn.');
                    $qty = isset($line['quantity']) && $line['quantity'] !== null ? (int) $line['quantity'] : (int) $item->quantity;
                    abort_if($qty < 1 || $qty > (int) $item->quantity, 422, 'Số lượng tách không hợp lệ cho món '.$item->name_snapshot.'.');
                    $requestedByItem[$itemId] = ($requestedByItem[$itemId] ?? 0) + $qty;
                    abort_if($requestedByItem[$itemId] > (int) $item->quantity, 422, 'Tổng số lượng tách vượt quá số lượng hiện có của món '.$item->name_snapshot.'.');
                }

                $totalRemainingAfterSplit = 0;
                foreach ($sourceItems as $item) {
                    $totalRemainingAfterSplit += ((int) $item->quantity - ($requestedByItem[$item->id] ?? 0));
                }
                abort_if($totalRemainingAfterSplit <= 0, 409, 'Không thể tách toàn bộ món. Hãy dùng chức năng Chuyển bàn.');

                $actorId = Auth::guard('web')->id();
                $newSessionId = DB::table('table_sessions')->insertGetId([
                    'cafe_table_id' => $targetTableId,
                    'opened_by' => $actorId,
                    'session_token' => Str::random(48),
                    'guests_count' => 1,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $newOrderId = DB::table('orders')->insertGetId([
                    'order_code' => DocumentSequenceService::next('ORD', $resolvedBranch),
                    'branch_id' => $resolvedBranch,
                    'table_session_id' => $newSessionId,
                    'waiter_id' => $actorId,
                    'channel' => 'dine_in',
                    'source' => 'pos',
                    'status' => 'open',
                    'is_demo' => (bool) $target->is_demo,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $newBatchId = DB::table('order_batches')->insertGetId([
                    'order_id' => $newOrderId,
                    'request_key' => 'split-'.(string) Str::uuid(),
                    'receipt_token' => Str::random(48),
                    'source' => 'pos',
                    'status' => 'confirmed',
                    'confirmed_by' => $actorId,
                    'confirmed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($requestedByItem as $itemId => $splitQty) {
                    $item = $sourceItems->get($itemId);
                    if ($splitQty === (int) $item->quantity) {
                        DB::table('order_items')->where('id', $itemId)->update([
                            'order_batch_id' => $newBatchId,
                            'updated_at' => now(),
                        ]);

                        continue;
                    }

                    $origQty = (int) $item->quantity;
                    $remainQty = $origQty - $splitQty;
                    $unitPrice = (int) $item->unit_price;
                    $splitTotal = $unitPrice * $splitQty;
                    $remainTotal = (int) $item->line_total - $splitTotal;

                    $origCogs = (int) ($item->cogs_amount ?? 0);
                    $splitCogs = $origCogs > 0 ? intdiv($origCogs * $splitQty, $origQty) : 0;
                    $remainCogs = $origCogs - $splitCogs;

                    DB::table('order_items')->where('id', $itemId)->update([
                        'quantity' => $remainQty,
                        'line_total' => $remainTotal,
                        'cogs_amount' => $remainCogs,
                        'updated_at' => now(),
                    ]);

                    $newItemId = DB::table('order_items')->insertGetId([
                        'order_batch_id' => $newBatchId,
                        'product_id' => $item->product_id,
                        'product_size_id' => $item->product_size_id,
                        'name_snapshot' => $item->name_snapshot,
                        'size_name_snapshot' => $item->size_name_snapshot,
                        'unit_price' => $unitPrice,
                        'quantity' => $splitQty,
                        'line_total' => $splitTotal,
                        'discount_allocated' => 0,
                        'topping_ids' => $item->topping_ids,
                        'toppings_snapshot' => $item->toppings_snapshot,
                        'option_value_ids' => $item->option_value_ids,
                        'options_snapshot' => $item->options_snapshot,
                        'recipe_version' => (int) ($item->recipe_version ?? 1),
                        'cogs_amount' => $splitCogs,
                        'note' => $item->note,
                        'status' => $item->status,
                        'station_code' => $item->station_code,
                        'priority' => (int) ($item->priority ?? 0),
                        'started_by' => $item->started_by,
                        'started_at' => $item->started_at,
                        'ready_at' => $item->ready_at,
                        'served_by' => $item->served_by,
                        'served_at' => $item->served_at,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    // Keep reserved stock quantities proportional to split quantities without double-reserving.
                    $reservations = DB::table('stock_reservations')
                        ->where('order_item_id', $itemId)
                        ->where('status', 'reserved')
                        ->lockForUpdate()
                        ->get();

                    foreach ($reservations as $res) {
                        $splitMilli = intdiv((int) $res->quantity_milli * $splitQty, $origQty);
                        $remainMilli = (int) $res->quantity_milli - $splitMilli;
                        DB::table('stock_reservations')->where('id', $res->id)->update([
                            'quantity_milli' => $remainMilli,
                            'updated_at' => now(),
                        ]);
                        if ($splitMilli > 0) {
                            DB::table('stock_reservations')->insert([
                                'order_item_id' => $newItemId,
                                'ingredient_id' => $res->ingredient_id,
                                'quantity_milli' => $splitMilli,
                                'status' => 'reserved',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }

                DB::table('orders')->where('id', $sourceOrder->id)->update([
                    'version' => (int) ($sourceOrder->version ?? 1) + 1,
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    'b02.table.split',
                    'order',
                    $newOrderId,
                    [
                        'source_table_id' => $sourceTableId,
                        'target_table_id' => $targetTableId,
                        'source_order_id' => (int) $sourceOrder->id,
                        'target_order_id' => $newOrderId,
                        'items' => $requestedByItem,
                    ],
                    branchId: $resolvedBranch
                );
                OutboxService::publish('table.split', 'order', $newOrderId, [
                    'source_order_id' => (int) $sourceOrder->id,
                    'target_order_id' => $newOrderId,
                    'target_table_id' => $targetTableId,
                ], $resolvedBranch);

                return [
                    'resource_type' => 'order',
                    'resource_id' => $newOrderId,
                    'status_code' => 200,
                    'source_table_id' => $sourceTableId,
                    'target_table_id' => $targetTableId,
                    'new_session_id' => $newSessionId,
                    'new_order_id' => $newOrderId,
                ];
            }
        );
    }

    /**
     * B02.16, B02.20, B02.21, B02.22 — Fetch table detail, current bill breakdown, candidate tables, and recent history.
     *
     * @return array<string, mixed>
     */
    public function getTableDetail(int $tableId, int $branchId): array
    {
        $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->first();
        abort_unless($table, 404, 'Không tìm thấy bàn.');
        $resolvedBranch = (int) ($table->branch_id ?? $branchId);
        RbacService::requireBranchAccess($resolvedBranch);

        $area = $table->area_id ? DB::table('areas')->find($table->area_id) : null;
        $table->area_name = $area?->name ?? $table->area;
        $table->floor = $area?->floor;

        $session = DB::table('table_sessions')->where('cafe_table_id', $tableId)->whereNull('closed_at')->first();
        $joinedToHost = null;
        if (! $session && $table->joined_session_id) {
            $hostSession = DB::table('table_sessions')->where('id', $table->joined_session_id)->whereNull('closed_at')->first();
            if ($hostSession) {
                $joinedToHost = DB::table('cafe_tables')->find($hostSession->cafe_table_id);
            }
        }

        $order = $session ? DB::table('orders')->where('table_session_id', $session->id)->first() : null;
        $orderContext = $order ? OrderLedger::context($order) : null;
        $summary = $order ? MoneyService::summarizeOrder($order) : null;

        $usingMinutes = $session ? max(0, (int) Carbon::parse($session->created_at)->diffInMinutes(now())) : 0;
        $usingDurationLabel = $session ? $this->tableManagement->formatDuration($usingMinutes) : null;

        $joinedTables = $session ? TableGroup::joinedTo((int) $session->id) : collect();

        $openSessionIds = DB::table('table_sessions')->whereNull('closed_at')->pluck('id');
        $otherTables = DB::table('cafe_tables as t')
            ->leftJoin('table_sessions as s', fn ($join) => $join->on('s.cafe_table_id', '=', 't.id')->whereNull('s.closed_at'))
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->where('t.id', '!=', $tableId)
            ->where('t.active', true)
            ->whereNull('t.locked_at')
            ->whereNull('t.deleted_at')
            ->where('t.is_demo', (bool) $table->is_demo)
            ->where(fn ($q) => $q->where('t.branch_id', $resolvedBranch)->orWhereNull('t.branch_id'))
            ->select('t.id', 't.code', 't.name', 't.capacity', 't.joined_session_id', 's.id as session_id', 'a.name as area_name')
            ->orderByRaw('a.sort_order is null')
            ->orderBy('a.sort_order')
            ->orderBy('t.name')
            ->get();

        $freeTables = $otherTables->filter(fn ($t) => ! $t->session_id && ! $openSessionIds->contains($t->joined_session_id))->values();
        $servingTables = $otherTables->whereNotNull('session_id')->values();

        $upcomingReservations = DB::table('reservations')
            ->where(fn ($q) => $q->where('branch_id', $resolvedBranch)->orWhereNull('branch_id'))
            ->whereIn('status', ['pending', 'confirmed'])
            ->where('reserved_at', '>=', now()->subMinutes(30))
            ->orderBy('reserved_at')
            ->limit(20)
            ->get();

        $tableReservations = $upcomingReservations->where('cafe_table_id', $tableId)->values();

        $splittableItems = $orderContext
            ? $orderContext['batches']->where('status', 'confirmed')
                ->flatMap(fn ($b) => $orderContext['items'][$b->id] ?? collect())
                ->where('status', '!=', 'cancelled')
                ->values()
            : collect();

        $recentSessions = DB::table('table_sessions as s')
            ->leftJoin('orders as o', 'o.table_session_id', '=', 's.id')
            ->leftJoin('users as ou', 'ou.id', '=', 's.opened_by')
            ->leftJoin('users as cu', 'cu.id', '=', 's.closed_by')
            ->where('s.cafe_table_id', $tableId)
            ->select(
                's.*',
                'o.id as order_id',
                'o.order_code',
                'o.status as order_status',
                'ou.name as opened_by_name',
                'cu.name as closed_by_name'
            )
            ->orderByDesc('s.id')
            ->limit(10)
            ->get()
            ->map(function (object $row): object {
                $end = $row->closed_at ? Carbon::parse($row->closed_at) : now();
                $row->duration_minutes = max(0, (int) Carbon::parse($row->created_at)->diffInMinutes($end));
                $row->duration_label = $this->tableManagement->formatDuration($row->duration_minutes);
                $row->money = $row->order_id ? MoneyService::summarizeOrder((int) $row->order_id) : null;

                return $row;
            });

        return [
            'table' => $table,
            'branchId' => $resolvedBranch,
            'session' => $session,
            'joinedToHost' => $joinedToHost,
            'order' => $order,
            'context' => $orderContext,
            'summary' => $summary,
            'usingMinutes' => $usingMinutes,
            'usingDurationLabel' => $usingDurationLabel,
            'joinedTables' => $joinedTables,
            'freeTables' => $freeTables,
            'servingTables' => $servingTables,
            'splittableItems' => $splittableItems,
            'tableReservations' => $tableReservations,
            'upcomingReservations' => $upcomingReservations,
            'recentSessions' => $recentSessions,
        ];
    }

    /**
     * B02.22 — Paginated serving session history for a table.
     *
     * @return array<string, mixed>
     */
    public function getTableHistory(int $tableId, int $branchId, int $perPage = 15): array
    {
        $table = DB::table('cafe_tables')->where('id', $tableId)->first();
        abort_unless($table, 404, 'Không tìm thấy bàn.');
        $resolvedBranch = (int) ($table->branch_id ?? $branchId);
        RbacService::requireBranchAccess($resolvedBranch);

        /** @var LengthAwarePaginator $sessions */
        $sessions = DB::table('table_sessions as s')
            ->leftJoin('orders as o', 'o.table_session_id', '=', 's.id')
            ->leftJoin('users as ou', 'ou.id', '=', 's.opened_by')
            ->leftJoin('users as cu', 'cu.id', '=', 's.closed_by')
            ->where('s.cafe_table_id', $tableId)
            ->select(
                's.*',
                'o.id as order_id',
                'o.order_code',
                'o.status as order_status',
                'ou.name as opened_by_name',
                'cu.name as closed_by_name'
            )
            ->orderByDesc('s.id')
            ->paginate($perPage);

        $sessions->getCollection()->transform(function (object $row): object {
            $end = $row->closed_at ? Carbon::parse($row->closed_at) : now();
            $row->duration_minutes = max(0, (int) Carbon::parse($row->created_at)->diffInMinutes($end));
            $row->duration_label = $this->tableManagement->formatDuration($row->duration_minutes);
            $row->money = $row->order_id ? MoneyService::summarizeOrder((int) $row->order_id) : null;

            return $row;
        });

        return [
            'table' => $table,
            'sessions' => $sessions,
        ];
    }

    /**
     * B02.23 — Close a table session and release the table (and joined tables) only when items are settled and outstanding == 0 (or approved exception).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function closeSession(int $tableId, array $data, int $branchId, ?string $idempotencyKey = null): array
    {
        $approvedException = (bool) ($data['approved_exception'] ?? false);
        $exceptionReason = isset($data['exception_reason']) ? trim((string) $data['exception_reason']) : '';
        if ($approvedException) {
            RbacService::requireRoles(['owner', 'manager']);
            abort_if($exceptionReason === '', 422, 'Vui lòng nhập lý do duyệt ngoại lệ công nợ.');
        }

        $key = $this->resolveKey($idempotencyKey);
        $payload = [
            'table_id' => $tableId,
            'approved_exception' => $approvedException,
            'exception_reason' => $exceptionReason,
        ];

        return IdempotencyService::run('b02.session.close', $key, $payload, function () use ($tableId, $approvedException, $exceptionReason, $branchId): array {
            $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            $session = DB::table('table_sessions')
                ->where('cafe_table_id', $tableId)
                ->whereNull('closed_at')
                ->lockForUpdate()
                ->first();
            abort_unless($session, 409, 'Bàn hiện không có phiên phục vụ đang mở.');

            $order = DB::table('orders')->where('table_session_id', $session->id)->lockForUpdate()->first();
            if ($order) {
                abort_if(
                    DB::table('order_batches')->where('order_id', $order->id)->where('status', 'pending')->exists(),
                    409,
                    'Bàn còn lượt gọi món chờ xác nhận.'
                );

                $openItems = DB::table('order_items as i')
                    ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                    ->where('b.order_id', $order->id)
                    ->where('b.status', 'confirmed')
                    ->whereIn('i.status', ['pending', 'preparing', 'ready'])
                    ->exists();
                abort_if($openItems, 409, 'Bàn còn món chưa giao xong hoặc chưa hủy.');

                $summary = MoneyService::summarizeOrder($order);
                if ($summary['outstanding'] > 0) {
                    abort_unless(
                        $approvedException,
                        409,
                        'Bàn còn số dư chưa thanh toán ('.MoneyService::formatVnd($summary['outstanding']).'). Cần thu đủ tiền hoặc có phê duyệt ngoại lệ.'
                    );

                    DB::table('order_status_histories')->insert([
                        'order_id' => $order->id,
                        'actor_id' => Auth::guard('web')->id(),
                        'action' => 'table.closed_with_debt_exception',
                        'from_status' => $order->status,
                        'to_status' => $order->status,
                        'reason' => mb_substr($exceptionReason, 0, 255),
                        'snapshot' => json_encode(['outstanding' => $summary['outstanding']], JSON_UNESCAPED_UNICODE),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } elseif ($summary['subtotal'] === 0 && $summary['net_paid'] > 0) {
                    abort(409, 'Bàn còn tiền khách đã trả nhưng chưa hoàn tiền.');
                } else {
                    $completed = MoneyService::tryCompleteOrder((int) $order->id);
                    if (! $completed && $order->status === 'open') {
                        DB::table('orders')->where('id', $order->id)->update([
                            'status' => 'cancelled',
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            $actorId = Auth::guard('web')->id();
            DB::table('table_sessions')->where('id', $session->id)->update([
                'status' => 'closed',
                'closed_by' => $actorId,
                'closed_at' => now(),
                'session_token' => null,
                'updated_at' => now(),
            ]);

            OrderLedger::closeGuestRequests((int) $session->id);
            TableGroup::release((int) $session->id);

            AuditService::record(
                $approvedException ? 'b02.session.closed_with_debt_exception' : 'b02.session.closed',
                'table_session',
                (int) $session->id,
                [
                    'cafe_table_id' => $tableId,
                    'order_id' => $order?->id,
                    'approved_exception' => $approvedException,
                ],
                reason: $approvedException ? $exceptionReason : null,
                branchId: $resolvedBranch
            );
            OutboxService::publish('table.session_closed', 'table_session', (int) $session->id, [
                'table_id' => $tableId,
                'order_id' => $order?->id,
            ], $resolvedBranch);

            return [
                'resource_type' => 'table_session',
                'resource_id' => (int) $session->id,
                'status_code' => 200,
                'table_id' => $tableId,
                'session_id' => (int) $session->id,
            ];
        });
    }

    private function resolveKey(?string $idempotencyKey): string
    {
        $trimmed = trim((string) $idempotencyKey);

        return $trimmed !== '' ? $trimmed : (string) Str::uuid();
    }
}
