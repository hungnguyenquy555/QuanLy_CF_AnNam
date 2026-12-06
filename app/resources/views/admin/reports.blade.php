@extends('layouts.metis')
@section('title', 'Báo cáo · '.$shop['shop_name'])
@section('topbar', 'Báo cáo')
@section('content')
@php
    $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫';
    $today = now()->toDateString();
    $ranges = [
        'Hôm nay' => [$today, $today],
        'Hôm qua' => [now()->subDay()->toDateString(), now()->subDay()->toDateString()],
        '7 ngày' => [now()->subDays(6)->toDateString(), $today],
        'Tháng này' => [now()->startOfMonth()->toDateString(), $today],
        'Tháng trước' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
    ];
@endphp
<x-page-header title="Báo cáo bán hàng" subtitle="Chỉ tính đơn thật. Doanh thu theo lúc đơn hoàn tất; tiền thu theo lúc thu.">
    <div class="dropdown">
        <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download me-1"></i> Xuất CSV</button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="{{ route('admin.reports', ['from' => $from, 'to' => $to, 'export' => 'daily']) }}"><i class="bi bi-calendar3 me-2"></i>Theo ngày</a></li>
            <li><a class="dropdown-item" href="{{ route('admin.reports', ['from' => $from, 'to' => $to, 'export' => 'products']) }}"><i class="bi bi-cup-hot me-2"></i>Theo món</a></li>
        </ul>
    </div>
</x-page-header>

<form method="get" class="filter-bar">
    <div class="chip-row align-self-center me-auto">
        @foreach($ranges as $label => [$rangeFrom, $rangeTo])
            <a class="chip {{ $rangeFrom === $from && $rangeTo === $to ? 'is-active' : '' }}" href="{{ route('admin.reports', ['from' => $rangeFrom, 'to' => $rangeTo]) }}">{{ $label }}</a>
        @endforeach
    </div>
    <div class="filter-field"><label for="from">Từ ngày</label><input class="form-control form-control-sm" type="date" id="from" name="from" value="{{ $from }}"></div>
    <div class="filter-field"><label for="to">Đến ngày</label><input class="form-control form-control-sm" type="date" id="to" name="to" value="{{ $to }}"></div>
    <button class="btn btn-sm btn-outline-secondary">Xem</button>
</form>

<div class="stat-strip">
    <div class="stat"><span class="stat-label">Doanh thu thuần</span><span class="stat-value">{{ $money($summary['net_sales']) }}</span><span class="stat-note">Tiền món − giảm giá − hoàn tiền</span></div>
    <div class="stat"><span class="stat-label">Tiền mặt thu được</span><span class="stat-value">{{ $money($summary['collected_cash']) }}</span><span class="stat-note">Đã trừ hoàn tiền mặt</span></div>
    <div class="stat"><span class="stat-label">Chuyển khoản thu được</span><span class="stat-value">{{ $money($summary['collected_transfer']) }}</span><span class="stat-note">Đã trừ hoàn chuyển khoản</span></div>
    <div class="stat"><span class="stat-label">Lợi nhuận gộp ước tính</span><span class="stat-value">{{ $money($summary['gross_profit']) }}</span><span class="stat-note">Doanh thu thuần − giá vốn − hao hụt (gồm món hủy sau khi pha)</span></div>
    <div class="stat"><span class="stat-label">Lợi nhuận ròng lõi</span><span class="stat-value">{{ $money($summary['net_profit']) }}</span><span class="stat-note">Lợi nhuận gộp − chi phí hoạt động + thu nhập khác</span></div>
</div>

@if(count($days) > 1)
@php
    $dn = count($days);
    $dmax = max(array_map(fn ($d) => $d['gross'] - $d['discounts'], $days)) ?: 0;
    $every = (int) ceil($dn / 12);
    $dayPoints = collect($days)->map(fn ($d, $i) => [
        'value' => $d['gross'] - $d['discounts'],
        'tip' => \Carbon\Carbon::parse($d['date'])->format('d/m').' · '.$money($d['gross'] - $d['discounts']).' · '.$d['orders'].' đơn',
        'axis' => ($dn - 1 - $i) % $every === 0 ? \Carbon\Carbon::parse($d['date'])->format('d/m') : null,
        'label' => $dmax > 0 && ($d['gross'] - $d['discounts']) === $dmax ? ($dmax >= 1000000 ? rtrim(rtrim(number_format($dmax / 1000000, 1, ',', '.'), '0'), ',').' tr' : number_format($dmax / 1000, 0, ',', '.').'k') : null,
        'strong' => $dmax > 0 && ($d['gross'] - $d['discounts']) === $dmax,
    ])->all();
@endphp
<div class="card viz-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-baseline flex-wrap gap-2">
        <h2 class="h6 mb-0"><i class="bi bi-bar-chart-line me-2"></i>Doanh thu theo ngày</h2>
        <span class="small text-muted">Di chuột lên cột để xem số đơn · cột đậm là ngày cao nhất</span>
    </div>
    <div class="card-body"><x-bar-chart :points="$dayPoints" :width="1100" :height="240" label="Biểu đồ cột doanh thu thuần theo ngày"/></div>
</div>
@endif

<div class="row g-4 mb-4">
    <div class="col-xxl-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-list-check me-2"></i>Tổng hợp</h2></div>
            <ul class="list-group list-group-flush">
                <li class="list-group-item d-flex justify-content-between"><span>Đơn hoàn tất</span><strong>{{ $summary['orders'] }}</strong></li>
                <li class="list-group-item d-flex justify-content-between"><span>Tiền món</span><span>{{ $money($summary['gross']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>− Giảm giá</span><span>{{ $money($summary['discounts']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>− Hoàn tiền trừ vào doanh thu</span><span>{{ $money($summary['refunds']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between fw-semibold"><span>= Doanh thu thuần</span><span>{{ $money($summary['net_sales']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Giá trị trung bình / đơn</span><span>{{ $money($summary['average']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Giá vốn món đã bán</span><span>{{ $money($summary['cogs']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Hao hụt do hủy món sau khi pha</span><span>{{ $money($summary['cancelled_after_prep']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Hao hụt ghi nhận</span><span>{{ $money($summary['waste']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Chênh lệch kiểm kê</span><span class="{{ $summary['stocktake'] < 0 ? 'text-danger' : '' }}">{{ $money($summary['stocktake']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between fw-semibold"><span>Lợi nhuận gộp ước tính</span><span>{{ $money($summary['gross_profit']) }}</span></li>
            </ul>
            <div class="card-footer small text-muted">Giá vốn chỉ đúng khi món có công thức và nguyên liệu được nhập kèm giá.</div>
        </div>
    </div>
    <div class="col-xxl-8">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-calendar3 me-2"></i>Theo ngày</h2></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-nowrap small">
                    <thead><tr><th class="ps-3">Ngày</th><th class="text-end">Đơn</th><th class="text-end">Tiền món</th><th class="text-end">Giảm</th><th class="text-end">Hoàn</th><th class="text-end">Tiền mặt</th><th class="text-end pe-3">Chuyển khoản</th></tr></thead>
                    <tbody>
                    @foreach($days as $day)
                        <tr>
                            <td class="ps-3 text-nowrap">{{ \Carbon\Carbon::parse($day['date'])->format('d/m/Y') }}</td>
                            <td class="text-end">{{ $day['orders'] }}</td>
                            <td class="text-end">{{ $money($day['gross']) }}</td>
                            <td class="text-end">{{ $money($day['discounts']) }}</td>
                            <td class="text-end">{{ $money($day['refunds']) }}</td>
                            <td class="text-end">{{ $money($day['cash']) }}</td>
                            <td class="text-end pe-3">{{ $money($day['transfer']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-cup-hot me-2"></i>Món bán chạy</h2></div>
            @if($products->isEmpty())
                <div class="card-body text-muted small py-4 text-center">Chưa có món nào trong khoảng này.</div>
            @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th class="ps-3">Món</th><th class="text-end">SL</th><th class="text-end pe-3">Doanh thu (sau giảm giá)</th></tr></thead>
                    <tbody>
                    @foreach($products->take(20) as $product)
                        <tr><td class="ps-3"><span class="ops-dish align-items-center"><x-dish-thumb :product-id="$product['product_id']" size="sm" /><span>{{ $product['name'] }}</span></span></td><td class="text-end">{{ $product['quantity'] }}</td><td class="text-end pe-3">{{ $money($product['revenue']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-shop me-2"></i>Theo kênh bán</h2></div>
            <ul class="list-group list-group-flush">
                @foreach($channels as $channel)
                <li class="list-group-item d-flex justify-content-between"><span>{{ $channel['label'] }} · {{ $channel['orders'] }} đơn</span><span>{{ $money($channel['revenue']) }}</span></li>
                @endforeach
            </ul>
        </div>
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock me-2"></i>Theo giờ hoàn tất đơn</h2></div>
            @if($hours->isEmpty())
                <div class="card-body text-muted small py-4 text-center">Chưa có đơn hoàn tất.</div>
            @else
            @php $maxHour = max(1, $hours->max('revenue')); @endphp
            <ul class="list-group list-group-flush">
                @foreach($hours as $hour => $row)
                <li class="list-group-item">
                    <div class="d-flex justify-content-between small"><span>{{ sprintf('%02d:00–%02d:59', $hour, $hour) }} · {{ $row['orders'] }} đơn</span><span>{{ $money($row['revenue']) }}</span></div>
                    <div class="progress mt-1" style="height:6px" role="presentation"><div class="progress-bar bg-brand" style="width: {{ round($row['revenue'] / $maxHour * 100) }}%"></div></div>
                </li>
                @endforeach
            </ul>
            @endif
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-x-octagon me-2"></i>Món bị hủy <span class="badge text-bg-light border ms-1">{{ $cancellations->count() }}</span></h2></div>
            @if($cancellations->isEmpty())
                <div class="card-body text-muted small py-4 text-center">Không có món bị hủy.</div>
            @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th class="ps-3">Lúc</th><th>Món</th><th class="text-end">Giá trị</th><th>Lý do</th><th class="pe-3">Người hủy</th></tr></thead>
                    <tbody>
                    @foreach($cancellations as $item)
                        <tr>
                            <td class="ps-3 text-nowrap">{{ \Carbon\Carbon::parse($item->cancelled_at)->format('d/m H:i') }}</td>
                            <td><span class="ops-dish align-items-center"><x-dish-thumb :product-id="$item->product_id" size="xs" /><span>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif <small class="text-muted">· đơn #{{ $item->order_id }}</small></span></span></td>
                            <td class="text-end">{{ $money($item->line_total) }}</td>
                            <td>{{ $item->cancel_reason }}</td>
                            <td class="pe-3">{{ $item->user_name }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-percent me-2"></i>Đơn được giảm giá <span class="badge text-bg-light border ms-1">{{ $discountedOrders->count() }}</span></h2></div>
            @if($discountedOrders->isEmpty())
                <div class="card-body text-muted small py-4 text-center">Không có đơn giảm giá.</div>
            @else
            <ul class="list-group list-group-flush">
                @foreach($discountedOrders as $order)
                <li class="list-group-item">
                    <div class="d-flex justify-content-between"><a href="{{ route('staff.orders.show', $order->id) }}">Đơn #{{ $order->id }}</a><strong>−{{ $money($order->discount_amount) }}</strong></div>
                    <small class="text-muted">{{ $order->discount_reason }} · {{ $discountUsers[$order->discount_by] ?? '—' }}</small>
                </li>
                @endforeach
            </ul>
            @endif
        </div>
    </div>
</div>
@endsection
