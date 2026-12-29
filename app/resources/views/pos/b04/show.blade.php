@extends('layouts.metis')
@section('title', 'Thanh toán '.$place.' · '.$shop['shop_name'])
@section('topbar', 'Thanh toán')

@php
    $money = fn ($v) => number_format((int) $v, 0, ',', '.').' ₫';
    $time = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y H:i') : '—';
    $orderStatusLabels = ['open' => 'Đang xử lý', 'completed' => 'Đã hoàn tất', 'cancelled' => 'Đã hủy'];
@endphp

@section('content')
<x-page-header :title="$place" :subtitle="'Đơn '.($order->order_code ?: '#'.$order->id).' · '.($orderStatusLabels[$order->status] ?? $order->status).' · tạo lúc '.$time($order->created_at)">
</x-page-header>

@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3"><div class="card-header">Món đã gọi</div>
            <ul class="list-group list-group-flush">
            @forelse($lines as $line)
                <li class="list-group-item small d-flex justify-content-between gap-3"><span>{{ $line->quantity }} × {{ $line->name_snapshot }}</span><span class="text-nowrap">{{ $money($line->line_total) }}</span></li>
            @empty
                <li class="list-group-item small text-muted">Chưa có món nào được xác nhận.</li>
            @endforelse
            </ul>
        </div>

        <div class="card mb-3"><div class="card-body">
            <dl class="row small mb-0">
                <dt class="col-7">Tiền món</dt><dd class="col-5 text-end">{{ $money($summary['subtotal']) }}</dd>
                <dt class="col-7">Giảm giá @if($order->discount_reason)<small class="text-muted">· {{ $order->discount_reason }}</small>@endif</dt><dd class="col-5 text-end">−{{ $money($summary['discount']) }}</dd>
                <dt class="col-7">Phụ thu</dt><dd class="col-5 text-end">{{ $money($summary['surcharge']) }}</dd>
                <dt class="col-7">Phí giao hàng</dt><dd class="col-5 text-end">{{ $money($summary['delivery_fee']) }}</dd>
                <dt class="col-7 fw-bold">Phải trả</dt><dd class="col-5 text-end fw-bold">{{ $money($summary['payable']) }}</dd>
                <dt class="col-7">Đã thu (đã trừ tiền hoàn)</dt><dd class="col-5 text-end">{{ $money($summary['net_paid']) }}</dd>
                <dt class="col-7 fw-bold">Còn phải thu</dt><dd class="col-5 text-end fw-bold">{{ $money($summary['outstanding']) }}</dd>
            </dl>
        </div></div>

        <div class="card mb-3"><div class="card-header">Lịch sử thanh toán</div>
            <div class="table-responsive"><table class="table table-sm mb-0">
                <thead><tr><th>Thời gian</th><th>Cách trả</th><th class="text-end">Số tiền</th><th>Trạng thái</th><th>Người thu</th></tr></thead>
                <tbody>
                @forelse($payments as $payment)
                    <tr>
                        <td class="text-nowrap">{{ $time($payment->created_at) }}</td>
                        <td>{{ $methodLabels[$payment->method] ?? $payment->method }}@if($payment->bank_transaction_id ?? $payment->reference)<small class="d-block text-muted">Mã {{ $payment->bank_transaction_id ?? $payment->reference }}</small>@endif</td>
                        <td class="text-end">{{ $money($payment->amount) }}@if($payment->change_given) <small class="text-muted">(thối {{ $money($payment->change_given) }})</small>@endif</td>
                        <td>{{ $statusLabels[$payment->status] ?? $payment->status }}@if($payment->reconcile_status === 'mismatch') · <span class="text-danger">Lệch tiền</span>@endif</td>
                        <td>{{ $payment->user_name }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-muted">Chưa thu lần nào.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>

        <div class="card"><div class="card-header">Hoàn tiền</div>
            <ul class="list-group list-group-flush">
            @forelse($refunds as $refund)
                <li class="list-group-item small">{{ $time($refund->created_at) }} · {{ $methodLabels[$refund->method] ?? $refund->method }} · {{ $money($refund->amount) }} · {{ $refund->reason }} · {{ $refund->user_name }}</li>
            @empty
                <li class="list-group-item small text-muted">Chưa hoàn tiền lần nào.</li>
            @endforelse
            </ul>
        </div>
    </div>

    <div class="col-lg-5">
        @if($canPay && $order->status === 'open')
        <div class="card mb-3"><div class="card-header">Thu tiền mặt / thẻ</div><div class="card-body">
            <form method="post" action="{{ route('b04.collect', $order->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-6"><label class="form-label small" for="pay-method">Phương thức</label>
                    <select class="form-select form-select-sm" id="pay-method" name="method"><option value="cash">Tiền mặt</option><option value="card">Thẻ</option></select></div>
                <div class="col-6"><label class="form-label small" for="pay-amount">Số tiền thu</label><input class="form-control form-control-sm" id="pay-amount" name="amount" type="number" min="1" value="{{ $summary['outstanding'] }}"></div>
                <div class="col-6"><label class="form-label small" for="pay-tendered">Khách đưa</label><input class="form-control form-control-sm" id="pay-tendered" name="tendered" type="number" min="0"></div>
                <div class="col-6"><label class="form-label small" for="pay-ref">Mã chuẩn chi (thẻ)</label><input class="form-control form-control-sm" id="pay-ref" name="reference" maxlength="60"></div>
                <div class="col-12"><button class="btn btn-primary btn-sm">Thu tiền</button></div>
            </form>
        </div></div>

        <div class="card mb-3"><div class="card-header">Chuyển khoản / ví điện tử</div><div class="card-body">
            <form method="post" action="{{ route('b04.attempts.store', $order->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-6"><select class="form-select form-select-sm" name="method" aria-label="Phương thức"><option value="transfer">Chuyển khoản</option><option value="ewallet">Ví điện tử</option></select></div>
                <div class="col-6"><input class="form-control form-control-sm" name="amount" type="number" min="1" value="{{ $summary['outstanding'] }}" aria-label="Số tiền"></div>
                <div class="col-12"><button class="btn btn-outline-primary btn-sm">Chờ khách chuyển khoản</button></div>
            </form>
            @foreach($payments->where('status', 'pending') as $pending)
                <form method="post" action="{{ route('b04.attempts.confirm', [$order->id, $pending->id]) }}" class="row g-2 mt-2 border-top pt-2">
                    @csrf
                    <p class="small mb-0 col-12">Giao dịch #{{ $pending->id }} · {{ $money($pending->amount) }}</p>
                    <div class="col-6"><input class="form-control form-control-sm" name="reference" maxlength="80" placeholder="Mã giao dịch ngân hàng" required></div>
                    <div class="col-6"><input class="form-control form-control-sm" name="received_amount" type="number" min="0" placeholder="Tiền thực nhận" required></div>
                    <div class="col-12"><button class="btn btn-success btn-sm">Xác nhận đã nhận tiền</button></div>
                </form>
            @endforeach
        </div></div>
        @endif

        @if($canPay && $order->status === 'open' && ($summary['subtotal'] > 0 || $order->voucher_id))
        <div class="card mb-3"><div class="card-header">Voucher</div><div class="card-body">@include('pos.b04.voucher')</div></div>
        @endif

        @if($canDiscount && $order->status === 'open')
        <div class="card mb-3"><div class="card-header">Giảm giá</div><div class="card-body">
            @if($order->voucher_id)
            <p class="small text-muted mb-0">Đơn đang dùng voucher {{ $order->voucher_code }}. Gỡ mã trước khi giảm giá tay.</p>
            @else
            <form method="post" action="{{ route('b04.discount', $order->id) }}" class="row g-2">
                @csrf
                <div class="col-4"><select class="form-select form-select-sm" name="type" aria-label="Loại giảm"><option value="percent">%</option><option value="amount">₫</option></select></div>
                <div class="col-8"><input class="form-control form-control-sm" name="value" type="number" min="0" aria-label="Giá trị" required></div>
                <div class="col-12"><input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do giảm giá"></div>
                <div class="col-12"><button class="btn btn-outline-secondary btn-sm">Áp dụng</button></div>
            </form>
            @endif
        </div></div>
        @endif

        @if($canRefund && $summary['net_paid'] > 0)
        <div class="card"><div class="card-header">Hoàn tiền</div><div class="card-body">
            <form method="post" action="{{ route('b04.refund', $order->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-6"><select class="form-select form-select-sm" name="method" aria-label="Phương thức hoàn">@foreach($methodLabels as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></div>
                <div class="col-6"><input class="form-control form-control-sm" name="amount" type="number" min="1" aria-label="Số tiền hoàn" required></div>
                <div class="col-12"><input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do hoàn tiền" required></div>
                <div class="col-12"><button class="btn btn-outline-danger btn-sm">Hoàn tiền</button></div>
            </form>
        </div></div>
        @endif
    </div>
</div>
@endsection
