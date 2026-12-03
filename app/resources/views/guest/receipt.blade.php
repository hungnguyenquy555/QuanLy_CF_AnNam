@extends('layouts.cafe')
@section('title', 'Theo dõi món · An Nam Cafe')
@push('head')<meta http-equiv="refresh" content="8">@endpush
@section('content')
<div class="qr-shell">
    <div class="qr-topbar"><div class="qr-brand"><img class="qr-brand-logo" src="{{ asset('an-nam-logo.svg') }}" alt="" width="42" height="42"><span><strong>An Nam Café</strong><small>Gọi món tại bàn</small></span></div><span class="table-badge">{{ $batch->table_name }}</span></div>
    <div class="qr-container receipt-container">
        <div class="receipt-icon {{ $batch->status==='rejected'?'rejected':'' }}">{{ $batch->status==='rejected'?'!':'✓' }}</div>
        <span class="eyebrow">BƯỚC 03 / 03</span>
        @if($batch->status==='pending')<h1>Đã gửi món thành công</h1><p>Nhân viên đang kiểm tra yêu cầu của bạn. Vui lòng đợi xác nhận trước khi pha chế.</p>
        @elseif($batch->status==='confirmed')<h1>Quán đã nhận món</h1><p>Nhân viên đang chuẩn bị đồ uống. Trạng thái bên dưới sẽ tự cập nhật.</p>
        @else<h1>Yêu cầu chưa được nhận</h1><p>{{ $batch->rejection_reason ?: 'Vui lòng chọn món lại hoặc hỏi nhân viên.' }}</p>@endif
        <div class="status-card">
            <div class="status-head"><div><small>LƯỢT GỌI #{{ $batch->id }}</small><strong>{{ $batch->table_name }}</strong></div><span class="pill {{ $batch->status==='pending'?'pending':($batch->status==='rejected'?'bad':'ready') }}">{{ ['pending'=>'Chờ xác nhận','confirmed'=>'Đã xác nhận','rejected'=>'Đã từ chối'][$batch->status] }}</span></div>
            <div class="status-steps"><div class="done"><span>1</span><strong>Đã gửi yêu cầu</strong></div><div class="{{ $batch->status==='confirmed'?'done':($batch->status==='rejected'?'failed':'') }}"><span>2</span><strong>{{ $batch->status==='rejected'?'Chưa được xác nhận':'Nhân viên xác nhận' }}</strong></div><div class="{{ $items->every(fn($item)=>$item->status==='served') && $batch->status==='confirmed' ? 'done' : '' }}"><span>3</span><strong>Mang món đến bàn</strong></div></div>
        </div>
        <div class="receipt-items"><div class="group-heading"><h2>Món đã chọn</h2><span>{{ $items->sum('quantity') }} món</span></div>
            @foreach($items as $item)
            <div class="receipt-item"><div>
                <strong>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</strong>
                @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)
                    <small>+ {{ $topping['name'] }}</small>
                @endforeach
                @if($item->note)<small>{{ $item->note }}</small>@endif
                <small>{{ ['pending'=>'Chờ pha','preparing'=>'Đang pha','ready'=>'Sẵn sàng','served'=>'Đã giao','cancelled'=>'Đã hủy'][$item->status] ?? $item->status }}</small>
            </div><strong>{{ number_format($item->line_total,0,',','.') }} ₫</strong></div>
            @endforeach
            <div class="receipt-total"><span>Tạm tính</span><strong>{{ number_format($items->sum('line_total'),0,',','.') }} ₫</strong></div>
        </div>
        <p class="receipt-note">Bạn thanh toán tại quầy sau khi dùng món. Trang này tự cập nhật sau mỗi vài giây.</p>
        <a class="qr-primary-link" href="{{ route('qr.menu', $batch->qr_token) }}">{{ $batch->status==='rejected'?'Chọn lại món':'Gọi thêm món' }}</a>
    </div>
</div>
<script>sessionStorage.removeItem('an-nam-cart:{{ $batch->qr_token }}');</script>
@endsection
