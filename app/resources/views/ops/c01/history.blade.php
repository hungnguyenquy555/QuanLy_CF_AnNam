@extends('layouts.metis')
@section('title', 'Lịch sử pha chế · '.$shop['shop_name'])
@section('topbar', 'Lịch sử pha chế')

@section('content')
<x-page-header title="Lịch sử pha chế" subtitle="Tra món, thời gian, nhân viên và sự cố" :back="['url' => route('c01.index'), 'label' => 'Màn hình pha chế']">
</x-page-header>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-2"><label class="form-label small" for="h-from">Từ ngày</label><input class="form-control form-control-sm" id="h-from" type="date" name="from" value="{{ $range['from']->toDateString() }}"></div>
    <div class="col-md-2"><label class="form-label small" for="h-to">Đến ngày</label><input class="form-control form-control-sm" id="h-to" type="date" name="to" value="{{ $range['to']->toDateString() }}"></div>
    <div class="col-md-2"><label class="form-label small" for="h-q">Món</label><input class="form-control form-control-sm" id="h-q" name="q" maxlength="80" value="{{ $filters['q'] ?? '' }}"></div>
    <div class="col-md-2">
        <label class="form-label small" for="h-event">Sự kiện</label>
        <select class="form-select form-select-sm" id="h-event" name="event">
            <option value="">Tất cả</option>
            @foreach(\App\Domains\Operations\Services\C01_Kds\KdsReportService::EVENT_LABELS as $code => $label)
                <option value="{{ $code }}" @selected(($filters['event'] ?? '') === $code)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-2">
        <label class="form-label small" for="h-actor">Nhân viên</label>
        <select class="form-select form-select-sm" id="h-actor" name="actor_id">
            <option value="">Tất cả</option>
            @foreach($staff as $person)<option value="{{ $person->id }}" @selected((int) ($filters['actor_id'] ?? 0) === (int) $person->id)>{{ $person->name }}</option>@endforeach
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary">Lọc</button></div>
</form>

<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>Thời điểm</th><th>Món</th><th>Đơn</th><th>Sự kiện</th><th>Nhân viên</th><th>Thời lượng</th><th>Ghi chú / lý do</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
        <tr>
            <td>{{ \App\Support\VnDate::show($row->created_at) }}</td>
            <td>{{ $row->quantity }} × {{ $row->name_snapshot }}@if($row->size_name_snapshot) ({{ $row->size_name_snapshot }})@endif</td>
            <td>#{{ $row->order_id }}</td>
            <td>{{ $row->event_label }}</td>
            <td>{{ $row->actor_name ?? '—' }}</td>
            <td>{{ $row->duration_seconds !== null ? \App\Domains\Operations\Services\C01_Kds\KdsReportService::duration((int) $row->duration_seconds) : '—' }}</td>
            <td>{{ $row->reason ?? '' }}</td>
        </tr>
    @empty
        <tr><td colspan="7" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endsection
