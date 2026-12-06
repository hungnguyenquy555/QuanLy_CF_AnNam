{{-- Contact, feedback and complaint form with the shop's contact details (SRS A09.08–A09.09, A05.14). Sender details are only seen by the shop. --}}
@extends('layouts.site')
@php
    $customer = auth('customer')->user();
    $old = fn (string $key, $default = '') => is_scalar($value = old($key, $default)) ? (string) $value : '';
    $kindValue = $old('kind', $kind);
    $socials = array_filter([
        'Facebook' => $shop['social_facebook'], 'TikTok' => $shop['social_tiktok'],
        'Instagram' => $shop['social_instagram'], 'Zalo' => $shop['social_zalo'],
    ], fn ($url) => \App\Support\Website::safeUrl((string) $url));
@endphp
@section('title', 'Liên hệ · '.$shop['shop_name'])
@section('description', 'Gửi câu hỏi, góp ý hoặc khiếu nại tới '.$shop['shop_name'].'.')
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Liên hệ với quán</h1><p>Gửi câu hỏi, góp ý hoặc khiếu nại. Quán sẽ trả lời qua email hoặc số điện thoại bạn để lại.</p></div></div>
<section class="s-section">
    <div class="s-wrap s-two">
        <div class="s-panel">
            <h2 style="margin-top:0">Gửi tin nhắn cho quán</h2>
            <form class="s-form" method="post" action="{{ route('site.contact.store') }}" data-contact-form>
                @csrf
                <div class="s-field">
                    <label for="contact-kind">Bạn muốn gửi</label>
                    <select id="contact-kind" name="kind">
                        @foreach(\App\Http\Controllers\FeedbackController::MESSAGE_KINDS as $value => $label)<option value="{{ $value }}" @selected($kindValue === $value)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div class="s-field">
                    <label for="contact-name">Họ tên</label>
                    <input id="contact-name" name="name" required maxlength="80" autocomplete="name" value="{{ $old('name', $customer?->name) }}" @error('name') aria-invalid="true" @enderror>
                </div>
                <div class="row2">
                    <div class="s-field">
                        <label for="contact-email">Email</label>
                        <input id="contact-email" type="email" name="email" maxlength="160" autocomplete="email" aria-describedby="contact-reach-hint" value="{{ $old('email', $customer?->email) }}" @error('email') aria-invalid="true" @enderror>
                    </div>
                    <div class="s-field">
                        <label for="contact-phone">Số điện thoại</label>
                        <input id="contact-phone" type="tel" name="phone" maxlength="20" inputmode="tel" autocomplete="tel" pattern="\+?[0-9 .]{8,15}" title="Từ 8 đến 15 chữ số, có thể có dấu cách hoặc dấu chấm" aria-describedby="contact-reach-hint" value="{{ $old('phone', $customer?->phone) }}" @error('phone') aria-invalid="true" @enderror>
                    </div>
                </div>
                <p class="s-post-meta" id="contact-reach-hint" style="margin:-6px 0 0">Cần ít nhất email hoặc số điện thoại để quán trả lời bạn.</p>
                <div class="s-field">
                    <label for="contact-order">Mã đơn hoặc mã đặt bàn <small>(nếu có)</small></label>
                    <input id="contact-order" name="order_code" maxlength="40" autocomplete="off" aria-describedby="contact-order-hint" value="{{ $old('order_code', $orderCode) }}">
                    <small id="contact-order-hint">Nên điền khi góp ý hoặc khiếu nại về một đơn cụ thể, để quán tra cứu nhanh hơn.</small>
                </div>
                <div class="s-field">
                    <label for="contact-message">Nội dung</label>
                    <textarea id="contact-message" name="message" rows="6" required minlength="10" maxlength="2000" aria-describedby="contact-message-hint" @error('message') aria-invalid="true" @enderror>{{ $old('message') }}</textarea>
                    <small id="contact-message-hint">Từ 10 đến 2.000 ký tự.</small>
                </div>
                <div class="s-hp" aria-hidden="true"><label for="contact-website">Để trống ô này</label><input id="contact-website" type="text" name="website" value="" tabindex="-1" autocomplete="off"></div>
                <p class="s-post-meta" style="margin:0">Sau khi gửi, bạn nhận được một mã tiếp nhận (dạng LH-…). Quán sẽ liên hệ lại qua email hoặc số điện thoại bạn để lại; khi trao đổi, bạn chỉ cần báo mã này.</p>
                <p class="s-post-meta" style="margin:0">Thông tin của bạn chỉ dùng để quán trả lời và xử lý yêu cầu này, không hiển thị công khai. Xem <a href="{{ route('site.policy', 'bao-mat') }}">chính sách bảo mật</a>.</p>
                <button class="s-btn" type="submit">Gửi cho quán</button>
            </form>
        </div>

        <aside class="s-info" style="grid-template-columns:1fr" aria-labelledby="shop-contact-title">
            <h2 class="visually-hidden" id="shop-contact-title">Thông tin liên hệ của quán</h2>
            @if($shop['shop_address'])
                <div>
                    <h3>Địa chỉ</h3>
                    <p style="margin:0">{{ $shop['shop_address'] }}</p>
                    @if(\App\Support\Website::safeUrl($shop['map_url']))<p style="margin:6px 0 0"><a href="{{ $shop['map_url'] }}" target="_blank" rel="noopener">Xem bản đồ và chỉ đường</a></p>@endif
                </div>
            @endif
            @if($shop['shop_phone'])
                <div>
                    <h3>Điện thoại</h3>
                    <p style="margin:0"><a href="{{ \App\Support\Website::telHref($shop['shop_phone']) }}">{{ $shop['shop_phone'] }}</a></p>
                </div>
            @endif
            <div>
                <h3>Giờ mở cửa</h3>
                <p style="margin:0">{{ $shop['opening_hours'] ?: $shop['open_time'].' – '.$shop['close_time'].' hằng ngày' }}</p>
                @if($shop['closed_note'])<p style="margin:6px 0 0">{{ $shop['closed_note'] }}</p>@endif
            </div>
            @if($socials)
                <div>
                    <h3>Mạng xã hội</h3>
                    <p style="margin:0;display:flex;gap:12px;flex-wrap:wrap">@foreach($socials as $label => $url)<a href="{{ $url }}" target="_blank" rel="noopener">{{ $label }}</a>@endforeach</p>
                </div>
            @endif
            <div>
                <h3>Hỗ trợ nhanh</h3>
                <ul style="margin:0;padding-left:18px">
                    <li><a href="{{ route('site.faq') }}">Câu hỏi thường gặp</a></li>
                    @if($shop['booking_enabled'] === '1')<li><a href="{{ route('site.booking') }}">Đặt bàn trực tuyến</a></li>@endif
                    <li><a href="{{ route('site.reviews') }}">Viết đánh giá cho quán</a></li>
                </ul>
            </div>
        </aside>
    </div>
</section>
@push('scripts')
<script>
(function () {
    // The shop needs at least one way to answer: email or phone.
    var form = document.querySelector('[data-contact-form]');
    if (!form) return;
    var email = form.querySelector('[name="email"]');
    var phone = form.querySelector('[name="phone"]');
    function sync() {
        var missing = email.value.trim() === '' && phone.value.trim() === '';
        email.setCustomValidity(missing ? 'Hãy để lại email hoặc số điện thoại để quán trả lời.' : '');
    }
    email.addEventListener('input', sync);
    phone.addEventListener('input', sync);
    sync();
})();
</script>
@endpush
@endsection
