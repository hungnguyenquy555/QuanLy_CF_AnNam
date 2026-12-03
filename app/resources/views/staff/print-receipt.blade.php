<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Phiếu bàn {{ $order->table_name }}</title>
<style>body{font:13px/1.45 system-ui,sans-serif;color:#111;margin:0}.sheet{max-width:80mm;margin:20px auto;padding:16px;border:1px solid #ddd}h1{font-size:20px;margin:0;text-align:center}.center{text-align:center}.muted{color:#555}.line{border-top:1px dashed #777;margin:12px 0}.item{padding:7px 0}.row{display:flex;justify-content:space-between;gap:8px}.row strong:last-child{white-space:nowrap}.item small{display:block}.total{font-size:16px;font-weight:700}.actions{text-align:center;margin:16px}button{padding:10px 18px;cursor:pointer}@media print{@page{size:80mm auto;margin:4mm}.sheet{border:0;margin:0;padding:0}.actions{display:none}}</style></head>
<body><div class="actions"><button onclick="window.print()">In phiếu</button></div><main class="sheet">
    <h1>AN NAM CAFE</h1><div class="center">{{ $order->status === 'completed' ? 'PHIẾU THANH TOÁN' : 'PHIẾU TẠM TÍNH' }}</div>
    @if($order->is_demo)<p class="center"><strong>DỮ LIỆU MẪU — KHÔNG DÙNG THU TIỀN</strong></p>@endif
    <div class="line"></div><strong>{{ $order->table_name }}</strong><br><span>Đơn #{{ $order->id }}</span><br><span class="muted">{{ now()->format('d/m/Y H:i') }}</span><div class="line"></div>
    @foreach($items as $item)
        <div class="item"><div class="row"><span>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</span><strong>{{ number_format($item->line_total,0,',','.') }} ₫</strong></div>
            @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<small>+ {{ $topping['name'] }}</small>@endforeach
        </div>
    @endforeach
    <div class="line"></div><div class="row total"><span>Tổng cộng</span><strong>{{ number_format($total,0,',','.') }} ₫</strong></div>
    <div class="row"><span>Đã thu</span><span>{{ number_format($paid,0,',','.') }} ₫</span></div>
    <div class="row"><span>Còn lại</span><strong>{{ number_format($total-$paid,0,',','.') }} ₫</strong></div>
    @if($payments->isNotEmpty())<div class="line"></div>@foreach($payments as $payment)<div class="row"><span>{{ $payment->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</span><span>{{ number_format($payment->amount,0,',','.') }} ₫</span></div>@endforeach @endif
    <div class="line"></div><p class="center">Cảm ơn bạn đã ghé An Nam Cafe!</p>
</main></body></html>
