@php
    $tpl = $payload['template'] ?? [];
    $order = $payload['order'] ?? [];
    $summary = $payload['summary'] ?? [];
    $fmt = fn ($n) => number_format((int) $n, 0, ',', '.').' ₫';
    $paper = (int) ($tpl['paper_mm'] ?? 80);
@endphp
<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Phiếu {{ $invoice->invoice_code }}</title>
<style>body{font:13px/1.45 system-ui,sans-serif;color:#111;margin:0}.sheet{max-width:{{ $paper }}mm;margin:20px auto;padding:16px;border:1px solid #ddd}h1{font-size:18px;margin:0;text-align:center}.center{text-align:center}.muted{color:#555}.line{border-top:1px dashed #777;margin:12px 0}.item{padding:6px 0}.row{display:flex;justify-content:space-between;gap:8px}.item small{display:block}.total{font-size:16px;font-weight:700}.actions{text-align:center;margin:16px}.reprint{border:2px solid #111;text-align:center;font-weight:700;padding:4px;margin-bottom:8px}button{padding:10px 18px;cursor:pointer}img.logo{display:block;margin:0 auto 6px;max-width:60%;max-height:60px}@media print{@page{size:{{ $paper }}mm auto;margin:4mm}.sheet{border:0;margin:0;padding:0}.actions{display:none}}</style></head>
<body><div class="actions"><button onclick="window.print()">In phiếu / Lưu PDF</button></div><main class="sheet">
    @if($reprint)<div class="reprint">BẢN IN LẠI</div>@endif
    @if(($tpl['show_logo'] ?? '1') === '1' && ! empty($tpl['logo_url']))<img class="logo" src="{{ $tpl['logo_url'] }}" alt="Logo">@endif
    <h1>{{ mb_strtoupper($tpl['legal_name'] ?: ($tpl['shop_name'] ?? '')) }}</h1>
    @if(! empty($tpl['shop_address']))<div class="center muted">{{ $tpl['shop_address'] }}</div>@endif
    @if(! empty($tpl['shop_phone']))<div class="center muted">ĐT: {{ $tpl['shop_phone'] }}</div>@endif
    @if(! empty($tpl['tax_code']))<div class="center muted">MST: {{ $tpl['tax_code'] }}</div>@endif
    <div class="center">PHIẾU TÍNH TIỀN</div>
    <div class="line"></div>
    @if(($tpl['show_table'] ?? '1') === '1')<strong>{{ $payload['place'] ?? '' }}</strong><br>@endif
    <span>{{ $invoice->invoice_code }} · {{ $payload['receipt_number'] ?? '' }} · Đơn #{{ $invoice->order_id }}</span><br>
    <span class="muted">{{ \Carbon\Carbon::parse($payload['issued_at'] ?? $invoice->issued_at)->format('d/m/Y H:i') }}</span>
    @if(! empty($payload['adjustment']))<br><span class="muted">Thay thế phiếu {{ $payload['adjustment']['replaces'] }} — {{ $payload['adjustment']['reason'] }}</span>@endif
    <div class="line"></div>
    @foreach($payload['items'] ?? [] as $item)
        <div class="item"><div class="row"><span>{{ $item['quantity'] }} × {{ $item['name_snapshot'] }}@if(! empty($item['size_name_snapshot'])) · {{ $item['size_name_snapshot'] }}@endif</span><strong>{{ $fmt($item['line_total']) }}</strong></div>
            @foreach(json_decode($item['toppings_snapshot'] ?? '[]', true) ?: [] as $topping)<small>+ {{ $topping['name'] }}</small>@endforeach
        </div>
    @endforeach
    <div class="line"></div>
    @if(($summary['discount'] ?? 0) > 0)
        <div class="row"><span>Tiền món</span><span>{{ $fmt($summary['subtotal']) }}</span></div>
        <div class="row"><span>Giảm giá</span><span>−{{ $fmt($summary['discount']) }}</span></div>
    @endif
    @if(($summary['delivery_fee'] ?? 0) > 0)<div class="row"><span>Phí giao hàng</span><span>{{ $fmt($summary['delivery_fee']) }}</span></div>@endif
    <div class="row total"><span>Tổng cộng</span><strong>{{ $fmt($summary['payable'] ?? 0) }}</strong></div>
    @if(($tpl['show_payment_detail'] ?? '1') === '1')
        @foreach($payload['payments'] ?? [] as $payment)
            <div class="row"><span>{{ ($payment['method'] ?? '') === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</span><span>{{ $fmt($payment['amount']) }}</span></div>
        @endforeach
        @foreach($payload['refunds'] ?? [] as $refund)<div class="row"><span>Hoàn tiền</span><span>−{{ $fmt($refund['amount']) }}</span></div>@endforeach
    @endif
    <div class="row"><span>Còn lại</span><strong>{{ $fmt($summary['outstanding'] ?? 0) }}</strong></div>
    <div class="line"></div>
    @if(! empty($tpl['footer']))<p class="center">{{ $tpl['footer'] }}</p>@endif
    @if(! empty($tpl['policy']))<p class="center muted">{{ $tpl['policy'] }}</p>@endif
    @if(! empty($tpl['qr_url']))<p class="center muted">{{ $tpl['qr_url'] }}</p>@endif
    <p class="center muted">Phiếu POS không phải hóa đơn điện tử pháp lý.</p>
</main></body></html>