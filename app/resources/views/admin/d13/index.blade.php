@extends('layouts.metis')
@section('title', ($report['section_title'] ?? 'Báo cáo và thống kê').' · '.($shop['shop_name'] ?? 'An Nam Cafe'))
@section('topbar', 'Báo cáo & Thống kê')

@use('App\Domains\Management\Services\D13_Report\ReportScope')
@use('App\Domains\Shared\MoneyService')
@use('App\Support\VnDate')
@php
    $vnd = fn (?int $v): string => $v === null ? ReportScope::EMPTY_MESSAGE : MoneyService::formatVnd($v);
    $number = fn (int $v): string => number_format($v, 0, ',', '.');
    $meta = $report['metadata'];
    $scope = array_filter([
        'channel' => $meta['filters']['channel'],
        'source' => $meta['filters']['source'],
        'branch_id' => $meta['filters']['branch_id'],
    ], fn ($v) => $v !== null && $v !== '');
    $queryParams = array_filter(['period' => $period !== 'custom' ? $period : null, 'from' => $meta['from'], 'to' => $meta['to']]) + $scope;
    $compareParams = $section === 'compare' ? ['compare_from' => $report['period_b']['from'] ?? '', 'compare_to' => $report['period_b']['to'] ?? ''] : [];
    $address = fn (string $key, array $query): string => match ($key) {
        'overview' => route('d13.index', $query),
        'compare' => route('d13.compare', $query),
        default => route('d13.section', ['section' => $key] + $query),
    };

    $groups = [
        'Doanh thu' => ['bi-cash-stack', ['sales', 'daily', 'weekly', 'monthly', 'quarterly', 'yearly', 'hourly', 'products', 'categories', 'channels', 'staff', 'areas', 'branches']],
        'Lãi lỗ và tiền' => ['bi-graph-up-arrow', ['finance', 'store_profit', 'product_profit', 'cogs', 'expenses', 'cashflow', 'debts']],
        'Kho và mua hàng' => ['bi-box-seam', ['inventory', 'stock_io', 'consumption', 'waste', 'stocktakes', 'purchasing', 'suppliers']],
        'Vận hành quán' => ['bi-shop', ['shifts', 'payment_methods', 'cancellations', 'refunds', 'kitchen', 'tables']],
        'Khách hàng' => ['bi-people', ['customers', 'loyalty', 'promotions', 'vouchers', 'reviews']],
        'Nhân sự' => ['bi-person-badge', ['employees', 'attendance', 'payroll']],
    ];
    $grouped = array_merge(...array_column(array_values($groups), 1));
    $others = array_values(array_diff(array_keys($sections), $grouped, ['overview']));
    if ($others !== []) {
        $groups['Khác'] = ['bi-three-dots', $others];
    }
    $groups = array_filter(array_map(fn (array $group): array => [$group[0], array_values(array_filter($group[1], fn (string $key): bool => isset($sections[$key])))], $groups), fn (array $group): bool => $group[1] !== []);
@endphp

@section('content')
<div class="dash">
<x-page-header :title="$report['section_title'] ?? 'Báo cáo và thống kê'" subtitle="Số liệu lấy từ đơn hàng, thu chi và kho của quán. Đơn thử không được tính.">
    <div class="btn-group btn-group-sm" role="group" aria-label="In hoặc tải báo cáo này">
        <a class="btn btn-outline-secondary" target="_blank" href="{{ route('d13.print', $queryParams + ['section' => $section] + $compareParams) }}"><i class="bi bi-printer me-1"></i>In / PDF</a>
        <a class="btn btn-outline-secondary" href="{{ route('d13.export', $queryParams + ['section' => $section, 'format' => 'xlsx'] + $compareParams) }}"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Excel</a>
        <a class="btn btn-outline-secondary" href="{{ route('d13.export', $queryParams + ['section' => $section, 'format' => 'csv'] + $compareParams) }}"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
    </div>
</x-page-header>

<div class="dash-bar">
    <x-period-tabs :periods="$periods" :current="$period" :url="fn (string $key): string => $address($section, ['period' => $key] + $scope)"/>
    <span class="badge {{ $meta['provisional'] ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' }}" title="{{ $meta['provisional_note'] }}">{{ $meta['provisional'] ? 'Số liệu tạm tính' : 'Kỳ đã kết thúc' }}</span>
</div>

<details class="dash-filter" @if($section === 'compare' || $period === 'custom' || $scope !== [] || $errors->any()) open @endif>
    <summary><i class="bi bi-sliders"></i>Chọn ngày, kênh hoặc nguồn đơn <small>Đang xem {{ VnDate::show($meta['from']) }} – {{ VnDate::show($meta['to']) }}</small><i class="bi bi-chevron-down small"></i></summary>
    <form method="get" action="{{ $address($section, []) }}" class="card card-body" data-period-form>
        <input type="hidden" name="period" value="{{ $period }}">
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d13-from">Từ ngày</label>
                <input class="form-control form-control-sm" type="date" id="d13-from" name="from" value="{{ $meta['from'] }}" data-period-date>
            </div>
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d13-to">Đến ngày</label>
                <input class="form-control form-control-sm" type="date" id="d13-to" name="to" value="{{ $meta['to'] }}" data-period-date>
            </div>
            @if($section === 'compare')
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label small mb-1" for="d13-cfrom">So với: từ ngày</label>
                    <input class="form-control form-control-sm" type="date" id="d13-cfrom" name="compare_from" value="{{ $report['period_b']['from'] ?? '' }}">
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label small mb-1" for="d13-cto">So với: đến ngày</label>
                    <input class="form-control form-control-sm" type="date" id="d13-cto" name="compare_to" value="{{ $report['period_b']['to'] ?? '' }}">
                </div>
            @endif
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d13-channel">Kênh bán</label>
                <select class="form-select form-select-sm" id="d13-channel" name="channel">
                    <option value="">Tất cả kênh</option>
                    @foreach($channels as $k => $lbl)<option value="{{ $k }}" @selected($meta['filters']['channel'] === $k)>{{ $lbl }}</option>@endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d13-source">Nguồn đơn</label>
                <select class="form-select form-select-sm" id="d13-source" name="source">
                    <option value="">Tất cả nguồn</option>
                    @foreach($sources as $k => $lbl)<option value="{{ $k }}" @selected($meta['filters']['source'] === $k)>{{ $lbl }}</option>@endforeach
                </select>
            </div>
            @if(count($branches) > 0)
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label small mb-1" for="d13-branch">Cơ sở</label>
                    <select class="form-select form-select-sm" id="d13-branch" name="branch_id">
                        <option value="">Tất cả cơ sở</option>
                        @foreach($branches as $bid => $bname)<option value="{{ $bid }}" @selected((int) $meta['filters']['branch_id'] === $bid)>{{ $bname }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div class="col-12 col-md-auto"><button class="btn btn-sm btn-primary w-100" type="submit">Xem</button></div>
        </div>
    </form>
</details>

<div class="report-pick mb-3">
    <label class="form-label small mb-1" for="d13-pick">Chọn báo cáo</label>
    <select class="form-select" id="d13-pick">
        <option value="{{ $address('overview', $queryParams) }}" @selected($section === 'overview')>Tổng quan báo cáo</option>
        <option value="{{ $address('compare', $queryParams) }}" @selected($section === 'compare')>So sánh hai kỳ</option>
        @foreach($groups as $name => [$icon, $keys])
            <optgroup label="{{ $name }}">@foreach($keys as $key)<option value="{{ $address($key, $queryParams) }}" @selected($section === $key)>{{ $sections[$key] }}</option>@endforeach</optgroup>
        @endforeach
    </select>
</div>

<div class="report-layout">
<nav class="report-menu card" aria-label="Các báo cáo">
    <a href="{{ $address('overview', $queryParams) }}" @class(['is-active' => $section === 'overview'])><i class="bi bi-grid-1x2"></i>Tổng quan</a>
    <a href="{{ $address('compare', $queryParams) }}" @class(['is-active' => $section === 'compare'])><i class="bi bi-arrow-left-right"></i>So sánh hai kỳ</a>
    @foreach($groups as $name => [$icon, $keys])
        <details @if(in_array($section, $keys, true) || ($loop->first && in_array($section, ['overview', 'compare'], true))) open @endif>
            <summary><i class="bi {{ $icon }}"></i>{{ $name }}<i class="bi bi-chevron-down"></i></summary>
            @foreach($keys as $key)<a href="{{ $address($key, $queryParams) }}" @class(['is-active' => $section === $key]) @if($section === $key) aria-current="page" @endif>{{ $sections[$key] }}</a>@endforeach
        </details>
    @endforeach
</nav>

<div>
@if($section === 'compare')
    <div class="card">
        <div class="card-header"><h2 class="h6 mb-0">{{ VnDate::show($report['period_a']['from']) }} – {{ VnDate::show($report['period_a']['to']) }} so với {{ VnDate::show($report['period_b']['from']) }} – {{ VnDate::show($report['period_b']['to']) }}</h2></div>
        <div class="table-responsive"><table class="table align-middle mb-0 report-table">
            <thead><tr><th class="ps-4">Chỉ tiêu</th><th class="is-number">Kỳ đang xem</th><th class="is-number">Kỳ so sánh</th><th class="is-number">Chênh lệch</th><th class="is-number pe-4">Thay đổi</th></tr></thead>
            <tbody>
            @forelse($report['metrics'] as $m)
                @php $show = fn (?int $v): string => $v === null ? ReportScope::EMPTY_MESSAGE : ($m['unit'] === 'VND' ? $vnd($v) : $number($v)); @endphp
                <tr>
                    <td class="ps-4">{{ $m['label'] }}</td>
                    <td class="is-number fw-semibold">{{ $show($m['period_a']) }}</td>
                    <td class="is-number">{{ $show($m['period_b']) }}</td>
                    <td class="is-number">{{ $m['diff'] > 0 ? '+' : '' }}{{ $show($m['diff']) }}</td>
                    <td class="is-number pe-4">@if($m['diff'] !== 0)<i class="bi {{ $m['diff'] > 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right' }} me-1" aria-hidden="true"></i>@endif{{ $m['change_label'] }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="dash-empty">{{ ReportScope::EMPTY_MESSAGE }}</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
@elseif($section === 'overview')
    @php
        $sales = $report['sales'];
        $s = $sales['summary'];
        $fin = $report['finance'] ?? null;
        $ops = $report['operations'];
        $hr = $report['hr_customer'];
        $byMonth = count($sales['by_day']) > 62;
        $timeline = $byMonth ? $sales['by_month'] : $sales['by_day'];
    @endphp
    <div class="row g-3 mb-3">
        <div class="col-lg-7"><div class="card h-100"><div class="card-body">
            <div class="dash-hero-label">Doanh thu thuần</div>
            <div class="dash-hero-value">{{ $vnd($s['net_revenue']) }}</div>
            <div class="dash-note">{{ $number($s['completed_orders']) }} đơn hoàn tất{{ $s['average_order_value'] !== null ? ' · trung bình '.$vnd($s['average_order_value']).' mỗi đơn' : '' }}</div>
            @if(collect($timeline)->every(fn ($p) => $p['net_revenue'] === 0 && $p['orders'] === 0))
                <div class="dash-empty"><strong>{{ ReportScope::EMPTY_MESSAGE }}</strong>Chưa có đơn hoàn tất trong kỳ.</div>
            @else
                <x-column-chart label="Doanh thu thuần {{ $byMonth ? 'theo tháng' : 'theo ngày' }}" :points="array_map(fn ($p) => ['label' => $byMonth ? $p['label'] : substr($p['label'], 0, 5), 'title' => $p['label'], 'values' => [$p['net_revenue']], 'note' => $p['orders'].' đơn'], $timeline)"/>
            @endif
        </div></div></div>
        <div class="col-lg-5"><div class="card h-100"><ul class="facts my-auto">
            <li><span class="fact-icon"><i class="bi bi-cup-straw"></i></span><span class="fact-name">Món đã bán<small>Hoàn {{ $s['items_returned'] }} · hủy {{ $ops['cancellations']['cancelled_quantity'] }}</small></span><span class="fact-value">{{ $number($s['items_sold']) }}</span></li>
            <li><span class="fact-icon"><i class="bi bi-people"></i></span><span class="fact-name">Khách có tài khoản<small>Mới {{ $hr['customers']['new_customers_count'] }} · quay lại {{ $hr['customers']['returning_customers_count'] }}</small></span><span class="fact-value">{{ $number($hr['customers']['active_customers_count']) }}</span></li>
            <li><span class="fact-icon"><i class="bi bi-star"></i></span><span class="fact-name">Đánh giá<small>{{ $ops['reviews']['total_count'] }} lượt đánh giá</small></span><span class="fact-value{{ $ops['reviews']['total_count'] === 0 ? ' is-missing' : '' }}">{{ $ops['reviews']['average_rating_label'] }}</span></li>
            @if($fin)
                <li><span class="fact-icon"><i class="bi bi-wallet2"></i></span><span class="fact-name">Quỹ cuối kỳ<small>Thu trừ chi trong kỳ {{ $vnd($fin['cashflow']['totals']['net']) }}</small></span><span class="fact-value">{{ $vnd($fin['cashflow']['totals']['closing']) }}</span></li>
                <li><span class="fact-icon"><i class="bi bi-journal-text"></i></span><span class="fact-name">Quán còn phải trả<small>Khách còn nợ {{ $vnd($fin['debts']['receivable_total']) }}</small></span><span class="fact-value">{{ $vnd($fin['debts']['payable_total']) }}</span></li>
                <li><span class="fact-icon"><i class="bi bi-person-badge"></i></span><span class="fact-name">Lương trong kỳ</span><span class="fact-value">{{ $vnd($hr['payroll']['total_net'] ?? 0) }}</span></li>
            @endif
        </ul></div></div>
    </div>
    @if($fin)
        <div class="card mb-3">
            <div class="card-header d-flex"><h2 class="h6 mb-0 me-auto">Từ doanh thu đến lợi nhuận</h2><a class="small" href="{{ $address('store_profit', $queryParams) }}">Xem chi tiết</a></div>
            <div class="card-body">@include('admin.d13._profit', ['profit' => $fin['store_profit']])</div>
        </div>
    @endif
    <div class="row g-3">
        @foreach([
            ['Món bán được nhiều tiền nhất', 'products', array_map(fn ($r) => ['label' => $r['name'], 'value' => $r['net_revenue'], 'note' => $r['net_quantity'].' món'], array_slice($sales['by_product'], 0, 5))],
            ['Doanh thu theo kênh bán', 'channels', array_map(fn ($r) => ['label' => $r['label'], 'value' => $r['net_revenue'], 'note' => $r['orders'].' đơn'], $sales['by_channel'])],
            ['Khách trả tiền bằng', 'payment_methods', array_map(fn ($r) => ['label' => $r['label'], 'value' => $r['net'], 'note' => $r['refunded'] > 0 ? 'Thu '.$vnd($r['collected']).' · hoàn '.$vnd($r['refunded']) : ''], $ops['payment_methods']['rows'])],
            ['Doanh thu theo nguồn đơn', 'channels', array_map(fn ($r) => ['label' => $r['label'], 'value' => $r['net_revenue'], 'note' => $r['orders'].' đơn'], $sales['by_source'])],
        ] as [$title, $target, $rows])
            <div class="col-lg-6"><div class="card h-100">
                <div class="card-header d-flex"><h2 class="h6 mb-0 me-auto">{{ $title }}</h2><a class="small" href="{{ $address($target, $queryParams) }}">Xem chi tiết</a></div>
                @if($rows === [])<div class="dash-empty"><strong>{{ ReportScope::EMPTY_MESSAGE }}</strong></div>@else<x-rank-bars :rows="$rows"/>@endif
            </div></div>
        @endforeach
    </div>
@else
    @include('admin.d13._section')
@endif
</div>
</div>
</div>

<script>
    (function () {
        var form = document.querySelector('[data-period-form]');
        form.querySelectorAll('[data-period-date]').forEach(function (input) {
            input.addEventListener('change', function () { form.elements.period.value = 'custom'; });
        });
        document.getElementById('d13-pick').addEventListener('change', function (event) { window.location.href = event.target.value; });
    })();
</script>
@endsection
