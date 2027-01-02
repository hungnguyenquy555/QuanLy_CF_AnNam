{{-- The shop's name as a wordmark: its light logo, the name, and a last word such as "Café" set small below. --}}
@php
    [$markName, $markTail] = \App\Support\Brand::nameParts();
    $markLight = $shop['brand_logo_light'] !== '';
@endphp
<span class="s-mark{{ mb_strlen($markName) > 12 ? ' long' : '' }}"><span class="s-mark-row"><img class="{{ $markLight ? 'light' : '' }}" src="{{ \App\Support\Brand::lightLogoUrl() }}" alt="" width="44" height="44"><span class="s-mark-name">{{ $markName }}</span></span>@if($markTail) <span class="s-mark-tail">{{ $markTail }}</span>@endif</span>
