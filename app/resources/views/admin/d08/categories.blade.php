@extends('layouts.metis')
@section('title', 'Danh mục thu chi · '.$shop['shop_name'])
@section('topbar', 'Danh mục thu chi (D08)')

@section('content')
<x-page-header
    title="Danh mục khoản thu & khoản chi (D08.01–D08.02)"
    subtitle="Khai báo danh mục thu/chi và bản chất tài chính để tách biệt chi phí P&L, tài sản kho và góp/rút vốn."
    :back="['url' => route('d08.index'), 'label' => 'Về tổng quan D08']"
>
    @if($canFullManage)
        <form method="post" action="{{ route('d08.categories.seed') }}" class="d-inline">
            @csrf
            <button class="btn btn-outline-primary" type="submit">
                <i class="bi bi-magic me-1"></i> Khởi tạo danh mục chuẩn
            </button>
        </form>
    @endif
</x-page-header>

<div class="alert alert-warning mb-4">
    <i class="bi bi-exclamation-triangle me-2"></i>
    <strong>Nguyên tắc chống cộng trùng (D08.05):</strong> Doanh thu bán hàng được tổng hợp duy nhất từ nguồn POS (<code>payments - refunds</code>). Hệ thống chặn tạo danh mục hoặc phiếu thu tay mang mã/bản chất doanh thu bán hàng (<code>sales</code>, <code>sales_revenue</code>).
</div>

@if($canFullManage)
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Thêm danh mục thu / chi mới</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('d08.categories.store') }}" class="row g-3">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-3">
                <label class="form-label" for="cat-code">Mã danh mục <span class="text-danger">*</span></label>
                <input class="form-control" id="cat-code" name="code" value="{{ old('code') }}" maxlength="40" required placeholder="VD: RENT_Q1">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="cat-name">Tên danh mục <span class="text-danger">*</span></label>
                <input class="form-control" id="cat-name" name="name" value="{{ old('name') }}" maxlength="120" required placeholder="VD: Tiền thuê mặt bằng">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="cat-dir">Loại <span class="text-danger">*</span></label>
                <select class="form-select" id="cat-dir" name="direction" required>
                    <option value="out" @selected(old('direction', 'out') === 'out')>Khoản chi (out)</option>
                    <option value="in" @selected(old('direction') === 'in')>Khoản thu (in)</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="cat-nature">Bản chất tài chính <span class="text-danger">*</span></label>
                <select class="form-select" id="cat-nature" name="nature" required>
                    <optgroup label="Khoản thu (in)">
                        @foreach($inNatures as $k => $label)
                            <option value="{{ $k }}" @selected(old('nature') === $k)>{{ $label }}</option>
                        @endforeach
                    </optgroup>
                    <optgroup label="Khoản chi (out)">
                        @foreach($outNatures as $k => $label)
                            <option value="{{ $k }}" @selected(old('nature', 'other_expense') === $k)>{{ $label }}</option>
                        @endforeach
                    </optgroup>
                </select>
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button class="btn btn-primary w-100" type="submit">Lưu</button>
            </div>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d08.categories.index') }}" class="row g-2 align-items-center">
            <div class="col-md-4">
                <input class="form-control form-control-sm" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Tìm theo mã, tên, bản chất...">
            </div>
            <div class="col-md-3">
                <select class="form-select form-select-sm" name="direction">
                    <option value="">Tất cả loại (Thu & Chi)</option>
                    <option value="in" @selected($filters['direction'] === 'in')>Khoản thu</option>
                    <option value="out" @selected($filters['direction'] === 'out')>Khoản chi</option>
                </select>
            </div>
            <div class="col-md-3">
                <select class="form-select form-select-sm" name="status">
                    <option value="">Mọi trạng thái</option>
                    <option value="active" @selected($filters['status'] === 'active')>Đang sử dụng</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Tạm ngừng</option>
                </select>
            </div>
            <div class="col-md-2 d-grid">
                <button class="btn btn-sm btn-outline-secondary" type="submit">Lọc ({{ $stats['total'] }})</button>
            </div>
        </form>
    </div>

    @if($categories->isEmpty())
        <div class="card-body text-center text-muted py-5">
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">Chưa có danh mục thu chi nào. Hãy thêm danh mục mới hoặc bấm "Khởi tạo danh mục chuẩn".</div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã</th>
                        <th>Tên danh mục</th>
                        <th>Loại</th>
                        <th>Bản chất tài chính</th>
                        <th class="text-center">Số phiếu</th>
                        <th class="text-center">Trạng thái</th>
                        @if($canFullManage)<th class="text-end pe-3">Thao tác</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($categories as $cat)
                    <tr class="{{ $cat->active ? '' : 'table-secondary opacity-75' }}">
                        <td class="ps-3 font-monospace fw-semibold">{{ $cat->code }}</td>
                        <td>{{ $cat->name }}</td>
                        <td>
                            <span class="badge {{ $cat->direction === 'in' ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis' }}">
                                {{ $cat->direction_label }}
                            </span>
                        </td>
                        <td><small>{{ $cat->nature_label }}</small></td>
                        <td class="text-center">{{ $cat->voucher_count }}</td>
                        <td class="text-center">
                            <span class="badge {{ $cat->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                {{ $cat->active ? 'Đang dùng' : 'Tạm ngừng' }}
                            </span>
                        </td>
                        @if($canFullManage)
                        <td class="text-end pe-3 text-nowrap">
                            <form method="post" action="{{ route('d08.categories.toggle', $cat->id) }}" class="d-inline">
                                @csrf
                                <button class="btn btn-sm btn-outline-secondary" type="submit">
                                    {{ $cat->active ? 'Tạm ngừng' : 'Kích hoạt' }}
                                </button>
                            </form>
                        </td>
                        @endif
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
