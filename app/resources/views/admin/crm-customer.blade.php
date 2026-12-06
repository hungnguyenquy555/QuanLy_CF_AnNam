@extends('layouts.metis')
@section('title', 'Khách hàng '.$customer->name.' · '.$shop['shop_name'])
@section('topbar', 'CRM khách hàng')
@section('content')
@php $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫'; @endphp
<x-page-header title="{{ $customer->name }}" subtitle="Hồ sơ khách hàng 360° · {{ $customer->email }}{{ $customer->phone ? ' · '.$customer->phone : '' }}">
    <a class="btn btn-outline-secondary" href="{{ route('admin.crm') }}">Quay lại CRM</a>
</x-page-header>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Điểm thưởng</h2></div><div class="card-body">
            <div class="stat-strip mb-3"><div class="stat"><span class="stat-label">Điểm còn lại</span><span class="stat-value">{{ (int) ($loyalty->points ?? 0) }}</span></div><div class="stat"><span class="stat-label">Hạng</span><span class="stat-value">{{ match($loyalty->tier ?? 'standard') { 'gold' => 'Vàng', 'silver' => 'Bạc', default => 'Thường' } }}</span></div></div>
            <form method="post" action="{{ route('admin.crm.loyalty', $customer->id) }}">@csrf
                <div class="mb-2"><select class="form-select" name="action"><option value="add">Cộng điểm</option><option value="redeem">Dùng điểm</option></select></div>
                <div class="mb-2"><input class="form-control" name="points" type="number" min="1" placeholder="Số điểm" required></div>
                <div class="mb-3"><input class="form-control" name="note" maxlength="255" placeholder="Ghi chú"></div>
                <button class="btn btn-primary w-100">Cập nhật điểm</button>
            </form>
        </div></div>
        <div class="card"><div class="card-header"><h2 class="h6 mb-0">Ghi tương tác</h2></div><div class="card-body"><form method="post" action="{{ route('admin.crm.interaction', $customer->id) }}">@csrf
            <div class="mb-2"><select class="form-select" name="kind"><option value="call">Gọi điện</option><option value="message">Nhắn tin</option><option value="complaint">Khiếu nại</option><option value="visit">Đến quán</option><option value="note">Ghi chú</option></select></div>
            <div class="mb-3"><textarea class="form-control" name="note" rows="4" maxlength="2000" required></textarea></div>
            <button class="btn btn-outline-primary w-100">Lưu tương tác</button>
        </form></div></div>
    </div>
    <div class="col-lg-8">
        <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Đơn gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Mã</th><th>Thời gian</th><th>Trạng thái</th></tr></thead><tbody>@foreach($orders as $order)<tr><td class="ps-3">#{{ $order->id }}</td><td>{{ \Carbon\Carbon::parse($order->created_at)->format('d/m/Y H:i') }}</td><td>{{ $order->status }}</td></tr>@endforeach</tbody></table></div></div>
        <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Lịch tương tác</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Thời gian</th><th>Loại</th><th>Nội dung</th><th>Nhân viên</th></tr></thead><tbody>@foreach($interactions as $interaction)<tr><td class="ps-3 text-nowrap">{{ \Carbon\Carbon::parse($interaction->created_at)->format('d/m H:i') }}</td><td>{{ $interaction->kind }}</td><td>{{ $interaction->note }}</td><td>{{ $interaction->staff_name }}</td></tr>@endforeach</tbody></table></div></div>
        <div class="card"><div class="card-header"><h2 class="h6 mb-0">Giao dịch điểm</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Thời gian</th><th>Loại</th><th>Điểm</th><th>Ghi chú</th></tr></thead><tbody>@foreach($points as $transaction)<tr><td class="ps-3">{{ \Carbon\Carbon::parse($transaction->created_at)->format('d/m H:i') }}</td><td>{{ $transaction->kind }}</td><td>{{ $transaction->points }}</td><td>{{ $transaction->note }}</td></tr>@endforeach</tbody></table></div></div>
    </div>
</div>
@endsection
