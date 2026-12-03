{{-- Small dish photo by product id, falling back to the category emoji: <x-dish-thumb :product-id="$item->product_id" size="sm|md|lg" /> --}}
@props(['productId' => null, 'size' => 'md'])
@php $dishThumb = \App\Support\ProductImage::thumbFor($productId ? (int) $productId : null); @endphp
<span {{ $attributes->merge(['class' => 'dish-thumb dish-thumb-'.$size]) }} aria-hidden="true">@if($dishThumb['image'])<img src="{{ $dishThumb['image'] }}" alt="" loading="lazy" decoding="async">@else<span>{{ $dishThumb['icon'] }}</span>@endif</span>
