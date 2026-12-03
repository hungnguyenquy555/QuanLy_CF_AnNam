@extends('layouts.metis')
@section('title', 'Nhật ký thao tác · '.$shop['shop_name'])
@section('topbar', 'Nhật ký thao tác')
@section('content')
<div class="mb-4">
    <h1 class="h3 mb-0">Nhật ký thao tác</h1>
    <p class="text-muted mb-0">Mọi thao tác quan trọng: đăng nhập, thu tiền, giảm giá, hoàn tiền, hủy món, sửa giá, kho… Nhật ký chỉ xem, không sửa hoặc xóa được.</p>
</div>
<form method="get" class="card card-body mb-4">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small mb-1" for="filter-user">Người thực hiện</label>
            <select class="form-select form-select-sm" id="filter-user" name="user_id"><option value="">Tất cả</option>@foreach($users as $user)<option value="{{ $user->id }}" @selected(($filters['user_id'] ?? null) == $user->id)>{{ $user->name }}</option>@endforeach</select></div>
        <div class="col-md-3"><label class="form-label small mb-1" for="filter-action">Nhóm thao tác</label>
            <select class="form-select form-select-sm" id="filter-action" name="action"><option value="">Tất cả</option>@foreach($actionGroups as $group)<option value="{{ $group }}." @selected(($filters['action'] ?? null) === $group.'.')>{{ $group }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label small mb-1" for="filter-from">Từ ngày</label><input class="form-control form-control-sm" type="date" id="filter-from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
        <div class="col-md-2"><label class="form-label small mb-1" for="filter-to">Đến ngày</label><input class="form-control form-control-sm" type="date" id="filter-to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="col-md-2 d-flex gap-2"><button class="btn btn-sm btn-primary flex-fill">Lọc</button><a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.audit-logs') }}">Xóa lọc</a></div>
    </div>
</form>
<div class="card">
    @if($logs->isEmpty())
        <div class="card-body text-muted">Không có thao tác nào khớp bộ lọc.</div>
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
                    <td><span class="fw-semibold">{{ \App\Http\Controllers\AuditLogController::ACTION_LABELS[$log->action] ?? $log->action }}</span><br><code class="small text-muted">{{ $log->action }}</code></td>
                    <td class="text-nowrap">{{ $log->subject_type }} #{{ $log->subject_id }}</td>
                    <td class="pe-3 small">@if($details)<code class="text-break">{{ json_encode($details, JSON_UNESCAPED_UNICODE) }}</code>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ $logs->links() }}</div>
    @endif
</div>
@endsection
