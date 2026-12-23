@extends('layouts.metis')
@section('title', 'Báo danh · '.$shop['shop_name'])
@section('topbar', 'Báo danh')

@section('content')
<div class="card mx-auto" style="max-width: 26rem">
    <div class="card-body text-center vstack gap-3">
        @if($open)
            <i class="bi bi-check-circle text-success display-4"></i>
            <div class="h5 mb-0">Bạn đã báo danh lúc {{ substr($open->check_in_at, 11, 5) }}</div>
            <a class="btn btn-primary" href="{{ route('d06.me') }}">Xem chấm công của tôi</a>
        @elseif(! $valid)
            <i class="bi bi-clock-history text-warning display-4"></i>
            <div class="h5 mb-0">Mã QR đã hết hạn</div>
            <div class="text-muted">Hãy quét lại mã đang hiện trên màn hình quầy.</div>
        @elseif(! $networkOk)
            <i class="bi bi-wifi-off text-danger display-4"></i>
            <div class="h5 mb-0">Chưa kết nối Wi-Fi của quán</div>
            <div class="text-muted">Bật Wi-Fi của quán trên điện thoại rồi quét lại mã.</div>
        @else
            <i class="bi bi-person-check text-primary display-4"></i>
            <div class="h5 mb-0">Đang báo danh…</div>
            <form method="post" action="{{ route('d06.scan.check-in') }}" id="scan-form">@csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <input type="hidden" name="request_key" value="{{ $requestKey }}">
                <button class="btn btn-primary btn-lg w-100"><i class="bi bi-check2-circle me-1"></i>Báo danh</button>
            </form>
            <script>document.getElementById('scan-form').requestSubmit();</script>
        @endif
    </div>
</div>
@endsection
