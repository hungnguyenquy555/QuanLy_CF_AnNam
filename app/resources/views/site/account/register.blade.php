@extends('layouts.site')
@section('title', 'Tạo tài khoản · '.$shop['shop_name'])
@section('content')
@php
    // The website page to come back to after signing up (checked again on the server).
    $returnTo = is_string(old('next')) ? old('next') : ($next ?? null);
@endphp
<div class="s-page-head"><div class="s-wrap"><h1>Tạo tài khoản</h1><p>Lưu đơn đã đặt, lịch đặt bàn và món yêu thích của bạn.</p></div></div>
<section class="s-section">
    <div class="s-wrap" style="max-width:600px">
        <div class="s-panel">
            <form class="s-form" method="post" action="{{ route('customer.register') }}">
                @csrf
                @if($returnTo)<input type="hidden" name="next" value="{{ $returnTo }}">@endif
                <div class="s-field">
                    <label for="name">Họ và tên</label>
                    <input id="name" name="name" maxlength="80" autocomplete="name" value="{{ old('name') }}" required>
                </div>
                <div class="s-field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" maxlength="160" autocomplete="email" value="{{ old('email') }}" required>
                    <small>Dùng để đăng nhập và nhận liên kết đặt lại mật khẩu.</small>
                </div>
                <div class="s-field">
                    <label for="phone">Số điện thoại <small>(không bắt buộc)</small></label>
                    <input id="phone" name="phone" type="tel" inputmode="tel" maxlength="20" autocomplete="tel" value="{{ old('phone') }}">
                    <small>Điền sẵn khi bạn đặt món hoặc đặt bàn.</small>
                </div>
                <div class="row2">
                    <div class="s-field">
                        <label for="password">Mật khẩu</label>
                        <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required>
                        <small>Ít nhất 8 ký tự.</small>
                    </div>
                    <div class="s-field">
                        <label for="password_confirmation">Nhập lại mật khẩu</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" minlength="8" autocomplete="new-password" required>
                    </div>
                </div>
                <label class="s-check">
                    <input type="checkbox" name="terms" value="1" @checked(old('terms')) required>
                    <span>Tôi đồng ý với <a href="{{ route('site.policy', 'dieu-khoan') }}" target="_blank" rel="noopener">điều khoản sử dụng</a> và <a href="{{ route('site.policy', 'bao-mat') }}" target="_blank" rel="noopener">chính sách bảo mật</a> của quán.</span>
                </label>
                <label class="s-check">
                    <input type="checkbox" name="marketing_email" value="1" @checked(old('marketing_email'))>
                    <span>Nhận tin khuyến mãi và sự kiện qua email. Không bắt buộc, bạn có thể tắt bất cứ lúc nào trong trang tài khoản.</span>
                </label>
                <div class="s-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                @include('partials.captcha-widget')
                <div><button class="s-btn" type="submit">Tạo tài khoản</button></div>
            </form>
            <p style="margin-top:16px">Đã có tài khoản? <a href="{{ route('customer.login', $returnTo ? ['next' => $returnTo] : []) }}">Đăng nhập</a></p>
            <p><small>Bạn không cần tài khoản để đặt món mang đi hay đặt bàn.</small></p>
        </div>
    </div>
</section>
@endsection
