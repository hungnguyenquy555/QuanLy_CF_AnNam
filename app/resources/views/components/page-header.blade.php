{{-- Page title block: <x-page-header title="..." subtitle="..." :back="['url' => ..., 'label' => ...]">actions</x-page-header> --}}
@props(['title', 'subtitle' => null, 'back' => null])
<div {{ $attributes->merge(['class' => 'page-header']) }}>
    <div class="page-header-text">
        @if($back)<a class="page-back" href="{{ $back['url'] }}"><i class="bi bi-arrow-left"></i>{{ $back['label'] }}</a>@endif
        <h1 class="page-title">{{ $title }}@isset($meta)<span class="page-meta">{{ $meta }}</span>@endisset</h1>
        @if($subtitle)<p class="page-subtitle">{{ $subtitle }}</p>@endif
    </div>
    @if($slot->isNotEmpty())<div class="page-actions">{{ $slot }}</div>@endif
</div>
