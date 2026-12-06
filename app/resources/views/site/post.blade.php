{{-- One news post, event or promotion (SRS A09.02, A09.04). The body is plain text, escaped; .s-prose keeps its line breaks. --}}
@extends('layouts.site')
@php
    $typeLabels = ['news' => 'Tin tức', 'event' => 'Sự kiện', 'promo' => 'Khuyến mãi'];
    $typeLabel = $typeLabels[$post->type] ?? 'Tin tức';
    $published = \Carbon\Carbon::parse($post->published_at);
    $starts = $post->event_starts_at ? \Carbon\Carbon::parse($post->event_starts_at)->locale('vi') : null;
    $expires = $post->expires_on ? \Carbon\Carbon::parse($post->expires_on)->endOfDay() : null;
    $promoEnded = $post->type === 'promo' && $expires && $expires->isPast();
    $body = trim((string) $post->body);
    $summary = $post->excerpt ?: \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($body), 155);
@endphp
@section('title', ($post->meta_title ?: $post->title).' · '.$shop['shop_name'])
@section('description', $post->meta_description ?: ($summary ?: $post->title))
@push('head')
<link rel="canonical" href="{{ route('site.post', $post->slug) }}">
<meta name="robots" content="{{ $post->robots_index ? 'index, follow' : 'noindex, nofollow' }}">
<meta property="og:type" content="article">
<meta property="og:title" content="{{ $post->title }}">
@if($summary)<meta property="og:description" content="{{ $summary }}">@endif
@if($post->image_path)<meta property="og:image" content="{{ asset($post->image_path) }}">@endif
@endpush
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>{{ $post->title }}</h1><p>{{ $typeLabel }}@if($post->category) · {{ $post->category }}@endif · Đăng ngày <time datetime="{{ $published->toDateString() }}">{{ $published->format('d/m/Y') }}</time>@if($post->author_name) · {{ $post->author_name }}@endif</p></div></div>
<section class="s-section">
    <div class="s-wrap">
        <article class="s-article">
            <p class="s-post-meta"><a href="{{ route('site.posts') }}">Tin tức &amp; sự kiện</a> › <a href="{{ route('site.posts', ['loai' => $post->type]) }}">{{ $typeLabel }}</a></p>
            @if($post->image_path)<img src="{{ asset($post->image_path) }}" alt="" onerror="this.hidden = true">@endif
            @if($post->excerpt)<p style="font-size:1.15rem;font-weight:600">{{ $post->excerpt }}</p>@endif

            @if($post->type === 'event' && $starts)
                <div class="s-panel" style="margin:16px 0">
                    <p style="margin:0"><strong>Thời gian:</strong> <time datetime="{{ $starts->toIso8601String() }}">{{ $starts->isoFormat('HH:mm, dddd DD/MM/YYYY') }}</time></p>
                    @if($post->event_location)<p style="margin:6px 0 0"><strong>Địa điểm:</strong> {{ $post->event_location }}</p>@endif
                    @if($starts->copy()->endOfDay()->isPast())
                        <p style="margin:10px 0 0"><span class="s-pill">Sự kiện đã diễn ra</span></p>
                    @elseif($shop['booking_enabled'] === '1')
                        <p style="margin:12px 0 0"><a class="s-btn small" href="{{ route('site.booking') }}">Đặt bàn để tham gia</a></p>
                    @endif
                </div>
            @endif

            @if($post->type === 'promo')
                <div class="s-panel" style="margin:16px 0">
                    <p style="margin:0"><span class="s-pill {{ $promoEnded ? 'bad' : 'ok' }}">{{ $promoEnded ? 'Đã kết thúc' : 'Đang áp dụng' }}</span>@if($expires) Chương trình áp dụng đến hết ngày {{ $expires->format('d/m/Y') }}.@endif</p>
                    @unless($promoEnded)
                        <p style="margin:12px 0 0;display:flex;gap:10px;flex-wrap:wrap"><a class="s-btn small" href="{{ route('site.menu') }}">Xem thực đơn</a>@if($shop['online_order_enabled'] === '1') <a class="s-btn small light" href="{{ route('site.cart') }}">Đặt món mang đi</a>@endif</p>
                    @endunless
                </div>
            @endif

            @if($body !== '')<div class="s-prose">{{ $body }}</div>@endif

            <p style="display:flex;gap:12px;flex-wrap:wrap;margin-top:32px">
                <a class="s-btn light" href="{{ route('site.posts') }}">← Tin tức &amp; sự kiện khác</a>
                <button class="s-btn ghost" type="button" data-share hidden>Chia sẻ bài viết</button>
            </p>
            <p class="s-post-meta" role="status" data-share-status></p>
        </article>
    </div>
</section>
@push('scripts')
<script>
(function () {
    var button = document.querySelector('[data-share]');
    var status = document.querySelector('[data-share-status]');
    if (!button) return;
    var url = location.href.split('#')[0];
    var canCopy = !!(navigator.clipboard && window.isSecureContext);
    if (!navigator.share && !canCopy) return;
    button.hidden = false;
    button.addEventListener('click', function () {
        if (navigator.share) {
            navigator.share({ title: document.title, url: url }).catch(function () {});
            return;
        }
        navigator.clipboard.writeText(url).then(function () {
            status.textContent = 'Đã sao chép liên kết bài viết.';
        }, function () {
            status.textContent = 'Không sao chép được. Bạn hãy sao chép địa chỉ trên thanh trình duyệt.';
        });
    });
})();
</script>
@endpush
@endsection
