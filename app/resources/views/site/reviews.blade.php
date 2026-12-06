{{-- Approved reviews with the average rating, and the review form (SRS A09.05–A09.07). New reviews wait for the shop's approval. --}}
@extends('layouts.site')
@php
    $customer = auth('customer')->user();
    $old = fn (string $key, $default = '') => is_scalar($value = old($key, $default)) ? (string) $value : '';
    $stars = fn (int $count) => str_repeat('★', max(0, min(5, $count))).str_repeat('☆', 5 - max(0, min(5, $count)));
    $total = (int) ($stats->total ?? 0);
    $average = $total > 0 ? round((float) $stats->average, 1) : null;
    $kindValue = $old('kind', $selectedProduct > 0 ? 'product' : 'service');
    $productValue = $old('product_id', $selectedProduct > 0 ? $selectedProduct : '');
    $ratingValue = $old('rating');
    // Dishes from the guest's own order (when they came from an order or receipt link) are listed first.
    $orderedProducts = $products->whereIn('id', $orderedProductIds)->values();
    $productGroups = $products->whereNotIn('id', $orderedProductIds)->groupBy(fn ($product) => $product->category ?: 'Món khác');
    $ratingLabels = [5 => 'Tuyệt vời', 4 => 'Hài lòng', 3 => 'Bình thường', 2 => 'Chưa hài lòng', 1 => 'Thất vọng'];
    // Keep the dish and the order link when the guest browses older reviews.
    $reviews->appends(array_filter(['mon' => $selectedProduct > 0 ? $selectedProduct : null, 'ref' => $reference !== '' ? $reference : null]));
@endphp
@section('title', 'Đánh giá của khách · '.$shop['shop_name'])
@section('description', 'Cảm nhận của khách về đồ uống và dịch vụ tại '.$shop['shop_name'].'.')
@if($reference !== '')
    @push('head')
    <meta name="referrer" content="same-origin">
    @endpush
@endif
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Đánh giá của khách</h1><p>Cảm nhận thật của khách đã ghé quán. Mỗi đánh giá được quán xem qua trước khi hiển thị.</p></div></div>
<section class="s-section">
    <div class="s-wrap s-two">
        <div>
            <div class="s-panel" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin-bottom:24px">
                @if($average !== null)
                    <p class="s-status"><strong>{{ number_format($average, 1, ',', '.') }}</strong>/5</p>
                    <div>
                        <div class="s-stars" role="img" aria-label="Trung bình {{ number_format($average, 1, ',', '.') }} trên 5 sao">{{ $stars((int) round($average)) }}</div>
                        <p class="s-post-meta" style="margin:0">Từ {{ number_format($total, 0, ',', '.') }} đánh giá đã được quán duyệt</p>
                    </div>
                @else
                    <p style="margin:0">Chưa có đánh giá nào được hiển thị. Hãy là người đầu tiên chia sẻ cảm nhận!</p>
                @endif
                <a class="s-btn small light" href="#viet-danh-gia" style="margin-left:auto">Viết đánh giá</a>
            </div>

            <h2>Khách nói gì về quán</h2>
            @forelse($reviews as $review)
                @php
                    $rating = max(1, min(5, (int) $review->rating));
                    $date = \Carbon\Carbon::parse($review->created_at);
                @endphp
                <article class="s-review" style="margin-bottom:14px">
                    <div class="s-stars" role="img" aria-label="{{ $rating }} trên 5 sao">{{ $stars($rating) }}</div>
                    <p class="s-post-meta" style="margin:4px 0 0">
                        @if($review->kind === 'product')
                            Đánh giá món: @if($review->product_name)<a href="{{ route('site.product', $review->product_id) }}">{{ $review->product_name }}</a>@else món không còn bán @endif
                        @else
                            Đánh giá dịch vụ của quán
                        @endif
                    </p>
                    @if($review->comment)<blockquote class="s-prose">{{ trim($review->comment) }}</blockquote>@endif
                    <footer>{{ $review->author_name }} · <time datetime="{{ $date->toDateString() }}">{{ $date->format('d/m/Y') }}</time>@if($review->verified) · <span class="s-pill ok">Khách đã mua tại quán</span>@endif</footer>
                </article>
            @empty
                <p class="s-empty">Chưa có đánh giá nào. Bạn đã ghé quán? Hãy để lại vài dòng cảm nhận nhé.</p>
            @endforelse

            @if($reviews->hasPages())
                @php
                    $current = $reviews->currentPage();
                    $last = $reviews->lastPage();
                    $pages = collect(range(max(1, $current - 2), min($last, $current + 2)))->push(1, $last)->unique()->sort()->values();
                @endphp
                <nav class="s-pagination" aria-label="Phân trang đánh giá">
                    <ul>
                        @unless($reviews->onFirstPage())<li><a href="{{ $reviews->previousPageUrl() }}" rel="prev">‹ Trang trước</a></li>@endunless
                        @foreach($pages as $index => $page)
                            @if($index > 0 && $page - $pages[$index - 1] > 1)<li><span aria-hidden="true">…</span></li>@endif
                            <li>@if($page === $current)<span aria-current="page" style="background:var(--s-espresso);color:#fff;border-color:var(--s-espresso)">{{ $page }}</span>@else<a href="{{ $reviews->url($page) }}" aria-label="Trang {{ $page }}">{{ $page }}</a>@endif</li>
                        @endforeach
                        @if($reviews->hasMorePages())<li><a href="{{ $reviews->nextPageUrl() }}" rel="next">Trang sau ›</a></li>@endif
                    </ul>
                </nav>
            @endif
        </div>

        <aside class="s-panel" id="viet-danh-gia" aria-labelledby="review-form-title">
            <h2 id="review-form-title" style="margin-top:0">Viết đánh giá</h2>
            @if($reference !== '' && $referenceValid)
                <p class="s-post-meta">Bạn đang đánh giá từ đơn hàng của mình, nên đánh giá sẽ có nhãn “Khách đã mua tại quán”. Khi đánh giá một món, hãy chọn món có trong đơn.</p>
            @elseif($reference !== '')
                <p class="s-post-meta">Chưa xác nhận được đơn hàng từ liên kết này: đơn chưa hoàn tất, đã hủy hoặc liên kết không đúng. Bạn vẫn gửi đánh giá được, chỉ là không có nhãn “Khách đã mua tại quán”.</p>
            @endif
            <form class="s-form" method="post" action="{{ route('site.reviews.store') }}" data-review-form>
                @csrf
                <fieldset class="s-choice-group">
                    <legend>Bạn muốn đánh giá</legend>
                    <label class="s-check"><input type="radio" name="kind" value="service" @checked($kindValue !== 'product')> <span>Dịch vụ và không gian quán</span></label>
                    <label class="s-check"><input type="radio" name="kind" value="product" @checked($kindValue === 'product')> <span>Một món cụ thể</span></label>
                </fieldset>
                <div class="s-field" data-product-field>
                    <label for="review-product">Món bạn đã dùng</label>
                    <select id="review-product" name="product_id" @error('product_id') aria-invalid="true" @enderror>
                        <option value="">Chọn món</option>
                        @if($orderedProducts->isNotEmpty())
                            <optgroup label="Món trong đơn của bạn">
                                @foreach($orderedProducts as $product)<option value="{{ $product->id }}" @selected($productValue === (string) $product->id)>{{ $product->name }}</option>@endforeach
                            </optgroup>
                        @endif
                        @foreach($productGroups as $category => $items)
                            <optgroup label="{{ $category }}">
                                @foreach($items as $product)<option value="{{ $product->id }}" @selected($productValue === (string) $product->id)>{{ $product->name }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <small>Chỉ cần chọn khi bạn đánh giá một món.</small>
                </div>
                <fieldset class="s-choice-group">
                    <legend>Số sao</legend>
                    @foreach($ratingLabels as $value => $label)
                        <label class="s-check"><input type="radio" name="rating" value="{{ $value }}" required @checked($ratingValue === (string) $value)> <span><span class="s-stars" aria-hidden="true">{{ $stars($value) }}</span> {{ $value }} sao · {{ $label }}</span></label>
                    @endforeach
                </fieldset>
                <div class="s-field">
                    <label for="review-comment">Cảm nhận của bạn <small>(không bắt buộc)</small></label>
                    <textarea id="review-comment" name="comment" rows="4" maxlength="1000" @error('comment') aria-invalid="true" @enderror>{{ $old('comment') }}</textarea>
                    <small>Tối đa 1.000 ký tự. Vui lòng không ghi số điện thoại, địa chỉ hay thông tin cá nhân của ai.</small>
                </div>
                <div class="s-field">
                    <label for="review-name">Tên hiển thị</label>
                    <input id="review-name" name="author_name" required maxlength="80" autocomplete="name" value="{{ $old('author_name', $customer?->name) }}" @error('author_name') aria-invalid="true" @enderror>
                    <small>Tên này hiện cùng đánh giá. Bạn có thể dùng biệt danh.</small>
                </div>
                <input type="hidden" name="ref" value="{{ $old('ref', $reference) }}">
                <div class="s-hp" aria-hidden="true"><label for="review-website">Để trống ô này</label><input id="review-website" type="text" name="website" value="" tabindex="-1" autocomplete="off"></div>
                <p class="s-post-meta" style="margin:0">Quán xem qua mọi đánh giá trước khi hiển thị và có thể ẩn nội dung xúc phạm hoặc quảng cáo. Trên website chỉ hiện tên hiển thị, số sao và cảm nhận của bạn. Xem <a href="{{ route('site.policy', 'bao-mat') }}">chính sách bảo mật</a>.</p>
                <button class="s-btn" type="submit">Gửi đánh giá</button>
            </form>
        </aside>
    </div>
</section>
@push('scripts')
<script>
(function () {
    // The dish list stays in the page for browsers without JavaScript; here it only shows when a dish is being reviewed.
    var form = document.querySelector('[data-review-form]');
    if (!form) return;
    var field = form.querySelector('[data-product-field]');
    var select = field.querySelector('select');
    function sync() {
        var checked = form.querySelector('input[name="kind"]:checked');
        var isProduct = !!checked && checked.value === 'product';
        field.hidden = !isProduct;
        select.required = isProduct;
    }
    Array.prototype.forEach.call(form.querySelectorAll('input[name="kind"]'), function (input) {
        input.addEventListener('change', sync);
    });
    sync();
    // Guests arriving from a dish, an order or a receipt came to write: on a phone the form sits below the list.
    var params = new URLSearchParams(location.search);
    var panel = document.getElementById('viet-danh-gia');
    if ((params.has('ref') || params.has('mon')) && !location.hash && panel && panel.getBoundingClientRect().top > window.innerHeight) {
        panel.scrollIntoView();
    }
})();
</script>
@endpush
@endsection
