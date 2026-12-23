@extends('layouts.metis')
@section('title', 'Nhà cung cấp · '.$shop['shop_name'])
@section('topbar', 'Nhà cung cấp')
@section('content')
<x-page-header title="Nhà cung cấp" subtitle="Thông tin liên hệ, lịch sử báo giá và công nợ từ hàng đã nhận.">
    <a class="btn btn-primary" href="{{ route('admin.purchasing') }}">Mua hàng</a>
</x-page-header>
<details class="card mb-4"><summary class="card-header fw-semibold">Thêm nhà cung cấp</summary><div class="card-body">
<form method="post" action="{{ route('admin.suppliers.store') }}" class="row g-3">@csrf<input type="hidden" name="active" value="1">
@foreach(['code'=>'Mã nhà cung cấp','name'=>'Tên nhà cung cấp','phone'=>'Điện thoại','email'=>'Email','address'=>'Địa chỉ','tax_code'=>'Mã số thuế','note'=>'Ghi chú, điều khoản thanh toán'] as $field=>$label)
<div class="col-md-6"><label class="form-label w-100">{{ $label }}<input class="form-control" name="{{ $field }}" @required(in_array($field,['code','name']))></label></div>
@endforeach
<div class="col-12"><button class="btn btn-primary">Lưu nhà cung cấp</button></div>
</form></div></details>
<div class="row g-3 mb-4">
@forelse($suppliers as $supplier)<div class="col-lg-6"><details class="card"><summary class="card-header">
    <strong>{{ $supplier->code }} · {{ $supplier->name }}</strong>
    <span class="badge {{ $supplier->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $supplier->active ? 'Đang hợp tác' : 'Ngừng hợp tác' }}</span>
    <span class="d-block mt-1">Công nợ {{ number_format($supplier->balance,0,',','.') }} ₫</span>
</summary><form class="card-body row g-2" method="post" action="{{ route('admin.suppliers.update',$supplier->id) }}">@csrf
@foreach(['code'=>'Mã','name'=>'Tên','phone'=>'Điện thoại','email'=>'Email','address'=>'Địa chỉ','tax_code'=>'Mã số thuế','note'=>'Ghi chú'] as $field=>$label)
<div class="col-md-6"><label class="form-label w-100">{{ $label }}<input class="form-control" name="{{ $field }}" value="{{ $supplier->$field }}" @required(in_array($field,['code','name']))></label></div>
@endforeach
<div class="col-12"><label class="form-label">Hợp tác<select name="active" class="form-select"><option value="1" @selected($supplier->active)>Đang hợp tác</option><option value="0" @selected(!$supplier->active)>Ngừng hợp tác</option></select></label></div>
<div class="col-12"><button class="btn btn-outline-primary">Lưu thay đổi</button></div>
</form></details></div>@empty<p class="text-muted">Chưa có nhà cung cấp.</p>@endforelse
</div>
<div class="card mb-4"><div class="card-header"><h2 class="h5 mb-0">Báo giá nguyên liệu</h2></div><div class="card-body">
<form method="post" action="{{ route('admin.suppliers.quote') }}" class="row g-2">@csrf
<div class="col-md-3"><label class="form-label w-100">Nhà cung cấp<select name="supplier_id" class="form-select" required>@foreach($suppliers->where('active',true) as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label></div>
<div class="col-md-3"><label class="form-label w-100">Nguyên liệu<select name="ingredient_id" class="form-select" required>@foreach($ingredients as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach</select></label></div>
<div class="col-md-2"><label class="form-label w-100">Lượng báo giá<input name="quantity" type="number" min=".001" step=".001" class="form-control" required></label></div>
<div class="col-md-2"><label class="form-label w-100">Tổng tiền (₫)<input name="total_cost" type="number" min="0" class="form-control" required></label></div>
<div class="col-md-2 d-flex align-items-end mb-2"><button class="btn btn-outline-primary">Lưu báo giá</button></div>
</form></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Nhà cung cấp</th><th>Nguyên liệu</th><th>Giá / đơn vị gốc</th><th>Ngày báo</th></tr></thead><tbody>
@foreach($quotes as $quote)<tr><td>{{ $quote->supplier_name }}</td><td>{{ $quote->ingredient_name }}</td><td>{{ number_format($quote->total_cost * 1000 / $quote->quantity_milli,0,',','.') }} ₫/{{ $quote->unit }}</td><td>{{ \App\Support\VnDate::show($quote->created_at) }}</td></tr>@endforeach
</tbody></table></div></div>
<details class="card mb-4"><summary class="card-header fw-semibold">Thanh toán hoặc nhận hoàn tiền từ nhà cung cấp</summary><form method="post" class="card-body row g-3" action="{{ route('admin.suppliers.payment') }}">@csrf
<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
<div class="col-md-4"><label class="form-label w-100">Nhà cung cấp<select class="form-select" name="supplier_id">@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label></div>
<div class="col-md-4"><label class="form-label w-100">Loại<select name="direction" class="form-select"><option value="out">Thanh toán công nợ</option><option value="in">Nhận hoàn tiền thực tế</option></select></label></div>
<div class="col-md-4"><label class="form-label w-100">Phương thức<select class="form-select" name="method"><option value="transfer">Chuyển khoản</option><option value="cash">Tiền mặt trong ca</option></select></label></div>
<div class="col-md-4"><label class="form-label w-100">Số tiền<input class="form-control" type="number" min="1" name="amount" required></label></div>
<div class="col-md-8"><label class="form-label w-100">Mã giao dịch / biên nhận đã đối chiếu<input class="form-control" name="reference" maxlength="100" required></label></div>
<div class="col-12"><button class="btn btn-primary">Ghi nhận tiền đã thanh toán / đã nhận</button></div>
</form></details>
<div class="card"><div class="card-header"><h2 class="h5 mb-0">Lịch sử thanh toán</h2></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Ngày</th><th>Nhà cung cấp</th><th>Chi / nhận</th><th>Số tiền</th><th>Tham chiếu</th></tr></thead><tbody>
@foreach($payments as $payment)<tr><td>{{ \App\Support\VnDate::show($payment->created_at) }}</td><td>{{ $payment->supplier_name }}</td><td>{{ $payment->direction === 'out' ? 'Thanh toán' : 'Nhận hoàn' }}</td><td>{{ number_format($payment->amount,0,',','.') }} ₫</td><td>{{ $payment->reference }}</td></tr>@endforeach
</tbody></table></div></div>
@endsection
