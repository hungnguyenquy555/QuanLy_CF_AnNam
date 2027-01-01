@extends('layouts.metis')
@section('title', 'Quản lý tiền lương · '.$shop['shop_name'])
@section('topbar', 'Quản lý tiền lương')
@section('content')
@php
    $mode = $viewMode ?? 'runs';
    $statusBadges = [
        'draft' => 'bg-secondary-subtle text-secondary-emphasis',
        'approved' => 'bg-info-subtle text-info-emphasis',
        'locked' => 'bg-success-subtle text-success-emphasis',
    ];
    $payStatusBadges = [
        'paid' => 'bg-success-subtle text-success-emphasis',
        'partial' => 'bg-warning-subtle text-warning-emphasis',
        'unpaid' => 'bg-danger-subtle text-danger-emphasis',
    ];
    $payStatusLabels = [
        'paid' => 'Đã trả đủ',
        'partial' => 'Trả một phần',
        'unpaid' => 'Chưa thanh toán',
    ];
@endphp

<x-page-header
    title="Quản lý tiền lương"
    subtitle="Lấy giờ công từ chấm công, tính lương, duyệt, chốt bảng lương và ghi khoản đã trả vào sổ quỹ."
>
    <a class="btn {{ $mode === 'runs' ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('d07.index') }}">
        <i class="bi bi-journal-check me-1"></i>Bảng lương
    </a>
    <a class="btn {{ $mode === 'create' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d07.runs.create') }}">
        <i class="bi bi-calculator me-1"></i>Tổng hợp & Lập lương
    </a>
    <a class="btn btn-outline-secondary" href="{{ route('d07.rules') }}">
        <i class="bi bi-sliders me-1"></i>Mức lương & Phụ cấp/Thưởng
    </a>
    <a class="btn {{ $mode === 'history' ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('d07.history') }}">
        <i class="bi bi-clock-history me-1"></i>Lịch sử trả lương
    </a>
</x-page-header>

@if($mode === 'create')
    {{-- Màn hình tổng hợp công D06, cảnh báo thiếu dữ liệu & lập bảng lương nháp (D07.10..D07.12, D07.14) --}}
    <div class="card mb-4">
        <div class="card-body">
            <form method="get" action="{{ route('d07.runs.create') }}" class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label small" for="create-filter-period">Kỳ lương (YYYY-MM)</label>
                    <input class="form-control form-control-sm" id="create-filter-period" name="period" value="{{ $basePeriod }}" placeholder="2026-12">
                </div>
                @if($isOwner)
                <div class="col-md-3">
                    <label class="form-label small" for="create-filter-branch">Cơ sở</label>
                    <select class="form-select form-select-sm" id="create-filter-branch" name="branch_id">
                        @foreach($branches as $br)
                            <option value="{{ $br->id }}" @selected((int) $branchId === (int) $br->id)>{{ $br->name }}</option>
                        @endforeach
                    </select>
                </div>
                @endif
                <div class="col-md-2 d-grid">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Đối chiếu công</button>
                </div>
            </form>
        </div>
    </div>

    @if(! empty($preview['warnings']))
        <div class="alert alert-warning mb-4" role="alert">
            <h2 class="h6 mb-2"><i class="bi bi-exclamation-triangle me-1"></i>Cảnh báo dữ liệu chấm công cần kiểm tra ({{ count($preview['warnings']) }})</h2>
            <ul class="mb-0 ps-3">
                @foreach($preview['warnings'] as $warn)
                    <li>{{ $warn['message'] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Tổng hợp công kỳ {{ $basePeriod }} ({{ \App\Support\VnDate::show($preview['period_info']['from_date']) }} – {{ \App\Support\VnDate::show($preview['period_info']['to_date']) }})</h2>
            <span class="badge text-bg-light border">{{ $preview['attendance_summary']['rows']->count() }} nhân sự có dữ liệu công</span>
        </div>
        @if(! $preview['attendance_summary']['has_data'])
            <div class="card-body text-center text-muted py-4">Chưa có dữ liệu chấm công trong kỳ {{ $basePeriod }}.</div>
        @else
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Nhân viên</th>
                            <th class="text-end">Số ca</th>
                            <th class="text-end">Phút công chuẩn</th>
                            <th class="text-end">Tăng ca duyệt</th>
                            <th class="text-end">Tăng ca chờ duyệt</th>
                            <th class="text-end pe-3">Thiếu checkout</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($preview['attendance_summary']['rows'] as $row)
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-semibold">{{ $row->full_name }}</div>
                                    <small class="text-muted font-monospace">{{ $row->employee_code }}</small>
                                </td>
                                <td class="text-end">{{ $row->worked_shifts }}</td>
                                <td class="text-end">{{ $row->regular_minutes }}p ({{ $row->regular_hours }}h)</td>
                                <td class="text-end">{{ $row->overtime_confirmed_minutes }}p</td>
                                <td class="text-end">
                                    @if($row->overtime_pending_minutes > 0)
                                        <span class="badge bg-warning-subtle text-warning-emphasis">{{ $row->overtime_pending_minutes }}p</span>
                                    @else
                                        0p
                                    @endif
                                </td>
                                <td class="text-end pe-3">
                                    @if($row->unclosed_count > 0)
                                        <span class="badge bg-danger-subtle text-danger-emphasis">{{ $row->unclosed_count }} ca</span>
                                    @else
                                        0
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card">
        <div class="card-header"><h2 class="h6 mb-0">Khởi tạo bảng lương nháp</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('d07.runs.store') }}" class="row g-3 align-items-end">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="branch_id" value="{{ $branchId }}">
                <div class="col-md-3">
                    <label class="form-label" for="run-period">Mã kỳ lương <span class="text-danger">*</span></label>
                    <input class="form-control" id="run-period" name="period" value="{{ $basePeriod }}" required placeholder="2026-12 hoặc 2026-12#S1">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="run-supplement">Loại bảng lương</label>
                    <select class="form-select" id="run-supplement" name="is_supplement">
                        <option value="0">Bảng lương chính thức trong kỳ</option>
                        <option value="1">Bảng lương bổ sung / điều chỉnh sau chốt</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="run-note">Ghi chú kỳ lương</label>
                    <input class="form-control" id="run-note" name="note" placeholder="VD: Bảng lương tháng 12">
                </div>
                <div class="col-md-2 d-grid">
                    <button class="btn btn-primary" type="submit">Tính & Tạo nháp</button>
                </div>
            </form>
        </div>
    </div>

@elseif($mode === 'history')
    {{-- Tra cứu lịch sử trả lương & số đã trả / còn nợ (D07.17) --}}
    <div class="card mb-4">
        <div class="card-body">
            <form method="get" action="{{ route('d07.history') }}" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small" for="his-period">Kỳ lương</label>
                    <input class="form-control form-control-sm" id="his-period" name="period" value="{{ $filters['period'] ?? '' }}" placeholder="2026-12">
                </div>
                <div class="col-md-3">
                    <label class="form-label small" for="his-user">Nhân viên</label>
                    <select class="form-select form-select-sm" id="his-user" name="user_id">
                        <option value="">Tất cả nhân viên</option>
                        @foreach($staffList as $st)
                            <option value="{{ $st->id }}" @selected((int) ($filters['user_id'] ?? 0) === (int) $st->id)>{{ $st->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="his-method">Phương thức</label>
                    <select class="form-select form-select-sm" id="his-method" name="method">
                        <option value="">Tất cả</option>
                        @foreach($paymentMethods as $mKey => $mLabel)
                            <option value="{{ $mKey }}" @selected(($filters['method'] ?? '') === $mKey)>{{ $mLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="his-status">Tình trạng trả</label>
                    <select class="form-select form-select-sm" id="his-status" name="payment_status">
                        <option value="">Tất cả</option>
                        <option value="unpaid" @selected(($filters['payment_status'] ?? '') === 'unpaid')>Chưa trả</option>
                        <option value="partial" @selected(($filters['payment_status'] ?? '') === 'partial')>Trả một phần</option>
                        <option value="paid" @selected(($filters['payment_status'] ?? '') === 'paid')>Đã trả đủ</option>
                    </select>
                </div>
                @if($isOwner)
                <div class="col-md-2">
                    <label class="form-label small" for="his-branch">Cơ sở</label>
                    <select class="form-select form-select-sm" id="his-branch" name="branch_id">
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

    <div class="stat-strip mb-4">
        <div class="stat">
            <span class="stat-label">Tổng thực lĩnh (đã duyệt/chốt)</span>
            <span class="stat-value">{{ \App\Domains\Shared\MoneyService::formatVnd($history['totals']['total_net']) }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Đã thanh toán</span>
            <span class="stat-value text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($history['totals']['total_paid']) }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Còn nợ nhân viên</span>
            <span class="stat-value text-danger">{{ \App\Domains\Shared\MoneyService::formatVnd($history['totals']['total_remaining']) }}</span>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Công nợ lương theo kỳ</h2></div>
        @if($history['items']->isEmpty())
            <div class="card-body text-center text-muted py-4">Chưa có dữ liệu công nợ lương.</div>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Kỳ</th>
                            <th>Nhân viên</th>
                            <th class="text-end">Thực lĩnh</th>
                            <th class="text-end">Đã trả</th>
                            <th class="text-end">Còn nợ</th>
                            <th>Trạng thái</th>
                            <th class="text-end pe-3">Bảng lương</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($history['items'] as $it)
                            <tr>
                                <td class="ps-3 font-monospace">{{ $it->period }}</td>
                                <td>
                                    <div class="fw-semibold">{{ $it->display_name }}</div>
                                    <small class="text-muted">{{ $it->employee_code }}</small>
                                </td>
                                <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($it->net_amount) }}</td>
                                <td class="text-end text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($it->paid_amount) }}</td>
                                <td class="text-end text-danger fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($it->remaining_amount) }}</td>
                                <td>
                                    <span class="badge {{ $payStatusBadges[$it->payment_status] ?? '' }}">
                                        {{ $payStatusLabels[$it->payment_status] ?? $it->payment_status }}
                                    </span>
                                </td>
                                <td class="text-end pe-3">
                                    <a class="btn btn-sm btn-light" href="{{ route('d07.runs.show', $it->payroll_run_id) }}">Chi tiết</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card">
        <div class="card-header"><h2 class="h6 mb-0">Lịch sử giao dịch chi trả lương</h2></div>
        @if($history['payments']->isEmpty())
            <div class="card-body text-center text-muted py-4">Chưa có dữ liệu giao dịch trả lương.</div>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Thời gian chi</th>
                            <th>Kỳ</th>
                            <th>Nhân viên</th>
                            <th>Phương thức</th>
                            <th class="text-end">Số tiền</th>
                            <th>Ghi chú</th>
                            <th class="pe-3">Người ghi nhận</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($history['payments'] as $pm)
                            <tr>
                                <td class="ps-3 font-monospace">{{ \App\Support\VnDate::show($pm->paid_at) }}</td>
                                <td class="font-monospace">{{ $pm->period }}</td>
                                <td>{{ $pm->display_name }}</td>
                                <td>{{ $paymentMethods[$pm->method] ?? $pm->method }}</td>
                                <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($pm->amount) }}</td>
                                <td>{{ $pm->note }}</td>
                                <td class="pe-3">{{ $pm->creator_name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

@else
    {{-- Bảng lương tự lập (D07.11) --}}
    @foreach($autoProblems as $problem)
        <div class="alert alert-warning mb-3" role="alert"><i class="bi bi-exclamation-triangle me-1"></i>Bảng lương chưa tính lại được. {{ $problem }}</div>
    @endforeach
    @if($auto !== null || $isOwner)
        <div class="card mb-4">
            <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    @if($auto !== null)
                        <div class="fw-semibold"><i class="bi bi-check-circle text-success me-1"></i>Bảng lương tự lập đang bật, từ {{ \App\Domains\Management\Services\D07_Payroll\PayrollRuleService::monthLabel($auto['from']) }}</div>
                        <small class="text-muted">Máy tính từ giờ chấm công và mức lương của từng người. Mỗi lần mở trang này là số mới nhất. Hết tháng, chuông báo nhắc bạn xem lại rồi duyệt.</small>
                    @else
                        <div class="fw-semibold">Bảng lương tự lập đang tắt</div>
                        <small class="text-muted">Bật lên thì từ tháng này máy tự lập bảng lương từ giờ chấm công, bạn chỉ còn xem lại và duyệt.</small>
                    @endif
                </div>
                @if($isOwner)
                    <form method="post" action="{{ route('d07.auto') }}">
                        @csrf
                        <input type="hidden" name="on" value="{{ $auto !== null ? 0 : 1 }}">
                        <button class="btn btn-sm {{ $auto !== null ? 'btn-outline-secondary' : 'btn-primary' }}" type="submit">{{ $auto !== null ? 'Tắt' : 'Bật tự lập' }}</button>
                    </form>
                @endif
            </div>
        </div>
    @endif

    {{-- Danh sách các bảng lương --}}
    <div class="card mb-4">
        <div class="card-body">
            <form method="get" action="{{ route('d07.index') }}" class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label small" for="flt-period">Kỳ lương</label>
                    <input class="form-control form-control-sm" id="flt-period" name="period" value="{{ $filters['period'] ?? '' }}" placeholder="VD: {{ $defaultPeriod }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label small" for="flt-status">Trạng thái</label>
                    <select class="form-select form-select-sm" id="flt-status" name="status">
                        <option value="">Tất cả</option>
                        @foreach($statuses as $sKey => $sLabel)
                            <option value="{{ $sKey }}" @selected(($filters['status'] ?? '') === $sKey)>{{ $sLabel }}</option>
                        @endforeach
                    </select>
                </div>
                @if($isOwner)
                <div class="col-md-3">
                    <label class="form-label small" for="flt-branch">Cơ sở</label>
                    <select class="form-select form-select-sm" id="flt-branch" name="branch_id">
                        <option value="">Tất cả cơ sở</option>
                        @foreach($branches as $br)
                            <option value="{{ $br->id }}" @selected((int) ($filters['branch_id'] ?? 0) === (int) $br->id)>{{ $br->name }}</option>
                        @endforeach
                    </select>
                </div>
                @endif
                <div class="col-md-2 d-grid">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Lọc</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Danh sách bảng lương</h2>
            <span class="badge text-bg-light border">{{ $runs->count() }} kỳ bảng lương</span>
        </div>
        @if($runs->isEmpty())
            <div class="card-body text-center text-muted py-5">{{ $auto !== null ? 'Tháng này chưa ai chấm công. Có người vào ca là máy lập bảng lương.' : 'Chưa có dữ liệu bảng lương.' }}</div>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Kỳ lương</th>
                            <th>Cơ sở</th>
                            <th class="text-end">Nhân sự</th>
                            <th class="text-end">Tổng thu nhập</th>
                            <th class="text-end">Tổng thực lĩnh</th>
                            <th class="text-end">Đã trả / Còn nợ</th>
                            <th>Trạng thái</th>
                            <th class="text-end pe-3">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($runs as $r)
                            <tr>
                                <td class="ps-3">
                                    <span class="fw-semibold font-monospace">{{ $r->period }}</span>
                                    @if($r->is_supplement)
                                        <span class="badge bg-purple-subtle text-body ms-1">Bổ sung</span>
                                    @elseif($r->is_auto)
                                        <span class="badge bg-info-subtle text-info-emphasis ms-1">Tự cập nhật</span>
                                    @endif
                                    @if($r->warning_count > 0)
                                        <div><small class="text-warning">{{ $r->warning_count }} cảnh báo công</small></div>
                                    @endif
                                </td>
                                <td>{{ $r->branch_name ?? 'Cơ sở chính' }}</td>
                                <td class="text-end">{{ $r->item_count }}</td>
                                <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($r->total_gross) }}</td>
                                <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($r->total_net) }}</td>
                                <td class="text-end">
                                    <div class="text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($r->total_paid) }}</div>
                                    <small class="text-muted">Nợ: {{ \App\Domains\Shared\MoneyService::formatVnd($r->remaining_amount) }}</small>
                                </td>
                                <td>
                                    <span class="badge {{ $statusBadges[$r->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                        {{ $statuses[$r->status] ?? $r->status }}
                                    </span>
                                </td>
                                <td class="text-end pe-3">
                                    <a class="btn btn-sm btn-light" href="{{ route('d07.runs.show', $r->id) }}">Chi tiết</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endif
@endsection
