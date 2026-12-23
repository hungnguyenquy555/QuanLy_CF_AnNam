{{-- Page title block: <x-page-header title="..." subtitle="..." :back="['url' => ..., 'label' => ...]">actions</x-page-header>
    Texts written as title="... {{ $name }}" arrive already escaped, so they are not escaped a second time (it showed "Trà &amp; Sữa"). --}}
@props(['title', 'subtitle' => null, 'back' => null])
<div {{ $attributes->merge(['class' => 'page-header']) }}>
    <div class="page-header-text">
        @if($back)<a class="page-back" href="{{ $back['url'] }}"><i class="bi bi-arrow-left"></i>{{ $back['label'] }}</a>@endif
        <h1 class="page-title">{!! e($title, false) !!}@isset($meta)<span class="page-meta">{{ $meta }}</span>@endisset</h1>
        @if($subtitle)<p class="page-subtitle">{!! e($subtitle, false) !!}</p>@endif
    </div>
    @if($slot->isNotEmpty())<div class="page-actions">{{ $slot }}</div>@endif
</div>
