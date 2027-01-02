@extends('layouts.site')
@section('title', $shop['shop_name'].($shop['site_tagline'] ? ' · '.$shop['site_tagline'] : ''))
@php
    $hero = $banners->first();
    $onlineOrders = $shop['online_order_enabled'] === '1';
    $bookings = $shop['booking_enabled'] === '1';
    $closedToday = \App\Support\Website::isClosedOn(\Carbon\CarbonImmutable::now());
@endphp
@section('content')
@php
    // The part after the first comma is set on its own line in a lighter italic.
    [$titleStart, $titleEnd] = array_pad(explode(', ', $shop['banner_title'] ?: $shop['shop_name'], 2), 2, null);
@endphp
{{-- The cover is the shop's own banner photo; until one is uploaded, a drawing that belongs to the app stands in. --}}
<section class="s-cover" style="--s-cover-image: url('{{ asset($hero->path ?? 'site-cover.jpg') }}')">
    <div class="s-cover-inner">
        <span class="s-open-badge {{ $isOpen ? 'open' : '' }}"><span class="dot"></span>{{ $isOpen ? 'Đang mở cửa' : ($closedToday ? 'Hôm nay quán nghỉ' : 'Đang đóng cửa') }} · {{ $shop['open_time'] }} – {{ $shop['close_time'] }}</span>
        <p class="s-kicker">Cà phê Việt · Pha phin truyền thống</p>
        <h1>{{ $titleStart }}@if($titleEnd), <em>{{ $titleEnd }}</em>@endif</h1>
        @if($shop['banner_text'] || $shop['site_tagline'])<p class="s-cover-text">{{ $shop['banner_text'] ?: $shop['site_tagline'] }}</p>@endif
        <div class="s-actions">
            <a class="s-btn" href="{{ route('site.menu') }}">Xem thực đơn</a>
            @if($onlineOrders)
                <a class="s-btn ghost" href="{{ route('site.cart') }}">{{ ! $firstPickup ? 'Đặt món mang đi (đang ngoài giờ nhận đơn)' : ($isOpen ? 'Đặt món mang đi' : 'Đặt trước món mang đi') }}</a>
            @endif
            @if($shop['shop_phone'])<a class="s-btn ghost" href="{{ \App\Support\Website::telHref($shop['shop_phone']) }}">Gọi {{ $shop['shop_phone'] }}</a>@endif
        </div>
        @if($onlineOrders && ! $firstPickup)
            <p><small>{{ $closedToday ? 'Hôm nay quán nghỉ.' : 'Hôm nay quán đã ngừng nhận đơn mang đi trực tuyến.' }} Bạn vẫn có thể xem thực đơn{{ $bookings ? ' và đặt bàn trước' : '' }}.</small></p>
        @elseif($onlineOrders && ! $isOpen)
            <p><small>Quán chưa mở cửa. Bạn có thể đặt trước để lấy món từ {{ $firstPickup->format('H:i') }} hôm nay.</small></p>
        @endif
    </div>
</section>
<section class="s-promise" aria-label="Điều quán giữ gìn"><div class="s-wrap"><ul>
    <li><svg viewBox="0 0 24 24" aria-hidden="true"><ellipse cx="12" cy="12" rx="6" ry="9" transform="rotate(35 12 12)"/><path d="M8 18c1-5 7-6 8-12"/></svg>Hạt cà phê Việt</li>
    <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 9h12v6a4 4 0 0 1-4 4H9a4 4 0 0 1-4-4zM17 10h2a2 2 0 0 1 0 5h-2M9 3v3M13 3v3"/></svg>Pha phin truyền thống</li>
    <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20s-7-4.4-7-9.6A3.9 3.9 0 0 1 12 8a3.9 3.9 0 0 1 7 2.4C19 15.6 12 20 12 20z"/></svg>Tận tâm trong từng ly</li>
</ul></div></section>

@if($banners->count() > 1)
<div class="s-wrap"><div class="s-banner-strip" style="margin-top:28px">
    @foreach($banners->skip(1) as $banner)
        <figure><img src="{{ asset($banner->path) }}" alt="{{ $banner->caption ?: 'Ảnh quán' }}" loading="lazy" onerror="this.closest('figure').hidden = true">@if($banner->caption)<figcaption>{{ $banner->caption }}</figcaption>@endif</figure>
    @endforeach
</div></div>
@endif

@if($shop['about_story'] || $shop['about_history'])
@php
    $story = $shop['about_story'] ?: $shop['about_history'];
    // Beside the story: a photo of the shop or, until there is one, the first words the shop put in quotation marks.
    $storyPhoto = $space->first();
    $storyQuote = ! $storyPhoto && preg_match('/“([^”]{2,24})”/u', $story, $quoted) ? $quoted[1] : null;
@endphp
<section class="s-section">
    <div class="s-wrap s-story {{ $storyPhoto || $storyQuote ? '' : 'alone' }}">
        <div>
            <span class="s-eyebrow">Câu chuyện của quán</span>
            <h2>{{ $shop['site_tagline'] ?: $shop['shop_name'] }}</h2>
            <p>{{ \Illuminate\Support\Str::limit(\Illuminate\Support\Str::before($story, "\n\n"), 420) }}</p>
            <a class="s-btn" href="{{ route('site.about') }}">Đọc câu chuyện</a>
        </div>
        @if($storyPhoto)
            <img src="{{ asset($storyPhoto->path) }}" alt="{{ $storyPhoto->caption ?: 'Không gian quán' }}" loading="lazy" onerror="this.hidden = true">
        @elseif($storyQuote)
            <div class="s-story-quote"><strong>“{{ $storyQuote }}”</strong><p>Điều {{ $shop['shop_name'] }} gửi gắm cho bất kỳ ai ghé qua.</p></div>
        @endif
    </div>
</section>
@endif

@foreach([['Chuyện mới ở quán', 'Tin tức & Sự kiện', $news], ['Ghé đúng lúc, uống vui hơn', 'Khuyến mãi & Ưu đãi', $promos]] as [$eyebrow, $heading, $posts])
@if($posts->isNotEmpty())
<section class="s-section {{ $loop->odd ? 'alt' : '' }}">
    <div class="s-wrap">
        <div class="s-head-row"><div><span class="s-eyebrow">{{ $eyebrow }}</span><h2>{{ $heading }}</h2></div><a href="{{ route('site.posts', $loop->odd ? [] : ['loai' => 'promo']) }}">Xem tất cả</a></div>
        <div class="s-posts {{ [1 => 'one', 2 => 'two'][$posts->count()] ?? '' }}">
            @foreach($posts as $post)
            <article class="s-post-card">
                @if($post->image_path)<a class="s-post-cover" href="{{ route('site.post', $post->slug) }}" tabindex="-1" aria-hidden="true"><img src="{{ asset($post->image_path) }}" alt="" loading="lazy"></a>@endif
                <div class="s-post-body">
                    <span class="s-tag">{{ $post->category ?: (['news' => 'Tin tức', 'event' => 'Sự kiện', 'promo' => 'Khuyến mãi'][$post->type] ?? 'Tin tức') }}</span>
                    <h3><a href="{{ route('site.post', $post->slug) }}">{{ $post->title }}</a></h3>
                    @if($post->excerpt)<p>{{ $post->excerpt }}</p>@endif
                    @if($post->event_starts_at)<p class="s-post-meta">{{ \Carbon\Carbon::parse($post->event_starts_at)->format('H:i d/m/Y') }}@if($post->event_location) · {{ $post->event_location }}@endif</p>@endif
                    @if($post->expires_on)<p class="s-post-meta">Áp dụng đến {{ \Carbon\Carbon::parse($post->expires_on)->format('d/m/Y') }}</p>@endif
                    <a class="s-post-more" href="{{ route('site.post', $post->slug) }}">Xem chi tiết <span aria-hidden="true">→</span><span class="visually-hidden">: {{ $post->title }}</span></a>
                </div>
            </article>
            @endforeach
        </div>
    </div>
</section>
@endif
@endforeach

@foreach([['Món nổi bật', 'Quán gợi ý cho bạn', $featured], ['Món mới', 'Vừa có mặt trong thực đơn', $newProducts]] as [$heading, $sub, $list])
    @if($list->isNotEmpty())
    <section class="s-section {{ $loop->odd ? 'alt' : '' }}">
        <div class="s-wrap">
            <div class="s-section-head"><h2>{{ $heading }}</h2><p>{{ $sub }}</p></div>
            <div class="s-grid s-dishes">@foreach($list as $product)@include('site.partials.product-card')@endforeach</div>
        </div>
    </section>
    @endif
@endforeach

@if($space->isNotEmpty())
<section class="s-section">
    <div class="s-wrap">
        <div class="s-section-head"><span class="s-eyebrow">Không gian</span><h2>Ghé quán ngồi chơi</h2></div>
        <div class="s-gallery">@foreach($space as $photo)<figure><img src="{{ asset($photo->path) }}" alt="{{ $photo->caption ?: 'Không gian quán' }}" loading="lazy" onerror="this.closest('figure').hidden = true">@if($photo->caption)<figcaption>{{ $photo->caption }}</figcaption>@endif</figure>@endforeach</div>
    </div>
</section>
@endif

@if($reviews->isNotEmpty())
<section class="s-section alt">
    <div class="s-wrap">
        <div class="s-section-head"><span class="s-eyebrow">Khách nói gì</span><h2>Đánh giá</h2></div>
        <div class="s-grid">
            @foreach($reviews as $review)
            <figure class="s-review">
                <span class="s-stars" aria-label="{{ $review->rating }} trên 5 sao">{{ str_repeat('★', $review->rating) }}{{ str_repeat('☆', 5 - $review->rating) }}</span>
                @if($review->comment)<blockquote>{{ $review->comment }}</blockquote>@endif
                <footer>{{ $review->author_name }}@if($review->verified) · Đã dùng món tại quán @endif</footer>
            </figure>
            @endforeach
        </div>
        <p style="text-align:center;margin-top:20px"><a href="{{ route('site.reviews') }}">Xem tất cả đánh giá</a></p>
    </div>
</section>
@endif

<section class="s-closing">
    <div class="s-wrap">
        <div><p class="s-kicker">Góc nhỏ {{ $shop['shop_name'] }}</p><h2>Ghé lại một chút, <em>chậm lại một nhịp.</em></h2><p>Một góc nhỏ cho ly cà phê quen, câu chuyện dài và những buổi gặp không cần vội.</p></div>
        <div class="s-actions">@if($bookings)<a class="s-btn" href="{{ route('site.booking') }}">Đặt bàn</a>@endif<a class="s-btn ghost" href="{{ route('site.menu') }}">Xem thực đơn</a></div>
    </div>
</section>
@endsection
