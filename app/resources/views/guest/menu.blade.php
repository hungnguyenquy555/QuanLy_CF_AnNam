@extends('layouts.cafe')
@section('title', 'Menu · '.$table->name.' · '.$shop['shop_name'])
@php $money = fn (int|string $amount): string => number_format((int) $amount, 0, ',', '.').' ₫'; @endphp
@section('content')
@include('guest.partials.header')
<main class="g-main">
    @include('guest.partials.notices')
    @if($table->is_demo)
        <div class="g-notice demo"><strong>Trải nghiệm mẫu</strong><span>Đây là bàn thử. Đơn gửi từ bàn này vẫn hiện ở quầy nhưng không tính vào báo cáo.</span></div>
    @endif

    <section class="g-welcome">
        <h1>Xin chào! Hôm nay bạn muốn uống gì?</h1>
        <p>Chọn món ngay trên điện thoại, nhân viên sẽ xác nhận và mang đến tận bàn.</p>
        <div class="g-steps" aria-label="Các bước gọi món">
            <div class="g-step"><span>1</span>Chọn món</div>
            <div class="g-step"><span>2</span>Gửi quán</div>
            <div class="g-step"><span>3</span>Nhận món</div>
        </div>
    </section>

    @if($products->isEmpty())
        <div class="g-empty"><div class="g-empty-icon">☕</div><strong>Menu đang được cập nhật</strong><span>Vui lòng bấm “Nhân viên” để được hỗ trợ.</span></div>
    @else
        <div class="g-search">
            @include('guest.partials.icon', ['name' => 'search'])
            <label class="visually-hidden" for="menu-search">Tìm món</label>
            <input id="menu-search" type="search" placeholder="Tìm món: trà đào, bạc xỉu, sinh tố…" autocomplete="off" enterkeyhint="search">
        </div>
        <div id="cats-sentinel" aria-hidden="true"></div>
        <nav class="g-cats" id="category-nav" aria-label="Danh mục">
            @if($combos->isNotEmpty())
                <a class="g-cat-chip active" href="#category-combo" data-target="category-combo"><span aria-hidden="true">🎁</span>Combo</a>
            @endif
            @foreach($categories as $categoryName => $group)
                <a class="g-cat-chip {{ $loop->first && $combos->isEmpty() ? 'active' : '' }}" href="#category-{{ $loop->index }}" data-target="category-{{ $loop->index }}">@if($group->first()->category_icon)<span aria-hidden="true">{{ $group->first()->category_icon }}</span>@endif{{ $categoryName }}</a>
            @endforeach
        </nav>

        <div id="menu-sections">
        @if($combos->isNotEmpty())
            <section class="g-section" id="category-combo" aria-labelledby="category-title-combo">
                <div class="g-section-head"><h2 id="category-title-combo">🎁 Combo</h2><span>{{ $combos->count() }} combo</span></div>
                <div class="g-list">
                @foreach($combos as $combo)
                    <article class="g-item g-combo" data-combo-id="{{ $combo['id'] }}" data-search="{{ $combo['name'] }} {{ $combo['summary'] }} {{ $combo['description'] }}">
                        <button class="g-item-open" type="button" aria-label="Xem {{ $combo['name'] }}">
                            <span class="g-thumb">
                                @if($combo['image'])<img src="{{ $combo['image'] }}" alt="" loading="lazy" decoding="async" width="96" height="96">@else<span class="g-thumb-fallback" aria-hidden="true">🎁</span>@endif
                                <span class="g-qty-badge" hidden></span>
                            </span>
                            <span class="g-item-text">
                                <span class="g-item-name">{{ $combo['name'] }}</span>
                                <span class="g-item-desc">{{ $combo['summary'] }}</span>
                                @if($combo['groups'])<span class="g-item-opts">@include('guest.partials.icon', ['name' => 'plus']) Chọn món</span>@endif
                                <span class="g-price">{{ $money($combo['price']) }}@if($combo['savings'] > 0) <small>rẻ hơn {{ $money($combo['savings']) }}</small>@endif</span>
                            </span>
                        </button>
                        <button class="g-add" type="button" data-quick-add aria-label="{{ $combo['groups'] ? 'Chọn món và thêm '.$combo['name'] : 'Thêm nhanh '.$combo['name'].' vào giỏ' }}">@include('guest.partials.icon', ['name' => 'plus'])</button>
                    </article>
                @endforeach
                </div>
            </section>
        @endif
        @foreach($categories as $categoryName => $group)
            <section class="g-section" id="category-{{ $loop->index }}" aria-labelledby="category-title-{{ $loop->index }}">
                <div class="g-section-head"><h2 id="category-title-{{ $loop->index }}">{{ $group->first()->category_icon }} {{ $categoryName }}</h2><span>{{ $group->count() }} món</span></div>
                <div class="g-list">
                @foreach($group as $product)
                    @php
                        $productSizes = $sizes[$product->id] ?? collect();
                        $productToppings = $toppings[$product->id] ?? collect();
                        $productOptions = $options[$product->id] ?? [];
                        $fromPrice = $productSizes->isNotEmpty() ? $productSizes->min('price') : $product->price;
                        $image = \App\Support\ProductImage::url($product->image_path);
                        $choiceHints = array_values(array_filter([
                            $productSizes->count() > 1 ? $productSizes->count().' size' : null,
                            collect($productOptions)->pluck('name')->implode(', ') ?: null,
                            $productToppings->isNotEmpty() ? 'Topping' : null,
                        ]));
                    @endphp
                    <article class="g-item" data-id="{{ $product->id }}" data-name="{{ $product->name }}" data-search="{{ $product->name }} {{ $product->description }}" data-price="{{ $product->price }}" data-image="{{ $image }}" data-emoji="{{ $product->category_icon ?: '☕' }}" data-configurable="{{ $choiceHints ? 1 : 0 }}">
                        <button class="g-item-open" type="button" aria-label="Xem và tùy chọn {{ $product->name }}">
                            <span class="g-thumb">
                                @if($image)<img src="{{ $image }}" alt="" loading="lazy" decoding="async" width="96" height="96">@else<span class="g-thumb-fallback" aria-hidden="true">{{ $product->category_icon ?: '☕' }}</span>@endif
                                <span class="g-qty-badge" hidden></span>
                            </span>
                            <span class="g-item-text">
                                <span class="g-item-name">{{ $product->name }}</span>
                                @if($product->description)<span class="g-item-desc">{{ $product->description }}</span>@endif
                                @if($choiceHints)<span class="g-item-opts">@include('guest.partials.icon', ['name' => 'plus']) {{ implode(' · ', $choiceHints) }}</span>@endif
                                <span class="g-price">@if($productSizes->count() > 1)<small>từ </small>@endif{{ $money($fromPrice) }}</span>
                            </span>
                        </button>
                        <button class="g-add" type="button" data-quick-add aria-label="{{ $choiceHints ? 'Chọn tùy chọn và thêm '.$product->name : 'Thêm nhanh '.$product->name.' vào giỏ' }}">@include('guest.partials.icon', ['name' => 'plus'])</button>
                        <template class="g-config">
                            @if($productSizes->isNotEmpty())
                            <fieldset class="g-opt">
                                <legend>Chọn size <small class="req">Bắt buộc</small></legend>
                                <div class="g-chips">
                                    @foreach($productSizes as $size)
                                        <label class="g-chip"><input class="js-size" type="radio" name="size" value="{{ $size->id }}" data-price="{{ $size->price }}" data-label="{{ $size->name }}" @checked($loop->first)><span>{{ $size->name }} · {{ $money($size->price) }}</span></label>
                                    @endforeach
                                </div>
                            </fieldset>
                            @endif
                            @foreach($productOptions as $optionGroup)
                            <fieldset class="g-opt">
                                <legend>{{ $optionGroup['name'] }} <small class="req">Chọn 1</small></legend>
                                <div class="g-chips">
                                    @foreach($optionGroup['values'] as $value)
                                        <label class="g-chip"><input class="js-option" type="radio" name="option-{{ $optionGroup['id'] }}" value="{{ $value['id'] }}" data-label="{{ $value['name'] }}" @checked($value['is_default'])><span>{{ $value['name'] }}</span></label>
                                    @endforeach
                                </div>
                            </fieldset>
                            @endforeach
                            @if($productToppings->isNotEmpty())
                            <fieldset class="g-opt">
                                <legend>Thêm topping <small>Tùy chọn</small></legend>
                                @foreach($productToppings as $topping)
                                    <label class="g-row"><input class="js-topping" type="checkbox" value="{{ $topping->id }}" data-price="{{ $topping->price }}"><span>{{ $topping->name }}</span><em>+{{ $money($topping->price) }}</em></label>
                                @endforeach
                            </fieldset>
                            @endif
                        </template>
                    </article>
                @endforeach
                </div>
            </section>
        @endforeach
        </div>
        <div id="search-empty" class="g-empty" hidden><div class="g-empty-icon">🔍</div><strong>Chưa tìm thấy món phù hợp</strong><span>Thử gõ tên khác, ví dụ “trà”, “sữa chua”.</span></div>

        @if($photoCredits->isNotEmpty())
            <details class="g-credits">
                <summary>Nguồn ảnh minh họa</summary>
                <p>Ảnh giúp bạn hình dung món; cách trình bày thực tế tại quán có thể khác.</p>
                <ul>
                    @foreach($photoCredits as $photo)
                        <li>{{ $photo['label'] }}: @if($photo['source'])<a href="{{ $photo['source'] }}" target="_blank" rel="noopener noreferrer">{{ $photo['author'] }}</a>@else{{ $photo['author'] }}@endif @if($photo['license_url'])· <a href="{{ $photo['license_url'] }}" target="_blank" rel="noopener noreferrer">{{ $photo['license'] }}</a>@endif</li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endif
</main>

@if($products->isNotEmpty())
<dialog class="g-sheet" id="product-sheet" aria-labelledby="sheet-title">
    <button class="g-sheet-close" type="button" data-close aria-label="Đóng">@include('guest.partials.icon', ['name' => 'x'])</button>
    <div class="g-sheet-scroll">
        <div class="g-sheet-media" id="sheet-media"></div>
        <div class="g-sheet-body">
            <h3 id="sheet-title"></h3>
            <p id="sheet-description"></p>
            <div id="sheet-config"></div>
            <div class="g-opt">
                <label class="g-note-label" for="sheet-note">Ghi chú cho quán <small class="g-pill">Tùy chọn</small></label>
                <textarea class="g-note" id="sheet-note" maxlength="300" placeholder="Ví dụ: ít ngọt, mang ra sau 10 phút…"></textarea>
            </div>
        </div>
    </div>
    <div class="g-sheet-foot">
        <div class="g-stepper" role="group" aria-label="Số lượng">
            <button type="button" id="sheet-minus" aria-label="Giảm số lượng">−</button>
            <output id="sheet-qty" aria-live="polite">1</output>
            <button type="button" id="sheet-plus" aria-label="Tăng số lượng">+</button>
        </div>
        <button class="g-btn" type="button" id="sheet-add">Thêm vào giỏ · <span id="sheet-total">0 ₫</span></button>
    </div>
</dialog>

<div class="g-cartbar" id="cart-bar">
    <a href="{{ route('qr.cart', $table->qr_token) }}" id="cart-link">
        <span class="g-cart-icon">@include('guest.partials.icon', ['name' => 'cart'])<span class="g-cart-count" id="cart-count">0</span></span>
        <span class="g-cart-text"><small>Giỏ hàng của bạn</small><strong id="cart-total">0 ₫</strong></span>
        <span class="g-cart-go">Xem giỏ hàng</span>
    </a>
</div>
<div class="g-toast" id="toast" role="status" aria-live="polite" hidden></div>

<script src="{{ asset('combo-picker.js') }}?v={{ filemtime(public_path('combo-picker.js')) }}"></script>
<script>
(() => {
    const storageKey = 'an-nam-cart:{{ $table->qr_token }}';
    const MAX_QTY = 20;
    const items = [...document.querySelectorAll('.g-item:not(.g-combo)')];
    const comboItems = [...document.querySelectorAll('.g-combo')];
    const combos = new Map(@json($combos).map((combo) => [String(combo.id), combo]));
    const byId = new Map(items.map((item) => [item.dataset.id, item]));
    const money = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
    const readCart = () => { try { return JSON.parse(sessionStorage.getItem(storageKey) || '{}'); } catch { return {}; } };
    const writeCart = (cart) => sessionStorage.setItem(storageKey, JSON.stringify(cart));
    const config = (item) => item.querySelector('template.g-config').content;
    const sortIds = (ids) => ids.map(String).sort((a, b) => Number(a) - Number(b));
    const cartKey = (id, sizeId, toppingIds, optionIds) => [id, sizeId || '', sortIds(toppingIds).join(','), sortIds(optionIds).join(',')].join(':').replace(/:+$/, '');
    const parseKey = (key) => { const [id, sizeId, toppings, options] = key.split(':'); return { id, sizeId: sizeId || null, toppingIds: (toppings || '').split(',').filter(Boolean), optionIds: (options || '').split(',').filter(Boolean) }; };

    // A combo in the cart is kept as "combo:id:choice,choice".
    const comboKey = (id, choices) => ['combo', id, [...choices].sort().join(',')].join(':');
    const parseCombo = (key) => { const [kind, id, choices] = key.split(':'); return kind === 'combo' ? { id, combo: combos.get(id), choices: (choices || '').split(',').filter(Boolean) } : null; };

    function unitPrice(item, sizeId, toppingIds) {
        const root = config(item);
        const sizeInputs = [...root.querySelectorAll('.js-size')];
        let price = Number(item.dataset.price);
        if (sizeInputs.length) {
            const size = sizeInputs.find((input) => input.value === sizeId);
            if (! size) { return null; }
            price = Number(size.dataset.price);
        }
        for (const id of toppingIds) {
            const topping = root.querySelector('.js-topping[value="' + id + '"]');
            if (! topping) { return null; }
            price += Number(topping.dataset.price);
        }
        return price;
    }

    function refreshCart(bump) {
        const cart = readCart();
        const perItem = new Map();
        let count = 0, total = 0;
        for (const [key, line] of Object.entries(cart)) {
            const chosen = parseCombo(key), parsed = parseKey(key), item = byId.get(parsed.id);
            const price = chosen
                ? (chosen.combo && ComboPicker.fits(chosen.combo, chosen.choices) ? ComboPicker.price(chosen.combo, chosen.choices) : null)
                : (item ? unitPrice(item, parsed.sizeId, parsed.toppingIds) : null);
            const quantity = Number(line.quantity || 0), itemKey = chosen ? 'combo-' + chosen.id : parsed.id;
            if (price === null || quantity < 1) { continue; }
            count += quantity; total += quantity * price;
            perItem.set(itemKey, (perItem.get(itemKey) || 0) + quantity);
        }
        [...items, ...comboItems].forEach((item) => {
            const badge = item.querySelector('.g-qty-badge'), quantity = perItem.get(item.dataset.comboId ? 'combo-' + item.dataset.comboId : item.dataset.id) || 0;
            badge.hidden = ! quantity; badge.textContent = quantity ? '×' + quantity : '';
        });
        document.getElementById('cart-count').textContent = count;
        document.getElementById('cart-total').textContent = money(total);
        const bar = document.getElementById('cart-bar');
        bar.classList.toggle('show', count > 0);
        if (bump) { bar.classList.remove('bump'); void bar.offsetWidth; bar.classList.add('bump'); }
    }

    function addToCart(key, quantity, note) {
        const cart = readCart();
        const current = Number(cart[key]?.quantity || 0);
        const next = Math.min(MAX_QTY, current + quantity);
        cart[key] = { quantity: next, note: note || cart[key]?.note || '' };
        writeCart(cart);
        refreshCart(true);
        return next - current;
    }

    let toastTimer;
    function toast(message) {
        const box = document.getElementById('toast');
        box.textContent = message; box.hidden = false;
        clearTimeout(toastTimer); toastTimer = setTimeout(() => { box.hidden = true; }, 1800);
    }

    // "+" opens the option sheet for drinks with sizes, options or toppings; simple items are added straight away.
    items.forEach((item) => {
        item.querySelector('[data-quick-add]').addEventListener('click', () => {
            if (item.dataset.configurable === '1') { openSheet(item); return; }
            const root = config(item);
            const size = root.querySelector('.js-size:checked');
            const optionIds = [...root.querySelectorAll('.js-option:checked')].map((input) => input.value);
            const added = addToCart(cartKey(item.dataset.id, size?.value, [], optionIds), 1, '');
            toast(added ? 'Đã thêm ' + item.dataset.name + (size ? ' (size ' + size.dataset.label + ')' : '') : 'Tối đa ' + MAX_QTY + ' ly mỗi lựa chọn');
        });
        item.querySelector('.g-item-open').addEventListener('click', () => openSheet(item));
    });

    // Combos: the dishes are fixed, or picked in each group first.
    comboItems.forEach((item) => {
        const combo = combos.get(item.dataset.comboId);
        const add = (choices, quantity, note) => {
            const added = addToCart(comboKey(combo.id, choices), quantity, note);
            toast(added ? 'Đã thêm ' + (added > 1 ? added + ' × ' : '') + combo.name : 'Tối đa ' + MAX_QTY + ' combo mỗi lựa chọn');
        };
        const pick = () => ComboPicker.open(combo, { max: MAX_QTY, button: 'Thêm vào giỏ', buttonClass: 'g-btn' }, (chosen) => add(chosen.choices, chosen.quantity, chosen.note));
        item.querySelector('.g-item-open').addEventListener('click', pick);
        item.querySelector('[data-quick-add]').addEventListener('click', () => { if (combo.groups.length) { pick(); } else { add([], 1, ''); } });
    });

    // Product sheet.
    const sheet = document.getElementById('product-sheet');
    const sheetConfig = document.getElementById('sheet-config');
    const qtyOutput = document.getElementById('sheet-qty');
    let activeItem = null, sheetQty = 1;

    function sheetSelection() {
        return {
            sizeId: sheetConfig.querySelector('.js-size:checked')?.value || null,
            toppingIds: [...sheetConfig.querySelectorAll('.js-topping:checked')].map((input) => input.value),
            optionIds: [...sheetConfig.querySelectorAll('.js-option:checked')].map((input) => input.value),
        };
    }
    function refreshSheet() {
        const { sizeId, toppingIds } = sheetSelection();
        const price = unitPrice(activeItem, sizeId, toppingIds) || 0;
        qtyOutput.textContent = sheetQty;
        document.getElementById('sheet-minus').disabled = sheetQty <= 1;
        document.getElementById('sheet-plus').disabled = sheetQty >= MAX_QTY;
        document.getElementById('sheet-total').textContent = money(price * sheetQty);
    }
    function openSheet(item) {
        activeItem = item; sheetQty = 1;
        const media = document.getElementById('sheet-media');
        media.replaceChildren();
        if (item.dataset.image) {
            const img = document.createElement('img'); img.src = item.dataset.image; img.alt = item.dataset.name; media.append(img);
        } else {
            const fallback = document.createElement('span'); fallback.className = 'g-thumb-fallback'; fallback.textContent = item.dataset.emoji; media.append(fallback);
        }
        document.getElementById('sheet-title').textContent = item.dataset.name;
        const description = item.querySelector('.g-item-desc');
        document.getElementById('sheet-description').textContent = description ? description.textContent : '';
        sheetConfig.replaceChildren(config(item).cloneNode(true));
        document.getElementById('sheet-note').value = '';
        sheet.querySelector('.g-sheet-scroll').scrollTop = 0;
        refreshSheet();
        sheet.showModal();
    }
    sheetConfig.addEventListener('change', refreshSheet);
    document.getElementById('sheet-minus').addEventListener('click', () => { sheetQty = Math.max(1, sheetQty - 1); refreshSheet(); });
    document.getElementById('sheet-plus').addEventListener('click', () => { sheetQty = Math.min(MAX_QTY, sheetQty + 1); refreshSheet(); });
    document.getElementById('sheet-add').addEventListener('click', () => {
        const { sizeId, toppingIds, optionIds } = sheetSelection();
        const added = addToCart(cartKey(activeItem.dataset.id, sizeId, toppingIds, optionIds), sheetQty, document.getElementById('sheet-note').value.trim());
        sheet.close();
        toast(added ? 'Đã thêm ' + added + ' × ' + activeItem.dataset.name : 'Tối đa ' + MAX_QTY + ' ly mỗi lựa chọn');
    });
    sheet.querySelector('[data-close]').addEventListener('click', () => sheet.close());
    sheet.addEventListener('click', (event) => { if (event.target === sheet) { sheet.close(); } });

    // Search.
    const normalize = (text) => text.toLocaleLowerCase('vi').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd');
    document.getElementById('menu-search').addEventListener('input', (event) => {
        const query = normalize(event.target.value.trim());
        let visible = 0;
        [...items, ...comboItems].forEach((item) => { const match = normalize(item.dataset.search).includes(query); item.hidden = ! match; if (match) { visible++; } });
        document.querySelectorAll('.g-section').forEach((section) => { section.hidden = ! section.querySelector('.g-item:not([hidden])'); });
        document.getElementById('search-empty').hidden = visible > 0;
    });

    // Category chips follow the scroll position.
    const nav = document.getElementById('category-nav');
    const chips = [...nav.querySelectorAll('.g-cat-chip')];
    const setActive = (id) => chips.forEach((chip) => {
        const on = chip.dataset.target === id;
        chip.classList.toggle('active', on);
        if (on) { chip.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'smooth' }); }
    });
    if ('IntersectionObserver' in window) {
        const spy = new IntersectionObserver((entries) => {
            const visible = entries.filter((entry) => entry.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
            if (visible.length) { setActive(visible[0].target.id); }
        }, { rootMargin: '-130px 0px -55% 0px' });
        document.querySelectorAll('.g-section').forEach((section) => spy.observe(section));
        new IntersectionObserver(([entry]) => nav.classList.toggle('is-stuck', ! entry.isIntersecting), { rootMargin: '-60px 0px 0px 0px' })
            .observe(document.getElementById('cats-sentinel'));
    }

    refreshCart(false);
    window.addEventListener('pageshow', () => refreshCart(false));
})();
</script>
@endif
@endsection
