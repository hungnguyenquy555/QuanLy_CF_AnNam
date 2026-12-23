@extends('layouts.metis')
@section('title', 'Công nợ NCC '.$detail['supplier']->name.' · '.$shop['shop_name'])
@section('topbar', 'Quản lý công nợ')

@section('content')
@php($money = fn (int $v) => \App\Domains\Shared\MoneyService::formatVnd($v))
<x-page-header
    :title="'Công nợ NCC · '.$detail['supplier']->code.' · '.$detail['supplier']->name"
    :subtitle="'Điều khoản: '.$detail['payment_terms']['term_days'].' ngày · báo trước '.$detail['payment_terms']['due_warning_days'].' ngày'"
    :back="['url' => route('d10.suppliers.index'), 'label' => 'Về công nợ nhà cung cấp']"
/>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted small">Đã nhập (ròng)</div><div class="h5 mb-0">{{ $money($detail['balance']['net_purchased']) }}</div></div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted small">Đã thanh toán (ròng)</div><div class="h5 mb-0">{{ $money($detail['balance']['net_paid']) }}</div></div></div></div>
    <div class="col-md-4"><div class="card h-100"><div class="card-body"><div class="text-muted small">Dư nợ</div><div class="h5 mb-0">{{ $detail['balance']['balance_formatted'] }}</div></div></div></div>
</div>

@if($detail['balance']['balance'] > 0)
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Thanh toán nhà cung cấp</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('d10.suppliers.pay', $detail['supplier']->id) }}" class="row g-2">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-3"><label class="form-label" for="sp-amount">Số tiền (VND)</label>
                <input class="form-control" id="sp-amount" type="number" name="amount" min="1" max="{{ $detail['balance']['balance'] }}" step="1" required></div>
            <div class="col-md-3"><label class="form-label" for="sp-method">Hình thức</label>
                <select class="form-select" id="sp-method" name="method">@foreach($methods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
            <div class="col-md-4"><label class="form-label" for="sp-ref">Số hóa đơn / chứng từ</label>
                <input class="form-control" id="sp-ref" name="reference" required maxlength="100"></div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Thanh toán</button></div>
            <div class="col-12 small text-muted">Tiền mặt chi từ két ca đang mở; chuyển khoản ghi phiếu chi và sổ quỹ ngân hàng.</div>
        </form>
    </div>
</div>
@endif

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Chứng từ mua hàng &amp; hạn trả</h2></div>
    @if(empty($detail['schedules']))
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th class="ps-3">Phiếu nhập</th><th>Ngày nhập</th><th>Hạn trả</th><th class="text-end">Giá trị</th><th class="text-end">Còn nợ</th><th class="pe-3">Tình trạng</th></tr></thead>
            <tbody>
            @foreach($detail['schedules'] as $s)
                <tr>
                    <td class="ps-3">#{{ $s['stock_document_id'] }}@if($s['purchase_order_id']) · PO #{{ $s['purchase_order_id'] }}@endif</td>
                    <td>{{ \App\Support\VnDate::show(substr($s['posted_at'], 0, 10)) }}</td>
                    <td>{{ \App\Support\VnDate::show($s['due_on']) }}</td>
                    <td class="text-end">{{ $money($s['total_cost']) }}</td>
                    <td class="text-end">{{ $money($s['remaining']) }}</td>
                    <td class="pe-3">{{ ['overdue' => 'Quá hạn', 'due_soon' => 'Sắp đến hạn', 'upcoming' => 'Chưa đến hạn', 'settled' => 'Đã tất toán'][$s['status']] ?? $s['status'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử thanh toán</h2></div>
    @if(empty($detail['payments']))
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th class="ps-3">#</th><th>Thời điểm</th><th>Loại</th><th>Hình thức</th><th class="text-end">Số tiền</th><th>Chứng từ</th><th class="pe-3">Người ghi</th></tr></thead>
            <tbody>
            @foreach($detail['payments'] as $p)
                <tr>
                    <td class="ps-3">{{ $p->id }}</td>
                    <td class="small">{{ \App\Support\VnDate::show($p->created_at) }}</td>
                    <td>{{ $p->direction === 'out' ? 'Trả NCC' : 'NCC hoàn tiền' }}</td>
                    <td>{{ $methods[$p->method] ?? $p->method }}</td>
                    <td class="text-end">{{ $money((int) $p->amount) }}</td>
                    <td class="small">{{ $p->reference }}</td>
                    <td class="pe-3">{{ $p->actor_name ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</div>
@endsection
