@extends('layouts.metis')
@section('title', 'Khóa và mở khóa tài khoản · '.$shop['shop_name'])
@section('topbar', 'Tài khoản của tôi')
@section('content')
<x-page-header title="Khóa và mở khóa tài khoản" subtitle="Khóa ngay khi nhân viên mất điện thoại hoặc có đăng nhập lạ. Người bị khóa văng khỏi mọi thiết bị; đơn và lịch sử cũ giữ nguyên." />
@include('system.f01._tabs')

<form method="get" class="filter-bar">
    <div class="filter-field grow"><label for="security-q">Tìm tên hoặc email</label><input class="form-control form-control-sm" id="security-q" name="q" value="{{ $filters['q'] }}" maxlength="120"></div>
    <div class="filter-field"><label for="security-state">Trạng thái</label>
        <select class="form-select form-select-sm" id="security-state" name="state"><option value="">Tất cả</option><option value="active" @selected($filters['state'] === 'active')>Đang hoạt động</option><option value="locked" @selected($filters['state'] === 'locked')>Đang khóa</option></select></div>
    <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-funnel me-1"></i> Lọc</button>
    <a class="btn btn-sm btn-link" href="{{ route('f01.security') }}">Xóa lọc</a>
</form>

<div class="card">
    @if($accounts->isEmpty())
        <div class="card-body"><div class="empty-state compact"><i class="bi bi-search"></i><span>Không có tài khoản nào khớp bộ lọc.</span></div></div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th class="ps-3">Tài khoản</th><th>Trạng thái</th><th class="d-none d-md-table-cell">Đăng nhập gần nhất</th><th class="text-end pe-3">Thao tác</th></tr></thead>
                <tbody>
                @foreach($accounts as $account)
                    @php
                        $isLocked = ! $account->active || $account->is_temp_locked;
                        $canManage = $account->id !== $user->id && ($isOwner || ! in_array($account->role, ['owner', 'manager'], true));
                        $lastSignIn = $account->last_login_at ? \Carbon\Carbon::parse($account->last_login_at)->format('H:i d/m/Y') : 'Chưa đăng nhập';
                    @endphp
                    <tr class="{{ $isLocked ? 'row-muted' : '' }}">
                        <td class="ps-3"><div class="fw-semibold">{{ $account->name }}@if($account->id === $user->id)<span class="badge text-bg-light border ms-1">Bạn</span>@endif</div><div class="small text-muted text-break">{{ $roleLabels[$account->role] ?? $account->role }} · {{ $account->email }}</div></td>
                        <td>
                            @if(! $account->active)<span class="badge bg-secondary-subtle text-secondary-emphasis"><i class="bi bi-lock-fill me-1"></i>Đã khóa</span>
                            @elseif($account->is_temp_locked)<span class="badge bg-warning-subtle text-warning-emphasis">Khóa tạm đến {{ \Carbon\Carbon::parse($account->locked_until)->format('H:i') }}</span>
                            @else<span class="badge bg-success-subtle text-success-emphasis">Đang hoạt động</span>@endif
                            <div class="small text-muted mt-1">{{ $account->two_factor_confirmed_at ? 'Có xác thực 2 lớp' : 'Chưa bật xác thực 2 lớp' }}</div>
                            <div class="small text-muted d-md-none">{{ $account->last_login_at ? 'Vào lần cuối '.$lastSignIn : $lastSignIn }}</div>
                        </td>
                        <td class="d-none d-md-table-cell">{{ $lastSignIn }}@if($account->active_sessions > 0)<div class="small text-muted">Đang vào trên {{ $account->active_sessions }} thiết bị</div>@endif</td>
                        <td class="text-end pe-3">
                            @if($canManage)
                                <button class="btn btn-sm btn-light text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#secure-{{ $account->id }}" aria-expanded="false" aria-controls="secure-{{ $account->id }}">{{ $isLocked ? 'Mở khóa' : 'Khóa' }}</button>
                            @else
                                <span class="text-muted small">—</span>
                            @endif
                        </td>
                    </tr>
                    @if($canManage)
                        <tr class="collapse" id="secure-{{ $account->id }}">
                            <td colspan="4" class="bg-body-tertiary px-3 py-3">
                                <div class="row g-3">
                                    <div class="col-lg-7">
                                        <form method="post" action="{{ route($isLocked ? 'f01.security.unlock' : 'f01.security.lock', $account->id) }}">@csrf
                                            <label class="form-label small fw-semibold" for="reason-{{ $account->id }}">{{ $isLocked ? 'Mở khóa' : 'Khóa' }} {{ $account->name }}: lý do</label>
                                            <div class="input-group input-group-sm">
                                                <input class="form-control" id="reason-{{ $account->id }}" name="reason" minlength="3" maxlength="255" placeholder="{{ $isLocked ? 'Ví dụ: đã xác minh, nhân viên tìm lại điện thoại' : 'Ví dụ: nhân viên mất điện thoại' }}" required>
                                                <button class="btn {{ $isLocked ? 'btn-primary' : 'btn-danger' }} text-nowrap">{{ $isLocked ? 'Mở khóa' : 'Khóa tài khoản' }}</button>
                                            </div>
                                        </form>
                                    </div>
                                    @if($account->active_sessions > 0)
                                        <div class="col-lg-5">
                                            <div class="form-label small fw-semibold">Không khóa, chỉ bắt đăng nhập lại</div>
                                            <form method="post" action="{{ route('f01.security.revoke-sessions', $account->id) }}">@csrf
                                                <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-arrow-right me-1"></i>Đăng xuất khỏi {{ $account->active_sessions }} thiết bị</button>
                                            </form>
                                        </div>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endif
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
