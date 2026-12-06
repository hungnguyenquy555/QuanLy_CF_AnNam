@extends('layouts.metis')
@section('title', 'Giao hàng · '.$shop['shop_name'])
@section('topbar', 'Giao hàng')
@section('content')
@php
    $states = ['waiting'=>'Chờ lấy món','dispatched'=>'Đang giao','delivered'=>'Đã giao','failed'=>'Giao thất bại','returned'=>'Đã trả về'];
    $money = fn($amount) => number_format($amount,0,',','.').' ₫';
@endphp
<x-page-header title="Quản lý giao hàng" subtitle="{{ $manager ? 'Phân công giao, theo dõi COD và đối soát tiền bàn giao.' : 'Các đơn giao hàng được phân công cho bạn.' }}">
@if($manager)<a class="btn btn-primary" href="{{ route('staff.deliveries.new') }}">Tạo đơn giao hàng</a>@endif
</x-page-header>
@if(auth()->user()->role === 'owner')
<details class="card mb-4"><summary class="card-header fw-semibold">Khu vực và phí giao hàng</summary><div class="card-body">
<form class="row g-3 mb-3" method="post" action="{{ route('staff.delivery-zones.store') }}">@csrf
<div class="col-md-3"><label class="form-label w-100">Tên vùng<input class="form-control" name="name" maxlength="100" required></label></div>
<div class="col-md-5"><label class="form-label w-100">Địa bàn nhận giao<input class="form-control" name="description" maxlength="255" required></label></div>
<div class="col-md-2"><label class="form-label w-100">Phí (₫)<input class="form-control" name="fee" type="number" min="0" max="1000000" required></label></div>
<div class="col-md-2 d-flex align-items-end mb-2"><button class="btn btn-outline-primary">Thêm vùng</button></div>
</form>
@foreach($zones as $zone)<p class="mb-1"><strong>{{ $zone->name }}</strong> · {{ $zone->description }} · {{ $money($zone->fee) }}</p>@endforeach
</div></details>
@endif
<div class="stat-strip mb-4">
<div class="stat"><span class="stat-label">Đơn đang theo dõi</span><span class="stat-value">{{ $deliveries->count() }}</span></div>
<div class="stat"><span class="stat-label">Đã giao</span><span class="stat-value">{{ $deliveries->where('status','delivered')->count() }}</span></div>
<div class="stat"><span class="stat-label">COD chưa bàn giao</span><span class="stat-value">{{ $money($deliveries->whereNull('reconciled_at')->sum('cod_received')) }}</span></div>
</div>
@forelse($deliveries as $delivery)
<div class="card mb-3"><div class="card-header d-flex justify-content-between gap-2"><strong>Giao hàng #{{ $delivery->id }} · Đơn #{{ $delivery->order_id }}</strong><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $states[$delivery->status] }}</span></div>
<div class="card-body">
<div class="row g-3"><div class="col-md-6">
<h2 class="h5">{{ $delivery->recipient }}</h2><p>{{ $delivery->phone }}<br>{{ $delivery->address }}</p>
<p class="small text-muted">{{ $delivery->zone_name }} · Phí {{ $money($delivery->delivery_fee) }}<br>Người giao {{ $delivery->courier ?: 'Chưa phân công' }}</p>
@if($delivery->failure_reason)<p class="text-danger">{{ $delivery->failure_reason }}</p>@endif
@if($manager)<a href="{{ route('staff.orders.show',$delivery->order_id) }}" class="btn btn-sm btn-outline-primary">Xem đơn và thanh toán</a>@endif
</div><div class="col-md-6">
@if(!in_array($delivery->status,['delivered','returned']))
<form class="row g-2" method="post" action="{{ route('staff.deliveries.update',$delivery->id) }}">@csrf
@if($manager)<div class="col-12"><label class="form-label w-100">Người giao<select class="form-select" name="assigned_to"><option value="">Chưa chọn</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected($delivery->assigned_to === $person->id)>{{ $person->name }}</option>@endforeach</select></label></div>@endif
<div class="col-12"><label class="form-label w-100">Trạng thái<select class="form-select" name="status">
@foreach($states as $value=>$label)<option value="{{ $value }}" @selected($delivery->status === $value)>{{ $label }}</option>@endforeach
</select></label></div>
<div class="col-12"><label class="form-label w-100">COD thực thu khi giao thành công<input class="form-control" type="number" min="0" name="cod_received" value="0"></label></div>
<div class="col-12"><label class="form-label w-100">Lý do giao thất bại / trả về<input class="form-control" name="failure_reason" maxlength="255"></label></div>
<div class="col-12"><button class="btn btn-outline-primary">Cập nhật giao hàng</button></div>
</form>
@endif
@if($delivery->status === 'delivered')
<p>COD người giao đã thu <strong>{{ $money($delivery->cod_received) }}</strong></p>
@if($delivery->reconciled_at)<span class="badge bg-success-subtle text-success-emphasis">Đã đối soát {{ $delivery->reconciled_at }}</span>
@elseif($manager && $delivery->cod_received > 0)
<form method="post" action="{{ route('staff.deliveries.reconcile',$delivery->id) }}">@csrf
<label class="form-label w-100">Tiền bàn giao thực tế<input class="form-control" name="amount" type="number" min="1" value="{{ $delivery->cod_received }}" required></label>
<label class="small d-block mb-2"><input type="checkbox" name="received" value="1" required> Đã nhận và kiểm đếm tiền từ người giao</label>
<button class="btn btn-primary">Đối soát COD vào ca đang mở</button>
</form>
@endif
@endif
</div></div>
</div></div>
@empty<div class="card"><div class="card-body text-muted">Chưa có đơn giao hàng.</div></div>@endforelse
@endsection
