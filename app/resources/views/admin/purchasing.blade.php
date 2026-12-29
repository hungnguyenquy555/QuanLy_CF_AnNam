@extends('layouts.metis')
@section('title', 'Mua hàng · '.$shop['shop_name'])
@section('topbar', 'Mua hàng')
@section('content')
<x-page-header title="Mua hàng và nhận hàng" subtitle="Duyệt đơn mua, nhận từng phần và theo dõi số lượng còn thiếu.">
    <a class="btn btn-outline-primary" href="{{ route('admin.suppliers') }}">Nhà cung cấp</a>
    <a class="btn btn-outline-primary" href="{{ route('admin.warehouse') }}">Chứng từ kho</a>
</x-page-header>
@if($lowStock->isNotEmpty())<div class="alert alert-warning"><strong>Cần kiểm tra nhập thêm</strong> · {{ $lowStock->pluck('name')->implode(', ') }}</div>@endif
<details class="card mb-4"><summary class="card-header fw-semibold">Tạo đơn mua</summary><form class="card-body" method="post" action="{{ route('admin.purchasing.store') }}">@csrf
<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
<div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label w-100">Nhà cung cấp<select class="form-select" name="supplier_id" required>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label></div>
<div class="col-md-6"><label class="form-label w-100">Hạn thanh toán<input class="form-control" type="date" name="due_on"></label></div></div>
<x-ingredient-lines :ingredients="$ingredients" />
<label class="form-label w-100">Yêu cầu / thỏa thuận<input class="form-control" name="note" maxlength="2000"></label>
<button class="btn btn-primary">Lưu đơn mua nháp</button>
</form></details>
@forelse($orders as $order)
<div class="card mb-3"><div class="card-header d-flex align-items-center justify-content-between">
<h2 class="h5 mb-0">Đơn mua #{{ $order->id }} · {{ $order->supplier_name }}</h2>
<span class="badge bg-secondary-subtle text-secondary-emphasis">{{ \App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService::STATUS_LABELS[$order->status] ?? $order->status }}</span>
</div><div class="card-body">
<p class="text-muted">{{ $order->note }} @if($order->due_on) · Hạn thanh toán {{ \App\Support\VnDate::show($order->due_on) }}@endif</p>
@if($order->status === 'draft')<form method="post" action="{{ route('admin.purchasing.approve',$order->id) }}">@csrf<button class="btn btn-primary mb-3">Duyệt đơn mua</button></form>@endif
@foreach($lines[$order->id] ?? [] as $line)
<div class="border rounded p-3 mb-2">
<strong>{{ $line->ingredient_name }}</strong> · Đặt {{ \App\Support\Stock::format($line->quantity_milli) }} {{ $line->unit }} · Đã nhận {{ \App\Support\Stock::format($line->received) }} · Giá trị {{ number_format($line->total_cost,0,',','.') }} ₫
@if(in_array($order->status,['approved','partial']) && $line->received < $line->quantity_milli)
<form method="post" action="{{ route('admin.warehouse.documents') }}" class="row g-2 mt-2">@csrf
<input type="hidden" name="kind" value="receipt"><input type="hidden" name="purchase_order_id" value="{{ $order->id }}"><input type="hidden" name="supplier_id" value="{{ $order->supplier_id }}">
<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="reason" value="Nhận đơn mua #{{ $order->id }}">
<input type="hidden" name="lines[0][ingredient_id]" value="{{ $line->ingredient_id }}"><input type="hidden" name="lines[0][purchase_order_line_id]" value="{{ $line->id }}"><input type="hidden" name="lines[0][total_cost]" value="0">
<div class="col-md-3"><label class="form-label w-100">Kho nhận<select name="warehouse_id" class="form-select">@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select></label></div>
<div class="col-md-3"><label class="form-label w-100">Lượng thực nhận<input class="form-control" name="lines[0][quantity]" type="number" min=".001" step=".001" max="{{ ($line->quantity_milli-$line->received)/1000 }}" required></label></div>
<div class="col-md-3"><label class="form-label w-100">Mã lô<input class="form-control" name="lines[0][lot_code]" maxlength="80"></label></div>
<div class="col-md-3"><label class="form-label w-100">Hạn dùng<input class="form-control" type="date" name="lines[0][expires_on]"></label></div>
<div class="col-12"><button class="btn btn-outline-primary">Lập phiếu nhận nháp</button></div>
</form>
@endif
</div>
@endforeach
</div></div>
@empty<div class="card"><div class="card-body text-muted">Chưa có đơn mua hàng.</div></div>@endforelse
@endsection
