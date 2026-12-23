@extends('layouts.metis')
@section('title', 'Lịch sử ca · '.$shop['shop_name'])
@section('topbar', 'Lịch sử ca')

@php($money = fn ($v) => $v === null ? '—' : number_format((int) $v, 0, ',', '.').' ₫')

@section('content')
<x-page-header title="Lịch sử ca bán hàng" subtitle="Lọc theo ngày, két, nhân viên và trạng thái" :back="['url' => route('b06.index'), 'label' => 'Ca hiện tại']">
</x-page-header>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-2"><label class="form-label small" for="h-from">Từ ngày</label><input class="form-control form-control-sm" id="h-from" type="date" name="from" value="{{ $filters['from'] ?? '' }}"></div>
    <div class="col-md-2"><label class="form-label small" for="h-to">Đến ngày</label><input class="form-control form-control-sm" id="h-to" type="date" name="to" value="{{ $filters['to'] ?? '' }}"></div>
    <div class="col-md-2">
        <label class="form-label small" for="h-register">Két</label>
        <select class="form-select form-select-sm" id="h-register" name="register">
            <option value="">Tất cả</option>
            @foreach($registers as $name)<option value="{{ $name }}" @selected(($filters['register'] ?? '') === $name)>{{ $name }}</option>@endforeach
        </select>
    </div>
    <div class="col-md-2">
        <label class="form-label small" for="h-user">Nhân viên</label>
        <select class="form-select form-select-sm" id="h-user" name="user_id">
            <option value="">Tất cả</option>
            @foreach($staff as $person)<option value="{{ $person->id }}" @selected((int) ($filters['user_id'] ?? 0) === (int) $person->id)>{{ $person->name }}</option>@endforeach
        </select>
    </div>
    <div class="col-md-2">
        <label class="form-label small" for="h-status">Trạng thái</label>
        <select class="form-select form-select-sm" id="h-status" name="status">
            <option value="">Tất cả</option>
            @foreach(['open' => 'Đang mở', 'closed' => 'Đã chốt', 'pending_approval' => 'Chờ duyệt', 'approved' => 'Đã duyệt'] as $code => $label)
                <option value="{{ $code }}" @selected(($filters['status'] ?? '') === $code)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary">Lọc</button></div>
</form>

<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>Két</th><th>Mở</th><th>Người mở</th><th>Chốt</th><th class="text-end">Dự kiến</th><th class="text-end">Thực đếm</th><th class="text-end">Chênh lệch</th><th>Duyệt</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
        <tr>
            <td><a href="{{ route('b06.show', $row->id) }}">{{ $row->register_name }} #{{ $row->id }}</a></td>
            <td>{{ \App\Support\VnDate::show($row->opened_at) }}</td>
            <td>{{ $row->opened_by_name }}</td>
            <td>{{ \App\Support\VnDate::show($row->closed_at ?? null, 'Đang mở') }}</td>
            <td class="text-end">{{ $money($row->expected_cash) }}</td>
            <td class="text-end">{{ $money($row->counted_cash) }}</td>
            <td class="text-end">{{ $money($row->difference) }}</td>
            <td>{{ $row->approved_at ? 'Đã duyệt ('.$row->approved_by_name.')' : ($row->status === 'closed' ? 'Chờ duyệt' : '—') }}</td>
        </tr>
    @empty
        <tr><td colspan="8" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endsection
