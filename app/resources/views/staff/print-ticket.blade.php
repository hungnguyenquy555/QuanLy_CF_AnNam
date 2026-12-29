<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Phiếu pha chế #{{ $batch->id }}</title>
<style>body{font:14px/1.45 system-ui,sans-serif;color:#111;margin:0}.sheet{max-width:{{ $paperMm }}mm;margin:20px auto;padding:16px;border:1px solid #ddd}h1{font-size:20px;margin:0;text-align:center}h2{font-size:16px;margin:12px 0 4px}.center{text-align:center}.muted{color:#555}.line{border-top:1px dashed #777;margin:12px 0}.item{padding:9px 0;border-bottom:1px dashed #aaa}.item strong{display:block;font-size:15px}.item small{display:block}.actions{text-align:center;margin:16px}button{padding:10px 18px;cursor:pointer}@media print{@page{size:{{ $paperMm }}mm auto;margin:4mm}.sheet{border:0;margin:0;padding:0}.actions{display:none}}</style></head>
<body><div class="actions"><button onclick="window.print()">In phiếu pha chế</button></div><main class="sheet">
    <h1>{{ mb_strtoupper($shop['shop_name']) }}</h1><div class="center">PHIẾU PHA CHẾ</div><div class="line"></div>
    <strong style="font-size:18px">{{ $batch->place }}</strong><br><span>Lượt gọi #{{ $batch->id }}</span><br><span class="muted">{{ \Carbon\Carbon::parse($batch->created_at)->format('d/m/Y H:i') }}</span>
    <div class="line"></div>
    @foreach($items as $item)
        <div class="item"><strong>{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · {{ $item->size_name_snapshot }}@endif</strong>
            @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<small>+ {{ $topping['name'] }}</small>@endforeach
            @if(\App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null))<small><strong>{{ \App\Support\OrderItems::optionsLabel($item->options_snapshot ?? null) }}</strong></small>@endif
            @if($item->note)<small>Ghi chú: {{ $item->note }}</small>@endif
        </div>
    @endforeach
    <p class="center muted">Kiểm tra bàn trước khi giao món</p>
</main>@if(request()->boolean('auto'))<script>addEventListener('load', () => window.print());</script>@endif
</body></html>
