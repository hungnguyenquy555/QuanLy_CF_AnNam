@extends('layouts.cafe')
@section('title', 'Theo dõi món · '.$table->name.' · '.$shop['shop_name'])
@php
    $money = fn (int|string $amount): string => number_format((int) $amount, 0, ',', '.').' ₫';
    $activeItems = $items->where('status', '!=', 'cancelled');
    $isRejected = $batch->status === 'rejected';
    $isConfirmed = $batch->status === 'confirmed';
    $allServed = $isConfirmed && $activeItems->isNotEmpty() && $activeItems->every(fn ($item) => $item->status === 'served');
    $allMade = $isConfirmed && $activeItems->isNotEmpty() && $activeItems->every(fn ($item) => in_array($item->status, ['ready', 'served'], true));
    $anyReady = $activeItems->contains('status', 'ready');
    $stage = match (true) {
        $isRejected => 'rejected',
        $batch->status === 'pending' => 'pending',
        $allServed => 'served',
        $anyReady => 'ready',
        default => 'preparing',
    };
    $steps = [
        ['label' => 'Đã gửi', 'state' => 'done'],
        ['label' => 'Quán xác nhận', 'state' => $isRejected ? 'failed' : ($isConfirmed ? 'done' : 'current')],
        ['label' => 'Đang pha chế', 'state' => $allMade ? 'done' : ($stage === 'preparing' ? 'current' : '')],
        ['label' => 'Mang ra bàn', 'state' => $allServed ? 'done' : ($stage === 'ready' ? 'current' : '')],
    ];
    $itemLabels = ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Đã xong, đang mang ra', 'served' => 'Đã mang ra', 'cancelled' => 'Đã hủy'];
@endphp
@if(! in_array($stage, ['served', 'rejected'], true))
    @push('head')<meta http-equiv="refresh" content="8">@endpush
@endif
@section('content')
@include('guest.partials.header')
<main class="g-main">
    @include('guest.partials.notices')

    <section class="g-status-hero" aria-live="polite">
        @if($stage === 'pending')
            <div class="g-status-icon pending">@include('guest.partials.icon', ['name' => 'clock'])</div>
            <h1>Đã gửi món cho quán</h1>
            <p>Nhân viên đang kiểm tra yêu cầu của bạn. Món sẽ được pha ngay sau khi quán xác nhận.</p>
        @elseif($stage === 'rejected')
            <div class="g-status-icon bad">@include('guest.partials.icon', ['name' => 'alert'])</div>
            <h1>Quán chưa nhận được yêu cầu này</h1>
            <p>{{ $batch->rejection_reason ?: 'Vui lòng chọn lại món hoặc hỏi nhân viên để được hỗ trợ.' }}</p>
        @elseif($stage === 'served')
            <div class="g-status-icon ok">@include('guest.partials.icon', ['name' => 'check'])</div>
            <h1>Chúc bạn ngon miệng!</h1>
            <p>Tất cả món đã được mang ra. Cần gì thêm, bạn cứ gọi món hoặc bấm “Nhân viên”.</p>
        @elseif($stage === 'ready')
            <div class="g-status-icon ok">@include('guest.partials.icon', ['name' => 'check'])</div>
            <h1>Món đã xong!</h1>
            <p>Nhân viên đang mang món ra bàn {{ $table->name }}.</p>
        @else
            <div class="g-status-icon ok">@include('guest.partials.icon', ['name' => 'check'])</div>
            <h1>Quán đã nhận món</h1>
            <p>Đồ uống của bạn đang được pha chế. Trang này tự cập nhật.</p>
        @endif
        <div class="g-timeline" aria-label="Tiến độ">
            @foreach($steps as $step)
                <div class="g-timeline-step {{ $step['state'] }}"><span class="dot">@if($step['state'] === 'done')✓@elseif($step['state'] === 'failed')!@else{{ $loop->iteration }}@endif</span>{{ $step['label'] }}</div>
            @endforeach
        </div>
    </section>

    <section class="g-card">
        <div class="g-card-head">
            <h2>Lượt gọi #{{ $batch->id }}</h2>
            <span class="g-pill {{ $isRejected ? 'bad' : ($isConfirmed ? 'ok' : 'pending') }}">{{ ['pending' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'rejected' => 'Đã từ chối'][$batch->status] ?? $batch->status }}</span>
        </div>
        @foreach($items as $item)
        <div class="g-order-line">
            @php $dishThumb = \App\Support\ProductImage::thumbFor($item->product_id); @endphp
            <span class="g-line-thumb" aria-hidden="true">@if($dishThumb['image'])<img src="{{ $dishThumb['image'] }}" alt="" loading="lazy">@else{{ $dishThumb['icon'] }}@endif</span>
            <div class="g-line-text">
                <strong>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</strong>
                @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<small>{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</small>@endif
                @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<small>+ {{ $topping['name'] }}</small>@endforeach
                @if($item->note)<small>✎ {{ $item->note }}</small>@endif
                @if($isConfirmed || $item->status === 'cancelled')<span class="g-pill {{ $item->status }}">{{ $itemLabels[$item->status] ?? $item->status }}</span>@endif
            </div>
            <b>{{ $item->status === 'cancelled' ? '—' : $money($item->line_total) }}</b>
        </div>
        @endforeach
        <div class="g-summary-row total"><span>Tạm tính lượt này</span><span>{{ $money($activeItems->sum('line_total')) }}</span></div>
    </section>

    @if($billItems->isNotEmpty())
    <section class="g-card" aria-labelledby="bill-title">
        <div class="g-card-head"><h2 id="bill-title">Hóa đơn tạm tính của bàn</h2></div>
        @foreach($billItems as $line)
            <div class="g-summary-row"><span>{{ $line->quantity }} × {{ $line->name_snapshot }}@if($line->size_name_snapshot) · {{ $line->size_name_snapshot }}@endif</span><span>{{ $money($line->line_total) }}</span></div>
        @endforeach
        @if($bill['discount'] > 0)<div class="g-summary-row"><span>Giảm giá</span><span>−{{ $money($bill['discount']) }}</span></div>@endif
        @if($bill['net_paid'] > 0)<div class="g-summary-row"><span>Đã thanh toán</span><span>−{{ $money($bill['net_paid']) }}</span></div>@endif
        <div class="g-summary-row total"><span>Còn phải trả</span><span>{{ $money($bill['outstanding']) }}</span></div>
    </section>
    @endif

    <div class="g-actions-grid">
        <a class="g-btn" href="{{ route('qr.menu', $batch->qr_token) }}">@include('guest.partials.icon', ['name' => 'plus']) {{ $isRejected ? 'Chọn lại món' : 'Gọi thêm món' }}</a>
        <form method="post" action="{{ route('qr.request', $batch->qr_token) }}">@csrf<input type="hidden" name="type" value="request_bill"><button class="g-btn light" type="submit" aria-label="Yêu cầu thanh toán">@include('guest.partials.icon', ['name' => 'receipt']) Thanh toán</button></form>
    </div>
    @if($isConfirmed)<p class="g-help"><a href="{{ route('site.reviews', ['ref' => $batch->receipt_token]) }}">Đánh giá món và cách phục vụ của quán</a></p>@endif
    <p class="g-help">Thanh toán tại quầy hoặc chuyển khoản sau khi dùng món. @if(! in_array($stage, ['served', 'rejected'], true))Trang tự cập nhật vài giây một lần.@endif</p>
</main>
<script>sessionStorage.removeItem('an-nam-cart:{{ $batch->qr_token }}');</script>
@endsection
