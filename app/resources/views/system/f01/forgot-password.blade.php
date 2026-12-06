@extends('system.f01._guest_layout')
@section('title', 'Khôi phục mật khẩu · '.($shop['shop_name'] ?? 'An Nam Café'))
@section('content')
<div class="auth-heading">
    <span class="badge text-bg-light border mb-2">F01.04 · Khôi phục mật khẩu</span>
    <h1>Quên mật khẩu</h1>
    <p>Nhập địa chỉ email tài khoản nhân viên. Nếu hợp lệ, liên kết đặt lại mật khẩu dùng một lần sẽ được gửi qua email.</p>
</div>

<form class="auth-form" method="post" action="{{ route('f01.password.forgot.send') }}">
    @csrf
    <div class="mb-4">
        <label class="form-label" for="f01-forgot-email">Email tài khoản</label>
        <input class="form-control" id="f01-forgot-email" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus>
    </div>
    <button type="submit" class="btn btn-primary w-100">Gửi liên kết đặt lại mật khẩu</button>
</form>

<p class="small mt-3"><a href="{{ route('login') }}">← Quay lại trang đăng nhập</a></p>
@endsection
