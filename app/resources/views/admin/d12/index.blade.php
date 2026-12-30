@extends('layouts.metis')
@section('title', 'Tổng quan · '.$shop['shop_name'])
@section('topbar', 'Tổng quan')

@use('App\Domains\Management\Services\D12_Dashboard\DashboardScope')
@use('App\Domains\Shared\MoneyService')
@use('App\Support\VnDate')
@php
    $vnd = fn (?int $v): string => $v === null ? '—' : MoneyService::formatVnd($v);
    $number = fn (int $v): string => number_format($v, 0, ',', '.');
    $k = $data['kpis'];
    $f = $data['filters'];
    $fin = $data['finance'] ?? null;
    $live = $data['live'];
    $change = $data['comparison']['change_bp'];
    $byRevenue = $f['product_sort'] === 'revenue';
    $granularityLabel = ['hour' => 'theo giờ', 'day' => 'theo ngày', 'month' => 'theo tháng'][$f['granularity']];
    $scope = array_filter(['channel' => $f['channel'], 'branch_id' => $f['branch_id'], 'product_sort' => $byRevenue ? 'revenue' : null]);
    $dates = ['period' => $period, 'from' => $f['from'], 'to' => $f['to']];

    $alerts = [];
    foreach ($data['anomalies'] as $row) {
        $alerts[] = ['level' => $row['level'] === 'danger' ? 'danger' : 'warning', 'title' => $row['title'], 'detail' => $row['detail'], 'url' => $row['url']];
    }
    $lot = fn (array $row): string => $row['lot_code'].' · còn '.$row['quantity'].' · hạn '.VnDate::show($row['expires_on']).(isset($row['value']) ? ' · trị giá '.$vnd($row['value']) : '');
    foreach ($live['stock_alerts']['expired'] as $row) {
        $alerts[] = ['level' => 'danger', 'title' => 'Đã hết hạn: '.$row['ingredient'], 'detail' => $lot($row), 'url' => null];
    }
    foreach ($live['stock_alerts']['low'] as $row) {
        $alerts[] = ['level' => 'warning', 'title' => 'Dưới ngưỡng: '.$row['ingredient'], 'detail' => $row['scope'].' · còn '.$row['quantity'].', mức báo '.$row['threshold'], 'url' => null];
    }
    foreach ($live['stock_alerts']['expiring'] as $row) {
        $alerts[] = ['level' => 'warning', 'title' => 'Sắp hết hạn (trong '.$live['stock_alerts']['expiry_days'].' ngày): '.$row['ingredient'], 'detail' => $lot($row), 'url' => null];
    }
    usort($alerts, fn (array $a, array $b): int => ($a['level'] === 'danger' ? 0 : 1) <=> ($b['level'] === 'danger' ? 0 : 1));

    $seatColors = ['free' => '--status-free', 'serving' => '--status-serving', 'pending_payment' => '--status-bill', 'reserved' => '--status-prep', 'joined' => '--status-ready', 'locked' => '--status-call', 'inactive' => '--status-off'];
@endphp

@section('content')
<div class="dash">
<x-page-header title="Tổng quan" subtitle="Doanh thu tính khi đơn hoàn tất, đã trừ giảm giá và hoàn tiền.">
    <span class="dash-note">Cập nhật lúc <strong data-live-generated>{{ VnDate::show($data['generated_at']) }}</strong></span>
    <a class="btn btn-sm btn-outline-secondary" href="{{ request()->fullUrl() }}"><i class="bi bi-arrow-clockwise me-1"></i>Làm mới</a>
</x-page-header>

<div class="dash-bar">
    <x-period-tabs :periods="$periods" :current="$period" :url="fn (string $key): string => route('d12.index', ['period' => $key] + $scope)"/>
    @if($data['provisional'])
        <span class="badge bg-warning-subtle text-warning-emphasis" title="Kỳ xem gồm hôm nay: đơn đang mở, phiếu chưa ghi sổ chưa được tính.">Số liệu tạm tính · chưa chốt</span>
    @endif
</div>

<details class="dash-filter" @if($period === 'custom' || $f['channel'] || $errors->any()) open @endif>
    <summary><i class="bi bi-sliders"></i>Chọn ngày hoặc kênh khác <small>Đang xem {{ \Carbon\Carbon::parse($f['from'])->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($f['to'])->format('d/m/Y') }}{{ $f['channel'] ? ' · '.$channels[$f['channel']] : '' }}</small><i class="bi bi-chevron-down small"></i></summary>
    <form method="get" action="{{ route('d12.index') }}" class="card card-body" data-period-form>
        <input type="hidden" name="period" value="{{ $period }}">
        @if($byRevenue)<input type="hidden" name="product_sort" value="revenue">@endif
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d12-from">Từ ngày</label>
                <input class="form-control form-control-sm" type="date" id="d12-from" name="from" value="{{ $f['from'] }}">
            </div>
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d12-to">Đến ngày</label>
                <input class="form-control form-control-sm" type="date" id="d12-to" name="to" value="{{ $f['to'] }}">
            </div>
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label small mb-1" for="d12-channel">Kênh</label>
                <select class="form-select form-select-sm" id="d12-channel" name="channel">
                    <option value="">Tất cả kênh</option>
                    @foreach($channels as $key => $label)<option value="{{ $key }}" @selected($f['channel'] === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            @if(count($branches) > 1)
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label small mb-1" for="d12-branch">Cơ sở</label>
                    <select class="form-select form-select-sm" id="d12-branch" name="branch_id">
                        <option value="">Tất cả cơ sở được phép</option>
                        @foreach($branches as $id => $name)<option value="{{ $id }}" @selected((int) $f['branch_id'] === $id)>{{ $name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div class="col-12 col-md-auto"><button class="btn btn-sm btn-primary w-100" type="submit">Xem</button></div>
        </div>
    </form>
</details>

{{-- D12.01..D12.06, D12.12, D12.13 --}}
<div class="row g-3 mb-4">
    <div class="col-xl-8"><div class="card h-100"><div class="card-body">
        <div class="dash-hero-label">Doanh thu thuần trong kỳ</div>
        <div class="dash-hero-value">{{ $vnd($k['net_revenue']) }}</div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if($change === null)
                <span class="dash-note">Kỳ trước ({{ VnDate::show($data['comparison']['previous_from']) }} → {{ VnDate::show($data['comparison']['previous_to']) }}) không có doanh thu để so sánh</span>
            @else
                <span class="trend {{ $change >= 0 ? 'is-up' : 'is-down' }}"><i class="bi {{ $change >= 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right' }}" aria-hidden="true"></i>{{ DashboardScope::formatBp($change, true) }}</span>
                <span class="dash-note">so với kỳ trước ({{ $vnd($data['comparison']['previous_net_revenue']) }})</span>
            @endif
        </div>
        @if(collect($data['revenue_series'])->every(fn ($p) => $p['revenue'] === 0 && $p['orders'] === 0))
            <div class="dash-empty"><strong>Chưa có dữ liệu</strong>Chưa có đơn hoàn tất trong kỳ.</div>
        @else
            <x-column-chart label="Doanh thu thuần {{ $granularityLabel }}" :points="array_map(fn ($p) => ['label' => $p['label'], 'values' => [$p['revenue']], 'note' => $p['orders'].' đơn hoàn tất'], $data['revenue_series'])"/>
        @endif
        <div class="dash-note">Tiền món {{ $vnd($k['gross']) }} · giảm giá {{ $vnd($k['discounts']) }} · hoàn {{ $vnd($k['revenue_refunds']) }}</div>
    </div></div></div>
    <div class="col-xl-4"><div class="card h-100"><ul class="facts my-auto">
        @php
            $received = array_sum(array_column($data['payment_methods'], 'net'));
            $returned = array_sum(array_column($data['payment_methods'], 'refunded'));
            $gap = $received - $k['net_revenue'];
        @endphp
        <li><span class="fact-icon"><i class="bi bi-wallet2"></i></span><span class="fact-name">Thực thu trong kỳ<small>{{ $data['payment_methods'] === [] ? 'Chưa thu tiền đơn nào' : implode(' · ', array_map(fn ($row) => $row['label'].' '.$vnd($row['net']), $data['payment_methods'])).($returned > 0 ? ' · đã trừ hoàn '.$vnd($returned) : '') }}</small><small>{{ $gap === 0 ? 'Khớp với doanh thu thuần' : ($gap > 0 ? 'Nhiều' : 'Ít').' hơn doanh thu '.$vnd(abs($gap)).': tiền tính theo ngày thu, doanh thu tính theo ngày xong đơn' }}</small></span><span class="fact-value">{{ $vnd($received) }}</span></li>
        <li><span class="fact-icon"><i class="bi bi-calendar-day"></i></span><span class="fact-name">Hôm nay<small>{{ $data['today']['orders'] }} đơn hoàn tất</small></span><span class="fact-value">{{ $vnd($data['today']['net_revenue']) }}</span></li>
        <li><span class="fact-icon"><i class="bi bi-calendar3"></i></span><span class="fact-name">Tháng này<small>{{ $data['month']['orders'] }} đơn hoàn tất</small></span><span class="fact-value">{{ $vnd($data['month']['net_revenue']) }}</span></li>
        <li><span class="fact-icon"><i class="bi bi-receipt"></i></span><span class="fact-name">Đơn hoàn tất trong kỳ<small>{{ $data['orders_by_status']['processing'] }} đang xử lý · {{ $data['orders_by_status']['cancelled'] }} đã hủy</small>@if($data['filters']['from'] === $data['filters']['to'] && in_array(Auth::user()?->role, ['owner', 'manager', 'cashier'], true))<small><a href="{{ route('staff.orders', ['date' => $data['filters']['from']]) }}">Xem từng đơn</a></small>@endif</span><span class="fact-value">{{ $number($data['orders_by_status']['completed']) }}</span></li>
        <li><span class="fact-icon"><i class="bi bi-basket"></i></span><span class="fact-name">Trung bình mỗi đơn</span><span class="fact-value">{{ $vnd($k['average_order_value']) }}</span></li>
        <li><span class="fact-icon"><i class="bi bi-cup-straw"></i></span><span class="fact-name">Số món đã bán<small>Đã trừ {{ $k['items_returned'] }} món hoàn</small></span><span class="fact-value">{{ $number($k['items_sold']) }}</span></li>
        @if($k['guests'] === null)
            <li><span class="fact-icon"><i class="bi bi-people"></i></span><span class="fact-name">Lượt khách<small>Chưa ghi số khách cho đơn nào</small></span><span class="fact-value is-missing">Chưa đủ dữ liệu</span></li>
        @else
            <li><span class="fact-icon"><i class="bi bi-people"></i></span><span class="fact-name">Lượt khách<small>Ghi nhận trên {{ $k['guests_recorded_orders'] }}/{{ $k['completed_orders'] }} đơn</small></span><span class="fact-value">{{ $number($k['guests']) }}</span></li>
        @endif
    </ul></div></div>
</div>

{{-- D12.22..D12.26 --}}
<h2 class="section-title"><i class="bi bi-broadcast"></i>Ngay lúc này <small>Tự cập nhật mỗi phút</small></h2>
<div class="row g-3 mb-4">
    <div class="col-xl-6"><div class="card h-100">
        <div class="card-header d-flex align-items-center gap-2"><h3 class="h6 mb-0">Việc cần để ý</h3>@if($alerts)<span class="badge bg-warning-subtle text-warning-emphasis">{{ count($alerts) }}</span>@endif</div>
        @forelse(array_slice($alerts, 0, 5) as $alert)
            @include('admin.d12._alert')
        @empty
            <div class="dash-alert is-fine"><i class="bi bi-check-circle-fill"></i><div>Mọi thứ đang ổn<small>Kho đủ hàng, không có lệch két, hủy món hay hoàn tiền bất thường trong kỳ.</small></div></div>
        @endforelse
        @if(count($alerts) > 5)
            <details class="border-top">
                <summary class="px-4 py-2 small fw-semibold text-primary" style="cursor: pointer">Xem thêm {{ count($alerts) - 5 }} việc</summary>
                @foreach(array_slice($alerts, 5) as $alert)
                    @include('admin.d12._alert')
                @endforeach
            </details>
        @endif
    </div></div>
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Bàn ({{ $live['tables']['total'] }})</h3></div>
        <div class="card-body">
            @if($live['tables']['total'] === 0)
                <div class="dash-empty"><strong>Chưa có dữ liệu</strong>Chưa tạo bàn nào.</div>
            @else
                <div class="seat-bar" aria-hidden="true">@foreach($seatColors as $status => $color)<i data-live-grow="tables.counts.{{ $status }}" style="flex-grow: {{ (int) $live['tables']['counts'][$status] }}; background: var({{ $color }})" @if((int) $live['tables']['counts'][$status] === 0) hidden @endif></i>@endforeach</div>
                <ul class="seat-list">@foreach($seatColors as $status => $color)<li><i style="background: var({{ $color }})"></i>{{ $live['tables']['labels'][$status] }}<strong data-live="tables.counts.{{ $status }}">{{ $live['tables']['counts'][$status] }}</strong></li>@endforeach</ul>
            @endif
        </div>
    </div></div>
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Đơn đang mở (<span data-live="orders.total">{{ $live['orders']['total'] }}</span>)</h3></div>
        <div class="card-body">
            <ul class="seat-list">
                <li>Món chờ pha<strong data-live="orders.kitchen.pending">{{ $live['orders']['kitchen']['pending'] }}</strong></li>
                <li>Món đang pha<strong data-live="orders.kitchen.preparing">{{ $live['orders']['kitchen']['preparing'] }}</strong></li>
                <li>Món chờ mang ra<strong data-live="orders.kitchen.ready">{{ $live['orders']['kitchen']['ready'] }}</strong></li>
            </ul>
            @if($live['orders']['total'] > 0)
                <hr class="my-2">
                <ul class="seat-list small">
                    @foreach($live['orders']['recent'] as $order)
                        <li>@if($order['url'])<a href="{{ $order['url'] }}">{{ $order['label'] }}</a>@else{{ $order['label'] }}@endif<span class="ms-auto text-muted">{{ $order['status'] }}</span></li>
                    @endforeach
                </ul>
            @endif
        </div>
        <div class="card-header border-top"><h3 class="h6 mb-0">Nhân viên đang làm (<span data-live="staff.count">{{ $live['staff']['count'] }}</span>)</h3></div>
        <div class="card-body small">
            @if($live['staff']['count'] === 0)
                <span class="text-muted">Chưa có ai chấm công vào ca hoặc mở ca bán.</span>
            @else
                <ul class="seat-list">@foreach($live['staff']['people'] as $person)<li>{{ $person['name'] }}<span class="ms-auto text-muted text-end">{{ implode(', ', $person['sources']) }}</span></li>@endforeach</ul>
            @endif
        </div>
    </div></div>
</div>

@if($fin)
    {{-- D12.07..D12.11, D12.14, D12.15: chỉ Chủ quán / Kế toán --}}
    @php
        $profitPoints = $fin['profit_series']['series'];
        $sameProfit = collect($profitPoints)->every(fn ($p) => $p['gross_profit'] === $p['operating_profit']);
        $expenseRows = array_map(fn ($row) => ['label' => $row['label'], 'value' => $row['amount']], $fin['expenses']['by_nature']);
        if ($fin['expenses']['waste'] !== 0) { $expenseRows[] = ['label' => 'Hao hụt / hủy sau pha (tách riêng)', 'value' => $fin['expenses']['waste']]; }
    @endphp
    <h2 class="section-title"><i class="bi bi-graph-up-arrow"></i>Lãi lỗ trong kỳ</h2>
    <div class="row g-3 mb-3">
        <div class="col-xl-7"><div class="card h-100">
            <div class="card-header"><h3 class="h6 mb-0">Từ doanh thu đến lợi nhuận</h3></div>
            <div class="card-body">
                <x-profit-bridge :steps="[
                    ['label' => 'Doanh thu thuần', 'amount' => $k['net_revenue'], 'total' => true],
                    ['label' => 'Giá vốn hàng bán', 'amount' => $fin['cogs']],
                    ['label' => 'Lợi nhuận gộp', 'amount' => $fin['profit']['gross_profit'], 'total' => true, 'note' => 'Biên gộp '.DashboardScope::formatBp($fin['profit']['gross_margin_bp'])],
                    ['label' => 'Chi phí hoạt động', 'amount' => $fin['expenses']['operating_total']],
                    ['label' => 'Hao hụt', 'amount' => $fin['expenses']['waste']],
                    ['label' => 'Lợi nhuận hoạt động', 'amount' => $fin['profit']['operating_profit'], 'total' => true, 'note' => 'Biên hoạt động '.DashboardScope::formatBp($fin['profit']['operating_margin_bp'])],
                ]"/>
                @if($fin['cogs_lines_without_cost'] > 0)
                    <div class="small text-warning-emphasis mt-2"><i class="bi bi-exclamation-triangle me-1"></i>Ước tính: {{ $fin['cogs_lines_without_cost'] }} dòng món chưa có dữ liệu tiêu hao kho</div>
                @endif
                <div class="dash-note mt-2">Tổng chi phí {{ $vnd($fin['total_costs']) }}. Thu nhập khác {{ $vnd($fin['expenses']['other_income']) }}, góp vốn {{ $vnd($fin['expenses']['capital_in']) }} và rút vốn {{ $vnd($fin['expenses']['capital_out']) }} không tính vào lãi lỗ. Chi phí và hao hụt tính cho toàn quán.</div>
            </div>
        </div></div>
        <div class="col-xl-5"><div class="card h-100">
            <div class="card-header"><h3 class="h6 mb-0">{{ $sameProfit ? 'Lợi nhuận gộp' : 'Lợi nhuận gộp và hoạt động' }} {{ $fin['profit_series']['granularity'] === 'day' ? 'theo ngày' : 'theo tháng' }}</h3></div>
            <div class="card-body">
                @if(collect($profitPoints)->every(fn ($p) => $p['revenue'] === 0 && $p['cogs'] === 0 && $p['expenses'] === 0))
                    <div class="dash-empty"><strong>Chưa có dữ liệu</strong></div>
                @elseif($sameProfit)
                    <x-column-chart label="Lợi nhuận gộp" :points="array_map(fn ($p) => ['label' => $p['label'], 'values' => [$p['gross_profit']]], $profitPoints)"/>
                    <div class="dash-note">Kỳ này chưa ghi chi phí hay hao hụt nên lợi nhuận hoạt động bằng lợi nhuận gộp.</div>
                @else
                    <x-column-chart label="Lợi nhuận" :legend="['Lợi nhuận gộp', 'Lợi nhuận hoạt động']" :points="array_map(fn ($p) => ['label' => $p['label'], 'values' => [$p['gross_profit'], $p['operating_profit']]], $profitPoints)"/>
                @endif
            </div>
        </div></div>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6"><div class="card h-100">
            <div class="card-header"><h3 class="h6 mb-0">Chi phí hoạt động theo nhóm</h3></div>
            @if($expenseRows === [])
                <div class="dash-empty"><strong>Chưa có dữ liệu</strong>Chưa có phiếu chi đã ghi sổ trong kỳ.</div>
            @else
                <x-rank-bars :rows="$expenseRows"/>
                @if(! empty($fin['expenses']['vouchers']))
                    <details class="border-top">
                        <summary class="px-4 py-2 small fw-semibold text-primary" style="cursor: pointer">Xem {{ count($fin['expenses']['vouchers']) }} phiếu chi</summary>
                        <div class="table-responsive"><table class="table table-sm small mb-0">
                            <thead><tr><th class="ps-4">Chứng từ</th><th>Ngày</th><th>Nhóm</th><th class="text-end pe-4">Số tiền</th></tr></thead>
                            <tbody>
                            @foreach($fin['expenses']['vouchers'] as $voucher)
                                <tr>
                                    <td class="ps-4">
                                        @if(\Illuminate\Support\Facades\Route::has('d08.vouchers.show'))<a href="{{ route('d08.vouchers.show', $voucher['id']) }}">{{ $voucher['code'] }}</a>@else{{ $voucher['code'] }}@endif
                                        <div class="text-muted">{{ \Illuminate\Support\Str::limit($voucher['description'], 50) }}</div>
                                    </td>
                                    <td>{{ VnDate::show($voucher['date']) }}</td>
                                    <td>{{ $voucher['category'] }}</td>
                                    <td class="text-end pe-4">{{ $vnd($voucher['amount']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table></div>
                    </details>
                @endif
            @endif
        </div></div>
        <div class="col-md-6 col-xl-3"><div class="card h-100">
            <div class="card-header"><h3 class="h6 mb-0">Số dư quỹ hiện tại</h3></div>
            @if(empty($fin['balances']['funds']))
                <div class="dash-empty"><strong>Chưa có dữ liệu</strong></div>
            @else
                <div class="card-body"><ul class="seat-list">
                    @foreach($fin['balances']['funds'] as $fund)<li>{{ $fund['label'] }}<strong @class(['text-danger' => $fund['balance'] < 0])>{{ $vnd($fund['balance']) }}</strong></li>@endforeach
                    <li class="border-top pt-2 mt-1 fw-semibold">Tổng<strong>{{ $vnd($fin['balances']['total']) }}</strong></li>
                </ul></div>
            @endif
        </div></div>
        <div class="col-md-6 col-xl-3"><div class="card h-100">
            <div class="card-header"><h3 class="h6 mb-0">Công nợ</h3></div>
            <div class="card-body"><ul class="seat-list">
                <li>Khách còn nợ quán<strong>{{ $vnd($fin['debts']['receivable_total']) }}</strong></li>
                <li>Quán còn phải trả<strong>{{ $vnd($fin['debts']['payable_total']) }}</strong></li>
                <li class="border-top pt-2 mt-1">Quá hạn ({{ $fin['debts']['overdue_count'] }} khoản)<strong @class(['text-danger' => $fin['debts']['overdue_total'] > 0])>{{ $vnd($fin['debts']['overdue_total']) }}</strong></li>
            </ul></div>
        </div></div>
    </div>
@endif

{{-- D12.16..D12.18 --}}
<h2 class="section-title"><i class="bi bi-cup-hot"></i>Món bán trong kỳ</h2>
<div class="row g-3 mb-4">
    <div class="col-lg-6 col-xl-{{ $fin ? 4 : 6 }}"><div class="card h-100">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
            <h3 class="h6 mb-0 me-auto">Bán chạy nhất</h3>
            <div class="btn-group btn-group-sm" role="group" aria-label="Xếp món theo">
                <a class="btn {{ $byRevenue ? 'btn-outline-secondary' : 'btn-primary' }}" href="{{ route('d12.index', ['product_sort' => 'quantity'] + $dates + $scope) }}">Số lượng</a>
                <a class="btn {{ $byRevenue ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('d12.index', ['product_sort' => 'revenue'] + $dates + $scope) }}">Doanh thu</a>
            </div>
        </div>
        @if(empty($data['top_products']))
            <div class="dash-empty"><strong>Chưa có dữ liệu</strong></div>
        @else
            <x-rank-bars numbered :money="$byRevenue" unit="món" :rows="array_map(fn ($row) => ['label' => $row['name'], 'value' => $byRevenue ? $row['revenue'] : $row['quantity'], 'note' => $byRevenue ? $row['quantity'].' món' : $vnd($row['revenue'])], $data['top_products'])"/>
        @endif
    </div></div>
    @if($fin)
        <div class="col-lg-6 col-xl-4"><div class="card h-100">
            <div class="card-header"><h3 class="h6 mb-0">Lãi gộp nhiều nhất</h3></div>
            @if(empty($fin['top_profit_products']))
                <div class="dash-empty"><strong>Chưa có dữ liệu</strong></div>
            @else
                <x-rank-bars numbered :rows="array_map(fn ($row) => ['label' => $row['name'], 'value' => $row['gross_profit'], 'note' => 'Biên '.DashboardScope::formatBp($row['margin_bp'])], $fin['top_profit_products'])"/>
            @endif
        </div></div>
    @endif
    <div class="col-lg-6 col-xl-{{ $fin ? 4 : 6 }}"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Bán chậm, nên xem lại</h3></div>
        @if(empty($data['slow_products']))
            <div class="dash-empty"><strong>Chưa có dữ liệu</strong>Chưa có món đang mở bán.</div>
        @else
            <div class="card-body"><ul class="seat-list">@foreach($data['slow_products'] as $row)<li>{{ $row['name'] }}<span class="ms-auto text-end text-nowrap {{ $row['quantity'] === 0 ? 'text-muted' : '' }}">{{ $row['quantity'] === 0 ? 'Chưa bán' : $row['quantity'].' món · '.$vnd($row['revenue']) }}</span></li>@endforeach</ul></div>
        @endif
    </div></div>
</div>

{{-- D12.19..D12.21 --}}
@php
    $hasGuests = collect($data['busy_hours'])->sum('guests') > 0;
    $busiest = collect($data['busy_hours'])->sortByDesc('orders')->first();
@endphp
<h2 class="section-title"><i class="bi bi-people"></i>Khách mua thế nào</h2>
<div class="row g-3 mb-4">
    <div class="col-xl-6"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Khung giờ đông khách</h3></div>
        <div class="card-body">
            @if(collect($data['busy_hours'])->sum('orders') === 0)
                <div class="dash-empty"><strong>Chưa có dữ liệu</strong></div>
            @else
                <div class="dash-note">Đông nhất lúc <strong>{{ $busiest['hour'] }}h</strong> với {{ $busiest['orders'] }} đơn hoàn tất.</div>
                <x-column-chart label="Số đơn hoàn tất theo giờ" :money="false" :unit="$hasGuests ? '' : 'đơn'" :height="180" :legend="$hasGuests ? ['Số đơn', 'Số khách đã ghi'] : ['Số đơn']" :points="array_map(fn ($h) => ['label' => $h['hour'].'h', 'values' => $hasGuests ? [$h['orders'], $h['guests']] : [$h['orders']]], $data['busy_hours'])"/>
            @endif
        </div>
    </div></div>
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Khách trả tiền bằng</h3></div>
        @if(empty($data['payment_methods']))
            <div class="dash-empty"><strong>Chưa có dữ liệu</strong></div>
        @else
            <x-rank-bars :rows="array_map(fn ($row) => ['label' => $row['label'], 'value' => $row['net'], 'note' => $row['refunded'] > 0 ? 'Thu '.$vnd($row['collected']).' · hoàn '.$vnd($row['refunded']) : ''], $data['payment_methods'])"/>
        @endif
    </div></div>
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Kênh bán hàng</h3></div>
        <x-rank-bars :rows="array_map(fn ($row) => ['label' => $row['label'], 'value' => $row['revenue'], 'note' => $row['orders'].' đơn hoàn tất'], $data['channels'])"/>
    </div></div>
</div>
</div>

<script>
    (function () {
        var form = document.querySelector('[data-period-form]');
        form.querySelectorAll('input[type="date"]').forEach(function (input) {
            input.addEventListener('change', function () { form.elements.period.value = 'custom'; });
        });

        // D12.28: làm mới phần "Ngay lúc này" mỗi 60 giây khi trang đang hiển thị (chỉ đọc, dùng phiên đăng nhập hiện tại).
        var url = @json(route('d12.live', request()->only(['channel', 'branch_id'])));
        function pick(obj, path) { return path.split('.').reduce(function (o, k) { return o == null ? undefined : o[k]; }, obj); }
        function refresh() {
            if (document.hidden) { return; }
            fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (json) {
                    if (!json) { return; }
                    document.querySelectorAll('[data-live]').forEach(function (el) {
                        var value = pick(json.data, el.getAttribute('data-live'));
                        if (value !== undefined) { el.textContent = value; }
                    });
                    document.querySelectorAll('[data-live-grow]').forEach(function (el) {
                        var value = Number(pick(json.data, el.getAttribute('data-live-grow'))) || 0;
                        el.style.flexGrow = value;
                        el.hidden = value === 0;
                    });
                    var stamp = document.querySelector('[data-live-generated]');
                    if (stamp) { stamp.textContent = json.generated_at; }
                })
                .catch(function () {});
        }
        setInterval(refresh, 60000);
    })();
</script>
@endsection
