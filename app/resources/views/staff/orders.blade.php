@extends('layouts.metis')
@section('title', 'Đơn hàng · '.$shop['shop_name'])
@section('topbar', 'Đơn hàng')
@section('content')
@php
    $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫';
    $orderStatusLabels = ['open' => 'Đang xử lý', 'completed' => 'Hoàn tất', 'cancelled' => 'Đã hủy'];
    $paymentTone = ['none' => 'is-muted', 'unpaid' => 'is-warn', 'partial' => 'is-warn', 'paid' => 'is-ok', 'partially_refunded' => 'is-muted', 'refunded' => 'is-bad'];
    $isToday = $date === now()->toDateString();
    $openedEarlier = fn ($order): bool => substr((string) $order->created_at, 0, 10) !== $date;
    $carried = $orders->where('is_demo', false)->filter($openedEarlier);
    $filterUrl = fn (array $change) => route('staff.orders', array_filter(array_merge(['date' => $date, 'channel' => $filters['channel'] ?? null, 'status' => $filters['status'] ?? null], $change)));
@endphp
<x-page-header title="Đơn hàng" subtitle="Tra cứu đơn theo ngày để xem món, in lại hóa đơn hoặc hoàn tiền. Đơn xong ngày nào tính vào ngày đó, giống trang Tổng quan.">
    <a class="btn btn-primary" href="{{ route('staff.takeaway.new') }}"><i class="bi bi-bag-plus me-1"></i> Đơn mang đi mới</a>
</x-page-header>

<div class="stat-strip">
    <div class="stat"><span class="stat-label">Số đơn</span><span class="stat-value">{{ $totals['count'] }}</span><span class="stat-note">{{ $isToday ? 'Hôm nay' : \Carbon\Carbon::parse($date)->format('d/m/Y') }}</span></div>
    <div class="stat"><span class="stat-label">Số ly / món</span><span class="stat-value">{{ $totals['cups'] }}</span></div>
    <div class="stat"><span class="stat-label">Đã thu</span><span class="stat-value">{{ $money($totals['collected']) }}</span>@if($carried->isNotEmpty())<span class="stat-note">gồm {{ $carried->count() }} đơn mở từ hôm trước</span>@endif</div>
    <div class="stat {{ $totals['open'] ? 'is-alert' : '' }}"><span class="stat-label">Đang xử lý</span><span class="stat-value">{{ $totals['open'] }}</span><span class="stat-note">đơn chưa đóng</span></div>
</div>

<div class="orders-toolbar">
    <form class="orders-date" method="get">
        @if($filters['channel'] ?? null)<input type="hidden" name="channel" value="{{ $filters['channel'] }}">@endif
        @if($filters['status'] ?? null)<input type="hidden" name="status" value="{{ $filters['status'] }}">@endif
        <a class="btn btn-outline-secondary btn-sm" href="{{ $filterUrl(['date' => \Carbon\Carbon::parse($date)->subDay()->toDateString()]) }}" aria-label="Ngày trước"><i class="bi bi-chevron-left"></i></a>
        <input class="form-control form-control-sm" type="date" id="date" name="date" value="{{ $date }}" aria-label="Ngày" onchange="this.form.submit()">
        <a class="btn btn-outline-secondary btn-sm" href="{{ $filterUrl(['date' => \Carbon\Carbon::parse($date)->addDay()->toDateString()]) }}" aria-label="Ngày sau"><i class="bi bi-chevron-right"></i></a>
        @unless($isToday)<a class="btn btn-link btn-sm" href="{{ $filterUrl(['date' => now()->toDateString()]) }}">Hôm nay</a>@endunless
    </form>
    <div class="chip-row" role="group" aria-label="Lọc theo kênh">
        <a class="chip {{ ($filters['channel'] ?? '') === '' ? 'is-active' : '' }}" href="{{ $filterUrl(['channel' => null]) }}">Mọi kênh</a>
        <a class="chip {{ ($filters['channel'] ?? '') === 'dine_in' ? 'is-active' : '' }}" href="{{ $filterUrl(['channel' => 'dine_in']) }}"><i class="bi bi-grid-3x3-gap"></i> Tại bàn</a>
        <a class="chip {{ ($filters['channel'] ?? '') === 'takeaway' ? 'is-active' : '' }}" href="{{ $filterUrl(['channel' => 'takeaway']) }}"><i class="bi bi-bag"></i> Mang đi</a>
    </div>
    <div class="chip-row" role="group" aria-label="Lọc theo trạng thái">
        <a class="chip {{ ($filters['status'] ?? '') === '' ? 'is-active' : '' }}" href="{{ $filterUrl(['status' => null]) }}">Mọi trạng thái</a>
        @foreach($orderStatusLabels as $value => $label)
            <a class="chip {{ ($filters['status'] ?? '') === $value ? 'is-active' : '' }}" href="{{ $filterUrl(['status' => $value]) }}">{{ $label }}</a>
        @endforeach
    </div>
</div>

<form method="get" class="d-flex gap-2 mb-3">
    <input type="hidden" name="date" value="{{ $date }}">
    <input class="form-control" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Mã đơn, tên bàn, tên khách" aria-label="Tìm đơn">
    <select class="form-select" name="source" aria-label="Nguồn đơn">
        <option value="">Mọi nguồn</option>
        @foreach(['pos' => 'POS', 'qr' => 'QR tại bàn', 'web' => 'Website'] as $value => $label)<option value="{{ $value }}" @selected(($filters['source'] ?? '') === $value)>{{ $label }}</option>@endforeach
    </select>
    <button class="btn btn-outline-primary">Tìm</button>
</form>
@if($orders->isEmpty())
    <div class="empty-state"><i class="bi bi-receipt"></i><strong>Không có đơn</strong><span>Đổi ngày hoặc bộ lọc để xem đơn khác.</span></div>
@else
<div class="card order-list">
    @foreach($orders as $order)
    @php
        $preview = $order->items->take(3);
        $itemText = $order->items->map(fn ($item) => $item->quantity.' × '.$item->name_snapshot.($item->size_name_snapshot ? ' ('.$item->size_name_snapshot.')' : ''))->implode(', ');
    @endphp
    <a class="order-row {{ $order->status === 'cancelled' ? 'is-cancelled' : '' }}" href="{{ route('staff.orders.show', $order->id) }}">
        <span class="order-thumbs">
            @forelse($preview as $item)<x-dish-thumb :product-id="$item->product_id" size="md" />@empty<span class="dish-thumb dish-thumb-md"><i class="bi bi-receipt"></i></span>@endforelse
            @if($order->items->count() > 3)<span class="order-thumbs-more">+{{ $order->items->count() - 3 }}</span>@endif
        </span>
        <span class="order-row-main">
            <span class="order-row-title">
                <strong>{{ $order->place }}</strong>
                <span class="text-muted">#{{ $order->id }}</span>
                @if($order->is_demo)<span class="badge bg-warning-subtle text-warning-emphasis">Mẫu</span>@endif
                @if($openedEarlier($order))<span class="badge bg-secondary-subtle text-secondary-emphasis">Mở từ {{ \Carbon\Carbon::parse($order->created_at)->format('d/m') }}, xong {{ \Carbon\Carbon::parse($order->completed_at)->format('H:i') }}</span>@endif
            </span>
            <span class="order-row-items">{{ $itemText ?: 'Chưa có món' }}</span>
        </span>
        <span class="order-row-meta">
            <span><i class="bi {{ $order->channel === 'takeaway' ? 'bi-bag' : 'bi-grid-3x3-gap' }} me-1"></i>{{ \Carbon\Carbon::parse($order->created_at)->format($openedEarlier($order) ? 'd/m H:i' : 'H:i') }}</span>
            <span class="order-state is-{{ $order->status }}">{{ $order->workflow }}</span>
        </span>
        <span class="order-row-money">
            <strong>{{ $money($order->summary['payable']) }}</strong>
            <span class="order-pay {{ $paymentTone[$order->summary['status']] ?? '' }}">{{ \App\Support\OrderLedger::PAYMENT_STATUS_LABELS[$order->summary['status']] }}</span>
        </span>
        <i class="bi bi-chevron-right order-row-go" aria-hidden="true"></i>
    </a>
    @endforeach
</div>
@endif
@endsection
