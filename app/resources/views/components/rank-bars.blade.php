{{-- Largest first, one bar per line: <x-rank-bars :rows="[['label' => 'Bạc xỉu', 'value' => 12, 'note' => '300.000 ₫', 'url' => null]]" :money="false" unit="ly"/> --}}
@use('App\Domains\Shared\MoneyService')
@props(['rows' => [], 'money' => true, 'unit' => '', 'numbered' => false])
@php $longest = max(1, ...array_map(fn (array $row): int => (int) $row['value'], array_values($rows) ?: [['value' => 1]])); @endphp
<ol class="rank{{ $numbered ? ' is-numbered' : '' }}">
    @foreach($rows as $row)
        <li>
            <div class="rank-line">
                <span class="rank-name">@if(! empty($row['url']))<a href="{{ $row['url'] }}">{{ $row['label'] }}</a>@else{{ $row['label'] }}@endif</span>
                <strong class="rank-value">{{ $money ? MoneyService::formatVnd((int) $row['value']) : trim(number_format((int) $row['value'], 0, ',', '.').' '.$unit) }}</strong>
            </div>
            <div class="rank-track"><i style="width: {{ number_format(max(0, (int) $row['value']) * 100 / $longest, 2, '.', '') }}%"></i></div>
            @if(($row['note'] ?? '') !== '')<div class="rank-note">{{ $row['note'] }}</div>@endif
        </li>
    @endforeach
</ol>
