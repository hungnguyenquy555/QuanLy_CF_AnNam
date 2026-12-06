@extends('layouts.metis')
@section('title', 'Khu vực & phí giao hàng (C08) · '.$shop['shop_name'])
@section('topbar', 'Khu vực & phí giao hàng')

@php
    $money = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

@section('content')
<x-page-header
    title="Khu vực & quy tắc phí giao hàng"
    subtitle="Thiết lập vùng phục vụ, bán kính tối đa, phí cơ bản, phụ phí và ngưỡng miễn phí giao hàng (VND)."
    :back="['url' => route('c08.index'), 'label' => 'Quản lý giao hàng']" />

<div class="card mb-4">
    <div class="card-header fw-semibold">Thêm khu vực giao hàng mới (C08.03)</div>
    <div class="card-body">
        <form class="row g-3" method="post" action="{{ route('c08.zones.store') }}">
            @csrf
            <div class="col-md-3">
                <label class="form-label small">Tên khu vực</label>
                <input class="form-control form-control-sm" name="name" maxlength="100" required placeholder="VD: Nội thành Quận 1">
            </div>
            <div class="col-md-4">
                <label class="form-label small">Mô tả địa giới / phạm vi</label>
                <input class="form-control form-control-sm" name="description" maxlength="255" required placeholder="Bán kính 3km quanh quán">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Phí cơ bản (₫)</label>
                <input class="form-control form-control-sm" name="fee" type="number" min="0" max="10000000" value="15000" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Khoảng cách tối đa (km)</label>
                <input class="form-control form-control-sm" name="max_distance_km" type="number" step="0.1" min="0" max="200" placeholder="5">
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button class="btn btn-sm btn-primary w-100" type="submit">Thêm</button>
            </div>
            <div class="col-md-3">
                <label class="form-label small">Phụ phí (₫)</label>
                <input class="form-control form-control-sm" name="surcharge_amount" type="number" min="0" max="10000000" value="0">
            </div>
            <div class="col-md-4">
                <label class="form-label small">Tên phụ phí</label>
                <input class="form-control form-control-sm" name="surcharge_label" maxlength="120" placeholder="Giờ cao điểm / thời tiết">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Ngưỡng miễn phí từ (₫, 0 = không)</label>
                <input class="form-control form-control-sm" name="free_shipping_threshold" type="number" min="0" max="1000000000" value="0">
            </div>
        </form>
    </div>
</div>

@forelse($zones as $zone)
    <div class="card mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <strong>{{ $zone->name }}</strong>
                <span class="badge {{ $zone->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }} ms-1">
                    {{ $zone->active ? 'Đang phục vụ' : 'Tạm ngừng' }}
                </span>
            </div>
            <form method="post" action="{{ route('c08.zones.toggle', $zone->id) }}">
                @csrf
                <button class="btn btn-sm {{ $zone->active ? 'btn-outline-warning' : 'btn-outline-success' }}" type="submit">
                    {{ $zone->active ? 'Tạm ngừng khu vực' : 'Bật lại khu vực' }}
                </button>
            </form>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-lg-6">
                    <form class="row g-2" method="post" action="{{ route('c08.zones.update', $zone->id) }}">
                        @csrf
                        <input type="hidden" name="form_submitted" value="1">
                        <input type="hidden" name="active" value="{{ $zone->active ? '1' : '0' }}">
                        <div class="col-md-6">
                            <label class="form-label small">Tên vùng</label>
                            <input class="form-control form-control-sm" name="name" value="{{ $zone->name }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Khoảng cách tối đa (km)</label>
                            <input class="form-control form-control-sm" name="max_distance_km" type="number" step="0.1" min="0" max="200" value="{{ $zone->max_distance_km }}">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label small">Mô tả phạm vi</label>
                            <input class="form-control form-control-sm" name="description" value="{{ $zone->description }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Phí cơ bản (₫)</label>
                            <input class="form-control form-control-sm" name="fee" type="number" min="0" value="{{ $zone->fee }}" required>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-sm btn-outline-primary" type="submit">Cập nhật khu vực</button>
                        </div>
                    </form>
                </div>

                <div class="col-lg-6">
                    <form class="row g-2" method="post" action="{{ route('c08.zones.fee-rules', $zone->id) }}">
                        @csrf
                        <div class="col-md-4">
                            <label class="form-label small">Phí cơ bản (₫)</label>
                            <input class="form-control form-control-sm" name="fee" type="number" min="0" value="{{ $zone->fee }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Phụ phí (₫)</label>
                            <input class="form-control form-control-sm" name="surcharge_amount" type="number" min="0" value="{{ $zone->surcharge_amount }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small">Miễn phí từ (₫)</label>
                            <input class="form-control form-control-sm" name="free_shipping_threshold" type="number" min="0" value="{{ $zone->free_shipping_threshold }}" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label small">Ghi chú phụ phí</label>
                            <input class="form-control form-control-sm" name="surcharge_label" value="{{ $zone->surcharge_label }}" maxlength="120">
                        </div>
                        <div class="col-12 d-flex justify-content-between align-items-center">
                            <small class="text-muted">Hiện tại: {{ $money($zone->fee) }} · Phụ phí {{ $money($zone->surcharge_amount) }} · Miễn phí từ {{ $zone->free_shipping_threshold > 0 ? $money($zone->free_shipping_threshold) : 'Không áp dụng' }}</small>
                            <button class="btn btn-sm btn-outline-secondary" type="submit">Lưu quy tắc phí</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@empty
    <div class="card"><div class="card-body text-center text-muted py-4">Chưa có dữ liệu khu vực giao hàng.</div></div>
@endforelse
@endsection
