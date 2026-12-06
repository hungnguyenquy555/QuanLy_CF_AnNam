@extends('layouts.metis')
@section('title', $order->place.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết đơn')
@section('content')
@php
    $orderStatusLabels = ['open' => 'Đang xử lý', 'completed' => 'Đã hoàn tất', 'cancelled' => 'Đã hủy'];
    $orderStatusBadges = ['open' => 'bg-warning-subtle text-warning-emphasis', 'completed' => 'bg-success-subtle text-success-emphasis', 'cancelled' => 'bg-secondary-subtle text-secondary-emphasis'];
@endphp
@php
    $orderSubtitle = ($order->channel === 'takeaway' ? 'Mang đi' : 'Tại bàn').' · Đơn #'.$order->id.' · tạo lúc '.\Carbon\Carbon::parse($order->created_at)->format('d/m/Y H:i')
        .($order->completed_at ? ' · hoàn tất '.\Carbon\Carbon::parse($order->completed_at)->format('H:i') : '');
@endphp
<x-page-header :title="$order->place" :subtitle="$orderSubtitle" :back="['url' => route('staff.orders'), 'label' => 'Đơn hàng']">
    <x-slot:meta><span class="badge {{ $orderStatusBadges[$order->status] ?? '' }}">{{ $orderStatusLabels[$order->status] ?? $order->status }}</span></x-slot:meta>
</x-page-header>

@if(($order->source ?? null) === 'web')
@php $pendingWebBatch = $order->status === 'open' ? collect($context['batches'])->firstWhere('status', 'pending') : null; @endphp
<div class="card mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0"><i class="bi bi-globe2 me-2"></i>Đơn đặt trên website</h2>
        @if($pendingWebBatch)<span class="badge bg-warning-subtle text-warning-emphasis">Chờ quán nhận đơn</span>@endif
    </div>
    <div class="card-body">
        <div class="row g-3 small">
            <div class="col-sm-6 col-xl-3"><div class="text-muted">Khách</div><strong>{{ $order->contact_name ?: 'Không có tên' }}</strong></div>
            <div class="col-sm-6 col-xl-3"><div class="text-muted">Điện thoại</div>@if($order->contact_phone)<a class="fw-semibold" href="{{ \App\Support\Website::telHref($order->contact_phone) }}"><i class="bi bi-telephone me-1"></i>{{ $order->contact_phone }}</a>@else<strong>Không có</strong>@endif</div>
            <div class="col-sm-6 col-xl-3"><div class="text-muted">Hẹn lấy món</div><strong>{{ $order->pickup_at ? \Carbon\Carbon::parse($order->pickup_at)->format('H:i d/m/Y') : 'Chưa hẹn' }}</strong></div>
            <div class="col-sm-6 col-xl-3"><div class="text-muted">Khách chọn trả</div><strong>{{ $order->pay_method === 'transfer' ? 'Chuyển khoản khi lấy' : 'Tiền mặt khi lấy' }}</strong></div>
        </div>
        @if($pendingWebBatch)
        <div class="d-flex flex-wrap gap-2 mt-3">
            <form method="post" action="/staff/batches/{{ $pendingWebBatch->id }}/confirm">@csrf <button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Nhận đơn</button></form>
            <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#reject-web-{{ $pendingWebBatch->id }}" aria-expanded="false" aria-controls="reject-web-{{ $pendingWebBatch->id }}"><i class="bi bi-x-lg me-1"></i>Từ chối</button>
        </div>
        <form method="post" action="/staff/batches/{{ $pendingWebBatch->id }}/reject" class="collapse mt-2" id="reject-web-{{ $pendingWebBatch->id }}">@csrf
            <div class="input-group input-group-sm">
                <input class="form-control" name="reason" maxlength="255" placeholder="Lý do (khách sẽ thấy)" aria-label="Lý do từ chối" required>
                <button class="btn btn-outline-danger">Gửi</button>
            </div>
        </form>
        @endif
    </div>
</div>
@endif

@include('staff.partials.order-panel', ['order' => $order, 'context' => $context, 'shift' => $shift, 'table' => null])
@endsection
