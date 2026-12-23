<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D05_Employee\EmployeeProfileService;
use App\Domains\Management\Services\D06_Attendance\AttendanceQrService;
use App\Domains\Management\Services\D06_Attendance\AttendanceService;
use App\Domains\Management\Services\D06_Attendance\WorkScheduleService;
use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D06 — Quản lý lịch làm việc và chấm công (D06.01..D06.23).
 */
class D06_AttendanceController extends DomainController
{
    public function __construct(
        private readonly WorkScheduleService $schedules,
        private readonly AttendanceService $attendance,
        private readonly AttendanceQrService $qr,
    ) {}

    /**
     * Lịch làm việc (ngày/tuần/tháng) & chấm công nhanh (D06.04..D06.06, D06.13..D06.14).
     */
    public function index(Request $request): View|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        if (! $isManager && $request->filled('user_id') && (int) $request->query('user_id') !== (int) $actor->id) {
            abort(403, 'Bạn chỉ được phép xem lịch làm việc và chấm công của chính mình.');
        }

        $filters = [
            'view' => $request->query('view', 'week'),
            'date' => $request->query('date', now()->toDateString()),
            'branch_id' => $request->query('branch_id'),
            'department' => $request->query('department'),
            'user_id' => $isManager ? $request->query('user_id') : (int) $actor->id,
        ];

        if ($isManager && ! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            $filters['branch_id'] = (int) $actor->branch_id;
        }

        $calendar = $this->schedules->getScheduleCalendar($filters);
        $shifts = $this->schedules->listShifts(
            ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null,
            onlyActive: true
        );

        $attendanceRecords = $this->attendance->listAttendanceRecords([
            'from_date' => $calendar['start_date'],
            'to_date' => $calendar['end_date'],
            'branch_id' => $filters['branch_id'],
            'department' => $filters['department'],
            'user_id' => $filters['user_id'],
        ]);

        $openAttendance = DB::table('attendance_records')
            ->where('user_id', $actor->id)
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->where('status', '!=', 'absent')
            ->orderByDesc('id')
            ->first();

        $staffList = $isManager
            ? $this->listActiveStaff(! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null)
            : collect();

        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();

        if ($request->expectsJson()) {
            return response()->json([
                'calendar' => $calendar,
                'attendance_records' => $attendanceRecords,
                'open_attendance' => $openAttendance,
                'is_manager' => $isManager,
            ]);
        }

        return view('admin.d06.index', [
            'calendar' => $calendar,
            'shifts' => $shifts,
            'attendanceRecords' => $attendanceRecords,
            'openAttendance' => $openAttendance,
            'staffList' => $staffList,
            'branches' => $branches,
            'departments' => EmployeeProfileService::DEPARTMENTS,
            'scheduleStatuses' => WorkScheduleService::SCHEDULE_STATUSES,
            'attendanceStatuses' => AttendanceService::ATTENDANCE_STATUSES,
            'overtimeStatuses' => AttendanceService::OVERTIME_STATUSES,
            'filters' => $filters,
            'isManager' => $isManager,
            'isOwner' => RbacService::hasAnyRole(['owner'], $actor),
            'defaultBranchId' => $this->defaultBranchId(),
        ]);
    }

    /**
     * Trang quản lý mẫu ca làm việc (D06.01, D06.02).
     */
    public function shifts(Request $request): View|JsonResponse
    {
        $actor = $this->requireManagementRead();
        $branchId = $request->query('branch_id');
        if (! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            $branchId = (int) $actor->branch_id;
        }

        $shifts = $this->schedules->listShifts($branchId !== null && $branchId !== '' ? (int) $branchId : null);
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();

        if ($request->expectsJson()) {
            return response()->json(['data' => $shifts]);
        }

        return view('admin.d06.shifts', [
            'shifts' => $shifts,
            'branches' => $branches,
            'branchId' => $branchId,
            'isOwner' => RbacService::hasAnyRole(['owner'], $actor),
            'defaultBranchId' => $this->defaultBranchId(),
        ]);
    }

    /**
     * Tạo mẫu ca làm việc mới (D06.01, D06.02).
     */
    public function storeShift(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]{2,30}$/'],
            'name' => ['required', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'start_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/'],
            'end_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/'],
            'overnight' => ['nullable', 'boolean'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Vui lòng nhập tên ca làm việc.',
            'start_time.required' => 'Vui lòng nhập giờ bắt đầu ca.',
            'start_time.regex' => 'Giờ bắt đầu phải theo định dạng HH:MM.',
            'end_time.required' => 'Vui lòng nhập giờ kết thúc ca.',
            'end_time.regex' => 'Giờ kết thúc phải theo định dạng HH:MM.',
            'break_minutes.integer' => 'Thời gian nghỉ giữa ca phải là số nguyên phút.',
            'break_minutes.min' => 'Thời gian nghỉ giữa ca không được âm.',
        ]);

        $shift = $this->schedules->createShift($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã tạo mẫu ca làm việc.', 'data' => $shift], 201);
        }

        return back()->with('success', 'Đã tạo mẫu ca “'.$shift->name.'” ('.$shift->start_hm.'–'.$shift->end_hm.').');
    }

    /**
     * Cập nhật mẫu ca làm việc (D06.01, D06.02).
     */
    public function updateShift(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]{2,30}$/'],
            'name' => ['required', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'start_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/'],
            'end_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/'],
            'overnight' => ['nullable', 'boolean'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Vui lòng nhập tên ca làm việc.',
            'start_time.regex' => 'Giờ bắt đầu phải theo định dạng HH:MM.',
            'end_time.regex' => 'Giờ kết thúc phải theo định dạng HH:MM.',
            'break_minutes.min' => 'Thời gian nghỉ giữa ca không được âm.',
        ]);

        $shift = $this->schedules->updateShift($id, $data, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật mẫu ca.', 'data' => $shift]);
        }

        return back()->with('success', 'Đã cập nhật mẫu ca “'.$shift->name.'”.');
    }

    public function toggleShift(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();
        $shift = $this->schedules->toggleShiftActive($id, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã thay đổi trạng thái mẫu ca.', 'data' => $shift]);
        }

        return back()->with('success', $shift->active ? 'Đã kích hoạt lại mẫu ca.' : 'Đã tạm tắt mẫu ca.');
    }

    /**
     * Phân ca cho nhân viên (D06.03).
     */
    public function assignSchedule(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'work_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'work_date' => ['required', 'date'],
            'status' => ['nullable', Rule::in(['scheduled', 'draft', 'registered'])],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'user_id.required' => 'Vui lòng chọn nhân viên.',
            'work_shift_id.required' => 'Vui lòng chọn ca làm việc.',
            'work_date.required' => 'Vui lòng chọn ngày làm việc.',
        ]);

        $schedule = $this->schedules->assignSchedule($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã phân ca cho nhân viên.', 'data' => $schedule], 201);
        }

        return back()->with('success', 'Đã phân ca '.$schedule->shift_name.' ngày '.$schedule->work_date.' cho '.$schedule->display_name.'.');
    }

    /**
     * Sao chép lịch làm việc từ kỳ nguồn sang kỳ đích (D06.07).
     */
    public function copySchedule(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'source_start_date' => ['required', 'date'],
            'source_end_date' => ['required', 'date', 'after_or_equal:source_start_date'],
            'target_start_date' => ['required', 'date'],
            'target_status' => ['nullable', Rule::in(['draft', 'scheduled'])],
            'conflict_mode' => ['nullable', Rule::in(['skip', 'abort'])],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department' => ['nullable', 'string', 'max:60'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ], [
            'source_start_date.required' => 'Vui lòng chọn ngày bắt đầu nguồn.',
            'source_end_date.after_or_equal' => 'Ngày kết thúc nguồn phải lớn hơn hoặc bằng ngày bắt đầu.',
            'target_start_date.required' => 'Vui lòng chọn ngày bắt đầu đích.',
        ]);

        $result = $this->schedules->copySchedule($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã sao chép '.$result['created_count'].' ca (bỏ qua '.$result['skipped_count'].' ca xung đột).',
                'data' => $result,
            ], 201);
        }

        $msg = 'Đã sao chép '.$result['created_count'].' ca làm việc mới.';
        if ($result['skipped_count'] > 0) {
            $msg .= ' Đã bỏ qua '.$result['skipped_count'].' ca bị trùng lịch hoặc không khả dụng.';
        }

        return back()->with('success', $msg);
    }

    public function publishSchedules(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        $count = $this->schedules->publishDraftSchedules(
            (string) $data['start_date'],
            (string) $data['end_date'],
            ! empty($data['branch_id']) ? (int) $data['branch_id'] : null,
            (int) $actor->id
        );

        if ($request->expectsJson()) {
            return response()->json(['published_count' => $count]);
        }

        return back()->with('success', 'Đã xuất bản '.$count.' lịch nháp thành lịch chính thức.');
    }

    /**
     * Nhân viên tự đăng ký ca làm khả dụng (D06.08).
     */
    public function registerShift(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'work_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
            'work_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'work_shift_id.required' => 'Vui lòng chọn ca muốn đăng ký.',
            'work_date.required' => 'Vui lòng chọn ngày đăng ký.',
        ]);

        $targetUserId = ! empty($data['user_id']) ? (int) $data['user_id'] : (int) $actor->id;
        if (! $isManager && $targetUserId !== (int) $actor->id) {
            abort(403, 'Bạn chỉ có thể tự đăng ký ca làm cho chính mình.');
        }

        $schedule = $this->schedules->registerShift(
            $targetUserId,
            (int) $data['work_shift_id'],
            (string) $data['work_date'],
            $data['note'] ?? null,
            $this->resolveIdempotencyKey($request),
            (int) $actor->id
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã đăng ký ca làm thành công.', 'data' => $schedule], 201);
        }

        return back()->with('success', 'Đã đăng ký ca '.$schedule->shift_name.' ngày '.$schedule->work_date.'.');
    }

    public function approveSchedule(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();
        $schedule = $this->schedules->approveSchedule($id, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã duyệt lịch phân ca.', 'data' => $schedule]);
        }

        return back()->with('success', 'Đã duyệt lịch làm việc cho '.$schedule->display_name.'.');
    }

    public function cancelSchedule(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $schedule = $this->schedules->cancelSchedule($id, $data['reason'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã hủy lịch phân ca.', 'data' => $schedule]);
        }

        return back()->with('success', 'Đã hủy lịch ca làm việc.');
    }

    public function markScheduleAbsent(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $record = $this->attendance->markAbsentForSchedule($id, $data['reason'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ghi nhận vắng mặt.', 'data' => $record], 201);
        }

        return back()->with('success', 'Đã ghi nhận vắng mặt cho '.$record->display_name.' ngày '.$record->work_date.'.');
    }

    /**
     * Màn hình yêu cầu đổi ca, nghỉ phép, điều chỉnh chấm công & đối chiếu tăng ca/vắng mặt.
     */
    public function requests(Request $request): View|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        if (! $isManager && $request->filled('user_id') && (int) $request->query('user_id') !== (int) $actor->id) {
            abort(403, 'Bạn chỉ được phép xem các yêu cầu của chính mình.');
        }

        $branchId = $request->query('branch_id');
        if ($isManager && ! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            $branchId = (int) $actor->branch_id;
        }

        $scopeFilters = [
            'user_id' => $isManager ? $request->query('user_id') : (int) $actor->id,
            'branch_id' => $branchId,
            'status' => $request->query('status'),
        ];

        $swapRequests = $this->schedules->listLeaveAndSwapRequests($scopeFilters + ['type' => 'swap']);
        $leaveRequests = $this->schedules->listLeaveAndSwapRequests($scopeFilters + ['type' => 'leave']);
        $adjustments = $this->attendance->listAdjustments($scopeFilters);

        $mySchedules = DB::table('work_schedules as ws')
            ->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
            ->where('ws.user_id', $actor->id)
            ->whereIn('ws.status', ['scheduled', 'registered'])
            ->orderByDesc('ws.work_date')
            ->select(['ws.id', 'ws.work_date', 'ws.status', 's.name as shift_name', 's.start_time', 's.end_time'])
            ->limit(30)
            ->get();

        $myAttendance = $this->attendance->listAttendanceRecords([
            'user_id' => $isManager && $request->filled('user_id') ? (int) $request->query('user_id') : ($isManager ? null : (int) $actor->id),
            'branch_id' => $branchId,
        ])->take(40);

        $staffList = $this->listActiveStaff($branchId !== null && $branchId !== '' ? (int) $branchId : null);

        if ($request->expectsJson()) {
            return response()->json([
                'swap_requests' => $swapRequests,
                'leave_requests' => $leaveRequests,
                'adjustments' => $adjustments,
            ]);
        }

        return view('admin.d06.requests', [
            'swapRequests' => $swapRequests,
            'leaveRequests' => $leaveRequests,
            'adjustments' => $adjustments,
            'mySchedules' => $mySchedules,
            'myAttendance' => $myAttendance,
            'staffList' => $staffList,
            'leaveKinds' => WorkScheduleService::LEAVE_KINDS,
            'requestStatuses' => WorkScheduleService::REQUEST_STATUSES,
            'adjustmentStatuses' => AttendanceService::ADJUSTMENT_STATUSES,
            'overtimeStatuses' => AttendanceService::OVERTIME_STATUSES,
            'isManager' => $isManager,
            'actorId' => (int) $actor->id,
        ]);
    }

    /**
     * Gửi yêu cầu đổi ca (D06.09).
     */
    public function requestSwap(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        $data = $request->validate([
            'work_schedule_id' => ['required', 'integer', 'exists:work_schedules,id'],
            'swap_with_user_id' => ['required', 'integer', 'exists:users,id'],
            'target_schedule_id' => ['nullable', 'integer', 'exists:work_schedules,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'work_schedule_id.required' => 'Vui lòng chọn ca làm việc muốn đổi.',
            'swap_with_user_id.required' => 'Vui lòng chọn nhân viên đổi ca cùng.',
            'reason.required' => 'Vui lòng nhập lý do đổi ca.',
            'reason.min' => 'Lý do đổi ca phải có ít nhất 5 ký tự.',
        ]);

        $schedule = DB::table('work_schedules')->where('id', (int) $data['work_schedule_id'])->first();
        abort_unless($schedule !== null, 404, 'Không tìm thấy lịch phân ca.');
        if (! $isManager && (int) $schedule->user_id !== (int) $actor->id) {
            abort(403, 'Bạn chỉ có thể gửi yêu cầu đổi ca cho lịch của chính mình.');
        }

        $swapRequest = $this->schedules->requestShiftSwap($data, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã gửi yêu cầu đổi ca.', 'data' => $swapRequest], 201);
        }

        return back()->with('success', 'Đã gửi yêu cầu đổi ca chờ quản lý phê duyệt.');
    }

    /**
     * Phê duyệt / từ chối đổi ca (D06.10).
     */
    public function reviewSwap(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_note' => ['nullable', 'string', 'max:255'],
        ], [
            'decision.required' => 'Vui lòng chọn quyết định duyệt hoặc từ chối.',
        ]);

        $swapRequest = $this->schedules->reviewShiftSwap($id, (string) $data['decision'], $data['review_note'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xử lý yêu cầu đổi ca.', 'data' => $swapRequest]);
        }

        return back()->with('success', $data['decision'] === 'approve' ? 'Đã phê duyệt và hoán đổi lịch ca thành công.' : 'Đã từ chối yêu cầu đổi ca.');
    }

    /**
     * Gửi đơn xin nghỉ phép (D06.11).
     */
    public function requestLeave(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'kind' => ['required', Rule::in(array_keys(WorkScheduleService::LEAVE_KINDS))],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'kind.required' => 'Vui lòng chọn loại nghỉ phép.',
            'start_date.required' => 'Vui lòng chọn ngày bắt đầu nghỉ.',
            'end_date.after_or_equal' => 'Ngày kết thúc nghỉ phải lớn hơn hoặc bằng ngày bắt đầu.',
            'reason.required' => 'Vui lòng nhập lý do xin nghỉ phép.',
            'reason.min' => 'Lý do xin nghỉ phép phải có ít nhất 5 ký tự.',
        ]);

        $targetUserId = ! empty($data['user_id']) ? (int) $data['user_id'] : (int) $actor->id;
        if (! $isManager && $targetUserId !== (int) $actor->id) {
            abort(403, 'Bạn chỉ có thể gửi đơn xin nghỉ phép cho chính mình.');
        }

        $data['user_id'] = $targetUserId;
        $leaveRequest = $this->schedules->requestLeave($data, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã gửi đơn xin nghỉ phép.', 'data' => $leaveRequest], 201);
        }

        return back()->with('success', 'Đã gửi đơn xin nghỉ phép chờ phê duyệt.');
    }

    /**
     * Phê duyệt / từ chối nghỉ phép (D06.12).
     */
    public function reviewLeave(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_note' => ['nullable', 'string', 'max:255'],
        ]);

        $leaveRequest = $this->schedules->reviewLeave($id, (string) $data['decision'], $data['review_note'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xử lý đơn nghỉ phép.', 'data' => $leaveRequest]);
        }

        return back()->with('success', $data['decision'] === 'approve' ? 'Đã duyệt đơn nghỉ phép và cập nhật lịch làm việc.' : 'Đã từ chối đơn nghỉ phép.');
    }

    /**
     * Chấm công vào ca (D06.13, D06.16).
     */
    public function checkIn(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:200'],
            'tolerance_minutes' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);

        $targetUserId = ! empty($data['user_id']) ? (int) $data['user_id'] : (int) $actor->id;
        if (! $isManager && $targetUserId !== (int) $actor->id) {
            abort(403, 'Bạn chỉ có thể chấm công vào ca cho chính mình.');
        }

        $tolerance = $isManager && isset($data['tolerance_minutes'])
            ? (int) $data['tolerance_minutes']
            : AttendanceService::DEFAULT_TOLERANCE_MINUTES;

        $record = $this->attendance->checkIn(
            $targetUserId,
            $data['note'] ?? null,
            $this->resolveIdempotencyKey($request),
            (int) $actor->id,
            $tolerance
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã chấm công vào ca.', 'data' => $record], 201);
        }

        $msg = 'Đã chấm công vào ca lúc '.substr((string) $record->check_in_at, 11, 5).'.';
        if ((int) ($record->meta['late_minutes'] ?? 0) > 0) {
            $msg .= ' (Ghi nhận đi muộn '.$record->meta['late_minutes'].' phút).';
        }

        return back()->with('success', $msg);
    }

    /**
     * Chấm công ra ca (D06.14, D06.15, D06.17, D06.18).
     */
    public function checkOut(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'note' => ['nullable', 'string', 'max:200'],
            'tolerance_minutes' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);

        $targetUserId = ! empty($data['user_id']) ? (int) $data['user_id'] : (int) $actor->id;
        if (! $isManager && $targetUserId !== (int) $actor->id) {
            abort(403, 'Bạn chỉ có thể chấm công ra ca cho chính mình.');
        }

        $tolerance = $isManager && isset($data['tolerance_minutes'])
            ? (int) $data['tolerance_minutes']
            : AttendanceService::DEFAULT_TOLERANCE_MINUTES;

        $breakOverride = isset($data['break_minutes']) && $data['break_minutes'] !== ''
            ? (int) $data['break_minutes']
            : null;

        $record = $this->attendance->checkOut(
            $targetUserId,
            $breakOverride,
            $data['note'] ?? null,
            $this->resolveIdempotencyKey($request),
            (int) $actor->id,
            $tolerance
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã chấm công ra ca.', 'data' => $record]);
        }

        return back()->with('success', 'Đã chấm công ra ca. Thời lượng công ghi nhận: '.$record->minutes.' phút.');
    }

    /**
     * Đối chiếu vắng mặt theo ngày (D06.19).
     */
    public function markAbsentByDate(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'work_date' => ['required', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ], [
            'work_date.required' => 'Vui lòng chọn ngày đối chiếu vắng mặt.',
        ]);

        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
        if (! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            $branchId = (int) $actor->branch_id;
        }

        $result = $this->attendance->reconcileAbsentForDate((string) $data['work_date'], $branchId, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã đối chiếu vắng mặt.', 'data' => $result]);
        }

        return back()->with('success', 'Đã đối chiếu và đánh dấu vắng mặt '.$result['marked_count'].' ca thiếu công ngày '.$data['work_date'].'.');
    }

    /**
     * Xác nhận / từ chối giờ tăng ca (D06.18).
     */
    public function confirmOvertime(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'decision' => ['required', Rule::in(['confirm', 'reject'])],
            'approved_overtime_minutes' => ['nullable', 'integer', 'min:1', 'max:720'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $record = $this->attendance->confirmOvertime(
            $id,
            (string) $data['decision'],
            isset($data['approved_overtime_minutes']) ? (int) $data['approved_overtime_minutes'] : null,
            $data['reason'] ?? null,
            (int) $actor->id
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật xác nhận tăng ca.', 'data' => $record]);
        }

        return back()->with('success', $data['decision'] === 'confirm' ? 'Đã xác nhận giờ tăng ca hợp lệ.' : 'Đã từ chối giờ tăng ca.');
    }

    /**
     * Gửi yêu cầu điều chỉnh chấm công (D06.20).
     */
    public function requestAdjustment(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $isManager = $this->isManager($actor);

        $data = $request->validate([
            'attendance_record_id' => ['required', 'integer', 'exists:attendance_records,id'],
            'proposed_check_in_at' => ['nullable', 'date'],
            'proposed_check_out_at' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'attendance_record_id.required' => 'Vui lòng chọn bản ghi chấm công cần điều chỉnh.',
            'reason.required' => 'Vui lòng nhập lý do điều chỉnh.',
            'reason.min' => 'Lý do điều chỉnh phải có ít nhất 5 ký tự.',
        ]);

        $record = DB::table('attendance_records')->where('id', (int) $data['attendance_record_id'])->first();
        abort_unless($record !== null, 404, 'Không tìm thấy bản ghi chấm công.');

        if (! $isManager && (int) $record->user_id !== (int) $actor->id) {
            abort(403, 'Bạn chỉ được gửi yêu cầu điều chỉnh cho bản ghi chấm công của chính mình.');
        }

        $adjustment = $this->attendance->requestAdjustment($data, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã gửi yêu cầu điều chỉnh chấm công.', 'data' => $adjustment], 201);
        }

        return back()->with('success', 'Đã gửi yêu cầu điều chỉnh chấm công chờ quản lý phê duyệt.');
    }

    /**
     * Quản lý phê duyệt / từ chối điều chỉnh chấm công (D06.21).
     */
    public function reviewAdjustment(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManagementWrite();

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_note' => ['nullable', 'string', 'max:255'],
        ]);

        $adjustment = $this->attendance->reviewAdjustment($id, (string) $data['decision'], $data['review_note'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xử lý yêu cầu điều chỉnh chấm công.', 'data' => $adjustment]);
        }

        return back()->with('success', $data['decision'] === 'approve' ? 'Đã duyệt điều chỉnh chấm công (bản gốc được giữ nguyên).' : 'Đã từ chối yêu cầu điều chỉnh chấm công.');
    }

    /**
     * Tổng hợp số giờ làm việc theo kỳ (D06.22).
     */
    public function summary(Request $request): View|JsonResponse
    {
        $actor = $this->requireManagementRead();

        $filters = [
            'from_date' => $request->query('from_date', now()->startOfMonth()->toDateString()),
            'to_date' => $request->query('to_date', now()->endOfMonth()->toDateString()),
            'branch_id' => $request->query('branch_id'),
            'department' => $request->query('department'),
            'user_id' => $request->query('user_id'),
        ];

        if (! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            $filters['branch_id'] = (int) $actor->branch_id;
        }

        $summary = $this->attendance->summarizeAttendance($filters);
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $staffList = $this->listActiveStaff(! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);

        if ($request->expectsJson()) {
            return response()->json($summary);
        }

        return view('admin.d06.summary', [
            'summary' => $summary,
            'filters' => $filters,
            'branches' => $branches,
            'staffList' => $staffList,
            'departments' => EmployeeProfileService::DEPARTMENTS,
            'isOwner' => RbacService::hasAnyRole(['owner'], $actor),
        ]);
    }

    /**
     * Xuất bảng chấm công CSV UTF-8 BOM cho module D07 (D06.23).
     */
    public function exportSummary(Request $request): StreamedResponse
    {
        $actor = $this->requireManagementRead();

        $filters = [
            'from_date' => $request->query('from_date', now()->startOfMonth()->toDateString()),
            'to_date' => $request->query('to_date', now()->endOfMonth()->toDateString()),
            'branch_id' => $request->query('branch_id'),
            'department' => $request->query('department'),
            'user_id' => $request->query('user_id'),
        ];

        if (! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            $filters['branch_id'] = (int) $actor->branch_id;
        }

        $export = $this->attendance->exportTimesheetCsv($filters, (int) $actor->id);

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $export['headers']);
            foreach ($export['rows'] as $row) {
                $safeRow = array_map(function (string $cell): string {
                    if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, $row);
                fputcsv($out, $safeRow);
            }
            fclose($out);
        }, $export['filename'], [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Màn hình quầy hiện mã QR chấm công tự đổi; mỗi lần tải cũng tự đóng các ca đã hết giờ.
     */
    public function qrBoard(): View
    {
        $this->requireActiveUser();
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $this->attendance->autoCloseEndedShifts();

        $today = DB::table('attendance_records as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.work_date', now()->toDateString())->orderByDesc('a.check_in_at')
            ->get(['a.id', 'a.check_in_at', 'a.check_out_at', 'a.status', 'u.name']);

        return view('admin.d06.qr-board', [
            'qr' => $this->qr->current(),
            'seconds' => $this->qr->seconds(),
            'today' => $today,
            'statuses' => AttendanceService::ATTENDANCE_STATUSES,
        ]);
    }

    /**
     * Điện thoại nhân viên mở sau khi quét mã ở quầy: kiểm tra mã và mạng, rồi tự gửi lệnh báo danh.
     */
    public function scan(Request $request, string $token): View
    {
        $actor = $this->requireActiveUser();
        $open = $this->openRecordFor((int) $actor->id);

        return view('admin.d06.scan', [
            'token' => $token,
            'valid' => $this->qr->isValid($token),
            'networkOk' => $this->qr->isAllowedNetwork($request->ip()),
            'open' => $open,
            'requestKey' => (string) Str::uuid(),
        ]);
    }

    /**
     * Báo danh bằng mã QR: vào ca cho chính nhân viên đang đăng nhập (không ra ca, để quét lại không làm mất phiên).
     */
    public function scanCheckIn(Request $request): RedirectResponse
    {
        $actor = $this->requireActiveUser();
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'request_key' => ['required', 'string', 'max:100'],
        ]);
        abort_unless($this->qr->isValid($data['token']), 422, 'Mã QR đã hết hạn. Hãy quét lại mã đang hiện trên màn hình quầy.');
        abort_unless($this->qr->isAllowedNetwork($request->ip()), 403, 'Điện thoại cần kết nối Wi-Fi của quán để báo danh.');

        $open = $this->openRecordFor((int) $actor->id);
        if ($open !== null) {
            return redirect()->route('d06.me')->with('success', 'Bạn đã báo danh lúc '.substr((string) $open->check_in_at, 11, 5).'.');
        }

        $today = DB::table('attendance_records')->where('user_id', (int) $actor->id)
            ->where('work_date', now()->toDateString())->first(['check_in_at', 'check_out_at', 'status']);
        if ($today !== null) {
            return redirect()->route('d06.me')->withErrors(['scan' => AttendanceService::alreadyRecordedMessage($today)]);
        }

        $record = $this->attendance->checkIn((int) $actor->id, 'Báo danh bằng mã QR', 'd06-qr-'.$data['request_key'], (int) $actor->id);
        $message = 'Đã báo danh lúc '.substr((string) $record->check_in_at, 11, 5).'.';
        if ((int) ($record->meta['late_minutes'] ?? 0) > 0) {
            $message .= ' Ghi nhận đi muộn '.$record->meta['late_minutes'].' phút.';
        }

        return redirect()->route('d06.me')->with('success', $message);
    }

    /**
     * Trang chấm công của nhân viên: ca hôm nay, trạng thái đã báo danh, nút ra ca và lịch sử gần đây.
     */
    public function me(): View
    {
        $actor = $this->requireActiveUser();
        $userId = (int) $actor->id;
        $today = now()->toDateString();

        $shifts = DB::table('work_schedules as ws')->join('work_shifts as s', 's.id', '=', 'ws.work_shift_id')
            ->where('ws.user_id', $userId)->where('ws.work_date', $today)
            ->whereNotIn('ws.status', ['cancelled', 'draft'])
            ->orderBy('s.start_time')->get(['ws.id', 'ws.status', 's.name', 's.start_time', 's.end_time']);

        $recent = DB::table('attendance_records')->where('user_id', $userId)->orderByDesc('check_in_at')->limit(10)
            ->get()->map(function (object $record): object {
                $record->meta = $this->attendance->parseAttendanceMeta($record);
                $record->pending_reason = DB::table('attendance_adjustments')->where('attendance_record_id', $record->id)
                    ->where('status', 'pending')->value('reason');

                return $record;
            });

        return view('admin.d06.me', [
            'actor' => $actor,
            'shifts' => $shifts,
            'open' => $this->openRecordFor($userId),
            'recent' => $recent,
            'statuses' => AttendanceService::ATTENDANCE_STATUSES,
        ]);
    }

    private function openRecordFor(int $userId): ?object
    {
        return DB::table('attendance_records')->where('user_id', $userId)->whereNotNull('check_in_at')
            ->whereNull('check_out_at')->where('status', '!=', 'absent')->orderByDesc('id')->first();
    }

    private function requireActiveUser(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active),
            403,
            'Tài khoản không hợp lệ hoặc đã bị khóa.'
        );

        return $user;
    }

    private function requireManagementRead(): object
    {
        $user = $this->requireActiveUser();
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('shifts.view');

        return $user;
    }

    private function requireManagementWrite(): object
    {
        $user = $this->requireActiveUser();
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('shifts.approve');

        return $user;
    }

    private function isManager(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'manager'], $user);
    }

    private function listActiveStaff(?int $branchId = null)
    {
        $query = DB::table('users as u')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->where('u.active', true)
            ->where(function ($sub): void {
                $sub->whereNull('e.status')->orWhere('e.status', '!=', 'resigned');
            })
            ->select([
                'u.id',
                'u.name',
                'u.role',
                'u.branch_id',
                'e.code as employee_code',
                'e.full_name',
                'e.department',
            ]);

        if ($branchId !== null) {
            ReportScope::applyBranchScope($query, $branchId, 'u.branch_id');
        }

        return $query->orderBy('u.name')->get()->map(function (object $u): object {
            $u->display_name = $u->full_name ?: $u->name;

            return $u;
        });
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        $raw = $request->input('request_key')
            ?? $request->input('idempotency_key')
            ?? $request->header('Idempotency-Key');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
