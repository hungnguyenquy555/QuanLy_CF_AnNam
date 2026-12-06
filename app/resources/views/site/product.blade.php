@extends('layouts.site')
@section('title', $product->name.' · '.$shop['shop_name'])
@section('description', \Illuminate\Support\Str::limit($product->description ?: $product->name, 150))
@php
    $money = fn ($amount) => number_format((int) $amount, 0, ',', '.').' ₫';
    $saleSizes = $sizes->where('available', true)->values();
@endphp
@section('content')
<section class="s-section">
    <div class="s-wrap">
        <p><a href="{{ route('site.menu') }}">← Thực đơn</a>@if($product->category) · <a href="{{ route('site.menu', ['danh-muc' => $product->category]) }}">{{ $product->category }}</a>@endif</p>
        <div class="s-product">
            <div class="s-thumb">@if($product->image)<img src="{{ $product->image }}" alt="{{ $product->name }}" onerror="this.hidden = true; this.nextElementSibling.hidden = false"><span aria-hidden="true" hidden>{{ $product->category_icon ?: '☕' }}</span>@else<span aria-hidden="true">{{ $product->category_icon ?: '☕' }}</span>@endif</div>
            <div>
                <div>@if(! $product->orderable)<span class="s-tag out">Tạm hết</span>@endif @if($product->is_new)<span class="s-tag new">Mới</span>@endif @if($product->is_featured)<span class="s-tag">Nổi bật</span>@endif</div>
                <h1>{{ $product->name }}</h1>
                @if($product->description)<p class="s-prose">{{ $product->description }}</p>@endif
                <ul class="s-meta-list">
                    @if($product->ingredients)<li><strong>Thành phần:</strong> {{ $product->ingredients }}</li>@endif
                    @if($product->allergens)<li><strong>Có thể gây dị ứng:</strong> {{ $product->allergens }}</li>@endif
                </ul>
                @if($product->allergens)<p class="s-post-meta">Nếu bạn bị dị ứng, hãy ghi rõ trong ghi chú hoặc hỏi nhân viên trước khi dùng.</p>@endif
                @if($sizes->isNotEmpty())
                    <p><strong>Giá theo size:</strong> @foreach($sizes as $size){{ $size->name }} {{ $money($size->price) }}@if(! $size->available) (tạm hết)@endif @if(! $loop->last)· @endif @endforeach</p>
                @else
                    <p class="s-price" style="font-size:1.3rem;font-weight:800">{{ $money($product->price) }}</p>
                @endif

                @if($product->orderable)
                <form class="s-form" id="add-form" data-product="{{ json_encode(['id' => (int) $product->id, 'name' => $product->name, 'price' => (int) $product->price, 'image' => $product->image]) }}" data-cart-url="{{ route('site.cart') }}">
                    <p class="s-notice" data-editing hidden>Bạn đang chọn lại món này cho giỏ hàng. <a href="{{ route('site.cart') }}">Quay lại giỏ hàng</a></p>
                    @if($saleSizes->isNotEmpty())
                    <fieldset class="s-choice-group"><legend>Chọn size</legend>
                        @foreach($saleSizes as $size)
                            <label class="s-choice"><span><input type="radio" name="size" value="{{ $size->id }}" data-name="{{ $size->name }}" data-price="{{ $size->price }}" @checked($loop->first) required> {{ $size->name }}</span><span>{{ $money($size->price) }}</span></label>
                        @endforeach
                    </fieldset>
                    @endif
                    @foreach($options as $group)
                    <fieldset class="s-choice-group"><legend>{{ $group['name'] }}</legend>
                        @foreach($group['values'] as $value)
                            <label class="s-choice"><span><input type="radio" name="option-{{ $group['id'] }}" value="{{ $value['id'] }}" data-name="{{ $value['name'] }}" @checked($value['is_default'] || ($loop->first && ! $group['values']->contains('is_default', true)))> {{ $value['name'] }}</span></label>
                        @endforeach
                    </fieldset>
                    @endforeach
                    @if($toppings->isNotEmpty())
                    <fieldset class="s-choice-group"><legend>Topping (tối đa 5)</legend>
                        @foreach($toppings as $topping)
                            <label class="s-choice"><span><input type="checkbox" name="topping" value="{{ $topping->id }}" data-name="{{ $topping->name }}" data-price="{{ $topping->price }}"> {{ $topping->name }}</span><span>+{{ $money($topping->price) }}</span></label>
                        @endforeach
                    </fieldset>
                    @endif
                    <div class="s-field"><label for="note">Ghi chú cho quầy pha chế</label><input id="note" name="note" maxlength="300" placeholder="Ví dụ: ít ngọt, không ống hút"></div>
                    <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
                        <div class="s-qty"><button type="button" data-step="-1" aria-label="Giảm số lượng">−</button><input id="quantity" type="number" min="1" max="20" value="1" aria-label="Số lượng"><button type="button" data-step="1" aria-label="Tăng số lượng">+</button></div>
                        <button class="s-btn" type="submit"><span data-submit-label>Thêm vào giỏ</span> · <span data-line-price></span></button>
                    </div>
                    <p role="status" data-added hidden>Đã thêm vào giỏ. <a href="{{ route('site.cart') }}">Xem giỏ hàng</a></p>
                </form>
                @else
                    <p class="s-empty">Món này đang tạm hết. Bạn hãy chọn món khác nhé.</p>
                @endif

                @if(auth('customer')->check())
                    <form method="post" action="{{ route('customer.favorite', $product->id) }}" style="margin-top:12px">@csrf<button class="s-btn light small" type="submit">{{ $isFavorite ? '♥ Bỏ yêu thích' : '♡ Thêm vào yêu thích' }}</button></form>
                @endif
            </div>
        </div>
    </div>
</section>

@if($reviews->isNotEmpty())
<section class="s-section alt"><div class="s-wrap">
    <div class="s-section-head"><h2>Khách đánh giá món này</h2></div>
    <div class="s-grid">@foreach($reviews as $review)<figure class="s-review"><span class="s-stars" aria-label="{{ $review->rating }} trên 5 sao">{{ str_repeat('★', $review->rating) }}{{ str_repeat('☆', 5 - $review->rating) }}</span>@if($review->comment)<blockquote>{{ $review->comment }}</blockquote>@endif<footer>{{ $review->author_name }}</footer></figure>@endforeach</div>
</div></section>
@endif
<p style="text-align:center"><a href="{{ route('site.reviews', ['mon' => $product->id]) }}">Viết đánh giá cho món này</a></p>

@if($related->isNotEmpty())
<section class="s-section"><div class="s-wrap">
    <div class="s-section-head"><h2>Có thể bạn cũng thích</h2></div>
    <div class="s-grid">@foreach($related as $item)@include('site.partials.product-card', ['product' => $item])@endforeach</div>
</div></section>
@endif

@push('scripts')
<script src="{{ asset('site-cart.js') }}?v={{ filemtime(public_path('site-cart.js')) }}"></script>
<script>
(function () {
    var form = document.getElementById('add-form');
    if (!form) return;
    var product = JSON.parse(form.dataset.product);
    var qty = document.getElementById('quantity');
    function current() {
        var size = form.querySelector('input[name="size"]:checked');
        var toppings = Array.prototype.slice.call(form.querySelectorAll('input[name="topping"]:checked'));
        var options = Array.prototype.slice.call(form.querySelectorAll('input[type="radio"][name^="option-"]:checked'));
        var unit = (size ? Number(size.dataset.price) : product.price) + toppings.reduce(function (sum, t) { return sum + Number(t.dataset.price); }, 0);
        var quantity = Math.max(1, Math.min(20, parseInt(qty.value, 10) || 1));
        return {
            product_id: product.id, name: product.name, image: product.image,
            size_id: size ? Number(size.value) : null, size_name: size ? size.dataset.name : null,
            topping_ids: toppings.map(function (t) { return Number(t.value); }), topping_names: toppings.map(function (t) { return t.dataset.name; }),
            option_value_ids: options.map(function (o) { return Number(o.value); }), option_names: options.map(function (o) { return o.dataset.name; }),
            note: form.querySelector('#note').value.trim(), quantity: quantity, unit_price: unit
        };
    }
    function refresh() {
        var line = current();
        form.querySelector('[data-line-price]').textContent = SiteCart.money(line.unit_price * line.quantity);
        var limitHit = line.topping_ids.length >= 5;
        form.querySelectorAll('input[name="topping"]').forEach(function (box) { box.disabled = limitHit && !box.checked; });
    }
    // Coming from "Đổi size/topping" in the cart: start from the guest's earlier choices and go back to the cart after.
    var editing = null;
    try { editing = JSON.parse(sessionStorage.getItem('an-nam-site-cart-edit') || 'null'); } catch (e) { editing = null; }
    if (!editing || !editing.line || Number(editing.line.product_id) !== product.id || Date.now() - (editing.at || 0) > 6 * 60 * 60 * 1000) {
        editing = null;
    }
    if (editing) {
        var previous = editing.line;
        var pick = function (selector) { var input = form.querySelector(selector); if (input) { input.checked = true; } };
        if (previous.size_id) { pick('input[name="size"][value="' + Number(previous.size_id) + '"]'); }
        (previous.option_value_ids || []).forEach(function (id) { pick('input[name^="option-"][value="' + Number(id) + '"]'); });
        var chosen = (previous.topping_ids || []).map(Number);
        form.querySelectorAll('input[name="topping"]').forEach(function (box) { box.checked = chosen.indexOf(Number(box.value)) !== -1; });
        form.querySelector('#note').value = String(previous.note || '').slice(0, 300);
        qty.value = Math.max(1, Math.min(20, parseInt(previous.quantity, 10) || 1));
        form.querySelector('[data-submit-label]').textContent = 'Cập nhật giỏ hàng';
        form.querySelector('[data-editing]').hidden = false;
    }
    form.querySelectorAll('[data-step]').forEach(function (button) {
        button.addEventListener('click', function () { qty.value = Math.max(1, Math.min(20, (parseInt(qty.value, 10) || 1) + Number(button.dataset.step))); refresh(); });
    });
    form.addEventListener('change', refresh);
    form.addEventListener('input', refresh);
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var cart = SiteCart.add(current());
        if (editing) {
            window.location.href = form.dataset.cartUrl;
            return;
        }
        form.querySelector('[data-added]').hidden = false;
        var badge = document.querySelector('[data-cart-count]');
        if (badge) { badge.textContent = cart.items.reduce(function (s, l) { return s + l.quantity; }, 0); badge.hidden = false; }
    });
    refresh();
})();
</script>
@endpush
@endsection
