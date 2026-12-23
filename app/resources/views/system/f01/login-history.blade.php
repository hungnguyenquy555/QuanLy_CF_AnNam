@extends('layouts.metis')
@section('title', 'Lịch sử đăng nhập · '.$shop['shop_name'])
@section('topbar', 'Tài khoản của tôi')
@section('content')
<x-page-header title="Lịch sử đăng nhập" subtitle="{{ $canViewAll ? 'Đăng nhập, nhập sai mật khẩu, đổi mật khẩu và khóa tài khoản của mọi nhân viên.' : 'Các lần đăng nhập, nhập sai mật khẩu và đổi mật khẩu của bạn.' }}" />
@include('system.f01._tabs')

<form method="get" class="filter-bar">
    @if($canViewAll)
        <div class="filter-field"><label for="history-user">Tài khoản</label>
            <select class="form-select form-select-sm" id="history-user" name="user_id"><option value="">Tất cả</option>@foreach($users as $account)<option value="{{ $account->id }}" @selected((string) $filters['user_id'] === (string) $account->id)>{{ $account->name }}</option>@endforeach</select></div>
    @endif
    <div class="filter-field"><label for="history-action">Sự kiện</label>
        <select class="form-select form-select-sm" id="history-action" name="action"><option value="">Tất cả</option>@foreach($actionLabels as $action => $label)<option value="{{ $action }}" @selected($filters['action'] === $action)>{{ $label }}</option>@endforeach</select></div>
    <div class="filter-field"><label for="history-ip">Địa chỉ IP</label><input class="form-control form-control-sm" id="history-ip" name="ip" value="{{ $filters['ip'] }}" maxlength="45"></div>
    <div class="filter-field"><label for="history-from">Từ ngày</label><input class="form-control form-control-sm" type="date" id="history-from" name="from" value="{{ $filters['from'] }}"></div>
    <div class="filter-field"><label for="history-to">Đến ngày</label><input class="form-control form-control-sm" type="date" id="history-to" name="to" value="{{ $filters['to'] }}"></div>
    <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-funnel me-1"></i> Lọc</button>
    <a class="btn btn-sm btn-link" href="{{ route('f01.login-history') }}">Xóa lọc</a>
</form>

<div class="card">
    @if($logs->isEmpty())
        <div class="card-body"><div class="empty-state compact"><i class="bi bi-search"></i><span>Không có lần đăng nhập nào khớp bộ lọc.</span></div></div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th class="ps-3">Thời gian</th>@if($canViewAll)<th>Tài khoản</th>@endif<th>Sự kiện</th><th class="pe-3">Thiết bị và địa chỉ IP</th></tr></thead>
                <tbody>
                @foreach($logs as $log)
                    <tr class="{{ str_contains($log->action, 'failed') || str_contains($log->action, 'blocked') || str_contains($log->action, 'unverified') ? 'table-warning' : '' }}">
                        <td class="ps-3 text-nowrap">{{ \Carbon\Carbon::parse($log->created_at)->format('H:i d/m/Y') }}</td>
                        @if($canViewAll)
                            <td>{{ $log->subject_name ?? 'Không có tài khoản' }}<div class="small text-muted">{{ $log->subject_email ?? $log->details_array['email'] ?? '' }}</div></td>
                        @endif
                        <td>{{ $log->action_label }}@if($log->reason)<div class="small text-muted">Lý do: {{ $log->reason }}</div>@endif</td>
                        <td class="pe-3">{{ $log->device_label }}<div class="small text-muted">{{ $log->ip_address ?? 'Không ghi địa chỉ' }}</div></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if($logs->hasPages())<div class="card-footer">{{ $logs->links() }}</div>@endif
    @endif
</div>
@endsection
