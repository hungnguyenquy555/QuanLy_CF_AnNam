{{-- News, events and promotions (SRS A09.01, A09.03, A09.04): filter by type, search, pagination, newest first. Past events and ended promotions that are still listed carry a label. --}}
@extends('layouts.site')
@php
    $typeLabels = ['news' => 'Tin tức', 'event' => 'Sự kiện', 'promo' => 'Khuyến mãi'];
    $listUrl = fn (?string $loai, string $search) => route('site.posts', array_filter(['loai' => $loai, 'q' => $search], fn ($value) => (string) $value !== ''));
@endphp
@section('title', ($type ? $typeLabels[$type] : 'Tin tức & sự kiện').' · '.$shop['shop_name'])
@section('description', 'Tin mới, sự kiện sắp diễn ra và chương trình khuyến mãi của '.$shop['shop_name'].'.')
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Tin tức &amp; sự kiện</h1><p>Tin mới của quán, sự kiện sắp diễn ra và các chương trình ưu đãi.</p></div></div>
<section class="s-section">
    <div class="s-wrap">
        <nav class="s-chips" aria-label="Lọc theo loại bài" style="margin-bottom:20px">
            <a class="s-chip {{ $type === null ? 'active' : '' }}" href="{{ $listUrl(null, $query) }}" @if($type === null) aria-current="page" @endif>Tất cả</a>
            @foreach($typeLabels as $key => $label)
                <a class="s-chip {{ $type === $key ? 'active' : '' }}" href="{{ $listUrl($key, $query) }}" @if($type === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <form class="s-toolbar" role="search" method="get" action="{{ route('site.posts') }}">
            @if($type)<input type="hidden" name="loai" value="{{ $type }}">@endif
            <div class="s-field"><label for="post-search">Tìm bài viết</label><input id="post-search" type="search" name="q" value="{{ $query }}" maxlength="100" placeholder="Ví dụ: khai trương, cold brew"></div>
            <button class="s-btn" type="submit">Tìm</button>
            @if($query !== '')<a class="s-btn light" href="{{ $listUrl($type, '') }}">Xóa từ khóa</a>@endif
        </form>
        @if($query !== '')
            <p class="s-post-meta">Có {{ $posts->total() }} bài phù hợp với “{{ $query }}”{{ $type ? ' trong mục '.$typeLabels[$type] : '' }}.</p>
        @endif

        @if($posts->isNotEmpty())
            <h2 class="visually-hidden">Danh sách bài viết</h2>
            <div class="s-grid s-post-grid">
                @foreach($posts as $post)
                    @php
                        $published = \Carbon\Carbon::parse($post->published_at);
                        $starts = $post->event_starts_at ? \Carbon\Carbon::parse($post->event_starts_at) : null;
                        $expires = $post->expires_on ? \Carbon\Carbon::parse($post->expires_on)->endOfDay() : null;
                        $ended = ($post->type === 'event' && $starts && $starts->copy()->endOfDay()->isPast())
                            || ($post->type === 'promo' && $expires && $expires->isPast());
                        $summary = $post->excerpt ?: \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish((string) $post->body), 140);
                    @endphp
                    <article class="s-card">
                        @if($post->image_path)<div class="s-thumb"><img src="{{ asset($post->image_path) }}" alt="" loading="lazy" onerror="this.closest('.s-thumb').hidden = true"></div>@endif
                        <div class="s-card-body">
                            <p><span class="s-tag">{{ $typeLabels[$post->type] ?? 'Tin tức' }}</span>@if($post->category) <span class="s-tag">{{ $post->category }}</span>@endif @if($ended) <span class="s-tag out">{{ $post->type === 'event' ? 'Đã diễn ra' : 'Đã kết thúc' }}</span>@endif</p>
                            <h3><a class="s-card-link" href="{{ route('site.post', $post->slug) }}">{{ $post->title }}</a></h3>
                            @if($summary !== '')<p>{{ $summary }}</p>@endif
                            @if($post->type === 'event' && $starts)<p class="s-post-meta">Diễn ra lúc <time datetime="{{ $starts->toIso8601String() }}">{{ $starts->format('H:i, d/m/Y') }}</time>@if($post->event_location) · {{ $post->event_location }}@endif</p>@endif
                            @if($post->type === 'promo' && $expires)<p class="s-post-meta">Áp dụng đến hết ngày {{ $expires->format('d/m/Y') }}</p>@endif
                            <p class="s-post-meta" style="margin-top:auto;padding-top:6px">Đăng ngày <time datetime="{{ $published->toDateString() }}">{{ $published->format('d/m/Y') }}</time></p>
                        </div>
                    </article>
                @endforeach
            </div>

            @if($posts->hasPages())
                @php
                    $current = $posts->currentPage();
                    $last = $posts->lastPage();
                    $pages = collect(range(max(1, $current - 2), min($last, $current + 2)))->push(1, $last)->unique()->sort()->values();
                @endphp
                <nav class="s-pagination" aria-label="Phân trang tin tức">
                    <ul>
                        @unless($posts->onFirstPage())<li><a href="{{ $posts->previousPageUrl() }}" rel="prev">‹ Trang trước</a></li>@endunless
                        @foreach($pages as $index => $page)
                            @if($index > 0 && $page - $pages[$index - 1] > 1)<li><span aria-hidden="true">…</span></li>@endif
                            <li>@if($page === $current)<span aria-current="page" style="background:var(--s-espresso);color:#fff;border-color:var(--s-espresso)">{{ $page }}</span>@else<a href="{{ $posts->url($page) }}" aria-label="Trang {{ $page }}">{{ $page }}</a>@endif</li>
                        @endforeach
                        @if($posts->hasMorePages())<li><a href="{{ $posts->nextPageUrl() }}" rel="next">Trang sau ›</a></li>@endif
                    </ul>
                </nav>
            @endif
        @else
            <p class="s-empty">
                @if($query !== '')
                    Không tìm thấy bài viết nào với “{{ $query }}”. <a href="{{ $listUrl($type, '') }}">Xem tất cả bài</a>
                @elseif($type)
                    Chưa có bài nào trong mục {{ $typeLabels[$type] }}. <a href="{{ $listUrl(null, '') }}">Xem tất cả tin</a>
                @else
                    Quán chưa đăng tin nào. Bạn quay lại sau nhé!
                @endif
            </p>
        @endif
    </div>
</section>
@endsection
