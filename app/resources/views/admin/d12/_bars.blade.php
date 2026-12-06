{{--
    Biểu đồ cột SVG thuần (không thư viện), hỗ trợ giá trị âm và nhiều chuỗi.
    Tham số: $series = list<['label' => string, 'values' => list<int>]>, $legend = list<string>, $colors = list<string>, $money (bool)
--}}
@php
    $legend = $legend ?? [];
    $colors = $colors ?? ['#0d6efd', '#20c997', '#fd7e14'];
    $money = $money ?? true;
    $count = max(1, count($series));
    $perGroup = max(1, count($series[0]['values'] ?? [0]));
    $chartHeight = 160;
    $groupWidth = 12 * $perGroup + 8;
    $width = $count * $groupWidth;
    $all = [];
    foreach ($series as $point) { foreach ($point['values'] as $v) { $all[] = (int) $v; } }
    $posMax = max(0, $all ? max($all) : 0);
    $negMax = max(0, $all ? -min($all) : 0);
    $span = max(1, $posMax + $negMax);
    $zeroY = intdiv($posMax * $chartHeight, $span);
    $labelEvery = max(1, (int) ceil($count / 12));
    $fmt = fn (int $v): string => $money ? number_format($v, 0, ',', '.').' ₫' : number_format($v, 0, ',', '.');
@endphp
<div class="d12-chart">
    <svg viewBox="0 0 {{ $width }} {{ $chartHeight + 22 }}" preserveAspectRatio="none" class="w-100" style="height: 200px" role="img" aria-label="{{ $ariaLabel ?? 'Biểu đồ' }}">
        <line x1="0" y1="{{ $zeroY }}" x2="{{ $width }}" y2="{{ $zeroY }}" stroke="#adb5bd" stroke-width="1" />
        @foreach($series as $i => $point)
            @foreach($point['values'] as $j => $value)
                @php
                    $value = (int) $value;
                    $h = intdiv(abs($value) * $chartHeight, $span);
                    $y = $value >= 0 ? $zeroY - $h : $zeroY;
                    $x = $i * $groupWidth + 4 + $j * 12;
                    $color = $value < 0 ? '#dc3545' : ($colors[$j] ?? '#0d6efd');
                @endphp
                <rect x="{{ $x }}" y="{{ $y }}" width="10" height="{{ max($value === 0 ? 0 : 1, $h) }}" fill="{{ $color }}" rx="1">
                    <title>{{ $point['label'] }}{{ isset($legend[$j]) ? ' · '.$legend[$j] : '' }}: {{ $fmt($value) }}</title>
                </rect>
            @endforeach
            @if($i % $labelEvery === 0)
                <text x="{{ $i * $groupWidth + intdiv($groupWidth, 2) }}" y="{{ $chartHeight + 16 }}" font-size="9" text-anchor="middle" fill="#6c757d">{{ $point['label'] }}</text>
            @endif
        @endforeach
    </svg>
    @if(count($legend) > 1)
        <div class="small text-muted d-flex gap-3 flex-wrap">
            @foreach($legend as $j => $name)
                <span><span class="d-inline-block rounded-1 me-1" style="width:10px;height:10px;background:{{ $colors[$j] ?? '#0d6efd' }}"></span>{{ $name }}</span>
            @endforeach
            <span><span class="d-inline-block rounded-1 me-1" style="width:10px;height:10px;background:#dc3545"></span>Giá trị âm</span>
        </div>
    @endif
</div>
