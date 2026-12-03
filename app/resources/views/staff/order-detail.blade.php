@extends('layouts.metis')
@section('title', $order->place.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết đơn')
@section('content')
@php
    $orderStatusLabels = ['open' => 'Đang xử lý', 'completed' => 'Đã hoàn tất', 'cancelled' => 'Đã hủy'];
    $orderStatusBadges = ['open' => 'bg-warning-subtle text-warning-emphasis', 'completed' => 'bg-success-subtle text-success-emphasis', 'cancelled' => 'bg-secondary-subtle text-secondary-emphasis'];
@endphp
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('staff.dashboard') }}">Vận hành</a></li>
        <li class="breadcrumb-item"><a href="{{ route('staff.orders') }}">Đơn hàng</a></li>
        <li class="breadcrumb-item active" aria-current="page">Đơn #{{ $order->id }}</li>
    </ol>
</nav>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <small class="text-muted text-uppercase fw-semibold">{{ $order->channel === 'takeaway' ? 'Mang đi' : 'Tại bàn' }} · Đơn #{{ $order->id }}</small>
        <h1 class="h3 mb-0">{{ $order->place }}</h1>
        <p class="text-muted mb-0">Tạo lúc {{ \Carbon\Carbon::parse($order->created_at)->format('d/m/Y H:i') }}@if($order->completed_at) · hoàn tất {{ \Carbon\Carbon::parse($order->completed_at)->format('H:i') }}@endif</p>
    </div>
    <span class="badge fs-6 {{ $orderStatusBadges[$order->status] ?? '' }}">{{ $orderStatusLabels[$order->status] ?? $order->status }}</span>
</div>

@include('staff.partials.order-panel', ['order' => $order, 'context' => $context, 'shift' => $shift, 'table' => null])
@endsection
