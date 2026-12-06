@extends('system.f01._guest_layout')
@section('title', 'Đặt lại mật khẩu · '.($shop['shop_name'] ?? 'An Nam Café'))
@section('content')
<div class="auth-heading">
    <span class="badge text-bg-light border mb-2">F01.04 · Đặt lại mật khẩu</span>
    <h1>Thiết lập mật khẩu mới</h1>
    <p>Mật khẩu mới cần tối thiểu 12 ký tự, bao gồm chữ hoa, chữ thường và chữ số.</p>
</div>

<form class="auth-form" method="post" action="{{ route('f01.password.reset.submit') }}">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">

    <div class="mb-3">
        <label class="form-label" for="f01-reset-email">Email tài khoản</label>
        <input class="form-control" id="f01-reset-email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required>
    </div>
    <div class="mb-3">
        <label class="form-label" for="f01-reset-password">Mật khẩu mới</label>
        <input class="form-control" id="f01-reset-password" type="password" name="password" minlength="12" autocomplete="new-password" required>
    </div>
    <div class="mb-4">
        <label class="form-label" for="f01-reset-password-confirm">Xác nhận mật khẩu mới</label>
        <input class="form-control" id="f01-reset-password-confirm" type="password" name="password_confirmation" minlength="12" autocomplete="new-password" required>
    </div>
    <button type="submit" class="btn btn-primary w-100">Cập nhật mật khẩu</button>
</form>

<p class="small mt-3"><a href="{{ route('login') }}">← Quay lại trang đăng nhập</a></p>
@endsection
