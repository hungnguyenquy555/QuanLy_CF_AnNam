@extends('layouts.metis')
@section('title', 'Thống kê doanh thu Combo · '.$shop['shop_name'])
@section('topbar', 'Thống kê Combo')

@section('content')
<x-page-header
    title="Thống kê doanh thu Combo (D04.12)"
    subtitle="Tổng hợp số gói đã bán, doanh thu phân bổ, giảm giá combo và hiệu quả kinh doanh theo dữ liệu đơn hàng thực tế."
    :back="['url' => route('d04.index'), 'label' => 'Danh sách combo']"
/>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d04.stats') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="stats-from">Từ ngày</label>
                <input class="form-control" id="stats-from" type="date" name="from" value="{{ $stats['filters']['from'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="stats-to">Đến ngày</label>
                <input class="form-control" id="stats-to" type="date" name="to" value="{{ $stats['filters']['to'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="stats-channel">Kênh bán</label>
                <select class="form-select" id="stats-channel" name="channel">
                    <option value="">Tất cả kênh</option>
                    @foreach($availableChannels as $chKey => $chLabel)
                        <option value="{{ $chKey }}" @selected($stats['filters']['channel'] === $chKey)>{{ $chLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary flex-grow-1" type="submit">Xem thống kê</button>
                <a class="btn btn-outline-secondary" href="{{ route('d04.stats') }}">Đặt lại</a>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Tổng gói combo đã bán</div>
                <div class="fs-4 fw-bold">{{ $stats['summary']['packages_sold'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Tổng doanh thu phân bổ</div>
                <div class="fs-4 fw-bold text-primary">{{ $stats['summary']['formatted_revenue'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Tổng giảm giá combo</div>
                <div class="fs-4 fw-bold text-success">{{ $stats['summary']['formatted_discount'] }}</div>
            </div>
        </div>
    </div>
    @if($canViewCost)
        <div class="col-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="small text-muted">Lợi nhuận gộp combo</div>
                    <div class="fs-4 fw-bold">{{ $stats['summary']['formatted_gross_profit'] ?? 'Chưa có dữ liệu' }}</div>
                    @if(isset($stats['summary']['formatted_cogs']))
                        <div class="small text-muted">Giá vốn: {{ $stats['summary']['formatted_cogs'] }}</div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>

@if(!$canViewCost)
    <div class="alert alert-light border small mb-3">
        <i class="bi bi-lock me-1"></i>Thông tin giá vốn và lợi nhuận gộp combo được ẩn theo phân quyền (chỉ Chủ quán và Kế toán được xem).
    </div>
@endif

<div class="card">
    <div class="card-header">
        <h2 class="h6 mb-0">Chi tiết theo từng combo</h2>
    </div>
    @if(!$stats['has_data'])
        <div class="card-body text-center py-5">
            <div class="fw-semibold text-muted">Chưa có dữ liệu</div>
            <div class="small text-muted mt-1">Chưa phát sinh đơn hàng combo nào trong khoảng thời gian đã chọn.</div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Tên combo</th>
                        <th class="text-end">Số đơn</th>
                        <th class="text-end">Số gói đã bán</th>
                        <th class="text-end">Doanh thu phân bổ</th>
                        <th class="text-end">Giảm giá phân bổ</th>
                        @if($canViewCost)
                            <th class="text-end">Giá vốn</th>
                            <th class="text-end">Lợi nhuận gộp</th>
                            <th class="text-end pe-3">Biên gộp</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($stats['rows'] as $row)
                        <tr>
                            <td class="ps-3">
                                <span class="badge text-bg-light border font-monospace me-1">{{ $row['combo_code'] }}</span>
                                <strong>{{ $row['combo_name'] }}</strong>
                                <span class="badge bg-info-subtle text-info-emphasis ms-1">v{{ $row['combo_version'] }}</span>
                            </td>
                            <td class="text-end">{{ $row['orders_count'] }}</td>
                            <td class="text-end fw-semibold">{{ $row['packages_sold'] }}</td>
                            <td class="text-end fw-semibold">{{ $row['formatted_revenue'] }}</td>
                            <td class="text-end text-success">{{ $row['formatted_discount'] }}</td>
                            @if($canViewCost)
                                <td class="text-end">{{ $row['formatted_cogs'] ?? 'Chưa có dữ liệu' }}</td>
                                <td class="text-end fw-semibold">{{ $row['formatted_gross_profit'] ?? 'Chưa có dữ liệu' }}</td>
                                <td class="text-end pe-3">
                                    @if(($row['gross_margin_pct'] ?? null) !== null)
                                        <span class="badge text-bg-light border">{{ $row['gross_margin_pct'] }}%</span>
                                    @else
                                        <span class="text-muted small">Chưa có dữ liệu</span>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
