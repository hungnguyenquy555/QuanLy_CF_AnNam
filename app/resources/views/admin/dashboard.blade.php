@extends('layouts.metis')
@section('title', 'Tổng quan · '.$shop['shop_name'])
@section('topbar', 'Tổng quan')
@section('content')
@php $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫'; @endphp
<x-page-header title="Tổng quan quán" subtitle="Số liệu hôm nay {{ now()->format('d/m/Y') }}, không tính đơn từ bàn mẫu.">
    <a class="btn btn-outline-secondary" href="{{ route('admin.reports') }}"><i class="bi bi-bar-chart-line me-1"></i> Báo cáo</a>
    <a class="btn btn-primary" href="{{ route('staff.dashboard') }}"><i class="bi bi-cup-hot me-1"></i> Màn hình vận hành</a>
</x-page-header>

<div class="stat-strip">
    <div class="stat"><span class="stat-label">Đơn hoàn tất</span><span class="stat-value">{{ $todayOrders }}</span><span class="stat-note">hôm nay</span></div>
    <div class="stat"><span class="stat-label">Tiền mặt đã thu</span><span class="stat-value">{{ $money($todayCash) }}</span></div>
    <div class="stat"><span class="stat-label">Chuyển khoản</span><span class="stat-value">{{ $money($todayTransfer) }}</span></div>
    <div class="stat"><span class="stat-label">Tổng thu</span><span class="stat-value">{{ $money($todayCash + $todayTransfer) }}</span></div>
</div>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Bàn đang phục vụ <span class="text-muted fw-normal">· {{ $servingTables->count() }}</span></h2>
                <a class="small" href="{{ route('staff.floor') }}">Sơ đồ bàn</a>
            </div>
            @if($servingTables->isEmpty())
                <div class="card-body"><div class="empty-state compact"><i class="bi bi-grid-3x3-gap"></i><span>Chưa có bàn nào có khách.</span></div></div>
            @else
                <div class="list-group list-group-flush">
                    @foreach($servingTables as $table)
                        <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" href="{{ route('staff.table', $table->id) }}">
                            <span><strong>{{ $table->name }}</strong>@if($table->area)<span class="text-muted small ms-2">{{ $table->area }}</span>@endif</span>
                            <i class="bi bi-chevron-right text-muted small"></i>
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Nguyên liệu sắp hết @if($lowStockIngredients->isNotEmpty())<span class="badge bg-danger-subtle text-danger-emphasis ms-1">{{ $lowStockIngredients->count() }}</span>@endif</h2>
                <a class="small" href="{{ route('admin.inventory') }}">Quản lý kho</a>
            </div>
            @if($lowStockIngredients->isEmpty())
                <div class="card-body"><div class="empty-state compact"><i class="bi bi-check2-circle"></i><span>Không có nguyên liệu nào dưới mức cảnh báo.</span></div></div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($lowStockIngredients as $ingredient)
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <span>{{ $ingredient->name }}</span>
                            <span class="small text-danger fw-semibold text-nowrap">còn {{ \App\Support\Stock::format($ingredient->stock_milli - $ingredient->reserved_milli) }} {{ $ingredient->unit }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Tình trạng quán</h2></div>
            <div class="list-group list-group-flush">
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.products') }}">
                    <span class="overview-icon"><i class="bi bi-journal-text"></i></span>
                    <span><strong>Thực đơn</strong><small>{{ $productStats['total'] }} món · {{ $productStats['available'] }} đang bán · {{ $productStats['soldOut'] }} tạm hết</small></span>
                </a>
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.tables') }}">
                    <span class="overview-icon"><i class="bi bi-qr-code"></i></span>
                    <span><strong>Bàn & mã QR</strong><small>{{ $tableStats['total'] }} bàn · {{ $tableStats['active'] }} đang dùng · {{ $tableStats['serving'] }} có khách</small></span>
                </a>
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.inventory') }}">
                    <span class="overview-icon"><i class="bi bi-box-seam"></i></span>
                    <span><strong>Kho & công thức</strong><small>{{ $lowStockIngredients->count() }} nguyên liệu sắp hết</small></span>
                </a>
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.users') }}">
                    <span class="overview-icon"><i class="bi bi-people"></i></span>
                    <span><strong>Nhân viên</strong><small>{{ $userStats['total'] }} tài khoản · {{ $userStats['cashier'] }} thu ngân · {{ $userStats['barista'] }} pha chế</small></span>
                </a>
            </div>
        </div>
    </div>
</div>
@endsection
