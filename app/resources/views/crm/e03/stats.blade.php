@extends('layouts.metis')
@section('title', 'Thống kê khuyến mãi · '.$shop['shop_name'])
@section('topbar', 'Thống kê hiệu quả khuyến mãi (E03.25)')

@section('content')
<x-page-header
    title="Thống kê hiệu quả khuyến mãi (E03.25)"
    subtitle="Theo dõi số đơn áp dụng, tổng giá trị giảm giá, doanh thu thuần và hiệu quả kinh doanh theo dữ liệu đơn hoàn tất thực tế."
    :back="['url' => route('e03.index'), 'label' => 'Danh sách khuyến mãi']"
/>

<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link" href="{{ route('e03.index') }}">Danh sách chương trình</a></li>
    <li class="nav-item"><a class="nav-link active" href="{{ route('e03.stats') }}">Thống kê hiệu quả</a></li>
</ul>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('e03.stats') }}" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small" for="st-from">Từ ngày</label>
                <input class="form-control form-control-sm" id="st-from" type="date" name="from" value="{{ $stats['filters']['from'] }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="st-to">Đến ngày</label>
                <input class="form-control form-control-sm" id="st-to" type="date" name="to" value="{{ $stats['filters']['to'] }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="st-channel">Kênh bán</label>
                <select class="form-select form-select-sm" id="st-channel" name="channel">
                    <option value="">Tất cả kênh</option>
                    @foreach($channels as $chKey => $chLabel)
                        <option value="{{ $chKey }}" @selected($stats['filters']['channel'] === $chKey)>{{ $chLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="st-branch">Chi nhánh</label>
                <select class="form-select form-select-sm" id="st-branch" name="branch_id">
                    <option value="">Tất cả chi nhánh</option>
                    @foreach($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $stats['filters']['branch_id'] === (string) $b->id)>{{ $b->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="st-promo">Chương trình</label>
                <select class="form-select form-select-sm" id="st-promo" name="promotion_id">
                    <option value="">Tất cả</option>
                    @foreach($stats['promotions_list'] as $p)
                        <option value="{{ $p->id }}" @selected((string) $stats['filters']['promotion_id'] === (string) $p->id)>{{ $p->code }} · {{ $p->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Xem</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('e03.stats') }}">Đặt lại</a>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Số đơn áp dụng</div>
            <div class="fs-4 fw-bold">{{ $stats['summary']['orders_count'] }}</div>
        </div></div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Tổng giá trị giảm</div>
            <div class="fs-4 fw-bold text-success">{{ $stats['summary']['formatted_discount_total'] }}</div>
        </div></div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Doanh thu thuần</div>
            <div class="fs-4 fw-bold text-primary">{{ $stats['summary']['formatted_net_revenue'] }}</div>
        </div></div>
    </div>
    @if($canViewProfit)
        <div class="col-6 col-xl-3">
            <div class="card h-100"><div class="card-body">
                <div class="small text-muted">Lãi gộp sau khuyến mãi</div>
                <div class="fs-4 fw-bold">{{ $stats['summary']['formatted_gross_profit'] }}</div>
                <div class="small text-muted">Giá vốn (COGS): {{ $stats['summary']['formatted_cogs'] }}</div>
            </div></div>
        </div>
    @endif
</div>

@if(!$canViewProfit)
    <div class="alert alert-light border small mb-3">
        <i class="bi bi-lock me-1"></i>Số liệu giá vốn (COGS) và lãi gộp được ẩn theo phân quyền (chỉ Chủ quán và Kế toán được xem).
    </div>
@endif

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Chi tiết theo chương trình khuyến mãi</h2></div>
    @if(!$stats['has_data'])
        <div class="card-body text-center py-5">
            <div class="fw-semibold text-muted">Chưa có dữ liệu</div>
            <div class="small text-muted mt-1">Chưa phát sinh đơn hàng hoàn tất nào áp dụng khuyến mãi trong kỳ đã chọn.</div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Chương trình</th>
                        <th>Loại</th>
                        <th class="text-end">Số đơn</th>
                        <th class="text-end">Doanh thu gốc</th>
                        <th class="text-end">Tổng giảm giá</th>
                        <th class="text-end">Doanh thu thuần</th>
                        @if($canViewProfit)
                            <th class="text-end">Giá vốn (COGS)</th>
                            <th class="text-end pe-3">Lãi gộp</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($stats['rows'] as $row)
                        <tr>
                            <td class="ps-3">
                                <span class="badge text-bg-light border font-monospace">{{ $row['code'] }}</span>
                                <strong class="ms-1">{{ $row['name'] }}</strong>
                            </td>
                            <td class="small">{{ $row['kind_label'] }}</td>
                            <td class="text-end">{{ $row['orders_count'] }}</td>
                            <td class="text-end">{{ $row['formatted_gross_revenue'] }}</td>
                            <td class="text-end text-success fw-semibold">{{ $row['formatted_discount_total'] }}</td>
                            <td class="text-end text-primary fw-semibold">{{ $row['formatted_net_revenue'] }}</td>
                            @if($canViewProfit)
                                <td class="text-end">{{ $row['formatted_cogs'] }}</td>
                                <td class="text-end pe-3 fw-semibold">{{ $row['formatted_gross_profit'] }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
