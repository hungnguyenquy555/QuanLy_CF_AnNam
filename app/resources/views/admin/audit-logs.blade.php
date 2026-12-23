@use('App\Domains\System\Services\F04_Audit\AuditDetails')
@use('App\Domains\System\Services\F04_Audit\AuditNames')
@extends('layouts.metis')
@section('title', 'Nhật ký thao tác · '.$shop['shop_name'])
@section('topbar', 'Nhật ký thao tác')
@section('content')
<x-page-header title="Nhật ký thao tác" subtitle="Đăng nhập, thu tiền, giảm giá, hoàn tiền, hủy món, sửa giá, kho… Chỉ xem, không sửa hoặc xóa được." />
<form method="get" class="filter-bar">
    <div class="filter-field"><label for="filter-user">Người thực hiện</label>
        <select class="form-select form-select-sm" id="filter-user" name="user_id"><option value="">Tất cả</option>@foreach($users as $user)<option value="{{ $user->id }}" @selected(($filters['user_id'] ?? null) == $user->id)>{{ $user->name }}</option>@endforeach</select></div>
    <div class="filter-field"><label for="filter-group">Nhóm thao tác</label>
        <select class="form-select form-select-sm" id="filter-group" name="group"><option value="">Tất cả</option>@foreach($groups as $code => $label)<option value="{{ $code }}" @selected(($filters['group'] ?? null) === $code)>{{ $label }}</option>@endforeach</select></div>
    <div class="filter-field"><label for="filter-from">Từ ngày</label><input class="form-control form-control-sm" type="date" id="filter-from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
    <div class="filter-field"><label for="filter-to">Đến ngày</label><input class="form-control form-control-sm" type="date" id="filter-to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
    <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-funnel me-1"></i> Lọc</button>
    <a class="btn btn-sm btn-link" href="{{ route('admin.audit-logs') }}">Xóa lọc</a>
</form>
<div class="card">
    @if($logs->isEmpty())
        <div class="card-body"><div class="empty-state compact"><i class="bi bi-search"></i><span>Không có thao tác nào khớp bộ lọc.</span></div></div>
    @else
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th class="ps-3">Thời gian</th><th>Người thực hiện</th><th>Thao tác</th><th>Đối tượng</th><th class="pe-3">Chi tiết</th></tr></thead>
            <tbody>
            @foreach($logs as $log)
                @php $details = json_decode($log->details ?? 'null', true); @endphp
                <tr class="{{ str_contains($log->action, 'failed') || str_contains($log->action, 'blocked') ? 'table-warning' : '' }}">
                    <td class="ps-3 text-nowrap">{{ \Carbon\Carbon::parse($log->created_at)->format('d/m/Y H:i:s') }}</td>
                    <td>{{ $log->user_name ?? 'Khách / chưa đăng nhập' }}</td>
                    <td><span class="fw-semibold" title="{{ $log->action }}">{{ AuditNames::action($log->action) }}</span></td>
                    <td class="text-nowrap">{{ AuditNames::subject($log->subject_type) }} #{{ $log->subject_id }}</td>
                    <td class="pe-3 small text-break" style="min-width:16rem">{{ AuditDetails::text($log->action, is_array($details) ? $details : null) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ $logs->links() }}</div>
    @endif
</div>
@endsection
