@extends('layouts.metis')
@section('title', 'Màn pha chế · '.$shop['shop_name'])
@section('topbar', 'Màn pha chế')
@include('staff.partials.live-refresh')
@section('content')
@php
    $statusLabels = ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Sẵn sàng'];
    $canServe = in_array(auth()->user()->role, ['owner', 'cashier'], true);
@endphp
<div class="kds-screen" id="kds-screen">
<header class="kds-bar">
    <div class="kds-bar-title">
        <h1><i class="bi bi-cup-hot"></i> Màn pha chế</h1>
        <span>Cũ nhất ở đầu · phiếu chuyển vàng khi chờ {{ (int) ceil($warnMinutes / 2) }} phút, đỏ khi quá {{ $warnMinutes }} phút</span>
    </div>
    <div class="kds-channel" role="group" aria-label="Lọc theo kênh">
        <button type="button" data-kds-channel="all">Tất cả</button>
        <button type="button" data-kds-channel="dine_in"><i class="bi bi-grid-3x3-gap"></i> Tại bàn</button>
        <button type="button" data-kds-channel="takeaway"><i class="bi bi-bag"></i> Mang đi</button>
    </div>
    <div class="kds-bar-actions">
        <button class="btn btn-outline-secondary" type="button" id="sound-toggle"><i class="bi bi-volume-mute me-1"></i> Bật âm báo</button>
        <button class="btn btn-outline-secondary" type="button" id="kds-fullscreen" title="Toàn màn hình"><i class="bi bi-arrows-fullscreen"></i><span class="d-none d-xl-inline ms-1">Toàn màn hình</span></button>
    </div>
</header>

<div id="live-region" data-warn="{{ $warnMinutes }}">
    @php
        $allItems = $tickets->flatMap(fn ($ticket) => $ticket->items);
        [$waiting, $working] = $tickets->partition(fn ($ticket) => $ticket->items->every(fn ($item) => $item->status === 'ready'))->map->values();
        $toMake = $allItems->whereIn('status', ['pending', 'preparing'])
            ->groupBy(fn ($item) => $item->product_id.'|'.$item->size_name_snapshot)
            ->map(fn ($group) => (object) [
                'product_id' => $group->first()->product_id,
                'name' => $group->first()->name_snapshot,
                'size' => $group->first()->size_name_snapshot,
                'pending' => $group->where('status', 'pending')->sum('quantity'),
                'preparing' => $group->where('status', 'preparing')->sum('quantity'),
            ])
            ->sortByDesc(fn ($line) => $line->pending + $line->preparing)->values();
        $oldest = $working->map(fn ($ticket) => (int) floor(\Carbon\Carbon::parse($ticket->confirmed_at)->diffInMinutes(now())))->max() ?? 0;
        $ageOf = fn (int $minutes) => $minutes >= $warnMinutes ? 'late' : ($minutes >= (int) ceil($warnMinutes / 2) ? 'warn' : 'ok');
        $counts = collect($statusLabels)->map(fn ($label, $status) => $allItems->where('status', $status)->sum('quantity'));
    @endphp

    <div class="kds-kpis">
        <div class="kds-kpi" title="Chờ pha: {{ $counts['pending'] }}"><span class="kds-kpi-label"><span class="dot is-pending"></span>Chờ pha</span><strong>{{ $counts['pending'] }}</strong><small>ly / món</small></div>
        <div class="kds-kpi" title="Đang pha: {{ $counts['preparing'] }}"><span class="kds-kpi-label"><span class="dot is-preparing"></span>Đang pha</span><strong>{{ $counts['preparing'] }}</strong><small>ly / món</small></div>
        <div class="kds-kpi" title="Sẵn sàng: {{ $counts['ready'] }}"><span class="kds-kpi-label"><span class="dot is-ready"></span>Chờ mang ra</span><strong>{{ $counts['ready'] }}</strong><small>ly / món</small></div>
        <div class="kds-kpi is-{{ $working->isEmpty() ? 'ok' : $ageOf($oldest) }}"><span class="kds-kpi-label"><i class="bi bi-stopwatch"></i> Chờ lâu nhất</span><strong>{{ $working->isEmpty() ? '—' : $oldest.' phút' }}</strong><small>{{ $working->count() }} phiếu đang làm</small></div>
    </div>

    @if($cancelled->isNotEmpty())
    <div class="kds-cancelled" role="alert">
        <strong><i class="bi bi-x-octagon me-1"></i>Món vừa bị hủy — dừng pha nếu đang làm</strong>
        <ul>
            @foreach($cancelled as $item)
                <li>
                    <x-dish-thumb :product-id="$item->product_id" size="sm" />
                    <span><strong>{{ $item->quantity }} × {{ $item->name_snapshot }}</strong>@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif
                        <small>{{ $item->place }} · {{ \Carbon\Carbon::parse($item->cancelled_at)->format('H:i') }}@if($item->cancel_reason) · {{ $item->cancel_reason }}@endif</small></span>
                </li>
            @endforeach
        </ul>
    </div>
    @endif

    @if($tickets->isEmpty())
        <div class="kds-idle"><i class="bi bi-cup-hot"></i><strong>Không có món cần pha</strong><span>Món mới được xác nhận sẽ tự hiện ở đây, kèm âm báo nếu bạn bật.</span></div>
    @else
    <div class="kds-layout">
        <div class="kds-main">
            @if($working->isEmpty())
                <div class="kds-idle compact"><i class="bi bi-check2-circle"></i><strong>Đã pha xong hết</strong><span>Chỉ còn món chờ mang ra bên dưới.</span></div>
            @else
            <div class="kds-grid">
                @foreach($working as $ticket)
                @php
                    $waitMinutes = (int) floor(\Carbon\Carbon::parse($ticket->confirmed_at)->diffInMinutes(now()));
                    $age = $ageOf($waitMinutes);
                    $doneCount = $ticket->items->where('status', 'ready')->count();
                @endphp
                <article class="kds-ticket age-{{ $age }} {{ $age === 'late' ? 'ticket-late' : '' }}" data-ticket data-done="0" data-channel="{{ $ticket->channel }}">
                    <header class="kds-head">
                        <div class="kds-head-text">
                            <h2>{{ $ticket->place }}</h2>
                            <small>Lượt #{{ $ticket->batch_id }} · nhận {{ \Carbon\Carbon::parse($ticket->confirmed_at)->format('H:i') }}
                                @if($ticket->is_add_on)<span class="kds-tag">Gọi thêm</span>@endif
                                @if($ticket->channel === 'takeaway')<span class="kds-tag is-takeaway">Mang đi</span>@endif
                            </small>
                        </div>
                        <span class="kds-clock" data-kds-clock="{{ \Carbon\Carbon::parse($ticket->confirmed_at)->toIso8601String() }}" title="Thời gian chờ">{{ $waitMinutes }}:00</span>
                    </header>
                    <div class="kds-progress" aria-label="{{ $doneCount }}/{{ $ticket->items->count() }} món đã xong">
                        @foreach($ticket->items as $item)<span class="dot is-{{ $item->status }}"></span>@endforeach
                        <span class="kds-progress-text">{{ $doneCount }}/{{ $ticket->items->count() }} món xong</span>
                    </div>
                    <ul class="kds-items">
                        @foreach($ticket->items as $item)
                        @php $optionLabel = \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null); $toppings = json_decode($item->toppings_snapshot ?? '[]', true) ?: []; @endphp
                        <li class="kds-item is-{{ $item->status }}">
                            <x-dish-thumb :product-id="$item->product_id" size="lg" />
                            <div class="kds-item-text">
                                <strong><span class="kds-qty">{{ $item->quantity }}×</span> {{ $item->name_snapshot }}</strong>
                                @if($item->size_name_snapshot || $optionLabel || $toppings)
                                <span class="kds-mods">
                                    @if($item->size_name_snapshot)<span class="kds-mod is-size">Size {{ $item->size_name_snapshot }}</span>@endif
                                    @if($optionLabel)<span class="kds-mod">{{ $optionLabel }}</span>@endif
                                    @foreach($toppings as $topping)<span class="kds-mod is-topping">+ {{ $topping['name'] }}</span>@endforeach
                                </span>
                                @endif
                                @if($item->note)<span class="kds-note"><i class="bi bi-chat-left-text-fill me-1"></i>{{ $item->note }}</span>@endif
                            </div>
                            <form method="post" action="/staff/items/{{ $item->id }}/status" class="kds-item-action">@csrf
                                @if($item->status === 'pending')<input type="hidden" name="status" value="preparing"><button class="kds-step is-start" title="Bắt đầu pha"><i class="bi bi-play-fill"></i><span>Pha</span></button>
                                @elseif($item->status === 'preparing')<input type="hidden" name="status" value="ready"><button class="kds-step is-finish" title="Đã pha xong"><i class="bi bi-check-lg"></i><span>Xong</span></button>
                                @elseif($canServe)<input type="hidden" name="status" value="served"><button class="kds-step is-serve" title="{{ $ticket->channel === 'takeaway' ? 'Đã giao khách' : 'Đã mang đến bàn' }}"><i class="bi bi-box-arrow-right"></i><span>Mang ra</span></button>
                                @else<span class="kds-step is-done" title="Chờ thu ngân mang ra"><i class="bi bi-check2-all"></i><span>Đã xong</span></span>
                                @endif
                            </form>
                        </li>
                        @endforeach
                    </ul>
                    <footer class="kds-foot">
                        @if($ticket->items->contains('status', 'pending'))
                            <form method="post" action="{{ route('staff.batches.advance', $ticket->batch_id) }}" class="flex-grow-1">@csrf<input type="hidden" name="status" value="preparing"><button class="btn btn-primary w-100"><i class="bi bi-play-fill me-1"></i> Bắt đầu cả lượt</button></form>
                        @elseif($ticket->items->contains('status', 'preparing'))
                            <form method="post" action="{{ route('staff.batches.advance', $ticket->batch_id) }}" class="flex-grow-1">@csrf<input type="hidden" name="status" value="ready"><button class="btn btn-success w-100"><i class="bi bi-check2-all me-1"></i> Xong cả lượt</button></form>
                        @endif
                        <a class="btn btn-outline-secondary" href="{{ route('staff.print-ticket', $ticket->batch_id) }}" target="_blank" title="In phiếu pha chế" aria-label="In phiếu pha chế"><i class="bi bi-printer"></i></a>
                    </footer>
                </article>
                @endforeach
            </div>
            @endif

            @if($waiting->isNotEmpty())
            <h2 class="kds-section-title"><i class="bi bi-bell me-1"></i>Đã pha xong · chờ mang ra <span>{{ $waiting->count() }}</span></h2>
            <div class="kds-ready-grid">
                @foreach($waiting as $ticket)
                <article class="kds-ready" data-ticket data-done="1" data-channel="{{ $ticket->channel }}">
                    <header><strong>{{ $ticket->place }}</strong><small>Lượt #{{ $ticket->batch_id }}</small></header>
                    <ul>
                        @foreach($ticket->items as $item)
                        <li>
                            <x-dish-thumb :product-id="$item->product_id" size="sm" />
                            <span class="kds-ready-name">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span>
                            @if($canServe)
                            <form method="post" action="/staff/items/{{ $item->id }}/status">@csrf<input type="hidden" name="status" value="served"><button class="btn btn-outline-secondary btn-sm" title="{{ $ticket->channel === 'takeaway' ? 'Đã giao khách' : 'Đã mang đến bàn' }}"><i class="bi bi-box-arrow-right"></i> Mang ra</button></form>
                            @endif
                        </li>
                        @endforeach
                    </ul>
                </article>
                @endforeach
            </div>
            @endif
        </div>

        @if($toMake->isNotEmpty())
        <aside class="kds-aside" aria-label="Tổng món cần pha">
            <h2><i class="bi bi-list-check"></i> Tổng món cần pha <span>{{ $toMake->sum(fn ($line) => $line->pending + $line->preparing) }}</span></h2>
            <ul class="kds-tally">
                @foreach($toMake as $line)
                <li>
                    <x-dish-thumb :product-id="$line->product_id" size="sm" />
                    <span class="kds-tally-name"><span>{{ $line->name }}@if($line->size) <small>· {{ $line->size }}</small>@endif</span>
                        <small class="kds-tally-sub">{{ collect([$line->pending ? $line->pending.' chờ' : null, $line->preparing ? $line->preparing.' đang pha' : null])->filter()->implode(' · ') }}</small>
                    </span>
                    <span class="kds-tally-qty">{{ $line->pending + $line->preparing }}</span>
                </li>
                @endforeach
            </ul>
        </aside>
        @endif
    </div>
    @endif
</div>
</div>

@push('head')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const screen = document.getElementById('kds-screen');
    const warn = Number(document.getElementById('live-region')?.dataset.warn || 10);
    const setChannel = (channel) => {
        screen.dataset.channel = channel;
        localStorage.setItem('kds-channel', channel);
        screen.querySelectorAll('[data-kds-channel]').forEach((button) => button.classList.toggle('is-active', button.dataset.kdsChannel === channel));
    };
    setChannel(localStorage.getItem('kds-channel') || 'all');
    screen.addEventListener('click', (event) => {
        const channelButton = event.target.closest('[data-kds-channel]');
        if (channelButton) { setChannel(channelButton.dataset.kdsChannel); }
    });
    const fullscreen = document.getElementById('kds-fullscreen');
    fullscreen?.addEventListener('click', () => {
        if (document.fullscreenElement) { document.exitFullscreen(); } else { screen.requestFullscreen?.(); }
    });
    document.addEventListener('fullscreenchange', () => {
        fullscreen.innerHTML = document.fullscreenElement
            ? '<i class="bi bi-fullscreen-exit"></i><span class="d-none d-xl-inline ms-1">Thoát toàn màn hình</span>'
            : '<i class="bi bi-arrows-fullscreen"></i><span class="d-none d-xl-inline ms-1">Toàn màn hình</span>';
    });
    const tickClocks = () => {
        screen.querySelectorAll('[data-kds-clock]').forEach((clock) => {
            const seconds = Math.max(0, Math.floor((Date.now() - Date.parse(clock.dataset.kdsClock)) / 1000));
            const minutes = Math.floor(seconds / 60);
            clock.textContent = minutes + ':' + String(seconds % 60).padStart(2, '0');
            const ticket = clock.closest('.kds-ticket');
            const age = minutes >= warn ? 'late' : (minutes >= Math.ceil(warn / 2) ? 'warn' : 'ok');
            ticket.classList.remove('age-ok', 'age-warn', 'age-late');
            ticket.classList.add('age-' + age);
            ticket.classList.toggle('ticket-late', age === 'late');
        });
    };
    tickClocks();
    setInterval(tickClocks, 1000);
});
</script>
@endpush
@endsection
