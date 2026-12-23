@extends('layouts.metis')
@section('title', 'Chứng từ và lô kho · '.$shop['shop_name'])
@section('topbar', 'Kho hàng')
@section('content')
<x-page-header title="Chứng từ và lô kho" subtitle="Ghi sổ phiếu nhập, xuất, trả hàng và chuyển kho.">
    <a class="btn btn-outline-primary" href="{{ route('admin.inventory') }}">Nguyên liệu & công thức</a>
</x-page-header>
@php $kinds = ['receipt'=>'Nhập kho','issue'=>'Xuất nội bộ','waste'=>'Hao hụt','transfer'=>'Chuyển kho','return'=>'Trả nhà cung cấp']; @endphp
<div class="card mb-4"><div class="card-body">
<form method="post" action="{{ route('admin.warehouse.locations') }}" class="d-flex gap-2">@csrf
    <label class="flex-grow-1">Tên kho mới<input class="form-control" name="name" maxlength="100" required></label><button class="btn btn-outline-primary align-self-end">Thêm kho</button>
</form>
</div></div>
<details class="card mb-4"><summary class="card-header fw-semibold">Lập chứng từ kho</summary><div class="card-body">
<form method="post" action="{{ route('admin.warehouse.documents') }}">@csrf
    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
    <div class="row g-3 mb-3">
        <div class="col-md-3"><label class="form-label w-100">Loại phiếu<select name="kind" class="form-select">@foreach($kinds as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label></div>
        <div class="col-md-3"><label class="form-label w-100">Kho xuất / nhập<select name="warehouse_id" class="form-select">@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select></label></div>
        <div class="col-md-3"><label class="form-label w-100">Kho nhận chuyển<select name="target_warehouse_id" class="form-select"><option value="">Chỉ chọn khi chuyển kho</option>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select></label></div>
        <div class="col-md-3"><label class="form-label w-100">Nhà cung cấp<select class="form-select" name="supplier_id"><option value="">Không có</option>@foreach(\Illuminate\Support\Facades\DB::table('suppliers')->get() as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label></div>
    </div>
    <x-ingredient-lines :ingredients="$ingredients" :lots="$lots" :lot-fields="true" />
    <label class="form-label w-100">Lý do / chứng từ đối chiếu<input class="form-control" name="reason" maxlength="200" required></label>
    <button class="btn btn-primary">Lưu phiếu nháp</button>
</form>
</div></details>
<div class="card mb-4"><div class="card-header"><h2 class="h5 mb-0">Chứng từ gần đây</h2></div><div class="table-responsive">
<table class="table align-middle mb-0"><thead><tr><th>Phiếu</th><th>Kho</th><th>Lý do</th><th>Trạng thái</th><th>Thao tác</th></tr></thead><tbody>
@forelse($documents as $document)<tr>
    <td>#{{ $document->id }} · {{ $kinds[$document->kind] }}</td><td>{{ $document->warehouse_name }}</td><td>{{ $document->reason }}
        <details class="small mt-1"><summary>Chi tiết phiếu</summary>
            @foreach($documentLines[$document->id] ?? [] as $line)
                <p class="mb-1">{{ $line->ingredient_name }} · {{ \App\Support\Stock::format($line->quantity_milli) }} {{ $line->unit }} · {{ number_format($line->total_cost,0,',','.') }} ₫
                    @if($line->lot_code) · Lô {{ $line->lot_code }}@endif @if($line->expires_on) · HSD {{ \App\Support\VnDate::show($line->expires_on) }}@endif
                </p>
            @endforeach
            @if($document->purchase_order_id && $document->status === 'draft')<p class="text-muted">Giá trị nhập sẽ được tính theo đơn mua đã duyệt khi ghi sổ.</p>@endif
        </details>
    </td>
    <td>{{ ['draft'=>'Nháp','posted'=>'Đã ghi sổ','reversed'=>'Đã đảo'][$document->status] }}</td>
    <td>@if($document->status === 'draft')<form method="post" action="{{ route('admin.warehouse.post',$document->id) }}">@csrf<button class="btn btn-sm btn-primary">Ghi sổ</button></form>
    @elseif($document->status === 'posted' && $document->kind !== 'transfer')<form method="post" action="{{ route('admin.warehouse.reverse',$document->id) }}" class="d-flex gap-2">@csrf<input class="form-control form-control-sm" name="reason" placeholder="Lý do đảo phiếu" aria-label="Lý do đảo phiếu" required maxlength="200"><button class="btn btn-sm btn-outline-danger text-nowrap">Đảo phiếu</button></form>@endif</td>
</tr>@empty<tr><td colspan="5" class="text-muted">Chưa có chứng từ.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card"><div class="card-header"><h2 class="h5 mb-0">Tồn theo lô và kho</h2></div><div class="table-responsive">
<table class="table mb-0"><thead><tr><th>Nguyên liệu</th><th>Kho</th><th>Lô</th><th>Còn lại</th><th>Hạn dùng</th></tr></thead><tbody>
@foreach($lots as $lot)<tr class="{{ $lot->expires_on && $lot->expires_on < now()->toDateString() ? 'table-danger' : ($lot->expires_on && $lot->expires_on <= now()->addDays(7)->toDateString() ? 'table-warning' : '') }}">
<td>{{ $lot->ingredient_name }}</td><td>{{ $lot->warehouse_name }}</td><td>{{ $lot->code }}</td><td>{{ \App\Support\Stock::format($lot->quantity_milli) }} {{ $lot->unit }}</td><td>{{ \App\Support\VnDate::show($lot->expires_on, 'Chưa khai báo') }}</td>
</tr>@endforeach
</tbody></table></div></div>
@endsection
