@extends('layouts.metis')
@section('title', 'Tạo đơn giao hàng · '.$shop['shop_name'])
@section('topbar', 'Tạo đơn giao hàng')

@php
    $money = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

@section('content')
<x-page-header title="Tạo đơn giao hàng mới" subtitle="Kiểm tra vùng phục vụ, tính phí giao hàng bằng số nguyên VND và chuyển món sang màn pha chế." :back="['url' => route('c08.index'), 'label' => 'Quản lý giao hàng']" />

@if($zones->isEmpty())
    <div class="alert alert-warning">
        Chưa có dữ liệu khu vực giao hàng đang bật. Vui lòng thiết lập khu vực giao hàng trước khi tạo đơn.
    </div>
@endif

@if($catalog->isEmpty())
    <div class="alert alert-warning">
        Chưa có dữ liệu món đang mở bán trong thực đơn.
    </div>
@endif

<form method="post" action="{{ route('c08.orders.store') }}" class="row g-4">
    @csrf
    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header fw-semibold">Thông tin người nhận & khu vực giao</div>
            <div class="card-body row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="recipient">Tên người nhận</label>
                    <input class="form-control" id="recipient" name="recipient" value="{{ old('recipient') }}" maxlength="80" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="phone">Số điện thoại</label>
                    <input class="form-control" id="phone" name="phone" value="{{ old('phone') }}" maxlength="25" required placeholder="0901234567">
                </div>
                <div class="col-12">
                    <label class="form-label" for="delivery_zone_id">Khu vực phục vụ</label>
                    <select class="form-select" id="delivery_zone_id" name="delivery_zone_id" required>
                        <option value="">-- Chọn khu vực --</option>
                        @foreach($zones as $zone)
                            <option value="{{ $zone->id }}" @selected((string) old('delivery_zone_id') === (string) $zone->id)>
                                {{ $zone->name }} — Phí cơ bản {{ $money($zone->fee) }}
                                @if($zone->surcharge_amount > 0) (Phụ phí {{ $money($zone->surcharge_amount) }}) @endif
                                @if($zone->free_shipping_threshold > 0) · Miễn phí từ {{ $money($zone->free_shipping_threshold) }} @endif
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label" for="address">Địa chỉ giao hàng chi tiết</label>
                    <input class="form-control" id="address" name="address" value="{{ old('address') }}" maxlength="255" required placeholder="Số nhà, tên đường, phường/xã...">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="distance_km">Khoảng cách ước tính (km)</label>
                    <input class="form-control" id="distance_km" name="distance_km" type="number" step="0.1" min="0" max="200" value="{{ old('distance_km') }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="assigned_to">Phân công trước (tùy chọn)</label>
                    <select class="form-select" id="assigned_to" name="assigned_to">
                        <option value="">Chưa phân công</option>
                        @foreach($couriers as $courier)
                            <option value="{{ $courier->id }}" @selected((string) old('assigned_to') === (string) $courier->id)>{{ $courier->name }} ({{ \App\Support\StaffRoles::label($courier->role) }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="apply_surcharge" value="1" @checked(old('apply_surcharge'))>
                        <span class="form-check-label">Áp dụng phụ phí khu vực (giờ cao điểm / thời tiết)</span>
                    </label>
                </div>
                <div class="col-12">
                    <label class="form-label" for="note">Ghi chú đơn giao</label>
                    <input class="form-control" id="note" name="note" value="{{ old('note') }}" maxlength="255">
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header fw-semibold">Chọn món</div>
            <div class="card-body">
                @if($catalog->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label" for="item-product">Món</label>
                        <select class="form-select" id="item-product" name="items[0][product_id]" required>
                            @foreach($catalog as $product)
                                <option value="{{ $product['id'] }}">{{ $product['name'] }} — {{ $money((int) $product['price']) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-4">
                            <label class="form-label" for="item-qty">Số lượng</label>
                            <input class="form-control" id="item-qty" name="items[0][quantity]" type="number" min="1" max="20" value="{{ old('items.0.quantity', 1) }}" required>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="item-note">Ghi chú món</label>
                            <input class="form-control" id="item-note" name="items[0][note]" value="{{ old('items.0.note') }}" maxlength="300">
                        </div>
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Xác nhận đơn & chuyển pha chế</button>
                @else
                    <p class="text-muted mb-0">Chưa có dữ liệu món khả dụng.</p>
                @endif
            </div>
        </div>
    </div>
</form>
@endsection
