@extends('layouts.site')
@section('title', 'Đăng nhập · '.$shop['shop_name'])
@section('content')
@php
    // The website page to come back to after signing in (checked again on the server).
    $returnTo = is_string(old('next')) ? old('next') : ($next ?? null);
@endphp
<div class="s-page-head"><div class="s-wrap"><h1>Đăng nhập</h1><p>Xem lại đơn đã đặt, lịch đặt bàn và món yêu thích.</p></div></div>
<section class="s-section">
    <div class="s-wrap" style="max-width:520px">
        <div class="s-panel">
            <form class="s-form" method="post" action="{{ route('customer.login') }}">
                @csrf
                @if($returnTo)<input type="hidden" name="next" value="{{ $returnTo }}">@endif
                <div class="s-field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" maxlength="160" autocomplete="username" value="{{ old('email') }}" required autofocus>
                </div>
                <div class="s-field">
                    <label for="password">Mật khẩu</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <label class="s-check">
                    <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
                    <span>Ghi nhớ đăng nhập trên thiết bị này</span>
                </label>
                @include('partials.captcha-widget')
                <div><button class="s-btn" type="submit">Đăng nhập</button></div>
            </form>
            <p style="margin-top:16px"><a href="{{ route('customer.password.request') }}">Quên mật khẩu?</a></p>
            <p>Chưa có tài khoản? <a href="{{ route('customer.register', $returnTo ? ['next' => $returnTo] : []) }}">Tạo tài khoản</a></p>
            <p><small>Bạn không cần tài khoản để đặt món mang đi hay đặt bàn.</small></p>
        </div>
    </div>
</section>
@endsection
