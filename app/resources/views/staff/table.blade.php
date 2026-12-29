@extends('layouts.metis')
@section('title', $table->name.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết bàn')
@section('content')
@php
    $canCollect = in_array(auth()->user()->role, ['owner', 'manager', 'cashier'], true);
    $tableSubtitle = ($table->area_name ?: 'Khu vực chung').($table->capacity ? ' · '.$table->capacity.' chỗ' : '')
        .($session ? ' · Khách vào lúc '.\Carbon\Carbon::parse($session->created_at)->format('H:i') : '');
    $partyName = $joinedTables->pluck('name')->prepend($table->name)->implode(' + ');
    $canMove = $canCollect && $session && $freeTables->isNotEmpty();
    $canJoin = $canCollect && $table->active && $freeTables->isNotEmpty();
    $canMerge = $canCollect && $session && $servingTables->isNotEmpty();
    $statusBadge = match (true) {
        ! $table->active => ['Ngưng nhận khách', 'bg-secondary-subtle text-secondary-emphasis'],
        (bool) $session => ['Đang phục vụ', 'bg-warning-subtle text-warning-emphasis'],
        default => ['Bàn trống', 'bg-success-subtle text-success-emphasis'],
    };
@endphp
<x-page-header :title="$partyName" :subtitle="$tableSubtitle" :back="['url' => route('staff.floor'), 'label' => 'Sơ đồ bàn']">
    <x-slot:meta>
        <span class="badge {{ $statusBadge[1] }}">{{ $statusBadge[0] }}</span>
    </x-slot:meta>
    @if($canMove)<button class="btn btn-outline-secondary" type="button" data-open-dialog="move-dialog"><i class="bi bi-arrow-right-square me-1"></i> Chuyển bàn</button>@endif
    @if($canJoin)<button class="btn btn-outline-secondary" type="button" data-open-dialog="join-dialog"><i class="bi bi-link-45deg me-1"></i> Ghép bàn</button>@endif
    @if($canMerge)<button class="btn btn-outline-secondary" type="button" data-open-dialog="merge-dialog"><i class="bi bi-intersect me-1"></i> Gộp hóa đơn</button>@endif
    @if($canCollect && $table->active)
        <a class="btn btn-primary" href="{{ route('staff.counter-order', $table->id) }}"><i class="bi bi-plus-lg me-1"></i> Gọi món tại quầy</a>
    @endif
</x-page-header>

@if($joinedTables->isNotEmpty())
<div class="table-toolbar">
        <div class="party-strip" aria-label="Bàn đang ghép">
            <span class="party-label"><i class="bi bi-link-45deg"></i> Ghép chung</span>
            <span class="party-chip is-host">{{ $table->name }} <small>giữ hóa đơn</small></span>
            @foreach($joinedTables as $joined)
                <span class="party-chip">{{ $joined->name }}
                    @if($canCollect)
                    <form method="post" action="{{ route('staff.tables.unjoin', $joined->id) }}" onsubmit="return confirm(@js('Tách '.$joined->name.' khỏi nhóm? Món đã gọi vẫn ở hóa đơn của '.$table->name.'.'))">@csrf
                        <button class="party-remove" title="Tách {{ $joined->name }}" aria-label="Tách {{ $joined->name }}"><i class="bi bi-x"></i></button>
                    </form>
                    @endif
                </span>
            @endforeach
        </div>
</div>
@endif

@foreach($guestRequests as $guestRequest)
    <div class="alert {{ $guestRequest->type === 'request_bill' ? 'alert-info' : 'alert-warning' }} d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi {{ $guestRequest->type === 'request_bill' ? 'bi-receipt' : 'bi-bell' }} me-1"></i><strong>{{ \App\Http\Controllers\TableController::REQUEST_LABELS[$guestRequest->type] }}</strong>@if($guestRequest->cafe_table_id !== $table->id) · {{ $guestRequest->table_name }}@endif · {{ \Carbon\Carbon::parse($guestRequest->created_at)->diffForHumans() }}</span>
        @if($canCollect)<form method="post" action="{{ route('staff.requests.done', $guestRequest->id) }}">@csrf <button class="btn btn-sm btn-outline-dark">Đã xử lý</button></form>@endif
    </div>
@endforeach

@if(! $session || ! $order)
    <div class="empty-state">
        <i class="bi bi-grid-3x3-gap"></i>
        <strong>{{ $table->active ? 'Bàn đang trống' : 'Bàn đang ngưng nhận khách' }}</strong>
        <span>@if($table->active)Khách quét QR để gọi món, hoặc bấm “Gọi món tại quầy”. Khách đông cần thêm chỗ? Bấm “Ghép bàn” để các bàn dùng chung một hóa đơn.@else Chủ quán có thể bật lại bàn trong mục Bàn & mã QR.@endif</span>
    </div>
@else
    @include('staff.partials.order-panel', ['order' => $order, 'context' => $context, 'shift' => $shift, 'table' => $table])
@endif

@php
    $tableChoices = function ($tables) {
        return $tables->groupBy(fn ($candidate) => $candidate->area_name ?: 'Khu vực chung');
    };
@endphp

@if($canMove)
<dialog class="pick-dialog" id="move-dialog" aria-labelledby="move-title">
    <form method="post" action="{{ route('staff.tables.move', $table->id) }}" class="pick-form">@csrf
        <header class="pick-head">
            <span class="pick-thumb"><i class="bi bi-arrow-right-square"></i></span>
            <div><h2 id="move-title">Chuyển {{ $partyName }} sang bàn khác</h2><span class="pick-base">Món, tiền đã thu và các bàn ghép đi theo khách.</span></div>
            <button type="button" class="pick-close" data-close-dialog aria-label="Đóng"><i class="bi bi-x-lg"></i></button>
        </header>
        <div class="pick-body">
            @foreach($tableChoices($freeTables) as $areaName => $areaTables)
            <section class="pick-section">
                <h3>{{ $areaName }}</h3>
                <div class="pick-chips">
                    @foreach($areaTables as $candidate)
                        <label class="pick-chip"><input type="radio" name="target_table_id" value="{{ $candidate->id }}" required>{{ $candidate->name }}@if($candidate->capacity)<small>{{ $candidate->capacity }} chỗ</small>@endif</label>
                    @endforeach
                </div>
            </section>
            @endforeach
        </div>
        <footer class="pick-foot">
            <button type="button" class="btn btn-outline-secondary" data-close-dialog>Hủy</button>
            <button class="btn btn-primary flex-grow-1"><i class="bi bi-arrow-right me-1"></i> Chuyển bàn</button>
        </footer>
    </form>
</dialog>
@endif

@if($canJoin)
<dialog class="pick-dialog" id="join-dialog" aria-labelledby="join-title">
    <form method="post" action="{{ route('staff.tables.join', $table->id) }}" class="pick-form" data-need-one>@csrf
        <header class="pick-head">
            <span class="pick-thumb"><i class="bi bi-link-45deg"></i></span>
            <div><h2 id="join-title">Ghép thêm bàn vào {{ $table->name }}</h2><span class="pick-base">Khách quét QR ở bàn ghép sẽ gọi món vào chung hóa đơn của {{ $table->name }}.</span></div>
            <button type="button" class="pick-close" data-close-dialog aria-label="Đóng"><i class="bi bi-x-lg"></i></button>
        </header>
        <div class="pick-body">
            @foreach($tableChoices($freeTables) as $areaName => $areaTables)
            <section class="pick-section">
                <h3>{{ $areaName }}</h3>
                <div class="pick-chips">
                    @foreach($areaTables as $candidate)
                        <label class="pick-chip"><input type="checkbox" name="table_ids[]" value="{{ $candidate->id }}">{{ $candidate->name }}@if($candidate->capacity)<small>{{ $candidate->capacity }} chỗ</small>@endif</label>
                    @endforeach
                </div>
            </section>
            @endforeach
            <p class="small text-muted mt-3 mb-0">Chỉ hiện bàn trống. Khi thanh toán xong, các bàn ghép tự trở về bàn trống.</p>
        </div>
        <footer class="pick-foot">
            <button type="button" class="btn btn-outline-secondary" data-close-dialog>Hủy</button>
            <button class="btn btn-primary flex-grow-1" data-submit-label="Ghép"><i class="bi bi-link-45deg me-1"></i> <span>Ghép bàn</span></button>
        </footer>
    </form>
</dialog>
@endif

@if($canMerge)
<dialog class="pick-dialog" id="merge-dialog" aria-labelledby="merge-title">
    <form method="post" action="{{ route('staff.tables.move', $table->id) }}" class="pick-form" onsubmit="return confirm(@js('Gộp toàn bộ món và tiền đã thu của '.$table->name.' vào bàn đã chọn? Không tách lại được.'))">@csrf
        <header class="pick-head">
            <span class="pick-thumb"><i class="bi bi-intersect"></i></span>
            <div><h2 id="merge-title">Gộp hóa đơn {{ $table->name }} vào bàn đang có khách</h2><span class="pick-base">Dùng khi hai nhóm muốn trả chung. {{ $table->name }} sẽ trở thành bàn trống.</span></div>
            <button type="button" class="pick-close" data-close-dialog aria-label="Đóng"><i class="bi bi-x-lg"></i></button>
        </header>
        <div class="pick-body">
            @foreach($tableChoices($servingTables) as $areaName => $areaTables)
            <section class="pick-section">
                <h3>{{ $areaName }}</h3>
                <div class="pick-chips">
                    @foreach($areaTables as $candidate)
                        <label class="pick-chip"><input type="radio" name="target_table_id" value="{{ $candidate->id }}" required>{{ $candidate->name }}<small>Đang phục vụ</small></label>
                    @endforeach
                </div>
            </section>
            @endforeach
        </div>
        <footer class="pick-foot">
            <button type="button" class="btn btn-outline-secondary" data-close-dialog>Hủy</button>
            <button class="btn btn-primary flex-grow-1"><i class="bi bi-intersect me-1"></i> Gộp hóa đơn</button>
        </footer>
    </form>
</dialog>
@endif

@push('head')
<script>
document.addEventListener('click', (event) => {
    const opener = event.target.closest('[data-open-dialog]');
    if (opener) { document.getElementById(opener.dataset.openDialog)?.showModal(); return; }
    const closer = event.target.closest('[data-close-dialog]');
    if (closer) { closer.closest('dialog')?.close(); return; }
    if (event.target instanceof HTMLDialogElement) { event.target.close(); }
});
document.addEventListener('change', (event) => {
    const form = event.target.closest('form[data-need-one]');
    if (! form) { return; }
    const count = form.querySelectorAll('input[type=checkbox]:checked').length;
    const label = form.querySelector('[data-submit-label] span');
    label.textContent = count ? 'Ghép ' + count + ' bàn' : 'Ghép bàn';
});
document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-need-one]');
    if (form && ! form.querySelector('input[type=checkbox]:checked')) { event.preventDefault(); alert('Chọn ít nhất một bàn để ghép.'); }
});
</script>
@endpush
@endsection
