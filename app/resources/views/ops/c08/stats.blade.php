@extends('layouts.metis')
@section('title', 'Thống kê giao hàng (C08) · '.$shop['shop_name'])
@section('topbar', 'Thống kê giao hàng (C08.12)')

@php
    $money = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

@section('content')
<x-page-header
    title="Thống kê hiệu quả giao hàng"
    subtitle="Số liệu thực tế từ dữ liệu đơn giao hàng trong cơ sở dữ liệu."
    :back="['url' => route('c08.index'), 'label' => 'Quản lý giao hàng']" />

<form class="card card-body mb-4" method="get" action="{{ route('c08.stats') }}">
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small mb-1" for="stats-from">Từ ngày</label>
            <input class="form-control form-control-sm" id="stats-from" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1" for="stats-to">Đến ngày</label>
            <input class="form-control form-control-sm" id="stats-to" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button class="btn btn-sm btn-primary" type="submit">Xem thống kê</button>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('c08.stats') }}">Tất cả</a>
        </div>
    </div>
</form>

@if(! $stats['has_data'])
    <div class="card">
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu giao hàng trong khoảng thời gian đã chọn.</div>
    </div>
@else
    <div class="stat-strip mb-4">
        <div class="stat">
            <span class="stat-label">Tổng đơn giao</span>
            <span class="stat-value">{{ $stats['total'] }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Tỷ lệ giao thành công</span>
            <span class="stat-value">{{ $stats['success_rate'] !== null ? $stats['success_rate'].'%' : 'Chưa có dữ liệu' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Thất bại / Trả về</span>
            <span class="stat-value">{{ $stats['failed'] + $stats['returned'] }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Thời gian giao TB</span>
            <span class="stat-value">{{ $stats['avg_delivery_minutes'] !== null ? $stats['avg_delivery_minutes'].' phút' : 'Chưa có dữ liệu' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Tổng phí giao</span>
            <span class="stat-value">{{ $money($stats['total_delivery_fee']) }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">COD đã thu / đã đối soát</span>
            <span class="stat-value">{{ $money($stats['total_cod_received']) }} / {{ $money($stats['total_cod_reconciled']) }}</span>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header fw-semibold">Theo khu vực</div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Khu vực</th><th class="text-end">Tổng</th><th class="text-end">Đã giao</th><th class="text-end">Lỗi/Hoàn</th><th class="text-end">Phí giao</th></tr></thead>
                        <tbody>
                        @forelse($stats['by_zone'] as $z)
                            <tr>
                                <td>{{ $z->zone_name }}</td>
                                <td class="text-end">{{ $z->total }}</td>
                                <td class="text-end">{{ $z->delivered }}</td>
                                <td class="text-end">{{ $z->failed + $z->returned }}</td>
                                <td class="text-end">{{ $money($z->total_fee) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted">Chưa có dữ liệu</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card">
                <div class="card-header fw-semibold">Theo người giao</div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Nhân viên</th><th class="text-end">Tổng</th><th class="text-end">Đã giao</th><th class="text-end">TB (phút)</th><th class="text-end">COD thu</th></tr></thead>
                        <tbody>
                        @forelse($stats['by_courier'] as $c)
                            <tr>
                                <td>{{ $c->courier_name }}</td>
                                <td class="text-end">{{ $c->total }}</td>
                                <td class="text-end">{{ $c->delivered }}</td>
                                <td class="text-end">{{ $c->avg_minutes !== null ? $c->avg_minutes : '—' }}</td>
                                <td class="text-end">{{ $money($c->cod_received) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted">Chưa có dữ liệu</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endif
@endsection
