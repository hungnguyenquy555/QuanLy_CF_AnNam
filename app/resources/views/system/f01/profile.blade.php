@extends('layouts.metis')
@section('title', 'Hồ sơ của tôi · '.$shop['shop_name'])
@section('topbar', 'Tài khoản của tôi')
@section('content')
<x-page-header title="Hồ sơ của tôi" subtitle="Tên, email đăng nhập, số điện thoại và ảnh của tài khoản bạn đang dùng." />
@include('system.f01._tabs')

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Thông tin cá nhân</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('f01.profile.update') }}" enctype="multipart/form-data">@csrf
                    <div class="d-flex align-items-center gap-3 mb-3">
                        @if($user->avatar_path)
                            <img class="rounded-circle object-fit-cover" src="{{ route('f01.profile.avatar') }}" alt="Ảnh của {{ $user->name }}" width="64" height="64">
                        @else
                            <span class="user-initial" style="width:64px;height:64px;font-size:1.5rem">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                        @endif
                        <div class="flex-grow-1">
                            <label class="form-label" for="profile-avatar">Ảnh đại diện</label>
                            <input class="form-control @error('avatar') is-invalid @enderror" id="profile-avatar" name="avatar" type="file" accept=".jpg,.jpeg,.png,.webp">
                            <div class="form-text">JPG, PNG hoặc WEBP, tối đa 2 MB. Chỉ mình bạn xem được.</div>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="profile-name">Họ và tên</label>
                            <input class="form-control @error('name') is-invalid @enderror" id="profile-name" name="name" value="{{ old('name', $user->name) }}" maxlength="120" autocomplete="name" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="profile-phone">Số điện thoại</label>
                            <input class="form-control @error('phone') is-invalid @enderror" id="profile-phone" name="phone" type="tel" value="{{ old('phone', $user->phone) }}" maxlength="20" autocomplete="tel">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="profile-email">Email đăng nhập</label>
                            <input class="form-control @error('email') is-invalid @enderror" id="profile-email" name="email" type="email" value="{{ old('email', $user->email) }}" maxlength="160" autocomplete="email" required>
                            <div class="form-text">
                                @if($user->email_verified_at)<span class="text-success"><i class="bi bi-patch-check-fill me-1"></i>Email đã xác thực.</span>@else<span class="text-warning-emphasis"><i class="bi bi-envelope-exclamation me-1"></i>Email chưa xác thực.</span>@endif
                                Đổi email thì email mới phải xác thực lại.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="profile-current-password">Mật khẩu hiện tại</label>
                            <input class="form-control @error('current_password') is-invalid @enderror" id="profile-current-password" name="current_password" type="password" autocomplete="off">
                            <div class="form-text">Chỉ cần nhập khi đổi email hoặc số điện thoại.</div>
                        </div>
                    </div>
                    <button class="btn btn-primary mt-3">Lưu hồ sơ</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Tài khoản</h2></div>
            <ul class="list-group list-group-flush">
                <li class="list-group-item d-flex justify-content-between gap-3"><span class="text-muted">Vai trò</span><strong class="text-end">{{ collect($roles)->map(fn ($role) => $roleLabels[$role] ?? $role)->implode(', ') }}</strong></li>
                <li class="list-group-item d-flex justify-content-between gap-3"><span class="text-muted">Chi nhánh</span><strong class="text-end">{{ $branch->name ?? 'Chưa gán' }}</strong></li>
                <li class="list-group-item d-flex justify-content-between gap-3"><span class="text-muted">Xác thực 2 lớp</span><a class="text-end" href="{{ route('account.two-factor') }}">{{ $user->two_factor_confirmed_at ? 'Đang bật' : 'Chưa bật' }}</a></li>
                <li class="list-group-item d-flex justify-content-between gap-3"><span class="text-muted">Thiết bị đang đăng nhập</span><a class="text-end" href="{{ route('f01.sessions') }}">{{ $activeSessionCount }}</a></li>
                <li class="list-group-item d-flex justify-content-between gap-3"><span class="text-muted">Mật khẩu</span><a class="text-end" href="{{ route('account.password') }}">Đổi mật khẩu</a></li>
            </ul>
        </div>
    </div>
</div>
@endsection
