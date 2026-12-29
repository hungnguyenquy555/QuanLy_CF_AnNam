@php $shop = $receiptShop ?? $shop; @endphp
<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Phiếu {{ $order->place }}</title>
<style>body{font:13px/1.45 system-ui,sans-serif;color:#111;margin:0}.sheet{max-width:{{ $paperMm }}mm;margin:20px auto;padding:16px;border:1px solid #ddd}h1{font-size:20px;margin:0;text-align:center}.center{text-align:center}.muted{color:#555}.line{border-top:1px dashed #777;margin:12px 0}.item{padding:7px 0}.row{display:flex;justify-content:space-between;gap:8px}.row strong:last-child{white-space:nowrap}.item small{display:block}.total{font-size:16px;font-weight:700}.actions{text-align:center;margin:16px}button{padding:10px 18px;cursor:pointer}@media print{@page{size:{{ $paperMm }}mm auto;margin:4mm}.sheet{border:0;margin:0;padding:0}.actions{display:none}}</style></head>
<body><div class="actions"><button onclick="window.print()">In phiếu / Lưu PDF</button><p>Chọn máy in nhiệt hoặc Lưu dưới dạng PDF trong hộp thoại in.</p></div><main class="sheet">
    <h1>{{ mb_strtoupper($shop['shop_name']) }}</h1>@if($shop['shop_address'])<div class="center muted">{{ $shop['shop_address'] }}</div>@endif @if($shop['shop_phone'])<div class="center muted">ĐT: {{ $shop['shop_phone'] }}</div>@endif<div class="center">{{ $order->status === 'completed' ? 'HÓA ĐƠN THANH TOÁN' : 'PHIẾU TẠM TÍNH' }}</div>
    @if($order->is_demo)<p class="center"><strong>DỮ LIỆU MẪU — KHÔNG DÙNG THU TIỀN</strong></p>@endif
    <div class="line"></div><strong>{{ $order->place }}</strong><br><span>{{ $receiptNumber ?? 'Tạm tính' }} · Đơn #{{ $order->id }}</span><br><span class="muted">{{ \Carbon\Carbon::parse($issuedAt ?? now())->format('d/m/Y H:i') }}</span><div class="line"></div>
    @foreach($items as $item)
        <div class="item"><div class="row"><span>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span><strong>{{ number_format($item->line_total,0,',','.') }} ₫</strong></div>
            @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<small>+ {{ $topping['name'] }}</small>@endforeach
            @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<small>{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</small>@endif
        </div>
    @endforeach
    <div class="line"></div>
    @if($summary['discount'] > 0)
    <div class="row"><span>Tiền món</span><span>{{ number_format($summary['subtotal'],0,',','.') }} ₫</span></div>
    <div class="row"><span>Giảm giá</span><span>−{{ number_format($summary['discount'],0,',','.') }} ₫</span></div>
    @endif
    @if(($summary['delivery_fee'] ?? 0) > 0)<div class="row"><span>Phí giao hàng</span><span>{{ number_format($summary['delivery_fee'],0,',','.') }} ₫</span></div>@endif
    <div class="row total"><span>Tổng cộng</span><strong>{{ number_format($summary['payable'],0,',','.') }} ₫</strong></div>
    @foreach($payments as $payment)
        <div class="row"><span>{{ $payment->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</span><span>{{ number_format($payment->amount,0,',','.') }} ₫</span></div>
        @if($payment->method === 'cash' && $payment->tendered)<div class="row muted"><small>Khách đưa {{ number_format($payment->tendered,0,',','.') }} · thối {{ number_format($payment->change_given,0,',','.') }}</small></div>@endif
    @endforeach
    @foreach($refunds as $refund)<div class="row"><span>Hoàn tiền</span><span>−{{ number_format($refund->amount,0,',','.') }} ₫</span></div>@endforeach
    <div class="row"><span>Còn lại</span><strong>{{ number_format($summary['outstanding'],0,',','.') }} ₫</strong></div>
    @if($order->status !== 'completed' && $shop['bank_account_number'])
        <div class="line"></div>
        <div class="center"><strong>Chuyển khoản</strong>
            @if($order->status === 'open' && ! $order->is_demo && $summary['outstanding'] > 0 && \App\Support\VietQr::isConfigured())
                <br><img src="{{ route('staff.orders.transfer-qr', $order->id) }}" alt="Mã VietQR" width="150" height="150" style="display:block;margin:6px auto"><small class="muted">Quét bằng app ngân hàng · nội dung {{ \App\Support\VietQr::note($order) }}</small>
            @endif
            <br>{{ $shop['bank_name'] }} · {{ $shop['bank_account_number'] }}<br>{{ $shop['bank_account_name'] }}
        </div>
    @endif
    <div class="line"></div><p class="center">{{ $shop['receipt_footer'] }}</p>
</main>@if(request()->boolean('auto'))<script>addEventListener('load', () => window.print());</script>@endif
</body></html>
