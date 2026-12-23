<?php

namespace App\Domains\Management\Services\D06_Attendance;

use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quản lý ca làm việc, phân ca, lịch ngày/tuần/tháng, sao chép lịch, đăng ký ca, đổi ca & nghỉ phép (D06.01..D06.12).
 */
class WorkScheduleService
{
    public const SCHEDULE_STATUSES = [
        'scheduled' => 'Đã phân ca',
        'draft' => 'Lịch nháp',
        'registered' => 'Nhân viên đăng ký',
        'pending_swap' => 'Chờ đổi ca',
        'leave_approved' => 'Nghỉ phép đã duyệt',
        'absent' => 'Vắng mặt',
        'completed' => 'Hoàn thành',
        'cancelled' => 'Đã hủy',
    ];

    public const ACTIVE_CONFLICT_STATUSES = [
        'scheduled',
        'draft',
        'registered',
        'pending_swap',
        'completed',
    ];

    public const LEAVE_KINDS = [
        'annual' => 'Nghỉ phép năm',
        'sick' => 'Nghỉ ốm',
        'unpaid' => 'Nghỉ không lương',
        'personal' => 'Nghỉ việc riêng',
        'other' => 'Nghỉ khác',
    ];

    public const REQUEST_STATUSES = [
        'pending' => 'Chờ duyệt',
        'approved' => 'Đã duyệt',
        'rejected' => 'Từ chối',
    ];

    /**
     * Danh sách mẫu ca làm việc (tách biệt hoàn toàn với cash_shifts).
     */
    public function listShifts(?int $branchId = null, bool $onlyActive = false): Collection
    {
        $query = DB::table('work_shifts as ws')
            ->leftJoin('branches as b', 'b.id', '=', 'ws.branch_id')
            ->select([
                'ws.*',
                'b.name as branch_name',
                'b.code as branch_code',
            ]);

        if ($branchId !== null) {
            $query->where('ws.branch_id', $branchId);
        }

        if ($onlyActive) {
            $query->where('ws.active', true);
        }

        return $query->orderByDesc('ws.active')
            ->orderBy('ws.start_time')
            ->orderBy('ws.id')
            ->get()
            ->map(fn (object $shift): object => $this->enrichShift($shift));
    }

    public function findShiftOrFail(int $id): object
    {
        $shift = DB::table('work_shifts as ws')
            ->leftJoin('branches as b', 'b.id', '=', 'ws.branch_id')
            ->select(['ws.*', 'b.name as branch_name', 'b.code as branch_code'])
            ->where('ws.id', $id)
            ->first();

        abort_unless($shift !== null, 404, 'Không tìm thấy mẫu ca làm việc.');

        return $this->enrichShift($shift);
    }

    /**
     * Tạo mẫu ca làm việc (D06.01, D06.02).
     *
     * @param  array<string, mixed>  $data
     */
    public function createShift(array $data, ?string $idempotencyKey, int $actorId): object
    {
        $branchId = isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== ''
            ? (int) $data['branch_id']
            : RbacService::defaultBranchId();

        RbacService::requireBranchAccess($branchId);

        abort_unless(
            DB::table('branches')->where('id', $branchId)->where('active', true)->exists(),
            422,
            'Cơ sở làm việc không tồn tại hoặc đang ngừng hoạt động.'
        );

        $timing = $this->resolveShiftOvernightAndMinutes(
            (string) $data['start_time'],
            (string) $data['end_time'],
            $data['overnight'] ?? null,
            (int) ($data['break_minutes'] ?? 0)
        );

        $name = trim((string) $data['name']);
        abort_if($name === '', 422, 'Vui lòng nhập tên ca làm việc.');

        $active = array_key_exists('active', $data) ? (bool) $data['active'] : true;
        $rawCode = isset($data['code']) && trim((string) $data['code']) !== ''
            ? strtoupper(trim((string) $data['code']))
            : null;

        $execute = function () use ($branchId, $timing, $name, $active, $rawCode, $actorId): array {
            $code = $rawCode ?? DocumentSequenceService::next('CA', $branchId, 'global', 3);

            abort_if(
                DB::table('work_shifts')->where('code', $code)->exists(),
                422,
                'Mã ca làm việc đã tồn tại trong hệ thống.'
            );

            $insert = [
                'branch_id' => $branchId,
                'code' => $code,
                'name' => $name,
                'start_time' => $timing['start_time'],
                'end_time' => $timing['end_time'],
                'overnight' => $timing['overnight'],
                'break_minutes' => $timing['break_minutes'],
                'active' => $active,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $shiftId = (int) DB::table('work_shifts')->insertGetId($insert);

            AuditService::record(
                'd06.shift_created',
                'work_shift',
                $shiftId,
                [
                    'code' => $code,
                    'gross_minutes' => $timing['gross_minutes'],
                    'break_minutes' => $timing['break_minutes'],
                    'net_minutes' => $timing['net_minutes'],
                    'overnight' => $timing['overnight'],
                ],
                null,
                $insert,
                null,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'work_shift',
                'resource_id' => $shiftId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd06.shift.create',
                $idempotencyKey,
                [
                    'branch_id' => $branchId,
                    'code' => $rawCode,
                    'name' => $name,
                    'start_time' => $timing['start_time'],
                    'end_time' => $timing['end_time'],
                    'overnight' => $timing['overnight'],
                    'break_minutes' => $timing['break_minutes'],
                    'active' => $active,
                ],
                $execute,
                $actorId
            );

            return $this->findShiftOrFail((int) $result['resource_id']);
        }

        $result = DB::transaction($execute, 3);

        return $this->findShiftOrFail((int) $result['resource_id']);
    }

    /**
     * Cập nhật mẫu ca làm việc (D06.01, D06.02).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateShift(int $id, array $data, int $actorId): object
    {
        DB::transaction(function () use ($id, $data, $actorId): void {
            $existing = DB::table('work_shifts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy mẫu ca làm việc.');

            if ($existing->branch_id !== null) {
                RbacService::requireBranchAccess((int) $existing->branch_id);
            }

            $branchId = isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== ''
                ? (int) $data['branch_id']
                : (int) ($existing->branch_id ?? RbacService::defaultBranchId());

            RbacService::requireBranchAccess($branchId);
            abort_unless(
                DB::table('branches')->where('id', $branchId)->where('active', true)->exists(),
                422,
                'Cơ sở làm việc không tồn tại hoặc đang ngừng hoạt động.'
            );

            $timing = $this->resolveShiftOvernightAndMinutes(
                (string) ($data['start_time'] ?? substr((string) $existing->start_time, 0, 5)),
                (string) ($data['end_time'] ?? substr((string) $existing->end_time, 0, 5)),
                array_key_exists('overnight', $data) ? $data['overnight'] : null,
                (int) ($data['break_minutes'] ?? $existing->break_minutes)
            );

            $code = isset($data['code']) && trim((string) $data['code']) !== ''
                ? strtoupper(trim((string) $data['code']))
                : (string) $existing->code;

            abort_if(
                DB::table('work_shifts')->where('code', $code)->where('id', '!=', $id)->exists(),
                422,
                'Mã ca làm việc mới đã được sử dụng.'
            );

            $name = trim((string) ($data['name'] ?? $existing->name));
            abort_if($name === '', 422, 'Vui lòng nhập tên ca làm việc.');

            $update = [
                'branch_id' => $branchId,
                'code' => $code,
                'name' => $name,
                'start_time' => $timing['start_time'],
                'end_time' => $timing['end_time'],
                'overnight' => $timing['overnight'],
                'break_minutes' => $timing['break_minutes'],
                'active' => array_key_exists('active', $data) ? (bool) $data['active'] : (bool) $existing->active,
                'updated_at' => now(),
            ];

            DB::table('work_shifts')->where('id', $id)->update($update);

            $beforeArr = (array) $existing;
            $afterArr = array_merge($beforeArr, $update);
            $changes = AuditService::diff($beforeArr, $update);

            AuditService::record(
                'd06.shift_updated',
                'work_shift',
                $id,
                [
                    'changes' => $changes,
                    'gross_minutes' => $timing['gross_minutes'],
                    'net_minutes' => $timing['net_minutes'],
                ],
                $beforeArr,
                $afterArr,
                null,
                $branchId,
                $actorId
            );
        }, 3);

        return $this->findShiftOrFail($id);
    }

    public function toggleShiftActive(int $id, int $actorId): object
    {
        DB::transaction(function () use ($id, $actorId): void {
            $shift = DB::table('work_shifts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($shift !== null, 404, 'Không tìm thấy mẫu ca làm việc.');
            if ($shift->branch_id !== null) {
                RbacService::requireBranchAccess((int) $shift->branch_id);
            }

            $newState = ! (bool) $shift->active;
            DB::table('work_shifts')->where('id', $id)->update([
                'active' => $newState,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.shift_toggled',
                'work_shift',
                $id,
                ['active' => $newState],
                ['active' => (bool) $shift->active],
                ['active' => $newState],
                null,
                $shift->branch_id !== null ? (int) $shift->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findShiftOrFail($id);
    }

    /**
     * Phân ca cho nhân viên, chặn trùng ca kể cả ca qua ngày (D06.03).
     *
     * @param  array<string, mixed>  $data
     */
    public function assignSchedule(array $data, ?string $idempotencyKey, int $actorId): object
    {
        $userId = (int) $data['user_id'];
        $shiftId = (int) $data['work_shift_id'];
        $workDate = CarbonImmutable::parse((string) $data['work_date'])->toDateString();
        $status = (string) ($data['status'] ?? 'scheduled');
        abort_unless(in_array($status, ['scheduled', 'draft', 'registered'], true), 422, 'Trạng thái phân ca không hợp lệ.');
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        $execute = function () use ($userId, $shiftId, $workDate, $status, $note, $data, $actorId): array {
            $user = $this->assertSchedulableUser($userId);
            $shift = $this->assertActiveShift($shiftId);

            $branchId = isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== ''
                ? (int) $data['branch_id']
                : (int) ($shift->branch_id ?? $user->branch_id ?? RbacService::defaultBranchId());

            RbacService::requireBranchAccess($branchId);

            $this->assertNoScheduleConflict($userId, $workDate, $shift);

            $insert = [
                'user_id' => $userId,
                'work_shift_id' => $shiftId,
                'branch_id' => $branchId,
                'work_date' => $workDate,
                'status' => $status,
                'note' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $scheduleId = (int) DB::table('work_schedules')->insertGetId($insert);

            AuditService::record(
                'd06.schedule_assigned',
                'work_schedule',
                $scheduleId,
                [
                    'user_id' => $userId,
                    'work_shift_id' => $shiftId,
                    'shift_code' => $shift->code,
                    'work_date' => $workDate,
                    'status' => $status,
                ],
                null,
                $insert,
                $note,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'work_schedule',
                'resource_id' => $scheduleId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd06.schedule.assign',
                $idempotencyKey,
                [
                    'user_id' => $userId,
                    'work_shift_id' => $shiftId,
                    'work_date' => $workDate,
                    'status' => $status,
                    'note' => $note,
                ],
                $execute,
                $actorId
            );

            return $this->findScheduleOrFail((int) $result['resource_id']);
        }

        $result = DB::transaction($execute, 3);

        return $this->findScheduleOrFail((int) $result['resource_id']);
    }

    /**
     * Nhân viên tự đăng ký ca làm khả dụng (D06.08).
     */
    public function registerShift(int $userId, int $shiftId, string $workDate, ?string $note, ?string $idempotencyKey, int $actorId): object
    {
        return $this->assignSchedule([
            'user_id' => $userId,
            'work_shift_id' => $shiftId,
            'work_date' => $workDate,
            'status' => 'registered',
            'note' => $note,
        ], $idempotencyKey, $actorId);
    }

    /**
     * Duyệt lịch đăng ký / lịch nháp thành lịch chính thức.
     */
    public function approveSchedule(int $scheduleId, int $actorId): object
    {
        DB::transaction(function () use ($scheduleId, $actorId): void {
            $schedule = DB::table('work_schedules')->where('id', $scheduleId)->lockForUpdate()->first();
            abort_unless($schedule !== null, 404, 'Không tìm thấy lịch phân ca.');
            abort_unless(
                in_array($schedule->status, ['registered', 'draft'], true),
                422,
                'Chỉ có thể duyệt lịch ở trạng thái đăng ký hoặc nháp.'
            );
            if ($schedule->branch_id !== null) {
                RbacService::requireBranchAccess((int) $schedule->branch_id);
            }

            $shift = $this->assertActiveShift((int) $schedule->work_shift_id);
            $this->assertNoScheduleConflict((int) $schedule->user_id, (string) $schedule->work_date, $shift, $scheduleId);

            DB::table('work_schedules')->where('id', $scheduleId)->update([
                'status' => 'scheduled',
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.schedule_approved',
                'work_schedule',
                $scheduleId,
                ['from_status' => $schedule->status, 'to_status' => 'scheduled'],
                ['status' => $schedule->status],
                ['status' => 'scheduled'],
                null,
                $schedule->branch_id !== null ? (int) $schedule->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findScheduleOrFail($scheduleId);
    }

    public function cancelSchedule(int $scheduleId, ?string $reason, int $actorId): object
    {
        DB::transaction(function () use ($scheduleId, $reason, $actorId): void {
            $schedule = DB::table('work_schedules')->where('id', $scheduleId)->lockForUpdate()->first();
            abort_unless($schedule !== null, 404, 'Không tìm thấy lịch phân ca.');
            abort_if(
                in_array($schedule->status, ['completed', 'absent', 'cancelled'], true),
                422,
                'Không thể hủy lịch làm việc đã hoàn thành, vắng mặt hoặc đã hủy trước đó.'
            );
            if ($schedule->branch_id !== null) {
                RbacService::requireBranchAccess((int) $schedule->branch_id);
            }

            DB::table('work_schedules')->where('id', $scheduleId)->update([
                'status' => 'cancelled',
                'note' => $reason !== null && trim($reason) !== '' ? trim($reason) : $schedule->note,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.schedule_cancelled',
                'work_schedule',
                $scheduleId,
                ['from_status' => $schedule->status],
                ['status' => $schedule->status],
                ['status' => 'cancelled'],
                $reason !== null ? trim($reason) : null,
                $schedule->branch_id !== null ? (int) $schedule->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findScheduleOrFail($scheduleId);
    }

    /**
     * Xem lịch làm việc theo ngày / tuần / tháng (D06.04..D06.06).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getScheduleCalendar(array $filters): array
    {
        $view = in_array($filters['view'] ?? 'week', ['day', 'week', 'month'], true)
            ? (string) ($filters['view'] ?? 'week')
            : 'week';

        $anchor = ! empty($filters['date'])
            ? CarbonImmutable::parse((string) $filters['date'])
            : now()->toImmutable()->startOfDay();

        if ($view === 'day') {
            $startDate = $anchor;
            $endDate = $anchor;
        } elseif ($view === 'month') {
            $startDate = $anchor->startOfMonth();
            $endDate = $anchor->endOfMonth();
        } else {
            $startDate = $anchor->startOfWeek(CarbonImmutable::MONDAY);
            $endDate = $anchor->endOfWeek(CarbonImmutable::SUNDAY);
        }

        $query = DB::table('work_schedules as ws')
            ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
            ->join('users as u', 'u.id', '=', 'ws.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('branches as b', 'b.id', '=', 'ws.branch_id')
            ->whereBetween('ws.work_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->select([
                'ws.*',
                's.code as shift_code',
                's.name as shift_name',
                's.start_time',
                's.end_time',
                's.overnight',
                's.break_minutes',
                'u.name as user_name',
                'u.role as user_role',
                'e.code as employee_code',
                'e.full_name as employee_name',
                'e.department as department',
                'b.name as branch_name',
            ]);

        if (! empty($filters['branch_id'])) {
            $query->where('ws.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['department'])) {
            $query->where('e.department', (string) $filters['department']);
        }
        if (! empty($filters['user_id'])) {
            $query->where('ws.user_id', (int) $filters['user_id']);
        }

        $rows = $query->orderBy('ws.work_date')
            ->orderBy('s.start_time')
            ->orderBy('u.name')
            ->get()
            ->map(function (object $row): object {
                $timing = $this->computeShiftTimingFromRow($row);
                $row->gross_minutes = $timing['gross_minutes'];
                $row->net_minutes = $timing['net_minutes'];
                $row->start_hm = substr((string) $row->start_time, 0, 5);
                $row->end_hm = substr((string) $row->end_time, 0, 5);
                $row->display_name = $row->employee_name ?: $row->user_name;

                return $row;
            });

        $dates = [];
        $cursor = $startDate;
        while ($cursor->lte($endDate)) {
            $dates[] = $cursor->toDateString();
            $cursor = $cursor->addDay();
        }

        return [
            'view' => $view,
            'anchor_date' => $anchor->toDateString(),
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'dates' => $dates,
            'schedules' => $rows,
            'by_date' => $rows->groupBy('work_date'),
        ];
    }

    /**
     * Sao chép lịch làm việc từ kỳ nguồn sang kỳ đích dưới dạng nháp/lịch mới, tự kiểm tra xung đột (D06.07).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function copySchedule(array $data, ?string $idempotencyKey, int $actorId): array
    {
        $sourceStart = CarbonImmutable::parse((string) $data['source_start_date'])->toDateString();
        $sourceEnd = CarbonImmutable::parse((string) $data['source_end_date'])->toDateString();
        $targetStart = CarbonImmutable::parse((string) $data['target_start_date'])->toDateString();
        $targetStatus = in_array($data['target_status'] ?? 'draft', ['draft', 'scheduled'], true)
            ? (string) ($data['target_status'] ?? 'draft')
            : 'draft';
        $conflictMode = in_array($data['conflict_mode'] ?? 'skip', ['skip', 'abort'], true)
            ? (string) ($data['conflict_mode'] ?? 'skip')
            : 'skip';

        abort_if($sourceEnd < $sourceStart, 422, 'Ngày kết thúc nguồn phải lớn hơn hoặc bằng ngày bắt đầu nguồn.');

        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
        if ($branchId !== null) {
            RbacService::requireBranchAccess($branchId);
        }
        $department = ! empty($data['department']) ? (string) $data['department'] : null;
        $userId = ! empty($data['user_id']) ? (int) $data['user_id'] : null;

        $execute = function () use ($sourceStart, $sourceEnd, $targetStart, $targetStatus, $conflictMode, $branchId, $department, $userId, $actorId): array {
            $query = DB::table('work_schedules as ws')
                ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
                ->join('users as u', 'u.id', '=', 'ws.user_id')
                ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
                ->whereBetween('ws.work_date', [$sourceStart, $sourceEnd])
                ->whereIn('ws.status', ['scheduled', 'registered', 'completed', 'draft'])
                ->select([
                    'ws.*',
                    's.name as shift_name',
                    's.code as shift_code',
                    's.start_time',
                    's.end_time',
                    's.overnight',
                    's.break_minutes',
                    's.active as shift_active',
                    'u.name as user_name',
                    'u.active as user_active',
                    'e.full_name as employee_name',
                    'e.status as employee_status',
                ]);

            if ($branchId !== null) {
                $query->where('ws.branch_id', $branchId);
            }
            if ($department !== null) {
                $query->where('e.department', $department);
            }
            if ($userId !== null) {
                $query->where('ws.user_id', $userId);
            }

            $sourceRows = $query->orderBy('ws.work_date')->orderBy('ws.id')->get();
            abort_if($sourceRows->isEmpty(), 422, 'Không có lịch làm việc nào trong khoảng thời gian nguồn để sao chép.');

            $offsetDays = CarbonImmutable::parse($sourceStart)->diffInDays(CarbonImmutable::parse($targetStart), false);
            $createdIds = [];
            $skipped = [];

            foreach ($sourceRows as $src) {
                $targetDate = CarbonImmutable::parse((string) $src->work_date)->addDays($offsetDays)->toDateString();
                $displayName = $src->employee_name ?: $src->user_name;

                if (! (bool) $src->user_active || $src->employee_status === 'resigned') {
                    $reason = 'Tài khoản hoặc hồ sơ nhân viên đã ngừng hoạt động.';
                    if ($conflictMode === 'abort') {
                        abort(422, $displayName.' ('.$targetDate.'): '.$reason);
                    }
                    $skipped[] = [
                        'user_id' => (int) $src->user_id,
                        'name' => $displayName,
                        'work_date' => $targetDate,
                        'shift_name' => $src->shift_name,
                        'reason' => $reason,
                    ];

                    continue;
                }

                if (! (bool) $src->shift_active) {
                    $reason = 'Mẫu ca đã bị tắt.';
                    if ($conflictMode === 'abort') {
                        abort(422, $displayName.' ('.$targetDate.'): '.$reason);
                    }
                    $skipped[] = [
                        'user_id' => (int) $src->user_id,
                        'name' => $displayName,
                        'work_date' => $targetDate,
                        'shift_name' => $src->shift_name,
                        'reason' => $reason,
                    ];

                    continue;
                }

                $conflictMessage = $this->findConflictMessage((int) $src->user_id, $targetDate, $src);
                if ($conflictMessage !== null) {
                    if ($conflictMode === 'abort') {
                        abort(422, $displayName.' ('.$targetDate.'): '.$conflictMessage);
                    }
                    $skipped[] = [
                        'user_id' => (int) $src->user_id,
                        'name' => $displayName,
                        'work_date' => $targetDate,
                        'shift_name' => $src->shift_name,
                        'reason' => $conflictMessage,
                    ];

                    continue;
                }

                $newId = (int) DB::table('work_schedules')->insertGetId([
                    'user_id' => (int) $src->user_id,
                    'work_shift_id' => (int) $src->work_shift_id,
                    'branch_id' => (int) $src->branch_id,
                    'work_date' => $targetDate,
                    'status' => $targetStatus,
                    'note' => 'Sao chép từ '.$src->work_date,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdIds[] = $newId;
            }

            AuditService::record(
                'd06.schedule_copied',
                'work_schedule',
                $createdIds[0] ?? 0,
                [
                    'source_start_date' => $sourceStart,
                    'source_end_date' => $sourceEnd,
                    'target_start_date' => $targetStart,
                    'target_status' => $targetStatus,
                    'created_count' => count($createdIds),
                    'skipped_count' => count($skipped),
                ],
                null,
                null,
                null,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'work_schedule_copy',
                'resource_id' => $createdIds[0] ?? 0,
                'created_count' => count($createdIds),
                'skipped_count' => count($skipped),
                'created_ids' => $createdIds,
                'skipped' => $skipped,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd06.schedule.copy',
                $idempotencyKey,
                [
                    'source_start_date' => $sourceStart,
                    'source_end_date' => $sourceEnd,
                    'target_start_date' => $targetStart,
                    'target_status' => $targetStatus,
                    'conflict_mode' => $conflictMode,
                    'branch_id' => $branchId,
                    'department' => $department,
                    'user_id' => $userId,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Xuất bản các lịch nháp trong khoảng thời gian thành lịch chính thức.
     */
    public function publishDraftSchedules(string $startDate, string $endDate, ?int $branchId, int $actorId): int
    {
        $from = CarbonImmutable::parse($startDate)->toDateString();
        $to = CarbonImmutable::parse($endDate)->toDateString();
        abort_if($to < $from, 422, 'Khoảng ngày xuất bản không hợp lệ.');

        if ($branchId !== null) {
            RbacService::requireBranchAccess($branchId);
        }

        return DB::transaction(function () use ($from, $to, $branchId, $actorId): int {
            $query = DB::table('work_schedules')
                ->whereBetween('work_date', [$from, $to])
                ->where('status', 'draft');

            if ($branchId !== null) {
                $query->where('branch_id', $branchId);
            }

            $drafts = $query->lockForUpdate()->get();
            if ($drafts->isEmpty()) {
                return 0;
            }

            $ids = $drafts->pluck('id')->all();
            DB::table('work_schedules')->whereIn('id', $ids)->update([
                'status' => 'scheduled',
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.schedules_published',
                'work_schedule',
                (int) $ids[0],
                ['from' => $from, 'to' => $to, 'count' => count($ids), 'schedule_ids' => $ids],
                null,
                null,
                null,
                $branchId,
                $actorId
            );

            return count($ids);
        }, 3);
    }

    /**
     * Nhân viên yêu cầu đổi ca (D06.09).
     *
     * @param  array<string, mixed>  $data
     */
    public function requestShiftSwap(array $data, int $actorId): object
    {
        $scheduleId = (int) $data['work_schedule_id'];
        $swapWithUserId = (int) $data['swap_with_user_id'];
        $targetScheduleId = ! empty($data['target_schedule_id']) ? (int) $data['target_schedule_id'] : null;
        $note = trim((string) ($data['reason'] ?? ''));
        abort_if(mb_strlen($note) < 5, 422, 'Vui lòng nhập lý do đổi ca tối thiểu 5 ký tự.');

        $requestId = DB::transaction(function () use ($scheduleId, $swapWithUserId, $targetScheduleId, $note, $actorId): int {
            $src = DB::table('work_schedules')->where('id', $scheduleId)->lockForUpdate()->first();
            abort_unless($src !== null, 404, 'Không tìm thấy ca làm việc cần đổi.');
            abort_unless(
                in_array($src->status, ['scheduled', 'registered'], true),
                422,
                'Chỉ có thể yêu cầu đổi ca ở trạng thái đã phân ca hoặc đã đăng ký.'
            );
            abort_if((int) $src->user_id === $swapWithUserId, 422, 'Không thể yêu cầu đổi ca với chính mình.');

            $this->assertSchedulableUser($swapWithUserId);

            $target = null;
            if ($targetScheduleId !== null) {
                $target = DB::table('work_schedules')->where('id', $targetScheduleId)->lockForUpdate()->first();
                abort_unless($target !== null, 404, 'Không tìm thấy ca đối ứng của người thay thế.');
                abort_unless((int) $target->user_id === $swapWithUserId, 422, 'Ca đối ứng không thuộc về nhân viên được chọn thay thế.');
                abort_unless(
                    in_array($target->status, ['scheduled', 'registered'], true),
                    422,
                    'Ca đối ứng không ở trạng thái khả dụng để đổi.'
                );
            }

            $meta = [
                'note' => $note,
                'schedule_id' => $scheduleId,
                'target_schedule_id' => $targetScheduleId,
                'prev_status' => $src->status,
                'target_prev_status' => $target?->status,
            ];

            $reqId = (int) DB::table('leave_requests')->insertGetId([
                'user_id' => (int) $src->user_id,
                'kind' => 'shift_swap',
                'start_date' => $src->work_date,
                'end_date' => $target ? $target->work_date : $src->work_date,
                'swap_with_user_id' => $swapWithUserId,
                'reason' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('work_schedules')->where('id', $scheduleId)->update([
                'status' => 'pending_swap',
                'updated_at' => now(),
            ]);
            if ($target !== null) {
                DB::table('work_schedules')->where('id', $target->id)->update([
                    'status' => 'pending_swap',
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd06.shift_swap_requested',
                'leave_request',
                $reqId,
                [
                    'schedule_id' => $scheduleId,
                    'target_schedule_id' => $targetScheduleId,
                    'from_user_id' => (int) $src->user_id,
                    'swap_with_user_id' => $swapWithUserId,
                ],
                null,
                null,
                $note,
                $src->branch_id !== null ? (int) $src->branch_id : null,
                $actorId
            );

            return $reqId;
        }, 3);

        return $this->findLeaveOrSwapOrFail($requestId);
    }

    /**
     * Quản lý phê duyệt hoặc từ chối đổi ca nguyên tử trong DB::transaction (D06.10).
     */
    public function reviewShiftSwap(int $requestId, string $decision, ?string $reviewNote, int $actorId): object
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422, 'Quyết định xử lý đổi ca không hợp lệ.');

        DB::transaction(function () use ($requestId, $decision, $reviewNote, $actorId): void {
            $req = DB::table('leave_requests')->where('id', $requestId)->lockForUpdate()->first();
            abort_unless($req !== null && $req->kind === 'shift_swap', 404, 'Không tìm thấy yêu cầu đổi ca.');
            abort_if($req->status !== 'pending', 409, 'Yêu cầu đổi ca này đã được xử lý trước đó.');

            $meta = $this->parseSwapReason((string) $req->reason);
            $srcId = (int) ($meta['schedule_id'] ?? 0);
            $targetId = isset($meta['target_schedule_id']) && $meta['target_schedule_id'] ? (int) $meta['target_schedule_id'] : null;

            $src = DB::table('work_schedules')->where('id', $srcId)->lockForUpdate()->first();
            abort_unless($src !== null, 404, 'Lịch ca gốc không còn tồn tại.');

            if ($src->branch_id !== null) {
                RbacService::requireBranchAccess((int) $src->branch_id);
            }

            $target = $targetId !== null
                ? DB::table('work_schedules')->where('id', $targetId)->lockForUpdate()->first()
                : null;

            if ($decision === 'reject') {
                if ($src->status === 'pending_swap') {
                    DB::table('work_schedules')->where('id', $src->id)->update([
                        'status' => $meta['prev_status'] ?? 'scheduled',
                        'updated_at' => now(),
                    ]);
                }
                if ($target !== null && $target->status === 'pending_swap') {
                    DB::table('work_schedules')->where('id', $target->id)->update([
                        'status' => $meta['target_prev_status'] ?? 'scheduled',
                        'updated_at' => now(),
                    ]);
                }

                DB::table('leave_requests')->where('id', $requestId)->update([
                    'status' => 'rejected',
                    'approved_by' => $actorId,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    'd06.shift_swap_rejected',
                    'leave_request',
                    $requestId,
                    ['schedule_id' => $srcId, 'target_schedule_id' => $targetId],
                    ['status' => 'pending'],
                    ['status' => 'rejected'],
                    $reviewNote !== null ? trim($reviewNote) : null,
                    $src->branch_id !== null ? (int) $src->branch_id : null,
                    $actorId
                );

                return;
            }

            // Approve atomic swap
            $swapUserId = (int) $req->swap_with_user_id;
            $this->assertSchedulableUser($swapUserId);
            $this->assertSchedulableUser((int) $req->user_id);

            $srcShift = $this->assertActiveShift((int) $src->work_shift_id);
            $ignoreIds = array_values(array_filter([$src->id, $target?->id]));

            // Kiểm tra xung đột cho người nhận ca nguồn
            $this->assertNoScheduleConflict($swapUserId, (string) $src->work_date, $srcShift, null, $ignoreIds);

            // Nếu đổi 2 chiều, kiểm tra xung đột cho người yêu cầu khi nhận ca đối ứng
            if ($target !== null) {
                $targetShift = $this->assertActiveShift((int) $target->work_shift_id);
                $this->assertNoScheduleConflict((int) $req->user_id, (string) $target->work_date, $targetShift, null, $ignoreIds);
            }

            DB::table('work_schedules')->where('id', $src->id)->update([
                'user_id' => $swapUserId,
                'status' => 'scheduled',
                'note' => trim(($src->note ? $src->note.' · ' : '').'Đổi ca #'.$requestId),
                'updated_at' => now(),
            ]);

            if ($target !== null) {
                DB::table('work_schedules')->where('id', $target->id)->update([
                    'user_id' => (int) $req->user_id,
                    'status' => 'scheduled',
                    'note' => trim(($target->note ? $target->note.' · ' : '').'Đổi ca #'.$requestId),
                    'updated_at' => now(),
                ]);
            }

            DB::table('leave_requests')->where('id', $requestId)->update([
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.shift_swap_approved',
                'leave_request',
                $requestId,
                [
                    'schedule_id' => $src->id,
                    'target_schedule_id' => $target?->id,
                    'from_user_id' => (int) $req->user_id,
                    'to_user_id' => $swapUserId,
                ],
                ['status' => 'pending'],
                ['status' => 'approved'],
                $reviewNote !== null ? trim($reviewNote) : null,
                $src->branch_id !== null ? (int) $src->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findLeaveOrSwapOrFail($requestId);
    }

    /**
     * Nhân viên gửi đơn xin nghỉ phép (D06.11).
     *
     * @param  array<string, mixed>  $data
     */
    public function requestLeave(array $data, int $actorId): object
    {
        $userId = (int) $data['user_id'];
        $kind = (string) $data['kind'];
        abort_unless(array_key_exists($kind, self::LEAVE_KINDS), 422, 'Loại nghỉ phép không hợp lệ.');

        $startDate = CarbonImmutable::parse((string) $data['start_date'])->toDateString();
        $endDate = CarbonImmutable::parse((string) $data['end_date'])->toDateString();
        abort_if($endDate < $startDate, 422, 'Ngày kết thúc nghỉ phải lớn hơn hoặc bằng ngày bắt đầu.');

        $reason = trim((string) ($data['reason'] ?? ''));
        abort_if(mb_strlen($reason) < 5, 422, 'Vui lòng nhập lý do xin nghỉ phép tối thiểu 5 ký tự.');

        $leaveId = DB::transaction(function () use ($userId, $kind, $startDate, $endDate, $reason, $actorId): int {
            $user = $this->assertSchedulableUser($userId);

            $overlap = DB::table('leave_requests')
                ->where('user_id', $userId)
                ->where('kind', '!=', 'shift_swap')
                ->whereIn('status', ['pending', 'approved'])
                ->where('start_date', '<=', $endDate)
                ->where('end_date', '>=', $startDate)
                ->exists();

            abort_if($overlap, 422, 'Đã có đơn xin nghỉ phép trùng khoảng thời gian này.');

            $id = (int) DB::table('leave_requests')->insertGetId([
                'user_id' => $userId,
                'kind' => $kind,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'swap_with_user_id' => null,
                'reason' => $reason,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.leave_requested',
                'leave_request',
                $id,
                ['user_id' => $userId, 'kind' => $kind, 'start_date' => $startDate, 'end_date' => $endDate],
                null,
                ['status' => 'pending'],
                $reason,
                $user->branch_id !== null ? (int) $user->branch_id : null,
                $actorId
            );

            return $id;
        }, 3);

        return $this->findLeaveOrSwapOrFail($leaveId);
    }

    /**
     * Phê duyệt / từ chối nghỉ phép, cập nhật work_schedules khi duyệt (D06.12).
     */
    public function reviewLeave(int $requestId, string $decision, ?string $reviewNote, int $actorId): object
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422, 'Quyết định duyệt nghỉ phép không hợp lệ.');

        DB::transaction(function () use ($requestId, $decision, $reviewNote, $actorId): void {
            $req = DB::table('leave_requests')->where('id', $requestId)->lockForUpdate()->first();
            abort_unless($req !== null && $req->kind !== 'shift_swap', 404, 'Không tìm thấy đơn xin nghỉ phép.');
            abort_if($req->status !== 'pending', 409, 'Đơn nghỉ phép này đã được xử lý trước đó.');

            $user = DB::table('users')->where('id', $req->user_id)->first();
            if ($user && $user->branch_id !== null) {
                RbacService::requireBranchAccess((int) $user->branch_id);
            }

            if ($decision === 'reject') {
                DB::table('leave_requests')->where('id', $requestId)->update([
                    'status' => 'rejected',
                    'approved_by' => $actorId,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    'd06.leave_rejected',
                    'leave_request',
                    $requestId,
                    ['user_id' => (int) $req->user_id, 'start_date' => $req->start_date, 'end_date' => $req->end_date],
                    ['status' => 'pending'],
                    ['status' => 'rejected'],
                    $reviewNote !== null ? trim($reviewNote) : null,
                    $user && $user->branch_id !== null ? (int) $user->branch_id : null,
                    $actorId
                );

                return;
            }

            DB::table('leave_requests')->where('id', $requestId)->update([
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);

            $affectedSchedules = DB::table('work_schedules')
                ->where('user_id', $req->user_id)
                ->whereBetween('work_date', [$req->start_date, $req->end_date])
                ->whereIn('status', ['scheduled', 'draft', 'registered', 'pending_swap'])
                ->lockForUpdate()
                ->get();

            $affectedIds = $affectedSchedules->pluck('id')->all();
            if ($affectedIds !== []) {
                DB::table('work_schedules')->whereIn('id', $affectedIds)->update([
                    'status' => 'leave_approved',
                    'note' => 'Nghỉ phép đã duyệt (#'.$requestId.')',
                    'updated_at' => now(),
                ]);
            }

            $days = CarbonImmutable::parse((string) $req->start_date)->diffInDays(CarbonImmutable::parse((string) $req->end_date)) + 1;

            AuditService::record(
                'd06.leave_approved',
                'leave_request',
                $requestId,
                [
                    'user_id' => (int) $req->user_id,
                    'kind' => $req->kind,
                    'start_date' => $req->start_date,
                    'end_date' => $req->end_date,
                    'days' => $days,
                    'affected_schedule_ids' => $affectedIds,
                ],
                ['status' => 'pending'],
                ['status' => 'approved'],
                $reviewNote !== null ? trim($reviewNote) : null,
                $user && $user->branch_id !== null ? (int) $user->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findLeaveOrSwapOrFail($requestId);
    }

    /**
     * Danh sách yêu cầu đổi ca và nghỉ phép.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listLeaveAndSwapRequests(array $filters = []): Collection
    {
        $query = DB::table('leave_requests as lr')
            ->join('users as u', 'u.id', '=', 'lr.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('users as sw', 'sw.id', '=', 'lr.swap_with_user_id')
            ->leftJoin('employees as swe', 'swe.user_id', '=', 'sw.id')
            ->leftJoin('users as ap', 'ap.id', '=', 'lr.approved_by')
            ->select([
                'lr.*',
                'u.name as user_name',
                'u.branch_id as user_branch_id',
                'e.full_name as employee_name',
                'e.code as employee_code',
                'sw.name as swap_user_name',
                'swe.full_name as swap_employee_name',
                'ap.name as approved_by_name',
            ]);

        if (! empty($filters['user_id'])) {
            $uid = (int) $filters['user_id'];
            $query->where(function ($sub) use ($uid): void {
                $sub->where('lr.user_id', $uid)
                    ->orWhere('lr.swap_with_user_id', $uid);
            });
        }
        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($query, (int) $filters['branch_id'], 'u.branch_id');
        }
        if (! empty($filters['status'])) {
            $query->where('lr.status', (string) $filters['status']);
        }
        if (! empty($filters['type']) && $filters['type'] === 'swap') {
            $query->where('lr.kind', 'shift_swap');
        } elseif (! empty($filters['type']) && $filters['type'] === 'leave') {
            $query->where('lr.kind', '!=', 'shift_swap');
        }

        return $query->orderByRaw("case lr.status when 'pending' then 0 when 'approved' then 1 else 2 end")
            ->orderByDesc('lr.id')
            ->get()
            ->map(function (object $row): object {
                $row->display_name = $row->employee_name ?: $row->user_name;
                $row->swap_display_name = $row->swap_employee_name ?: $row->swap_user_name;
                if ($row->kind === 'shift_swap') {
                    $meta = $this->parseSwapReason((string) $row->reason);
                    $row->display_reason = $meta['note'] ?? (string) $row->reason;
                    $row->swap_schedule_id = $meta['schedule_id'] ?? null;
                    $row->swap_target_schedule_id = $meta['target_schedule_id'] ?? null;
                } else {
                    $row->display_reason = (string) $row->reason;
                    $row->swap_schedule_id = null;
                    $row->swap_target_schedule_id = null;
                }

                return $row;
            });
    }

    public function findScheduleOrFail(int $id): object
    {
        $row = DB::table('work_schedules as ws')
            ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
            ->join('users as u', 'u.id', '=', 'ws.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('branches as b', 'b.id', '=', 'ws.branch_id')
            ->where('ws.id', $id)
            ->select([
                'ws.*',
                's.code as shift_code',
                's.name as shift_name',
                's.start_time',
                's.end_time',
                's.overnight',
                's.break_minutes',
                'u.name as user_name',
                'e.full_name as employee_name',
                'e.code as employee_code',
                'b.name as branch_name',
            ])
            ->first();

        abort_unless($row !== null, 404, 'Không tìm thấy lịch phân ca.');

        $timing = $this->computeShiftTimingFromRow($row);
        $row->id = (int) $row->id;
        $row->user_id = (int) $row->user_id;
        $row->work_shift_id = (int) $row->work_shift_id;
        $row->branch_id = $row->branch_id !== null ? (int) $row->branch_id : null;
        $row->overnight = (bool) $row->overnight;
        $row->break_minutes = (int) ($row->break_minutes ?? 0);
        $row->gross_minutes = $timing['gross_minutes'];
        $row->net_minutes = $timing['net_minutes'];
        $row->display_name = $row->employee_name ?: $row->user_name;

        return $row;
    }

    public function findLeaveOrSwapOrFail(int $id): object
    {
        $row = DB::table('leave_requests as lr')
            ->join('users as u', 'u.id', '=', 'lr.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('users as sw', 'sw.id', '=', 'lr.swap_with_user_id')
            ->leftJoin('employees as swe', 'swe.user_id', '=', 'sw.id')
            ->where('lr.id', $id)
            ->select([
                'lr.*',
                'u.name as user_name',
                'e.full_name as employee_name',
                'sw.name as swap_user_name',
                'swe.full_name as swap_employee_name',
            ])
            ->first();

        abort_unless($row !== null, 404, 'Không tìm thấy yêu cầu.');

        $row->id = (int) $row->id;
        $row->user_id = (int) $row->user_id;
        $row->swap_with_user_id = $row->swap_with_user_id !== null ? (int) $row->swap_with_user_id : null;
        $row->display_name = $row->employee_name ?: $row->user_name;
        $row->swap_display_name = $row->swap_employee_name ?: $row->swap_user_name;
        if ($row->kind === 'shift_swap') {
            $meta = $this->parseSwapReason((string) $row->reason);
            $row->display_reason = $meta['note'] ?? (string) $row->reason;
            $row->swap_schedule_id = $meta['schedule_id'] ?? null;
            $row->swap_target_schedule_id = $meta['target_schedule_id'] ?? null;
        } else {
            $row->display_reason = (string) $row->reason;
        }

        return $row;
    }

    /**
     * Tính toán và kiểm tra hợp lệ quy tắc qua ngày & thời gian nghỉ giữa ca.
     *
     * @return array{start_time: string, end_time: string, overnight: bool, gross_minutes: int, break_minutes: int, net_minutes: int}
     */
    public function resolveShiftOvernightAndMinutes(string $startTime, string $endTime, mixed $overnightInput, int $breakMinutes): array
    {
        $startMin = $this->parseTimeToMinutes($startTime);
        $endMin = $this->parseTimeToMinutes($endTime);

        abort_if($startMin === $endMin, 422, 'Giờ kết thúc ca phải khác giờ bắt đầu ca.');

        if ($overnightInput === null || $overnightInput === '') {
            $overnight = $endMin < $startMin;
        } else {
            $parsed = filter_var($overnightInput, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            abort_if($parsed === null, 422, 'Giá trị ca qua ngày không hợp lệ.');
            $overnight = $parsed;
            abort_if(! $overnight && $endMin < $startMin, 422, 'Ca có giờ kết thúc nhỏ hơn giờ bắt đầu phải bật chế độ qua ngày.');
            abort_if($overnight && $endMin > $startMin, 422, 'Chế độ qua ngày chỉ áp dụng khi giờ kết thúc nhỏ hơn giờ bắt đầu.');
        }

        $grossMinutes = $overnight ? (1440 - $startMin) + $endMin : ($endMin - $startMin);

        abort_if($breakMinutes < 0, 422, 'Thời gian nghỉ giữa ca không được âm.');
        abort_if($breakMinutes >= $grossMinutes, 422, 'Thời gian nghỉ giữa ca phải nhỏ hơn tổng thời lượng ca.');

        return [
            'start_time' => sprintf('%02d:%02d', intdiv($startMin, 60), $startMin % 60),
            'end_time' => sprintf('%02d:%02d', intdiv($endMin, 60), $endMin % 60),
            'overnight' => $overnight,
            'gross_minutes' => $grossMinutes,
            'break_minutes' => $breakMinutes,
            'net_minutes' => $grossMinutes - $breakMinutes,
        ];
    }

    /**
     * Khoảng thời gian thực tế [start, end) của một mẫu ca trên ngày làm việc cụ thể.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function shiftIntervalForDate(string $workDate, object $shift): array
    {
        $startHm = substr((string) $shift->start_time, 0, 5);
        $endHm = substr((string) $shift->end_time, 0, 5);
        $start = CarbonImmutable::createFromFormat('Y-m-d H:i', $workDate.' '.$startHm);
        $overnight = (bool) $shift->overnight || $endHm <= $startHm;
        $endDate = $overnight ? $start->addDay()->toDateString() : $workDate;
        $end = CarbonImmutable::createFromFormat('Y-m-d H:i', $endDate.' '.$endHm);

        return ['start' => $start, 'end' => $end];
    }

    public function assertNoScheduleConflict(
        int $userId,
        string $workDate,
        object $shift,
        ?int $ignoreScheduleId = null,
        ?array $ignoreScheduleIds = null
    ): void {
        $conflict = $this->findConflictMessage($userId, $workDate, $shift, $ignoreScheduleId, $ignoreScheduleIds);
        abort_if($conflict !== null, 422, $conflict ?? '');
    }

    private function findConflictMessage(
        int $userId,
        string $workDate,
        object $shift,
        ?int $ignoreScheduleId = null,
        ?array $ignoreScheduleIds = null
    ): ?string {
        $hasApprovedLeave = DB::table('leave_requests')
            ->where('user_id', $userId)
            ->where('kind', '!=', 'shift_swap')
            ->where('status', 'approved')
            ->where('start_date', '<=', $workDate)
            ->where('end_date', '>=', $workDate)
            ->exists();

        if ($hasApprovedLeave) {
            return 'Nhân viên đã có đơn nghỉ phép được duyệt trong ngày '.$workDate.'.';
        }

        $candidate = $this->shiftIntervalForDate($workDate, $shift);
        $anchor = CarbonImmutable::parse($workDate);
        $prevDate = $anchor->subDay()->toDateString();
        $nextDate = $anchor->addDay()->toDateString();

        $excludeIds = $ignoreScheduleIds ?? [];
        if ($ignoreScheduleId !== null) {
            $excludeIds[] = $ignoreScheduleId;
        }
        $excludeIds = array_values(array_unique(array_map('intval', $excludeIds)));

        $existingQuery = DB::table('work_schedules as ws')
            ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
            ->where('ws.user_id', $userId)
            ->whereIn('ws.work_date', [$prevDate, $workDate, $nextDate])
            ->whereIn('ws.status', self::ACTIVE_CONFLICT_STATUSES)
            ->select([
                'ws.id',
                'ws.work_date',
                's.name as shift_name',
                's.start_time',
                's.end_time',
                's.overnight',
            ]);

        if ($excludeIds !== []) {
            $existingQuery->whereNotIn('ws.id', $excludeIds);
        }

        $existingRows = $existingQuery->get();

        foreach ($existingRows as $existing) {
            $interval = $this->shiftIntervalForDate((string) $existing->work_date, $existing);
            if ($candidate['start']->lt($interval['end']) && $interval['start']->lt($candidate['end'])) {
                return sprintf(
                    'Trùng lịch làm việc với ca "%s" (%s - %s).',
                    $existing->shift_name,
                    $interval['start']->format('d/m H:i'),
                    $interval['end']->format('d/m H:i')
                );
            }
        }

        return null;
    }

    private function parseTimeToMinutes(string $time): int
    {
        $clean = trim($time);
        abort_unless(
            preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $clean, $matches) === 1,
            422,
            'Định dạng giờ ca làm việc phải là HH:MM (24 giờ).'
        );

        return ((int) $matches[1]) * 60 + ((int) $matches[2]);
    }

    private function enrichShift(object $shift): object
    {
        $timing = $this->computeShiftTimingFromRow($shift);
        $shift->id = (int) $shift->id;
        $shift->branch_id = $shift->branch_id !== null ? (int) $shift->branch_id : null;
        $shift->overnight = (bool) $shift->overnight;
        $shift->active = (bool) $shift->active;
        $shift->break_minutes = (int) ($shift->break_minutes ?? 0);
        $shift->start_hm = substr((string) $shift->start_time, 0, 5);
        $shift->end_hm = substr((string) $shift->end_time, 0, 5);
        $shift->gross_minutes = $timing['gross_minutes'];
        $shift->net_minutes = $timing['net_minutes'];

        return $shift;
    }

    /**
     * @return array{gross_minutes: int, net_minutes: int}
     */
    private function computeShiftTimingFromRow(object $row): array
    {
        $startMin = $this->parseTimeToMinutes(substr((string) $row->start_time, 0, 5));
        $endMin = $this->parseTimeToMinutes(substr((string) $row->end_time, 0, 5));
        $overnight = (bool) $row->overnight || $endMin <= $startMin;
        $gross = $overnight ? (1440 - $startMin) + $endMin : ($endMin - $startMin);
        $break = max(0, (int) ($row->break_minutes ?? 0));

        return [
            'gross_minutes' => $gross,
            'net_minutes' => max(0, $gross - $break),
        ];
    }

    private function assertSchedulableUser(int $userId): object
    {
        $user = DB::table('users')->where('id', $userId)->first();
        abort_unless($user !== null && (! isset($user->active) || $user->active), 422, 'Tài khoản nhân viên không tồn tại hoặc đang bị khóa.');

        $employeeStatus = DB::table('employees')->where('user_id', $userId)->value('status');
        abort_if($employeeStatus === 'resigned', 422, 'Nhân viên đã nghỉ việc, không thể phân ca hoặc đăng ký lịch.');

        return $user;
    }

    private function assertActiveShift(int $shiftId): object
    {
        $shift = DB::table('work_shifts')->where('id', $shiftId)->first();
        abort_unless($shift !== null && (bool) $shift->active, 422, 'Mẫu ca làm việc không tồn tại hoặc đang tạm tắt.');

        return $shift;
    }

    /**
     * @return array<string, mixed>
     */
    public function parseSwapReason(string $reason): array
    {
        $decoded = json_decode($reason, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return ['note' => $reason];
    }
}
