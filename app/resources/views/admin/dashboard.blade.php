@extends('layouts.metis')
@section('title', 'Tổng quan · '.$shop['shop_name'])
@section('topbar', 'Tổng quan')
@section('content')
@php $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫'; @endphp
<x-page-header title="Tổng quan quán" subtitle="Hôm nay {{ now()->format('d/m/Y') }} · cập nhật lúc {{ now()->format('H:i') }}. Không tính đơn từ bàn mẫu.">
    <a class="btn btn-outline-secondary" href="{{ route('d13.index') }}"><i class="bi bi-bar-chart-line me-1"></i> Báo cáo</a>
    <a class="btn btn-primary" href="{{ route('staff.dashboard') }}"><i class="bi bi-cup-hot me-1"></i> Màn hình vận hành</a>
</x-page-header>

@php
    $short = function (int $value): string {
        if ($value >= 1000000) { return rtrim(rtrim(number_format($value / 1000000, 1, ',', '.'), '0'), ',').' tr'; }
        if ($value >= 1000) { return number_format($value / 1000, 0, ',', '.').'k'; }
        return (string) $value;
    };
    $delta = function (?int $pct): string {
        if ($pct === null) { return '<span class="kpi-delta flat"><i class="bi bi-dash"></i> chưa có số hôm qua</span>'; }
        $cls = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat');
        $icon = $pct > 0 ? 'bi-arrow-up-right' : ($pct < 0 ? 'bi-arrow-down-right' : 'bi-dash');
        return '<span class="kpi-delta '.$cls.'"><i class="bi '.$icon.'"></i> '.($pct > 0 ? '+' : '').$pct.'% so với hôm qua</span>';
    };
    $revPct = \App\Support\DashboardStats::change($stats['today']['revenue'], $stats['yesterday']['revenue']);
    $ordPct = \App\Support\DashboardStats::change($stats['today']['orders'], $stats['yesterday']['orders']);
    $trendMax = max(1, max(array_column($stats['trend'], 'revenue')));
    $payTotal = max(0, $stats['payments']['cash']) + max(0, $stats['payments']['transfer']);
    $topMax = max(1, (int) ($stats['top']->max('quantity') ?? 1));
    $k = $stats['kitchen'];
    $profitParts = array_filter([
        'nguyên liệu' => $stats['ingredientCost'], 'chi phí' => $stats['operatingExpenses'], 'hao hụt' => $stats['waste'],
    ]);
    $profitNote = $profitParts === [] ? 'Hôm nay chưa ghi chi phí nào'
        : 'Đã trừ '.implode(', ', array_map(fn (string $name, int $value): string => $name.' '.$short($value), array_keys($profitParts), $profitParts));
    if ($stats['otherIncome'] !== 0) { $profitNote .= ', cộng thu khác '.$short($stats['otherIncome']); }
    if ($stats['linesWithoutCost'] > 0) { $profitNote .= ' · '.$stats['linesWithoutCost'].' món chưa có giá vốn'; }
@endphp

<div class="kpi-grid">
    <div class="kpi">
        <span class="kpi-icon"><i class="bi bi-cash-coin"></i></span>
        <span class="kpi-label">Doanh thu hôm nay</span>
        <span class="kpi-value">{{ $money($stats['today']['revenue']) }}</span>
        {!! $delta($revPct) !!}
    </div>
    <div class="kpi">
        <span class="kpi-icon"><i class="bi bi-receipt"></i></span>
        <span class="kpi-label">Đơn hoàn tất</span>
        <span class="kpi-value">{{ $stats['today']['orders'] }}</span>
        {!! $delta($ordPct) !!}
    </div>
    <div class="kpi">
        <span class="kpi-icon"><i class="bi bi-basket"></i></span>
        <span class="kpi-label">Trung bình mỗi đơn</span>
        <span class="kpi-value">{{ $stats['average'] !== null ? $money($stats['average']) : '—' }}</span>
        <span class="kpi-delta flat">{{ $stats['average'] !== null ? 'hôm nay' : 'chưa có đơn hoàn tất' }}</span>
    </div>
    <div class="kpi">
        <span class="kpi-icon"><i class="bi bi-wallet2"></i></span>
        <span class="kpi-label">Tiền đã thu hôm nay</span>
        <span class="kpi-value">{{ $money($todayCash + $todayTransfer) }}</span>
        <span class="kpi-delta flat">Tiền mặt {{ $short((int) $todayCash) }} · CK {{ $short((int) $todayTransfer) }}</span>
    </div>
    <div class="kpi">
        <span class="kpi-icon"><i class="bi bi-pie-chart"></i></span>
        <span class="kpi-label">Lợi nhuận ròng hôm nay</span>
        <span class="kpi-value">{{ $money($stats['netProfitToday']) }}</span>
        <span class="kpi-delta flat">{{ $profitNote }}</span>
    </div>
</div>

<div class="live-strip" aria-label="Đang diễn ra trong quán">
    <span class="live-title"><span class="live-dot" aria-hidden="true"></span> Đang diễn ra</span>
    <a href="{{ route('staff.floor') }}" class="live-item"><i class="bi bi-grid-3x3-gap"></i><b>{{ $tableStats['serving'] }}/{{ $tableStats['active'] }}</b> bàn có khách</a>
    <a href="{{ route('staff.dashboard') }}" class="live-item {{ $stats['pendingBatches'] ? 'attn' : '' }}"><i class="bi bi-bell"></i><b>{{ $stats['pendingBatches'] }}</b> lượt chờ xác nhận</a>
    <a href="{{ route('staff.dashboard') }}" class="live-item {{ $stats['openRequests'] ? 'attn' : '' }}"><i class="bi bi-person-raised-hand"></i><b>{{ $stats['openRequests'] }}</b> khách đang gọi</a>
    <a href="{{ route('c01.index') }}" class="live-item"><i class="bi bi-hourglass-split"></i><b>{{ $k['pending'] }}</b> ly chờ pha</a>
    <a href="{{ route('c01.index') }}" class="live-item"><i class="bi bi-fire"></i><b>{{ $k['preparing'] }}</b> ly đang pha</a>
    <a href="{{ route('staff.dashboard') }}" class="live-item"><i class="bi bi-check2-circle"></i><b>{{ $k['ready'] }}</b> ly chờ mang ra</a>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-8">
        <div class="card h-100 viz-card">
            <div class="card-header d-flex justify-content-between align-items-baseline flex-wrap gap-2">
                <h2 class="h6 mb-0">Doanh thu {{ \App\Support\DashboardStats::TREND_DAYS }} ngày gần nhất</h2>
                <span class="small text-muted">Tổng {{ $money($stats['trendTotal']) }} · đơn hoàn tất, đã trừ giảm giá</span>
            </div>
            <div class="card-body">
                @if($stats['trendTotal'] === 0)
                    <div class="empty-state compact"><i class="bi bi-bar-chart"></i><span>Chưa có đơn hoàn tất trong {{ \App\Support\DashboardStats::TREND_DAYS }} ngày qua.</span></div>
                @else
                @php
                    $n = count($stats['trend']);
                    $points = collect($stats['trend'])->map(fn ($day, $i) => [
                        'value' => $day['revenue'],
                        'tip' => $day['date']->format('d/m').' · '.$money($day['revenue']).' · '.$day['orders'].' đơn',
                        'axis' => $i % 2 === ($n - 1) % 2 ? ($i === $n - 1 ? 'Hôm nay' : $day['date']->format('d/m')) : null,
                        'label' => ($i === $n - 1 || $day['revenue'] === $trendMax) && $day['revenue'] > 0 ? $short($day['revenue']) : null,
                        'strong' => $i === $n - 1,
                    ])->all();
                @endphp
                <x-bar-chart :points="$points" label="Biểu đồ cột doanh thu theo ngày"/>
                @endif
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card h-100 viz-card">
            <div class="card-header"><h2 class="h6 mb-0">Tiền thu {{ \App\Support\DashboardStats::WINDOW_DAYS }} ngày theo phương thức</h2></div>
            <div class="card-body d-flex flex-column justify-content-center">
                @if($payTotal === 0)
                    <div class="empty-state compact"><i class="bi bi-wallet2"></i><span>Chưa có khoản thu nào.</span></div>
                @else
                    @php $cashPct = round(max(0, $stats['payments']['cash']) * 100 / $payTotal); $transferPct = 100 - $cashPct; @endphp
                    <div class="pay-total">{{ $money($payTotal) }}</div>
                    <div class="pay-bar" role="img" aria-label="Tiền mặt {{ $cashPct }}%, chuyển khoản {{ $transferPct }}%">
                        @if($cashPct > 0)<span class="seg cash" style="width: {{ $cashPct }}%" data-tip="Tiền mặt · {{ $money($stats['payments']['cash']) }} · {{ $cashPct }}%"></span>@endif
                        @if($transferPct > 0)<span class="seg transfer" style="width: {{ $transferPct }}%" data-tip="Chuyển khoản · {{ $money($stats['payments']['transfer']) }} · {{ $transferPct }}%"></span>@endif
                    </div>
                    <ul class="pay-legend">
                        <li><span class="swatch cash" aria-hidden="true"></span><span>Tiền mặt</span><b>{{ $money($stats['payments']['cash']) }}</b><em>{{ $cashPct }}%</em></li>
                        <li><span class="swatch transfer" aria-hidden="true"></span><span>Chuyển khoản</span><b>{{ $money($stats['payments']['transfer']) }}</b><em>{{ $transferPct }}%</em></li>
                    </ul>
                    <p class="small text-muted mb-0 mt-2">Đã trừ tiền hoàn. Chuyển khoản chỉ tính khi thu ngân đã đối chiếu.</p>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <div class="card h-100 viz-card">
            <div class="card-header d-flex justify-content-between align-items-baseline">
                <h2 class="h6 mb-0">Món bán chạy · {{ \App\Support\DashboardStats::WINDOW_DAYS }} ngày</h2>
                <a class="small" href="{{ route('d13.index', ['section' => 'products', 'period' => '7d']) }}">Xem báo cáo</a>
            </div>
            @if($stats['top']->isEmpty())
                <div class="card-body"><div class="empty-state compact"><i class="bi bi-cup-straw"></i><span>Chưa bán món nào trong {{ \App\Support\DashboardStats::WINDOW_DAYS }} ngày qua.</span></div></div>
            @else
                <ol class="top-list">
                    @foreach($stats['top'] as $item)
                        <li>
                            <span class="rank">{{ $loop->iteration }}</span>
                            @if($item['image'])<img src="{{ $item['image'] }}" alt="" loading="lazy">@else<span class="thumb-empty"><i class="bi bi-cup-hot"></i></span>@endif
                            <div class="top-main">
                                <div class="top-name"><strong>{{ $item['name'] }}</strong><span>{{ $item['quantity'] }} ly · {{ $money($item['revenue']) }}</span></div>
                                <div class="top-track"><span style="width: {{ max(4, round($item['quantity'] * 100 / $topMax)) }}%"></span></div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </div>
    <div class="col-xl-6">
        <div class="card h-100 viz-card">
            <div class="card-header d-flex justify-content-between align-items-baseline">
                <h2 class="h6 mb-0">Giờ đông khách · {{ \App\Support\DashboardStats::WINDOW_DAYS }} ngày</h2>
                <span class="small text-muted">{{ $stats['windowOrders'] }} đơn hoàn tất</span>
            </div>
            <div class="card-body">
                @if($stats['windowOrders'] === 0)
                    <div class="empty-state compact"><i class="bi bi-clock"></i><span>Chưa đủ dữ liệu để xem giờ đông khách.</span></div>
                @else
                @php
                    $peak = array_search(max($stats['hours']), $stats['hours'], true);
                    $points = collect($stats['hours'])->map(fn ($count, $hour) => [
                        'value' => $count, 'tip' => $hour.'h–'.($hour + 1).'h · '.$count.' đơn',
                        'axis' => $hour % 2 === 0 ? $hour.'h' : null, 'label' => $hour === $peak ? 'Đông nhất' : null, 'strong' => $hour === $peak,
                    ])->values()->all();
                @endphp
                <x-bar-chart :points="$points" :width="520" :height="200" :axis="false" :money="false" label="Số đơn hoàn tất theo giờ trong ngày"/>
                @endif
            </div>
        </div>
    </div>
</div>


<div class="row g-3">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Bàn đang phục vụ <span class="text-muted fw-normal">· {{ $servingTables->count() }}</span></h2>
                <a class="small" href="{{ route('staff.floor') }}">Sơ đồ bàn</a>
            </div>
            @if($servingTables->isEmpty())
                <div class="card-body"><div class="empty-state compact"><i class="bi bi-grid-3x3-gap"></i><span>Chưa có bàn nào có khách.</span></div></div>
            @else
                <div class="list-group list-group-flush">
                    @foreach($servingTables as $table)
                        <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" href="{{ route('staff.table', $table->id) }}">
                            <span><strong>{{ $table->name }}</strong>@if($table->area)<span class="text-muted small ms-2">{{ $table->area }}</span>@endif</span>
                            <i class="bi bi-chevron-right text-muted small"></i>
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Nguyên liệu sắp hết @if($lowStockIngredients->isNotEmpty())<span class="badge bg-danger-subtle text-danger-emphasis ms-1">{{ $lowStockIngredients->count() }}</span>@endif</h2>
                <a class="small" href="{{ route('c02.index') }}">Quản lý kho</a>
            </div>
            @if($lowStockIngredients->isEmpty())
                <div class="card-body"><div class="empty-state compact"><i class="bi bi-check2-circle"></i><span>Không có nguyên liệu nào dưới mức cảnh báo.</span></div></div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($lowStockIngredients as $ingredient)
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <span>{{ $ingredient->name }}</span>
                            <span class="small text-danger fw-semibold text-nowrap">còn {{ \App\Support\Stock::format($ingredient->stock_milli - $ingredient->reserved_milli) }} {{ $ingredient->unit }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Tình trạng quán</h2></div>
            <div class="list-group list-group-flush">
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.products') }}">
                    <span class="overview-icon"><i class="bi bi-journal-text"></i></span>
                    <span><strong>Thực đơn</strong><small>{{ $productStats['total'] }} món · {{ $productStats['available'] }} đang bán · {{ $productStats['soldOut'] }} tạm hết</small></span>
                </a>
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.tables') }}">
                    <span class="overview-icon"><i class="bi bi-qr-code"></i></span>
                    <span><strong>Bàn & mã QR</strong><small>{{ $tableStats['total'] }} bàn · {{ $tableStats['active'] }} đang dùng · {{ $tableStats['serving'] }} có khách</small></span>
                </a>
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('c02.index') }}">
                    <span class="overview-icon"><i class="bi bi-box-seam"></i></span>
                    <span><strong>Kho & công thức</strong><small>{{ $lowStockIngredients->count() }} nguyên liệu sắp hết</small></span>
                </a>
                <a class="list-group-item list-group-item-action overview-row" href="{{ route('admin.users') }}">
                    <span class="overview-icon"><i class="bi bi-people"></i></span>
                    <span><strong>Nhân viên</strong><small>{{ $userStats['total'] }} tài khoản · {{ $userStats['cashier'] }} thu ngân · {{ $userStats['barista'] }} pha chế</small></span>
                </a>
            </div>
        </div>
    </div>
</div>
@endsection
