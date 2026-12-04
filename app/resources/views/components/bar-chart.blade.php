@props([
    'points' => [],        // [['value' => int, 'axis' => ?string, 'tip' => string, 'label' => ?string, 'strong' => bool]]
    'label' => 'Biểu đồ cột',
    'width' => 680,
    'height' => 230,
    'axis' => true,        // show the value axis with gridlines
    'money' => true,
])
@php
    $short = function (int $value) use ($money): string {
        if (! $money) { return (string) $value; }
        if ($value >= 1000000) { return rtrim(rtrim(number_format($value / 1000000, 1, ',', '.'), '0'), ',').' tr'; }
        if ($value >= 1000) { return number_format($value / 1000, 0, ',', '.').'k'; }
        return (string) $value;
    };
    $max = max(1, max(array_map(fn ($p) => (int) $p['value'], $points ?: [['value' => 1]])));
    $step = 10 ** max(0, strlen((string) $max) - 1);
    $topValue = (int) (ceil($max / $step) * $step);
    $left = $axis ? 44 : 4; $bottom = 26; $top = 20;
    $plotW = $width - $left - 6; $plotH = $height - $bottom - $top;
    $n = max(1, count($points)); $slot = $plotW / $n; $gap = $n > 20 ? 4 : 8; $barW = max(4, $slot - $gap);
    $base = $top + $plotH;
@endphp
<div class="viz-scroll"><svg class="viz" viewBox="0 0 {{ $width }} {{ $height }}" style="min-width: {{ min($width, 560) }}px" role="img" aria-label="{{ $label }}">
    @if($axis)
        @foreach([0, 0.5, 1] as $f)
            @php $y = $top + $plotH * (1 - $f); @endphp
            <line x1="{{ $left }}" x2="{{ $width - 6 }}" y1="{{ $y }}" y2="{{ $y }}" class="viz-grid"/>
            <text x="{{ $left - 8 }}" y="{{ $y + 4 }}" text-anchor="end" class="viz-axis">{{ $short((int) ($topValue * $f)) }}</text>
        @endforeach
    @endif
    @foreach($points as $i => $p)
        @php
            $value = (int) $p['value'];
            $bh = $value > 0 ? max(4, $plotH * $value / $topValue) : 0;
            $x = $left + $slot * $i + ($slot - $barW) / 2; $y = $base - $bh; $r = min(4, $bh, $barW / 2);
            $strong = $p['strong'] ?? false;
        @endphp
        <g class="viz-hit" data-tip="{{ $p['tip'] }}" tabindex="0">
            <rect x="{{ $left + $slot * $i }}" y="{{ $top }}" width="{{ $slot }}" height="{{ $plotH }}" fill="transparent"/>
            @if($bh > 0)
                <path class="viz-bar {{ $strong ? 'is-today' : '' }}" d="M{{ $x }},{{ $base }} V{{ $y + $r }} Q{{ $x }},{{ $y }} {{ $x + $r }},{{ $y }} H{{ $x + $barW - $r }} Q{{ $x + $barW }},{{ $y }} {{ $x + $barW }},{{ $y + $r }} V{{ $base }} Z"/>
            @endif
            @if(! empty($p['label']))
                <text x="{{ $x + $barW / 2 }}" y="{{ $y - 6 }}" text-anchor="middle" class="viz-label">{{ $p['label'] }}</text>
            @endif
        </g>
        @if(! empty($p['axis']))
            <text x="{{ $x + $barW / 2 }}" y="{{ $height - 8 }}" text-anchor="middle" class="viz-axis {{ $strong ? 'strong' : '' }}">{{ $p['axis'] }}</text>
        @endif
    @endforeach
    <line x1="{{ $left }}" x2="{{ $width - 6 }}" y1="{{ $base }}" y2="{{ $base }}" class="viz-baseline"/>
</svg></div>
@once
<div class="viz-tip" id="viz-tip" role="status" hidden></div>
<script>
(() => {
    const tip = document.getElementById('viz-tip');
    const show = (el, x, y) => { tip.textContent = el.dataset.tip; tip.hidden = false; const r = tip.getBoundingClientRect(); tip.style.left = Math.min(window.innerWidth - r.width - 8, Math.max(8, x - r.width / 2)) + 'px'; tip.style.top = Math.max(8, y - r.height - 12) + 'px'; };
    const bind = () => document.querySelectorAll('[data-tip]:not([data-tip-bound])').forEach((el) => {
        el.dataset.tipBound = '1';
        el.addEventListener('pointermove', (e) => { show(el, e.clientX, e.clientY); el.classList.add('hover'); });
        el.addEventListener('pointerleave', () => { tip.hidden = true; el.classList.remove('hover'); });
        el.addEventListener('focus', () => { const b = el.getBoundingClientRect(); show(el, b.left + b.width / 2, b.top); el.classList.add('hover'); });
        el.addEventListener('blur', () => { tip.hidden = true; el.classList.remove('hover'); });
    });
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', bind) : bind();
})();
</script>
@endonce
