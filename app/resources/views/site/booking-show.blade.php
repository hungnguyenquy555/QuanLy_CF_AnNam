@extends('layouts.site')
@section('title', 'Đặt bàn '.$reservation->code.' · '.$shop['shop_name'])
@push('head')
<meta name="robots" content="noindex, nofollow">
@endpush
@php
    $reservedAt = \Carbon\Carbon::parse($reservation->reserved_at);
    $weekdays = ['Chủ nhật', 'Thứ hai', 'Thứ ba', 'Thứ tư', 'Thứ năm', 'Thứ sáu', 'Thứ bảy'];
    $status = $reservation->status;
    $open = in_array($status, ['pending', 'confirmed'], true);
    // A waiting booking the shop had already handled was changed by the guest after the shop confirmed it.
    $reconfirm = $status === 'pending' && ! empty($reservation->handled_at);
    $pillClass = match ($status) {
        'confirmed', 'arrived' => 'ok',
        'rejected', 'cancelled', 'no_show' => 'bad',
        default => '',
    };
    $explanations = [
        'pending' => $reconfirm
            ? 'Bạn đã đổi lịch nên quán cần xác nhận lại. Lịch chỉ chắc chắn khi trạng thái là “Đã xác nhận”.'
            : 'Quán đã nhận yêu cầu và sẽ xác nhận sớm. Lịch chỉ chắc chắn khi trạng thái là “Đã xác nhận”.',
        'confirmed' => 'Quán đã giữ chỗ cho bạn. Chỗ được giữ 15 phút sau giờ hẹn, nếu đến muộn hơn hãy gọi báo quán.',
        'rejected' => 'Rất tiếc, quán không nhận được lịch này. Bạn có thể chọn giờ khác.',
        'cancelled' => 'Lịch này đã được hủy.',
        'arrived' => 'Cảm ơn bạn đã ghé quán!',
        'no_show' => 'Quán đã không gặp bạn vào giờ hẹn nên lịch này đã đóng.',
    ];
    $steps = in_array($status, ['pending', 'confirmed', 'arrived'], true) ? [
        ['label' => 'Đã gửi yêu cầu', 'state' => 'done'],
        ['label' => 'Quán xác nhận', 'state' => $status === 'pending' ? 'current' : 'done'],
        ['label' => 'Đến quán', 'state' => match ($status) { 'arrived' => 'done', 'confirmed' => 'current', default => '' }],
    ] : [];
    $values = [
        'name' => old('name', $reservation->name),
        'phone' => old('phone', $reservation->phone),
        'email' => old('email', $reservation->email),
        'date' => old('date', $reservedAt->format('Y-m-d')),
        'time' => old('time', $reservedAt->format('H:i')),
        'guests' => old('guests', $reservation->guests),
        'area_id' => old('area_id', $reservation->area_id),
        'note' => old('note', $reservation->note),
    ];
    $phone = (string) $shop['shop_phone'];
@endphp
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Đặt bàn của bạn</h1><p>Lưu lại mã hoặc trang này để tra cứu, đổi giờ hay hủy lịch.</p></div></div>
<section class="s-section">
    <div class="s-wrap s-two">
        <div class="s-panel">
            <p class="s-post-meta">Mã đặt bàn</p>
            <p class="s-code">{{ $reservation->code }}</p>
            <p><span class="s-pill {{ $pillClass }}">{{ $statusLabel }}</span></p>
            <p>{{ $explanations[$status] ?? '' }}</p>
            @if($steps)
                <ol class="s-steps" aria-label="Tiến trình đặt bàn" style="list-style:none;padding:0">
                    @foreach($steps as $step)
                        <li class="s-step {{ $step['state'] }}" @if($step['state'] === 'current') aria-current="step" @endif>{{ $step['label'] }}</li>
                    @endforeach
                </ol>
            @endif
            <table class="s-table">
                <tbody>
                    <tr><th scope="row">Thời gian</th><td>{{ $weekdays[$reservedAt->dayOfWeek] }}, {{ $reservedAt->format('d/m/Y H:i') }}</td></tr>
                    <tr><th scope="row">Số khách</th><td>{{ $reservation->guests }} khách</td></tr>
                    <tr><th scope="row">Khu vực</th><td>{{ $reservation->area_name ?: 'Không chọn khu vực' }}</td></tr>
                    <tr><th scope="row">Người đặt</th><td>{{ $reservation->name }}</td></tr>
                    @if($open)<tr><th scope="row">Giữ chỗ</th><td>15 phút sau giờ hẹn, không cần đặt cọc</td></tr>@endif
                    @if($reservation->note)<tr><th scope="row">Ghi chú</th><td class="s-prose">{{ $reservation->note }}</td></tr>@endif
                </tbody>
            </table>
            @if($reservation->staff_note)
                <div class="s-review" style="margin-top:16px">
                    <strong>Lời nhắn của quán</strong>
                    <p class="s-prose" style="margin:6px 0 0">{{ $reservation->staff_note }}</p>
                </div>
            @endif
            <p style="margin-top:16px">
                <a class="s-btn light small" href="{{ route('site.booking') }}">Đặt bàn mới</a>
                @if($status === 'arrived')<a class="s-btn small" href="{{ route('site.reviews') }}">Đánh giá trải nghiệm</a>@endif
            </p>
        </div>
        <aside>
            @if($canChange)
                <details class="s-panel" @if($errors->any()) open @endif>
                    <summary><strong>Đổi giờ, số khách hoặc ghi chú</strong></summary>
                    <p><small>Nếu đổi ngày, giờ, số khách hoặc khu vực, lịch sẽ quay về “Chờ quán xác nhận” cho tới khi quán xác nhận lại. Đổi tên, số điện thoại, email hay ghi chú thì trạng thái giữ nguyên.</small></p>
                    @unless($bookingOpen)
                        <p><small>Quán đang tạm ngưng nhận đặt bàn trực tuyến nên chỉ sửa được tên, số điện thoại, email và ghi chú. Muốn đổi giờ hoặc số khách, vui lòng gọi quán.</small></p>
                    @endunless
                    <form class="s-form" method="post" action="{{ route('site.booking.update', $reservation->code) }}" data-submit-once>
                        @csrf
                        @include('site.partials.booking-fields', ['areas' => $areas, 'values' => $values, 'window' => $window, 'idPrefix' => 'change'])
                        <div><button class="s-btn" type="submit">Lưu thay đổi</button></div>
                    </form>
                </details>
            @endif
            @if($canCancel)
                <details class="s-panel" @if($canChange) style="margin-top:16px" @endif>
                    <summary><strong>Hủy đặt bàn</strong></summary>
                    <p>Bạn chắc chắn muốn hủy lịch lúc {{ $reservedAt->format('H:i d/m/Y') }}? Sau khi hủy, lịch không khôi phục được.</p>
                    <form method="post" action="{{ route('site.booking.cancel', $reservation->code) }}" data-submit-once>
                        @csrf
                        <button class="s-btn danger" type="submit">Xác nhận hủy lịch</button>
                    </form>
                </details>
            @endif
            @if(! $canChange)
                <div class="s-panel" @if($canCancel) style="margin-top:16px" @endif>
                    <h2>Cần hỗ trợ?</h2>
                    @if($canCancel)
                        <p>Lịch sắp tới giờ hẹn nên không đổi trên website được nữa.</p>
                    @else
                        <p>Lịch này không còn đổi hay hủy trên website được.</p>
                    @endif
                    @if($phone !== '')<p>Gọi quán: <a href="{{ \App\Support\Website::telHref($phone) }}">{{ $phone }}</a></p>@endif
                    <p><a href="{{ route('site.contact') }}">Gửi lời nhắn cho quán</a></p>
                </div>
            @endif
        </aside>
    </div>
</section>
@endsection
@push('scripts')
<script>
(function () {
    // One tap sends the form once; the buttons come back when the page is shown again from history.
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
