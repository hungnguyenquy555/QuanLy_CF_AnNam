<?php

namespace App\Domains\Management\Services\D06_Attendance;

use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use App\Support\DailyWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Chấm công vào/ra, nghỉ giữa ca, đi muộn/về sớm, tăng ca, vắng mặt, điều chỉnh & tổng hợp công (D06.13..D06.23).
 */
class AttendanceService
{
    public const DEFAULT_TOLERANCE_MINUTES = 5;

    public const ATTENDANCE_STATUSES = [
        'open' => 'Đang trong ca',
        'present' => 'Đúng giờ',
        'late' => 'Đi muộn',
        'early_leave' => 'Về sớm',
        'late_early' => 'Đi muộn & Về sớm',
        'absent' => 'Vắng mặt',
    ];

    public const ADJUSTMENT_STATUSES = [
        'pending' => 'Chờ duyệt',
        'approved' => 'Đã duyệt',
        'rejected' => 'Từ chối',
    ];

    public const OVERTIME_STATUSES = [
        'none' => 'Không phát sinh',
        'pending' => 'Chờ xác nhận',
        'confirmed' => 'Đã xác nhận',
        'rejected' => 'Từ chối tăng ca',
    ];

    public function __construct(
        private readonly WorkScheduleService $schedules,
    ) {}

    /**
     * Chấm công vào ca dùng timestamp server, chặn trùng phiên đang mở (D06.13, D06.16).
     */
    public function checkIn(
        int $userId,
        ?string $note = null,
        ?string $idempotencyKey = null,
        ?int $actorId = null,
        int $toleranceMinutes = self::DEFAULT_TOLERANCE_MINUTES
    ): object {
        $resolvedActor = $actorId ?? $userId;
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;

        $execute = function () use ($userId, $cleanNote, $resolvedActor, $toleranceMinutes): array {
            $user = $this->assertActiveStaffUser($userId);
            $branchId = $user->branch_id !== null ? (int) $user->branch_id : RbacService::defaultBranchId();

            $hasOpen = DB::table('attendance_records')
                ->where('user_id', $userId)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->where('status', '!=', 'absent')
                ->lockForUpdate()
                ->exists();

            abort_if($hasOpen, 409, 'Nhân viên đang có phiên chấm công chưa check-out, không thể check-in trùng.');

            $now = now()->toImmutable();
            $matched = $this->findMatchingScheduleForTime($userId, $now);

            $workDate = $matched ? (string) $matched['schedule']->work_date : $now->toDateString();
            $lateMinutes = 0;

            if ($matched !== null) {
                $diff = (int) floor(($now->timestamp - $matched['start']->timestamp) / 60);
                if ($diff > $toleranceMinutes) {
                    $lateMinutes = $diff;
                }
            }

            $existing = DB::table('attendance_records')
                ->where('user_id', $userId)
                ->where('work_date', $workDate)
                ->first(['check_in_at', 'check_out_at', 'status']);
            if ($existing !== null) {
                abort(409, self::alreadyRecordedMessage($existing));
            }

            $status = $lateMinutes > 0 ? 'late' : 'open';
            $encodedNote = $this->encodeAttendanceMeta([
                'sid' => $matched ? (int) $matched['schedule']->id : null,
                'shid' => $matched ? (int) $matched['schedule']->work_shift_id : null,
                'late' => $lateMinutes,
                'tol' => $toleranceMinutes,
                'txt' => $cleanNote,
            ]);

            $recordId = (int) DB::table('attendance_records')->insertGetId([
                'user_id' => $userId,
                'work_date' => $workDate,
                'check_in_at' => $now->toDateTimeString(),
                'check_out_at' => null,
                'minutes' => 0,
                'status' => $status,
                'note' => $encodedNote,
                'created_by' => $resolvedActor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.checked_in',
                'attendance_record',
                $recordId,
                [
                    'user_id' => $userId,
                    'work_date' => $workDate,
                    'check_in_at' => $now->toDateTimeString(),
                    'schedule_id' => $matched ? (int) $matched['schedule']->id : null,
                    'late_minutes' => $lateMinutes,
                    'tolerance_minutes' => $toleranceMinutes,
                ],
                null,
                [
                    'status' => $status,
                    'check_in_at' => $now->toDateTimeString(),
                    'late_minutes' => $lateMinutes,
                ],
                $cleanNote,
                $branchId,
                $resolvedActor
            );

            return [
                'resource_type' => 'attendance_record',
                'resource_id' => $recordId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd06.attendance.checkin',
                $idempotencyKey,
                ['user_id' => $userId, 'note' => $cleanNote],
                $execute,
                $resolvedActor
            );

            return $this->findAttendanceOrFail((int) $result['resource_id']);
        }

        $result = DB::transaction($execute, 3);

        return $this->findAttendanceOrFail((int) $result['resource_id']);
    }

    /**
     * Chấm công ra ca: ghép lần vào mở gần nhất, xử lý ca qua ngày & nghỉ giữa ca, tính về sớm / tăng ca (D06.14..D06.18).
     */
    public function checkOut(
        int $userId,
        ?int $breakMinutesOverride = null,
        ?string $note = null,
        ?string $idempotencyKey = null,
        ?int $actorId = null,
        int $toleranceMinutes = self::DEFAULT_TOLERANCE_MINUTES,
        ?CarbonImmutable $at = null
    ): object {
        $resolvedActor = $actorId ?? $userId;
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        if ($breakMinutesOverride !== null) {
            abort_if($breakMinutesOverride < 0, 422, 'Thời gian nghỉ giữa ca không được âm.');
        }

        $execute = function () use ($userId, $breakMinutesOverride, $cleanNote, $resolvedActor, $toleranceMinutes, $at): array {
            $user = $this->assertActiveStaffUser($userId);
            $branchId = $user->branch_id !== null ? (int) $user->branch_id : RbacService::defaultBranchId();

            $record = DB::table('attendance_records')
                ->where('user_id', $userId)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->where('status', '!=', 'absent')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            abort_unless($record !== null, 422, 'Không tìm thấy phiên chấm công đang mở để check-out.');

            $checkInAt = CarbonImmutable::parse((string) $record->check_in_at);
            $checkOutAt = $at ?? now()->toImmutable();
            abort_if($checkOutAt->lt($checkInAt), 422, 'Thời gian check-out không thể sớm hơn thời gian check-in.');

            $grossMinutes = (int) floor(($checkOutAt->timestamp - $checkInAt->timestamp) / 60);
            $meta = $this->parseAttendanceMeta($record);

            $schedule = null;
            $shift = null;
            if (! empty($meta['schedule_id'])) {
                $schedule = DB::table('work_schedules')->where('id', (int) $meta['schedule_id'])->first();
                if ($schedule) {
                    $shift = DB::table('work_shifts')->where('id', (int) $schedule->work_shift_id)->first();
                }
            } else {
                $matched = $this->findMatchingScheduleForTime($userId, $checkInAt);
                if ($matched !== null) {
                    $schedule = $matched['schedule'];
                    $shift = $matched['shift'];
                }
            }

            $rawBreak = $breakMinutesOverride !== null
                ? $breakMinutesOverride
                : ($shift !== null ? max(0, (int) $shift->break_minutes) : 0);
            $appliedBreak = min($rawBreak, $grossMinutes);
            $netMinutes = max(0, $grossMinutes - $appliedBreak);

            $lateMinutes = (int) ($meta['late_minutes'] ?? 0);
            $earlyLeaveMinutes = 0;
            $overtimeMinutes = 0;
            $overtimeStatus = 'none';

            if ($shift !== null && $schedule !== null) {
                $interval = $this->schedules->shiftIntervalForDate((string) $schedule->work_date, $shift);
                $shiftGross = (int) floor(($interval['end']->timestamp - $interval['start']->timestamp) / 60);
                $shiftNet = max(0, $shiftGross - max(0, (int) $shift->break_minutes));

                $earlyDiff = (int) floor(($interval['end']->timestamp - $checkOutAt->timestamp) / 60);
                if ($earlyDiff > $toleranceMinutes) {
                    $earlyLeaveMinutes = $earlyDiff;
                }

                $afterEnd = (int) floor(($checkOutAt->timestamp - $interval['end']->timestamp) / 60);
                if ($afterEnd > $toleranceMinutes && $netMinutes > $shiftNet) {
                    $overtimeMinutes = min($afterEnd, $netMinutes - $shiftNet);
                    if ($overtimeMinutes > 0) {
                        $overtimeStatus = 'pending';
                    }
                }
            }

            $status = match (true) {
                $lateMinutes > 0 && $earlyLeaveMinutes > 0 => 'late_early',
                $lateMinutes > 0 => 'late',
                $earlyLeaveMinutes > 0 => 'early_leave',
                default => 'present',
            };

            $encodedNote = $this->encodeAttendanceMeta([
                'sid' => $schedule?->id ? (int) $schedule->id : ($meta['schedule_id'] ?? null),
                'shid' => $shift?->id ? (int) $shift->id : ($meta['work_shift_id'] ?? null),
                'g' => $grossMinutes,
                'brk' => $appliedBreak,
                'late' => $lateMinutes,
                'early' => $earlyLeaveMinutes,
                'ot' => $overtimeMinutes,
                'ots' => $overtimeStatus,
                'tol' => $toleranceMinutes,
                'txt' => $cleanNote ?? ($meta['text'] ?? null),
            ]);

            DB::table('attendance_records')->where('id', $record->id)->update([
                'check_out_at' => $checkOutAt->toDateTimeString(),
                'minutes' => $netMinutes,
                'status' => $status,
                'note' => $encodedNote,
                'updated_at' => now(),
            ]);

            if ($schedule !== null && in_array($schedule->status, ['scheduled', 'registered'], true)) {
                DB::table('work_schedules')->where('id', $schedule->id)->update([
                    'status' => 'completed',
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd06.checked_out',
                'attendance_record',
                (int) $record->id,
                [
                    'user_id' => $userId,
                    'work_date' => $record->work_date,
                    'check_in_at' => $record->check_in_at,
                    'check_out_at' => $checkOutAt->toDateTimeString(),
                    'gross_minutes' => $grossMinutes,
                    'break_minutes' => $appliedBreak,
                    'net_minutes' => $netMinutes,
                    'late_minutes' => $lateMinutes,
                    'early_leave_minutes' => $earlyLeaveMinutes,
                    'overtime_minutes' => $overtimeMinutes,
                    'overtime_status' => $overtimeStatus,
                ],
                [
                    'status' => $record->status,
                    'check_out_at' => null,
                    'minutes' => (int) $record->minutes,
                ],
                [
                    'status' => $status,
                    'check_out_at' => $checkOutAt->toDateTimeString(),
                    'minutes' => $netMinutes,
                ],
                $cleanNote,
                $branchId,
                $resolvedActor
            );

            return [
                'resource_type' => 'attendance_record',
                'resource_id' => (int) $record->id,
                'status_code' => 200,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd06.attendance.checkout',
                $idempotencyKey,
                [
                    'user_id' => $userId,
                    'break_minutes' => $breakMinutesOverride,
                    'note' => $cleanNote,
                ],
                $execute,
                $resolvedActor
            );

            return $this->findAttendanceOrFail((int) $result['resource_id']);
        }

        $result = DB::transaction($execute, 3);

        return $this->findAttendanceOrFail((int) $result['resource_id']);
    }

    /**
     * Tự đóng các phiên chấm công đã qua giờ hết ca mà nhân viên chưa ra ca: giờ ra ghi đúng giờ hết ca,
     * kèm một yêu cầu điều chỉnh "chờ duyệt" để quản lý xác nhận giờ ra thực tế. Phiên không gắn lịch ca được bỏ qua.
     *
     * @return int Số phiên đã tự đóng.
     */
    public function autoCloseEndedShifts(?CarbonImmutable $now = null): int
    {
        return $this->runAutoClose($now)['closed'];
    }

    /**
     * Như autoCloseEndedShifts() nhưng cho biết cả số phiên không đóng được. Mỗi phiên xử lý riêng: một phiên lỗi
     * chỉ ghi cảnh báo, không chặn việc đóng ca của những người khác.
     *
     * @return array{closed: int, skipped: int, failed: int} skipped: tài khoản bị khóa, đã xóa hoặc đã nghỉ việc; failed: lỗi ngoài dự kiến.
     */
    public function runAutoClose(?CarbonImmutable $now = null): array
    {
        $now ??= now()->toImmutable();
        $result = ['closed' => 0, 'skipped' => 0, 'failed' => 0];
        $open = DB::table('attendance_records')->whereNotNull('check_in_at')->whereNull('check_out_at')
            ->where('status', '!=', 'absent')->orderBy('id')->get();

        foreach ($open as $record) {
            try {
                $end = $this->endedShiftTime($record, $now);
                if ($end === null) {
                    continue;
                }
                $blockReason = $this->staffBlockReason(DB::table('users')->where('id', $record->user_id)->first());
                if ($blockReason === null) {
                    $this->autoCloseRecord($record, $end);
                    $result['closed']++;
                } elseif (! DB::table('attendance_adjustments')->where('attendance_record_id', $record->id)->where('status', 'approved')->exists()) {
                    // Quản lý đã chốt giờ bằng bản điều chỉnh thì bảng công đã đúng, không cần nhắc nữa.
                    $result['skipped']++;
                    $this->warnAutoClose($record, $blockReason);
                }
            } catch (Throwable $exception) {
                $result['failed']++;
                $this->warnAutoClose($record, $exception);
            }
        }

        return $result;
    }

    /**
     * Giờ hết ca nếu ca của phiên này đã kết thúc; null khi phiên không gắn lịch ca hoặc chưa đến giờ.
     */
    private function endedShiftTime(object $record, CarbonImmutable $now): ?CarbonImmutable
    {
        $scheduleId = $this->parseAttendanceMeta($record)['schedule_id'];
        $schedule = $scheduleId ? DB::table('work_schedules')->where('id', $scheduleId)->first() : null;
        $shift = $schedule ? DB::table('work_shifts')->where('id', (int) $schedule->work_shift_id)->first() : null;
        if ($shift === null) {
            return null;
        }
        $end = $this->schedules->shiftIntervalForDate((string) $schedule->work_date, $shift)['end'];

        return $now->lt($end) || $end->lt(CarbonImmutable::parse((string) $record->check_in_at)) ? null : $end;
    }

    private function autoCloseRecord(object $record, CarbonImmutable $end): void
    {
        $endLabel = $end->format('H:i');
        $closedRecord = $this->checkOut(
            (int) $record->user_id,
            null,
            'Tự đóng ca lúc '.$endLabel.' vì chưa quét ra ca — chờ quản lý xác nhận.',
            'd06-auto-close-'.$record->id,
            (int) $record->user_id,
            self::DEFAULT_TOLERANCE_MINUTES,
            $end,
        );
        $alreadyPending = DB::table('attendance_adjustments')->where('attendance_record_id', $closedRecord->id)
            ->where('status', 'pending')->exists();
        if (! $alreadyPending) {
            $this->requestAdjustment([
                'attendance_record_id' => (int) $closedRecord->id,
                'proposed_check_in_at' => (string) $closedRecord->check_in_at,
                'proposed_check_out_at' => $end->toDateTimeString(),
                'reason' => 'Hệ thống tự đóng ca lúc '.$endLabel.' vì nhân viên chưa quét ra ca. Quản lý xác nhận giờ ra thực tế.',
            ], (int) $record->user_id);
        }
    }

    /**
     * Lệnh tự đóng ca chạy mỗi phút, nên cùng một bản ghi và cùng một lý do chỉ ghi nhật ký một lần mỗi ngày.
     */
    private function warnAutoClose(object $record, string|Throwable $reason): void
    {
        DailyWarning::write('d06:auto-close:'.$record->id, 'Không tự đóng được ca chấm công #'.$record->id.' của nhân viên #'.$record->user_id, $reason, [
            'record_id' => (int) $record->id,
            'user_id' => (int) $record->user_id,
            'work_date' => (string) $record->work_date,
        ]);
    }

    /**
     * Quản lý xác nhận hoặc từ chối giờ tăng ca phát sinh ngoài ca (D06.18).
     */
    public function confirmOvertime(
        int $attendanceId,
        string $decision,
        ?int $approvedOvertimeMinutes,
        ?string $reason,
        int $actorId
    ): object {
        abort_unless(in_array($decision, ['confirm', 'reject'], true), 422, 'Quyết định xác nhận tăng ca không hợp lệ.');

        DB::transaction(function () use ($attendanceId, $decision, $approvedOvertimeMinutes, $reason, $actorId): void {
            $record = DB::table('attendance_records')->where('id', $attendanceId)->lockForUpdate()->first();
            abort_unless($record !== null, 404, 'Không tìm thấy bản ghi chấm công.');
            abort_if($record->check_out_at === null, 422, 'Không thể xác nhận tăng ca cho ca chưa check-out.');

            $user = DB::table('users')->where('id', $record->user_id)->first();
            if ($user && $user->branch_id !== null) {
                RbacService::requireBranchAccess((int) $user->branch_id);
            }

            $meta = $this->parseAttendanceMeta($record);
            $detectedOt = (int) ($meta['overtime_minutes'] ?? 0);

            if ($decision === 'confirm') {
                $finalOt = $approvedOvertimeMinutes !== null ? $approvedOvertimeMinutes : $detectedOt;
                abort_if($finalOt <= 0, 422, 'Số phút tăng ca xác nhận phải lớn hơn 0.');
                if ($detectedOt > 0) {
                    abort_if($finalOt > $detectedOt, 422, 'Số phút tăng ca xác nhận không được vượt quá thời gian ngoài ca thực tế.');
                }
                $newOtStatus = 'confirmed';
            } else {
                $finalOt = $detectedOt;
                $newOtStatus = 'rejected';
            }

            $encodedNote = $this->encodeAttendanceMeta([
                'sid' => $meta['schedule_id'],
                'shid' => $meta['work_shift_id'],
                'g' => $meta['gross_minutes'],
                'brk' => $meta['break_minutes'],
                'late' => $meta['late_minutes'],
                'early' => $meta['early_leave_minutes'],
                'ot' => $finalOt,
                'ots' => $newOtStatus,
                'ot_by' => $actorId,
                'tol' => $meta['tolerance_minutes'],
                'txt' => $meta['text'],
            ]);

            DB::table('attendance_records')->where('id', $attendanceId)->update([
                'note' => $encodedNote,
                'updated_at' => now(),
            ]);

            AuditService::record(
                $decision === 'confirm' ? 'd06.overtime_confirmed' : 'd06.overtime_rejected',
                'attendance_record',
                $attendanceId,
                [
                    'user_id' => (int) $record->user_id,
                    'detected_overtime_minutes' => $detectedOt,
                    'approved_overtime_minutes' => $decision === 'confirm' ? $finalOt : 0,
                    'overtime_status' => $newOtStatus,
                ],
                ['overtime_status' => $meta['overtime_status'], 'overtime_minutes' => $detectedOt],
                ['overtime_status' => $newOtStatus, 'overtime_minutes' => $finalOt],
                $reason !== null ? trim($reason) : null,
                $user && $user->branch_id !== null ? (int) $user->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findAttendanceOrFail($attendanceId);
    }

    /**
     * Đánh dấu vắng mặt cho một lịch phân ca cụ thể sau đối chiếu (D06.19).
     */
    public function markAbsentForSchedule(int $scheduleId, ?string $reason, int $actorId): object
    {
        $recordId = DB::transaction(function () use ($scheduleId, $reason, $actorId): int {
            $schedule = DB::table('work_schedules')->where('id', $scheduleId)->lockForUpdate()->first();
            abort_unless($schedule !== null, 404, 'Không tìm thấy lịch phân ca.');
            abort_unless(
                in_array($schedule->status, ['scheduled', 'registered'], true),
                422,
                'Chỉ có thể đánh dấu vắng mặt cho lịch đã phân hoặc đã đăng ký.'
            );

            if ($schedule->branch_id !== null) {
                RbacService::requireBranchAccess((int) $schedule->branch_id);
            }

            $hasLeave = DB::table('leave_requests')
                ->where('user_id', $schedule->user_id)
                ->where('kind', '!=', 'shift_swap')
                ->where('status', 'approved')
                ->where('start_date', '<=', $schedule->work_date)
                ->where('end_date', '>=', $schedule->work_date)
                ->exists();

            abort_if($hasLeave, 422, 'Nhân viên có đơn nghỉ phép đã duyệt trong ngày này, không đánh dấu vắng không phép.');

            $hasAttendance = DB::table('attendance_records')
                ->where('user_id', $schedule->user_id)
                ->where('work_date', $schedule->work_date)
                ->exists();

            abort_if($hasAttendance, 422, 'Đã tồn tại dữ liệu chấm công cho nhân viên trong ngày này.');

            return $this->insertAbsentRecord($schedule, $reason, $actorId);
        }, 3);

        return $this->findAttendanceOrFail($recordId);
    }

    /**
     * Đối chiếu và đánh dấu vắng mặt hàng loạt cho ngày làm việc (D06.19).
     *
     * @return array{marked_count: int, record_ids: list<int>}
     */
    public function reconcileAbsentForDate(string $workDate, ?int $branchId, int $actorId): array
    {
        $date = CarbonImmutable::parse($workDate)->toDateString();
        if ($branchId !== null) {
            RbacService::requireBranchAccess($branchId);
        }

        return DB::transaction(function () use ($date, $branchId, $actorId): array {
            $query = DB::table('work_schedules')
                ->where('work_date', $date)
                ->whereIn('status', ['scheduled', 'registered']);

            if ($branchId !== null) {
                $query->where('branch_id', $branchId);
            }

            $candidates = $query->lockForUpdate()->get();
            $createdIds = [];

            foreach ($candidates as $schedule) {
                $hasLeave = DB::table('leave_requests')
                    ->where('user_id', $schedule->user_id)
                    ->where('kind', '!=', 'shift_swap')
                    ->where('status', 'approved')
                    ->where('start_date', '<=', $date)
                    ->where('end_date', '>=', $date)
                    ->exists();

                if ($hasLeave) {
                    continue;
                }

                $hasAttendance = DB::table('attendance_records')
                    ->where('user_id', $schedule->user_id)
                    ->where('work_date', $date)
                    ->exists();

                if ($hasAttendance) {
                    continue;
                }

                $createdIds[] = $this->insertAbsentRecord($schedule, 'Đối chiếu vắng mặt cuối ca', $actorId);
            }

            return [
                'marked_count' => count($createdIds),
                'record_ids' => $createdIds,
            ];
        }, 3);
    }

    /**
     * Nhân viên gửi yêu cầu điều chỉnh chấm công (vd: quên check-out) (D06.20).
     *
     * @param  array<string, mixed>  $data
     */
    public function requestAdjustment(array $data, int $actorId): object
    {
        $recordId = (int) $data['attendance_record_id'];
        $reason = trim((string) ($data['reason'] ?? ''));
        abort_if(mb_strlen($reason) < 5, 422, 'Vui lòng nhập lý do điều chỉnh chấm công tối thiểu 5 ký tự.');

        $adjustmentId = DB::transaction(function () use ($recordId, $data, $reason, $actorId): int {
            $record = DB::table('attendance_records')->where('id', $recordId)->lockForUpdate()->first();
            abort_unless($record !== null, 404, 'Không tìm thấy bản ghi chấm công.');

            $hasPending = DB::table('attendance_adjustments')
                ->where('attendance_record_id', $recordId)
                ->where('status', 'pending')
                ->exists();
            abort_if($hasPending, 422, 'Bản ghi chấm công này đang có yêu cầu điều chỉnh chờ duyệt.');

            $rawIn = ! empty($data['proposed_check_in_at'])
                ? (string) $data['proposed_check_in_at']
                : ($record->check_in_at ? (string) $record->check_in_at : null);

            $rawOut = ! empty($data['proposed_check_out_at'])
                ? (string) $data['proposed_check_out_at']
                : ($record->check_out_at ? (string) $record->check_out_at : null);

            abort_if($rawIn === null || $rawOut === null, 422, 'Vui lòng cung cấp đầy đủ giờ vào và giờ ra đề xuất.');

            $propIn = CarbonImmutable::parse($rawIn);
            $propOut = CarbonImmutable::parse($rawOut);
            abort_if($propOut->lte($propIn), 422, 'Giờ ra đề xuất phải sau giờ vào đề xuất.');

            $proposedMinutes = $this->computeProposedNetMinutes($record, $propIn, $propOut);

            $id = (int) DB::table('attendance_adjustments')->insertGetId([
                'attendance_record_id' => $recordId,
                'requested_by' => $actorId,
                'proposed_check_in_at' => $propIn->toDateTimeString(),
                'proposed_check_out_at' => $propOut->toDateTimeString(),
                'proposed_minutes' => $proposedMinutes,
                'reason' => $reason,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $user = DB::table('users')->where('id', $record->user_id)->first();
            AuditService::record(
                'd06.adjustment_requested',
                'attendance_adjustment',
                $id,
                [
                    'attendance_record_id' => $recordId,
                    'user_id' => (int) $record->user_id,
                    'proposed_check_in_at' => $propIn->toDateTimeString(),
                    'proposed_check_out_at' => $propOut->toDateTimeString(),
                    'proposed_minutes' => $proposedMinutes,
                ],
                null,
                ['status' => 'pending', 'proposed_minutes' => $proposedMinutes],
                $reason,
                $user && $user->branch_id !== null ? (int) $user->branch_id : null,
                $actorId
            );

            return $id;
        }, 3);

        return $this->findAdjustmentOrFail($adjustmentId);
    }

    /**
     * Quản lý phê duyệt / từ chối điều chỉnh chấm công — GIỮ NGUYÊN bản gốc attendance_records (D06.21).
     */
    public function reviewAdjustment(int $adjustmentId, string $decision, ?string $reviewNote, int $actorId): object
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422, 'Quyết định duyệt điều chỉnh không hợp lệ.');

        DB::transaction(function () use ($adjustmentId, $decision, $reviewNote, $actorId): void {
            $adj = DB::table('attendance_adjustments')->where('id', $adjustmentId)->lockForUpdate()->first();
            abort_unless($adj !== null, 404, 'Không tìm thấy yêu cầu điều chỉnh chấm công.');
            abort_if($adj->status !== 'pending', 409, 'Yêu cầu điều chỉnh chấm công này đã được xử lý trước đó.');

            $record = DB::table('attendance_records')->where('id', $adj->attendance_record_id)->lockForUpdate()->first();
            abort_unless($record !== null, 404, 'Không tìm thấy bản ghi chấm công gốc.');

            $user = DB::table('users')->where('id', $record->user_id)->first();
            if ($user && $user->branch_id !== null) {
                RbacService::requireBranchAccess((int) $user->branch_id);
            }

            if ($decision === 'reject') {
                DB::table('attendance_adjustments')->where('id', $adjustmentId)->update([
                    'status' => 'rejected',
                    'approved_by' => $actorId,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    'd06.adjustment_rejected',
                    'attendance_adjustment',
                    $adjustmentId,
                    ['attendance_record_id' => (int) $record->id, 'user_id' => (int) $record->user_id],
                    ['status' => 'pending'],
                    ['status' => 'rejected'],
                    $reviewNote !== null ? trim($reviewNote) : $adj->reason,
                    $user && $user->branch_id !== null ? (int) $user->branch_id : null,
                    $actorId
                );

                return;
            }

            $propIn = CarbonImmutable::parse((string) $adj->proposed_check_in_at);
            $propOut = CarbonImmutable::parse((string) $adj->proposed_check_out_at);
            $recomputedMinutes = $this->computeProposedNetMinutes($record, $propIn, $propOut);

            // TUYỆT ĐỐI KHÔNG GHI ĐÈ attendance_records gốc (check_in_at, check_out_at, minutes giữ nguyên).
            DB::table('attendance_adjustments')->where('id', $adjustmentId)->update([
                'proposed_minutes' => $recomputedMinutes,
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd06.adjustment_approved',
                'attendance_adjustment',
                $adjustmentId,
                [
                    'attendance_record_id' => (int) $record->id,
                    'user_id' => (int) $record->user_id,
                    'raw_check_in_at' => $record->check_in_at,
                    'raw_check_out_at' => $record->check_out_at,
                    'raw_minutes' => (int) $record->minutes,
                    'proposed_check_in_at' => $propIn->toDateTimeString(),
                    'proposed_check_out_at' => $propOut->toDateTimeString(),
                    'proposed_minutes' => $recomputedMinutes,
                    'raw_record_preserved' => true,
                ],
                [
                    'status' => 'pending',
                    'raw_minutes' => (int) $record->minutes,
                ],
                [
                    'status' => 'approved',
                    'proposed_minutes' => $recomputedMinutes,
                ],
                $reviewNote !== null ? trim($reviewNote) : $adj->reason,
                $user && $user->branch_id !== null ? (int) $user->branch_id : null,
                $actorId
            );
        }, 3);

        return $this->findAdjustmentOrFail($adjustmentId);
    }

    /**
     * Danh sách bản ghi chấm công kèm điều chỉnh đã duyệt mới nhất (nếu có).
     *
     * @param  array<string, mixed>  $filters
     */
    public function listAttendanceRecords(array $filters = []): Collection
    {
        $query = DB::table('attendance_records as ar')
            ->join('users as u', 'u.id', '=', 'ar.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('branches as b', 'b.id', '=', 'u.branch_id')
            ->select([
                'ar.*',
                'u.name as user_name',
                'u.branch_id as user_branch_id',
                'e.code as employee_code',
                'e.full_name as employee_name',
                'e.department as department',
                'b.name as branch_name',
            ]);

        if (! empty($filters['user_id'])) {
            $query->where('ar.user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($query, (int) $filters['branch_id'], 'u.branch_id');
        }
        if (! empty($filters['department'])) {
            $query->where('e.department', (string) $filters['department']);
        }
        if (! empty($filters['from_date'])) {
            $query->where('ar.work_date', '>=', CarbonImmutable::parse((string) $filters['from_date'])->toDateString());
        }
        if (! empty($filters['to_date'])) {
            $query->where('ar.work_date', '<=', CarbonImmutable::parse((string) $filters['to_date'])->toDateString());
        }

        $records = $query->orderByDesc('ar.work_date')->orderByDesc('ar.id')->get();
        if ($records->isEmpty()) {
            return collect();
        }

        $recordIds = $records->pluck('id')->all();
        $approvedAdj = DB::table('attendance_adjustments')
            ->whereIn('attendance_record_id', $recordIds)
            ->where('status', 'approved')
            ->orderByDesc('id')
            ->get()
            ->unique('attendance_record_id')
            ->keyBy('attendance_record_id');

        return $records->map(function (object $rec) use ($approvedAdj): object {
            $meta = $this->parseAttendanceMeta($rec);
            $adj = $approvedAdj->get($rec->id);

            $rec->display_name = $rec->employee_name ?: $rec->user_name;
            $rec->meta = $meta;
            $rec->approved_adjustment = $adj;
            $rec->effective_minutes = $adj !== null
                ? (int) $adj->proposed_minutes
                : ($rec->check_out_at !== null ? (int) $rec->minutes : 0);
            $rec->effective_check_in_at = $adj ? $adj->proposed_check_in_at : $rec->check_in_at;
            $rec->effective_check_out_at = $adj ? $adj->proposed_check_out_at : $rec->check_out_at;

            return $rec;
        });
    }

    /**
     * Danh sách yêu cầu điều chỉnh chấm công.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listAdjustments(array $filters = []): Collection
    {
        $query = DB::table('attendance_adjustments as aa')
            ->join('attendance_records as ar', 'ar.id', '=', 'aa.attendance_record_id')
            ->join('users as u', 'u.id', '=', 'ar.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('users as ap', 'ap.id', '=', 'aa.approved_by')
            ->select([
                'aa.*',
                'ar.user_id',
                'ar.work_date',
                'ar.check_in_at as raw_check_in_at',
                'ar.check_out_at as raw_check_out_at',
                'ar.minutes as raw_minutes',
                'ar.status as raw_status',
                'u.name as user_name',
                'u.branch_id as user_branch_id',
                'e.full_name as employee_name',
                'e.code as employee_code',
                'ap.name as approved_by_name',
            ]);

        if (! empty($filters['user_id'])) {
            $query->where('ar.user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($query, (int) $filters['branch_id'], 'u.branch_id');
        }
        if (! empty($filters['status'])) {
            $query->where('aa.status', (string) $filters['status']);
        }

        return $query->orderByRaw("case aa.status when 'pending' then 0 when 'approved' then 1 else 2 end")
            ->orderByDesc('aa.id')
            ->get()
            ->map(function (object $row): object {
                $row->display_name = $row->employee_name ?: $row->user_name;

                return $row;
            });
    }

    /**
     * Tổng hợp số giờ làm việc theo kỳ (ưu tiên giờ điều chỉnh đã duyệt mà không sửa bản gốc) (D06.22).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summarizeAttendance(array $filters = []): array
    {
        $fromDate = ! empty($filters['from_date'])
            ? CarbonImmutable::parse((string) $filters['from_date'])->toDateString()
            : now()->toImmutable()->startOfMonth()->toDateString();

        $toDate = ! empty($filters['to_date'])
            ? CarbonImmutable::parse((string) $filters['to_date'])->toDateString()
            : now()->toImmutable()->endOfMonth()->toDateString();

        abort_if($toDate < $fromDate, 422, 'Ngày kết thúc kỳ tổng hợp phải lớn hơn hoặc bằng ngày bắt đầu.');

        $recordFilters = [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'branch_id' => $filters['branch_id'] ?? null,
            'department' => $filters['department'] ?? null,
            'user_id' => $filters['user_id'] ?? null,
        ];

        $records = $this->listAttendanceRecords($recordFilters);

        $leaveQuery = DB::table('leave_requests as lr')
            ->join('users as u', 'u.id', '=', 'lr.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('branches as b', 'b.id', '=', 'u.branch_id')
            ->where('lr.kind', '!=', 'shift_swap')
            ->where('lr.status', 'approved')
            ->where('lr.start_date', '<=', $toDate)
            ->where('lr.end_date', '>=', $fromDate)
            ->select([
                'lr.*',
                'u.name as user_name',
                'u.branch_id as user_branch_id',
                'e.code as employee_code',
                'e.full_name as employee_name',
                'e.department as department',
                'b.name as branch_name',
            ]);

        if (! empty($filters['user_id'])) {
            $leaveQuery->where('lr.user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($leaveQuery, (int) $filters['branch_id'], 'u.branch_id');
        }
        if (! empty($filters['department'])) {
            $leaveQuery->where('e.department', (string) $filters['department']);
        }

        $approvedLeaves = $leaveQuery->get();

        if ($records->isEmpty() && $approvedLeaves->isEmpty()) {
            return [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'has_data' => false,
                'rows' => collect(),
                'totals' => null,
            ];
        }

        $summaryByUser = [];

        $initBucket = function (object $row) use (&$summaryByUser): void {
            $uid = (int) $row->user_id;
            if (isset($summaryByUser[$uid])) {
                return;
            }
            $summaryByUser[$uid] = [
                'user_id' => $uid,
                'employee_code' => $row->employee_code ?? ('U-'.$uid),
                'full_name' => $row->employee_name ?: $row->user_name,
                'department' => $row->department ?? '',
                'branch_name' => $row->branch_name ?? 'Cơ sở chính',
                'worked_shifts' => 0,
                'raw_minutes' => 0,
                'effective_minutes' => 0,
                'regular_minutes' => 0,
                'overtime_confirmed_minutes' => 0,
                'overtime_pending_minutes' => 0,
                'late_count' => 0,
                'late_minutes' => 0,
                'early_leave_count' => 0,
                'early_leave_minutes' => 0,
                'absent_count' => 0,
                'leave_days' => 0,
                'adjustment_count' => 0,
                'unclosed_count' => 0,
            ];
        };

        foreach ($records as $rec) {
            $initBucket($rec);
            $uid = (int) $rec->user_id;
            $meta = $rec->meta;
            $adj = $rec->approved_adjustment;

            $summaryByUser[$uid]['raw_minutes'] += (int) $rec->minutes;

            if ($rec->status === 'absent' && $adj === null) {
                $summaryByUser[$uid]['absent_count']++;

                continue;
            }

            if ($adj !== null) {
                $eff = (int) $adj->proposed_minutes;
                $summaryByUser[$uid]['worked_shifts']++;
                $summaryByUser[$uid]['adjustment_count']++;
                $summaryByUser[$uid]['effective_minutes'] += $eff;

                $detectedOt = (int) ($meta['overtime_minutes'] ?? 0);
                $otStatus = (string) ($meta['overtime_status'] ?? 'none');
                if ($otStatus === 'confirmed') {
                    $confirmedOt = min($detectedOt, $eff);
                    $summaryByUser[$uid]['overtime_confirmed_minutes'] += $confirmedOt;
                    $summaryByUser[$uid]['regular_minutes'] += max(0, $eff - $confirmedOt);
                } else {
                    $summaryByUser[$uid]['regular_minutes'] += $eff;
                }

                continue;
            }

            if ($rec->check_out_at === null) {
                $summaryByUser[$uid]['unclosed_count']++;

                continue;
            }

            $eff = (int) $rec->minutes;
            $summaryByUser[$uid]['worked_shifts']++;
            $summaryByUser[$uid]['effective_minutes'] += $eff;

            $detectedOt = (int) ($meta['overtime_minutes'] ?? 0);
            $otStatus = (string) ($meta['overtime_status'] ?? 'none');

            if ($otStatus === 'confirmed') {
                $summaryByUser[$uid]['overtime_confirmed_minutes'] += $detectedOt;
                $summaryByUser[$uid]['regular_minutes'] += max(0, $eff - $detectedOt);
            } elseif ($otStatus === 'pending') {
                $summaryByUser[$uid]['overtime_pending_minutes'] += $detectedOt;
                $summaryByUser[$uid]['regular_minutes'] += max(0, $eff - $detectedOt);
            } else {
                $summaryByUser[$uid]['regular_minutes'] += max(0, $eff - $detectedOt);
            }

            if ((int) ($meta['late_minutes'] ?? 0) > 0) {
                $summaryByUser[$uid]['late_count']++;
                $summaryByUser[$uid]['late_minutes'] += (int) $meta['late_minutes'];
            }
            if ((int) ($meta['early_leave_minutes'] ?? 0) > 0) {
                $summaryByUser[$uid]['early_leave_count']++;
                $summaryByUser[$uid]['early_leave_minutes'] += (int) $meta['early_leave_minutes'];
            }
        }

        $periodStart = CarbonImmutable::parse($fromDate);
        $periodEnd = CarbonImmutable::parse($toDate);

        foreach ($approvedLeaves as $leave) {
            $initBucket($leave);
            $uid = (int) $leave->user_id;
            $lStart = CarbonImmutable::parse((string) $leave->start_date);
            $lEnd = CarbonImmutable::parse((string) $leave->end_date);
            $clampedStart = $lStart->gt($periodStart) ? $lStart : $periodStart;
            $clampedEnd = $lEnd->lt($periodEnd) ? $lEnd : $periodEnd;
            if ($clampedEnd->gte($clampedStart)) {
                $summaryByUser[$uid]['leave_days'] += $clampedStart->diffInDays($clampedEnd) + 1;
            }
        }

        $rows = collect(array_values($summaryByUser))
            ->sortBy('full_name')
            ->values()
            ->map(function (array $item): object {
                $item['regular_hours'] = self::formatHoursFromMinutes($item['regular_minutes']);
                $item['overtime_confirmed_hours'] = self::formatHoursFromMinutes($item['overtime_confirmed_minutes']);
                $item['effective_hours'] = self::formatHoursFromMinutes($item['effective_minutes']);

                return (object) $item;
            });

        $totals = [
            'worked_shifts' => $rows->sum('worked_shifts'),
            'regular_minutes' => $rows->sum('regular_minutes'),
            'regular_hours' => self::formatHoursFromMinutes((int) $rows->sum('regular_minutes')),
            'overtime_confirmed_minutes' => $rows->sum('overtime_confirmed_minutes'),
            'overtime_confirmed_hours' => self::formatHoursFromMinutes((int) $rows->sum('overtime_confirmed_minutes')),
            'overtime_pending_minutes' => $rows->sum('overtime_pending_minutes'),
            'late_count' => $rows->sum('late_count'),
            'early_leave_count' => $rows->sum('early_leave_count'),
            'absent_count' => $rows->sum('absent_count'),
            'leave_days' => $rows->sum('leave_days'),
            'adjustment_count' => $rows->sum('adjustment_count'),
            'unclosed_count' => $rows->sum('unclosed_count'),
        ];

        return [
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'has_data' => true,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * Xuất bảng chấm công UTF-8 CSV cho module tiền lương D07 (D06.23).
     *
     * @param  array<string, mixed>  $filters
     * @return array{headers: list<string>, rows: list<list<string>>, filename: string}
     */
    public function exportTimesheetCsv(array $filters, int $actorId): array
    {
        $summary = $this->summarizeAttendance($filters);
        $from = $summary['from_date'];
        $to = $summary['to_date'];

        $headers = [
            'Mã nhân viên',
            'Họ và tên',
            'Bộ phận',
            'Cơ sở',
            'Kỳ từ',
            'Kỳ đến',
            'Số ca làm',
            'Giờ công chuẩn (giờ)',
            'Phút công chuẩn',
            'Tăng ca đã duyệt (giờ)',
            'Phút tăng ca đã duyệt',
            'Số buổi đi muộn',
            'Phút đi muộn',
            'Số buổi về sớm',
            'Phút về sớm',
            'Số buổi vắng mặt',
            'Số ngày nghỉ phép',
            'Số điều chỉnh đã duyệt',
            'Ca chưa checkout',
        ];

        $rows = [];
        foreach ($summary['rows'] as $row) {
            $rows[] = [
                (string) $row->employee_code,
                (string) $row->full_name,
                (string) ($row->department ?: 'Chưa phân bộ phận'),
                (string) $row->branch_name,
                (string) $from,
                (string) $to,
                (string) $row->worked_shifts,
                (string) $row->regular_hours,
                (string) $row->regular_minutes,
                (string) $row->overtime_confirmed_hours,
                (string) $row->overtime_confirmed_minutes,
                (string) $row->late_count,
                (string) $row->late_minutes,
                (string) $row->early_leave_count,
                (string) $row->early_leave_minutes,
                (string) $row->absent_count,
                (string) $row->leave_days,
                (string) $row->adjustment_count,
                (string) $row->unclosed_count,
            ];
        }

        AuditService::record(
            'd06.timesheet_exported',
            'attendance_summary',
            0,
            [
                'from_date' => $from,
                'to_date' => $to,
                'branch_id' => $filters['branch_id'] ?? null,
                'row_count' => count($rows),
            ],
            null,
            null,
            null,
            ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null,
            $actorId
        );

        return [
            'headers' => $headers,
            'rows' => $rows,
            'filename' => 'bang-cham-cong-'.$from.'-den-'.$to.'.csv',
        ];
    }

    public function findAttendanceOrFail(int $id): object
    {
        $rec = DB::table('attendance_records as ar')
            ->join('users as u', 'u.id', '=', 'ar.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->where('ar.id', $id)
            ->select([
                'ar.*',
                'u.name as user_name',
                'e.full_name as employee_name',
                'e.code as employee_code',
            ])
            ->first();

        abort_unless($rec !== null, 404, 'Không tìm thấy bản ghi chấm công.');

        $rec->id = (int) $rec->id;
        $rec->user_id = (int) $rec->user_id;
        $rec->minutes = (int) $rec->minutes;
        $rec->display_name = $rec->employee_name ?: $rec->user_name;
        $rec->meta = $this->parseAttendanceMeta($rec);

        return $rec;
    }

    public function findAdjustmentOrFail(int $id): object
    {
        $adj = DB::table('attendance_adjustments as aa')
            ->join('attendance_records as ar', 'ar.id', '=', 'aa.attendance_record_id')
            ->join('users as u', 'u.id', '=', 'ar.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->where('aa.id', $id)
            ->select([
                'aa.*',
                'ar.user_id',
                'ar.work_date',
                'ar.check_in_at as raw_check_in_at',
                'ar.check_out_at as raw_check_out_at',
                'ar.minutes as raw_minutes',
                'u.name as user_name',
                'e.full_name as employee_name',
            ])
            ->first();

        abort_unless($adj !== null, 404, 'Không tìm thấy yêu cầu điều chỉnh chấm công.');

        $adj->id = (int) $adj->id;
        $adj->attendance_record_id = (int) $adj->attendance_record_id;
        $adj->requested_by = (int) $adj->requested_by;
        $adj->user_id = (int) $adj->user_id;
        $adj->proposed_minutes = (int) $adj->proposed_minutes;
        $adj->raw_minutes = (int) $adj->raw_minutes;
        $adj->display_name = $adj->employee_name ?: $adj->user_name;

        return $adj;
    }

    /**
     * @return array<string, mixed>
     */
    public function parseAttendanceMeta(object $record): array
    {
        $raw = (string) ($record->note ?? '');
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return [
                'schedule_id' => isset($decoded['sid']) ? (int) $decoded['sid'] : (isset($decoded['schedule_id']) ? (int) $decoded['schedule_id'] : null),
                'work_shift_id' => isset($decoded['shid']) ? (int) $decoded['shid'] : (isset($decoded['work_shift_id']) ? (int) $decoded['work_shift_id'] : null),
                'gross_minutes' => (int) ($decoded['g'] ?? $decoded['gross_minutes'] ?? $record->minutes ?? 0),
                'break_minutes' => (int) ($decoded['brk'] ?? $decoded['break_minutes'] ?? 0),
                'late_minutes' => (int) ($decoded['late'] ?? $decoded['late_minutes'] ?? 0),
                'early_leave_minutes' => (int) ($decoded['early'] ?? $decoded['early_leave_minutes'] ?? 0),
                'overtime_minutes' => (int) ($decoded['ot'] ?? $decoded['overtime_minutes'] ?? 0),
                'overtime_status' => (string) ($decoded['ots'] ?? $decoded['overtime_status'] ?? 'none'),
                'overtime_confirmed_by' => isset($decoded['ot_by']) ? (int) $decoded['ot_by'] : null,
                'tolerance_minutes' => (int) ($decoded['tol'] ?? $decoded['tolerance_minutes'] ?? self::DEFAULT_TOLERANCE_MINUTES),
                'text' => $decoded['txt'] ?? $decoded['text'] ?? null,
            ];
        }

        return [
            'schedule_id' => null,
            'work_shift_id' => null,
            'gross_minutes' => (int) ($record->minutes ?? 0),
            'break_minutes' => 0,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_minutes' => 0,
            'overtime_status' => 'none',
            'overtime_confirmed_by' => null,
            'tolerance_minutes' => self::DEFAULT_TOLERANCE_MINUTES,
            'text' => $raw !== '' ? $raw : null,
        ];
    }

    /**
     * Câu báo khi ngày làm việc đã có bản ghi chấm công (mỗi nhân viên một bản ghi mỗi ngày).
     */
    public static function alreadyRecordedMessage(object $record): string
    {
        if ($record->status === 'absent') {
            return 'Hôm nay bạn đã được ghi nhận vắng mặt nên không báo danh được. Hãy nhờ quản lý điều chỉnh chấm công.';
        }

        $in = $record->check_in_at ? substr((string) $record->check_in_at, 11, 5) : '--:--';
        $out = $record->check_out_at ? substr((string) $record->check_out_at, 11, 5) : '--:--';

        return 'Hôm nay bạn đã chấm công rồi (vào '.$in.', ra '.$out.'). Mỗi ngày chỉ có một lượt chấm công. '
            .'Nếu bạn lỡ bấm ra ca, hãy gửi yêu cầu điều chỉnh giờ ra để quản lý duyệt.';
    }

    public static function formatHoursFromMinutes(int $minutes): string
    {
        return bcdiv((string) max(0, $minutes), '60', 2);
    }

    private function computeProposedNetMinutes(object $record, CarbonImmutable $propIn, CarbonImmutable $propOut): int
    {
        $gross = (int) floor(($propOut->timestamp - $propIn->timestamp) / 60);
        $meta = $this->parseAttendanceMeta($record);
        $breakMinutes = 0;

        if (! empty($meta['work_shift_id'])) {
            $shiftBreak = DB::table('work_shifts')->where('id', (int) $meta['work_shift_id'])->value('break_minutes');
            if ($shiftBreak !== null) {
                $breakMinutes = max(0, (int) $shiftBreak);
            }
        } elseif (! empty($meta['schedule_id'])) {
            $shiftBreak = DB::table('work_schedules as ws')
                ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
                ->where('ws.id', (int) $meta['schedule_id'])
                ->value('s.break_minutes');
            if ($shiftBreak !== null) {
                $breakMinutes = max(0, (int) $shiftBreak);
            }
        }

        $appliedBreak = min($breakMinutes, $gross);

        return max(0, $gross - $appliedBreak);
    }

    private function insertAbsentRecord(object $schedule, ?string $reason, int $actorId): int
    {
        DB::table('work_schedules')->where('id', $schedule->id)->update([
            'status' => 'absent',
            'updated_at' => now(),
        ]);

        $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : 'Vắng mặt không phép';
        $encodedNote = $this->encodeAttendanceMeta([
            'sid' => (int) $schedule->id,
            'shid' => (int) $schedule->work_shift_id,
            'txt' => $cleanReason,
        ]);

        $recordId = (int) DB::table('attendance_records')->insertGetId([
            'user_id' => (int) $schedule->user_id,
            'work_date' => $schedule->work_date,
            'check_in_at' => null,
            'check_out_at' => null,
            'minutes' => 0,
            'status' => 'absent',
            'note' => $encodedNote,
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditService::record(
            'd06.marked_absent',
            'attendance_record',
            $recordId,
            [
                'user_id' => (int) $schedule->user_id,
                'work_schedule_id' => (int) $schedule->id,
                'work_date' => $schedule->work_date,
            ],
            null,
            ['status' => 'absent', 'minutes' => 0],
            $cleanReason,
            $schedule->branch_id !== null ? (int) $schedule->branch_id : null,
            $actorId
        );

        return $recordId;
    }

    /**
     * @return array{schedule: object, shift: object, start: CarbonImmutable, end: CarbonImmutable}|null
     */
    private function findMatchingScheduleForTime(int $userId, CarbonImmutable $moment): ?array
    {
        $prevDate = $moment->subDay()->toDateString();
        $today = $moment->toDateString();
        $nextDate = $moment->addDay()->toDateString();

        $candidates = DB::table('work_schedules as ws')
            ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
            ->where('ws.user_id', $userId)
            ->whereIn('ws.work_date', [$prevDate, $today, $nextDate])
            ->whereIn('ws.status', ['scheduled', 'registered', 'pending_swap'])
            ->select([
                'ws.*',
                's.id as shift_row_id',
                's.code as shift_code',
                's.name as shift_name',
                's.start_time',
                's.end_time',
                's.overnight',
                's.break_minutes',
            ])
            ->get();

        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($candidates as $row) {
            $interval = $this->schedules->shiftIntervalForDate((string) $row->work_date, $row);
            $windowStart = $interval['start']->subHours(3);
            $windowEnd = $interval['end']->addHours(2);

            if ($moment->betweenIncluded($windowStart, $windowEnd)) {
                $distance = abs($moment->timestamp - $interval['start']->timestamp);
                if ($distance < $bestDistance) {
                    $bestDistance = $distance;
                    $shift = (object) [
                        'id' => (int) $row->work_shift_id,
                        'code' => $row->shift_code,
                        'name' => $row->shift_name,
                        'start_time' => $row->start_time,
                        'end_time' => $row->end_time,
                        'overnight' => $row->overnight,
                        'break_minutes' => $row->break_minutes,
                    ];
                    $best = [
                        'schedule' => $row,
                        'shift' => $shift,
                        'start' => $interval['start'],
                        'end' => $interval['end'],
                    ];
                }
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encodeAttendanceMeta(array $data): string
    {
        $clean = array_filter($data, static fn ($v): bool => $v !== null && $v !== '' && $v !== 0 && $v !== 'none');
        if (isset($data['txt']) && is_string($data['txt'])) {
            $clean['txt'] = mb_substr($data['txt'], 0, 80);
        }
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE) ?: '{}';
        if (strlen($json) > 250 && isset($clean['txt'])) {
            unset($clean['txt']);
            $json = json_encode($clean, JSON_UNESCAPED_UNICODE) ?: '{}';
        }

        return $json;
    }

    private function assertActiveStaffUser(int $userId): object
    {
        $user = DB::table('users')->where('id', $userId)->first();
        $blockReason = $this->staffBlockReason($user);
        abort_if($blockReason !== null, 422, (string) $blockReason);

        return $user;
    }

    /**
     * Lý do tài khoản không được chấm công (bị khóa, đã xóa hoặc đã nghỉ việc); null nếu được phép.
     */
    private function staffBlockReason(?object $user): ?string
    {
        if ($user === null || (isset($user->active) && ! $user->active) || ! empty($user->deleted_at)) {
            return 'Tài khoản nhân viên không tồn tại hoặc đang bị khóa.';
        }
        if (DB::table('employees')->where('user_id', $user->id)->value('status') === 'resigned') {
            return 'Nhân viên đã nghỉ việc, không thể chấm công.';
        }

        return null;
    }
}
