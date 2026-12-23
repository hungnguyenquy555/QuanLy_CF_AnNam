@extends('layouts.metis')
@section('title', 'Đổi ca, Nghỉ phép & Điều chỉnh chấm công · '.$shop['shop_name'])
@section('topbar', 'Yêu cầu & Phê duyệt chấm công')
@section('content')
@php
    $statusBadges = [
        'pending' => 'bg-warning-subtle text-warning-emphasis',
        'approved' => 'bg-success-subtle text-success-emphasis',
        'rejected' => 'bg-danger-subtle text-danger-emphasis',
    ];
@endphp

<x-page-header
    title="Đổi ca, Nghỉ phép & Điều chỉnh chấm công"
    subtitle="Nhân viên gửi yêu cầu cá nhân; quản lý phê duyệt nguyên tử và bảo toàn nguyên bản chấm công thô."
    :back="['url' => route('d06.index'), 'label' => 'Về lịch làm việc']"
/>

{{-- Biểu mẫu gửi yêu cầu cá nhân --}}
<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Yêu cầu đổi ca</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d06.swaps.store') }}" class="row g-2">
                    @csrf
                    <div class="col-12">
                        <label class="form-label small" for="swap-sch">Ca làm của tôi</label>
                        <select class="form-select form-select-sm" id="swap-sch" name="work_schedule_id" required>
                            <option value="">-- Chọn ca cần đổi --</option>
                            @foreach($mySchedules as $ms)
                                <option value="{{ $ms->id }}">{{ \App\Support\VnDate::show($ms->work_date) }} · {{ $ms->shift_name }} ({{ substr((string) $ms->start_time, 0, 5) }}–{{ substr((string) $ms->end_time, 0, 5) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="swap-with">Nhân viên nhận thay</label>
                        <select class="form-select form-select-sm" id="swap-with" name="swap_with_user_id" required>
                            <option value="">-- Chọn nhân viên --</option>
                            @foreach($staffList as $st)
                                @continue((int) $st->id === $actorId)
                                <option value="{{ $st->id }}">{{ $st->display_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="swap-reason">Lý do đổi ca</label>
                        <textarea class="form-control form-control-sm" id="swap-reason" name="reason" rows="2" minlength="5" required placeholder="Nhập tối thiểu 5 ký tự..."></textarea>
                    </div>
                    <div class="col-12 d-grid">
                        <button class="btn btn-sm btn-primary" type="submit">Gửi yêu cầu đổi ca</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Đơn xin nghỉ phép</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d06.leaves.store') }}" class="row g-2">
                    @csrf
                    <div class="col-12">
                        <label class="form-label small" for="leave-kind">Loại nghỉ phép</label>
                        <select class="form-select form-select-sm" id="leave-kind" name="kind" required>
                            @foreach($leaveKinds as $k => $label)
                                <option value="{{ $k }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small" for="leave-start">Từ ngày</label>
                        <input class="form-control form-control-sm" id="leave-start" type="date" name="start_date" value="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small" for="leave-end">Đến ngày</label>
                        <input class="form-control form-control-sm" id="leave-end" type="date" name="end_date" value="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="leave-reason">Lý do nghỉ phép</label>
                        <textarea class="form-control form-control-sm" id="leave-reason" name="reason" rows="2" minlength="5" required placeholder="Nhập tối thiểu 5 ký tự..."></textarea>
                    </div>
                    <div class="col-12 d-grid">
                        <button class="btn btn-sm btn-primary" type="submit">Gửi đơn nghỉ phép</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Đề nghị điều chỉnh chấm công</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d06.attendance.adjustments.store') }}" class="row g-2">
                    @csrf
                    <div class="col-12">
                        <label class="form-label small" for="adj-rec">Bản ghi chấm công</label>
                        <select class="form-select form-select-sm" id="adj-rec" name="attendance_record_id" required>
                            <option value="">-- Chọn bản ghi --</option>
                            @foreach($myAttendance as $att)
                                <option value="{{ $att->id }}">#{{ $att->id }} · {{ \App\Support\VnDate::show($att->work_date) }} ({{ $att->display_name }} · {{ $att->check_out_at ? $att->minutes.'p' : 'Chưa checkout' }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small" for="adj-in">Giờ vào đề xuất</label>
                        <input class="form-control form-control-sm" id="adj-in" type="datetime-local" name="proposed_check_in_at">
                    </div>
                    <div class="col-6">
                        <label class="form-label small" for="adj-out">Giờ ra đề xuất</label>
                        <input class="form-control form-control-sm" id="adj-out" type="datetime-local" name="proposed_check_out_at">
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="adj-reason">Lý do điều chỉnh</label>
                        <textarea class="form-control form-control-sm" id="adj-reason" name="reason" rows="2" minlength="5" required placeholder="VD: Quên bấm check-out khi hết ca đêm..."></textarea>
                    </div>
                    <div class="col-12 d-grid">
                        <button class="btn btn-sm btn-primary" type="submit">Gửi đề nghị điều chỉnh</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

{{-- Công cụ đối chiếu quản trị (D06.18, D06.19) --}}
@if($isManager)
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Đối chiếu vắng mặt & Xác nhận tăng ca</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('d06.attendance.mark-absent') }}" class="row g-2 align-items-end mb-3">
            @csrf
            <div class="col-md-4">
                <label class="form-label small" for="absent-date">Đối chiếu các ca chưa chấm công ngày</label>
                <input class="form-control form-control-sm" id="absent-date" type="date" name="work_date" value="{{ now()->toDateString() }}" required>
            </div>
            <div class="col-md-3">
                <button class="btn btn-sm btn-outline-danger" type="submit">Đánh dấu vắng mặt theo ngày</button>
            </div>
        </form>

        @php $pendingOtRecords = $myAttendance->filter(fn($r) => ($r->meta['overtime_status'] ?? 'none') === 'pending'); @endphp
        @if($pendingOtRecords->isEmpty())
            <div class="text-muted small">Chưa có dữ liệu tăng ca chờ xác nhận.</div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Ngày</th>
                            <th>Nhân viên</th>
                            <th>Ngoài ca phát sinh</th>
                            <th class="text-end">Xác nhận</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pendingOtRecords as $otRec)
                            <tr>
                                <td class="font-monospace">{{ \App\Support\VnDate::show($otRec->work_date) }}</td>
                                <td>{{ $otRec->display_name }}</td>
                                <td><strong>{{ $otRec->meta['overtime_minutes'] }} phút</strong></td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <form method="post" action="{{ route('d06.attendance.overtime.confirm', $otRec->id) }}">
                                            @csrf
                                            <input type="hidden" name="decision" value="confirm">
                                            <button class="btn btn-sm btn-success" type="submit">Xác nhận tăng ca</button>
                                        </form>
                                        <form method="post" action="{{ route('d06.attendance.overtime.confirm', $otRec->id) }}">
                                            @csrf
                                            <input type="hidden" name="decision" value="reject">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Từ chối</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endif

{{-- Danh sách yêu cầu điều chỉnh chấm công (D06.21) --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Yêu cầu điều chỉnh chấm công</h2>
        <span class="badge text-bg-light border">{{ $adjustments->count() }} yêu cầu</span>
    </div>
    @if($adjustments->isEmpty())
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu yêu cầu điều chỉnh chấm công.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Nhân viên / Ngày</th>
                        <th>Dữ liệu gốc (Bất biến)</th>
                        <th>Đề xuất điều chỉnh</th>
                        <th>Lý do</th>
                        <th>Trạng thái</th>
                        @if($isManager)<th class="text-end pe-3">Phê duyệt</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($adjustments as $adj)
                        <tr>
                            <td class="ps-3">
                                <div class="fw-semibold">{{ $adj->display_name }}</div>
                                <small class="text-muted font-monospace">{{ \App\Support\VnDate::show($adj->work_date) }}</small>
                            </td>
                            <td>
                                <div>Vào: <span class="font-monospace">{{ \App\Support\VnDate::show($adj->raw_check_in_at ?? null) }}</span></div>
                                <div>Ra: <span class="font-monospace">{{ \App\Support\VnDate::show($adj->raw_check_out_at ?? null, 'Chưa checkout') }}</span></div>
                                <small class="text-muted">Phút gốc: {{ $adj->raw_minutes }}p</small>
                            </td>
                            <td>
                                <div>Vào: <span class="font-monospace">{{ \App\Support\VnDate::show($adj->proposed_check_in_at) }}</span></div>
                                <div>Ra: <span class="font-monospace">{{ \App\Support\VnDate::show($adj->proposed_check_out_at) }}</span></div>
                                <small class="text-primary">Phút đề xuất: <strong>{{ $adj->proposed_minutes }}p</strong></small>
                            </td>
                            <td>{{ $adj->reason }}</td>
                            <td>
                                <span class="badge {{ $statusBadges[$adj->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                    {{ $adjustmentStatuses[$adj->status] ?? $adj->status }}
                                </span>
                            </td>
                            @if($isManager)
                                <td class="text-end pe-3">
                                    @if($adj->status === 'pending')
                                        <div class="d-inline-flex gap-1">
                                            <form method="post" action="{{ route('d06.attendance.adjustments.review', $adj->id) }}">
                                                @csrf
                                                <input type="hidden" name="decision" value="approve">
                                                <button class="btn btn-sm btn-success" type="submit">Duyệt</button>
                                            </form>
                                            <form method="post" action="{{ route('d06.attendance.adjustments.review', $adj->id) }}">
                                                @csrf
                                                <input type="hidden" name="decision" value="reject">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Từ chối</button>
                                            </form>
                                        </div>
                                    @else
                                        <small class="text-muted">{{ $adj->approved_by_name ?? 'Đã xử lý' }}</small>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- Danh sách yêu cầu đổi ca & nghỉ phép --}}
<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Yêu cầu đổi ca</h2>
                <span class="badge text-bg-light border">{{ $swapRequests->count() }}</span>
            </div>
            @if($swapRequests->isEmpty())
                <div class="card-body text-center text-muted py-4">Chưa có dữ liệu yêu cầu đổi ca.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Người đổi</th>
                                <th>Ngày</th>
                                <th>Lý do</th>
                                <th>Trạng thái</th>
                                @if($isManager)<th class="text-end pe-3">Duyệt</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($swapRequests as $sr)
                                <tr>
                                    <td class="ps-3">
                                        <div><strong>{{ $sr->display_name }}</strong> → {{ $sr->swap_display_name }}</div>
                                    </td>
                                    <td class="font-monospace">{{ \App\Support\VnDate::show($sr->start_date) }}</td>
                                    <td>{{ $sr->display_reason }}</td>
                                    <td>
                                        <span class="badge {{ $statusBadges[$sr->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                            {{ $requestStatuses[$sr->status] ?? $sr->status }}
                                        </span>
                                    </td>
                                    @if($isManager)
                                        <td class="text-end pe-3">
                                            @if($sr->status === 'pending')
                                                <div class="d-inline-flex gap-1">
                                                    <form method="post" action="{{ route('d06.swaps.review', $sr->id) }}">
                                                        @csrf
                                                        <input type="hidden" name="decision" value="approve">
                                                        <button class="btn btn-sm btn-success" type="submit">Duyệt</button>
                                                    </form>
                                                    <form method="post" action="{{ route('d06.swaps.review', $sr->id) }}">
                                                        @csrf
                                                        <input type="hidden" name="decision" value="reject">
                                                        <button class="btn btn-sm btn-outline-danger" type="submit">Từ chối</button>
                                                    </form>
                                                </div>
                                            @else
                                                <small class="text-muted">{{ $sr->approved_by_name ?? 'Đã xử lý' }}</small>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Đơn xin nghỉ phép</h2>
                <span class="badge text-bg-light border">{{ $leaveRequests->count() }}</span>
            </div>
            @if($leaveRequests->isEmpty())
                <div class="card-body text-center text-muted py-4">Chưa có dữ liệu đơn xin nghỉ phép.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Nhân viên</th>
                                <th>Loại / Thời gian</th>
                                <th>Lý do</th>
                                <th>Trạng thái</th>
                                @if($isManager)<th class="text-end pe-3">Duyệt</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($leaveRequests as $lr)
                                <tr>
                                    <td class="ps-3 fw-semibold">{{ $lr->display_name }}</td>
                                    <td>
                                        <div>{{ $leaveKinds[$lr->kind] ?? $lr->kind }}</div>
                                        <small class="text-muted font-monospace">{{ \App\Support\VnDate::show($lr->start_date) }} → {{ \App\Support\VnDate::show($lr->end_date) }}</small>
                                    </td>
                                    <td>{{ $lr->display_reason }}</td>
                                    <td>
                                        <span class="badge {{ $statusBadges[$lr->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                            {{ $requestStatuses[$lr->status] ?? $lr->status }}
                                        </span>
                                    </td>
                                    @if($isManager)
                                        <td class="text-end pe-3">
                                            @if($lr->status === 'pending')
                                                <div class="d-inline-flex gap-1">
                                                    <form method="post" action="{{ route('d06.leaves.review', $lr->id) }}">
                                                        @csrf
                                                        <input type="hidden" name="decision" value="approve">
                                                        <button class="btn btn-sm btn-success" type="submit">Duyệt</button>
                                                    </form>
                                                    <form method="post" action="{{ route('d06.leaves.review', $lr->id) }}">
                                                        @csrf
                                                        <input type="hidden" name="decision" value="reject">
                                                        <button class="btn btn-sm btn-outline-danger" type="submit">Từ chối</button>
                                                    </form>
                                                </div>
                                            @else
                                                <small class="text-muted">{{ $lr->approved_by_name ?? 'Đã xử lý' }}</small>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
