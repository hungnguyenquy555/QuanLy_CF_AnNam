@extends('layouts.metis')
@section('title', $employee->full_name.' · Hồ sơ nhân viên')
@section('topbar', 'Hồ sơ nhân viên · '.$employee->code)
@section('content')
@php
    $roleLabels = \App\Domains\Shared\RbacService::SYSTEM_ROLES;
    $statusBadges = [
        'active' => 'bg-success-subtle text-success-emphasis',
        'probation' => 'bg-info-subtle text-info-emphasis',
        'suspended' => 'bg-warning-subtle text-warning-emphasis',
        'resigned' => 'bg-secondary-subtle text-secondary-emphasis',
    ];
    $canManageTargetAccount = ($employee->account_role !== 'owner' && ! in_array('owner', $assignedRoles, true)) || $isOwner;
@endphp

<x-page-header
    :title="$employee->full_name"
    :subtitle="'Mã NV: '.$employee->code.' · '.($statuses[$employee->status] ?? $employee->status)"
    :back="['url' => route('d05.index'), 'label' => 'Danh sách nhân viên']"
>
    <span class="badge {{ $statusBadges[$employee->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }} fs-6">
        {{ $statuses[$employee->status] ?? $employee->status }}
    </span>
</x-page-header>

@if($errors->any())
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0 ps-3">
            @foreach($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="row g-4">
    {{-- Cột trái: Ảnh đại diện, cơ sở, tài khoản & thao tác trạng thái --}}
    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Ảnh đại diện riêng tư (D05.04)</h2></div>
            <div class="card-body text-center">
                @if($employee->avatar_path)
                    <img src="{{ route('d05.employees.avatar.show', $employee->id) }}" alt="Ảnh đại diện {{ $employee->full_name }}" class="rounded-circle mb-3 border" style="width:96px;height:96px;object-fit:cover;">
                @else
                    <div class="rounded-circle bg-body-secondary d-inline-flex align-items-center justify-content-center mb-3 border" style="width:96px;height:96px;font-size:2rem;">
                        {{ mb_strtoupper(mb_substr($employee->full_name, 0, 1)) }}
                    </div>
                    <p class="small text-muted mb-2">Chưa có ảnh đại diện</p>
                @endif
                <form method="post" action="{{ route('d05.employees.avatar.upload', $employee->id) }}" enctype="multipart/form-data" class="d-grid gap-2">
                    @csrf
                    <input class="form-control form-control-sm" type="file" name="avatar" accept="image/jpeg,image/png,image/webp" required>
                    <button class="btn btn-sm btn-outline-primary" type="submit">Cập nhật ảnh đại diện</button>
                </form>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Cơ sở làm việc (D05.13)</h2></div>
            <div class="card-body">
                <p class="mb-2 small text-muted">Cơ sở hiện tại: <strong>{{ $employee->branch_name ?? 'Chưa gán cơ sở' }}</strong></p>
                <form method="post" action="{{ route('d05.employees.branch.assign', $employee->id) }}" class="d-grid gap-2">
                    @csrf
                    <select class="form-select form-select-sm" name="branch_id" required>
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" @selected((int) $employee->branch_id === (int) $branch->id)>{{ $branch->name }} ({{ $branch->code }})</option>
                        @endforeach
                    </select>
                    <input class="form-control form-control-sm" name="reason" placeholder="Lý do điều chuyển (tùy chọn)">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Cập nhật cơ sở</button>
                </form>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Tài khoản đăng nhập & Vai trò (D05.11–D05.16)</h2></div>
            <div class="card-body">
                @if(!$employee->user_id)
                    @if($employee->status === 'resigned')
                        <p class="text-muted small mb-0">Nhân viên đã nghỉ việc, không thể tạo tài khoản đăng nhập.</p>
                    @else
                        <p class="text-muted small">Nhân viên chưa có tài khoản đăng nhập.</p>
                        <form method="post" action="{{ route('d05.employees.account.create', $employee->id) }}" class="d-grid gap-2">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <div>
                                <label class="form-label small" for="acc-email">Email đăng nhập</label>
                                <input class="form-control form-control-sm" id="acc-email" name="email" type="email" value="{{ old('email', $employee->email) }}" required>
                            </div>
                            <div>
                                <label class="form-label small" for="acc-password">Mật khẩu ban đầu (≥ 12 ký tự)</label>
                                <input class="form-control form-control-sm" id="acc-password" name="password" type="password" minlength="12" autocomplete="new-password" required>
                            </div>
                            <div>
                                <label class="form-label small" for="acc-role">Vai trò chính</label>
                                <select class="form-select form-select-sm" id="acc-role" name="role">
                                    @foreach($roles as $role)
                                        @continue($role->code === 'owner' && !$isOwner)
                                        <option value="{{ $role->code }}">{{ $role->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <button class="btn btn-sm btn-primary" type="submit">Tạo tài khoản</button>
                        </form>
                    @endif
                @else
                    <div class="mb-3">
                        <div class="small text-muted">Email đăng nhập</div>
                        <div class="fw-semibold">{{ $employee->account_email }}</div>
                        <div class="mt-1">
                            @if($employee->account_active)
                                <span class="badge bg-success-subtle text-success-emphasis">Tài khoản đang hoạt động</span>
                            @else
                                <span class="badge bg-danger-subtle text-danger-emphasis">Tài khoản đang bị khóa</span>
                            @endif
                        </div>
                        <div class="mt-2 small">
                            Vai trò hiện tại:
                            @foreach($assignedRoles as $rCode)
                                <span class="badge bg-primary-subtle text-primary-emphasis">{{ $roleLabels[$rCode] ?? $rCode }}</span>
                            @endforeach
                        </div>
                    </div>

                    @if($canManageTargetAccount)
                        <form method="post" action="{{ route('d05.employees.roles.assign', $employee->id) }}" class="border-top pt-3 mb-3 d-grid gap-2">
                            @csrf
                            <label class="form-label small fw-semibold mb-0" for="assign-primary-role">Gán vai trò (D05.12)</label>
                            <select class="form-select form-select-sm" id="assign-primary-role" name="role">
                                @foreach($roles as $role)
                                    @continue($role->code === 'owner' && !$isOwner)
                                    <option value="{{ $role->code }}" @selected($employee->account_role === $role->code)>{{ $role->name }}</option>
                                @endforeach
                            </select>
                            <div class="small text-muted">Vai trò bổ sung:</div>
                            <div class="d-flex flex-wrap gap-2">
                                @foreach($roles as $role)
                                    @continue($role->code === 'owner' && !$isOwner)
                                    <label class="form-check form-check-inline small mb-0">
                                        <input class="form-check-input" type="checkbox" name="extra_roles[]" value="{{ $role->code }}" @checked(in_array($role->code, $assignedRoles, true) && $role->code !== $employee->account_role)>
                                        <span class="form-check-label">{{ $role->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <input class="form-control form-control-sm" name="reason" placeholder="Lý do phân quyền">
                            <button class="btn btn-sm btn-outline-primary" type="submit">Lưu vai trò</button>
                        </form>

                        @if($employee->account_active)
                            <form method="post" action="{{ route('d05.employees.lock', $employee->id) }}" class="border-top pt-3 mb-3 d-grid gap-2">
                                @csrf
                                <label class="form-label small fw-semibold mb-0">Khóa tài khoản (D05.14)</label>
                                <input class="form-control form-control-sm" name="reason" placeholder="Lý do khóa tài khoản">
                                <button class="btn btn-sm btn-outline-warning" type="submit">Khóa tài khoản & Thu hồi phiên</button>
                            </form>
                        @elseif($employee->status !== 'resigned')
                            <form method="post" action="{{ route('d05.employees.unlock', $employee->id) }}" class="border-top pt-3 mb-3 d-grid gap-2">
                                @csrf
                                <label class="form-label small fw-semibold mb-0">Khôi phục tài khoản (D05.15)</label>
                                <input class="form-control form-control-sm" name="reason" placeholder="Ghi chú kiểm tra trước khi mở khóa">
                                <button class="btn btn-sm btn-outline-success" type="submit">Mở khóa tài khoản</button>
                            </form>
                        @endif
                    @endif
                @endif

                @if($employee->status !== 'resigned' && $canManageTargetAccount)
                    <form method="post" action="{{ route('d05.employees.resign', $employee->id) }}" class="border-top pt-3 d-grid gap-2" onsubmit="return confirm('Ghi nhận nhân viên nghỉ việc? Tài khoản sẽ bị vô hiệu hóa ngay nhưng giữ nguyên lịch sử.');">
                        @csrf
                        <label class="form-label small fw-semibold text-danger mb-0">Ghi nhận nghỉ việc (D05.16)</label>
                        <input class="form-control form-control-sm" type="date" name="resigned_at" value="{{ now()->toDateString() }}" required>
                        <input class="form-control form-control-sm" name="handover_note" placeholder="Ghi chú bàn giao công việc / tài sản">
                        <input class="form-control form-control-sm" name="reason" placeholder="Lý do nghỉ việc">
                        <button class="btn btn-sm btn-outline-danger" type="submit">Xác nhận nghỉ việc</button>
                    </form>
                @elseif($employee->status === 'resigned')
                    <div class="border-top pt-3 small text-muted">
                        Ngày nghỉ việc: <strong>{{ $employee->resigned_at }}</strong>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Cột phải: Chỉnh sửa hồ sơ, hợp đồng, hiệu suất, audit --}}
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Thông tin hồ sơ nhân viên (D05.02–D05.09)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d05.employees.update', $employee->id) }}" class="row g-3">
                    @csrf
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-code">Mã nhân viên</label>
                        <input class="form-control form-control-sm" id="edit-code" name="code" value="{{ old('code', $employee->code) }}" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small" for="edit-name">Họ và tên</label>
                        <input class="form-control form-control-sm" id="edit-name" name="full_name" value="{{ old('full_name', $employee->full_name) }}" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-phone">Số điện thoại</label>
                        <input class="form-control form-control-sm" id="edit-phone" name="phone" value="{{ old('phone', $employee->phone) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-email">Email liên hệ</label>
                        <input class="form-control form-control-sm" id="edit-email" name="email" type="email" value="{{ old('email', $employee->email) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-hire">Ngày vào làm</label>
                        <input class="form-control form-control-sm" id="edit-hire" name="hire_date" type="date" value="{{ old('hire_date', $employee->hire_date) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-dept">Bộ phận</label>
                        <select class="form-select form-select-sm" id="edit-dept" name="department">
                            <option value="">-- Chọn bộ phận --</option>
                            @foreach($departments as $deptKey => $deptLabel)
                                <option value="{{ $deptKey }}" @selected(old('department', $employee->department) === $deptKey)>{{ $deptLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-pos">Vị trí công việc</label>
                        <input class="form-control form-control-sm" id="edit-pos" name="position" value="{{ old('position', $employee->position) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="edit-type">Loại hình</label>
                        <select class="form-select form-select-sm" id="edit-type" name="employment_type">
                            @foreach($employmentTypes as $typeKey => $typeLabel)
                                <option value="{{ $typeKey }}" @selected(old('employment_type', $employee->employment_type) === $typeKey)>{{ $typeLabel }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if($canViewSensitive)
                        <div class="col-md-4">
                            <label class="form-label small" for="edit-hourly">Lương giờ (VND)</label>
                            <input class="form-control form-control-sm" id="edit-hourly" name="hourly_rate" type="number" min="0" value="{{ old('hourly_rate', $employee->hourly_rate) }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small" for="edit-shift">Lương ca (VND)</label>
                            <input class="form-control form-control-sm" id="edit-shift" name="shift_rate" type="number" min="0" value="{{ old('shift_rate', $employee->shift_rate) }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small" for="edit-monthly">Lương tháng (VND)</label>
                            <input class="form-control form-control-sm" id="edit-monthly" name="monthly_salary" type="number" min="0" value="{{ old('monthly_salary', $employee->monthly_salary) }}">
                        </div>
                        <div class="col-12">
                            <label class="form-label small" for="edit-note">Ghi chú hợp đồng</label>
                            <textarea class="form-control form-control-sm" id="edit-note" name="contract_note" rows="2">{{ old('contract_note', $employee->contract_note) }}</textarea>
                        </div>
                    @endif

                    <div class="col-md-8">
                        <label class="form-label small" for="edit-reason">Lý do cập nhật (lưu audit log)</label>
                        <input class="form-control form-control-sm" id="edit-reason" name="reason" placeholder="VD: Điều chỉnh ngày vào làm / vị trí">
                    </div>
                    <div class="col-md-4 d-grid align-items-end">
                        <button class="btn btn-sm btn-primary mt-md-4" type="submit">Lưu thay đổi</button>
                    </div>
                </form>
            </div>
        </div>

        @if($canViewSensitive)
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Hồ sơ & Hợp đồng lao động (D05.10)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d05.employees.contracts.store', $employee->id) }}" enctype="multipart/form-data" class="row g-2 align-items-end mb-3">
                    @csrf
                    <div class="col-md-3">
                        <label class="form-label small">Loại tài liệu</label>
                        <select class="form-select form-select-sm" name="kind" required>
                            @foreach($contractDocKinds as $k => $lbl)
                                <option value="{{ $k }}">{{ $lbl }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small">Tiêu đề</label>
                        <input class="form-control form-control-sm" name="title" placeholder="VD: HĐLĐ 2026" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">Hiệu lực từ</label>
                        <input class="form-control form-control-sm" type="date" name="effective_from">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Tệp (PDF/Ảnh)</label>
                        <input class="form-control form-control-sm" type="file" name="file" accept=".pdf,image/*" required>
                    </div>
                    <div class="col-md-9">
                        <input class="form-control form-control-sm" name="review_note" placeholder="Ghi chú hạn chế truy cập / điều khoản chính">
                    </div>
                    <div class="col-md-3 d-grid">
                        <button class="btn btn-sm btn-outline-primary" type="submit">Tải lên hồ sơ</button>
                    </div>
                </form>

                @if($contracts->isEmpty())
                    <p class="text-muted small mb-0">Chưa có dữ liệu hợp đồng hoặc hồ sơ đính kèm.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Tài liệu</th><th>Loại</th><th>Hiệu lực</th><th class="text-end">Tải xuống</th></tr></thead>
                            <tbody>
                                @foreach($contracts as $doc)
                                    <tr>
                                        <td>
                                            <div class="fw-semibold">{{ $doc->title }}</div>
                                            @if($doc->review_note)<small class="text-muted">{{ $doc->review_note }}</small>@endif
                                        </td>
                                        <td><span class="badge text-bg-light border">{{ $contractDocKinds[$doc->kind] ?? $doc->kind }}</span></td>
                                        <td class="small text-muted">{{ $doc->meta['effective_from'] ?? '—' }} → {{ $doc->meta['effective_to'] ?? '—' }}</td>
                                        <td class="text-end">
                                            <a class="btn btn-sm btn-light" href="{{ route('d05.employees.contracts.download', [$employee->id, $doc->id]) }}">
                                                <i class="bi bi-file-earmark-arrow-down"></i>
                                            </a>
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

        <div class="row g-4 mb-4">
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header"><h2 class="h6 mb-0">Hiệu suất bán hàng (D05.18)</h2></div>
                    <div class="card-body">
                        @if(!$salesStats['has_data'])
                            <p class="text-muted small mb-0">Chưa có dữ liệu bán hàng phát sinh cho nhân viên này.</p>
                        @else
                            <dl class="row mb-0 small">
                                <dt class="col-6 text-muted">Số đơn thực hiện</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $salesStats['orders_count'] }}</dd>
                                <dt class="col-6 text-muted">Số món đã phục vụ</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $salesStats['items_count'] }}</dd>
                                <dt class="col-6 text-muted">Doanh thu ghi nhận</dt>
                                <dd class="col-6 text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $salesStats['revenue_vnd']) }}</dd>
                                <dt class="col-6 text-muted">Lượt thu tiền</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $salesStats['payments_count'] }} ({{ \App\Domains\Shared\MoneyService::formatVnd((int) $salesStats['collected_vnd']) }})</dd>
                            </dl>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header"><h2 class="h6 mb-0">Hiệu suất pha chế (D05.19)</h2></div>
                    <div class="card-body">
                        @if(!$baristaStats['has_data'])
                            <p class="text-muted small mb-0">Chưa có dữ liệu pha chế KDS cho nhân viên này.</p>
                        @else
                            <dl class="row mb-0 small">
                                <dt class="col-6 text-muted">Tổng món nhận pha</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $baristaStats['items_prepared'] }}</dd>
                                <dt class="col-6 text-muted">Số món hoàn thành</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $baristaStats['items_completed'] }}</dd>
                                <dt class="col-6 text-muted">Thời gian TB / món</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $baristaStats['avg_duration_seconds'] !== null ? $baristaStats['avg_duration_seconds'].' giây' : 'Chưa có dữ liệu' }}</dd>
                                <dt class="col-6 text-muted">Pha lại / Lỗi hủy sau pha</dt>
                                <dd class="col-6 text-end fw-semibold">{{ $baristaStats['remake_count'] }} / {{ $baristaStats['cancelled_after_prep_count'] }}</dd>
                            </dl>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Nhật ký hoạt động nhân viên (D05.17)</h2>
                <form method="get" action="{{ route('d05.employees.show', $employee->id) }}" class="d-flex flex-wrap gap-2">
                    <input class="form-control form-control-sm" style="width:auto" name="audit_action" value="{{ request('audit_action') }}" placeholder="Lọc theo hành động">
                    <input class="form-control form-control-sm" style="width:auto" type="date" name="audit_from" value="{{ request('audit_from') }}" title="Từ ngày">
                    <input class="form-control form-control-sm" style="width:auto" type="date" name="audit_to" value="{{ request('audit_to') }}" title="Đến ngày">
                    <button class="btn btn-sm btn-outline-secondary" type="submit">Lọc</button>
                </form>
            </div>
            @if($auditLogs->isEmpty())
                <div class="card-body text-muted small">Chưa có dữ liệu nhật ký hoạt động.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th class="ps-3">Thời gian</th><th>Hành động</th><th>Người thực hiện</th><th>Lý do / Chi tiết</th></tr></thead>
                        <tbody>
                            @foreach($auditLogs as $log)
                                <tr>
                                    <td class="ps-3 small text-muted text-nowrap">{{ \Carbon\Carbon::parse($log->created_at)->format('d/m/Y H:i') }}</td>
                                    <td><span class="font-monospace small">{{ $log->action }}</span></td>
                                    <td class="small">{{ $log->actor_name ?? 'Hệ thống' }}</td>
                                    <td class="small text-muted">{{ $log->reason ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if($auditLogs->hasPages())
                    <div class="card-footer">{{ $auditLogs->links() }}</div>
                @endif
            @endif
        </div>
    </div>
</div>
@endsection
