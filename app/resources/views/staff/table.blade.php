@extends('layouts.cafe')
@section('title', $table->name.' · An Nam Cafe')
@section('topbar', 'Chi tiết bàn')
@section('content')
<a class="back-link" href="{{ route('staff.dashboard') }}">← Về màn hình quầy</a>
<div class="page-head"><div><span class="eyebrow">{{ $table->area ?: 'KHU VỰC CHUNG' }}</span><h1>{{ $table->name }}</h1><p class="muted">Theo dõi món, trạng thái phục vụ và thanh toán của bàn.</p></div><span class="pill {{ $session ? 'pending' : 'ready' }}">{{ $session ? 'Đang phục vụ' : 'Bàn trống' }}</span></div>
@if(!$session)<div class="empty-state"><span class="empty-mark">▦</span><strong>Bàn đang trống</strong><span>Khách có thể quét QR để gọi món.</span></div>
@else
<div class="metrics">
    <div class="card metric-card"><div><span class="metric-label">Tổng món đã xác nhận</span><span class="metric-value">{{ number_format($total,0,',','.') }} ₫</span></div><span class="metric-icon">▤</span></div>
    <div class="card metric-card"><div><span class="metric-label">Đã thu</span><span class="metric-value">{{ number_format($paid,0,',','.') }} ₫</span></div><span class="metric-icon green">✓</span></div>
    <div class="card metric-card"><div><span class="metric-label">Còn phải thu</span><span class="metric-value">{{ number_format($total-$paid,0,',','.') }} ₫</span></div><span class="metric-icon amber">₫</span></div>
</div>
<section class="section"><div class="section-head"><h2>Chi tiết lượt gọi</h2><span class="muted">{{ $batches->count() }} lượt gọi</span></div>
@foreach($batches as $batch)
<div class="card" style="margin-bottom:12px">
    <div class="row"><strong>Lượt #{{ $batch->id }} · {{ \Carbon\Carbon::parse($batch->created_at)->format('H:i') }}</strong><span class="pill {{ $batch->status==='pending'?'pending':($batch->status==='rejected'?'bad':'ready') }}">{{ ['pending'=>'Chờ xác nhận','confirmed'=>'Đã xác nhận','rejected'=>'Đã từ chối'][$batch->status] }}</span></div>
    @if($batch->status==='confirmed')<a href="{{ route('staff.print-ticket', $batch->id) }}" target="_blank">In phiếu pha chế</a>@endif
    @if($batch->rejection_reason)<p class="muted">{{ $batch->rejection_reason }}</p>@endif
    <ul>@foreach($items[$batch->id] ?? [] as $item)<li>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping) + {{ $topping['name'] }}@endforeach · {{ number_format($item->line_total,0,',','.') }} ₫ — {{ ['pending'=>'Chờ pha','preparing'=>'Đang pha','ready'=>'Sẵn sàng','served'=>'Đã giao','cancelled'=>'Đã hủy'][$item->status] ?? $item->status }}</li>@endforeach</ul>
</div>
@endforeach
</section>
@if($order && in_array(auth()->user()->role,['owner','cashier']))<p><a class="button secondary" href="{{ route('staff.print-receipt', $order->id) }}" target="_blank">In phiếu tạm tính / thanh toán</a></p>@endif
@if(in_array(auth()->user()->role,['owner','cashier']) && $batches->every(fn($batch) => $batch->status === 'rejected'))
<form method="post" action="/staff/tables/{{ $table->id }}/close-empty" class="section">@csrf <button class="secondary">Giải phóng bàn không có món</button></form>
@endif
@if(in_array(auth()->user()->role,['owner','cashier']) && $total-$paid>0)
<section class="section card" style="max-width:560px">
    <h2>Thanh toán tại quầy</h2>
    <p class="muted">Chỉ thu khi toàn bộ món đã giao và không còn lượt chờ xác nhận. Chuyển khoản cần đối chiếu tiền thực nhận.</p>
    <form method="post" action="/staff/orders/{{ $order->id }}/pay" class="stack">
        @csrf
        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
        <label>Phương thức <select name="method" id="method"><option value="cash">Tiền mặt</option><option value="transfer">Chuyển khoản</option></select></label>
        <label>Số tiền còn phải thu (VND) <input type="number" name="amount" value="{{ $total-$paid }}" min="1" required></label>
        <label style="display:flex;align-items:center;gap:8px"><input type="checkbox" name="transfer_verified" value="1"> Tôi đã đối chiếu tiền chuyển khoản thực nhận (chỉ tích khi chuyển khoản)</label>
        <button>Ghi nhận thanh toán & đóng bàn</button>
    </form>
</section>
@endif
@endif
@endsection
