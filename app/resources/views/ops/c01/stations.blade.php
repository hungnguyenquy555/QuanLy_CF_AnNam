@extends('layouts.metis')
@section('title', 'Quầy pha chế · '.$shop['shop_name'])
@section('topbar', 'Quầy pha chế (C01)')

@section('content')
<x-page-header title="Quầy pha chế" subtitle="Món được định tuyến tới quầy theo mã quầy gán cho sản phẩm (D02)" :back="['url' => route('c01.index'), 'label' => 'Màn hình pha chế']">
</x-page-header>

<form method="post" action="{{ route('c01.stations.save') }}" class="row g-2 mb-4">
    @csrf
    <div class="col-md-2"><label class="form-label small" for="st-code">Mã quầy</label><input class="form-control form-control-sm" id="st-code" name="code" maxlength="30" required pattern="[A-Za-z0-9_-]+"></div>
    <div class="col-md-3"><label class="form-label small" for="st-name">Tên quầy</label><input class="form-control form-control-sm" id="st-name" name="name" maxlength="80" required></div>
    <div class="col-md-2"><label class="form-label small" for="st-sla">SLA (phút)</label><input class="form-control form-control-sm" id="st-sla" type="number" name="sla_minutes" min="1" max="240" value="10" required></div>
    <div class="col-md-2 d-flex align-items-end">
        <input type="hidden" name="active" value="0">
        <label class="small"><input type="checkbox" name="active" value="1" checked> Đang dùng</label>
    </div>
    <div class="col-md-3 d-flex align-items-end"><button class="btn btn-sm btn-primary">Lưu quầy (mã trùng sẽ cập nhật)</button></div>
</form>

<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>Mã</th><th>Tên</th><th>SLA</th><th>Trạng thái</th></tr></thead>
    <tbody>
    @forelse($stations as $st)
        <tr><td>{{ $st->code }}</td><td>{{ $st->name }}</td><td>{{ $st->sla_minutes }} phút</td><td>{{ $st->active ? 'Đang dùng' : 'Ngừng dùng' }}</td></tr>
    @empty
        <tr><td colspan="4" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endsection
