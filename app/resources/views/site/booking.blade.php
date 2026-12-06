@extends('layouts.site')
@section('title', 'Đặt bàn · '.$shop['shop_name'])
@section('description', 'Gửi yêu cầu đặt bàn trực tuyến tại '.$shop['shop_name'].'. Quán xác nhận lại trước giờ hẹn.')
@php
    $capacity = max(1, (int) $shop['booking_capacity']);
    $values = [
        'name' => old('name', $customer?->name),
        'phone' => old('phone', $customer?->phone),
        'email' => old('email', $customer?->email),
        'date' => old('date', $window['first_date']),
        'time' => old('time'),
        'guests' => old('guests', min(2, $capacity)),
        'area_id' => old('area_id'),
        'note' => old('note'),
    ];
    $phone = (string) $shop['shop_phone'];
    $errorStyle = 'display:block;color:var(--s-red);font-weight:600';
@endphp
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Đặt bàn</h1><p>Gửi yêu cầu trước, quán sẽ xác nhận lại với bạn trước giờ hẹn.</p></div></div>
<section class="s-section">
    <div class="s-wrap">
        <div class="s-two">
            <div>
                @if($shop['booking_enabled'] !== '1' || ! $window['bookable'])
                    <div class="s-empty">
                        @if($shop['booking_enabled'] !== '1')
                            <h2>Quán đang tạm ngưng nhận đặt bàn trực tuyến</h2>
                        @else
                            <h2>Hiện chưa có giờ nào nhận đặt bàn trực tuyến</h2>
                        @endif
                        <p>Bạn vẫn có thể đến trực tiếp hoặc gọi cho quán để hỏi chỗ trống.</p>
                        @if($phone !== '')
                            <p><a class="s-btn" href="{{ \App\Support\Website::telHref($phone) }}">Gọi {{ $phone }}</a></p>
                        @endif
                        <p><a href="{{ route('site.contact') }}">Gửi lời nhắn cho quán</a></p>
                    </div>
                @else
                    <div class="s-panel">
                        <h2>Thông tin đặt bàn</h2>
                        <form class="s-form" method="post" action="{{ route('site.booking.store') }}" data-submit-once>
                            @csrf
                            <input type="hidden" name="request_key" value="{{ old('request_key', \Illuminate\Support\Str::random(32)) }}">
                            @include('site.partials.booking-fields', ['areas' => $areas, 'values' => $values, 'window' => $window, 'idPrefix' => 'booking'])
                            <p><small>Khi gửi yêu cầu, bạn đồng ý với <a href="{{ route('site.policy', 'dieu-khoan') }}">điều khoản sử dụng</a> và <a href="{{ route('site.policy', 'bao-mat') }}">chính sách bảo mật</a> của quán.</small></p>
                            <div><button class="s-btn" type="submit">Gửi yêu cầu đặt bàn</button></div>
                        </form>
                    </div>
                @endif
            </div>
            <aside>
                <div class="s-panel">
                    <h2>Lưu ý khi đặt bàn</h2>
                    <ul>
                        <li>Đây là <strong>yêu cầu đặt bàn</strong>. Lịch chỉ chắc chắn khi trạng thái chuyển sang “Đã xác nhận”.</li>
                        <li>Không cần đặt cọc. Bạn gọi món và thanh toán tại quán như bình thường.</li>
                        <li>Quán giữ chỗ 15 phút sau giờ hẹn. Nếu đến muộn hơn, hãy gọi báo cho quán.</li>
                        <li>Quán xếp chỗ theo khu vực bạn chọn khi còn trống, nhưng không giữ được một bàn cụ thể.</li>
                        <li>Nhóm trên {{ $capacity }} khách hoặc tổ chức tiệc, vui lòng @if($phone !== '')gọi <a href="{{ \App\Support\Website::telHref($phone) }}">{{ $phone }}</a>@else<a href="{{ route('site.contact') }}">liên hệ quán</a>@endif.</li>
                        <li>Sau khi gửi, bạn nhận một mã đặt bàn để tra cứu, đổi giờ hoặc hủy lịch trước giờ hẹn.</li>
                    </ul>
                    @if($customer)
                        <p><small>Lịch đặt của bạn được lưu trong <a href="{{ route('customer.account') }}#dat-ban">trang tài khoản</a>.</small></p>
                    @else
                        <p><small><a href="{{ route('customer.login') }}">Đăng nhập</a> để xem lại các lịch đã đặt trong tài khoản. Không bắt buộc.</small></p>
                    @endif
                </div>
                <div class="s-panel" style="margin-top:16px">
                    <h2>Đã có mã đặt bàn?</h2>
                    <form class="s-form" method="get" action="{{ route('site.booking') }}">
                        <div class="s-field">
                            <label for="lookup-code">Mã đặt bàn</label>
                            <input id="lookup-code" name="ma" maxlength="20" value="{{ $lookup }}" placeholder="DB-XXXXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" required @error('ma') aria-invalid="true" @enderror>
                            @error('ma')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
                        </div>
                        <div><button class="s-btn light small" type="submit">Tra cứu lịch</button></div>
                    </form>
                </div>
            </aside>
        </div>
    </div>
</section>
@endsection
@push('scripts')
<script>
(function () {
    // One tap sends the booking once; the button comes back when the page is shown again from history.
    var buttons = document.querySelectorAll('form[data-submit-once] button[type="submit"]');
    document.querySelectorAll('form[data-submit-once]').forEach(function (form) {
        form.addEventListener('submit', function () {
            form.querySelectorAll('button[type="submit"]').forEach(function (button) { button.disabled = true; });
        });
    });
    window.addEventListener('pageshow', function () {
        buttons.forEach(function (button) { button.disabled = false; });
    });
})();
</script>
@endpush
