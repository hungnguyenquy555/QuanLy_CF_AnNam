@extends('layouts.cafe')
@section('title', 'Vận hành · An Nam Cafe')
@section('topbar', 'Vận hành')
@push('head')
<script>document.addEventListener('DOMContentLoaded',()=>{let dirty=false;document.addEventListener('input',()=>dirty=true);setInterval(()=>{if(!dirty&&!document.hidden)location.reload()},15000)})</script>
@endpush
@section('content')
<div class="page-head"><div><span class="eyebrow">TỔNG QUAN VẬN HÀNH</span><h1>Quầy & pha chế</h1><p class="muted">Theo dõi yêu cầu mới, tiến độ món và bàn đang phục vụ.</p></div><a class="button secondary" href="{{ route('staff.dashboard') }}">Làm mới</a></div>
<div class="metrics">
    <div class="card metric-card"><div><span class="metric-label">Yêu cầu chờ xác nhận</span><span class="metric-value">{{ $batches->count() }}</span></div><span class="metric-icon amber">◷</span></div>
    <div class="card metric-card"><div><span class="metric-label">Món đang xử lý</span><span class="metric-value">{{ $tickets->count() }}</span></div><span class="metric-icon">▤</span></div>
    <div class="card metric-card"><div><span class="metric-label">Bàn đang phục vụ</span><span class="metric-value">{{ $tables->whereNotNull('session_id')->count() }}</span></div><span class="metric-icon green">▦</span></div>
</div>
@if(in_array(auth()->user()->role, ['owner','cashier']))
<section class="section"><div class="section-head"><h2>Yêu cầu mới <span class="pill pending">{{ $batches->count() }}</span></h2><span class="muted">Kiểm tra bàn có khách trước khi xác nhận</span></div>
@if($batches->isEmpty())<div class="empty-state"><span class="empty-mark">◌</span><strong>Chưa có yêu cầu mới</strong><span>Khi khách gửi món qua QR, yêu cầu sẽ xuất hiện tại đây.</span></div>@else
<div class="grid">@foreach($batches as $batch)
<article class="card request-card">
    <div class="row"><h3 style="margin:0">{{ $batch->table_name }}</h3><span class="pill pending">Chờ xác nhận</span></div>
    <p class="muted">Gửi lúc {{ \Carbon\Carbon::parse($batch->created_at)->format('H:i') }} · Lượt #{{ $batch->id }}</p>
    <ul>@foreach($batchItems[$batch->id] ?? [] as $item)<li><strong>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</strong> · {{ number_format($item->line_total,0,',','.') }} ₫ @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<br><span class="muted">+ {{ $topping['name'] }}</span>@endforeach @if($item->note)<br><span class="muted">Ghi chú: {{ $item->note }}</span>@endif</li>@endforeach</ul>
    <div class="card-actions">
        <form method="post" action="/staff/batches/{{ $batch->id }}/confirm">@csrf <button>Xác nhận & chuyển pha chế</button></form>
        <form method="post" action="/staff/batches/{{ $batch->id }}/reject" class="reject-form">@csrf <input name="reason" maxlength="255" placeholder="Lý do từ chối" aria-label="Lý do từ chối" required><button class="danger">Từ chối</button></form>
    </div>
</article>
@endforeach</div>@endif
</section>
@endif
<section class="section"><div class="section-head"><h2>Đang pha & chờ giao <span class="pill">{{ $tickets->count() }}</span></h2></div>
@if($tickets->isEmpty())<div class="empty-state"><span class="empty-mark">◌</span><strong>Chưa có món cần xử lý</strong><span>Món đã xác nhận sẽ hiển thị theo thứ tự nhận.</span></div>@else
<div class="grid">@foreach($tickets as $item)
<article class="card ticket-card">
    <div class="row"><h3 style="margin:0">{{ $item->table_name }}</h3><span class="pill {{ $item->status==='ready' ? 'ready' : 'pending' }}">{{ ['pending'=>'Chờ pha','preparing'=>'Đang pha','ready'=>'Sẵn sàng'][$item->status] }}</span></div>
    <p><strong>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</strong></p>
    @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<p class="muted">+ {{ $topping['name'] }}</p>@endforeach
    @if($item->note)<p class="notice">Ghi chú: {{ $item->note }}</p>@endif
    <form method="post" action="/staff/items/{{ $item->id }}/status">@csrf
        @if($item->status==='pending')<input type="hidden" name="status" value="preparing"><button>Bắt đầu pha</button>
        @elseif($item->status==='preparing')<input type="hidden" name="status" value="ready"><button>Đã pha xong</button>
        @elseif(in_array(auth()->user()->role,['owner','cashier']))<input type="hidden" name="status" value="served"><button>Đã mang đến bàn</button>
        @endif
    </form>
    <a href="{{ route('staff.print-ticket', $item->order_batch_id) }}" target="_blank">In phiếu pha chế</a>
</article>
@endforeach</div>@endif</section>
<section class="section"><div class="section-head"><h2>Bàn trong quán</h2><span class="muted">{{ $tables->count() }} bàn đang hoạt động</span></div>
@if($tables->isEmpty())<div class="empty-state"><span class="empty-mark">▦</span><strong>Chưa có bàn</strong><span>Chủ quán có thể thêm bàn trong mục Quản trị.</span></div>@else
<div class="grid">@foreach($tables as $table)
<a class="card table-card" href="{{ route('staff.table',$table->id) }}"><div class="row"><h3 style="margin:0">{{ $table->name }}</h3><span class="pill {{ $table->session_id ? 'pending' : 'ready' }}">{{ $table->session_id ? 'Đang dùng' : 'Trống' }}</span></div>@if($table->area)<p class="muted">{{ $table->area }}</p>@endif</a>
@endforeach</div>@endif
</section>
@endsection
