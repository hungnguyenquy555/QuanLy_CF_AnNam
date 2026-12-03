@extends('layouts.metis')
@section('title', 'Đơn hàng · '.$shop['shop_name'])
@section('topbar', 'Đơn hàng')
@section('content')
@php
    $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫';
    $orderStatusLabels = ['open' => 'Đang xử lý', 'completed' => 'Hoàn tất', 'cancelled' => 'Đã hủy'];
    $orderStatusBadges = ['open' => 'bg-warning-subtle text-warning-emphasis', 'completed' => 'bg-success-subtle text-success-emphasis', 'cancelled' => 'bg-secondary-subtle text-secondary-emphasis'];
@endphp
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Đơn hàng</h1>
        <p class="text-muted mb-0">Tra cứu đơn theo ngày để in lại hóa đơn hoặc hoàn tiền.</p>
    </div>
    <a class="btn btn-primary" href="{{ route('staff.takeaway.new') }}"><i class="bi bi-bag-plus me-1"></i> Đơn mang đi mới</a>
</div>
<form class="card card-body mb-4" method="get">
    <div class="row g-2 align-items-end">
        <div class="col-sm-4 col-lg-3"><label class="form-label" for="date">Ngày</label><input class="form-control" type="date" id="date" name="date" value="{{ $date }}"></div>
        <div class="col-sm-4 col-lg-3"><label class="form-label" for="channel">Kênh</label>
            <select class="form-select" id="channel" name="channel"><option value="">Tất cả</option><option value="dine_in" @selected(($filters['channel'] ?? '') === 'dine_in')>Tại bàn</option><option value="takeaway" @selected(($filters['channel'] ?? '') === 'takeaway')>Mang đi</option></select></div>
        <div class="col-sm-4 col-lg-3"><label class="form-label" for="status">Trạng thái</label>
            <select class="form-select" id="status" name="status"><option value="">Tất cả</option>@foreach($orderStatusLabels as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-lg-3 d-grid"><button class="btn btn-outline-primary"><i class="bi bi-funnel me-1"></i> Lọc</button></div>
    </div>
</form>
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Đơn ngày {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</h2>
        <span class="badge text-bg-light border">{{ $orders->count() }} đơn</span>
    </div>
    @if($orders->isEmpty())
        <div class="card-body"><div class="empty-state"><i class="bi bi-receipt"></i><strong>Không có đơn</strong><span>Đổi ngày hoặc bộ lọc để xem đơn khác.</span></div></div>
    @else
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Đơn</th><th>Bàn / số</th><th>Giờ tạo</th><th>Trạng thái</th><th class="text-end">Phải trả</th><th class="text-end">Đã thu</th><th class="pe-3">Thanh toán</th></tr></thead>
            <tbody>
            @foreach($orders as $order)
                <tr>
                    <td class="ps-3"><a href="{{ route('staff.orders.show', $order->id) }}">#{{ $order->id }}</a>@if($order->is_demo) <span class="badge bg-warning-subtle text-warning-emphasis">Mẫu</span>@endif</td>
                    <td>{{ $order->place }}</td>
                    <td>{{ \Carbon\Carbon::parse($order->created_at)->format('H:i') }}</td>
                    <td><span class="badge {{ $orderStatusBadges[$order->status] ?? '' }}">{{ $orderStatusLabels[$order->status] ?? $order->status }}</span></td>
                    <td class="text-end">{{ $money($order->summary['payable']) }}</td>
                    <td class="text-end">{{ $money($order->summary['net_paid']) }}</td>
                    <td class="pe-3"><small>{{ \App\Support\OrderLedger::PAYMENT_STATUS_LABELS[$order->summary['status']] }}</small></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
@endsection
