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

@include('staff.partials.order-panel', ['order' => $order, 'context' => $context, 'shift' => $shift, 'table' => null])
@endsection
