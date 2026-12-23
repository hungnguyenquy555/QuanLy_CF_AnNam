@extends('layouts.metis')
@section('title', 'Nhân viên · '.$shop['shop_name'])
@section('topbar', 'Nhân viên')
@section('content')
@php
    $addFormFailed = $errors->any() && old('form') === 'add';
    $managingId = (int) old('managing');
    $roleLabels = \App\Support\StaffRoles::LABELS;
    $assignableRoles = \App\Support\StaffRoles::assignable();
    $roleBadges = ['owner' => 'bg-primary-subtle text-primary-emphasis', 'cashier' => 'bg-info-subtle text-info-emphasis', 'barista' => 'bg-warning-subtle text-warning-emphasis', 'manager' => 'bg-success-subtle text-success-emphasis'];
@endphp
<x-page-header title="Nhân viên" subtitle="Tài khoản đăng nhập của nhân viên. Mỗi vai trò chỉ thấy menu của việc mình. Khóa tạm hoặc xóa khi nhân viên nghỉ việc.">
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#add-user" aria-expanded="{{ $addFormFailed ? 'true' : 'false' }}" aria-controls="add-user"><i class="bi bi-person-plus me-1"></i> Thêm nhân viên</button>
</x-page-header>

<div class="collapse {{ $addFormFailed ? 'show' : '' }}" id="add-user">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Tạo tài khoản nhân viên</h2></div>
        <div class="card-body">
            <form method="post" action="/admin/users" class="row g-2 align-items-end">@csrf<input type="hidden" name="form" value="add">
                <div class="col-md-3"><label class="form-label" for="user-name">Họ tên</label><input class="form-control" id="user-name" name="name" value="{{ old('name') }}" required></div>
                <div class="col-md-3"><label class="form-label" for="user-email">Email</label><input class="form-control" id="user-email" name="email" type="email" value="{{ old('email') }}" required></div>
                <div class="col-md-2"><label class="form-label" for="user-password">Mật khẩu ban đầu</label><input class="form-control" id="user-password" name="password" type="password" minlength="12" autocomplete="new-password" required></div>
                <div class="col-md-2"><label class="form-label" for="user-role">Vai trò</label><select class="form-select" id="user-role" name="role">@foreach($assignableRoles as $code => $label)<option value="{{ $code }}" @selected(old('role', 'cashier') === $code)>{{ $label }}</option>@endforeach</select></div>
                <div class="col-md-2 d-grid"><button class="btn btn-primary">Tạo tài khoản</button></div>
            </form>
            <div class="form-text">Mật khẩu ít nhất 12 ký tự. Nhắc nhân viên đổi mật khẩu sau lần đăng nhập đầu tiên.</div>
        </div>
    </div>
</div>

<div class="stat-strip">
    @foreach($users->pluck('role')->unique() as $role)
        <div class="stat"><span class="stat-label">{{ $roleLabels[$role] ?? $role }}</span><span class="stat-value">{{ $users->where('role', $role)->count() }}</span><span class="stat-note">{{ $users->where('role', $role)->where('active', false)->count() }} tài khoản đã khóa</span></div>
    @endforeach
</div>
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách tài khoản</h2>
        <span class="d-flex align-items-center gap-2">
            @if($deletedCount > 0)<small class="text-muted">{{ $deletedCount }} tài khoản đã xóa (vẫn giữ trong lịch sử)</small>@endif
            <span class="badge text-bg-light border">{{ $users->count() }} tài khoản</span>
        </span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Nhân viên</th><th>Vai trò</th><th>Trạng thái</th><th>Ngày tạo</th><th class="text-end pe-3">Thao tác</th></tr></thead>
            <tbody>
            @foreach($users as $staffMember)
                @php $canManage = $staffMember->role !== 'owner'; @endphp
                <tr class="{{ $staffMember->active ? '' : 'row-muted' }}">
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-2">
                            <span class="user-initial">{{ mb_strtoupper(mb_substr($staffMember->name, 0, 1)) }}</span>
                            <div class="lh-sm">
                                <div class="fw-semibold">{{ $staffMember->name }}@if($staffMember->id === auth()->id())<span class="badge text-bg-light border ms-1">Bạn</span>@endif</div>
                                <small class="text-muted">{{ $staffMember->email }}</small>
                            </div>
                        </div>
                    </td>
                    <td><span class="badge {{ $roleBadges[$staffMember->role] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $roleLabels[$staffMember->role] ?? $staffMember->role }}</span>@if($extraRoles->has($staffMember->id))<div class="small text-muted mt-1">Kiêm: {{ $extraRoles[$staffMember->id] }}</div>@endif</td>
                    <td>
                        @if($staffMember->active)
                            <span class="badge bg-success-subtle text-success-emphasis">Đang hoạt động</span>
                        @else
                            <span class="badge bg-secondary-subtle text-secondary-emphasis"><i class="bi bi-lock-fill me-1"></i>Đã khóa</span>
                        @endif
                        @if($staffMember->email_verified_at)
                            <div class="small text-success mt-1"><i class="bi bi-patch-check-fill me-1"></i>Email đã xác thực</div>
                        @else
                            <div class="small text-warning-emphasis mt-1"><i class="bi bi-envelope-exclamation me-1"></i>Email chưa xác thực</div>
                        @endif
                    </td>
                    <td class="text-muted">{{ $staffMember->created_at ? \Carbon\Carbon::parse($staffMember->created_at)->format('d/m/Y') : '—' }}</td>
                    <td class="pe-3 text-end">
                        @if($canManage)
                            <button class="btn btn-sm btn-light text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#manage-user-{{ $staffMember->id }}" aria-expanded="false" aria-controls="manage-user-{{ $staffMember->id }}"><i class="bi bi-gear me-1"></i>Quản lý</button>
                        @else
                            <span class="text-muted small">—</span>
                        @endif
                    </td>
                </tr>
                @if($canManage)
                <tr class="collapse {{ $managingId === $staffMember->id ? 'show' : '' }}" id="manage-user-{{ $staffMember->id }}">
                    <td colspan="5" class="bg-body-tertiary px-3 py-3">
                        <div class="row g-3 mb-1">
                            <div class="col-lg-6">
                                <form method="post" action="{{ route('admin.users.profile', $staffMember->id) }}">@csrf<input type="hidden" name="managing" value="{{ $staffMember->id }}">
                                    <label class="form-label small fw-semibold" for="name-{{ $staffMember->id }}">Họ tên và email đăng nhập</label>
                                    <div class="input-group input-group-sm">
                                        <input class="form-control" id="name-{{ $staffMember->id }}" name="name" value="{{ $managingId === $staffMember->id ? old('name', $staffMember->name) : $staffMember->name }}" maxlength="120" required>
                                        <input class="form-control" name="email" type="email" value="{{ $managingId === $staffMember->id ? old('email', $staffMember->email) : $staffMember->email }}" maxlength="190" aria-label="Email của {{ $staffMember->name }}" required>
                                        <button class="btn btn-outline-primary text-nowrap">Lưu</button>
                                    </div>
                                    <div class="form-text">Đổi email thì email mới phải xác thực lại.</div>
                                </form>
                            </div>
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.users.send-verification', $staffMember->id) }}">@csrf<input type="hidden" name="managing" value="{{ $staffMember->id }}">
                                    <div class="form-label small fw-semibold">Xác thực email</div>
                                    @if($staffMember->email_verified_at)
                                        <div class="small text-success py-1"><i class="bi bi-patch-check-fill me-1"></i>Đã xác thực {{ \Carbon\Carbon::parse($staffMember->email_verified_at)->format('d/m/Y') }}</div>
                                    @else
                                        <button class="btn btn-sm btn-outline-primary w-100" @disabled(! $mailboxReady)><i class="bi bi-envelope-check me-1"></i>Gửi link xác thực</button>
                                        @unless($mailboxReady)<div class="form-text">Cần <a href="{{ route('admin.settings') }}#mailbox">thêm hộp thư gửi mã</a> trước.</div>@endunless
                                    @endif
                                </form>
                            </div>
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.users.delete', $staffMember->id) }}" onsubmit="return confirm(@js('Xóa '.$staffMember->name.' khỏi danh sách nhân viên? Tài khoản bị khóa vĩnh viễn và không đăng nhập được nữa. Đơn hàng, ca làm và nhật ký cũ vẫn giữ tên người này.'))">@csrf<input type="hidden" name="managing" value="{{ $staffMember->id }}">
                                    <label class="form-label small fw-semibold" for="delete-pass-{{ $staffMember->id }}">Xóa nhân viên</label>
                                    <div class="input-group input-group-sm">
                                        <input class="form-control" id="delete-pass-{{ $staffMember->id }}" name="current_password" type="password" autocomplete="current-password" placeholder="Mật khẩu của bạn" required>
                                        <button class="btn btn-danger text-nowrap"><i class="bi bi-trash me-1"></i>Xóa</button>
                                    </div>
                                    <div class="form-text">Nhập mật khẩu chủ quán để xác nhận.</div>
                                </form>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.users.role', $staffMember->id) }}">@csrf
                                    <label class="form-label small fw-semibold" for="role-{{ $staffMember->id }}">Vai trò</label>
                                    <div class="input-group input-group-sm">
                                        <select class="form-select" id="role-{{ $staffMember->id }}" name="role">
                                            @foreach($assignableRoles as $code => $label)<option value="{{ $code }}" @selected($staffMember->role === $code)>{{ $label }}</option>@endforeach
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
