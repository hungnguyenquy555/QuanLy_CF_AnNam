{{-- Floor plan by area. Needs $board from App\Support\TableBoard::build(). The legend filters tiles; the choice lives on <body> so it survives live refreshes. --}}
@php $statuses = \App\Support\TableBoard::STATUSES; @endphp
@once
@push('head')
<style>
    .floor-legend { display: flex; flex-wrap: wrap; gap: .5rem; }
    .floor-legend .legend-btn { display: inline-flex; align-items: center; gap: .4rem; border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); color: var(--bs-body-color); border-radius: 999px; padding: .3rem .75rem; font-size: .85rem; line-height: 1.2; }
    .floor-legend .legend-btn .dot { width: .7rem; height: .7rem; border-radius: 50%; background: var(--status-color); flex-shrink: 0; }
    .floor-legend .legend-btn .count { font-weight: 700; }
    .floor-legend .legend-btn:disabled { opacity: .45; }
    .floor-area + .floor-area { margin-top: 1.5rem; }
    .floor-area-head { display: flex; align-items: baseline; gap: .75rem; flex-wrap: wrap; border-bottom: 1px solid var(--bs-border-color); padding-bottom: .4rem; margin-bottom: .9rem; }
    .floor-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .75rem; }
    .floor-tile { position: relative; display: flex; flex-direction: column; gap: .2rem; min-height: 128px; padding: .75rem .8rem .7rem; border-radius: .75rem; border: 1px solid color-mix(in srgb, var(--status-color) 35%, transparent); border-top: 5px solid var(--status-color); background: color-mix(in srgb, var(--status-color) 7%, var(--bs-body-bg)); color: var(--bs-body-color); text-decoration: none; transition: transform .12s ease, box-shadow .12s ease; }
    .floor-tile:hover, .floor-tile:focus-visible { transform: translateY(-2px); box-shadow: 0 .4rem 1rem rgba(0,0,0,.08); color: var(--bs-body-color); }
    .floor-tile .tile-name { font-size: 1.1rem; font-weight: 700; line-height: 1.2; }
    .floor-tile .tile-status { display: inline-flex; align-items: center; gap: .3rem; font-size: .78rem; font-weight: 600; color: var(--status-color); }
    .floor-tile .tile-meta { font-size: .78rem; color: var(--bs-secondary-color); }
    .floor-tile .tile-amount { margin-top: auto; font-weight: 700; font-size: .95rem; }
    .floor-tile .tile-seats { position: absolute; top: .55rem; right: .7rem; font-size: .75rem; color: var(--bs-secondary-color); }
    .floor-tile[data-status="free"] { background: var(--bs-body-bg); }
    .floor-tile[data-status="inactive"] { background: var(--bs-tertiary-bg); opacity: .75; }
    .floor-tile[data-status="call"] { animation: floor-pulse 1.4s ease-in-out infinite; }
    @keyframes floor-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(220,53,69,.45); } 50% { box-shadow: 0 0 0 .45rem rgba(220,53,69,0); } }
    @media (prefers-reduced-motion: reduce) { .floor-tile[data-status="call"] { animation: none; } .floor-tile { transition: none; } }
    @foreach(array_keys($statuses) as $statusKey)
    body[data-floor-filter="{{ $statusKey }}"] .floor-tile:not([data-status="{{ $statusKey }}"]) { display: none; }
    body[data-floor-filter="{{ $statusKey }}"] .legend-btn[data-filter="{{ $statusKey }}"] { border-color: var(--status-color); box-shadow: 0 0 0 2px color-mix(in srgb, var(--status-color) 30%, transparent); }
    @endforeach
</style>
<script>
document.addEventListener('click', (event) => {
    const button = event.target.closest('.legend-btn[data-filter]');
    if (! button) { return; }
    const current = document.body.dataset.floorFilter;
    if (button.dataset.filter === 'all' || current === button.dataset.filter) { delete document.body.dataset.floorFilter; } else { document.body.dataset.floorFilter = button.dataset.filter; }
    sessionStorage.setItem('floor-filter', document.body.dataset.floorFilter || '');
});
document.addEventListener('DOMContentLoaded', () => {
    const saved = sessionStorage.getItem('floor-filter');
    if (saved) { document.body.dataset.floorFilter = saved; }
});
</script>
@endpush
@endonce

<div class="floor-legend mb-3" role="group" aria-label="Lọc bàn theo trạng thái">
    <button type="button" class="legend-btn" data-filter="all" style="--status-color: var(--bs-secondary)"><i class="bi bi-grid-3x3-gap"></i> Tất cả <span class="count">{{ $board['total'] }}</span></button>
    @foreach($statuses as $statusKey => $status)
        <button type="button" class="legend-btn" data-filter="{{ $statusKey }}" style="--status-color: {{ $status['color'] }}" @disabled($board['counts'][$statusKey] === 0) title="Chỉ hiện bàn: {{ $status['label'] }}">
            <span class="dot" aria-hidden="true"></span>{{ $status['label'] }} <span class="count">{{ $board['counts'][$statusKey] }}</span>
        </button>
    @endforeach
</div>

@if($board['areas']->isEmpty())
    <div class="empty-state"><i class="bi bi-grid-3x3-gap"></i><strong>Chưa có bàn</strong><span>Chủ quán có thể thêm khu vực và bàn trong mục Bàn & mã QR.</span></div>
@endif

@foreach($board['areas'] as $area)
<section class="floor-area" aria-labelledby="floor-area-{{ $area->id ?? 'none' }}">
    <div class="floor-area-head">
        <h3 class="h6 mb-0 text-uppercase fw-bold" id="floor-area-{{ $area->id ?? 'none' }}"><i class="bi bi-geo-alt me-1"></i>{{ $area->name }}</h3>
        <small class="text-muted">{{ $area->busy }}/{{ $area->tables->count() }} bàn có khách</small>
        @if($area->description)<small class="text-muted d-none d-md-inline">· {{ $area->description }}</small>@endif
    </div>
    <div class="floor-grid">
        @foreach($area->tables as $table)
        @php $status = $statuses[$table->status]; @endphp
        <a class="floor-tile" href="{{ route('staff.table', $table->id) }}" data-status="{{ $table->status }}" style="--status-color: {{ $status['color'] }}" aria-label="{{ $table->name }}: {{ $status['label'] }}">
            @if($table->capacity)<span class="tile-seats" title="Số chỗ"><i class="bi bi-person"></i> {{ $table->capacity }} chỗ</span>@endif
            <span class="tile-name">{{ $table->name }}</span>
            <span class="tile-status"><i class="bi {{ $status['icon'] }}"></i>{{ $status['label'] }}</span>
            @if($table->session_id)
                <span class="tile-meta">
                    <i class="bi bi-clock me-1"></i><span data-since="{{ \Carbon\Carbon::parse($table->session_started_at)->toIso8601String() }}">{{ (int) \Carbon\Carbon::parse($table->session_started_at)->diffInMinutes(now()) }} phút</span>
                    @if($table->request_at) · gọi {{ \Carbon\Carbon::parse($table->request_at)->format('H:i') }}@endif
                </span>
                @php
                    $tileParts = array_filter([
                        $table->new_batches ? $table->new_batches.' lượt chờ duyệt' : null,
                        $table->items_total ? $table->items_total.' món' : null,
                        $table->items_open ? $table->items_open.' đang pha' : null,
                        $table->items_ready ? $table->items_ready.' chờ mang' : null,
                    ]);
                    $tileAmount = match (true) {
                        $table->outstanding > 0 => number_format($table->outstanding, 0, ',', '.').' ₫',
                        $table->items_total > 0 => 'Đã thu đủ',
                        $table->new_batches > 0 => 'Chờ xác nhận',
                        default => 'Chưa gọi món',
                    };
                @endphp
                @if($tileParts)<span class="tile-meta">{{ implode(' · ', $tileParts) }}</span>@endif
                <span class="tile-amount">{{ $tileAmount }}</span>
            @elseif($table->status === 'free')
                <span class="tile-meta mt-auto">Sẵn sàng đón khách</span>
            @else
                <span class="tile-meta mt-auto">Không nhận khách</span>
            @endif
        </a>
        @endforeach
    </div>
</section>
@endforeach
