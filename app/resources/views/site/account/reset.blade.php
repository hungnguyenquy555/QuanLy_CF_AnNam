@extends('layouts.site')
@section('title', 'Đặt lại mật khẩu · '.$shop['shop_name'])
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Đặt lại mật khẩu</h1><p>Chọn mật khẩu mới cho tài khoản của bạn.</p></div></div>
<section class="s-section">
    <div class="s-wrap" style="max-width:520px">
        <div class="s-panel">
            <form class="s-form" method="post" action="{{ route('customer.password.update') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="s-field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" maxlength="160" autocomplete="username" value="{{ old('email', $email) }}" required>
                </div>
                <div class="s-field">
                    <label for="password">Mật khẩu mới</label>
                    <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required autofocus>
                    <small>Ít nhất 8 ký tự.</small>
                </div>
                <div class="s-field">
                    <label for="password_confirmation">Nhập lại mật khẩu mới</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" minlength="8" autocomplete="new-password" required>
                </div>
                <div><button class="s-btn" type="submit">Đổi mật khẩu</button></div>
            </form>
            <p style="margin-top:16px"><small>Liên kết hết hạn? <a href="{{ route('customer.password.request') }}">Gửi lại liên kết mới</a>.</small></p>
        </div>
    </div>
</section>
@endsection
