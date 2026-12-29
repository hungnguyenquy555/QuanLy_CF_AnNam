{{-- Tracking page of an online pickup order (SRS A06.10–A06.15). Opened from the private link given after ordering;
     anyone with the link can see the order, so the phone number is partly hidden. --}}
@extends('layouts.site')
@php
    $money = fn ($amount) => number_format((int) $amount, 0, ',', '.').' ₫';
    $jsonList = fn ($value) => is_array($list = json_decode((string) $value, true)) ? $list : [];
    $orderLabel = 'Đơn mang đi #'.$order->pickup_number;
    $placedAt = \Carbon\CarbonImmutable::parse($order->created_at);
    $pickupAt = $order->pickup_at ? \Carbon\CarbonImmutable::parse($order->pickup_at) : null;
    $orderDate = $order->pickup_date ? \Carbon\CarbonImmutable::parse($order->pickup_date) : $placedAt;
    $orderCode = 'Mang đi #'.$order->pickup_number.' ngày '.$orderDate->format('d/m/Y');
    $isCancelled = $stage['key'] === 'rejected';
    $isPending = $stage['key'] === 'pending';
    $isActive = in_array($stage['key'], ['pending', 'confirmed', 'preparing', 'ready'], true);
    $isFinished = in_array($stage['key'], ['served', 'done'], true);
    $isConfirmed = $batch->status === 'confirmed';
    $guestCancelled = $batch->status === 'rejected' && $batch->rejection_reason === 'Khách đã hủy đơn';
    $cancelNote = $guestCancelled ? 'Bạn đã hủy đơn này' : ($batch->status === 'rejected' ? 'Quán không nhận đơn này' : 'Quán đã hủy đơn này');
    $phoneDigits = preg_replace('/\D+/', '', (string) $order->contact_phone);
    $maskedPhone = strlen($phoneDigits) > 6
        ? substr($phoneDigits, 0, 3).str_repeat('•', strlen($phoneDigits) - 6).substr($phoneDigits, -3)
        : $phoneDigits;
    $payLabels = ['cash' => 'Tiền mặt tại quầy khi nhận món', 'transfer' => 'Chuyển khoản tại quầy khi nhận món'];
    $steps = [1 => 'Chờ xác nhận', 2 => 'Đã nhận đơn', 3 => 'Đang pha chế', 4 => 'Sẵn sàng', 5 => 'Hoàn tất'];
    $itemLabels = ['pending' => 'Chờ pha chế', 'preparing' => 'Đang pha chế', 'ready' => 'Sẵn sàng', 'served' => 'Đã giao', 'cancelled' => 'Đã hủy'];
    $itemTones = ['ready' => 'ok', 'served' => 'ok', 'cancelled' => 'bad'];
    $estimate = (int) $items->where('status', '!=', 'cancelled')->sum('line_total');
    $estimateDiscount = min((int) $order->discount_amount, $estimate);
    $reviewRef = $order->status === 'completed' ? $order->tracking_token : $batch->receipt_token;
    $phoneHref = $shop['shop_phone'] ? \App\Support\Website::telHref($shop['shop_phone']) : null;
    $mapUrl = \App\Support\Website::safeUrl((string) $shop['map_url']) ? $shop['map_url'] : null;
    // Lines for "Đặt lại", in the shape the dish page puts in the cart (the cart checks prices again). Dishes the
    // shop cancelled are left out, unless the whole order was cancelled. The dishes of a combo go back as that combo.
    $comboOf = fn ($item) => \App\Support\ComboLines::of($item->options_snapshot ?? null);
    $reorder = ($isCancelled ? $items : $items->where('status', '!=', 'cancelled'))
        ->filter(fn ($item) => $item->product_id)->unique(fn ($item) => $comboOf($item)['key'] ?? 'item-'.$item->id)->map(fn ($item) => ($combo = $comboOf($item)) ? [
        'combo_id' => (int) $combo['combo_id'],
        'combo_choices' => $combo['choices'],
        'name' => $combo['value'],
        'image' => null,
        'option_names' => \App\Support\ComboLines::dishNames($items->filter(fn ($row) => ($comboOf($row)['key'] ?? null) === $combo['key'])->map(fn ($row) => (array) $row)->all(), (int) $combo['quantity']),
        'note' => (string) ($item->note ?? ''),
        'quantity' => (int) $combo['quantity'],
        'unit_price' => intdiv((int) $items->filter(fn ($row) => ($comboOf($row)['key'] ?? null) === $combo['key'])->sum('line_total'), (int) $combo['quantity']),
    ] : [
        'product_id' => (int) $item->product_id,
        'name' => $item->name_snapshot,
        'image' => null,
        'size_id' => $item->product_size_id ? (int) $item->product_size_id : null,
        'size_name' => $item->size_name_snapshot,
        'topping_ids' => array_map('intval', $jsonList($item->topping_ids ?? null)),
        'topping_names' => collect($jsonList($item->toppings_snapshot ?? null))->pluck('name')->filter()->values()->all(),
        'option_value_ids' => array_map('intval', $jsonList($item->option_value_ids ?? null)),
        'option_names' => collect($jsonList($item->options_snapshot ?? null))->pluck('value')->filter()->values()->all(),
        'note' => (string) ($item->note ?? ''),
        'quantity' => (int) $item->quantity,
        'unit_price' => (int) $item->unit_price,
    ])->values()->all();
@endphp
@section('title', $stage['label'].' · '.$orderLabel.' · '.$shop['shop_name'])
@section('description', 'Theo dõi tiến độ đơn mang đi tại '.$shop['shop_name'].'.')

@push('head')
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="same-origin">
@if($isActive)
<noscript><meta http-equiv="refresh" content="30"></noscript>
@endif
<style>
    .s-order-main, .s-order-side { display: grid; gap: 16px; }
    .s-order-main h2, .s-order-side h2 { margin: 0 0 8px; font-size: 1.2rem; }
    .s-order-steps { list-style: none; padding: 0; }
    .s-ready { background: #e3f1e8; color: var(--s-green); padding: 12px 14px; border-radius: 10px; font-weight: 700; }
    .s-pickup-number { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin: 0 0 8px; }
    .s-line-price { text-align: right; white-space: nowrap; }
    .s-line-price small { display: block; }
    .s-line.is-cancelled strong { color: var(--s-muted); text-decoration: line-through; }
    .s-line.is-cancelled .s-line-price { color: var(--s-muted); }
    .s-order-actions p, .s-order-actions form { margin: 10px 0 0; }
    .s-order-note { color: var(--s-muted); }
</style>
@endpush

@section('content')
<section class="s-page-head">
    <div class="s-wrap">
        <h1>{{ $orderLabel }}</h1>
        <p>Đặt lúc {{ $placedAt->format('H:i') }} ngày {{ $placedAt->format('d/m/Y') }}. Lưu trang này để theo dõi đơn.</p>
    </div>
</section>

<section class="s-section">
    <div class="s-wrap s-two" data-order-page data-active="{{ $isActive ? '1' : '0' }}" data-clear-cart="{{ session('clear_cart') ? '1' : '0' }}">
        <div class="s-order-main">
            <div class="s-panel">
                <p class="s-eyebrow">Trạng thái đơn</p>
                <p class="s-status" role="status">{{ $stage['label'] }}</p>
                @if($isCancelled)
                    <p><span class="s-pill bad">{{ $cancelNote }}</span></p>
                    @if(! $guestCancelled && $batch->status === 'rejected' && $batch->rejection_reason)
                        <p><strong>Lý do:</strong> {{ $batch->rejection_reason }}</p>
                    @endif
                    @if($summary['net_paid'] > 0)
                        <p>Đơn đã hủy. Quán sẽ hoàn lại số tiền bạn đã trả, bạn hãy liên hệ quán nếu cần.</p>
                    @else
                        <p>Đơn đã hủy nên bạn không cần thanh toán.</p>
                    @endif
                @else
                    <ol class="s-steps s-order-steps" aria-label="Tiến độ đơn">
                        @foreach($steps as $number => $label)
                            <li class="s-step{{ $stage['step'] >= 5 || $number < $stage['step'] ? ' done' : ($number === $stage['step'] ? ' current' : '') }}" @if($number === $stage['step']) aria-current="step" @endif>{{ $label }}</li>
                        @endforeach
                    </ol>
                    @if($isPending)
                        <p>Đơn đã được gửi tới quán. Quán sẽ xác nhận trong ít phút, và bạn có thể hủy đơn trước lúc đó.</p>
                    @elseif($stage['key'] === 'ready')
                        <p class="s-ready">Mời bạn đến quầy và đọc số #{{ $order->pickup_number }} để nhận món.</p>
                    @elseif($isFinished)
                        <p>Cảm ơn bạn đã ghé {{ $shop['shop_name'] }}!</p>
                    @else
                        <p>Quán đang chuẩn bị món của bạn{{ $pickupAt ? ' cho giờ hẹn '.$pickupAt->format('H:i') : '' }}.</p>
                    @endif
                @endif
                <p data-refresh-note hidden><small class="s-order-note">Trang tự cập nhật mỗi 20 giây.</small></p>
            </div>

            <div class="s-panel">
                <h2>Món trong đơn</h2>
                @foreach($items as $item)
                    @php
                        $toppingNames = collect($jsonList($item->toppings_snapshot ?? null))->pluck('name')->filter()->implode(', ');
                        $details = collect([
                            $item->size_name_snapshot ? 'Size '.$item->size_name_snapshot : null,
                            \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) ?: null,
                        ])->filter()->implode(' · ');
                        $lineCancelled = $item->status === 'cancelled';
                    @endphp
                    <div class="s-line{{ $lineCancelled ? ' is-cancelled' : '' }}">
                        <div>
                            <strong>{{ $item->quantity }} × {{ $item->name_snapshot }}</strong>
                            @if($details !== '')<small>{{ $details }}</small>@endif
                            @if($toppingNames !== '')<small>+ {{ $toppingNames }}</small>@endif
                            @if($item->note)<small>Ghi chú: {{ $item->note }}</small>@endif
                            @if(($isConfirmed && ! $isFinished) || ($lineCancelled && ! $isCancelled))
                                <small><span class="s-pill {{ $itemTones[$item->status] ?? '' }}">{{ $itemLabels[$item->status] ?? $item->status }}</span></small>
                            @endif
                        </div>
                        <div class="s-line-price">
                            @if($lineCancelled)
                                <del>{{ $money($item->line_total) }}</del>
                            @else
                                {{ $money($item->line_total) }}
                            @endif
                            <small>{{ $money($item->unit_price) }} / món</small>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <aside class="s-order-side" aria-label="Thông tin đơn">
            <div class="s-panel">
                <h2>Thông tin nhận món</h2>
                <p class="s-pickup-number"><span>Số lấy món</span><span class="s-code">#{{ $order->pickup_number }}</span></p>
                <ul class="s-meta-list">
                    @if($pickupAt)
                        <li><strong>{{ $isPending ? 'Giờ bạn muốn lấy:' : 'Giờ hẹn lấy:' }}</strong> {{ $pickupAt->format('H:i') }} {{ $pickupAt->isToday() ? 'hôm nay' : 'ngày '.$pickupAt->format('d/m/Y') }}@if($isPending) <small class="s-order-note">(quán sẽ xác nhận)</small>@endif</li>
                    @endif
                    <li><strong>Người nhận:</strong> {{ $order->contact_name }}</li>
                    @if($maskedPhone !== '')
                        <li><strong>Điện thoại:</strong> {{ $maskedPhone }}</li>
                    @endif
                    <li><strong>Thanh toán:</strong> {{ $payLabels[$order->pay_method] ?? 'Tại quầy khi nhận món' }}</li>
                    @if($shop['shop_address'])
                        <li><strong>Lấy món tại:</strong> {{ $shop['shop_address'] }}@if($mapUrl) · <a href="{{ $mapUrl }}" target="_blank" rel="noopener noreferrer">Chỉ đường</a>@endif</li>
                    @endif
                </ul>
            </div>

            <div class="s-panel">
                <h2>Tiền món</h2>
                @if($isCancelled)
                    @if($summary['paid'] > 0 || $summary['refunded'] > 0)
                        <div class="s-sum"><span>Đã thanh toán</span><span>{{ $money($summary['paid']) }}</span></div>
                        @if($summary['refunded'] > 0)
                            <div class="s-sum"><span>Đã hoàn tiền</span><span>{{ $money($summary['refunded']) }}</span></div>
                        @endif
                        @if($summary['credit'] > 0)
                            <div class="s-sum total"><span>Quán cần trả lại bạn</span><span>{{ $money($summary['credit']) }}</span></div>
                        @endif
                    @else
                        <p>Đơn đã hủy, không phát sinh tiền cần trả.</p>
                    @endif
                @elseif(! $isConfirmed)
                    <div class="s-sum"><span>Tạm tính</span><span>{{ $money($estimate) }}</span></div>
                    <div class="s-sum"><span>Phụ phí</span><span>Không có</span></div>
                    @if($estimateDiscount > 0)<div class="s-sum"><span>Voucher {{ $order->voucher_code }}</span><span>−{{ $money($estimateDiscount) }}</span></div>@endif
                    <div class="s-sum total"><span>Dự kiến cần trả</span><span>{{ $money($estimate - $estimateDiscount) }}</span></div>
                    <p><small class="s-order-note">Số tiền chính thức có khi quán xác nhận đơn. Bạn trả tiền khi nhận món.</small></p>
                @else
                    <div class="s-sum"><span>Tạm tính</span><span>{{ $money($summary['subtotal']) }}</span></div>
                    @if($summary['discount'] > 0)
                        <div class="s-sum"><span>{{ $order->voucher_code && $summary['discount'] === (int) $order->voucher_discount ? 'Voucher '.$order->voucher_code : 'Giảm giá' }}</span><span>−{{ $money($summary['discount']) }}</span></div>
                    @endif
                    <div class="s-sum"><span>Phụ phí</span><span>Không có</span></div>
                    <div class="s-sum total"><span>Tổng cộng</span><span>{{ $money($summary['payable']) }}</span></div>
                    @if($summary['paid'] > 0)
                        <div class="s-sum"><span>Đã thanh toán</span><span>{{ $money($summary['paid']) }}</span></div>
                    @endif
                    @if($summary['refunded'] > 0)
                        <div class="s-sum"><span>Đã hoàn tiền</span><span>{{ $money($summary['refunded']) }}</span></div>
                    @endif
                    <div class="s-sum"><strong>Còn phải trả</strong><strong>{{ $money($summary['outstanding']) }}</strong></div>
                    @if($summary['credit'] > 0)
                        <div class="s-sum"><span>Quán cần trả lại bạn</span><span>{{ $money($summary['credit']) }}</span></div>
                    @endif
                    <p><span class="s-pill {{ in_array($summary['status'], ['paid', 'none'], true) ? 'ok' : '' }}">{{ \App\Support\OrderLedger::PAYMENT_STATUS_LABELS[$summary['status']] ?? $summary['status'] }}</span></p>
                @endif
            </div>

            <div class="s-panel s-order-actions">
                <h2>Hỗ trợ đơn hàng</h2>
                @if($isPending)
                    <form method="post" action="{{ route('site.order.cancel', $order->tracking_token) }}" data-two-step="Chắc chắn? Bấm lần nữa để hủy đơn">
                        @csrf
                        <button class="s-btn danger" type="submit">Hủy đơn</button>
                    </form>
                    <p><small class="s-order-note">Bạn chỉ hủy trực tuyến được khi quán chưa xác nhận đơn.</small></p>
                @elseif($isActive)
                    <p><small class="s-order-note">Quán đã nhận đơn nên không hủy trực tuyến được. Nếu cần đổi hoặc hủy, bạn hãy gọi quán.</small></p>
                @endif
                @if($phoneHref)
                    <p><a class="s-btn light" href="{{ $phoneHref }}">Gọi quán {{ $shop['shop_phone'] }}</a></p>
                @endif
                <p><a href="{{ route('site.contact', ['loai' => $isActive ? 'contact' : 'complaint', 'don' => $orderCode]) }}">{{ $isActive ? 'Nhắn cho quán về đơn này' : 'Báo vấn đề với đơn này' }}</a></p>
                @if($isFinished)
                    <p><a class="s-btn" href="{{ route('site.reviews', ['ref' => $reviewRef]) }}">Đánh giá món và dịch vụ</a></p>
                @endif
                @if(! $isActive && $reorder)
                    <p><button class="s-btn light" type="button" data-reorder="{{ json_encode($reorder) }}" data-cart-url="{{ route('site.cart') }}" hidden>Đặt lại các món này</button></p>
                @endif
                <p><small class="s-order-note">Ai có đường dẫn trang này đều xem được đơn, nên bạn đừng chia sẻ công khai.</small></p>
            </div>
        </aside>
    </div>
</section>

@push('scripts')
<script src="{{ asset('site-cart.js') }}?v={{ filemtime(public_path('site-cart.js')) }}"></script>
<script>
(function () {
    var root = document.querySelector('[data-order-page]');
    if (!root) { return; }
    var paused = false;

    // The order was just placed: empty the cart it came from.
    if (root.getAttribute('data-clear-cart') === '1' && window.SiteCart) {
        SiteCart.clear();
        var badge = document.querySelector('[data-cart-count]');
        if (badge) { badge.textContent = '0'; badge.hidden = true; }
    }

    // Cancelling asks twice instead of a browser dialog.
    Array.prototype.forEach.call(document.querySelectorAll('form[data-two-step]'), function (form) {
        var button = form.querySelector('button[type="submit"]');
        var label = button.textContent;
        var armed = false;
        var timer = null;
        form.addEventListener('submit', function (event) {
            if (armed) {
                clearTimeout(timer);
                button.disabled = true;
                button.textContent = 'Đang hủy…';
                return;
            }
            event.preventDefault();
            armed = true;
            paused = true;
            button.textContent = form.getAttribute('data-two-step');
            timer = setTimeout(function () {
                armed = false;
                paused = false;
                button.textContent = label;
            }, 5000);
        });
    });

    // "Đặt lại": a new cart with the same dishes (SRS A06.14). The cart page checks prices and availability again.
    var reorder = document.querySelector('[data-reorder]');
    if (reorder && window.SiteCart) {
        var lines = [];
        try { lines = JSON.parse(reorder.getAttribute('data-reorder')) || []; } catch (e) { lines = []; }
        if (lines.length) {
            var reorderLabel = reorder.textContent;
            var reorderArmed = false;
            var reorderTimer = null;
            reorder.hidden = false;
            reorder.addEventListener('click', function () {
                if (SiteCart.load().items.length && !reorderArmed) {
                    reorderArmed = true;
                    paused = true;
                    reorder.textContent = 'Giỏ đang có món khác. Bấm lần nữa để thay bằng các món này';
                    reorderTimer = setTimeout(function () {
                        reorderArmed = false;
                        paused = false;
                        reorder.textContent = reorderLabel;
                    }, 6000);
                    return;
                }
                clearTimeout(reorderTimer);
                SiteCart.clear();
                lines.forEach(function (line) { SiteCart.add(line); });
                window.location.href = reorder.getAttribute('data-cart-url');
            });
        }
    }

    // While the order is open, reload every 20 seconds to show the new status (SRS A06.11, A06.13 on the web).
    if (root.getAttribute('data-active') === '1') {
        var note = root.querySelector('[data-refresh-note]');
        if (note) { note.hidden = false; }
        var wait = function () {
            setTimeout(function () {
                if (paused) { wait(); } else { window.location.reload(); }
            }, 20000);
        };
        wait();
    }
})();
</script>
@endpush
@endsection
