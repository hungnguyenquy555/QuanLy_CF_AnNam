@extends('layouts.metis')
@section('title', 'Quản lý voucher · '.$shop['shop_name'])
@section('topbar', 'Quản lý voucher')

@section('content')
<x-page-header
    title="Quản lý voucher"
    subtitle="Mã giảm giá duy nhất, phát hành hàng loạt hoặc tự động, kiểm soát giữ chỗ khi thanh toán và thu hồi lượt chưa dùng."
>
    @if($canManage)
        <a class="btn btn-primary" href="{{ route('e04.create') }}"><i class="bi bi-plus-lg me-1"></i>Tạo / Phát hành voucher</a>
    @endif
</x-page-header>

<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('e04.index') ? 'active' : '' }}" href="{{ route('e04.index') }}">Danh sách voucher</a></li>
    @if($canManage)
        <li class="nav-item"><a class="nav-link {{ request()->routeIs('e04.create') ? 'active' : '' }}" href="{{ route('e04.create') }}">Tạo &amp; Phát hành tự động</a></li>
    @endif
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('e04.stats') ? 'active' : '' }}" href="{{ route('e04.stats') }}">Thống kê &amp; Lịch sử</a></li>
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('e04.unused') ? 'active' : '' }}" href="{{ route('e04.unused') }}">
            Chưa dùng / Sắp hết hạn
            @if($unusedCount > 0)<span class="badge bg-warning text-dark ms-1">{{ $unusedCount }}</span>@endif
        </a>
    </li>
</ul>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('e04.index') }}" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small mb-1" for="f-q">Tìm mã hoặc tên</label>
                <input class="form-control form-control-sm" id="f-q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Mã voucher, tên chương trình...">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="f-type">Loại giảm</label>
                <select class="form-select form-select-sm" id="f-type" name="type">
                    <option value="">Tất cả</option>
                    <option value="percent" @selected(($filters['type'] ?? '') === 'percent')>Phần trăm (%)</option>
                    <option value="fixed" @selected(($filters['type'] ?? '') === 'fixed')>Số tiền (VND)</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="f-status">Trạng thái</label>
                <select class="form-select form-select-sm" id="f-status" name="status">
                    <option value="">Tất cả</option>
                    <option value="active" @selected(($filters['status'] ?? '') === 'active')>Đang hiệu lực</option>
                    <option value="scheduled" @selected(($filters['status'] ?? '') === 'scheduled')>Chưa bắt đầu</option>
                    <option value="exhausted" @selected(($filters['status'] ?? '') === 'exhausted')>Hết lượt</option>
                    <option value="expired" @selected(($filters['status'] ?? '') === 'expired')>Hết hạn</option>
                    <option value="revoked" @selected(($filters['status'] ?? '') === 'revoked')>Đã thu hồi</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="f-assigned">Phạm vi</label>
                <select class="form-select form-select-sm" id="f-assigned" name="assigned">
                    <option value="">Tất cả</option>
                    <option value="public" @selected(($filters['assigned'] ?? '') === 'public')>Dùng chung</option>
                    <option value="customer" @selected(($filters['assigned'] ?? '') === 'customer')>Riêng khách hàng</option>
                    <option value="segment" @selected(($filters['assigned'] ?? '') === 'segment')>Theo nhóm khách</option>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-sm btn-outline-primary" type="submit">Lọc</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('e04.index') }}">Xóa lọc</a>
            </div>
        </form>
    </div>

    @if($vouchers->isEmpty())
        <div class="card-body text-center text-muted py-5">
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">Không có voucher nào phù hợp điều kiện tìm kiếm.</div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã</th>
                        <th>Chương trình</th>
                        <th>Giá trị giảm</th>
                        <th class="text-end">Đơn tối thiểu</th>
                        <th>Phạm vi</th>
                        <th class="text-end">Đã dùng / Giữ / Tổng</th>
                        <th>Hiệu lực</th>
                        <th>Trạng thái</th>
                        <th class="pe-3 text-end">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($vouchers as $voucher)
                    <tr>
                        <td class="ps-3">
                            <a class="fw-semibold text-decoration-none" href="{{ route('e04.show', $voucher->id) }}"><code>{{ $voucher->code }}</code></a>
                        </td>
                        <td>
                            <div>{{ $voucher->name }}</div>
                            @if($voucher->restore_on_cancel)
                                <span class="badge bg-info-subtle text-info-emphasis">Khôi phục khi hủy/hoàn</span>
                            @endif
                        </td>
                        <td>
                            @if($voucher->type === 'percent')
                                {{ $voucher->value }}%
                                @if($voucher->max_discount)
                                    <div class="small text-muted">Tối đa {{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->max_discount) }}</div>
                                @endif
                            @else
                                {{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->value) }}
                            @endif
                        </td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->min_order) }}</td>
                        <td class="small">
                            @if($voucher->assigned_customer_name)
                                Khách: {{ $voucher->assigned_customer_name }}
                            @elseif($voucher->assigned_segment_name)
                                Nhóm: {{ $voucher->assigned_segment_name }}
                            @else
                                <span class="text-muted">Công khai</span>
                            @endif
                        </td>
                        <td class="text-end small">
                            {{ $voucher->redeemed_count }} / {{ $voucher->held_count }} / {{ $voucher->usage_limit ?? '∞' }}
                            <div class="text-muted">{{ $voucher->usage_rate_label }}</div>
                        </td>
                        <td class="small">
                            <div>{{ \App\Support\VnDate::show($voucher->starts_at ?? null, 'Ngay lập tức') }}</div>
                            <div class="text-muted">→ {{ \App\Support\VnDate::show($voucher->expires_at ?? null, 'Không giới hạn') }}</div>
                        </td>
                        <td><span class="badge {{ $voucher->status_badge }}">{{ $voucher->status_label }}</span></td>
                        <td class="pe-3 text-end">
                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('e04.show', $voucher->id) }}">Chi tiết</a>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
