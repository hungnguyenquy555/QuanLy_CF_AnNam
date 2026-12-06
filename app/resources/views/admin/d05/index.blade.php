@extends('layouts.metis')
@section('title', 'Quản lý nhân viên · '.$shop['shop_name'])
@section('topbar', 'Quản lý nhân viên (D05)')
@section('content')
@php
    $addFormFailed = $errors->any() && old('_form') === 'create_employee';
    $statusBadges = [
        'active' => 'bg-success-subtle text-success-emphasis',
        'probation' => 'bg-info-subtle text-info-emphasis',
        'suspended' => 'bg-warning-subtle text-warning-emphasis',
        'resigned' => 'bg-secondary-subtle text-secondary-emphasis',
    ];
    $roleLabels = \App\Domains\Shared\RbacService::SYSTEM_ROLES;
@endphp

<x-page-header title="Quản lý nhân viên" subtitle="Tách biệt hồ sơ nhân sự và tài khoản đăng nhập. Khóa hoặc ghi nhận nghỉ việc sẽ thu hồi phiên ngay lập tức.">
    <a class="btn btn-outline-secondary" href="{{ route('d05.export', array_filter($filters)) }}">
        <i class="bi bi-download me-1"></i>Xuất danh sách (CSV)
    </a>
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#create-employee-card" aria-expanded="{{ $addFormFailed ? 'true' : 'false' }}" aria-controls="create-employee-card">
        <i class="bi bi-person-plus me-1"></i>Thêm nhân viên
    </button>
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

<div class="collapse {{ $addFormFailed ? 'show' : '' }}" id="create-employee-card">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Thêm hồ sơ nhân viên mới (D05.01)</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('d05.employees.store') }}" class="row g-3">
                @csrf
                <input type="hidden" name="_form" value="create_employee">
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">

                <div class="col-md-3">
                    <label class="form-label" for="emp-code">Mã nhân viên</label>
                    <input class="form-control" id="emp-code" name="code" value="{{ old('code') }}" placeholder="Để trống để tự sinh">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="emp-name">Họ và tên <span class="text-danger">*</span></label>
                    <input class="form-control" id="emp-name" name="full_name" value="{{ old('full_name') }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="emp-phone">Số điện thoại</label>
                    <input class="form-control" id="emp-phone" name="phone" value="{{ old('phone') }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="emp-email">Email liên hệ</label>
                    <input class="form-control" id="emp-email" name="email" type="email" value="{{ old('email') }}">
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="emp-branch">Cơ sở làm việc</label>
                    <select class="form-select" id="emp-branch" name="branch_id">
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" @selected((int) old('branch_id', $defaultBranchId) === (int) $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="emp-department">Bộ phận</label>
                    <select class="form-select" id="emp-department" name="department">
                        <option value="">-- Chọn bộ phận --</option>
                        @foreach($departments as $deptKey => $deptLabel)
                            <option value="{{ $deptKey }}" @selected(old('department') === $deptKey)>{{ $deptLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="emp-position">Vị trí công việc</label>
                    <input class="form-control" id="emp-position" name="position" value="{{ old('position') }}" placeholder="VD: Pha chế chính">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="emp-type">Loại hình</label>
                    <select class="form-select" id="emp-type" name="employment_type">
                        @foreach($employmentTypes as $typeKey => $typeLabel)
                            <option value="{{ $typeKey }}" @selected(old('employment_type', 'full_time') === $typeKey)>{{ $typeLabel }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label" for="emp-hire-date">Ngày vào làm</label>
                    <input class="form-control" id="emp-hire-date" name="hire_date" type="date" value="{{ old('hire_date', now()->toDateString()) }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="emp-status">Trạng thái</label>
                    <select class="form-select" id="emp-status" name="status">
                        <option value="active" @selected(old('status', 'active') === 'active')>Đang làm việc</option>
                        <option value="probation" @selected(old('status') === 'probation')>Thử việc</option>
                    </select>
                </div>
                @if($canManageSensitive ?? false)
                    <div class="col-md-2">
                        <label class="form-label" for="emp-hourly">Lương giờ (VND)</label>
                        <input class="form-control" id="emp-hourly" name="hourly_rate" type="number" min="0" step="1000" value="{{ old('hourly_rate', 0) }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="emp-shift">Lương ca (VND)</label>
                        <input class="form-control" id="emp-shift" name="shift_rate" type="number" min="0" step="1000" value="{{ old('shift_rate', 0) }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="emp-monthly">Lương tháng (VND)</label>
                        <input class="form-control" id="emp-monthly" name="monthly_salary" type="number" min="0" step="10000" value="{{ old('monthly_salary', 0) }}">
                    </div>
                @endif
                <div class="col-md-2 d-grid align-items-end">
                    <button class="btn btn-primary mt-md-4" type="submit">Lưu hồ sơ</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="stat-strip mb-4">
    <div class="stat">
        <span class="stat-label">Tổng nhân sự</span>
        <span class="stat-value">{{ $summary['total'] }}</span>
        <span class="stat-note">{{ $summary['with_account'] }} có tài khoản đăng nhập</span>
    </div>
    <div class="stat">
        <span class="stat-label">Đang làm việc</span>
        <span class="stat-value">{{ $summary['active'] }}</span>
        <span class="stat-note">{{ $summary['probation'] }} đang thử việc</span>
    </div>
    <div class="stat">
        <span class="stat-label">Tạm khóa</span>
        <span class="stat-value">{{ $summary['suspended'] }}</span>
        <span class="stat-note">Đã thu hồi phiên</span>
    </div>
    <div class="stat">
        <span class="stat-label">Đã nghỉ việc</span>
        <span class="stat-value">{{ $summary['resigned'] }}</span>
        <span class="stat-note">Lưu giữ lịch sử nghiệp vụ</span>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d05.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="filter-q">Tìm kiếm</label>
                <input class="form-control form-control-sm" id="filter-q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Mã NV, họ tên, vị trí...">
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="filter-dept">Bộ phận</label>
                <select class="form-select form-select-sm" id="filter-dept" name="department">
                    <option value="">Tất cả</option>
                    @foreach($departments as $deptKey => $deptLabel)
                        <option value="{{ $deptKey }}" @selected(($filters['department'] ?? '') === $deptKey)>{{ $deptLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="filter-type">Loại hình</label>
                <select class="form-select form-select-sm" id="filter-type" name="employment_type">
                    <option value="">Tất cả</option>
                    @foreach($employmentTypes as $typeKey => $typeLabel)
                        <option value="{{ $typeKey }}" @selected(($filters['employment_type'] ?? '') === $typeKey)>{{ $typeLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="filter-status">Trạng thái</label>
                <select class="form-select form-select-sm" id="filter-status" name="status">
                    <option value="">Tất cả</option>
                    @foreach($statuses as $stKey => $stLabel)
                        <option value="{{ $stKey }}" @selected(($filters['status'] ?? '') === $stKey)>{{ $stLabel }}</option>
                    @endforeach
                </select>
            </div>
            @if($isOwner)
            <div class="col-md-2">
                <label class="form-label small" for="filter-branch">Cơ sở</label>
                <select class="form-select form-select-sm" id="filter-branch" name="branch_id">
                    <option value="">Tất cả</option>
                    @foreach($branches as $branch)
                        <option value="{{ $branch->id }}" @selected((int) ($filters['branch_id'] ?? 0) === (int) $branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="col-md-1 d-grid">
                <button class="btn btn-sm btn-outline-primary" type="submit">Lọc</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách nhân viên</h2>
        <span class="badge text-bg-light border">{{ $employees->total() }} hồ sơ</span>
    </div>
    @if($employees->isEmpty())
        <div class="card-body text-center text-muted py-5">
            Chưa có dữ liệu nhân viên phù hợp.
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Nhân viên</th>
                        <th>Bộ phận & Vị trí</th>
                        <th>Cơ sở</th>
                        <th>Tài khoản & Vai trò</th>
                        <th>Trạng thái</th>
                        <th class="text-end pe-3">Chi tiết</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($employees as $emp)
                        <tr>
                            <td class="ps-3">
                                <div class="fw-semibold">{{ $emp->full_name }}</div>
                                <small class="text-muted font-monospace">{{ $emp->code }}</small>
                            </td>
                            <td>
                                <div>{{ $departments[$emp->department ?? ''] ?? ($emp->department ?: 'Chưa phân bộ phận') }}</div>
                                <small class="text-muted">{{ $emp->position ?: 'Chưa gán vị trí' }} · {{ $employmentTypes[$emp->employment_type ?? ''] ?? $emp->employment_type }}</small>
                            </td>
                            <td>{{ $emp->branch_name ?? 'Chưa gán cơ sở' }}</td>
                            <td>
                                @if($emp->user_id)
                                    <div>
                                        <span class="badge bg-primary-subtle text-primary-emphasis">{{ $roleLabels[$emp->account_role ?? ''] ?? $emp->account_role }}</span>
                                        @if(!$emp->account_active)
                                            <span class="badge bg-danger-subtle text-danger-emphasis">Tài khoản khóa</span>
                                        @endif
                                    </div>
                                    <small class="text-muted">{{ $emp->account_email }}</small>
                                @else
                                    <span class="text-muted small">Chưa cấp tài khoản</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $statusBadges[$emp->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">
                                    {{ $statuses[$emp->status] ?? $emp->status }}
                                </span>
                            </td>
                            <td class="text-end pe-3">
                                <a class="btn btn-sm btn-light" href="{{ route('d05.employees.show', $emp->id) }}">
                                    <i class="bi bi-person-vcard me-1"></i>Hồ sơ
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($employees->hasPages())
            <div class="card-footer">{{ $employees->links() }}</div>
        @endif
    @endif
</div>
@endsection
