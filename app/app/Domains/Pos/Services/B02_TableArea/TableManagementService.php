<?php

namespace App\Domains\Pos\Services\B02_TableArea;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\OutboxService;
use App\Domains\Shared\RbacService;
use App\Support\TableGroup;
use App\Support\TableQrCard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Table catalog, capacity, floor map coordinates, locks, QR lifecycle, and reservation assignment (SRS B02.05..B02.10, B02.15..B02.20).
 */
final class TableManagementService
{
    public const RESERVATION_WINDOW_MINUTES = 120;

    /**
     * Status metadata in display priority order (B02.10).
     *
     * @var array<string, array{label: string, badge: string, icon: string}>
     */
    public const STATUS_META = [
        'free' => ['label' => 'Trống', 'badge' => 'bg-success-subtle text-success-emphasis', 'icon' => 'bi-check-circle'],
        'serving' => ['label' => 'Đang phục vụ', 'badge' => 'bg-warning-subtle text-warning-emphasis', 'icon' => 'bi-people-fill'],
        'pending_payment' => ['label' => 'Chờ thanh toán', 'badge' => 'bg-primary-subtle text-primary-emphasis', 'icon' => 'bi-receipt'],
        'reserved' => ['label' => 'Đặt trước', 'badge' => 'bg-info-subtle text-info-emphasis', 'icon' => 'bi-calendar-check'],
        'locked' => ['label' => 'Khóa', 'badge' => 'bg-danger-subtle text-danger-emphasis', 'icon' => 'bi-lock-fill'],
        'joined' => ['label' => 'Đang ghép bàn', 'badge' => 'bg-secondary-subtle text-secondary-emphasis', 'icon' => 'bi-link-45deg'],
        'inactive' => ['label' => 'Ngưng sử dụng', 'badge' => 'bg-light text-muted border', 'icon' => 'bi-slash-circle'],
    ];

    /**
     * Build live floor board with status, elapsed time, outstanding amount, and reservations (B02.10, B02.16, B02.20).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildBoard(int $branchId, array $filters = []): array
    {
        $areas = DB::table('areas')
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->orderByRaw('floor is null')
            ->orderBy('floor')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $tables = DB::table('cafe_tables as t')
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->leftJoin('table_sessions as s', fn ($join) => $join->on('s.cafe_table_id', '=', 't.id')->whereNull('s.closed_at'))
            ->leftJoin('orders as o', 'o.table_session_id', '=', 's.id')
            ->whereNull('t.deleted_at')
            ->where(fn ($q) => $q->where('t.branch_id', $branchId)->orWhereNull('t.branch_id'))
            ->select(
                't.*',
                'a.name as area_name',
                'a.code as area_code',
                'a.floor as area_floor',
                'a.active as area_active',
                's.id as session_id',
                's.status as session_status',
                's.guests_count',
                's.session_token',
                's.opened_by',
                's.created_at as session_started_at',
                'o.id as order_id',
                'o.order_code',
                'o.status as order_status'
            )
            ->orderByRaw('a.sort_order is null')
            ->orderBy('a.sort_order')
            ->orderBy('t.name')
            ->get();

        $sessionIds = $tables->pluck('session_id')->filter()->values();
        $orderIds = $tables->pluck('order_id')->filter()->values();

        $openRequests = $sessionIds->isNotEmpty()
            ? DB::table('service_requests')
                ->whereIn('table_session_id', $sessionIds)
                ->where('status', 'open')
                ->get(['id', 'table_session_id', 'cafe_table_id', 'type', 'created_at'])
                ->groupBy('table_session_id')
            : collect();

        $itemStats = $orderIds->isNotEmpty()
            ? DB::table('order_items as i')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->whereIn('b.order_id', $orderIds)
                ->where('b.status', 'confirmed')
                ->where('i.status', '!=', 'cancelled')
                ->selectRaw('b.order_id, COUNT(*) as active_count, SUM(CASE WHEN i.status = "served" THEN 1 ELSE 0 END) as served_count')
                ->groupBy('b.order_id')
                ->get()
                ->keyBy('order_id')
            : collect();

        $ordersById = $orderIds->isNotEmpty()
            ? DB::table('orders')->whereIn('id', $orderIds)->get()->keyBy('id')
            : collect();

        $now = now();
        $upcomingReservations = DB::table('reservations')
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->whereIn('status', ['pending', 'confirmed'])
            ->where('reserved_at', '>=', $now->copy()->subMinutes(30))
            ->where('reserved_at', '<=', $now->copy()->addHours(12))
            ->orderBy('reserved_at')
            ->get();

        $tableReservations = $upcomingReservations
            ->filter(fn (object $r) => $r->cafe_table_id !== null && Carbon::parse($r->reserved_at)->lte($now->copy()->addMinutes(self::RESERVATION_WINDOW_MINUTES)))
            ->groupBy('cafe_table_id');

        $hostBySession = $tables->whereNotNull('session_id')->keyBy('session_id');
        $joinedBySession = $tables
            ->filter(fn (object $t) => ! $t->session_id && $t->joined_session_id && $hostBySession->has($t->joined_session_id))
            ->groupBy('joined_session_id');

        $counts = array_fill_keys(array_keys(self::STATUS_META), 0);

        foreach ($tables as $table) {
            $host = ! $table->session_id && $table->joined_session_id
                ? $hostBySession->get($table->joined_session_id)
                : null;
            $table->joined_host_name = $host?->name;
            $table->joined_host_id = $host?->id;
            $table->joined_names = $table->session_id
                ? ($joinedBySession->get($table->session_id) ?? collect())->pluck('name')->sort()->values()->all()
                : [];

            $table->using_minutes = $table->session_started_at
                ? max(0, (int) Carbon::parse($table->session_started_at)->diffInMinutes($now))
                : 0;
            $table->using_duration_label = $table->session_started_at
                ? $this->formatDuration($table->using_minutes)
                : null;

            $orderRow = $table->order_id ? $ordersById->get($table->order_id) : null;
            $money = $orderRow ? MoneyService::summarizeOrder($orderRow) : null;
            $table->outstanding = $money ? (int) $money['outstanding'] : 0;
            $table->payable = $money ? (int) $money['payable'] : 0;

            $reqs = $table->session_id ? ($openRequests->get($table->session_id) ?? collect()) : collect();
            $stats = $table->order_id ? $itemStats->get($table->order_id) : null;
            $allServed = $stats && (int) $stats->active_count > 0 && (int) $stats->active_count === (int) $stats->served_count;
            $hasReservation = $tableReservations->has($table->id);
            $table->next_reservation = $hasReservation ? $tableReservations->get($table->id)->first() : null;

            $table->board_status = match (true) {
                $table->locked_at !== null => 'locked',
                ! (bool) $table->active => 'inactive',
                $host !== null => 'joined',
                (bool) $table->session_id && ($reqs->contains('type', 'request_bill') || ($allServed && $table->outstanding > 0)) => 'pending_payment',
                (bool) $table->session_id => 'serving',
                $hasReservation => 'reserved',
                default => 'free',
            };
            $table->status_meta = self::STATUS_META[$table->board_status];
            $counts[$table->board_status]++;
        }

        $filteredTables = $tables->filter(function (object $table) use ($filters): bool {
            if (! empty($filters['area_id']) && (int) $table->area_id !== (int) $filters['area_id']) {
                return false;
            }
            if (! empty($filters['floor']) && (string) ($table->area_floor ?? '') !== (string) $filters['floor']) {
                return false;
            }
            if (! empty($filters['status']) && $table->board_status !== (string) $filters['status']) {
                return false;
            }
            if (! empty($filters['q'])) {
                $needle = mb_strtolower(trim((string) $filters['q']));
                $haystack = mb_strtolower($table->name.' '.($table->code ?? '').' '.($table->area_name ?? ''));
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }

            return true;
        })->values();

        $activeAreas = $areas->where('active', true)->values();
        $floors = $activeAreas->pluck('floor')->filter(fn ($f) => $f !== null && $f !== '')->unique()->values();

        $areaGroups = $activeAreas
            ->push((object) ['id' => null, 'name' => 'Chưa xếp khu vực', 'code' => null, 'floor' => null, 'description' => null, 'sort_order' => 9999, 'active' => true])
            ->map(function (object $area) use ($filteredTables): object {
                $area->tables = $filteredTables->where('area_id', $area->id)->values();

                return $area;
            })
            ->filter(fn (object $area) => $area->tables->isNotEmpty())
            ->values();

        $branch = DB::table('branches')->find($branchId);

        return [
            'branch' => $branch,
            'branchId' => $branchId,
            'areas' => $areas,
            'activeAreas' => $activeAreas,
            'areaGroups' => $areaGroups,
            'floors' => $floors,
            'tables' => $filteredTables,
            'allTablesCount' => $tables->count(),
            'counts' => $counts,
            'guestCalls' => $openRequests->flatten(1)->sortBy('created_at')->map(fn (object $call): object => (object) [
                'id' => (int) $call->id,
                'type' => (string) $call->type,
                'table_name' => (string) $tables->firstWhere('id', $call->cafe_table_id)?->name,
                'created_at' => $call->created_at,
            ])->values(),
            'statusMeta' => self::STATUS_META,
            'upcomingReservations' => $upcomingReservations,
            'filters' => $filters,
        ];
    }

    /**
     * B02.05, B02.08, B02.17 — Create a new table with code, capacity, coordinates, and unique QR token.
     *
     * @param  array<string, mixed>  $data
     */
    public function createTable(array $data, int $branchId): object
    {
        $name = trim((string) $data['name']);
        abort_if(
            DB::table('cafe_tables')->where('live_name', $name)->whereNull('deleted_at')->exists(),
            422,
            'Tên bàn đang được sử dụng.'
        );

        $areaId = isset($data['area_id']) && $data['area_id'] !== '' ? (int) $data['area_id'] : null;
        $area = null;
        if ($areaId !== null) {
            $area = DB::table('areas')->find($areaId);
            abort_unless($area, 422, 'Khu vực không hợp lệ.');
            RbacService::requireBranchAccess((int) ($area->branch_id ?? $branchId));
        }

        $code = $this->resolveTableCode($data['code'] ?? null, $name, $branchId);

        return DB::transaction(function () use ($data, $name, $code, $areaId, $area, $branchId): object {
            $id = DB::table('cafe_tables')->insertGetId([
                'branch_id' => $branchId,
                'area_id' => $areaId,
                'area' => $area?->name,
                'code' => $code,
                'name' => $name,
                'live_name' => $name,
                'capacity' => isset($data['capacity']) && $data['capacity'] !== '' ? (int) $data['capacity'] : 4,
                'pos_x' => isset($data['pos_x']) && $data['pos_x'] !== '' ? (int) $data['pos_x'] : null,
                'pos_y' => isset($data['pos_y']) && $data['pos_y'] !== '' ? (int) $data['pos_y'] : null,
                'qr_token' => Str::random(40),
                'active' => true,
                'is_demo' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $table = DB::table('cafe_tables')->find($id);
            AuditService::record(
                'b02.table.created',
                'cafe_table',
                $id,
                ['code' => $code, 'name' => $name, 'area_id' => $areaId, 'capacity' => $table->capacity],
                null,
                (array) $table,
                branchId: $branchId
            );

            return $table;
        }, 3);
    }

    /**
     * B02.06, B02.08 — Update table metadata, capacity, area, or coordinates without disrupting an open session.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateTable(int $id, array $data, int $branchId): object
    {
        return DB::transaction(function () use ($id, $data, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            $name = trim((string) $data['name']);
            abort_if(
                DB::table('cafe_tables')->where('live_name', $name)->where('id', '!=', $id)->whereNull('deleted_at')->exists(),
                422,
                'Tên bàn đang được sử dụng.'
            );

            $areaId = array_key_exists('area_id', $data)
                ? ($data['area_id'] !== '' && $data['area_id'] !== null ? (int) $data['area_id'] : null)
                : $table->area_id;
            $areaName = $areaId !== null ? DB::table('areas')->where('id', $areaId)->value('name') : null;
            abort_if($areaId !== null && $areaName === null, 422, 'Khu vực không hợp lệ.');

            $code = array_key_exists('code', $data) && trim((string) $data['code']) !== ''
                ? $this->resolveTableCode($data['code'], $name, $resolvedBranch, $id)
                : ($table->code ?: $this->resolveTableCode(null, $name, $resolvedBranch, $id));

            $updates = [
                'branch_id' => $resolvedBranch,
                'code' => $code,
                'name' => $name,
                'live_name' => $name,
                'area_id' => $areaId,
                'area' => $areaName,
                'capacity' => array_key_exists('capacity', $data) && $data['capacity'] !== '' && $data['capacity'] !== null
                    ? (int) $data['capacity']
                    : $table->capacity,
                'pos_x' => array_key_exists('pos_x', $data) && $data['pos_x'] !== '' && $data['pos_x'] !== null
                    ? (int) $data['pos_x']
                    : $table->pos_x,
                'pos_y' => array_key_exists('pos_y', $data) && $data['pos_y'] !== '' && $data['pos_y'] !== null
                    ? (int) $data['pos_y']
                    : $table->pos_y,
                'updated_at' => now(),
            ];

            DB::table('cafe_tables')->where('id', $id)->update($updates);
            $after = DB::table('cafe_tables')->find($id);

            AuditService::record(
                'b02.table.updated',
                'cafe_table',
                $id,
                ['changes' => AuditService::diff($table, (array) $after)],
                (array) $table,
                (array) $after,
                branchId: $resolvedBranch
            );

            return $after;
        }, 3);
    }

    /**
     * B02.07 — Toggle table active state; blocks deactivation when an open session or upcoming reservation exists.
     */
    public function toggleTableActive(int $id, int $branchId): object
    {
        return DB::transaction(function () use ($id, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            if ((bool) $table->active) {
                $this->assertNoSessionOrBookingConflict($id);
            }

            $nextActive = ! (bool) $table->active;
            DB::table('cafe_tables')->where('id', $id)->update([
                'active' => $nextActive,
                'updated_at' => now(),
            ]);

            $after = DB::table('cafe_tables')->find($id);
            AuditService::record(
                $nextActive ? 'b02.table.activated' : 'b02.table.deactivated',
                'cafe_table',
                $id,
                ['active' => $nextActive],
                (array) $table,
                (array) $after,
                branchId: $resolvedBranch
            );

            return $after;
        }, 3);
    }

    /**
     * B02.07 — Archive (soft-delete) a table; never hard-deletes tables with historical sessions.
     */
    public function archiveTable(int $id, int $branchId): object
    {
        return DB::transaction(function () use ($id, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            $this->assertNoSessionOrBookingConflict($id);

            $hasHistory = DB::table('table_sessions')->where('cafe_table_id', $id)->exists();

            // Always soft-delete so QR tokens, orders, and audit references remain traceable (BR-04 / B02).
            DB::table('cafe_tables')->where('id', $id)->update([
                'active' => false,
                'live_name' => null,
                'qr_token' => 'REVOKED-'.Str::random(32),
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);

            $after = DB::table('cafe_tables')->find($id);
            AuditService::record(
                'b02.table.archived',
                'cafe_table',
                $id,
                ['name' => $table->name, 'had_history' => $hasHistory],
                (array) $table,
                (array) $after,
                branchId: $resolvedBranch
            );

            return $after;
        }, 3);
    }

    /**
     * B02.09 — Save floor map coordinates (pos_x, pos_y) atomically for multiple tables.
     *
     * @param  array<int, array{table_id: int, pos_x: int, pos_y: int}>  $positions
     */
    public function saveFloorMapPositions(array $positions, int $branchId): int
    {
        return DB::transaction(function () use ($positions, $branchId): int {
            $tableIds = array_map(fn (array $p): int => (int) $p['table_id'], $positions);
            $tables = DB::table('cafe_tables')
                ->whereIn('id', $tableIds)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            abort_unless($tables->count() === count(array_unique($tableIds)), 404, 'Có bàn không tồn tại hoặc đã xóa.');

            foreach ($positions as $pos) {
                $table = $tables->get((int) $pos['table_id']);
                RbacService::requireBranchAccess((int) ($table->branch_id ?? $branchId));

                DB::table('cafe_tables')->where('id', $table->id)->update([
                    'pos_x' => max(0, (int) $pos['pos_x']),
                    'pos_y' => max(0, (int) $pos['pos_y']),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'b02.floor_map.positions_saved',
                'branch',
                $branchId,
                ['count' => count($positions)],
                branchId: $branchId
            );

            return count($positions);
        }, 3);
    }

    /**
     * B02.15 — Lock a table temporarily for maintenance with a required reason.
     */
    public function lockTable(int $id, string $reason, int $branchId): object
    {
        $cleanReason = trim($reason);
        abort_if($cleanReason === '', 422, 'Vui lòng nhập lý do khóa bàn.');

        return DB::transaction(function () use ($id, $cleanReason, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            abort_if(
                DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->exists() || TableGroup::isJoined($id),
                409,
                'Không thể khóa bàn đang có phiên phục vụ hoặc đang ghép bàn.'
            );

            DB::table('cafe_tables')->where('id', $id)->update([
                'locked_at' => now(),
                'lock_reason' => mb_substr($cleanReason, 0, 255),
                'updated_at' => now(),
            ]);

            $after = DB::table('cafe_tables')->find($id);
            AuditService::record(
                'b02.table.locked',
                'cafe_table',
                $id,
                ['lock_reason' => $cleanReason],
                (array) $table,
                (array) $after,
                reason: $cleanReason,
                branchId: $resolvedBranch
            );
            OutboxService::publish('table.locked', 'cafe_table', $id, ['reason' => $cleanReason], $resolvedBranch);

            return $after;
        }, 3);
    }

    /**
     * B02.15 — Unlock a maintenance-locked table.
     */
    public function unlockTable(int $id, int $branchId): object
    {
        return DB::transaction(function () use ($id, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            DB::table('cafe_tables')->where('id', $id)->update([
                'locked_at' => null,
                'lock_reason' => null,
                'updated_at' => now(),
            ]);

            $after = DB::table('cafe_tables')->find($id);
            AuditService::record(
                'b02.table.unlocked',
                'cafe_table',
                $id,
                [],
                (array) $table,
                (array) $after,
                branchId: $resolvedBranch
            );
            OutboxService::publish('table.unlocked', 'cafe_table', $id, [], $resolvedBranch);

            return $after;
        }, 3);
    }

    /**
     * B02.17, B02.18 — Build QR SVG and printable metadata for a table.
     *
     * @return array<string, mixed>
     */
    public function getQrPayload(int $id, int $branchId): array
    {
        $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($table, 404, 'Không tìm thấy bàn.');
        $resolvedBranch = (int) ($table->branch_id ?? $branchId);
        RbacService::requireBranchAccess($resolvedBranch);

        $area = $table->area_id ? DB::table('areas')->find($table->area_id) : null;
        $branch = DB::table('branches')->find($resolvedBranch);
        $areaName = $area?->name ?? $table->area;

        return [
            'table' => $table,
            'area' => $area,
            'areaName' => $areaName,
            'branch' => $branch,
            'menuUrl' => TableQrCard::menuUrl($table->qr_token),
            'svg' => TableQrCard::svg($table, $areaName),
            'fileName' => 'qr-'.Str::slug($table->code ?: $table->name).'.svg',
        ];
    }

    /**
     * B02.19 — Revoke the old QR token and issue a fresh unpredictable token inside a locked transaction.
     */
    public function regenerateQr(int $id, int $branchId): object
    {
        return DB::transaction(function () use ($id, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404, 'Không tìm thấy bàn.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            abort_if(
                TableGroup::openSessionFor($id, true) !== null,
                409,
                'Hãy đóng phiên phục vụ hiện tại trước khi cấp lại mã QR.'
            );

            $oldPrefix = substr((string) $table->qr_token, 0, 6).'***';
            $newToken = Str::random(40);

            DB::table('cafe_tables')->where('id', $id)->update([
                'qr_token' => $newToken,
                'updated_at' => now(),
            ]);

            $after = DB::table('cafe_tables')->find($id);
            AuditService::record(
                'b02.table.qr_regenerated',
                'cafe_table',
                $id,
                ['old_token_prefix' => $oldPrefix, 'revoked' => true],
                branchId: $resolvedBranch
            );
            OutboxService::publish('table.qr_regenerated', 'cafe_table', $id, [], $resolvedBranch);

            return $after;
        }, 3);
    }

    /**
     * B02.20 — Assign a reservation to a table after verifying capacity, status, and time-window conflict.
     */
    public function assignReservation(int $reservationId, int $tableId, int $branchId): object
    {
        return DB::transaction(function () use ($reservationId, $tableId, $branchId): object {
            $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table && $table->active && $table->locked_at === null, 409, 'Bàn không sẵn sàng để nhận đặt trước.');
            $resolvedBranch = (int) ($table->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            $reservation = DB::table('reservations')->where('id', $reservationId)->lockForUpdate()->first();
            abort_unless($reservation, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(in_array($reservation->status, ['pending', 'confirmed'], true), 409, 'Trạng thái đặt bàn không thể gán bàn.');
            abort_if($table->capacity !== null && (int) $table->capacity < (int) $reservation->guests, 409, 'Sức chứa bàn nhỏ hơn số khách đặt trước.');
            abort_if($reservation->area_id && (int) $table->area_id !== (int) $reservation->area_id, 409, 'Bàn không thuộc khu vực khách đã chọn.');

            $at = CarbonImmutable::parse($reservation->reserved_at);
            $conflict = DB::table('reservations')
                ->where('cafe_table_id', $tableId)
                ->where('id', '!=', $reservationId)
                ->whereIn('status', ['confirmed', 'arrived'])
                ->where('reserved_at', '>', $at->subMinutes(self::RESERVATION_WINDOW_MINUTES))
                ->where('reserved_at', '<', $at->addMinutes(self::RESERVATION_WINDOW_MINUTES))
                ->exists();

            abort_if($conflict, 409, 'Bàn đã có lịch đặt trước trùng khung giờ.');

            DB::table('reservations')->where('id', $reservationId)->update([
                'cafe_table_id' => $tableId,
                'status' => 'confirmed',
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            $after = DB::table('reservations')->find($reservationId);
            AuditService::record(
                'b02.reservation.assigned',
                'reservation',
                $reservationId,
                ['cafe_table_id' => $tableId],
                (array) $reservation,
                (array) $after,
                branchId: $resolvedBranch
            );

            return $after;
        }, 3);
    }

    public function formatDuration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' phút';
        }
        $hours = intdiv($minutes, 60);
        $rem = $minutes % 60;

        return $rem > 0 ? $hours.' giờ '.$rem.' phút' : $hours.' giờ';
    }

    private function assertNoSessionOrBookingConflict(int $tableId): void
    {
        $hasOpenSession = DB::table('table_sessions')
            ->where('cafe_table_id', $tableId)
            ->whereNull('closed_at')
            ->exists();

        abort_if($hasOpenSession || TableGroup::isJoined($tableId), 409, 'Bàn đang có phiên phục vụ hoặc đang ghép bàn.');

        $hasTablesJoinedToMe = DB::table('table_sessions as s')
            ->join('cafe_tables as jt', 'jt.joined_session_id', '=', 's.id')
            ->where('s.cafe_table_id', $tableId)
            ->whereNull('s.closed_at')
            ->exists();

        abort_if($hasTablesJoinedToMe, 409, 'Bàn đang có bàn ghép phụ thuộc.');

        $hasUpcomingReservation = DB::table('reservations')
            ->where('cafe_table_id', $tableId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->where('reserved_at', '>=', now()->subMinutes(30))
            ->exists();

        abort_if($hasUpcomingReservation, 409, 'Bàn đang có lịch đặt trước chưa xử lý.');
    }

    private function resolveTableCode(?string $rawCode, string $name, int $branchId, ?int $ignoreId = null): string
    {
        $trimmed = trim((string) $rawCode);
        if ($trimmed !== '') {
            $normalized = mb_substr(Str::upper($trimmed), 0, 30);
            $duplicate = DB::table('cafe_tables')
                ->where('code', $normalized)
                ->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists();
            abort_if($duplicate, 422, 'Mã bàn đã tồn tại trong cơ sở.');

            return $normalized;
        }

        $base = Str::upper(Str::slug($name, ''));
        $prefix = 'B-'.($base !== '' ? substr($base, 0, 10) : 'TBL');
        $candidate = $prefix;
        $seq = 1;

        while (DB::table('cafe_tables')
            ->where('code', $candidate)
            ->whereNull('deleted_at')
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $seq++;
            $candidate = substr($prefix, 0, 24).'-'.$seq;
        }

        return $candidate;
    }
}
