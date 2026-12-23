@extends('layouts.metis')
@section('title', 'Lịch làm việc & Chấm công · '.$shop['shop_name'])
@section('topbar', 'Lịch làm việc & Chấm công')
@section('content')
@php
    $scheduleBadges = [
        'scheduled' => 'bg-primary-subtle text-primary-emphasis',
        'draft' => 'bg-secondary-subtle text-secondary-emphasis',
        'registered' => 'bg-info-subtle text-info-emphasis',
        'pending_swap' => 'bg-warning-subtle text-warning-emphasis',
        'leave_approved' => 'bg-purple-subtle text-body',
        'absent' => 'bg-danger-subtle text-danger-emphasis',
        'completed' => 'bg-success-subtle text-success-emphasis',
        'cancelled' => 'bg-light text-muted border',
    ];
    $attBadges = [
        'open' => 'bg-info-subtle text-info-emphasis',
        'present' => 'bg-success-subtle text-success-emphasis',
        'late' => 'bg-warning-subtle text-warning-emphasis',
        'early_leave' => 'bg-warning-subtle text-warning-emphasis',
        'late_early' => 'bg-danger-subtle text-danger-emphasis',
        'absent' => 'bg-danger-subtle text-danger-emphasis',
    ];
@endphp

<x-page-header title="Lịch làm việc & Chấm công" subtitle="Phân ca, theo dõi lịch ngày/tuần/tháng và chấm công vào/ra ca theo thời gian máy chủ.">
    @if($isManager)
        <a class="btn btn-outline-secondary" href="{{ route('d06.shifts') }}">
            <i class="bi bi-clock me-1"></i>Mẫu ca làm việc
        </a>
        <a class="btn btn-outline-secondary" href="{{ route('d06.summary') }}">
            <i class="bi bi-table me-1"></i>Tổng hợp công
        </a>
    @endif
    <a class="btn btn-outline-primary" href="{{ route('d06.requests') }}">
        <i class="bi bi-arrow-left-right me-1"></i>Đổi ca, Nghỉ phép & Điều chỉnh
    </a>
</x-page-header>

{{-- Chấm công vào/ra nhanh cho tài khoản hiện tại (D06.13..D06.15) --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Chấm công cá nhân hôm nay</h2>
        @if($openAttendance)
            <span class="badge bg-info-subtle text-info-emphasis">Đang trong ca từ {{ substr((string) $openAttendance->check_in_at, 11, 5) }} ({{ \App\Support\VnDate::show($openAttendance->work_date) }})</span>
        @else
            <span class="badge text-bg-light border">Chưa mở phiên chấm công</span>
        @endif
    </div>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-6">
                <form method="post" action="{{ route('d06.attendance.check-in') }}" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="col-8">
                        <label class="form-label small" for="checkin-note">Ghi chú vào ca</label>
                        <input class="form-control form-control-sm" id="checkin-note" name="note" placeholder="Ghi chú tùy chọn...">
                    </div>
                    <div class="col-4 d-grid">
                        <button class="btn btn-sm btn-success" type="submit" @disabled((bool) $openAttendance)>
                            <i class="bi bi-box-arrow-in-right me-1"></i>Vào ca
                        </button>
                    </div>
                </form>
            </div>
            <div class="col-md-6">
                <form method="post" action="{{ route('d06.attendance.check-out') }}" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="col-8">
                        <label class="form-label small" for="checkout-note">Ghi chú ra ca</label>
                        <input class="form-control form-control-sm" id="checkout-note" name="note" placeholder="Ghi chú khi kết thúc ca...">
                    </div>
                    <div class="col-4 d-grid">
                        <button class="btn btn-sm btn-warning" type="submit" @disabled(! $openAttendance)>
                            <i class="bi bi-box-arrow-right me-1"></i>Ra ca
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

{{-- Bộ lọc xem lịch theo ngày / tuần / tháng (D06.04..D06.06) --}}
<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d06.index') }}" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small" for="cal-view">Chế độ xem</label>
                <select class="form-select form-select-sm" id="cal-view" name="view">
                    <option value="day" @selected($calendar['view'] === 'day')>Theo ngày</option>
                    <option value="week" @selected($calendar['view'] === 'week')>Theo tuần</option>
                    <option value="month" @selected($calendar['view'] === 'month')>Theo tháng</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="cal-date">Ngày mốc</label>
                <input class="form-control form-control-sm" id="cal-date" type="date" name="date" value="{{ $calendar['anchor_date'] }}">
            </div>
            @if($isManager)
                <div class="col-md-2">
                    <label class="form-label small" for="cal-dept">Bộ phận</label>
                    <select class="form-select form-select-sm" id="cal-dept" name="department">
                        <option value="">Tất cả bộ phận</option>
                        @foreach($departments as $deptKey => $deptLabel)
                            <option value="{{ $deptKey }}" @selected(($filters['department'] ?? '') === $deptKey)>{{ $deptLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small" for="cal-user">Nhân viên</label>
                    <select class="form-select form-select-sm" id="cal-user" name="user_id">
                        <option value="">Tất cả nhân viên</option>
                        @foreach($staffList as $st)
                            <option value="{{ $st->id }}" @selected((int) ($filters['user_id'] ?? 0) === (int) $st->id)>{{ $st->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                @if($isOwner)
                <div class="col-md-2">
                    <label class="form-label small" for="cal-branch">Cơ sở</label>
                    <select class="form-select form-select-sm" id="cal-branch" name="branch_id">
                        <option value="">Tất cả</option>
                        @foreach($branches as $br)
                            <option value="{{ $br->id }}" @selected((int) ($filters['branch_id'] ?? 0) === (int) $br->id)>{{ $br->name }}</option>
                        @endforeach
                    </select>
                </div>
                @endif
            @endif
            <div class="col-md-1 d-grid">
                <button class="btn btn-sm btn-primary" type="submit">Xem</button>
            </div>
        </form>
    </div>
</div>

{{-- Phân ca / Sao chép lịch / Tự đăng ký ca --}}
<div class="row g-3 mb-4">
    @if($isManager)
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">Phân ca nhân viên</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('d06.schedules.assign') }}" class="row g-2">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-6">
                            <label class="form-label small" for="assign-user">Nhân viên</label>
                            <select class="form-select form-select-sm" id="assign-user" name="user_id" required>
                                <option value="">-- Chọn nhân viên --</option>
                                @foreach($staffList as $st)
                                    <option value="{{ $st->id }}">{{ $st->display_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small" for="assign-shift">Ca làm việc</label>
                            <select class="form-select form-select-sm" id="assign-shift" name="work_shift_id" required>
                                <option value="">-- Chọn ca --</option>
                                @foreach($shifts as $sh)
                                    <option value="{{ $sh->id }}">{{ $sh->name }} ({{ $sh->start_hm }}–{{ $sh->end_hm }}{{ $sh->overnight ? ' +1' : '' }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small" for="assign-date">Ngày làm việc</label>
                            <input class="form-control form-control-sm" id="assign-date" type="date" name="work_date" value="{{ $calendar['anchor_date'] }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small" for="assign-status">Trạng thái</label>
                            <select class="form-select form-select-sm" id="assign-status" name="status">
                                <option value="scheduled">Chính thức</option>
                                <option value="draft">Lịch nháp</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-grid align-items-end">
                            <button class="btn btn-sm btn-primary mt-md-4" type="submit">Phân ca</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Sao chép lịch sang kỳ mới</h2>
                    <form method="post" action="{{ route('d06.schedules.publish') }}">
                        @csrf
                        <input type="hidden" name="start_date" value="{{ $calendar['start_date'] }}">
                        <input type="hidden" name="end_date" value="{{ $calendar['end_date'] }}">
                        <button class="btn btn-sm btn-outline-success" type="submit">Xuất bản lịch nháp</button>
                    </form>
                </div>
                <div class="card-body">
                    <form method="post" action="{{ route('d06.schedules.copy') }}" class="row g-2">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-4">
                            <label class="form-label small" for="copy-src-start">Từ ngày nguồn</label>
                            <input class="form-control form-control-sm" id="copy-src-start" type="date" name="source_start_date" value="{{ $calendar['start_date'] }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small" for="copy-src-end">Đến ngày nguồn</label>
                            <input class="form-control form-control-sm" id="copy-src-end" type="date" name="source_end_date" value="{{ $calendar['end_date'] }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small" for="copy-dst-start">Ngày bắt đầu đích</label>
                            <input class="form-control form-control-sm" id="copy-dst-start" type="date" name="target_start_date" value="{{ \Carbon\Carbon::parse($calendar['start_date'])->addWeek()->toDateString() }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small" for="copy-mode">Khi trùng ca</label>
                            <select class="form-select form-select-sm" id="copy-mode" name="conflict_mode">
                                <option value="skip">Bỏ qua ca trùng & báo cáo</option>
                                <option value="abort">Chặn toàn bộ nếu có trùng</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-grid align-items-end">
                            <button class="btn btn-sm btn-outline-primary mt-md-4" type="submit">Sao chép lịch nháp</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @else
        <div class="col-12">
            <div class="card">
                <div class="card-header"><h2 class="h6 mb-0">Đăng ký ca làm khả dụng</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('d06.schedules.register') }}" class="row g-2 align-items-end">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-4">
                            <label class="form-label small" for="reg-shift">Chọn ca làm việc</label>
                            <select class="form-select form-select-sm" id="reg-shift" name="work_shift_id" required>
                                <option value="">-- Chọn ca --</option>
                                @foreach($shifts as $sh)
                                    <option value="{{ $sh->id }}">{{ $sh->name }} ({{ $sh->start_hm }}–{{ $sh->end_hm }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small" for="reg-date">Ngày làm việc</label>
                            <input class="form-control form-control-sm" id="reg-date" type="date" name="work_date" value="{{ $calendar['anchor_date'] }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small" for="reg-note">Ghi chú</label>
                            <input class="form-control form-control-sm" id="reg-note" name="note" placeholder="Ghi chú mong muốn...">
                        </div>
                        <div class="col-md-2 d-grid">
                            <button class="btn btn-sm btn-primary" type="submit">Đăng ký ca</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
</div>

{{-- Bảng lịch làm việc theo kỳ --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Lịch phân ca ({{ \App\Support\VnDate::show($calendar['start_date']) }} – {{ \App\Support\VnDate::show($calendar['end_date']) }})</h2>
        <span class="badge text-bg-light border">{{ $calendar['schedules']->count() }} lượt ca</span>
    </div>
    @if($calendar['schedules']->isEmpty())
        <div class="card-body text-center text-muted py-5">Chưa có dữ liệu lịch làm việc trong khoảng thời gian này.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Ngày</th>
                        <th>Nhân viên</th>
                        <th>Ca làm việc</th>
                        <th>Thời lượng</th>
                        <th>Trạng thái</th>
                        @if($isManager)<th class="text-end pe-3">Thao tác</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($calendar['schedules'] as $sch)
                        <tr>
                            <td class="ps-3 font-monospace">{{ \App\Support\VnDate::show($sch->work_date) }}</td>
                            <td>
                                <div class="fw-semibold">{{ $sch->display_name }}</div>
                                <small class="text-muted">{{ $departments[$sch->department ?? ''] ?? ($sch->department ?: 'Chưa phân bộ phận') }}</small>
                            </td>
                            <td>
                                <div>{{ $sch->shift_name }} <small class="text-muted">({{ $sch->shift_code }})</small></div>
                                <small class="text-muted">{{ $sch->start_hm }} – {{ $sch->end_hm }} @if($sch->overnight)<span class="badge bg-dark-subtle text-dark-emphasis">Qua ngày</span>@endif</small>
                            </td>
                            <td>
                                <div>{{ $sch->net_minutes }} phút công</div>
                                <small class="text-muted">Trước nghỉ: {{ $sch->gross_minutes }}p · Nghỉ: {{ $sch->break_minutes }}p</small>
                            </td>
                            <td>
                                <span class="badge {{ $scheduleBadges[$sch->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                    {{ $scheduleStatuses[$sch->status] ?? $sch->status }}
                                </span>
                            </td>
                            @if($isManager)
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        @if(in_array($sch->status, ['registered', 'draft'], true))
                                            <form method="post" action="{{ route('d06.schedules.approve', $sch->id) }}">
                                                @csrf
                                                <button class="btn btn-sm btn-outline-success" type="submit">Duyệt</button>
                                            </form>
                                        @endif
                                        @if(in_array($sch->status, ['scheduled', 'registered'], true))
                                            <form method="post" action="{{ route('d06.schedules.absent', $sch->id) }}">
                                                @csrf
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Vắng</button>
                                            </form>
                                        @endif
                                        @if(! in_array($sch->status, ['completed', 'absent', 'cancelled'], true))
                                            <form method="post" action="{{ route('d06.schedules.cancel', $sch->id) }}">
                                                @csrf
                                                <button class="btn btn-sm btn-outline-secondary" type="submit">Hủy</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- Danh sách chấm công trong kỳ --}}
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Dữ liệu chấm công trong kỳ</h2>
        <span class="badge text-bg-light border">{{ $attendanceRecords->count() }} bản ghi</span>
    </div>
    @if($attendanceRecords->isEmpty())
        <div class="card-body text-center text-muted py-5">Chưa có dữ liệu chấm công trong khoảng thời gian này.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Ngày</th>
                        <th>Nhân viên</th>
                        <th>Giờ vào / ra thực tế</th>
                        <th>Công chuẩn / Hiệu lực</th>
                        <th>Đi muộn / Về sớm / Tăng ca</th>
                        <th>Trạng thái</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($attendanceRecords as $rec)
                        @php $m = $rec->meta; @endphp
                        <tr>
                            <td class="ps-3 font-monospace">{{ \App\Support\VnDate::show($rec->work_date) }}</td>
                            <td>{{ $rec->display_name }}</td>
                            <td>
                                <div>Vào: <span class="font-monospace">{{ \App\Support\VnDate::show($rec->check_in_at ?? null) }}</span></div>
                                <div>Ra: <span class="font-monospace">{{ \App\Support\VnDate::show($rec->check_out_at ?? null, 'Chưa checkout') }}</span></div>
                                @if($rec->approved_adjustment)
                                    <small class="text-success">Điều chỉnh duyệt: {{ \App\Support\VnDate::show($rec->approved_adjustment->proposed_check_in_at) }} → {{ \App\Support\VnDate::show($rec->approved_adjustment->proposed_check_out_at) }}</small>
                                @endif
                            </td>
                            <td>
                                <div>Gốc: <strong>{{ $rec->minutes }} phút</strong> (Trước nghỉ: {{ $m['gross_minutes'] }}p, Nghỉ: {{ $m['break_minutes'] }}p)</div>
                                @if($rec->approved_adjustment)
                                    <small class="text-success">Áp dụng sau điều chỉnh: <strong>{{ $rec->effective_minutes }} phút</strong></small>
                                @endif
                            </td>
                            <td>
                                @if($m['late_minutes'] > 0)<span class="badge bg-warning-subtle text-warning-emphasis">Muộn {{ $m['late_minutes'] }}p</span>@endif
                                @if($m['early_leave_minutes'] > 0)<span class="badge bg-warning-subtle text-warning-emphasis">Về sớm {{ $m['early_leave_minutes'] }}p</span>@endif
                                @if($m['overtime_minutes'] > 0)
                                    <span class="badge bg-info-subtle text-info-emphasis">OT {{ $m['overtime_minutes'] }}p ({{ $overtimeStatuses[$m['overtime_status']] ?? $m['overtime_status'] }})</span>
                                @endif
                                @if($m['late_minutes'] === 0 && $m['early_leave_minutes'] === 0 && $m['overtime_minutes'] === 0)
                                    <span class="text-muted small">Chuẩn lịch</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $attBadges[$rec->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                    {{ $attendanceStatuses[$rec->status] ?? $rec->status }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
