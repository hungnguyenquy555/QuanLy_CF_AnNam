@extends('layouts.site')
@section('title', 'Giới thiệu · '.$shop['shop_name'])
@php
    $sections = array_filter([
        'Lịch sử hình thành' => $shop['about_history'],
        'Câu chuyện gia đình và thương hiệu' => $shop['about_story'],
        'Phong cách của quán' => $shop['about_style'],
        'Nguồn gốc nguyên liệu' => $shop['about_ingredients'],
        'Không gian quán' => $shop['about_space'],
        'Đội ngũ' => $shop['about_team'],
    ]);
@endphp
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Về {{ $shop['shop_name'] }}</h1>@if($shop['site_tagline'])<p>{{ $shop['site_tagline'] }}</p>@endif</div></div>
<section class="s-section">
    <div class="s-wrap s-article">
        @forelse($sections as $heading => $text)
            <h2>{{ $heading }}</h2>
            <p class="s-prose">{{ $text }}</p>
        @empty
            <p class="s-empty">Quán đang cập nhật phần giới thiệu.</p>
        @endforelse
    </div>
</section>
@foreach(['space' => 'Không gian quán', 'gallery' => 'Thư viện ảnh'] as $group => $heading)
    @if(($photos[$group] ?? collect())->isNotEmpty())
    <section class="s-section {{ $loop->odd ? 'alt' : '' }}">
        <div class="s-wrap">
            <div class="s-section-head"><h2>{{ $heading }}</h2></div>
            <div class="s-gallery">
                @foreach($photos[$group] as $photo)
                    <figure><a href="{{ asset($photo->path) }}" target="_blank" rel="noopener" title="Xem ảnh lớn"><img src="{{ asset($photo->path) }}" alt="{{ $photo->caption ?: $heading }}" loading="lazy" onerror="this.closest('figure').hidden = true"></a>@if($photo->caption)<figcaption>{{ $photo->caption }}</figcaption>@endif</figure>
                @endforeach
            </div>
        </div>
    </section>
    @endif
@endforeach
<section class="s-section">
    <div class="s-wrap">
        <div class="s-section-head"><h2>Cơ sở của quán</h2></div>
        <div class="s-info">
            <div>
                <h3>{{ $shop['shop_name'] }}</h3>
                @if($shop['shop_address'])<p>{{ $shop['shop_address'] }}</p>@endif
                <p>{{ $shop['opening_hours'] ?: $shop['open_time'].' – '.$shop['close_time'].' hằng ngày' }}</p>
                @if($shop['closed_note'])<p>{{ $shop['closed_note'] }}</p>@endif
                @if($shop['shop_phone'])<p><a href="{{ \App\Support\Website::telHref($shop['shop_phone']) }}">{{ $shop['shop_phone'] }}</a></p>@endif
                @if(\App\Support\Website::safeUrl($shop['map_url']))<p><a href="{{ $shop['map_url'] }}" target="_blank" rel="noopener">Chỉ đường</a></p>@endif
                <p><a href="{{ route('site.contact') }}">Gửi tin nhắn cho quán</a></p>
            </div>
        </div>
    </div>
</section>
@endsection
