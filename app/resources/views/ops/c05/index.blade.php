@extends('layouts.metis')
@section('title', 'Quản lý nhà cung cấp · '.$shop['shop_name'])
@section('topbar', 'Quản lý nhà cung cấp')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">Quản lý nhà cung cấp</h1>
        <p class="text-muted small mb-0">Hồ sơ nhà cung cấp, danh mục nguyên liệu, bảng giá, chứng từ, đánh giá chất lượng và công nợ theo phân quyền.</p>
    </div>
</div>

@include('ops.c05._nav')

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Tổng nhà cung cấp</div>
            <div class="fs-4 fw-bold">{{ $stats['total'] }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Đang hợp tác / Ngừng</div>
            <div class="fs-4 fw-bold">{{ $stats['active'] }} <span class="text-muted fs-6">/ {{ $stats['inactive'] }}</span></div>
        </div></div>
    </div>
    @if($access['finance'])
        <div class="col-sm-6 col-lg-3">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small">Tổng công nợ phải trả</div>
                <div class="fs-4 fw-bold text-danger">{{ \App\Domains\Shared\MoneyService::formatVnd((int) ($stats['total_payable'] ?? 0)) }}</div>
            </div></div>
        </div>
        <div class="col-sm-6 col-lg-3">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small">Quá hạn / Sắp đến hạn</div>
                <div class="fs-4 fw-bold">
                    <span class="text-danger">{{ (int) ($stats['overdue_count'] ?? 0) }}</span>
                    <span class="text-muted fs-6">/ {{ (int) ($stats['due_soon_count'] ?? 0) }}</span>
                </div>
            </div></div>
        </div>
    @endif
</div>

@if($access['manage'])
<details class="card mb-4">
    <summary class="card-header fw-semibold">Thêm nhà cung cấp mới</summary>
    <div class="card-body">
        <form method="post" action="{{ route('c05.store') }}" class="row g-3">
            @csrf
            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <input type="hidden" name="active" value="1">
            <div class="col-md-3">
                <label class="form-label w-100">Mã nhà cung cấp <span class="text-danger">*</span>
                    <input class="form-control" name="code" maxlength="30" required placeholder="VD: NCC-CAFE01">
                </label>
            </div>
            <div class="col-md-5">
                <label class="form-label w-100">Tên nhà cung cấp <span class="text-danger">*</span>
                    <input class="form-control" name="name" maxlength="120" required>
                </label>
            </div>
            <div class="col-md-4">
                <label class="form-label w-100">Mã số thuế
                    <input class="form-control" name="tax_code" maxlength="30">
                </label>
            </div>
            <div class="col-md-4">
                <label class="form-label w-100">Điện thoại
                    <input class="form-control" name="phone" maxlength="25">
                </label>
            </div>
            <div class="col-md-4">
                <label class="form-label w-100">Email
                    <input class="form-control" type="email" name="email" maxlength="160">
                </label>
            </div>
            <div class="col-md-4">
                <label class="form-label w-100">Địa chỉ
                    <input class="form-control" name="address" maxlength="255">
                </label>
            </div>
            <div class="col-12">
                <label class="form-label w-100">Ghi chú
                    <textarea class="form-control" name="note" rows="2" maxlength="2000"></textarea>
                </label>
            </div>
            <div class="col-12">
                <button class="btn btn-primary" type="submit">Lưu nhà cung cấp</button>
            </div>
        </form>
    </div>
</details>
@endif

<form method="get" action="{{ route('c05.index') }}" class="card mb-4">
    <div class="card-body row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label w-100 small mb-0">Tìm kiếm
                <input class="form-control form-control-sm" name="q" value="{{ $filters['q'] }}" placeholder="Mã, tên, điện thoại, MST...">
            </label>
        </div>
        <div class="col-md-3">
            <label class="form-label w-100 small mb-0">Trạng thái
                <select class="form-select form-select-sm" name="status">
                    <option value="all" @selected($filters['status'] === 'all')>Tất cả</option>
                    <option value="active" @selected($filters['status'] === 'active')>Đang hợp tác</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Ngừng hợp tác</option>
                </select>
            </label>
        </div>
        <div class="col-md-3">
            <label class="form-label w-100 small mb-0">Nguyên liệu cung cấp
                <select class="form-select form-select-sm" name="ingredient_id">
                    <option value="">Tất cả nguyên liệu</option>
                    @foreach($ingredients as $ing)
                        <option value="{{ $ing->id }}" @selected((int) $filters['ingredient_id'] === (int) $ing->id)>{{ $ing->name }} ({{ $ing->unit }})</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="col-md-2">
            <button class="btn btn-sm btn-outline-primary w-100" type="submit">Lọc</button>
        </div>
    </div>
</form>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách nhà cung cấp</h2>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Mã / Tên NCC</th>
                    <th>Liên hệ</th>
                    <th>Nguyên liệu</th>
                    <th>Đánh giá</th>
                    @if($access['finance'])
                        <th class="text-end">Công nợ</th>
                        <th>Hạn gần nhất</th>
                    @endif
                    <th>Trạng thái</th>
                    <th class="text-end">Thao tác</th>
                </tr>
            </thead>
            <tbody>
                @forelse($suppliers as $s)
                    <tr>
                        <td>
                            <a href="{{ route('c05.show', $s['id']) }}" class="fw-semibold text-decoration-none">{{ $s['code'] }} · {{ $s['name'] }}</a>
                            @if($s['tax_code'])<div class="small text-muted">MST: {{ $s['tax_code'] }}</div>@endif
                        </td>
                        <td>
                            <div>{{ $s['phone'] ?: 'Chưa cập nhật' }}</div>
                            @if($s['email'])<div class="small text-muted">{{ $s['email'] }}</div>@endif
                        </td>
                        <td>{{ $s['ingredients_count'] }} mặt hàng</td>
                        <td>
                            @if($s['evaluation_summary']['count'] > 0)
                                <span class="fw-semibold">{{ $s['evaluation_summary']['avg_score'] }}/5</span>
                                <span class="small text-muted">({{ $s['evaluation_summary']['count'] }} lượt)</span>
                            @else
                                <span class="text-muted small">Chưa có dữ liệu</span>
                            @endif
                        </td>
                        @if($access['finance'])
                            <td class="text-end fw-semibold {{ ($s['balance'] ?? 0) > 0 ? 'text-danger' : '' }}">
                                {{ $s['balance_formatted'] ?? '0 ₫' }}
                            </td>
                            <td>
                                @if($s['alert_status'] === 'overdue')
                                    <span class="badge bg-danger">Quá hạn ({{ \App\Support\VnDate::show($s['nearest_due_on']) }})</span>
                                @elseif($s['alert_status'] === 'due_soon')
                                    <span class="badge bg-warning text-dark">Sắp đến hạn ({{ \App\Support\VnDate::show($s['nearest_due_on']) }})</span>
                                @elseif($s['nearest_due_on'])
                                    <span class="small text-muted">{{ \App\Support\VnDate::show($s['nearest_due_on']) }}</span>
                                @else
                                    <span class="text-muted small">Không có</span>
                                @endif
                            </td>
                        @endif
                        <td>
                            <span class="badge {{ $s['active'] ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                {{ $s['active'] ? 'Đang hợp tác' : 'Ngừng hợp tác' }}
                            </span>
                        </td>
                        <td class="text-end">
                            <a href="{{ route('c05.show', $s['id']) }}" class="btn btn-sm btn-outline-primary">Chi tiết</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $access['finance'] ? 8 : 6 }}" class="text-center text-muted py-4">Chưa có dữ liệu</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
