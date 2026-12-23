@extends('system.f01._guest_layout')
@section('title', 'Quên mật khẩu · '.$shop['shop_name'])
@section('content')
<div class="auth-heading">
    <h1>Quên mật khẩu</h1>
    @if($canSend)
        <p>Nhập email bạn dùng để đăng nhập. Web sẽ gửi vào email đó một liên kết để đặt mật khẩu mới.</p>
    @else
        <p>Quán chưa có hộp thư gửi nên web không gửi được liên kết. Hãy nhờ chủ quán cấp mật khẩu mới cho bạn ở trang Nhân viên.</p>
    @endif
</div>

@if($canSend)
<form class="auth-form" method="post" action="{{ route('f01.password.forgot.send') }}">
    @csrf
    <div class="mb-4">
        <label class="form-label" for="f01-forgot-email">Email tài khoản</label>
        <input class="form-control" id="f01-forgot-email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
    </div>
    <button type="submit" class="btn btn-primary w-100">Gửi liên kết</button>
    @if($onlyOnShopWifi)<p class="form-text mb-0 mt-3"><i class="bi bi-wifi me-1"></i>Mở liên kết bằng máy đang dùng Wi-Fi của quán.</p>@endif
</form>
@endif

<p class="small mt-3"><a href="{{ route('login') }}">← Quay lại trang đăng nhập</a></p>
@endsection
