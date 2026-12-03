@extends('layouts.cafe')
@section('title', 'Menu tại bàn · An Nam Cafe')
@section('content')
<div class="qr-shell">
    <div class="qr-topbar">
        <div class="qr-brand"><img class="qr-brand-logo" src="{{ asset('an-nam-logo.svg') }}" alt="" width="42" height="42"><span><strong>An Nam Café</strong><small>Thưởng thức theo cách của bạn</small></span></div>
        <span class="table-badge">{{ $table->name }}</span>
    </div>
    <div class="qr-container">
        @if($table->is_demo)<div class="demo-banner"><strong>Trải nghiệm mẫu</strong><span>Menu nhập theo tài liệu bạn cung cấp. Hãy kiểm tra giá trước khi sử dụng để bán hàng.</span></div>@endif
        <section class="qr-hero">
            <div><span class="hero-eyebrow">GỌI MÓN TẠI BÀN</span><h1>Chọn một chút ngon<br>cho hôm nay.</h1><p>Chọn món bạn thích. Nhân viên sẽ xác nhận và mang đến bàn.</p></div>
            <div class="hero-cup" aria-hidden="true"><span></span></div>
        </section>
        <div class="qr-steps" aria-label="Các bước gọi món"><span class="current">01 <b>Chọn món</b></span><span>02 <b>Kiểm tra giỏ</b></span><span>03 <b>Chờ xác nhận</b></span></div>
        <div class="menu-heading"><div><span class="eyebrow">MENU AN NAM</span><h2>Hôm nay uống gì?</h2></div><span class="menu-count">{{ $products->count() }} món</span></div>
        @if($products->isEmpty())
            <div class="qr-empty"><span>☕</span><strong>Menu đang được cập nhật</strong><p>Vui lòng gọi nhân viên để được hỗ trợ.</p></div>
        @else
            <label class="menu-search-label" for="menu-search">Tìm đồ uống</label>
            <div class="search-wrap"><span aria-hidden="true">⌕</span><input id="menu-search" type="search" placeholder="Tìm tên món bạn thích..." autocomplete="off"></div>
            <nav class="category-nav" aria-label="Danh mục đồ uống">
                @foreach($products->groupBy('category') as $category => $group)
                    <a href="#category-{{ $loop->index }}">{{ $category }}</a>
                @endforeach
            </nav>
            <div id="menu-groups">
            @foreach($products->groupBy('category') as $category => $group)
                <section class="menu-group" id="category-{{ $loop->index }}">
                    <div class="group-heading"><h3>{{ $category }}</h3><span>{{ $group->count() }} món</span></div>
                    <div class="product-grid">
                    @foreach($group as $product)
                        @php $kind = str_contains(mb_strtolower($category), 'cà phê') ? 'coffee' : (str_contains(mb_strtolower($category), 'trà') ? 'tea' : 'other'); @endphp
                        <article class="product-card" data-id="{{ $product->id }}" data-name="{{ $product->name }}" data-price="{{ $product->price }}">
                            <div class="product-art {{ $kind }} {{ $product->photo ? 'has-photo' : '' }}">
                                @if($product->photo)
                                    <img src="{{ asset($product->photo['file']) }}" alt="{{ $product->photo['caption'] ?? 'Ảnh minh họa' }}: {{ $product->name }}" loading="lazy" decoding="async" width="210" height="210">
                                    <span class="photo-badge">{{ $product->photo['caption'] ?? 'Ảnh minh họa' }}</span>
                                @else
                                    <span class="drink-illustration" aria-hidden="true"><i></i></span>
                                @endif
                            </div>
                            <div class="product-info"><h4>{{ $product->name }}</h4>@if($product->description)<p>{{ $product->description }}</p>@endif
                                @if(($sizes[$product->id] ?? collect())->isNotEmpty())
                                <label class="size-picker">Chọn size <select class="size-select" aria-label="Size {{ $product->name }}">
                                    @foreach($sizes[$product->id] as $size)<option value="{{ $size->id }}" data-price="{{ $size->price }}">{{ $size->name }} · {{ number_format($size->price,0,',','.') }} ₫</option>@endforeach
                                </select></label>
                                @endif
                                @if(($toppings[$product->id] ?? collect())->isNotEmpty())
                                <div class="topping-picker"><span>Thêm topping</span>
                                    @foreach($toppings[$product->id] as $topping)
                                        <label><input type="checkbox" value="{{ $topping->id }}" data-price="{{ $topping->price }}"> {{ $topping->name }} (+{{ number_format($topping->price,0,',','.') }} ₫)</label>
                                    @endforeach
                                </div>
                                @endif
                                <div class="product-bottom"><strong class="display-price">{{ number_format(($sizes[$product->id] ?? collect())->first()?->price ?? $product->price, 0, ',', '.') }} ₫</strong><button type="button" class="add-product" aria-label="Thêm {{ $product->name }} vào giỏ">Thêm <span class="product-qty" hidden></span></button></div>
                            </div>
                        </article>
                    @endforeach
                    </div>
                </section>
            @endforeach
            </div>
            <div id="search-empty" class="qr-empty" hidden><strong>Chưa tìm thấy món</strong><p>Thử một tên khác nhé.</p></div>
            @if($photoCredits->isNotEmpty())
                <details class="photo-credits">
                    <summary>Nguồn ảnh minh họa</summary>
                    <p>Ảnh giúp bạn hình dung đồ uống hoặc nguyên liệu; cách trình bày món thực tế tại quán có thể khác.</p>
                    <ul>
                        @foreach($photoCredits as $photo)
                            <li>{{ $photo['label'] }}: @if($photo['source'])<a href="{{ $photo['source'] }}" target="_blank" rel="noopener noreferrer">{{ $photo['author'] }}</a>@else{{ $photo['author'] }}@endif @if($photo['license_url'])· <a href="{{ $photo['license_url'] }}" target="_blank" rel="noopener noreferrer">{{ $photo['license'] }}</a>@endif</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        @endif
    </div>
    @if($products->isNotEmpty())
    <div class="cart-dock"><div><span id="cart-count">Chưa chọn món</span><strong id="cart-total">0 ₫</strong></div><a id="cart-link" href="{{ route('qr.cart', $table->qr_token) }}" aria-disabled="true">Xem giỏ hàng</a></div>
    <div id="add-toast" class="add-toast" role="status" aria-live="polite" hidden>Đã thêm vào giỏ</div>
    <script>
    const storageKey='an-nam-cart:{{ $table->qr_token }}';
    const cards=[...document.querySelectorAll('.product-card')];
    const money=value=>new Intl.NumberFormat('vi-VN').format(value)+' ₫';
    const readCart=()=>{try{return JSON.parse(sessionStorage.getItem(storageKey)||'{}')}catch{return{}}};
    const parseKey=key=>{const parts=key.split(':');return{productId:parts[0],sizeId:parts[1]||null,toppingIds:(parts[2]||'').split(',').filter(Boolean)}};
    function unitPrice(card,sizeId,toppingIds){const select=card.querySelector('.size-select');const option=select?[...select.options].find(item=>item.value===sizeId):null;if(select&&!option)return null;let price=Number(option?.dataset.price??card.dataset.price);for(const id of toppingIds){const topping=[...card.querySelectorAll('.topping-picker input')].find(item=>item.value===id);if(!topping)return null;price+=Number(topping.dataset.price)}return price}
    function updatePrice(card){const select=card.querySelector('.size-select');const ids=[...card.querySelectorAll('.topping-picker input:checked')].map(item=>item.value);card.querySelector('.display-price').textContent=money(unitPrice(card,select?.value||null,ids))}
    function updateDock(){const cart=readCart();let count=0,total=0;for(const card of cards){let cardCount=0;for(const [key,line] of Object.entries(cart)){const parsed=parseKey(key);if(parsed.productId!==card.dataset.id)continue;const price=unitPrice(card,parsed.sizeId,parsed.toppingIds);if(price===null)continue;const qty=Number(line.quantity||0);cardCount+=qty;total+=qty*price}count+=cardCount;const badge=card.querySelector('.product-qty');badge.hidden=!cardCount;badge.textContent=cardCount?String(cardCount):''}document.getElementById('cart-count').textContent=count?count+' món đã chọn':'Chưa chọn món';document.getElementById('cart-total').textContent=money(total);document.getElementById('cart-link').setAttribute('aria-disabled',count?'false':'true')}
    cards.forEach(card=>{const select=card.querySelector('.size-select');select?.addEventListener('change',()=>updatePrice(card));card.querySelectorAll('.topping-picker input').forEach(input=>input.addEventListener('change',()=>updatePrice(card)));card.querySelector('.add-product').addEventListener('click',()=>{const cart=readCart(),sizeId=select?.value||'',ids=[...card.querySelectorAll('.topping-picker input:checked')].map(input=>input.value).sort((a,b)=>Number(a)-Number(b));const key=card.dataset.id+((sizeId||ids.length)?':'+sizeId:'')+(ids.length?':'+ids.join(','):'');const qty=Number(cart[key]?.quantity||0);if(qty>=20)return;cart[key]={quantity:qty+1,note:cart[key]?.note||''};sessionStorage.setItem(storageKey,JSON.stringify(cart));updateDock();const toast=document.getElementById('add-toast');toast.hidden=false;clearTimeout(window.addToastTimer);window.addToastTimer=setTimeout(()=>toast.hidden=true,1800)})});
    document.getElementById('cart-link').addEventListener('click',event=>{if(event.currentTarget.getAttribute('aria-disabled')==='true')event.preventDefault()});
    const searchable=text=>text.toLocaleLowerCase('vi').normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/đ/g,'d');
    document.getElementById('menu-search')?.addEventListener('input',event=>{const query=searchable(event.target.value.trim());let visible=0;for(const card of cards){const match=searchable(card.dataset.name).includes(query);card.hidden=!match;if(match)visible++}document.querySelectorAll('.menu-group').forEach(group=>group.hidden=![...group.querySelectorAll('.product-card')].some(card=>!card.hidden));document.getElementById('search-empty').hidden=!!visible});
    updateDock();
    </script>
    @endif
</div>
@endsection
