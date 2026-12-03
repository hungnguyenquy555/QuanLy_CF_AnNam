@extends('layouts.metis')
@section('title', 'Màn pha chế · '.$shop['shop_name'])
@section('topbar', 'Màn pha chế')
@include('staff.partials.live-refresh')
@section('content')
@php
    $statusLabels = ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Sẵn sàng'];
    $statusBadges = ['pending' => 'bg-secondary-subtle text-secondary-emphasis', 'preparing' => 'bg-warning-subtle text-warning-emphasis', 'ready' => 'bg-success-subtle text-success-emphasis'];
    $canServe = in_array(auth()->user()->role, ['owner', 'cashier'], true);
@endphp
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Màn pha chế</h1>
        <p class="text-muted mb-0">Món đã xác nhận theo thứ tự nhận · tự cập nhật, viền đỏ khi chờ quá {{ $warnMinutes }} phút.</p>
    </div>
    <button class="btn btn-outline-secondary" type="button" id="sound-toggle"><i class="bi bi-volume-mute me-1"></i> Bật âm báo</button>
</div>

<div id="live-region" data-warn="{{ $warnMinutes }}">
    @php
        $allItems = $tickets->flatMap(fn ($ticket) => $ticket->items);
    @endphp
    <div class="d-flex flex-wrap gap-2 mb-3">
        @foreach($statusLabels as $status => $label)
            <span class="badge fs-6 {{ $statusBadges[$status] }}">{{ $label }}: {{ $allItems->where('status', $status)->sum('quantity') }}</span>
        @endforeach
    </div>

    @if($cancelled->isNotEmpty())
    <div class="alert alert-danger">
        <strong><i class="bi bi-x-octagon me-1"></i>Món vừa bị hủy — dừng pha nếu đang làm:</strong>
        <ul class="mb-0 mt-1">
            @foreach($cancelled as $item)
                <li><strong>{{ $item->place }}</strong> · {{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif
                    <small class="text-danger-emphasis">· {{ \Carbon\Carbon::parse($item->cancelled_at)->format('H:i') }}@if($item->cancel_reason) · {{ $item->cancel_reason }}@endif</small></li>
            @endforeach
        </ul>
    </div>
    @endif

    @if($tickets->isEmpty())
        <div class="empty-state"><i class="bi bi-cup"></i><strong>Không có món cần pha</strong><span>Món mới được xác nhận sẽ tự xuất hiện ở đây.</span></div>
    @else
    <div class="row g-3">
        @foreach($tickets as $ticket)
        @php
            $waitMinutes = (int) floor(\Carbon\Carbon::parse($ticket->confirmed_at)->diffInMinutes(now()));
            $allReady = $ticket->items->every(fn ($item) => $item->status === 'ready');
        @endphp
        <div class="col-md-6 col-xl-4 col-xxl-3">
            <article class="card h-100 {{ $waitMinutes >= $warnMinutes && ! $allReady ? 'ticket-late' : '' }}" data-ticket data-done="{{ $allReady ? 1 : 0 }}">
                <div class="card-header d-flex justify-content-between align-items-center gap-2">
                    <div>
                        <h2 class="h5 mb-0">{{ $ticket->place }}</h2>
                        <small class="text-muted">Lượt #{{ $ticket->batch_id }}</small>
                    </div>
                    <div class="text-end">
                        @if($ticket->is_add_on)<span class="badge text-bg-warning">Gọi thêm</span>@endif
                        @if($ticket->channel === 'takeaway')<span class="badge text-bg-info">Mang đi</span>@endif
                        <div class="small text-muted ticket-wait"><i class="bi bi-stopwatch me-1"></i><span data-since="{{ \Carbon\Carbon::parse($ticket->confirmed_at)->toIso8601String() }}">{{ $waitMinutes }} phút</span></div>
                    </div>
                </div>
                <ul class="list-group list-group-flush">
                    @foreach($ticket->items as $item)
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <div class="fw-semibold fs-6">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</div>
                                @foreach(json_decode($item->options_snapshot ?? '[]', true) ?: [] as $option)<span class="badge bg-dark-subtle text-dark-emphasis me-1">{{ $option['value'] ?? '' }}</span>@endforeach
                                @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<div class="small text-muted">+ {{ $topping['name'] }}</div>@endforeach
                                @if($item->note)<div class="small fw-semibold text-danger-emphasis"><i class="bi bi-chat-left-text me-1"></i>{{ $item->note }}</div>@endif
                            </div>
                            <span class="badge {{ $statusBadges[$item->status] }}">{{ $statusLabels[$item->status] }}</span>
                        </div>
                        <form method="post" action="/staff/items/{{ $item->id }}/status" class="mt-2">@csrf
                            @if($item->status === 'pending')<input type="hidden" name="status" value="preparing"><button class="btn btn-primary btn-sm"><i class="bi bi-play-fill"></i> Bắt đầu pha</button>
                            @elseif($item->status === 'preparing')<input type="hidden" name="status" value="ready"><button class="btn btn-success btn-sm"><i class="bi bi-check2"></i> Đã pha xong</button>
                            @elseif($canServe)<input type="hidden" name="status" value="served"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-truck"></i> {{ $ticket->channel === 'takeaway' ? 'Đã giao khách' : 'Đã mang đến bàn' }}</button>
                            @else<small class="text-success"><i class="bi bi-bell me-1"></i>Chờ thu ngân giao</small>
                            @endif
                        </form>
                    </li>
                    @endforeach
                </ul>
                <div class="card-footer d-flex flex-wrap gap-2">
                    @if($ticket->items->contains('status', 'pending'))
                        <form method="post" action="{{ route('staff.batches.advance', $ticket->batch_id) }}">@csrf<input type="hidden" name="status" value="preparing"><button class="btn btn-sm btn-outline-primary">Bắt đầu cả lượt</button></form>
                    @elseif($ticket->items->contains('status', 'preparing'))
                        <form method="post" action="{{ route('staff.batches.advance', $ticket->batch_id) }}">@csrf<input type="hidden" name="status" value="ready"><button class="btn btn-sm btn-outline-success">Xong cả lượt</button></form>
                    @endif
                    <a class="btn btn-sm btn-link ms-auto" href="{{ route('staff.print-ticket', $ticket->batch_id) }}" target="_blank"><i class="bi bi-printer"></i> In phiếu</a>
                </div>
            </article>
        </div>
        @endforeach
    </div>
    @endif
</div>
@endsection
