{{-- Menu card for one product. Needs $product from Website::menuProducts(); the menu page also sets position, popularity and matches. --}}
<article class="s-card {{ $product->orderable ? '' : 'is-out' }}" data-name="{{ $product->name }} {{ $product->description }}" data-price="{{ $product->from_price }}" data-order="{{ $product->position ?? ($loop->index ?? 0) }}" data-popular="{{ $product->popularity ?? 0 }}" @if(($product->matches ?? true) === false) hidden @endif>
    <a class="s-card-link" href="{{ route('site.product', $product->id) }}" tabindex="-1" aria-hidden="true">
        <div class="s-thumb">@if($product->image)<img src="{{ $product->image }}" alt="" loading="lazy" onerror="this.hidden = true; this.nextElementSibling.hidden = false"><span hidden>{{ $product->category_icon ?: '☕' }}</span>@else<span>{{ $product->category_icon ?: '☕' }}</span>@endif</div>
    </a>
    <div class="s-card-body">
        <div>
            @if(! $product->orderable)<span class="s-tag out">Tạm hết</span>@endif
            @if($product->is_new)<span class="s-tag new">Mới</span>@endif
            @if($product->is_featured)<span class="s-tag">Nổi bật</span>@endif
        </div>
        <h3><a class="s-card-link" href="{{ route('site.product', $product->id) }}">{{ $product->name }}</a></h3>
        @if($product->description)<p>{{ \Illuminate\Support\Str::limit($product->description, 90) }}</p>@endif
        <span class="s-price">@if(isset($product->sold))Đã bán {{ $product->sold }} · @endif{{ ($product->size_count ?? 0) > 1 ? 'Từ ' : '' }}{{ number_format($product->from_price, 0, ',', '.') }}&nbsp;₫</span>
    </div>
</article>
