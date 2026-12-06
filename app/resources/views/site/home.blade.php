@extends('layouts.site')
@section('title', $shop['shop_name'].($shop['site_tagline'] ? ' · '.$shop['site_tagline'] : ''))
@php
    $hero = $banners->first();
    $onlineOrders = $shop['online_order_enabled'] === '1';
    $bookings = $shop['booking_enabled'] === '1';
    $closedToday = \App\Support\Website::isClosedOn(\Carbon\CarbonImmutable::now());
@endphp
@section('content')
<section class="s-hero" @if($hero) style="--s-hero-image: url('{{ asset($hero->path) }}')" @endif>
    <div class="s-hero-inner">
        <span class="s-open-badge {{ $isOpen ? 'open' : '' }}"><span class="dot"></span>{{ $isOpen ? 'Đang mở cửa' : ($closedToday ? 'Hôm nay quán nghỉ' : 'Đang đóng cửa') }} · {{ $shop['open_time'] }} – {{ $shop['close_time'] }}</span>
        <h1>{{ $shop['banner_title'] ?: $shop['shop_name'] }}</h1>
        @if($shop['banner_text'] || $shop['site_tagline'])<p>{{ $shop['banner_text'] ?: $shop['site_tagline'] }}</p>@endif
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

@if($banners->count() > 1)
<div class="s-wrap"><div class="s-banner-strip">
    @foreach($banners->skip(1) as $banner)
        <figure><img src="{{ asset($banner->path) }}" alt="{{ $banner->caption ?: 'Ảnh quán' }}" loading="lazy" onerror="this.closest('figure').hidden = true">@if($banner->caption)<figcaption>{{ $banner->caption }}</figcaption>@endif</figure>
    @endforeach
</div></div>
@endif

@if($shop['about_story'] || $shop['about_history'])
<section class="s-section">
    <div class="s-wrap s-split">
        <div>
            <span class="s-eyebrow">Câu chuyện của quán</span>
            <h2>{{ $shop['shop_name'] }}</h2>
            <p class="s-prose">{{ \Illuminate\Support\Str::limit($shop['about_story'] ?: $shop['about_history'], 420) }}</p>
            <a class="s-btn light" href="{{ route('site.about') }}">Tìm hiểu thêm</a>
        </div>
        @if($space->isNotEmpty())<img src="{{ asset($space->first()->path) }}" alt="{{ $space->first()->caption ?: 'Không gian quán' }}" style="border-radius: 14px" loading="lazy" onerror="this.hidden = true">@endif
    </div>
</section>
@endif

@if($categories->isNotEmpty())
<section class="s-section alt">
    <div class="s-wrap">
        <div class="s-section-head"><span class="s-eyebrow">Thực đơn</span><h2>Danh mục đồ uống</h2></div>
        <div class="s-chips">
            @foreach($categories as $category)<a class="s-chip" href="{{ route('site.menu', ['danh-muc' => $category->name]) }}">{{ $category->icon }} {{ $category->name }}</a>@endforeach
        </div>
    </div>
</section>
@endif

@foreach([['Món nổi bật', 'Quán gợi ý cho bạn', $featured], ['Bán chạy', 'Được gọi nhiều nhất '.$shop['best_seller_days'].' ngày qua', $bestSellers], ['Món mới', 'Vừa có mặt trong thực đơn', $newProducts]] as [$heading, $sub, $list])
    @if($list->isNotEmpty())
    <section class="s-section {{ $loop->odd ? '' : 'alt' }}">
        <div class="s-wrap">
            <div class="s-section-head"><h2>{{ $heading }}</h2><p>{{ $sub }}</p></div>
            <div class="s-grid">@foreach($list as $product)@include('site.partials.product-card')@endforeach</div>
        </div>
    </section>
    @endif
@endforeach

@if($promos->isNotEmpty() || $events->isNotEmpty())
<section class="s-section alt">
    <div class="s-wrap">
        <div class="s-section-head"><span class="s-eyebrow">Ưu đãi & sự kiện</span><h2>Đang diễn ra</h2></div>
        <div class="s-grid">
            @foreach($promos->merge($events) as $post)
            <article class="s-card">
                @if($post->image_path)<div class="s-thumb"><img src="{{ asset($post->image_path) }}" alt="" loading="lazy" onerror="this.closest('.s-thumb').hidden = true"></div>@endif
                <div class="s-card-body">
                    <span class="s-tag">{{ $post->type === 'promo' ? 'Khuyến mãi' : 'Sự kiện' }}</span>
                    <h3><a class="s-card-link" href="{{ route('site.post', $post->slug) }}">{{ $post->title }}</a></h3>
                    @if($post->excerpt)<p>{{ $post->excerpt }}</p>@endif
                    @if($post->event_starts_at)<p class="s-post-meta">{{ \Carbon\Carbon::parse($post->event_starts_at)->format('H:i d/m/Y') }}@if($post->event_location) · {{ $post->event_location }}@endif</p>@endif
                    @if($post->expires_on)<p class="s-post-meta">Áp dụng đến {{ \Carbon\Carbon::parse($post->expires_on)->format('d/m/Y') }}</p>@endif
                </div>
            </article>
            @endforeach
        </div>
    </div>
</section>
@endif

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

<section class="s-section">
    <div class="s-wrap s-info">
        <div><h3>Giờ mở cửa</h3><p>{{ $shop['opening_hours'] ?: $shop['open_time'].' – '.$shop['close_time'].' hằng ngày' }}</p>@if($shop['closed_note'])<p>{{ $shop['closed_note'] }}</p>@endif</div>
        @if($shop['shop_address'])<div><h3>Địa chỉ</h3><p>{{ $shop['shop_address'] }}</p>@if(\App\Support\Website::safeUrl($shop['map_url']))<a href="{{ $shop['map_url'] }}" target="_blank" rel="noopener">Mở bản đồ chỉ đường</a>@endif</div>@endif
        <div><h3>Liên hệ nhanh</h3>@if($shop['shop_phone'])<p><a href="{{ \App\Support\Website::telHref($shop['shop_phone']) }}">Gọi {{ $shop['shop_phone'] }}</a></p>@endif @if(\App\Support\Website::safeUrl($shop['social_zalo']))<p><a href="{{ $shop['social_zalo'] }}" target="_blank" rel="noopener">Nhắn Zalo cho quán</a></p>@endif<p><a href="{{ route('site.contact') }}">Gửi tin nhắn cho quán</a></p></div>
        @if($bookings)<div><h3>Đặt bàn</h3><p>Giữ chỗ trước cho nhóm của bạn.</p><a href="{{ route('site.booking') }}">Đặt bàn ngay</a></div>@endif
    </div>
</section>
@endsection
