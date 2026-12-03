@extends('layouts.metis')
@section('title', 'Vận hành · '.$shop['shop_name'])
@section('topbar', 'Vận hành')
@include('staff.partials.live-refresh')
@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Quầy & pha chế</h1>
        <p class="text-muted mb-0">Theo dõi yêu cầu mới, tiến độ món và bàn đang phục vụ · tự cập nhật khi có thay đổi.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @if(in_array(auth()->user()->role, ['owner','cashier']))
            <a class="btn btn-primary" href="{{ route('staff.takeaway.new') }}"><i class="bi bi-bag-plus me-1"></i> Đơn mang đi</a>
        @endif
        <a class="btn btn-outline-secondary" href="{{ route('staff.kitchen') }}"><i class="bi bi-fire me-1"></i> Màn pha chế</a>
        <button class="btn btn-outline-secondary" type="button" id="sound-toggle"><i class="bi bi-volume-mute me-1"></i> Bật âm báo</button>
    </div>
</div>

<div id="live-region">

@if(in_array(auth()->user()->role, ['owner','cashier']) && ! $shift)
<div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-exclamation-triangle me-1"></i><strong>Chưa mở ca bán hàng.</strong> Hãy mở ca và nhập tiền đầu ca trước khi thu tiền.</span>
    <a class="btn btn-sm btn-warning" href="{{ route('staff.shift') }}">Mở ca</a>
</div>
@endif

<div class="row g-3 g-lg-4 mb-4">
    <div class="col-sm-6 col-xl-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-hourglass-split"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">Yêu cầu chờ xác nhận</p><div class="h3 mb-0">{{ $batches->count() }}</div></div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-cup-hot"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">Món đang xử lý</p><div class="h3 mb-0">{{ $tickets->count() }}</div></div>
        </div></div>
    </div>
    <div class="col-sm-6 col-xl-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon bg-success bg-opacity-10 text-success"><i class="bi bi-grid-3x3-gap"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">Bàn đang phục vụ</p><div class="h3 mb-0">{{ $board['total'] - $board['counts']['free'] - $board['counts']['inactive'] }}</div></div>
        </div></div>
    </div>
</div>

@if(in_array(auth()->user()->role, ['owner','cashier']) && $guestRequests->isNotEmpty())
<section class="mb-4">
    <h2 class="h5 mb-3">Khách đang gọi <span class="badge text-bg-danger ms-1">{{ $guestRequests->count() }}</span></h2>
    <div class="row g-2">
        @foreach($guestRequests as $guestRequest)
        <div class="col-md-6 col-xl-4">
            <div class="alert {{ $guestRequest->type === 'request_bill' ? 'alert-info' : 'alert-warning' }} d-flex justify-content-between align-items-center gap-2 mb-0">
                <a class="text-reset text-decoration-none" href="{{ route('staff.table', $guestRequest->cafe_table_id) }}">
                    <i class="bi {{ $guestRequest->type === 'request_bill' ? 'bi-receipt' : 'bi-bell' }} me-1"></i><strong>{{ $guestRequest->table_name }}</strong> · {{ \App\Http\Controllers\TableController::REQUEST_LABELS[$guestRequest->type] }}
                    <small class="d-block text-muted">{{ \Carbon\Carbon::parse($guestRequest->created_at)->diffForHumans() }}</small>
                </a>
                <form method="post" action="{{ route('staff.requests.done', $guestRequest->id) }}">@csrf <button class="btn btn-sm btn-outline-dark text-nowrap">Đã xử lý</button></form>
            </div>
        </div>
        @endforeach
    </div>
</section>
@endif

@if(in_array(auth()->user()->role, ['owner','cashier']))
<section class="mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">Yêu cầu mới <span class="badge text-bg-warning ms-1">{{ $batches->count() }}</span></h2>
        <small class="text-muted">Kiểm tra bàn có khách trước khi xác nhận</small>
    </div>
    @if($batches->isEmpty())
        <div class="empty-state"><i class="bi bi-inbox"></i><strong>Chưa có yêu cầu mới</strong><span>Khi khách gửi món qua QR, yêu cầu sẽ xuất hiện tại đây.</span></div>
    @else
    <div class="row g-3">
        @foreach($batches as $batch)
        <div class="col-md-6 col-xxl-4">
            <article class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h3 class="h6 mb-0">{{ $batch->table_name }}</h3>
                    <span class="badge bg-warning-subtle text-warning-emphasis">Chờ xác nhận</span>
                </div>
                <div class="card-body d-flex flex-column">
                    <p class="text-muted small mb-2"><i class="bi bi-clock me-1"></i>Gửi lúc {{ \Carbon\Carbon::parse($batch->created_at)->format('H:i') }} · Lượt #{{ $batch->id }}</p>
                    <ul class="list-group list-group-flush mb-3">
                        @foreach($batchItems[$batch->id] ?? [] as $item)
                        <li class="list-group-item px-0">
                            <div class="d-flex justify-content-between gap-2">
                                <strong>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</strong>
                                <span class="text-nowrap">{{ number_format($item->line_total,0,',','.') }} ₫</span>
                            </div>
                            @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<div class="small text-muted">+ {{ $topping['name'] }}</div>@endforeach
                            @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<div class="small fw-semibold">{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</div>@endif
                            @if($item->note)<div class="small text-muted"><i class="bi bi-chat-left-text me-1"></i>Ghi chú: {{ $item->note }}</div>@endif
                        </li>
                        @endforeach
                    </ul>
                    <div class="mt-auto d-grid gap-2">
                        <form method="post" action="/staff/batches/{{ $batch->id }}/confirm">@csrf <button class="btn btn-primary w-100"><i class="bi bi-check2-circle me-1"></i> Xác nhận & chuyển pha chế</button></form>
                        <form method="post" action="/staff/batches/{{ $batch->id }}/reject" class="input-group">@csrf
                            <input class="form-control" name="reason" maxlength="255" placeholder="Lý do từ chối" aria-label="Lý do từ chối" required>
                            <button class="btn btn-outline-danger">Từ chối</button>
                        </form>
                    </div>
                </div>
            </article>
        </div>
        @endforeach
    </div>
    @endif
</section>
@endif

<section class="mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">Đang pha & chờ giao <span class="badge text-bg-primary ms-1">{{ $tickets->count() }}</span></h2>
    </div>
    @if($tickets->isEmpty())
        <div class="empty-state"><i class="bi bi-cup"></i><strong>Chưa có món cần xử lý</strong><span>Món đã xác nhận sẽ hiển thị theo thứ tự nhận.</span></div>
    @else
    <div class="row g-3">
        @foreach($tickets as $item)
        @php
            $ticketStatus = ['pending'=>'Chờ pha','preparing'=>'Đang pha','ready'=>'Sẵn sàng'][$item->status];
            $ticketBadge = ['pending'=>'bg-secondary-subtle text-secondary-emphasis','preparing'=>'bg-warning-subtle text-warning-emphasis','ready'=>'bg-success-subtle text-success-emphasis'][$item->status];
        @endphp
        <div class="col-sm-6 col-xl-4 col-xxl-3">
            <article class="card h-100">
                <div class="card-body d-flex flex-column gap-2">
                    <div class="d-flex justify-content-between align-items-center">
                        <h3 class="h6 mb-0">{{ $item->place }}</h3>
                        <span class="badge {{ $ticketBadge }}">{{ $ticketStatus }}</span>
                    </div>
                    <p class="mb-0 fw-semibold">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</p>
                    @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<p class="mb-0 small text-muted">+ {{ $topping['name'] }}</p>@endforeach
                    @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<p class="mb-0 small fw-semibold">{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</p>@endif
                    @if($item->note)<div class="alert alert-info py-2 px-3 small mb-0">Ghi chú: {{ $item->note }}</div>@endif
                    <div class="mt-auto pt-2 d-flex flex-wrap align-items-center gap-2">
                        <form method="post" action="/staff/items/{{ $item->id }}/status">@csrf
                            @if($item->status==='pending')<input type="hidden" name="status" value="preparing"><button class="btn btn-primary btn-sm"><i class="bi bi-play-fill"></i> Bắt đầu pha</button>
                            @elseif($item->status==='preparing')<input type="hidden" name="status" value="ready"><button class="btn btn-success btn-sm"><i class="bi bi-check2"></i> Đã pha xong</button>
                            @elseif(in_array(auth()->user()->role,['owner','cashier']))<input type="hidden" name="status" value="served"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-truck"></i> {{ $item->channel === 'takeaway' ? 'Đã giao khách' : 'Đã mang đến bàn' }}</button>
                            @endif
                        </form>
                        <a class="btn btn-link btn-sm ms-auto" href="{{ route('staff.print-ticket', $item->order_batch_id) }}" target="_blank"><i class="bi bi-printer"></i> In phiếu pha chế</a>
                    </div>
                </div>
            </article>
        </div>
        @endforeach
    </div>
    @endif
</section>

@if(in_array(auth()->user()->role, ['owner','cashier']) && $takeaways->isNotEmpty())
<section class="mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">Đơn mang đi đang mở <span class="badge text-bg-info ms-1">{{ $takeaways->count() }}</span></h2>
    </div>
    <div class="row g-3">
        @foreach($takeaways as $takeaway)
        <div class="col-6 col-md-4 col-xl-3 col-xxl-2">
            <a class="card table-tile h-100 text-decoration-none" href="{{ route('staff.orders.show', $takeaway->id) }}">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <h3 class="h5 mb-1 text-body">#{{ $takeaway->pickup_number }}</h3>
                        <span class="badge {{ $takeaway->summary['outstanding'] > 0 ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' }}">{{ $takeaway->summary['outstanding'] > 0 ? 'Chưa thu đủ' : 'Đã thu' }}</span>
                    </div>
                    <small class="text-muted d-block">{{ number_format($takeaway->summary['payable'],0,',','.') }} ₫</small>
                    <small class="{{ $takeaway->open_items->contains('ready') ? 'text-success fw-semibold' : 'text-muted' }}">
                        {{ $takeaway->open_items->isEmpty() ? 'Đã giao hết món' : ($takeaway->open_items->contains('ready') ? 'Có món sẵn sàng' : 'Đang pha') }}
                    </small>
                </div>
            </a>
        </div>
        @endforeach
    </div>
</section>
@endif

<section>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">Sơ đồ bàn</h2>
        <a class="small" href="{{ route('staff.floor') }}">Mở toàn màn hình <i class="bi bi-arrows-fullscreen ms-1"></i></a>
    </div>
    @include('staff.partials.floor-board')
</section>
</div>
@endsection
