{{-- Columns over time with a value axis: <x-column-chart :points="[['label' => '23/12', 'values' => [120000]]]" :legend="['Doanh thu']" label="..."/>
    One or two series on the same axis; negative values are drawn below the zero line. The highest column carries its value. --}}
@use('App\Domains\Shared\MoneyService')
@props(['points' => [], 'legend' => [], 'label' => 'Biểu đồ cột', 'money' => true, 'unit' => '', 'height' => 210])
@php
    $points = array_values($points);
    $values = array_merge([0], ...array_map(fn (array $p): array => array_map(intval(...), $p['values']), $points));
    $highest = max($values);
    $lowest = min($values);
    $step = 1;
    for ($i = 0, $power = 1; $step * 4 < $highest - $lowest; $i++) {
        $step = $power * [2, 5, 10][$i % 3];
        $power *= $i % 3 === 2 ? 10 : 1;
    }
    $top = max($step, intdiv($highest + $step - 1, $step) * $step);
    $bottom = -intdiv(-$lowest + $step - 1, $step) * $step;
    $percent = fn (int $value): string => number_format($value * 100 / ($top - $bottom), 3, '.', '');
    $short = function (int $value) use ($money): string {
        $size = abs($value);
        [$divisor, $suffix] = match (true) {
            ! $money => [1, ''],
            $size >= 1000000000 => [1000000000, ' tỷ'],
            $size >= 1000000 => [1000000, ' tr'],
            $size >= 1000 => [1000, 'k'],
            default => [1, ''],
        };
        $text = $divisor === 1 ? number_format($size, 0, ',', '.') : rtrim(rtrim(number_format($size / $divisor, 1, ',', '.'), '0'), ',');

        return ($value < 0 ? '−' : '').$text.$suffix;
    };
    $full = fn (int $value): string => $money ? MoneyService::formatVnd($value) : trim(number_format($value, 0, ',', '.').' '.$unit);
    $labelEvery = max(1, intdiv(count($points) + 9, 10));
    $peak = $highest > 0 ? $highest : null;
@endphp
<div class="cols{{ count($points[0]['values'] ?? []) < 2 ? ' is-single' : '' }}" role="group" aria-label="{{ $label }}" style="--cols-h: {{ (int) $height }}px">
    @if(count($legend) > 1)
        <div class="viz-legend">@foreach($legend as $j => $name)<span><i class="s{{ $j + 1 }}"></i>{{ $name }}</span>@endforeach</div>
    @endif
    <div class="cols-frame">
        <div class="cols-axis" aria-hidden="true">@for($tick = $bottom; $tick <= $top; $tick += $step)<span style="bottom: {{ $percent($tick - $bottom) }}%">{{ $short($tick) }}</span>@endfor</div>
        <div class="cols-plot">
            @for($tick = $bottom; $tick <= $top; $tick += $step)<i class="cols-grid{{ $tick === 0 ? ' is-zero' : '' }}" style="bottom: {{ $percent($tick - $bottom) }}%"></i>@endfor
            <div class="cols-bands">
                @foreach($points as $i => $point)
                    @php
                        $lines = [];
                        foreach ($point['values'] as $j => $value) {
                            $series = count($legend) > 1 ? ($legend[$j] ?? '') : '';
                            $lines[] = ($series === '' ? '' : $series.': ').$full((int) $value);
                        }
                        $tip = ($point['title'] ?? $point['label'])."\n".implode("\n", $lines).(isset($point['note']) ? "\n".$point['note'] : '');
                    @endphp
                    <div class="cols-band" tabindex="0" data-tip="{{ $tip }}" aria-label="{{ str_replace("\n", ', ', $tip) }}">
                        @foreach($point['values'] as $j => $value)
                            @php $value = (int) $value; @endphp
                            <span class="cols-slot">
                                @if($value !== 0)<i class="cols-bar s{{ $j + 1 }}{{ $value < 0 ? ' is-negative' : '' }}" style="bottom: {{ $percent(min(0, $value) - $bottom) }}%; height: {{ $percent(abs($value)) }}%"></i>@endif
                                @if($value === $peak)
                                    @php $peak = null; @endphp
                                    <b class="cols-peak" style="bottom: {{ $percent($value - $bottom) }}%">{{ $short($value) }}</b>
                                @endif
                            </span>
                        @endforeach
                        @if($i % $labelEvery === 0)<span class="cols-x{{ intdiv($i, $labelEvery) % 2 === 1 ? ' is-minor' : '' }}" aria-hidden="true">{{ $point['label'] }}</span>@endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</div>
<x-viz-tip/>
