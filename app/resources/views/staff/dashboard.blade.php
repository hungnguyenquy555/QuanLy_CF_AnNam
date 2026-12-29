@extends('layouts.metis')
@section('title', 'Vận hành · '.$shop['shop_name'])
@section('topbar', 'Vận hành')
@include('staff.partials.live-refresh')
@php
    $canHandle = in_array(auth()->user()->role, ['owner', 'manager', 'cashier'], true);
    $money = fn ($amount) => number_format((int) $amount, 0, ',', '.').' ₫';
    $preparing = $tickets->whereIn('status', ['pending', 'preparing'])->groupBy('order_batch_id');
    $ready = $tickets->where('status', 'ready')->groupBy('order_batch_id');
    $busyTables = $board['total'] - $board['counts']['free'] - $board['counts']['inactive'];
    $visibleRequests = $canHandle ? $guestRequests : collect();
    $visibleTakeaways = $canHandle ? $takeaways : collect();
    $visibleOnline = $canHandle ? $onlineBatches : collect();
    $todoCount = $visibleRequests->count() + $batches->count() + $visibleOnline->count() + $ready->count();
    $opensKitchen = \App\Support\StaffMenu::offers(auth()->user(), 'c01.index');
    $opensShift = \App\Support\StaffMenu::offers(auth()->user(), 'b06.index');
@endphp
@section('content')
<x-page-header title="Vận hành" subtitle="Tình trạng bàn và việc cần làm ngay, tự cập nhật.">
    @if($canHandle)<a class="btn btn-primary d-sm-none" href="{{ route('staff.takeaway.new') }}"><i class="bi bi-bag-plus me-1"></i> Đơn mang đi</a>@endif
    @if($opensKitchen)<a class="btn btn-outline-secondary" href="{{ route('c01.index') }}"><i class="bi bi-fire me-1"></i> Màn pha chế</a>@endif
    <button class="btn btn-outline-secondary" type="button" id="sound-toggle"><i class="bi bi-volume-mute me-1"></i> Bật âm báo</button>
</x-page-header>

<div id="live-region">
@if($canHandle && $shift && \Carbon\Carbon::parse($shift->opened_at)->lt(now()->subHours(12)))
<div class="alert alert-warning">Ca #{{ $shift->id }} đã mở hơn 12 giờ. @if($opensShift)<a href="{{ route('b06.index') }}">Kiểm đếm và chốt ca</a>@endif</div>
@endif
@if($canHandle && ! $shift)
<div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
    <span><i class="bi bi-exclamation-triangle me-1"></i><strong>Chưa mở ca bán hàng.</strong> Mở ca và nhập tiền đầu ca trước khi thu tiền.</span>
    @if($opensShift)<a class="btn btn-sm btn-warning" href="{{ route('b06.index') }}">Mở ca</a>@endif
</div>
@endif

<div class="ops-layout">
    {{-- Floor plan --}}
    <section class="ops-panel ops-floor" aria-labelledby="floor-title">
        <header class="ops-panel-head">
            <h2 id="floor-title"><i class="bi bi-grid-3x3-gap"></i>Sơ đồ bàn</h2>
            <span class="ops-panel-meta">{{ $busyTables }}/{{ $board['total'] }} bàn có khách</span>
            <a class="ms-auto small" href="{{ route('staff.floor') }}">Mở toàn màn hình <i class="bi bi-arrows-fullscreen ms-1"></i></a>
        </header>
        <div class="ops-panel-body floor-dense">
            @include('staff.partials.floor-board')
        </div>
    </section>

    {{-- Work queue, most urgent first --}}
    <aside class="ops-panel ops-queue" aria-labelledby="queue-title">
        <header class="ops-panel-head">
            <h2 id="queue-title"><i class="bi bi-list-check"></i>Việc cần làm</h2>
            <span class="queue-total {{ $todoCount ? 'has-work' : '' }}">{{ $todoCount }}</span>
        </header>
        <div class="ops-panel-body queue-body" id="ops-queue-body" data-keep-scroll>
            @if($todoCount === 0 && $preparing->isEmpty() && $visibleTakeaways->isEmpty() && ! ($canHandle && $pendingBookings > 0))
                <div class="queue-clear"><i class="bi bi-check2-circle"></i><strong>Mọi việc đã xong</strong><span>Món mới, khách gọi hay món pha xong sẽ hiện ở đây.</span></div>
            @endif

            @if($visibleRequests->isNotEmpty())
            <section class="queue-group" style="--col-color: var(--status-call)">
                <h3 class="queue-group-head"><span class="dot"></span>Khách đang gọi<span class="count">{{ $visibleRequests->count() }}</span></h3>
                @foreach($visibleRequests as $guestRequest)
                <div class="queue-request" style="--col-color: {{ $guestRequest->type === 'request_bill' ? 'var(--status-bill)' : 'var(--status-call)' }}">
                    <i class="bi {{ $guestRequest->type === 'request_bill' ? 'bi-receipt' : 'bi-bell-fill' }}"></i>
                    <a href="{{ route('staff.table', $guestRequest->cafe_table_id) }}"><strong>{{ $guestRequest->table_name }}</strong> · {{ \App\Http\Controllers\TableController::REQUEST_LABELS[$guestRequest->type] }}<small>{{ \Carbon\Carbon::parse($guestRequest->created_at)->diffForHumans() }}</small></a>
                    <form method="post" action="{{ route('staff.requests.done', $guestRequest->id) }}">@csrf <button class="btn btn-sm btn-light text-nowrap">Đã xử lý</button></form>
                </div>
                @endforeach
            </section>
            @endif

            @if($batches->isNotEmpty())
            <section class="queue-group" style="--col-color: var(--status-new)">
                <h3 class="queue-group-head"><span class="dot"></span>Chờ xác nhận<span class="count">{{ $batches->count() }}</span></h3>
                @foreach($batches as $batch)
                <article class="ops-card">
                    <div class="ops-card-head"><strong>{{ $batch->table_name }}</strong><span class="meta"><i class="bi bi-clock me-1"></i>{{ \Carbon\Carbon::parse($batch->created_at)->format('H:i') }} · #{{ $batch->id }}</span></div>
                    @foreach($batchItems[$batch->id] ?? [] as $item)
                    <div class="ops-line">
                        <div class="ops-dish"><x-dish-thumb :product-id="$item->product_id" size="sm" /><div class="min-w-0">
                            <span class="fw-semibold">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span>
                            @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<span class="detail strong">{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</span>@endif
                            @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<span class="detail">+ {{ $topping['name'] }}</span>@endforeach
                            @if($item->note)<div class="ops-note"><i class="bi bi-chat-left-text me-1"></i>{{ $item->note }}</div>@endif
                        </div></div>
                        <span class="text-nowrap num">{{ $money($item->line_total) }}</span>
                    </div>
                    @endforeach
                    @if($canHandle)
                    <div class="ops-decision">
                        <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#reject-{{ $batch->id }}" aria-expanded="false" aria-controls="reject-{{ $batch->id }}"><i class="bi bi-x-lg me-1"></i>Từ chối</button>
                        <form method="post" action="/staff/batches/{{ $batch->id }}/confirm">@csrf <button class="btn btn-primary w-100" title="Xác nhận và chuyển sang pha chế"><i class="bi bi-check2 me-1"></i>Xác nhận</button></form>
                    </div>
                    <form method="post" action="/staff/batches/{{ $batch->id }}/reject" class="collapse mt-2" id="reject-{{ $batch->id }}">@csrf
                        <div class="input-group input-group-sm">
                            <input class="form-control" name="reason" maxlength="255" placeholder="Lý do từ chối (khách sẽ thấy)" aria-label="Lý do từ chối" required>
                            <button class="btn btn-outline-danger">Gửi</button>
                        </div>
                    </form>
                    @else
                    <p class="small text-muted mb-0 mt-2">Quầy sẽ xác nhận lượt gọi này.</p>
                    @endif
                </article>
                @endforeach
            </section>
            @endif

            @if($visibleOnline->isNotEmpty())
            <section class="queue-group" style="--col-color: var(--status-new)">
                <h3 class="queue-group-head"><span class="dot"></span>Đơn online chờ nhận<span class="count">{{ $visibleOnline->count() }}</span></h3>
                @foreach($visibleOnline as $batch)
                @php $pickupAt = $batch->pickup_at ? \Carbon\Carbon::parse($batch->pickup_at) : null; @endphp
                <article class="ops-card">
                    <div class="ops-card-head"><strong><a href="{{ route('staff.orders.show', $batch->order_id) }}">Mang đi #{{ $batch->pickup_number }} · online</a></strong><span class="meta"><i class="bi bi-clock me-1"></i>{{ $pickupAt ? 'Lấy lúc '.$pickupAt->format($pickupAt->isToday() ? 'H:i' : 'H:i d/m') : 'Chưa hẹn giờ lấy' }}</span></div>
                    @if($pickupAt && $pickupAt->isPast())<p class="small text-danger mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Đã quá giờ khách hẹn lấy món.</p>@endif
                    <p class="small mb-2">{{ $batch->contact_name }}@if($batch->contact_phone) · <a href="{{ \App\Support\Website::telHref($batch->contact_phone) }}">{{ $batch->contact_phone }}</a>@endif · {{ $batch->pay_method === 'transfer' ? 'Chuyển khoản khi lấy' : 'Tiền mặt khi lấy' }}</p>
                    @foreach($batchItems[$batch->id] ?? [] as $item)
                    <div class="ops-line">
                        <div class="ops-dish"><x-dish-thumb :product-id="$item->product_id" size="sm" /><div class="min-w-0">
                            <span class="fw-semibold">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span>
                            @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<span class="detail strong">{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</span>@endif
                            @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<span class="detail">+ {{ $topping['name'] }}</span>@endforeach
                            @if($item->note)<div class="ops-note"><i class="bi bi-chat-left-text me-1"></i>{{ $item->note }}</div>@endif
                        </div></div>
                        <span class="text-nowrap num">{{ $money($item->line_total) }}</span>
                    </div>
                    @endforeach
                    <div class="ops-decision">
                        <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#reject-{{ $batch->id }}" aria-expanded="false" aria-controls="reject-{{ $batch->id }}"><i class="bi bi-x-lg me-1"></i>Từ chối</button>
                        <form method="post" action="/staff/batches/{{ $batch->id }}/confirm">@csrf <button class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i>Nhận đơn</button></form>
                    </div>
                    <form method="post" action="/staff/batches/{{ $batch->id }}/reject" class="collapse mt-2" id="reject-{{ $batch->id }}">@csrf
                        <div class="input-group input-group-sm">
                            <input class="form-control" name="reason" maxlength="255" placeholder="Lý do (khách sẽ thấy)" aria-label="Lý do từ chối" required>
                            <button class="btn btn-outline-danger">Gửi</button>
                        </div>
                    </form>
                </article>
                @endforeach
            </section>
            @endif

            @if($canHandle && $pendingBookings > 0)
            <a class="alert alert-info d-block py-2 small" href="{{ route('c07.index') }}"><i class="bi bi-calendar-check me-1"></i>{{ $pendingBookings }} yêu cầu đặt bàn đang chờ xác nhận</a>
            @endif

            @if($ready->isNotEmpty())
            <section class="queue-group" style="--col-color: var(--status-ready)">
                <h3 class="queue-group-head"><span class="dot"></span>Chờ mang ra<span class="count">{{ $ready->count() }}</span></h3>
                @foreach($ready as $batchId => $lines)
                @php $first = $lines->first(); @endphp
                <article class="ops-card">
                    <div class="ops-card-head"><strong>{{ $first->place }}</strong><span class="meta">{{ $lines->sum('quantity') }} món đã xong</span></div>
                    @foreach($lines as $item)
                    <div class="ops-line align-items-center">
                        <span class="ops-dish"><x-dish-thumb :product-id="$item->product_id" size="sm" /><span class="fw-semibold">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span></span>
                        @if($canHandle)
                        <form method="post" action="/staff/items/{{ $item->id }}/status">@csrf <input type="hidden" name="status" value="served"><button class="btn btn-sm btn-primary text-nowrap"><i class="bi bi-check2-all"></i> {{ $item->channel === 'takeaway' ? 'Giao' : 'Mang ra' }}</button></form>
                        @endif
                    </div>
                    @endforeach
                </article>
                @endforeach
            </section>
            @endif

            @if($preparing->isNotEmpty())
            <section class="queue-group" style="--col-color: var(--status-prep)">
                <h3 class="queue-group-head"><span class="dot"></span>Đang pha<span class="count">{{ $preparing->count() }}</span>@if($opensKitchen)<a class="queue-link" href="{{ route('c01.index') }}">Màn pha chế</a>@endif</h3>
                @foreach($preparing as $batchId => $lines)
                @php $first = $lines->first(); @endphp
                <article class="ops-card is-quiet">
                    <div class="ops-card-head"><strong>{{ $first->place }}</strong><span class="meta"><i class="bi bi-stopwatch me-1"></i><span data-since="{{ \Carbon\Carbon::parse($first->confirmed_at ?? $first->ordered_at)->toIso8601String() }}">{{ (int) \Carbon\Carbon::parse($first->confirmed_at ?? $first->ordered_at)->diffInMinutes(now()) }} phút</span></span></div>
                    @foreach($lines as $item)
                    <div class="ops-line align-items-center">
                        <div class="ops-dish"><x-dish-thumb :product-id="$item->product_id" size="sm" /><div class="min-w-0">
                            <span class="fw-semibold">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span>
                            @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<span class="detail strong">{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</span>@endif
                            @if($item->note)<div class="ops-note">{{ $item->note }}</div>@endif
                        </div></div>
                        <form method="post" action="/staff/items/{{ $item->id }}/status">@csrf
                            @if($item->status === 'pending')
                                <input type="hidden" name="status" value="preparing"><button class="btn btn-sm btn-light text-nowrap"><i class="bi bi-play-fill"></i> Pha</button>
                            @else
                                <input type="hidden" name="status" value="ready"><button class="btn btn-sm btn-success text-nowrap"><i class="bi bi-check2"></i> Xong</button>
                            @endif
                        </form>
                    </div>
                    @endforeach
                </article>
                @endforeach
            </section>
            @endif

            @if($visibleTakeaways->isNotEmpty())
            <section class="queue-group" style="--col-color: var(--brand)">
                <h3 class="queue-group-head"><span class="dot"></span>Đơn mang đi đang mở<span class="count">{{ $visibleTakeaways->count() }}</span></h3>
                @foreach($visibleTakeaways as $takeaway)
                @php $isOnline = ($takeaway->source ?? null) === 'web'; @endphp
                <a class="queue-takeaway" href="{{ route('staff.orders.show', $takeaway->id) }}">
                    <span class="pickup">#{{ $takeaway->pickup_number }}</span>
                    <span class="flex-grow-1 min-w-0"><strong>Mang đi #{{ $takeaway->pickup_number }}{{ $isOnline ? ' · online' : '' }}</strong><small>{{ $isOnline ? $takeaway->contact_name.($takeaway->pickup_at ? ', lấy lúc '.\Carbon\Carbon::parse($takeaway->pickup_at)->format('H:i') : '').' · ' : '' }}{{ $money($takeaway->summary['payable']) }} · {{ $takeaway->open_items->isEmpty() ? 'đã giao hết' : ($takeaway->open_items->contains('ready') ? 'có món sẵn sàng' : 'đang pha') }}</small></span>
                    <span class="badge {{ $takeaway->summary['outstanding'] > 0 ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' }}">{{ $takeaway->summary['outstanding'] > 0 ? 'Chưa thu đủ' : 'Đã thu' }}</span>
                </a>
                @endforeach
            </section>
            @endif
        </div>
    </aside>
</div>
</div>
@endsection
