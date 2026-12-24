@extends('layouts.metis')
@section('title', 'Màn hình pha chế · '.$shop['shop_name'])
@section('topbar', 'Màn pha chế')

@php($mins = fn ($s) => intdiv((int) $s, 60).' phút')

@section('content')
<x-page-header title="Màn hình pha chế" subtitle="Món đã xác nhận, xếp theo ưu tiên và thời điểm xác nhận">
    <button type="button" class="btn btn-sm btn-outline-secondary" id="kds-sound" aria-pressed="false"><i class="bi bi-volume-mute"></i> <span>Âm thanh: tắt</span></button>
    @if(\App\Domains\Shared\RbacService::allowed('kitchen.operate'))
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('c01.history') }}">Lịch sử</a>
    @endif
    @if($canManage)
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('c01.stats') }}">Thống kê</a>
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('c01.stations') }}">Quầy pha chế</a>
    @endif
</x-page-header>

<div id="kds-offline" class="alert alert-warning d-none" role="status">Mất kết nối máy chủ. Đang thử kết nối lại…</div>

<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
    <span class="badge text-bg-secondary">Chờ pha: {{ $counts['pending'] }}</span>
    <span class="badge text-bg-primary">Đang pha: {{ $counts['preparing'] }}</span>
    <span class="badge text-bg-success">Chờ giao: {{ $counts['ready'] }}</span>
    <span class="badge text-bg-danger">Quá giờ: {{ $counts['overdue'] }}</span>
    @if($stations->isNotEmpty())
        <form method="get" class="ms-auto d-flex gap-2">
            <label class="visually-hidden" for="kds-station">Quầy</label>
            <select class="form-select form-select-sm" id="kds-station" name="station" onchange="this.form.submit()">
                <option value="">Tất cả quầy</option>
                @foreach($stations as $st)<option value="{{ $st->code }}" @selected($station === $st->code)>{{ $st->name }}</option>@endforeach
            </select>
        </form>
    @endif
</div>

@if($cancelled->isNotEmpty())
    <div class="alert alert-danger" role="alert">
        <strong>Món vừa bị hủy — dừng làm:</strong>
        <ul class="mb-0">
            @foreach($cancelled as $c)
                <li>{{ $c->quantity }} × {{ $c->name_snapshot }} · {{ $c->place }} — {{ $c->cancel_reason ?? 'Không có lý do' }}
                    ({{ $c->after_prep ? 'đã pha: ghi hao hụt, không hoàn kho' : 'chưa pha: đã trả nguyên liệu giữ chỗ' }})</li>
            @endforeach
        </ul>
    </div>
@endif

@if($changes->isNotEmpty())
    <div class="alert alert-warning" role="alert">
        <strong>Món đã thay đổi — cần xác nhận đã đọc:</strong>
        <ul class="mb-0 list-unstyled">
            @foreach($changes as $ch)
                <li class="d-flex gap-2 align-items-center my-1">
                    <span>{{ $ch->quantity }} × {{ $ch->name_snapshot }}: {{ $ch->delta }}</span>
                    @if($canOperate)
                        <form method="post" action="{{ route('c01.changes.ack', $ch->id) }}">@csrf<button class="btn btn-sm btn-outline-dark">Đã đọc</button></form>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif

<h2 class="h5">Cần pha</h2>
<div class="row g-3 mb-4">
@forelse($queue as $ticket)
    <div class="col-md-6 col-xl-4">
        <div class="card h-100 {{ $ticket->is_overdue ? 'border-danger' : '' }}">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <strong>{{ $ticket->place }}</strong>
                    @if($ticket->is_add_on)<span class="badge text-bg-warning ms-1">Gọi thêm</span>@endif
                    @if($ticket->priority > 0)<span class="badge text-bg-danger ms-1">Ưu tiên {{ $ticket->priority }}</span>@endif
                </div>
                <small class="text-muted">Xác nhận {{ $ticket->confirmed_at ? \Illuminate\Support\Carbon::parse($ticket->confirmed_at)->format('H:i') : '—' }}</small>
            </div>
            <ul class="list-group list-group-flush">
                @foreach($ticket->items as $item)
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between">
                            <span><strong>{{ $item->remaining_quantity }} ×</strong> {{ $item->name_snapshot }}@if($item->size_name_snapshot) <span class="text-muted">({{ $item->size_name_snapshot }})</span>@endif</span>
                            <span class="badge {{ $item->status === 'preparing' ? 'text-bg-primary' : 'text-bg-secondary' }}">{{ $item->status === 'preparing' ? 'Đang pha' : 'Chờ pha' }}</span>
                        </div>
                        @if($item->topping_names)<div class="small">Topping: {{ implode(', ', $item->topping_names) }}</div>@endif
                        @if($item->options_label !== '')<div class="small">{{ $item->options_label }}</div>@endif
                        @if(!empty($item->note))<div class="small fw-bold text-danger"><i class="bi bi-chat-left-text"></i> {{ $item->note }}</div>@endif
                        @if((int) $item->reprepare_count > 0)<div class="small text-warning">Pha lại lần {{ $item->reprepare_count }}: {{ $item->reprepare_reason }}</div>@endif
                        <div class="small {{ $item->is_overdue ? 'text-danger fw-bold' : 'text-muted' }}">
                            {{ $item->is_overdue ? 'Quá giờ, đã chờ' : 'Đã chờ' }} {{ $mins($item->elapsed_seconds) }} (tối đa {{ $mins($item->sla_seconds) }})
                        </div>
                        @if($item->open_issue)
                            <div class="small text-danger">Sự cố: {{ $item->open_issue->reason }} — chờ quản lý xử lý</div>
                        @endif
                        @if($canOperate)
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                @if($item->status === 'pending')
                                    <form method="post" action="{{ route('c01.items.start', $item->id) }}">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="btn btn-sm btn-primary">Bắt đầu pha</button></form>
                                @else
                                    <form method="post" action="{{ route('c01.items.ready', $item->id) }}">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="btn btn-sm btn-success">Pha xong</button></form>
                                @endif
                                <details class="small">
                                    <summary class="btn btn-sm btn-outline-danger">Báo sự cố</summary>
                                    <form method="post" action="{{ route('c01.items.issue', $item->id) }}" class="mt-1">
                                        @csrf
                                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                        <select class="form-select form-select-sm mb-1" name="type" aria-label="Loại sự cố">
                                            <option value="unable">Không thể làm món</option>
                                            <option value="out_of_stock">Hết nguyên liệu</option>
                                        </select>
                                        <select class="form-select form-select-sm mb-1" name="ingredient_id" aria-label="Nguyên liệu thiếu">
                                            <option value="">Nguyên liệu (nếu hết)</option>
                                            @foreach($ingredients as $ing)<option value="{{ $ing->id }}">{{ $ing->name }}</option>@endforeach
                                        </select>
                                        <input class="form-control form-control-sm mb-1" name="reason" maxlength="200" required placeholder="Lý do">
                                        <label class="small"><input type="checkbox" name="mark_sold_out" value="1"> Tạm ngừng bán món này</label>
                                        <button class="btn btn-sm btn-danger d-block mt-1">Gửi quản lý</button>
                                    </form>
                                </details>
                            </div>
                        @endif
                        @if($canManage)
                            <details class="small mt-1">
                                <summary>Quản lý</summary>
                                <form method="post" action="{{ route('c01.items.priority', $item->id) }}" class="d-flex gap-1 mt-1">
                                    @csrf
                                    <input class="form-control form-control-sm" style="max-width:70px" type="number" name="priority" min="0" max="9" value="{{ $item->priority }}" aria-label="Độ ưu tiên">
                                    <input class="form-control form-control-sm" name="reason" required maxlength="200" placeholder="Lý do đổi ưu tiên">
                                    <button class="btn btn-sm btn-outline-primary">Lưu</button>
                                </form>
                                @if($item->open_issue)
                                    <form method="post" action="{{ route('c01.items.resolve', $item->id) }}" class="d-flex gap-1 mt-1">
                                        @csrf
                                        <input class="form-control form-control-sm" name="note" required maxlength="200" placeholder="Cách xử lý (thay/hủy món)">
                                        <button class="btn btn-sm btn-outline-success">Đóng sự cố</button>
                                    </form>
                                @endif
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($canOperate)
                <div class="card-footer d-flex flex-wrap gap-2">
                    @if($ticket->items->contains('status', 'pending'))
                        <form method="post" action="{{ route('c01.batches.start', $ticket->batch_id) }}">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="btn btn-sm btn-outline-primary">Bắt đầu cả lượt</button></form>
                    @endif
                    @if($ticket->items->contains('status', 'preparing'))
                        <form method="post" action="{{ route('c01.batches.ready', $ticket->batch_id) }}">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="btn btn-sm btn-outline-success">Xong cả lượt</button></form>
                    @endif
                    @if(\App\Support\StaffRoles::can(auth()->user()->role, 'kitchen'))
                        <a class="btn btn-sm btn-outline-secondary ms-auto" href="{{ route('staff.print-ticket', $ticket->batch_id) }}" target="_blank" title="In phiếu pha chế" aria-label="In phiếu pha chế"><i class="bi bi-printer"></i></a>
                    @endif
                </div>
            @endif
        </div>
    </div>
@empty
    <div class="col-12 text-muted">Chưa có dữ liệu</div>
@endforelse
</div>

<h2 class="h5">Đã pha xong — chờ giao khách</h2>
<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>Món</th><th>Nơi nhận</th><th>Xong lúc</th><th></th></tr></thead>
    <tbody>
    @forelse($ready as $item)
        <tr>
            <td>{{ $item->quantity }} × {{ $item->name_snapshot }}@if(!empty($item->note)) <span class="text-danger small">({{ $item->note }})</span>@endif</td>
            <td>{{ $item->place }}</td>
            <td>{{ $item->ready_at ? \Illuminate\Support\Carbon::parse($item->ready_at)->format('H:i') : '—' }}</td>
            <td class="text-end">
                <div class="d-flex gap-1 justify-content-end">
                    @if($canServe)
                        <form method="post" action="{{ route('c01.items.serve', $item->id) }}">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="btn btn-sm btn-success">Đã giao</button></form>
                    @endif
                    @if($canOperate)
                        <form method="post" action="{{ route('c01.items.remake', $item->id) }}" class="d-flex gap-1">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <input class="form-control form-control-sm" name="reason" required maxlength="255" placeholder="Lý do pha lại">
                            <button class="btn btn-sm btn-outline-warning">Pha lại</button>
                        </form>
                    @endif
                </div>
            </td>
        </tr>
    @empty
        <tr><td colspan="4" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>

<script>
(function () {
    const syncUrl = @json(route('c01.sync'));
    let state = @json($sync['state']);
    let alertKey = @json($sync['alert']);
    let lastBatch = @json($sync['last_batch_id']);
    const btn = document.getElementById('kds-sound');
    const offline = document.getElementById('kds-offline');
    let soundOn = localStorage.getItem('kdsSound') === '1';
    const paint = () => {
        btn.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
        btn.querySelector('span').textContent = 'Âm thanh: ' + (soundOn ? 'bật' : 'tắt');
        btn.querySelector('i').className = soundOn ? 'bi bi-volume-up' : 'bi bi-volume-mute';
    };
    btn.addEventListener('click', () => { soundOn = !soundOn; localStorage.setItem('kdsSound', soundOn ? '1' : '0'); paint(); });
    paint();
    const beep = () => {
        if (!soundOn) { return; }
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            const osc = ctx.createOscillator();
            osc.frequency.value = 880;
            osc.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.3);
        } catch (e) { /* trình duyệt chặn âm thanh */ }
    };
    const editing = () => document.activeElement && ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement.tagName);
    const poll = async () => {
        try {
            const res = await fetch(syncUrl + '?since=' + lastBatch, { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
            if (!res.ok) { throw new Error(String(res.status)); }
            const data = await res.json();
            offline.classList.add('d-none');
            if (data.alert !== alertKey) {
                sessionStorage.setItem('kdsBeep', '1');
            }
            if (data.state !== state && !editing()) {
                window.location.reload();
                return;
            }
        } catch (e) {
            offline.classList.remove('d-none');
        }
        setTimeout(poll, 5000);
    };
    if (sessionStorage.getItem('kdsBeep') === '1') {
        sessionStorage.removeItem('kdsBeep');
        beep();
    }
    setTimeout(poll, 5000);
})();
</script>
@endsection
