@extends('system.f01._guest_layout')
@section('title', 'Đặt mật khẩu mới · '.$shop['shop_name'])
@section('content')
<div class="auth-heading">
    <h1>Đặt mật khẩu mới</h1>
    <p>Ít nhất 12 ký tự, có chữ hoa, chữ thường và số.</p>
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
        <label class="form-label" for="f01-reset-password-confirm">Nhập lại mật khẩu mới</label>
        <input class="form-control" id="f01-reset-password-confirm" type="password" name="password_confirmation" minlength="12" autocomplete="new-password" required>
    </div>
    <button type="submit" class="btn btn-primary w-100">Lưu mật khẩu mới</button>
</form>

<p class="small mt-3"><a href="{{ route('login') }}">← Quay lại trang đăng nhập</a></p>
@endsection
