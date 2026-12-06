<?php

declare(strict_types=1);

namespace App\Domains\Operations\Services\C07_BookingOps;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\OutboxService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C07.02, C07.04, C07.05, C07.08..C07.11: Luồng xử lý đặt bàn tại quầy.
 */
final class BookingWorkflowService
{
    public function __construct(
        private readonly BookingCapacityService $capacity,
        private readonly BookingDepositService $deposits,
    ) {}

    /**
     * C07.02: Tạo đặt bàn trực tiếp tại quầy với idempotency theo staff_request_key.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createAtCounter(array $data, string $requestKey, int $actorId): array
    {
        $at = CarbonImmutable::parse((string) $data['reserved_at']);
        abort_if($at->lt(now()->startOfMinute()), 422, 'Giờ đặt bàn đã qua.');

        $guests = (int) $data['guests'];
        $areaId = isset($data['area_id']) && $data['area_id'] !== '' ? (int) $data['area_id'] : null;
        $depositRequired = max(0, (int) ($data['deposit_required'] ?? 0));
        $branchId = isset($data['branch_id']) && $data['branch_id'] !== ''
            ? (int) $data['branch_id']
            : RbacService::defaultBranchId();
        $tableIds = $this->normalizeTableIds($data['table_ids'] ?? ($data['cafe_table_id'] ?? []));

        $canonical = [
            'name' => trim((string) $data['name']),
            'phone' => trim((string) $data['phone']),
            'email' => isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null,
            'reserved_at' => $at->format('Y-m-d H:i:s'),
            'guests' => $guests,
            'area_id' => $areaId,
            'deposit_required' => $depositRequired,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
            'table_ids' => $tableIds,
        ];

        return IdempotencyService::run('c07.booking.create', $requestKey, $canonical, function () use (
            $canonical,
            $at,
            $guests,
            $areaId,
            $depositRequired,
            $branchId,
            $tableIds,
            $requestKey,
            $actorId
        ): array {
            $this->capacity->ensureCapacity($at, $guests, BookingCapacityService::HOLDING_FOR_REQUESTS, $areaId);

            $primaryTableId = null;
            if ($tableIds !== []) {
                $tables = $this->capacity->ensureTablesAvailable($at, $tableIds, $guests, $areaId, null, false);
                $primaryTableId = (int) $tables->first()->id;
            }

            $code = $this->nextReservationCode($branchId);

            $id = (int) DB::table('reservations')->insertGetId([
                'code' => $code,
                'branch_id' => $branchId,
                'name' => $canonical['name'],
                'phone' => $canonical['phone'],
                'email' => $canonical['email'],
                'reserved_at' => $canonical['reserved_at'],
                'guests' => $guests,
                'area_id' => $areaId,
                'cafe_table_id' => $primaryTableId,
                'deposit_required' => $depositRequired,
                'deposit_paid' => 0,
                'note' => $canonical['note'],
                'status' => 'pending',
                'staff_request_key' => mb_substr($requestKey, 0, 100),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($tableIds !== []) {
                $this->capacity->saveBookingTableIds($id, $tableIds);
            }

            AuditService::record(
                'reservation.staff_created',
                'reservation',
                $id,
                ['code' => $code, 'guests' => $guests, 'area_id' => $areaId, 'table_ids' => $tableIds],
                branchId: $branchId,
                actorId: $actorId
            );

            OutboxService::publish('reservation.created', 'reservation', $id, [
                'code' => $code,
                'reserved_at' => $canonical['reserved_at'],
                'guests' => $guests,
            ], $branchId);

            return [
                'resource_type' => 'reservation',
                'resource_id' => $id,
                'status_code' => 201,
                'reservation' => DB::table('reservations')->find($id),
            ];
        }, actorId: $actorId);
    }

    /**
     * C07.04: Xác nhận đặt bàn nguyên tử trong transaction + lockForUpdate, chống trùng bàn/khung giờ.
     *
     * @param  list<int>  $tableIds
     * @return array<string, mixed>
     */
    public function confirm(int $id, array $tableIds, ?string $staffNote, ?string $requestKey, int $actorId): array
    {
        $cleanTableIds = $this->normalizeTableIds($tableIds);
        $cleanNote = $staffNote !== null && trim($staffNote) !== '' ? mb_substr(trim($staffNote), 0, 255) : null;

        $run = function () use ($id, $cleanTableIds, $cleanNote, $actorId): array {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                $reservation->status === 'pending',
                409,
                'Trạng thái đặt bàn đã thay đổi ('.$reservation->status.'), không thể xác nhận.'
            );

            $at = CarbonImmutable::parse((string) $reservation->reserved_at);
            $areaId = $reservation->area_id !== null ? (int) $reservation->area_id : null;

            $this->capacity->ensureCapacity(
                $at,
                (int) $reservation->guests,
                BookingCapacityService::HOLDING_FOR_CONFIRMATION,
                $areaId,
                $id
            );

            $effectiveTableIds = $cleanTableIds !== [] ? $cleanTableIds : $this->capacity->bookingTableIds($reservation);
            $primaryTableId = $reservation->cafe_table_id !== null ? (int) $reservation->cafe_table_id : null;
            if ($effectiveTableIds !== []) {
                $tables = $this->capacity->ensureTablesAvailable(
                    $at,
                    $effectiveTableIds,
                    (int) $reservation->guests,
                    $areaId,
                    $id,
                    false
                );
                $primaryTableId = (int) $tables->first()->id;
                $this->capacity->saveBookingTableIds($id, $effectiveTableIds);
            }

            DB::table('reservations')->where('id', $id)->update([
                'status' => 'confirmed',
                'cafe_table_id' => $primaryTableId,
                'staff_note' => $cleanNote ?? $reservation->staff_note,
                'handled_by' => $actorId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'reservation.confirmed',
                'reservation',
                $id,
                ['code' => $reservation->code, 'table_ids' => $effectiveTableIds],
                ['status' => $reservation->status, 'cafe_table_id' => $reservation->cafe_table_id],
                ['status' => 'confirmed', 'cafe_table_id' => $primaryTableId],
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: $actorId
            );

            OutboxService::publish('reservation.confirmed', 'reservation', $id, [
                'code' => $reservation->code,
                'table_ids' => $effectiveTableIds,
            ], $reservation->branch_id !== null ? (int) $reservation->branch_id : null);

            return [
                'resource_type' => 'reservation',
                'resource_id' => $id,
                'status_code' => 200,
                'status' => 'confirmed',
                'table_ids' => $effectiveTableIds,
                'reservation' => DB::table('reservations')->find($id),
            ];
        };

        if ($requestKey !== null && trim($requestKey) !== '') {
            return IdempotencyService::run(
                'c07.booking.confirm',
                $requestKey,
                ['id' => $id, 'table_ids' => $cleanTableIds, 'staff_note' => $cleanNote],
                $run,
                actorId: $actorId
            );
        }

        return DB::transaction($run, 3);
    }

    /**
     * C07.04: Từ chối yêu cầu đặt bàn kèm lý do bắt buộc.
     */
    public function reject(int $id, string $staffNote, int $actorId): object
    {
        $cleanNote = trim($staffNote);
        abort_if($cleanNote === '', 422, 'Vui lòng nhập lý do từ chối đặt bàn.');

        return DB::transaction(function () use ($id, $cleanNote, $actorId): object {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                in_array($reservation->status, ['pending', 'confirmed'], true),
                409,
                'Trạng thái đặt bàn hiện tại không cho phép từ chối.'
            );

            $releasedTables = $this->capacity->bookingTableIds($reservation);
            $this->capacity->clearBookingTableIds($id);

            DB::table('reservations')->where('id', $id)->update([
                'status' => 'rejected',
                'cafe_table_id' => null,
                'staff_note' => mb_substr($cleanNote, 0, 255),
                'handled_by' => $actorId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'reservation.rejected',
                'reservation',
                $id,
                ['code' => $reservation->code, 'released_table_ids' => $releasedTables],
                ['status' => $reservation->status],
                ['status' => 'rejected'],
                reason: $cleanNote,
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: $actorId
            );

            return DB::table('reservations')->find($id);
        }, 3);
    }

    /**
     * C07.05: Phân bổ một hoặc nhiều bàn đủ sức chứa cho booking.
     *
     * @param  list<int>  $tableIds
     * @return array<string, mixed>
     */
    public function assignTables(int $id, array $tableIds, int $actorId): array
    {
        $cleanTableIds = $this->normalizeTableIds($tableIds);

        return DB::transaction(function () use ($id, $cleanTableIds, $actorId): array {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                in_array($reservation->status, ['pending', 'confirmed'], true),
                409,
                'Chỉ phân bổ bàn cho lịch đang chờ hoặc đã xác nhận.'
            );

            $at = CarbonImmutable::parse((string) $reservation->reserved_at);
            $areaId = $reservation->area_id !== null ? (int) $reservation->area_id : null;
            $previousTables = $this->capacity->bookingTableIds($reservation);

            $tables = $this->capacity->ensureTablesAvailable(
                $at,
                $cleanTableIds,
                (int) $reservation->guests,
                $areaId,
                $id,
                false
            );

            $primaryTableId = (int) $tables->first()->id;
            $this->capacity->saveBookingTableIds($id, $cleanTableIds);

            DB::table('reservations')->where('id', $id)->update([
                'cafe_table_id' => $primaryTableId,
                'handled_by' => $actorId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'reservation.tables_assigned',
                'reservation',
                $id,
                [
                    'code' => $reservation->code,
                    'table_ids' => $cleanTableIds,
                    'table_names' => $tables->pluck('name')->all(),
                    'total_capacity' => $tables->sum(fn (object $t): int => (int) ($t->capacity ?? 0)),
                ],
                ['table_ids' => $previousTables],
                ['table_ids' => $cleanTableIds],
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: $actorId
            );

            return [
                'reservation' => DB::table('reservations')->find($id),
                'table_ids' => $cleanTableIds,
                'table_names' => $tables->pluck('name')->all(),
            ];
        }, 3);
    }

    /**
     * C07.08: Thay đổi thời gian/số khách/khu vực đặt bàn, kiểm tra xung đột và lưu lịch sử.
     *
     * @return array<string, mixed>
     */
    public function reschedule(
        int $id,
        CarbonImmutable $newAt,
        ?int $guests,
        ?int $areaId,
        bool $hasAreaInput,
        bool $clearTables,
        ?string $reason,
        int $actorId
    ): array {
        abort_if($newAt->lt(now()->startOfMinute()), 422, 'Thời gian đặt mới đã qua.');
        $cleanReason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : 'Điều chỉnh lịch hẹn theo yêu cầu';

        return DB::transaction(function () use (
            $id,
            $newAt,
            $guests,
            $areaId,
            $hasAreaInput,
            $clearTables,
            $cleanReason,
            $actorId
        ): array {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                in_array($reservation->status, ['pending', 'confirmed'], true),
                409,
                'Lịch đặt bàn đã đóng, không thể đổi giờ.'
            );

            $newGuests = $guests ?? (int) $reservation->guests;
            $newAreaId = $hasAreaInput ? $areaId : ($reservation->area_id !== null ? (int) $reservation->area_id : null);

            $statuses = $reservation->status === 'confirmed'
                ? BookingCapacityService::HOLDING_FOR_CONFIRMATION
                : BookingCapacityService::HOLDING_FOR_REQUESTS;

            $this->capacity->ensureCapacity($newAt, $newGuests, $statuses, $newAreaId, $id);

            $assignedIds = $this->capacity->bookingTableIds($reservation);
            $newPrimaryTableId = $reservation->cafe_table_id !== null ? (int) $reservation->cafe_table_id : null;

            if ($clearTables) {
                $this->capacity->clearBookingTableIds($id);
                $newPrimaryTableId = null;
            } elseif ($assignedIds !== []) {
                $this->capacity->ensureTablesAvailable($newAt, $assignedIds, $newGuests, $newAreaId, $id, false);
            }

            $before = [
                'reserved_at' => (string) $reservation->reserved_at,
                'guests' => (int) $reservation->guests,
                'area_id' => $reservation->area_id !== null ? (int) $reservation->area_id : null,
                'table_ids' => $assignedIds,
            ];
            $after = [
                'reserved_at' => $newAt->format('Y-m-d H:i:s'),
                'guests' => $newGuests,
                'area_id' => $newAreaId,
                'table_ids' => $clearTables ? [] : $assignedIds,
            ];

            DB::table('reservations')->where('id', $id)->update([
                'reserved_at' => $after['reserved_at'],
                'guests' => $newGuests,
                'area_id' => $newAreaId,
                'cafe_table_id' => $newPrimaryTableId,
                'handled_by' => $actorId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            $this->appendRescheduleHistory($id, $before + [
                'to_reserved_at' => $after['reserved_at'],
                'to_guests' => $newGuests,
                'to_area_id' => $newAreaId,
                'reason' => $cleanReason,
                'actor_id' => $actorId,
                'changed_at' => now()->format('Y-m-d H:i:s'),
            ]);

            AuditService::record(
                'reservation.rescheduled',
                'reservation',
                $id,
                ['code' => $reservation->code, 'cleared_tables' => $clearTables],
                $before,
                $after,
                reason: $cleanReason,
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: $actorId
            );

            return [
                'reservation' => DB::table('reservations')->find($id),
                'history' => $this->rescheduleHistory($id),
            ];
        }, 3);
    }

    /**
     * C07.09: Hủy đặt bàn, giải phóng bàn và xử lý tiền cọc theo quyền.
     *
     * @return array<string, mixed>
     */
    public function cancel(
        int $id,
        string $reason,
        string $depositAction,
        ?string $refundMethod,
        ?string $requestKey,
        object $actor,
        bool $force = false
    ): array {
        $cleanReason = trim($reason);
        abort_if($cleanReason === '', 422, 'Vui lòng nhập lý do hủy đặt bàn.');
        abort_unless(in_array($depositAction, ['keep', 'refund', 'forfeit'], true), 422, 'Phương án xử lý tiền cọc không hợp lệ.');

        return DB::transaction(function () use (
            $id,
            $cleanReason,
            $depositAction,
            $refundMethod,
            $requestKey,
            $actor,
            $force
        ): array {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');

            $allowedStatuses = $force ? ['pending', 'confirmed', 'no_show'] : ['pending', 'confirmed'];
            abort_unless(
                in_array($reservation->status, $allowedStatuses, true),
                409,
                'Không thể hủy lịch đặt bàn ở trạng thái hiện tại.'
            );

            $depositPaid = (int) $reservation->deposit_paid;
            $refundResult = null;
            if ($depositPaid > 0) {
                if ($depositAction === 'refund') {
                    abort_unless(
                        RbacService::hasAnyRole(['owner', 'manager'], $actor),
                        403,
                        'Chỉ chủ quán hoặc quản lý mới được hoàn tiền cọc.'
                    );
                    $method = $refundMethod ?? 'cash';
                    abort_unless(in_array($method, BookingDepositService::ALLOWED_METHODS, true), 422, 'Phương thức hoàn cọc không hợp lệ.');
                    $key = $requestKey !== null && trim($requestKey) !== '' ? trim($requestKey) : 'c07-cancel-refund-'.$id.'-'.Str::uuid();
                    $refundResult = $this->deposits->refundLocked(
                        $reservation,
                        $depositPaid,
                        $method,
                        'Hoàn cọc khi hủy đặt bàn: '.$cleanReason,
                        $key,
                        (int) $actor->id
                    );
                } elseif ($depositAction === 'forfeit') {
                    $this->deposits->forfeitOnPolicy($reservation, 'Hủy đặt bàn giữ cọc: '.$cleanReason, (int) $actor->id);
                }
            }

            $releasedTables = $this->capacity->bookingTableIds($reservation);
            $this->capacity->clearBookingTableIds($id);

            DB::table('reservations')->where('id', $id)->update([
                'status' => 'cancelled',
                'cafe_table_id' => null,
                'staff_note' => mb_substr($cleanReason, 0, 255),
                'handled_by' => (int) $actor->id,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                $force ? 'reservation.force_cancelled' : 'reservation.cancelled',
                'reservation',
                $id,
                [
                    'code' => $reservation->code,
                    'released_table_ids' => $releasedTables,
                    'deposit_action' => $depositAction,
                    'deposit_paid_before' => $depositPaid,
                ],
                ['status' => $reservation->status],
                ['status' => 'cancelled'],
                reason: $cleanReason,
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: (int) $actor->id
            );

            return [
                'reservation' => DB::table('reservations')->find($id),
                'released_table_ids' => $releasedTables,
                'refund' => $refundResult,
            ];
        }, 3);
    }

    /**
     * C07.10: Ghi nhận khách đã đến (check-in), mở table_sessions + tạo orders (deposit_amount = deposit_paid).
     *
     * @param  list<int>  $tableIds
     * @return array<string, mixed>
     */
    public function checkIn(int $id, array $tableIds, ?string $requestKey, int $actorId): array
    {
        $cleanTableIds = $this->normalizeTableIds($tableIds);

        $run = function () use ($id, $cleanTableIds, $actorId): array {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                in_array($reservation->status, ['pending', 'confirmed'], true),
                409,
                'Lịch đặt bàn này không ở trạng thái có thể check-in.'
            );

            $at = CarbonImmutable::parse((string) $reservation->reserved_at);
            abort_unless($at->isSameDay(now()), 409, 'Chỉ nhận khách check-in trong ngày đặt bàn.');

            $targetTableIds = $cleanTableIds !== [] ? $cleanTableIds : $this->capacity->bookingTableIds($reservation);
            abort_if($targetTableIds === [], 422, 'Vui lòng chọn ít nhất một bàn để mở phiên phục vụ.');

            $areaId = $reservation->area_id !== null ? (int) $reservation->area_id : null;
            $this->capacity->ensureCapacity(
                $at,
                (int) $reservation->guests,
                BookingCapacityService::HOLDING_FOR_CONFIRMATION,
                $areaId,
                $id
            );

            $tables = $this->capacity->ensureTablesAvailable(
                $at,
                $targetTableIds,
                (int) $reservation->guests,
                $areaId,
                $id,
                true
            );

            $primaryTable = $tables->first();
            $primaryTableId = (int) $primaryTable->id;
            $branchId = $reservation->branch_id !== null
                ? (int) $reservation->branch_id
                : ($primaryTable->branch_id !== null ? (int) $primaryTable->branch_id : RbacService::defaultBranchId());

            $sessionId = (int) DB::table('table_sessions')->insertGetId([
                'cafe_table_id' => $primaryTableId,
                'opened_by' => $actorId,
                'session_token' => Str::random(32),
                'guests_count' => (int) $reservation->guests,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $joinedIds = $tables->slice(1)->pluck('id')->map(fn ($tid): int => (int) $tid)->values()->all();
            if ($joinedIds !== []) {
                DB::table('cafe_tables')->whereIn('id', $joinedIds)->update([
                    'joined_session_id' => $sessionId,
                    'updated_at' => now(),
                ]);
            }

            $depositPaid = (int) $reservation->deposit_paid;
            $orderId = (int) DB::table('orders')->insertGetId([
                'order_code' => DocumentSequenceService::next('ORD', $branchId),
                'branch_id' => $branchId,
                'table_session_id' => $sessionId,
                'customer_id' => $reservation->customer_id,
                'waiter_id' => $actorId,
                'channel' => 'dine_in',
                'source' => 'pos',
                'status' => 'open',
                'deposit_amount' => $depositPaid,
                'contact_name' => $reservation->name,
                'contact_phone' => $reservation->phone,
                'is_demo' => (bool) $primaryTable->is_demo,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('reservations')->where('id', $id)->update([
                'cafe_table_id' => $primaryTableId,
                'table_session_id' => $sessionId,
                'status' => 'arrived',
                'checked_in_at' => now(),
                'handled_by' => $actorId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            $this->capacity->saveBookingTableIds($id, $targetTableIds);
            if ($depositPaid > 0) {
                $this->deposits->markAppliedToOrder($id, $orderId, $depositPaid, $actorId);
            }

            AuditService::record(
                'reservation.arrived',
                'reservation',
                $id,
                [
                    'code' => $reservation->code,
                    'table_ids' => $targetTableIds,
                    'primary_table_id' => $primaryTableId,
                    'session_id' => $sessionId,
                    'order_id' => $orderId,
                    'deposit_applied' => $depositPaid,
                ],
                ['status' => $reservation->status],
                ['status' => 'arrived', 'table_session_id' => $sessionId],
                branchId: $branchId,
                actorId: $actorId
            );

            OutboxService::publish('reservation.arrived', 'reservation', $id, [
                'code' => $reservation->code,
                'session_id' => $sessionId,
                'order_id' => $orderId,
            ], $branchId);

            return [
                'resource_type' => 'reservation',
                'resource_id' => $id,
                'status_code' => 200,
                'status' => 'arrived',
                'table_session_id' => $sessionId,
                'order_id' => $orderId,
                'deposit_amount' => $depositPaid,
                'table_ids' => $targetTableIds,
                'reservation' => DB::table('reservations')->find($id),
            ];
        };

        if ($requestKey !== null && trim($requestKey) !== '') {
            return IdempotencyService::run(
                'c07.booking.checkin',
                $requestKey,
                ['id' => $id, 'table_ids' => $cleanTableIds],
                $run,
                actorId: $actorId
            );
        }

        return DB::transaction($run, 3);
    }

    /**
     * C07.11: Ghi nhận khách không đến (no_show), giải phóng bàn và xử lý cọc.
     *
     * @return array<string, mixed>
     */
    public function markNoShow(int $id, ?string $reason, string $depositAction, int $actorId): array
    {
        $cleanReason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : 'Khách không đến sau giờ giữ bàn';
        abort_unless(in_array($depositAction, ['forfeit', 'keep'], true), 422, 'Phương án xử lý tiền cọc không hợp lệ.');

        return DB::transaction(function () use ($id, $cleanReason, $depositAction, $actorId): array {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                $reservation->status === 'confirmed',
                409,
                'Chỉ ghi nhận khách không đến cho lịch đã xác nhận.'
            );

            $at = CarbonImmutable::parse((string) $reservation->reserved_at);
            abort_if($at->isFuture(), 409, 'Chưa tới giờ hẹn nên chưa ghi nhận khách không đến.');

            $releasedTables = $this->capacity->bookingTableIds($reservation);
            $this->capacity->clearBookingTableIds($id);

            if ((int) $reservation->deposit_paid > 0 && $depositAction === 'forfeit') {
                $this->deposits->forfeitOnPolicy($reservation, $cleanReason, $actorId);
            }

            DB::table('reservations')->where('id', $id)->update([
                'status' => 'no_show',
                'no_show_at' => now(),
                'cafe_table_id' => null,
                'staff_note' => $cleanReason,
                'handled_by' => $actorId,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'reservation.no_show',
                'reservation',
                $id,
                [
                    'code' => $reservation->code,
                    'released_table_ids' => $releasedTables,
                    'deposit_action' => $depositAction,
                    'deposit_paid' => (int) $reservation->deposit_paid,
                ],
                ['status' => $reservation->status],
                ['status' => 'no_show'],
                reason: $cleanReason,
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: $actorId
            );

            return [
                'reservation' => DB::table('reservations')->find($id),
                'released_table_ids' => $releasedTables,
            ];
        }, 3);
    }

    /**
     * Lịch sử đổi giờ đặt bàn (lưu trong settings).
     *
     * @return list<array<string, mixed>>
     */
    public function rescheduleHistory(int $reservationId): array
    {
        $raw = DB::table('settings')->where('key', 'c07.history.'.$reservationId)->value('value');
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function appendRescheduleHistory(int $reservationId, array $entry): void
    {
        $entries = $this->rescheduleHistory($reservationId);
        $entries[] = $entry;
        DB::table('settings')->updateOrInsert(
            ['key' => 'c07.history.'.$reservationId],
            ['value' => json_encode($entries, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]
        );
    }

    /**
     * @param  mixed  $raw
     * @return list<int>
     */
    private function normalizeTableIds(mixed $raw): array
    {
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            $val = (int) $raw;

            return $val > 0 ? [$val] : [];
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $raw), fn (int $id): bool => $id > 0)));
    }

    private function nextReservationCode(int $branchId): string
    {
        do {
            $code = DocumentSequenceService::next('DB', $branchId, now()->format('ymd'), 4);
        } while (DB::table('reservations')->where('code', $code)->exists());

        return $code;
    }
}
