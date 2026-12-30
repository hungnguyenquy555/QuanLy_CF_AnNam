{{-- Quick choice of the period: <x-period-tabs :periods="$periods" :current="$period" :url="fn ($key) => route(...)"/> --}}
@props(['periods' => [], 'current' => '', 'url'])
<nav class="period-tabs" aria-label="Chọn kỳ xem">
    @foreach($periods as $key => $name)
        @continue($key === 'custom')
        <a href="{{ $url($key) }}" @class(['is-active' => $current === $key]) @if($current === $key) aria-current="page" @endif>{{ $name }}</a>
    @endforeach
</nav>
<script>
    (() => {
        const tabs = document.currentScript.previousElementSibling;
        const active = tabs.querySelector('.is-active');
        if (active) { tabs.scrollLeft = active.offsetLeft - (tabs.clientWidth - active.offsetWidth) / 2; }
    })();
</script>
