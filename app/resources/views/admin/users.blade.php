@extends('layouts.metis')
@section('title', 'Nhân viên · '.$shop['shop_name'])
@section('topbar', 'Nhân viên')
@section('content')
@php
    $addFormFailed = $errors->any() && old('email') !== null;
    $roleLabels = ['owner' => 'Chủ quán', 'cashier' => 'Quầy / thu ngân', 'barista' => 'Pha chế'];
    $roleBadges = ['owner' => 'bg-primary-subtle text-primary-emphasis', 'cashier' => 'bg-info-subtle text-info-emphasis', 'barista' => 'bg-warning-subtle text-warning-emphasis'];
@endphp
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Quản trị</a></li>
        <li class="breadcrumb-item active" aria-current="page">Nhân viên</li>
    </ol>
</nav>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Nhân viên</h1>
        <p class="text-muted mb-0">Tài khoản đăng nhập của quầy, thu ngân và pha chế. Khóa tài khoản khi nhân viên nghỉ việc.</p>
    </div>
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#add-user" aria-expanded="{{ $addFormFailed ? 'true' : 'false' }}" aria-controls="add-user">
        <i class="bi bi-person-plus me-1"></i> Thêm nhân viên
    </button>
</div>

<div class="collapse {{ $addFormFailed ? 'show' : '' }}" id="add-user">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Tạo tài khoản nhân viên</h2></div>
        <div class="card-body">
            <form method="post" action="/admin/users" class="row g-2 align-items-end">@csrf
                <div class="col-md-3"><label class="form-label" for="user-name">Họ tên</label><input class="form-control" id="user-name" name="name" value="{{ old('name') }}" required></div>
                <div class="col-md-3"><label class="form-label" for="user-email">Email</label><input class="form-control" id="user-email" name="email" type="email" value="{{ old('email') }}" required></div>
                <div class="col-md-2"><label class="form-label" for="user-password">Mật khẩu ban đầu</label><input class="form-control" id="user-password" name="password" type="password" minlength="12" autocomplete="new-password" required></div>
                <div class="col-md-2"><label class="form-label" for="user-role">Vai trò</label><select class="form-select" id="user-role" name="role"><option value="cashier" @selected(old('role') === 'cashier')>Quầy / thu ngân</option><option value="barista" @selected(old('role') === 'barista')>Pha chế</option></select></div>
                <div class="col-md-2 d-grid"><button class="btn btn-primary">Tạo tài khoản</button></div>
            </form>
            <div class="form-text">Mật khẩu ít nhất 12 ký tự. Nhắc nhân viên đổi mật khẩu sau lần đăng nhập đầu tiên.</div>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    @foreach(['owner', 'cashier', 'barista'] as $role)
    <div class="col-sm-4">
        <div class="card stats-card h-100"><div class="card-body d-flex align-items-center">
            <div class="stats-icon {{ ['owner' => 'bg-primary bg-opacity-10 text-primary', 'cashier' => 'bg-info bg-opacity-10 text-info', 'barista' => 'bg-warning bg-opacity-10 text-warning'][$role] }}"><i class="bi {{ ['owner' => 'bi-person-badge', 'cashier' => 'bi-cash-stack', 'barista' => 'bi-cup-hot'][$role] }}"></i></div>
            <div class="ms-3"><p class="h6 mb-0 text-muted">{{ $roleLabels[$role] }}</p><div class="h4 mb-0">{{ $users->where('role', $role)->count() }}</div></div>
        </div></div>
    </div>
    @endforeach
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách tài khoản</h2>
        <span class="badge text-bg-light border">{{ $users->count() }} tài khoản</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Nhân viên</th><th>Email</th><th>Vai trò</th><th>Trạng thái</th><th>Ngày tạo</th><th class="text-end pe-3">Thao tác</th></tr></thead>
            <tbody>
            @foreach($users as $staffMember)
                @php $canManage = $staffMember->role !== 'owner'; @endphp
                <tr class="{{ $staffMember->active ? '' : 'table-secondary' }}">
                    <td class="ps-3">
                        <span class="user-initial me-2">{{ mb_strtoupper(mb_substr($staffMember->name, 0, 1)) }}</span>{{ $staffMember->name }}
                        @if($staffMember->id === auth()->id())<span class="badge text-bg-light border ms-1">Bạn</span>@endif
                    </td>
                    <td>{{ $staffMember->email }}</td>
                    <td><span class="badge {{ $roleBadges[$staffMember->role] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $roleLabels[$staffMember->role] ?? $staffMember->role }}</span></td>
                    <td>
                        @if($staffMember->active)
                            <span class="badge bg-success-subtle text-success-emphasis">Đang hoạt động</span>
                        @else
                            <span class="badge bg-secondary-subtle text-secondary-emphasis"><i class="bi bi-lock-fill me-1"></i>Đã khóa</span>
                        @endif
                    </td>
                    <td class="text-muted">{{ $staffMember->created_at ? \Carbon\Carbon::parse($staffMember->created_at)->format('d/m/Y') : '—' }}</td>
                    <td class="pe-3 text-end">
                        @if($canManage)
                            <button class="btn btn-sm btn-outline-secondary text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#manage-user-{{ $staffMember->id }}" aria-expanded="false" aria-controls="manage-user-{{ $staffMember->id }}"><i class="bi bi-gear me-1"></i>Quản lý</button>
                        @else
                            <span class="text-muted small">—</span>
                        @endif
                    </td>
                </tr>
                @if($canManage)
                <tr class="collapse" id="manage-user-{{ $staffMember->id }}">
                    <td colspan="6" class="bg-body-tertiary px-3 py-3">
                        <div class="row g-3">
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.users.role', $staffMember->id) }}">@csrf
                                    <label class="form-label small fw-semibold" for="role-{{ $staffMember->id }}">Vai trò</label>
                                    <div class="input-group input-group-sm">
                                        <select class="form-select" id="role-{{ $staffMember->id }}" name="role">
                                            <option value="cashier" @selected($staffMember->role === 'cashier')>Quầy / thu ngân</option>
                                            <option value="barista" @selected($staffMember->role === 'barista')>Pha chế</option>
                                        </select>
                                        <button class="btn btn-outline-primary">Lưu</button>
                                    </div>
                                </form>
                            </div>
                            <div class="col-lg-6">
                                <form method="post" action="{{ route('admin.users.password', $staffMember->id) }}">@csrf
                                    <label class="form-label small fw-semibold" for="password-{{ $staffMember->id }}">Đặt lại mật khẩu</label>
                                    <div class="input-group input-group-sm">
                                        <input class="form-control" id="password-{{ $staffMember->id }}" name="password" type="password" minlength="12" autocomplete="new-password" placeholder="Mật khẩu mới (≥ 12 ký tự)" required>
                                        <input class="form-control" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" placeholder="Nhập lại" aria-label="Nhập lại mật khẩu mới của {{ $staffMember->name }}" required>
                                        <button class="btn btn-outline-primary text-nowrap">Đặt lại</button>
                                    </div>
                                    <div class="form-text">Nhân viên bị đăng xuất khỏi mọi thiết bị và phải đăng nhập lại.</div>
                                </form>
                            </div>
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.users.toggle', $staffMember->id) }}" @if($staffMember->active) onsubmit="return confirm(@js('Khóa tài khoản '.$staffMember->name.'? Nhân viên sẽ bị đăng xuất ngay và không đăng nhập được nữa.'))" @endif>@csrf
                                    <div class="form-label small fw-semibold">Truy cập</div>
                                    @if($staffMember->active)
                                        <button class="btn btn-sm btn-outline-danger w-100"><i class="bi bi-lock me-1"></i>Khóa tài khoản</button>
                                    @else
                                        <button class="btn btn-sm btn-outline-success w-100"><i class="bi bi-unlock me-1"></i>Mở khóa</button>
                                    @endif
                                </form>
                            </div>
                        </div>
                    </td>
                </tr>
                @endif
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
