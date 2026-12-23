@extends('layouts.metis')
@section('title', 'Tổng hợp chấm công · '.$shop['shop_name'])
@section('topbar', 'Tổng hợp giờ làm việc & Bảng chấm công')
@section('content')
<x-page-header
    title="Tổng hợp giờ làm việc & Xuất bảng chấm công"
    subtitle="Tổng hợp giờ công chuẩn, tăng ca đã xác nhận, đi muộn/về sớm, vắng mặt và nghỉ phép theo kỳ (ưu tiên giờ điều chỉnh đã duyệt)."
    :back="['url' => route('d06.index'), 'label' => 'Về lịch làm việc']"
>
    <a class="btn btn-outline-primary" href="{{ route('d06.summary.export', array_filter($filters)) }}">
        <i class="bi bi-download me-1"></i>Xuất bảng chấm công (CSV)
    </a>
</x-page-header>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d06.summary') }}" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small" for="sum-from">Từ ngày</label>
                <input class="form-control form-control-sm" id="sum-from" type="date" name="from_date" value="{{ $summary['from_date'] }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="sum-to">Đến ngày</label>
                <input class="form-control form-control-sm" id="sum-to" type="date" name="to_date" value="{{ $summary['to_date'] }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="sum-dept">Bộ phận</label>
                <select class="form-select form-select-sm" id="sum-dept" name="department">
                    <option value="">Tất cả bộ phận</option>
                    @foreach($departments as $deptKey => $deptLabel)
                        <option value="{{ $deptKey }}" @selected(($filters['department'] ?? '') === $deptKey)>{{ $deptLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="sum-user">Nhân viên</label>
                <select class="form-select form-select-sm" id="sum-user" name="user_id">
                    <option value="">Tất cả nhân viên</option>
                    @foreach($staffList as $st)
                        <option value="{{ $st->id }}" @selected((int) ($filters['user_id'] ?? 0) === (int) $st->id)>{{ $st->display_name }}</option>
                    @endforeach
                </select>
            </div>
            @if($isOwner)
            <div class="col-md-2">
                <label class="form-label small" for="sum-branch">Cơ sở</label>
                <select class="form-select form-select-sm" id="sum-branch" name="branch_id">
                    <option value="">Tất cả</option>
                    @foreach($branches as $br)
                        <option value="{{ $br->id }}" @selected((int) ($filters['branch_id'] ?? 0) === (int) $br->id)>{{ $br->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="col-md-1 d-grid">
                <button class="btn btn-sm btn-primary" type="submit">Lọc</button>
            </div>
        </form>
    </div>
</div>

@if(! $summary['has_data'])
    <div class="card">
        <div class="card-body text-center text-muted py-5">
            Chưa có dữ liệu chấm công trong kỳ {{ \App\Support\VnDate::show($summary['from_date']) }} – {{ \App\Support\VnDate::show($summary['to_date']) }}.
        </div>
    </div>
@else
    <div class="stat-strip mb-4">
        <div class="stat">
            <span class="stat-label">Tổng giờ công chuẩn</span>
            <span class="stat-value">{{ $summary['totals']['regular_hours'] }} giờ</span>
            <span class="stat-note">{{ $summary['totals']['regular_minutes'] }} phút · {{ $summary['totals']['worked_shifts'] }} ca làm</span>
        </div>
        <div class="stat">
            <span class="stat-label">Tăng ca đã xác nhận</span>
            <span class="stat-value">{{ $summary['totals']['overtime_confirmed_hours'] }} giờ</span>
            <span class="stat-note">{{ $summary['totals']['overtime_pending_minutes'] }} phút chờ xác nhận</span>
        </div>
        <div class="stat">
            <span class="stat-label">Vi phạm / Vắng mặt</span>
            <span class="stat-value">{{ $summary['totals']['late_count'] + $summary['totals']['early_leave_count'] + $summary['totals']['absent_count'] }}</span>
            <span class="stat-note">{{ $summary['totals']['late_count'] }} muộn · {{ $summary['totals']['early_leave_count'] }} về sớm · {{ $summary['totals']['absent_count'] }} vắng</span>
        </div>
        <div class="stat">
            <span class="stat-label">Điều chỉnh & Nghỉ phép</span>
            <span class="stat-value">{{ $summary['totals']['adjustment_count'] }} / {{ $summary['totals']['leave_days'] }} ngày</span>
            <span class="stat-note">{{ $summary['totals']['unclosed_count'] }} ca chưa checkout</span>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Bảng tổng hợp công kỳ {{ \App\Support\VnDate::show($summary['from_date']) }} – {{ \App\Support\VnDate::show($summary['to_date']) }}</h2>
            <span class="badge text-bg-light border">{{ $summary['rows']->count() }} nhân sự</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Nhân viên</th>
                        <th>Bộ phận / Cơ sở</th>
                        <th class="text-end">Số ca</th>
                        <th class="text-end">Công chuẩn</th>
                        <th class="text-end">Tăng ca duyệt</th>
                        <th class="text-end">Đi muộn</th>
                        <th class="text-end">Về sớm</th>
                        <th class="text-end">Vắng / Nghỉ phép</th>
                        <th class="text-end pe-3">Điều chỉnh / Thiếu checkout</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($summary['rows'] as $row)
                        <tr>
                            <td class="ps-3">
                                <div class="fw-semibold">{{ $row->full_name }}</div>
                                <small class="text-muted font-monospace">{{ $row->employee_code }}</small>
                            </td>
                            <td>
                                <div>{{ $departments[$row->department] ?? ($row->department ?: 'Chưa phân bộ phận') }}</div>
                                <small class="text-muted">{{ $row->branch_name }}</small>
                            </td>
                            <td class="text-end">{{ $row->worked_shifts }}</td>
                            <td class="text-end">
                                <strong>{{ $row->regular_hours }} giờ</strong>
                                <div><small class="text-muted">{{ $row->regular_minutes }} phút</small></div>
                            </td>
                            <td class="text-end">
                                <strong>{{ $row->overtime_confirmed_hours }} giờ</strong>
                                <div><small class="text-muted">{{ $row->overtime_confirmed_minutes }}p duyệt @if($row->overtime_pending_minutes > 0)· {{ $row->overtime_pending_minutes }}p chờ @endif</small></div>
                            </td>
                            <td class="text-end">{{ $row->late_count }} lần ({{ $row->late_minutes }}p)</td>
                            <td class="text-end">{{ $row->early_leave_count }} lần ({{ $row->early_leave_minutes }}p)</td>
                            <td class="text-end">{{ $row->absent_count }} vắng · {{ $row->leave_days }} ngày phép</td>
                            <td class="text-end pe-3">
                                <span class="badge bg-info-subtle text-info-emphasis">{{ $row->adjustment_count }} điều chỉnh</span>
                                @if($row->unclosed_count > 0)
                                    <span class="badge bg-danger-subtle text-danger-emphasis">{{ $row->unclosed_count }} thiếu checkout</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
@endsection
