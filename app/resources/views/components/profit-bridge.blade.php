{{-- From revenue down to profit: each cost bar starts where the amount above it ends.
    <x-profit-bridge :steps="[['label' => 'Doanh thu thuần', 'amount' => 100, 'total' => true], ['label' => 'Giá vốn', 'amount' => 30]]"/> --}}
@use('App\Domains\Shared\MoneyService')
@props(['steps' => []])
@php
    $left = 0;
    $bars = [];
    foreach ($steps as $step) {
        $start = ($step['total'] ?? false) ? 0 : $left;
        $left = ($step['total'] ?? false) ? (int) $step['amount'] : $left - (int) $step['amount'];
        $bars[] = $step + ['low' => min($start, $left), 'high' => max($start, $left)];
    }
    $lowest = min(0, ...array_column($bars, 'low'));
    $width = max(1, max(0, ...array_column($bars, 'high')) - $lowest);
    $percent = fn (int $value): string => number_format($value * 100 / $width, 3, '.', '');
@endphp
<div class="viz-legend"><span><i class="s1"></i>Còn lại</span><span><i class="s2"></i>Trừ đi</span></div>
<ol class="bridge">
    @foreach($bars as $bar)
        <li class="{{ ($bar['total'] ?? false) ? 'is-total' : '' }}">
            <span class="bridge-name">{{ $bar['label'] }}@if(($bar['note'] ?? '') !== '')<small>{{ $bar['note'] }}</small>@endif</span>
            <span class="bridge-track">@if($bar['high'] !== $bar['low'])<i class="{{ ($bar['total'] ?? false) ? 's1' : 's2' }}" style="left: {{ $percent($bar['low'] - $lowest) }}%; width: {{ $percent($bar['high'] - $bar['low']) }}%"></i>@endif</span>
            <strong class="bridge-value{{ $bar['amount'] < 0 ? ' text-danger' : '' }}">{{ ($bar['total'] ?? false) || (int) $bar['amount'] === 0 ? '' : '− ' }}{{ MoneyService::formatVnd((int) $bar['amount']) }}</strong>
        </li>
    @endforeach
</ol>
