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
    .floor-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .75rem; }
    .floor-tile { position: relative; display: flex; flex-direction: column; gap: .2rem; min-height: 128px; padding: .75rem .8rem .7rem; border-radius: .75rem; border: 1px solid var(--line, var(--bs-border-color)); background: color-mix(in srgb, var(--status-color) 8%, var(--bs-body-bg)); color: var(--bs-body-color); text-decoration: none; transition: transform .12s ease, box-shadow .12s ease; }
    .floor-tile:hover, .floor-tile:focus-visible { transform: translateY(-2px); box-shadow: 0 .4rem 1rem rgba(0,0,0,.08); color: var(--bs-body-color); border-color: var(--line-strong, var(--bs-border-color)); }
    .floor-tile .tile-name { font-size: 1.1rem; font-weight: 700; line-height: 1.2; }
    .floor-tile .tile-status { display: inline-flex; align-items: center; gap: .3rem; font-size: .78rem; font-weight: 600; color: var(--status-color); }
    .floor-tile .tile-meta { font-size: .78rem; color: var(--bs-secondary-color); }
    .floor-tile .tile-amount { margin-top: auto; font-weight: 700; font-size: .95rem; }
    .floor-tile .tile-group { display: inline-flex; align-items: center; gap: .2rem; font-size: .74rem; font-weight: 600; color: #a0522d; }
    .floor-tile .tile-seats { position: absolute; top: .55rem; right: .7rem; font-size: .75rem; color: var(--bs-secondary-color); }
    .floor-tile[data-status="free"] { background: var(--bs-body-bg); }
    .floor-tile .label-short, .floor-legend .label-short { display: none; }
    body:not([data-floor-filter]) .legend-btn[data-filter="all"] { border-color: var(--ink-muted, #8a7d72); font-weight: 600; }
    .floor-compact .floor-grid { grid-template-columns: repeat(auto-fill, minmax(132px, 1fr)); gap: .6rem; }
    .floor-compact .floor-tile { min-height: 100px; padding: .6rem .7rem; }
    .floor-compact .floor-tile .tile-name { font-size: 1rem; }
    .floor-tile[data-status="inactive"] { background: var(--bs-tertiary-bg); opacity: .75; }
    .floor-tile[data-status="call"] { animation: floor-pulse 1.4s ease-in-out infinite; }
    @keyframes floor-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(220,53,69,.45); } 50% { box-shadow: 0 0 0 .45rem rgba(220,53,69,0); } }
    @media (prefers-reduced-motion: reduce) { .floor-tile[data-status="call"] { animation: none; } .floor-tile { transition: none; } }
    @foreach(array_keys($statuses) as $statusKey)
    body[data-floor-filter="{{ $statusKey }}"] .floor-area:not(:has(.floor-tile[data-status="{{ $statusKey }}"])) { display: none; }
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
document.addEventListener('click', (event) => {
    const button = event.target.closest('.area-btn[data-area]');
    if (! button) { return; }
    const current = document.body.dataset.floorArea;
    if (button.dataset.area === 'all' || current === button.dataset.area) { delete document.body.dataset.floorArea; } else { document.body.dataset.floorArea = button.dataset.area; }
    sessionStorage.setItem('floor-area', document.body.dataset.floorArea || '');
});
document.addEventListener('DOMContentLoaded', () => {
    const saved = sessionStorage.getItem('floor-filter');
    if (saved) { document.body.dataset.floorFilter = saved; }
    const savedArea = sessionStorage.getItem('floor-area');
    if (savedArea) { document.body.dataset.floorArea = savedArea; }
});
</script>
@endpush
@endonce

<div class="floor-legend mb-3" role="group" aria-label="Lọc bàn theo trạng thái">
    <button type="button" class="legend-btn" data-filter="all" style="--status-color: var(--bs-secondary)"><i class="bi bi-grid-3x3-gap"></i> Tất cả <span class="count">{{ $board['total'] }}</span></button>
    @foreach($statuses as $statusKey => $status)
        <button type="button" class="legend-btn" data-filter="{{ $statusKey }}" style="--status-color: {{ $status['color'] }}" @disabled($board['counts'][$statusKey] === 0) title="Chỉ hiện bàn: {{ $status['label'] }}">
            <span class="dot" aria-hidden="true"></span><span class="label-full">{{ $status['label'] }}</span><span class="label-short">{{ $status['short'] }}</span> <span class="count">{{ $board['counts'][$statusKey] }}</span>
        </button>
    @endforeach
</div>

@php
    $areaIcon = function (string $name): string {
        $name = mb_strtolower($name);

        return match (true) {
            str_contains($name, 'sân') || str_contains($name, 'vườn') => 'bi-tree',
            str_contains($name, 'ban công') || str_contains($name, 'sân thượng') => 'bi-brightness-high',
            str_contains($name, 'lạnh') || str_contains($name, 'phòng') => 'bi-snow',
            str_contains($name, 'tầng') || str_contains($name, 'lầu') => 'bi-building',
            str_contains($name, 'quầy') => 'bi-cup-hot',
            str_contains($name, 'chưa') => 'bi-question-circle',
            default => 'bi-geo-alt',
        };
    };
    $areaHues = ['#7a4428', '#2f7d4f', '#1f6fa8', '#8a5a10', '#6b4fa0', '#a0522d', '#2a7c86', '#9b3b5a'];
    $alertStatuses = ['call', 'new_order', 'ready', 'bill'];
@endphp

@if($board['areas']->isEmpty())
    <div class="empty-state"><i class="bi bi-grid-3x3-gap"></i><strong>Chưa có bàn</strong><span>Chủ quán có thể thêm khu vực và bàn trong mục Bàn & mã QR.</span></div>
@else
<style>
    @foreach($board['areas'] as $area)
    body[data-floor-area="{{ $area->id ?? 'none' }}"] .floor-area:not([data-area="{{ $area->id ?? 'none' }}"]) { display: none; }
    body[data-floor-area="{{ $area->id ?? 'none' }}"] .area-btn[data-area="{{ $area->id ?? 'none' }}"] { background: var(--area-color); border-color: var(--area-color); color: #fff; }
    body[data-floor-area="{{ $area->id ?? 'none' }}"] .area-btn[data-area="{{ $area->id ?? 'none' }}"] .area-btn-icon { background: rgba(255,255,255,.2); color: #fff; }
    @endforeach
</style>
@if($board['areas']->count() > 1)
<div class="area-bar" role="group" aria-label="Chọn khu vực">
    <button type="button" class="area-btn" data-area="all"><i class="bi bi-map"></i> Mọi khu vực</button>
    @foreach($board['areas'] as $area)
        <button type="button" class="area-btn" data-area="{{ $area->id ?? 'none' }}" style="--area-color: {{ $areaHues[$loop->index % count($areaHues)] }}">
            <span class="area-btn-icon"><i class="bi {{ $areaIcon($area->name) }}"></i></span>{{ $area->name }} <span class="area-btn-count">{{ $area->busy }}/{{ $area->tables->count() }}</span>
        </button>
    @endforeach
</div>
@endif
@endif

<div class="floor-zones">
@foreach($board['areas'] as $area)
@php
    $areaColor = $areaHues[$loop->index % count($areaHues)];
    $tableCount = $area->tables->count();
    $seats = $area->tables->sum('capacity');
    $needs = collect($alertStatuses)->mapWithKeys(fn ($key) => [$key => $area->tables->where('status', $key)->count()])->filter();
@endphp
<section class="floor-area" data-area="{{ $area->id ?? 'none' }}" style="--area-color: {{ $areaColor }}" aria-labelledby="floor-area-{{ $area->id ?? 'none' }}">
    <header class="floor-area-head">
        <span class="area-icon"><i class="bi {{ $areaIcon($area->name) }}"></i></span>
        <div class="area-title">
            <h3 id="floor-area-{{ $area->id ?? 'none' }}">{{ $area->name }}</h3>
            <small>{{ $tableCount }} bàn{{ $seats ? ' · '.$seats.' chỗ' : '' }}@if($area->description) · {{ $area->description }}@endif</small>
        </div>
        <div class="area-stats">
            @foreach($needs as $key => $count)
                <span class="area-need" style="--status-color: {{ $statuses[$key]['color'] }}" title="{{ $statuses[$key]['label'] }}"><span class="dot"></span>{{ $count }} {{ mb_strtolower($statuses[$key]['short']) }}</span>
            @endforeach
            <span class="area-occupancy" title="Bàn có khách / tổng số bàn">
                <span class="area-occupancy-text"><strong>{{ $area->busy }}</strong>/{{ $tableCount }} có khách</span>
                <span class="area-occupancy-bar"><span style="width: {{ $tableCount ? round($area->busy / $tableCount * 100) : 0 }}%"></span></span>
            </span>
        </div>
    </header>
    <div class="floor-grid">
        @foreach($area->tables as $table)
        @php $status = $statuses[$table->status]; @endphp
        <a class="floor-tile" href="{{ route('staff.table', $table->id) }}" data-status="{{ $table->status }}" style="--status-color: {{ $status['color'] }}" aria-label="{{ $table->name }}: {{ $status['label'] }}">
            @if($table->capacity)<span class="tile-seats" title="Số chỗ"><i class="bi bi-person"></i> {{ $table->capacity }} chỗ</span>@endif
            <span class="tile-name">{{ $table->name }}</span>
            <span class="tile-status"><i class="bi {{ $status['icon'] }}"></i><span class="label-full">{{ $status['label'] }}</span><span class="label-short">{{ $status['short'] }}</span></span>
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
                @if($table->joined_names)<span class="tile-group"><i class="bi bi-link-45deg"></i>+ {{ implode(', ', $table->joined_names) }}</span>@endif
                <span class="tile-amount">{{ $tileAmount }}</span>
            @elseif($table->status === 'joined')
                <span class="tile-group"><i class="bi bi-link-45deg"></i>Chung với {{ $table->joined_host }}</span>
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
</div>
