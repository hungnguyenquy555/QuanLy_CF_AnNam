@extends('layouts.metis')
@section('title', 'Dashboard tổng quan · '.$shop['shop_name'])
@section('topbar', 'Dashboard tổng quan (D12)')

@use('App\Domains\Management\Services\D12_Dashboard\DashboardScope')
@use('App\Domains\Shared\MoneyService')
@php
    $vnd = fn (?int $v): string => $v === null ? '—' : MoneyService::formatVnd($v);
    $k = $data['kpis'];
    $f = $data['filters'];
    $fin = $data['finance'] ?? null;
    $live = $data['live'];
    $granularityLabel = ['hour' => 'theo giờ', 'day' => 'theo ngày', 'month' => 'theo tháng'][$f['granularity']];
@endphp

@section('content')
<x-page-header
    title="Dashboard tổng quan"
    subtitle="Số liệu kinh doanh theo ngày kinh doanh (múi giờ {{ config('app.timezone') }}). Doanh thu ghi nhận khi đơn hoàn tất, đã trừ giảm giá và hoàn tiền; đơn demo, góp vốn, chuyển quỹ, cọc đặt bàn không tính vào doanh thu."
/>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3 small">
    <span class="text-muted">Cập nhật lúc <strong data-live-generated>{{ $data['generated_at'] }}</strong></span>
    @if($data['provisional'])
        <span class="badge bg-warning-subtle text-warning-emphasis" title="Kỳ xem gồm hôm nay: đơn đang mở, phiếu chưa ghi sổ chưa được tính.">Số liệu tạm tính · chưa chốt</span>
    @endif
    <a class="btn btn-sm btn-outline-secondary ms-auto" href="{{ request()->fullUrl() }}"><i class="bi bi-arrow-clockwise"></i> Làm mới</a>
</div>

<form method="get" action="{{ route('d12.index') }}" class="card card-body mb-4">
    <div class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d12-period">Kỳ xem</label>
            <select class="form-select form-select-sm" id="d12-period" name="period">
                @foreach($periods as $key => $label)<option value="{{ $key }}" @selected($period === $key)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d12-from">Từ ngày</label>
            <input class="form-control form-control-sm" type="date" id="d12-from" name="from" value="{{ $f['from'] }}">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d12-to">Đến ngày</label>
            <input class="form-control form-control-sm" type="date" id="d12-to" name="to" value="{{ $f['to'] }}">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d12-channel">Kênh</label>
            <select class="form-select form-select-sm" id="d12-channel" name="channel">
                <option value="">Tất cả kênh</option>
                @foreach($channels as $key => $label)<option value="{{ $key }}" @selected($f['channel'] === $key)>{{ $label }}</option>@endforeach
            </select>
        </div>
        @if(count($branches) > 1)
            <div class="col-6 col-md-2">
                <label class="form-label small mb-1" for="d12-branch">Cơ sở</label>
                <select class="form-select form-select-sm" id="d12-branch" name="branch_id">
                    <option value="">Tất cả cơ sở được phép</option>
                    @foreach($branches as $id => $name)<option value="{{ $id }}" @selected((int) $f['branch_id'] === $id)>{{ $name }}</option>@endforeach
                </select>
            </div>
        @endif
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d12-sort">Xếp món bán chạy theo</label>
            <select class="form-select form-select-sm" id="d12-sort" name="product_sort">
                <option value="quantity" @selected($f['product_sort'] === 'quantity')>Số lượng</option>
                <option value="revenue" @selected($f['product_sort'] === 'revenue')>Doanh thu</option>
            </select>
        </div>
        <div class="col-12 col-md-auto"><button class="btn btn-sm btn-primary w-100" type="submit">Xem</button></div>
    </div>
    @if($errors->any())
        <div class="alert alert-danger py-2 small mt-2 mb-0">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    @endif
    <div class="small text-muted mt-2">Kỳ đang xem: {{ \Carbon\Carbon::parse($f['from'])->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($f['to'])->format('d/m/Y') }}{{ $f['channel'] ? ' · '.$channels[$f['channel']] : '' }}</div>
</form>

{{-- D12.01..D12.06, D12.12 --}}
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Doanh thu hôm nay</div>
        <div class="h5 mb-0">{{ $vnd($data['today']['net_revenue']) }}</div>
        <div class="small text-muted">{{ $data['today']['orders'] }} đơn hoàn tất</div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Doanh thu tháng này</div>
        <div class="h5 mb-0">{{ $vnd($data['month']['net_revenue']) }}</div>
        <div class="small text-muted">{{ $data['month']['orders'] }} đơn hoàn tất</div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Doanh thu thuần trong kỳ</div>
        <div class="h5 mb-0">{{ $vnd($k['net_revenue']) }}</div>
        <div class="small">
            @if($data['comparison']['change_bp'] === null)
                <span class="text-muted">Kỳ trước ({{ $data['comparison']['previous_from'] }} → {{ $data['comparison']['previous_to'] }}) không có doanh thu để so sánh</span>
            @else
                <span class="{{ $data['comparison']['change_bp'] >= 0 ? 'text-success' : 'text-danger' }}">{{ DashboardScope::formatBp($data['comparison']['change_bp'], true) }}</span>
                <span class="text-muted">so với kỳ trước ({{ $vnd($data['comparison']['previous_net_revenue']) }})</span>
            @endif
        </div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Giá trị đơn trung bình</div>
        <div class="h5 mb-0">{{ $vnd($k['average_order_value']) }}</div>
        <div class="small text-muted">Gộp {{ $vnd($k['gross']) }} · giảm giá {{ $vnd($k['discounts']) }} · hoàn {{ $vnd($k['revenue_refunds']) }}</div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Đơn hàng trong kỳ</div>
        <div class="h5 mb-0">{{ $data['orders_by_status']['completed'] }} <span class="small text-muted">hoàn tất</span></div>
        <div class="small text-muted">{{ $data['orders_by_status']['processing'] }} đang xử lý · {{ $data['orders_by_status']['cancelled'] }} đã hủy</div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Số món đã bán</div>
        <div class="h5 mb-0">{{ number_format($k['items_sold'], 0, ',', '.') }}</div>
        <div class="small text-muted">Đã trừ {{ $k['items_returned'] }} món hoàn</div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Lượt khách</div>
        @if($k['guests'] === null)
            <div class="h6 mb-0 text-muted">Chưa đủ dữ liệu</div>
            <div class="small text-muted">Nhân viên chưa ghi số khách cho đơn nào trong kỳ.</div>
        @else
            <div class="h5 mb-0">{{ number_format($k['guests'], 0, ',', '.') }}</div>
            <div class="small text-muted">Ghi nhận trên {{ $k['guests_recorded_orders'] }}/{{ $k['completed_orders'] }} đơn</div>
        @endif
    </div></div></div>
</div>

@if($fin)
    {{-- D12.07..D12.11: chỉ Chủ quán / Kế toán --}}
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Giá vốn hàng bán</div>
            <div class="h5 mb-0">{{ $vnd($fin['cogs']) }}</div>
            @if($fin['cogs_lines_without_cost'] > 0)
                <div class="small text-warning">Ước tính: {{ $fin['cogs_lines_without_cost'] }} dòng món chưa có dữ liệu tiêu hao kho</div>
            @endif
        </div></div></div>
        <div class="col-6 col-lg"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Chi phí hoạt động</div>
            <div class="h5 mb-0">{{ $vnd($fin['expenses']['operating_total']) }}</div>
            <div class="small text-muted">Hao hụt tách riêng: {{ $vnd($fin['expenses']['waste']) }}</div>
        </div></div></div>
        <div class="col-6 col-lg"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Lợi nhuận gộp</div>
            <div class="h5 mb-0 {{ $fin['profit']['gross_profit'] < 0 ? 'text-danger' : '' }}">{{ $vnd($fin['profit']['gross_profit']) }}</div>
            <div class="small text-muted">Biên gộp {{ DashboardScope::formatBp($fin['profit']['gross_margin_bp']) }}</div>
        </div></div></div>
        <div class="col-6 col-lg"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Lợi nhuận hoạt động</div>
            <div class="h5 mb-0 {{ $fin['profit']['operating_profit'] < 0 ? 'text-danger' : '' }}">{{ $vnd($fin['profit']['operating_profit']) }}</div>
            <div class="small text-muted">Biên hoạt động {{ DashboardScope::formatBp($fin['profit']['operating_margin_bp']) }}</div>
        </div></div></div>
        <div class="col-12 col-lg"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Tổng chi phí (giá vốn + hoạt động + hao hụt)</div>
            <div class="h5 mb-0">{{ $vnd($fin['total_costs']) }}</div>
            <div class="small text-muted">Thu nhập khác (không tính vào KPI): {{ $vnd($fin['expenses']['other_income']) }}</div>
        </div></div></div>
    </div>
    <div class="small text-muted mb-4">Chi phí hoạt động và hao hụt tính cho toàn quán, không lọc theo kênh/cơ sở. Góp vốn ({{ $vnd($fin['expenses']['capital_in']) }}), rút vốn ({{ $vnd($fin['expenses']['capital_out']) }}), nhập kho, mua tài sản, trả nợ và chuyển quỹ không phải chi phí.</div>
@endif

{{-- D12.13 --}}
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Biểu đồ doanh thu thuần {{ $granularityLabel }}</h2></div>
    <div class="card-body">
        @if(collect($data['revenue_series'])->every(fn ($p) => $p['revenue'] === 0 && $p['orders'] === 0))
            <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa có đơn hoàn tất trong kỳ.</div></div>
        @else
            @include('admin.d12._bars', [
                'series' => array_map(fn ($p) => ['label' => $p['label'], 'values' => [$p['revenue']]], $data['revenue_series']),
                'legend' => ['Doanh thu thuần'],
                'ariaLabel' => 'Biểu đồ doanh thu',
            ])
        @endif
    </div>
</div>

@if($fin)
    <div class="row g-3 mb-4">
        {{-- D12.14 --}}
        <div class="col-lg-6"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Chi phí hoạt động theo nhóm</h2></div>
            <div class="card-body">
                @if(empty($fin['expenses']['by_nature']) && $fin['expenses']['waste'] === 0)
                    <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa có phiếu chi đã ghi sổ trong kỳ.</div></div>
                @else
                    @php $maxExpense = max(1, collect($fin['expenses']['by_nature'])->max('amount') ?? 0, $fin['expenses']['waste']); @endphp
                    @foreach($fin['expenses']['by_nature'] as $row)
                        <div class="mb-2">
                            <div class="d-flex justify-content-between small"><span>{{ $row['label'] }}</span><span class="fw-semibold">{{ $vnd($row['amount']) }}</span></div>
                            <div class="progress" style="height:6px"><div class="progress-bar" style="width: {{ intdiv(max(0, $row['amount']) * 100, $maxExpense) }}%"></div></div>
                        </div>
                    @endforeach
                    <div class="mb-2">
                        <div class="d-flex justify-content-between small"><span>Hao hụt / hủy sau pha (tách riêng)</span><span class="fw-semibold">{{ $vnd($fin['expenses']['waste']) }}</span></div>
                        <div class="progress" style="height:6px"><div class="progress-bar bg-warning" style="width: {{ intdiv(max(0, $fin['expenses']['waste']) * 100, $maxExpense) }}%"></div></div>
                    </div>
                    @if(! empty($fin['expenses']['vouchers']))
                        <div class="table-responsive mt-3">
                            <table class="table table-sm small mb-0">
                                <thead><tr><th>Chứng từ</th><th>Ngày</th><th>Nhóm</th><th class="text-end">Số tiền</th></tr></thead>
                                <tbody>
                                @foreach($fin['expenses']['vouchers'] as $voucher)
                                    <tr>
                                        <td>
                                            @if(\Illuminate\Support\Facades\Route::has('d08.vouchers.show'))
                                                <a href="{{ route('d08.vouchers.show', $voucher['id']) }}">{{ $voucher['code'] }}</a>
                                            @else
                                                {{ $voucher['code'] }}
                                            @endif
                                            <div class="text-muted">{{ \Illuminate\Support\Str::limit($voucher['description'], 50) }}</div>
                                        </td>
                                        <td>{{ $voucher['date'] }}</td>
                                        <td>{{ $voucher['category'] }}</td>
                                        <td class="text-end">{{ $vnd($voucher['amount']) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif
            </div>
        </div></div>
        {{-- D12.15 --}}
        <div class="col-lg-6"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Lợi nhuận gộp &amp; hoạt động {{ $fin['profit_series']['granularity'] === 'day' ? 'theo ngày' : 'theo tháng' }}</h2></div>
            <div class="card-body">
                @if(collect($fin['profit_series']['series'])->every(fn ($p) => $p['revenue'] === 0 && $p['cogs'] === 0 && $p['expenses'] === 0))
                    <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
                @else
                    @include('admin.d12._bars', [
                        'series' => array_map(fn ($p) => ['label' => $p['label'], 'values' => [$p['gross_profit'], $p['operating_profit']]], $fin['profit_series']['series']),
                        'legend' => ['Lợi nhuận gộp', 'Lợi nhuận hoạt động'],
                        'colors' => ['#198754', '#0d6efd'],
                        'ariaLabel' => 'Biểu đồ lợi nhuận',
                    ])
                @endif
            </div>
        </div></div>
    </div>
@endif

<div class="row g-3 mb-4">
    {{-- D12.16 --}}
    <div class="col-lg-{{ $fin ? 4 : 6 }}"><div class="card h-100">
        <div class="card-header"><h2 class="h6 mb-0">Top món bán chạy ({{ $f['product_sort'] === 'revenue' ? 'theo doanh thu' : 'theo số lượng' }})</h2></div>
        @if(empty($data['top_products']))
            <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
        @else
            <div class="table-responsive"><table class="table table-sm mb-0 small">
                <thead><tr><th class="ps-3">Món</th><th class="text-end">SL</th><th class="text-end pe-3">Doanh thu</th></tr></thead>
                <tbody>@foreach($data['top_products'] as $row)<tr><td class="ps-3">{{ $row['name'] }}</td><td class="text-end">{{ $row['quantity'] }}</td><td class="text-end pe-3">{{ $vnd($row['revenue']) }}</td></tr>@endforeach</tbody>
            </table></div>
        @endif
    </div></div>
    @if($fin)
        {{-- D12.17 --}}
        <div class="col-lg-4"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Top món lãi gộp cao (theo số tiền)</h2></div>
            @if(empty($fin['top_profit_products']))
                <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
            @else
                <div class="table-responsive"><table class="table table-sm mb-0 small">
                    <thead><tr><th class="ps-3">Món</th><th class="text-end">Lãi gộp</th><th class="text-end pe-3">Biên</th></tr></thead>
                    <tbody>@foreach($fin['top_profit_products'] as $row)<tr><td class="ps-3">{{ $row['name'] }}</td><td class="text-end">{{ $vnd($row['gross_profit']) }}</td><td class="text-end pe-3">{{ DashboardScope::formatBp($row['margin_bp']) }}</td></tr>@endforeach</tbody>
                </table></div>
            @endif
        </div></div>
    @endif
    {{-- D12.18 --}}
    <div class="col-lg-{{ $fin ? 4 : 6 }}"><div class="card h-100">
        <div class="card-header"><h2 class="h6 mb-0">Món bán chậm trong kỳ</h2></div>
        @if(empty($data['slow_products']))
            <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa có món đang mở bán.</div></div>
        @else
            <div class="table-responsive"><table class="table table-sm mb-0 small">
                <thead><tr><th class="ps-3">Món đang mở bán</th><th class="text-end">SL</th><th class="text-end pe-3">Doanh thu</th></tr></thead>
                <tbody>@foreach($data['slow_products'] as $row)<tr><td class="ps-3">{{ $row['name'] }}</td><td class="text-end">{{ $row['quantity'] }}</td><td class="text-end pe-3">{{ $vnd($row['revenue']) }}</td></tr>@endforeach</tbody>
            </table></div>
        @endif
    </div></div>
</div>

<div class="row g-3 mb-4">
    {{-- D12.19 --}}
    <div class="col-lg-6"><div class="card h-100">
        <div class="card-header"><h2 class="h6 mb-0">Khung giờ đông khách (số đơn hoàn tất theo giờ)</h2></div>
        <div class="card-body">
            @if(collect($data['busy_hours'])->sum('orders') === 0)
                <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
            @else
                @include('admin.d12._bars', [
                    'series' => array_map(fn ($h) => ['label' => $h['hour'].'h', 'values' => [$h['orders'], $h['guests']]], $data['busy_hours']),
                    'legend' => ['Số đơn', 'Số khách đã ghi'],
                    'colors' => ['#6f42c1', '#20c997'],
                    'money' => false,
                    'ariaLabel' => 'Biểu đồ khung giờ',
                ])
            @endif
        </div>
    </div></div>
    <div class="col-lg-6">
        {{-- D12.20 --}}
        <div class="card mb-3">
            <div class="card-header"><h2 class="h6 mb-0">Thực thu theo phương thức thanh toán</h2></div>
            @if(empty($data['payment_methods']))
                <div class="card-body text-center text-muted py-3"><strong>Chưa có dữ liệu</strong></div>
            @else
                <div class="table-responsive"><table class="table table-sm mb-0 small">
                    <thead><tr><th class="ps-3">Phương thức</th><th class="text-end">Đã thu</th><th class="text-end">Hoàn</th><th class="text-end pe-3">Thực thu</th></tr></thead>
                    <tbody>@foreach($data['payment_methods'] as $row)<tr><td class="ps-3">{{ $row['label'] }}</td><td class="text-end">{{ $vnd($row['collected']) }}</td><td class="text-end">{{ $vnd($row['refunded']) }}</td><td class="text-end pe-3 fw-semibold">{{ $vnd($row['net']) }}</td></tr>@endforeach</tbody>
                </table></div>
            @endif
        </div>
        {{-- D12.21 --}}
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Kênh bán hàng</h2></div>
            <div class="table-responsive"><table class="table table-sm mb-0 small">
                <thead><tr><th class="ps-3">Kênh</th><th class="text-end">Đơn hoàn tất</th><th class="text-end pe-3">Doanh thu thuần</th></tr></thead>
                <tbody>@foreach($data['channels'] as $row)<tr><td class="ps-3">{{ $row['label'] }}</td><td class="text-end">{{ $row['orders'] }}</td><td class="text-end pe-3">{{ $vnd($row['revenue']) }}</td></tr>@endforeach</tbody>
            </table></div>
        </div>
    </div>
</div>

<h2 class="h6 text-uppercase text-muted mb-2">Tình trạng hiện tại</h2>
<div class="row g-3 mb-4">
    {{-- D12.22 --}}
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Bàn ({{ $live['tables']['total'] }})</h3></div>
        @if($live['tables']['total'] === 0)
            <div class="card-body text-center text-muted"><strong>Chưa có dữ liệu</strong></div>
        @else
            <ul class="list-group list-group-flush small">
                @foreach(['free', 'serving', 'pending_payment', 'locked', 'reserved', 'joined', 'inactive'] as $status)
                    <li class="list-group-item d-flex justify-content-between"><span>{{ $live['tables']['labels'][$status] }}</span><strong data-live="tables.counts.{{ $status }}">{{ $live['tables']['counts'][$status] }}</strong></li>
                @endforeach
            </ul>
        @endif
    </div></div>
    {{-- D12.23 --}}
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Đơn đang mở (<span data-live="orders.total">{{ $live['orders']['total'] }}</span>)</h3></div>
        <div class="card-body small">
            <div class="mb-2 text-muted">Món chờ pha <strong data-live="orders.kitchen.pending">{{ $live['orders']['kitchen']['pending'] }}</strong> · đang pha <strong data-live="orders.kitchen.preparing">{{ $live['orders']['kitchen']['preparing'] }}</strong> · chờ mang ra <strong data-live="orders.kitchen.ready">{{ $live['orders']['kitchen']['ready'] }}</strong></div>
            @if($live['orders']['total'] === 0)
                <div class="text-center text-muted"><strong>Chưa có dữ liệu</strong></div>
            @else
                @foreach($live['orders']['by_status'] as $status => $count)
                    <div class="d-flex justify-content-between"><span>{{ $status }}</span><strong>{{ $count }}</strong></div>
                @endforeach
                <hr class="my-2">
                @foreach($live['orders']['recent'] as $order)
                    <div class="d-flex justify-content-between gap-2">
                        <span>@if($order['url'])<a href="{{ $order['url'] }}">{{ $order['label'] }}</a>@else{{ $order['label'] }}@endif</span>
                        <span class="text-muted">{{ $order['status'] }}</span>
                    </div>
                @endforeach
            @endif
        </div>
    </div></div>
    {{-- D12.24 --}}
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Nhân viên đang làm (<span data-live="staff.count">{{ $live['staff']['count'] }}</span>)</h3></div>
        <div class="card-body small">
            @if($live['staff']['count'] === 0)
                <div class="text-center text-muted"><strong>Chưa có dữ liệu</strong><div>Không có phiên chấm công hoặc ca bán đang mở.</div></div>
            @else
                @foreach($live['staff']['people'] as $person)
                    <div class="d-flex justify-content-between gap-2"><span>{{ $person['name'] }}</span><span class="text-muted">{{ implode(', ', $person['sources']) }}</span></div>
                @endforeach
            @endif
            <div class="text-muted mt-2">Nguồn: chấm công (D06) và ca bán / két (B06).</div>
        </div>
    </div></div>
    {{-- D12.25 --}}
    <div class="col-md-6 col-xl-3"><div class="card h-100">
        <div class="card-header"><h3 class="h6 mb-0">Cảnh báo tồn kho</h3></div>
        <div class="card-body small">
            @if(empty($live['stock_alerts']['low']) && empty($live['stock_alerts']['expiring']) && empty($live['stock_alerts']['expired']))
                <div class="text-center text-muted"><strong>Chưa có dữ liệu</strong><div>Không có nguyên liệu dưới ngưỡng hay lô sắp hết hạn.</div></div>
            @else
                @foreach($live['stock_alerts']['low'] as $row)
                    <div class="text-danger">Dưới ngưỡng: {{ $row['ingredient'] }} ({{ $row['scope'] }}) còn {{ $row['quantity'] }} / ngưỡng {{ $row['threshold'] }}</div>
                @endforeach
                @foreach($live['stock_alerts']['expired'] as $row)
                    <div class="text-danger">Đã hết hạn: {{ $row['ingredient'] }} {{ $row['lot_code'] }} ({{ $row['quantity'] }}, {{ $row['expires_on'] }}){{ isset($row['value']) ? ' · '.$vnd($row['value']) : '' }}</div>
                @endforeach
                @foreach($live['stock_alerts']['expiring'] as $row)
                    <div class="text-warning">Sắp hết hạn ≤ {{ $live['stock_alerts']['expiry_days'] }} ngày: {{ $row['ingredient'] }} {{ $row['lot_code'] }} ({{ $row['quantity'] }}, {{ $row['expires_on'] }}){{ isset($row['value']) ? ' · '.$vnd($row['value']) : '' }}</div>
                @endforeach
            @endif
        </div>
    </div></div>
</div>

{{-- D12.26 --}}
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Cảnh báo bất thường trong kỳ</h2></div>
    @if(empty($data['anomalies']))
        <div class="card-body text-center text-muted py-3"><strong>Chưa có dữ liệu</strong><div class="small">Không phát hiện lệch két, hủy món hay hoàn tiền bất thường.</div></div>
    @else
        <ul class="list-group list-group-flush small">
            @foreach($data['anomalies'] as $alert)
                <li class="list-group-item">
                    <span class="badge {{ $alert['level'] === 'danger' ? 'bg-danger-subtle text-danger-emphasis' : 'bg-warning-subtle text-warning-emphasis' }}">{{ $alert['level'] === 'danger' ? 'Nghiêm trọng' : 'Cần xem' }}</span>
                    @if($alert['url'])<a href="{{ $alert['url'] }}">{{ $alert['title'] }}</a>@else<strong>{{ $alert['title'] }}</strong>@endif
                    <div class="text-muted">{{ $alert['detail'] }}</div>
                </li>
            @endforeach
        </ul>
    @endif
</div>

@if($fin)
    <div class="row g-3 mb-4">
        <div class="col-md-6"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Số dư quỹ hiện tại (sổ quỹ D09)</h2></div>
            @if(empty($fin['balances']['funds']))
                <div class="card-body text-center text-muted"><strong>Chưa có dữ liệu</strong></div>
            @else
                <ul class="list-group list-group-flush small">
                    @foreach($fin['balances']['funds'] as $fund)
                        <li class="list-group-item d-flex justify-content-between"><span>{{ $fund['label'] }}</span><strong>{{ $vnd($fund['balance']) }}</strong></li>
                    @endforeach
                    <li class="list-group-item d-flex justify-content-between"><span>Tổng</span><strong>{{ $vnd($fin['balances']['total']) }}</strong></li>
                </ul>
            @endif
        </div></div>
        <div class="col-md-6"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Công nợ (D10)</h2></div>
            <ul class="list-group list-group-flush small">
                <li class="list-group-item d-flex justify-content-between"><span>Phải thu</span><strong>{{ $vnd($fin['debts']['receivable_total']) }}</strong></li>
                <li class="list-group-item d-flex justify-content-between"><span>Phải trả (gồm NCC)</span><strong>{{ $vnd($fin['debts']['payable_total']) }}</strong></li>
                <li class="list-group-item d-flex justify-content-between"><span>Quá hạn ({{ $fin['debts']['overdue_count'] }} khoản)</span><strong class="text-danger">{{ $vnd($fin['debts']['overdue_total']) }}</strong></li>
            </ul>
        </div></div>
    </div>
@endif

<script>
    (function () {
        // D12.28: làm mới phần "Tình trạng hiện tại" mỗi 60 giây khi trang đang hiển thị (chỉ đọc, dùng phiên đăng nhập hiện tại).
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
                    var stamp = document.querySelector('[data-live-generated]');
                    if (stamp) { stamp.textContent = json.generated_at; }
                })
                .catch(function () {});
        }
        setInterval(refresh, 60000);
    })();
</script>
@endsection
