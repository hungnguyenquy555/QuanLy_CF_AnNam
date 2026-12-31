@extends('layouts.site')
@section('title', 'Quên mật khẩu · '.$shop['shop_name'])
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Quên mật khẩu</h1><p>Nhập email đã đăng ký, quán sẽ gửi liên kết để bạn đặt mật khẩu mới.</p></div></div>
<section class="s-section">
    <div class="s-wrap" style="max-width:520px">
        <div class="s-panel">
            <form class="s-form" method="post" action="{{ route('customer.password.request') }}">
                @csrf
                <div class="s-field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" maxlength="160" autocomplete="email" value="{{ old('email') }}" required autofocus>
                    <small>Liên kết có hiệu lực trong 30 phút. Hãy kiểm tra cả thư mục thư rác.</small>
                </div>
                @include('partials.captcha-widget')
                <div><button class="s-btn" type="submit">Gửi liên kết đặt lại mật khẩu</button></div>
            </form>
            <p style="margin-top:16px"><a href="{{ route('customer.login') }}">← Quay lại đăng nhập</a></p>
        </div>
    </div>
</section>
@endsection
