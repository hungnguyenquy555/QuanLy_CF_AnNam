@extends('layouts.metis')
@section('title', 'Tổng quan · '.$shop['shop_name'])
@section('topbar', 'Tổng quan')
@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Tổng quan quán</h1>
        <p class="text-muted mb-0">Số liệu hôm nay {{ now()->format('d/m/Y') }} · không tính đơn từ bàn mẫu.</p>
    </div>
    <a class="btn btn-primary" href="{{ route('staff.dashboard') }}"><i class="bi bi-cup-hot me-1"></i> Mở màn hình vận hành</a>
</div>

<div class="row g-3 g-lg-4 mb-4">
    <div class="col-sm-6 col-xl-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-bag-check"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">Đơn hoàn tất hôm nay</p><div class="h3 mb-0">{{ $todayOrders }}</div></div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon bg-success bg-opacity-10 text-success"><i class="bi bi-cash-coin"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">Tiền mặt đã thu</p><div class="h3 mb-0">{{ number_format($todayCash,0,',','.') }} ₫</div></div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon bg-info bg-opacity-10 text-info"><i class="bi bi-bank"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">Chuyển khoản đã ghi nhận</p><div class="h3 mb-0">{{ number_format($todayTransfer,0,',','.') }} ₫</div></div>
        </div></div>
    </div>
</div>

<h2 class="h5 mb-3">Khu vực quản lý</h2>
<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-3">
        <a class="card section-tile h-100 text-decoration-none" href="{{ route('admin.tables') }}">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div class="stats-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-qr-code"></i></div>
                    <i class="bi bi-arrow-right text-muted"></i>
                </div>
                <h3 class="h6 mb-1 text-body">Bàn & mã QR</h3>
                <p class="text-muted small mb-0">{{ $tableStats['total'] }} bàn · {{ $tableStats['active'] }} đang dùng · {{ $tableStats['serving'] }} đang phục vụ</p>
            </div>
        </a>
    </div>
    <div class="col-md-6 col-xl-3">
        <a class="card section-tile h-100 text-decoration-none" href="{{ route('admin.products') }}">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div class="stats-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-journal-text"></i></div>
                    <i class="bi bi-arrow-right text-muted"></i>
                </div>
                <h3 class="h6 mb-1 text-body">Thực đơn</h3>
                <p class="text-muted small mb-0">{{ $productStats['total'] }} món · {{ $productStats['available'] }} đang bán · {{ $productStats['soldOut'] }} tạm hết</p>
            </div>
        </a>
    </div>
    <div class="col-md-6 col-xl-3">
        <a class="card section-tile h-100 text-decoration-none" href="{{ route('admin.inventory') }}">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div class="stats-icon bg-success bg-opacity-10 text-success"><i class="bi bi-box-seam"></i></div>
                    <i class="bi bi-arrow-right text-muted"></i>
                </div>
                <h3 class="h6 mb-1 text-body">Kho & công thức</h3>
                <p class="text-muted small mb-0">{{ $lowStockIngredients->count() }} nguyên liệu sắp hết</p>
            </div>
        </a>
    </div>
    <div class="col-md-6 col-xl-3">
        <a class="card section-tile h-100 text-decoration-none" href="{{ route('admin.users') }}">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div class="stats-icon bg-info bg-opacity-10 text-info"><i class="bi bi-people"></i></div>
                    <i class="bi bi-arrow-right text-muted"></i>
                </div>
                <h3 class="h6 mb-1 text-body">Nhân viên</h3>
                <p class="text-muted small mb-0">{{ $userStats['total'] }} tài khoản · {{ $userStats['cashier'] }} quầy · {{ $userStats['barista'] }} pha chế</p>
            </div>
        </a>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-cup-hot me-2"></i>Bàn đang phục vụ</h2>
                <a class="small" href="{{ route('staff.dashboard') }}">Xem vận hành</a>
            </div>
            @if($servingTables->isEmpty())
                <div class="card-body"><p class="text-muted mb-0">Hiện không có bàn nào đang phục vụ.</p></div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($servingTables as $table)
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <span><strong>{{ $table->name }}</strong>@if($table->area)<span class="text-muted small ms-2">{{ $table->area }}</span>@endif</span>
                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('staff.table', $table->id) }}">Chi tiết</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-2"></i>Nguyên liệu sắp hết</h2>
                <a class="small" href="{{ route('admin.inventory') }}">Quản lý kho</a>
            </div>
            @if($lowStockIngredients->isEmpty())
                <div class="card-body"><p class="text-muted mb-0">Chưa có nguyên liệu nào dưới mức cảnh báo.</p></div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($lowStockIngredients as $ingredient)
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <span>{{ $ingredient->name }}</span>
                            <span class="badge bg-danger-subtle text-danger-emphasis">Còn dùng được {{ \App\Support\Stock::format($ingredient->stock_milli - $ingredient->reserved_milli) }} {{ $ingredient->unit }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</div>
@endsection
