{{-- The shop's own icon and colours. Include it after the page's stylesheets, so its variables win. --}}
    <link rel="icon" href="{{ \App\Support\Brand::faviconUrl() }}">
@if(\App\Support\Brand::isCustomized())
    <link rel="stylesheet" href="{{ asset('brand.css') }}?v={{ filemtime(public_path('brand.css')) }}">
    <style>{!! \App\Support\Brand::css() !!}</style>
@endif
