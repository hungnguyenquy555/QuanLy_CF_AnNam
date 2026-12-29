@extends('layouts.metis')
@section('title', 'Thống kê pha chế · '.$shop['shop_name'])
@section('topbar', 'Thống kê pha chế')

@php($dur = fn ($s) => \App\Domains\Operations\Services\C01_Kds\KdsReportService::duration($s))

@section('content')
<x-page-header title="Thống kê pha chế" subtitle="Thời gian chờ và thời gian pha tách riêng; món phục vụ, hủy, pha lại" :back="$canOpenBoard ? ['url' => route('c01.index'), 'label' => 'Màn hình pha chế'] : null">
</x-page-header>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-3"><label class="form-label small" for="s-from">Từ ngày</label><input class="form-control form-control-sm" id="s-from" type="date" name="from" value="{{ $range['from']->toDateString() }}"></div>
    <div class="col-md-3"><label class="form-label small" for="s-to">Đến ngày</label><input class="form-control form-control-sm" id="s-to" type="date" name="to" value="{{ $range['to']->toDateString() }}"></div>
    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary">Xem</button></div>
</form>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card"><div class="card-body"><div class="small text-muted">Thời gian chờ TB (xác nhận → bắt đầu)</div><div class="fs-5">{{ $dur($stats['wait_avg_seconds']) }}</div><div class="small text-muted">{{ $stats['wait_samples'] }} lượt đo</div></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><div class="small text-muted">Thời gian pha TB (bắt đầu → xong)</div><div class="fs-5">{{ $dur($stats['make_avg_seconds']) }}</div><div class="small text-muted">{{ $stats['make_samples'] }} lượt đo</div></div></div></div>
    <div class="col-md-2"><div class="card"><div class="card-body"><div class="small text-muted">Món đã phục vụ</div><div class="fs-5">{{ $stats['served_quantity'] }}</div></div></div></div>
    <div class="col-md-2"><div class="card"><div class="card-body"><div class="small text-muted">Món hủy</div><div class="fs-5">{{ $stats['cancelled_quantity'] }}</div><div class="small text-muted">{{ $stats['cancelled_after_prep'] }} dòng hủy sau pha</div></div></div></div>
    <div class="col-md-2"><div class="card"><div class="card-body"><div class="small text-muted">Lần pha lại</div><div class="fs-5">{{ $stats['remake_count'] }}</div></div></div></div>
</div>

<h2 class="h5">Theo món</h2>
<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>Món</th><th class="text-end">Phục vụ</th><th class="text-end">Hủy</th><th class="text-end">Pha lại</th><th>Thời gian pha TB</th></tr></thead>
    <tbody>
    @forelse($stats['by_product'] as $row)
        <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->served }}</td><td class="text-end">{{ $row->cancelled }}</td><td class="text-end">{{ $row->remakes }}</td><td>{{ $dur($row->make_avg_seconds) }}</td></tr>
    @empty
        <tr><td colspan="5" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>

<h2 class="h5">Theo nhân viên pha</h2>
<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>Nhân viên</th><th class="text-end">Số dòng pha xong</th><th>Thời gian pha TB</th></tr></thead>
    <tbody>
    @forelse($stats['by_staff'] as $row)
        <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->lines }}</td><td>{{ $dur($row->make_avg_seconds) }}</td></tr>
    @empty
        <tr><td colspan="3" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endsection
