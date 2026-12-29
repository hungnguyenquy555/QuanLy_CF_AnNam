@extends('layouts.metis')
@section('title', $heading.' · '.$shop['shop_name'])
@section('topbar', isset($deliveryZones) ? 'Giao hàng' : ($table ? 'Gọi món tại quầy' : 'Đơn mang đi'))
@section('content')
@php
    $groups = $catalog->groupBy('category');
    $placeLabel = isset($deliveryZones) ? 'Giao hàng' : ($table ? $table->name : 'Mang đi');
    $savedDraft = \Illuminate\Support\Facades\DB::table('pos_drafts')->where('user_id', auth()->id())->where('cart_key', $cartKey)->first();
    if ($savedDraft && \Illuminate\Support\Facades\DB::table('order_batches')->where('request_key', $savedDraft->request_key)->exists()) {
        $savedDraft = null;
    }
@endphp
<div class="pos-head">
    <a class="page-back" href="{{ $backUrl }}"><i class="bi bi-arrow-left"></i>{{ $table ? $table->name : (isset($deliveryZones) ? 'Giao hàng' : 'Vận hành') }}</a>
    <div class="pos-head-main">
        <h1 class="page-title mb-0">{{ $heading }}</h1>
        <span class="pos-mode"><i class="bi {{ $table ? 'bi-grid-3x3-gap' : 'bi-bag' }}"></i> {{ isset($deliveryZones) ? 'Giao hàng · xác minh địa chỉ và phí trước khi gửi pha chế' : ($table ? 'Tại bàn · xác nhận ngay, chuyển thẳng pha chế' : 'Mang đi · cấp số thứ tự, thu tiền ở bước sau') }}</span>
    </div>
</div>

@if(isset($deliveryZones) && $deliveryZones->isEmpty())
    <div class="alert alert-warning">Chưa có khu vực giao hàng nào đang bật nên chưa tạo đơn giao được. @if(in_array(auth()->user()->role, ['owner', 'manager'], true))<a href="{{ route('c08.zones') }}">Thêm khu vực và phí giao</a> trước nhé.@else Nhờ chủ quán hoặc quản lý thêm ở Giao hàng › Khu vực & phí.@endif</div>
@endif

@if($catalog->isEmpty())
    <div class="empty-state"><i class="bi bi-journal-x"></i><strong>Chưa có món đang bán</strong><span>Thêm món hoặc bật lại món trong mục Thực đơn.</span></div>
@else
<div class="pos-layout">
    <section class="pos-menu" aria-label="Thực đơn">
        <div class="pos-toolbar">
            <div class="pos-search">
                <i class="bi bi-search"></i>
                <input type="search" id="product-search" placeholder="Tìm món… (phím /)" aria-label="Tìm món" autocomplete="off">
            </div>
            <div class="pos-cats" id="category-filter" role="group" aria-label="Lọc danh mục">
                <button type="button" class="pos-cat is-active" data-category="">Tất cả <span>{{ $catalog->count() + $combos->count() }}</span></button>
                @if($combos->isNotEmpty())
                    <button type="button" class="pos-cat" data-category="*combo">🎁 Combo <span>{{ $combos->count() }}</span></button>
                @endif
                @foreach($groups as $categoryName => $categoryProducts)
                    <button type="button" class="pos-cat" data-category="{{ $categoryName }}">{{ $categoryProducts->first()['icon'] }} {{ $categoryName }} <span>{{ $categoryProducts->count() }}</span></button>
                @endforeach
            </div>
        </div>
        <div id="product-list">
            @if($combos->isNotEmpty())
            <section class="pos-section" data-section="*combo">
                <h2 class="pos-section-title">🎁 Combo</h2>
                <div class="pos-grid">
                    @foreach($combos as $combo)
                    <div class="pos-tile" data-combo-id="{{ $combo['id'] }}" data-name="{{ mb_strtolower($combo['name'].' '.$combo['summary']) }}" data-category="*combo">
                        <button type="button" class="pos-tile-main" data-add-combo="{{ $combo['id'] }}" aria-label="Chọn {{ $combo['name'] }}">
                            <span class="pos-tile-img">@if($combo['image'])<img src="{{ $combo['image'] }}" alt="" loading="lazy">@else<span>🎁</span>@endif</span>
                            <span class="pos-tile-body">
                                <span class="pos-tile-name">{{ $combo['name'] }}</span>
                                <span class="pos-tile-price">{{ number_format($combo['price'], 0, ',', '.') }} ₫@if($combo['savings'] > 0) · rẻ hơn {{ number_format($combo['savings'], 0, ',', '.') }} ₫@endif</span>
                                <span class="pos-tile-opts">{{ $combo['summary'] }}</span>
                            </span>
                        </button>
                        <span class="pos-tile-count" data-tile-count hidden></span>
                        <button type="button" class="pos-tile-add" data-quick-combo="{{ $combo['id'] }}" title="{{ $combo['groups'] ? 'Chọn món trong combo' : 'Thêm nhanh 1 combo' }}" aria-label="Thêm {{ $combo['name'] }}"><i class="bi bi-plus-lg"></i></button>
                    </div>
                    @endforeach
                </div>
            </section>
            @endif
            @foreach($groups as $categoryName => $categoryProducts)
            <section class="pos-section" data-section="{{ $categoryName }}">
                <h2 class="pos-section-title">{{ $categoryProducts->first()['icon'] }} {{ $categoryName }}</h2>
                <div class="pos-grid">
                    @foreach($categoryProducts as $product)
                    @php
                        $isSimple = count($product['sizes']) <= 1 && count($product['toppings']) === 0 && count($product['options']) === 0;
                        $priceText = count($product['sizes']) ? 'từ '.number_format(collect($product['sizes'])->min('price'), 0, ',', '.').' ₫' : number_format($product['price'], 0, ',', '.').' ₫';
                    @endphp
                    <div class="pos-tile" data-product-id="{{ $product['id'] }}" data-name="{{ mb_strtolower($product['name']) }}" data-category="{{ $product['category'] }}">
                        <button type="button" class="pos-tile-main" data-add-product="{{ $product['id'] }}" aria-label="Chọn {{ $product['name'] }}">
                            <span class="pos-tile-img">@if($product['image'])<img src="{{ $product['image'] }}" alt="" loading="lazy">@else<span>{{ $product['icon'] ?: '☕' }}</span>@endif</span>
                            <span class="pos-tile-body">
                                <span class="pos-tile-name">{{ $product['name'] }}</span>
                                <span class="pos-tile-price">{{ $priceText }}@if(count($product['sizes']) > 1) · {{ count($product['sizes']) }} size @endif</span>
                                @unless($isSimple)<span class="pos-tile-opts"><i class="bi bi-sliders2"></i> {{ implode(' · ', array_filter([collect($product['options'])->pluck('name')->implode(', ') ?: null, count($product['toppings']) ? 'Topping' : null])) ?: 'Chọn size' }}</span>@endunless
                            </span>
                        </button>
                        <span class="pos-tile-count" data-tile-count hidden></span>
                        <button type="button" class="pos-tile-add" data-quick-add="{{ $product['id'] }}" data-simple="{{ $isSimple ? 1 : 0 }}" title="{{ $isSimple ? 'Thêm nhanh 1 món (tùy chọn mặc định)' : 'Chọn size, tùy chọn' }}" aria-label="Thêm {{ $product['name'] }}"><i class="bi bi-plus-lg"></i></button>
                    </div>
                    @endforeach
                </div>
            </section>
            @endforeach
            <div class="empty-state compact d-none" id="product-empty"><i class="bi bi-search"></i><span>Không tìm thấy món phù hợp.</span></div>
        </div>
    </section>

    <aside class="pos-ticket-col" id="pos-ticket">
        <form method="post" action="{{ $formAction }}" id="counter-order-form" class="pos-ticket">
            @csrf
            @isset($deliveryZones)
            <div class="p-3 border-bottom">
                <label class="form-label w-100">Người nhận<input class="form-control" name="recipient" value="{{ old('recipient') }}" maxlength="80" required></label>
                <label class="form-label w-100">Điện thoại<input class="form-control" type="tel" name="phone" value="{{ old('phone') }}" maxlength="25" required></label>
                <label class="form-label w-100">Địa chỉ<input class="form-control" name="address" value="{{ old('address') }}" maxlength="255" required></label>
                <label class="form-label w-100">Khu vực và phí giao<select class="form-select" name="delivery_zone_id" required>
                    @foreach($deliveryZones as $zone)<option value="{{ $zone->id }}" data-fee="{{ $zone->fee }}" data-free-from="{{ $zone->free_shipping_threshold ?? 0 }}" data-surcharge="{{ $zone->surcharge_amount ?? 0 }}" @selected((int) old('delivery_zone_id') === (int) $zone->id)>{{ $zone->name }} · {{ number_format($zone->fee,0,',','.') }} ₫ · {{ $zone->description }}@if(($zone->free_shipping_threshold ?? 0) > 0) · miễn phí từ {{ number_format($zone->free_shipping_threshold,0,',','.') }} ₫ @endif</option>@endforeach
                </select></label>
                <label class="small"><input type="checkbox" name="address_verified" value="1" required> Đã kiểm tra địa chỉ thuộc vùng giao và báo phí cho khách</label>
                @isset($couriers)
                <details class="mt-2" @if(old('assigned_to') || old('distance_km') || old('apply_surcharge') || old('note')) open @endif>
                    <summary class="small">Thêm người giao, phụ phí, ghi chú</summary>
                    <label class="form-label w-100 mt-2">Người giao (chọn sau cũng được)<select class="form-select" name="assigned_to">
                        <option value="">Chưa chọn</option>
                        @foreach($couriers as $courier)<option value="{{ $courier->id }}" @selected((int) old('assigned_to') === (int) $courier->id)>{{ $courier->name }} · {{ \App\Support\StaffRoles::label($courier->role) }}</option>@endforeach
                    </select></label>
                    @if($deliveryZones->contains(fn ($zone) => $zone->max_distance_km !== null))
                    <label class="form-label w-100">Khoảng cách (km)<input class="form-control" type="number" name="distance_km" step="0.1" min="0" max="200" value="{{ old('distance_km') }}"></label>
                    @endif
                    @if($deliveryZones->contains(fn ($zone) => $zone->surcharge_amount > 0))
                    <label class="small d-block mb-2"><input type="checkbox" name="apply_surcharge" value="1" @checked(old('apply_surcharge'))> Cộng phụ phí khu vực (giờ cao điểm, thời tiết)</label>
                    @endif
                    <label class="form-label w-100 mb-0">Ghi chú cho người giao<input class="form-control" name="note" value="{{ old('note') }}" maxlength="255"></label>
                </details>
                @endisset
            </div>
            @endisset
            <input type="hidden" name="request_key" value="{{ $savedDraft?->request_key ?? \Illuminate\Support\Str::uuid() }}">
            <header class="pos-ticket-head">
                <div>
                    <span class="pos-ticket-label">Đơn đang ghi</span>
                    <strong>{{ $placeLabel }}</strong>
                </div>
                <button type="button" class="pos-clear" id="cart-clear" hidden><i class="bi bi-trash3"></i> Xóa hết</button>
            </header>
            <div class="cart-lines" id="cart-lines">
                <div class="cart-empty" id="cart-empty"><i class="bi bi-cup-hot"></i><strong>Chưa có món</strong>Bấm vào món để chọn size, tùy chọn và ghi chú. Nút <b>+</b> thêm nhanh món không cần chọn.</div>
            </div>
            <footer class="pos-ticket-foot">
                <div class="pos-total-row"><span>Số món</span><span id="cart-count">0 món</span></div>
                @isset($deliveryZones)
                <div class="pos-total-row"><span>Tiền món</span><span id="cart-total">0 ₫</span></div>
                <div class="pos-total-row"><span>Phí giao hàng</span><span id="delivery-fee">0 ₫</span></div>
                <div class="pos-total-row is-total"><span>Khách trả</span><strong id="delivery-total">0 ₫</strong></div>
                @else
                <div class="pos-total-row is-total"><span>Tạm tính</span><strong id="cart-total">0 ₫</strong></div>
                @endisset
                <div id="cart-hidden-inputs"></div>
                <button class="btn btn-outline-secondary w-100 mb-2" type="button" id="save-draft">Lưu đơn nháp</button>
                <p class="small text-muted" id="draft-status" role="status"></p>
                <button class="btn btn-primary btn-lg w-100" type="submit" id="cart-submit" disabled><i class="bi bi-send me-1"></i> {{ $table ? 'Gửi pha chế' : 'Tạo đơn & gửi pha chế' }}</button>
            </footer>
        </form>
    </aside>
</div>

<div class="pos-mobile-bar" id="pos-mobile-bar" hidden>
    <span><strong id="mobile-count">0 món</strong><small id="mobile-total">0 ₫</small></span>
    <a class="btn btn-primary" href="#pos-ticket">Xem đơn <i class="bi bi-chevron-down"></i></a>
</div>

<dialog class="pick-dialog" id="pick-dialog" aria-labelledby="pick-name">
    <form method="dialog" class="pick-form" id="pick-form">
        <header class="pick-head">
            <span class="pick-thumb" id="pick-thumb"></span>
            <div class="min-w-0">
                <h2 id="pick-name"></h2>
                <span class="pick-base" id="pick-base"></span>
            </div>
            <button type="button" class="pick-close" data-pick-close aria-label="Đóng"><i class="bi bi-x-lg"></i></button>
        </header>
        <div class="pick-body" id="pick-body"></div>
        <footer class="pick-foot">
            <div class="pick-qty" role="group" aria-label="Số lượng">
                <button type="button" data-pick-qty="-1" aria-label="Giảm">−</button>
                <span id="pick-qty">1</span>
                <button type="button" data-pick-qty="1" aria-label="Tăng">+</button>
            </div>
            <button type="submit" class="btn btn-primary flex-grow-1" id="pick-submit"></button>
        </footer>
    </form>
</dialog>

<script src="{{ asset('combo-picker.js') }}?v={{ filemtime(public_path('combo-picker.js')) }}"></script>
<script>
(() => {
    const catalog = new Map(@json($catalog).map((product) => [product.id, product]));
    const combos = new Map(@json($combos).map((combo) => [combo.id, combo]));
    const storageKey = 'an-nam-counter-cart:{{ auth()->id() }}:{{ $cartKey }}';
    const savedLines = @json($savedDraft ? json_decode($savedDraft->lines, true) : []);
    const restoreAfterError = @json($errors->any());
    const formatMoney = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
    const linesBox = document.getElementById('cart-lines');
    const emptyText = document.getElementById('cart-empty');
    const submitButton = document.getElementById('cart-submit');
    const zoneSelect = document.querySelector('[name=delivery_zone_id]');
    const surchargeBox = document.querySelector('[name=apply_surcharge]');
    const dialog = document.getElementById('pick-dialog');
    const el = (tag, className, text) => { const node = document.createElement(tag); if (className) { node.className = className; } if (text !== undefined) { node.textContent = text; } return node; };
    // A line is a dish, or a combo with the dishes picked in it. Lines no longer on sale are dropped.
    const isOnSale = (line) => line.comboId ? combos.has(line.comboId) && ComboPicker.fits(combos.get(line.comboId), line.choices) : catalog.has(line.productId);
    let lines = savedLines.filter(isOnSale).map((line) => ({...line, note: line.note || ''}));

    if (restoreAfterError) {
        try { lines = JSON.parse(sessionStorage.getItem(storageKey) || '[]').filter(isOnSale); } catch { lines = []; }
    } else {
        sessionStorage.removeItem(storageKey);
    }

    const unitPrice = (line) => {
        if (line.comboId) { return ComboPicker.price(combos.get(line.comboId), line.choices); }
        const product = catalog.get(line.productId);
        const size = product.sizes.find((item) => item.id === line.sizeId);
        const toppingTotal = product.toppings.filter((item) => line.toppingIds.includes(item.id)).reduce((sum, item) => sum + item.price, 0);
        return (size ? size.price : product.price) + toppingTotal;
    };
    const describe = (line) => {
        if (line.comboId) { return ComboPicker.dishes(combos.get(line.comboId), line.choices).join(' · '); }
        const product = catalog.get(line.productId);
        const parts = (product.options || []).map((group) => group.values.find((value) => value.id === (line.options || {})[group.id])?.name).filter(Boolean);
        product.toppings.filter((item) => line.toppingIds.includes(item.id)).forEach((item) => parts.push('+ ' + item.name));
        return parts.join(' · ');
    };
    const sameChoice = (a, b) => a.productId === b.productId && a.comboId === b.comboId && a.sizeId === b.sizeId && a.note.trim() === b.note.trim()
        && [...(a.choices || [])].sort().join() === [...(b.choices || [])].sort().join()
        && [...a.toppingIds].sort().join() === [...b.toppingIds].sort().join()
        && JSON.stringify(Object.entries(a.options || {}).sort()) === JSON.stringify(Object.entries(b.options || {}).sort());

    /* ---------- Product popup ---------- */
    let draft = null, editIndex = null;
    const chipGroup = (title, items, isSelected, onPick, multiple = false) => {
        const section = el('section', 'pick-section');
        section.append(el('h3', '', title));
        const row = el('div', 'pick-chips');
        items.forEach((item) => {
            const chip = el('button', 'pick-chip' + (isSelected(item) ? ' is-on' : ''));
            chip.type = 'button';
            chip.setAttribute('aria-pressed', isSelected(item) ? 'true' : 'false');
            chip.append(el('span', '', item.name));
            if (item.extra) { chip.append(el('small', '', item.extra)); }
            chip.addEventListener('click', () => { onPick(item); renderDialog(); });
            row.append(chip);
        });
        section.append(row);
        if (multiple) { section.classList.add('is-multiple'); }
        return section;
    };
    const renderDialog = () => {
        const product = catalog.get(draft.productId);
        const body = document.getElementById('pick-body');
        body.innerHTML = '';
        if (product.sizes.length) {
            body.append(chipGroup('Size', product.sizes.map((size) => ({ ...size, extra: formatMoney(size.price) })), (size) => size.id === draft.sizeId, (size) => { draft.sizeId = size.id; }));
        }
        (product.options || []).forEach((group) => {
            body.append(chipGroup(group.name, group.values, (value) => draft.options[group.id] === value.id, (value) => { draft.options[group.id] = value.id; }));
        });
        if (product.toppings.length) {
            body.append(chipGroup('Topping (chọn nhiều)', product.toppings.map((topping) => ({ ...topping, extra: '+' + formatMoney(topping.price) })), (topping) => draft.toppingIds.includes(topping.id), (topping) => {
                draft.toppingIds = draft.toppingIds.includes(topping.id) ? draft.toppingIds.filter((id) => id !== topping.id) : [...draft.toppingIds, topping.id];
            }, true));
        }
        const noteSection = el('section', 'pick-section');
        noteSection.append(el('h3', '', 'Ghi chú'));
        const note = el('textarea', 'form-control');
        note.rows = 2; note.maxLength = 300; note.placeholder = 'Ít đá, ít ngọt, mang ra sau...'; note.value = draft.note;
        note.addEventListener('input', () => { draft.note = note.value; });
        noteSection.append(note);
        body.append(noteSection);
        document.getElementById('pick-qty').textContent = draft.quantity;
        document.getElementById('pick-submit').textContent = (editIndex === null ? 'Thêm vào đơn · ' : 'Cập nhật · ') + formatMoney(unitPrice(draft) * draft.quantity);
    };
    const openDialog = (line, index = null) => {
        draft = JSON.parse(JSON.stringify(line));
        editIndex = index;
        const product = catalog.get(draft.productId);
        const thumb = document.getElementById('pick-thumb');
        thumb.innerHTML = '';
        if (product.image) { const img = el('img'); img.src = product.image; img.alt = ''; thumb.append(img); } else { thumb.textContent = product.icon || '☕'; }
        document.getElementById('pick-name').textContent = product.name;
        document.getElementById('pick-base').textContent = product.category + ' · ' + (product.sizes.length ? 'từ ' + formatMoney(Math.min(...product.sizes.map((size) => size.price))) : formatMoney(product.price));
        renderDialog();
        dialog.showModal();
    };
    dialog.querySelectorAll('[data-pick-qty]').forEach((button) => button.addEventListener('click', () => {
        draft.quantity = Math.min(20, Math.max(1, draft.quantity + Number(button.dataset.pickQty)));
        renderDialog();
    }));
    dialog.querySelector('[data-pick-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => { if (event.target === dialog) { dialog.close(); } });
    document.getElementById('pick-form').addEventListener('submit', () => {
        draft.note = draft.note.trim();
        if (editIndex !== null) {
            lines[editIndex] = draft;
        } else {
            addLine(draft);
        }
        render();
    });

    /* ---------- Combo ---------- */
    const addLine = (line) => {
        const same = lines.find((existing) => sameChoice(existing, line));
        if (same) { same.quantity = Math.min(20, same.quantity + line.quantity); } else { lines.push(line); }
    };
    const comboLine = (combo) => ({ comboId: combo.id, choices: [], sizeId: null, toppingIds: [], options: {}, quantity: 1, note: '' });
    const openCombo = (line, index = null) => ComboPicker.open(combos.get(line.comboId), {
        choices: line.choices, quantity: line.quantity, note: line.note, button: index === null ? 'Thêm vào đơn' : 'Cập nhật', buttonClass: 'btn btn-primary',
    }, (picked) => {
        const next = { ...line, ...picked };
        if (index === null) { addLine(next); } else { lines[index] = next; }
        render();
    });

    /* ---------- Cart ---------- */
    const render = () => {
        linesBox.querySelectorAll('.cart-line').forEach((element) => element.remove());
        emptyText.classList.toggle('d-none', lines.length > 0);
        lines.forEach((line, index) => {
            const product = line.comboId ? { ...combos.get(line.comboId), icon: '🎁', sizes: [] } : catalog.get(line.productId);
            const size = product.sizes.find((item) => item.id === line.sizeId);
            const row = el('div', 'cart-line');
            const thumb = el('span', 'dish-thumb dish-thumb-sm');
            if (product.image) { const img = el('img'); img.src = product.image; img.alt = ''; thumb.append(img); } else { thumb.textContent = product.icon || '☕'; }
            thumb.setAttribute('aria-hidden', 'true');
            row.append(thumb);
            const info = el('button', 'cart-line-info');
            info.type = 'button';
            info.title = 'Sửa món này';
            info.append(el('strong', '', product.name + (size ? ' · ' + size.name : '')));
            const detail = describe(line);
            if (detail) { info.append(el('span', 'cart-line-detail', detail)); }
            if (line.note) { info.append(el('span', 'cart-line-note', '✎ ' + line.note)); }
            info.addEventListener('click', () => (line.comboId ? openCombo : openDialog)(line, index));
            const side = el('div', 'cart-line-side');
            side.append(el('span', 'cart-line-price', formatMoney(unitPrice(line) * line.quantity)));
            const qty = el('div', 'cart-qty');
            const minus = el('button', '', line.quantity === 1 ? '' : '−');
            minus.type = 'button';
            minus.setAttribute('aria-label', line.quantity === 1 ? 'Bỏ món' : 'Giảm');
            if (line.quantity === 1) { minus.innerHTML = '<i class="bi bi-trash3"></i>'; minus.classList.add('is-remove'); }
            minus.addEventListener('click', () => { if (line.quantity === 1) { lines.splice(index, 1); } else { line.quantity -= 1; } render(); });
            const plus = el('button', '', '+');
            plus.type = 'button';
            plus.setAttribute('aria-label', 'Tăng');
            plus.addEventListener('click', () => { line.quantity = Math.min(20, line.quantity + 1); render(); });
            qty.append(minus, el('span', '', String(line.quantity)), plus);
            side.append(qty);
            row.append(info, side);
            linesBox.append(row);
        });
        const count = lines.reduce((sum, line) => sum + line.quantity, 0);
        const subtotal = lines.reduce((sum, line) => sum + unitPrice(line) * line.quantity, 0);
        const total = formatMoney(subtotal);
        document.getElementById('cart-count').textContent = count + ' món';
        document.getElementById('cart-total').textContent = total;
        document.getElementById('mobile-count').textContent = count + ' món';
        document.getElementById('mobile-total').textContent = total;
        if (zoneSelect) {
            const zone = zoneSelect.selectedOptions[0]?.dataset || {};
            const isFree = Number(zone.freeFrom || 0) > 0 && subtotal >= Number(zone.freeFrom);
            const fee = isFree ? 0 : Number(zone.fee || 0) + (surchargeBox?.checked ? Number(zone.surcharge || 0) : 0);
            document.getElementById('delivery-fee').textContent = isFree ? 'Miễn phí' : formatMoney(fee);
            document.getElementById('delivery-total').textContent = formatMoney(subtotal + fee);
        }
        document.getElementById('pos-mobile-bar').hidden = count === 0;
        document.getElementById('cart-clear').hidden = count === 0;
        submitButton.disabled = lines.length === 0;
        const perProduct = {};
        lines.forEach((line) => { const key = line.comboId ? 'combo-' + line.comboId : line.productId; perProduct[key] = (perProduct[key] || 0) + line.quantity; });
        document.querySelectorAll('#product-list .pos-tile').forEach((tile) => {
            const badge = tile.querySelector('[data-tile-count]');
            const quantity = perProduct[tile.dataset.comboId ? 'combo-' + tile.dataset.comboId : tile.dataset.productId] || 0;
            badge.hidden = quantity === 0;
            badge.textContent = quantity;
            tile.classList.toggle('is-picked', quantity > 0);
        });
    };

    const freshLine = (product) => ({
        productId: product.id, sizeId: product.sizes.length ? product.sizes[0].id : null, toppingIds: [], quantity: 1, note: '',
        options: Object.fromEntries((product.options || []).map((group) => [group.id, (group.values.find((value) => value.is_default) || group.values[0]).id])),
    });
    const bump = (tile) => { tile.classList.remove('is-bump'); void tile.offsetWidth; tile.classList.add('is-bump'); };
    document.querySelectorAll('[data-add-product]').forEach((button) => button.addEventListener('click', () => openDialog(freshLine(catalog.get(Number(button.dataset.addProduct))))));
    document.querySelectorAll('[data-quick-add]').forEach((button) => button.addEventListener('click', () => {
        const product = catalog.get(Number(button.dataset.quickAdd));
        if (button.dataset.simple !== '1') { openDialog(freshLine(product)); return; }
        addLine(freshLine(product));
        render();
        bump(button.closest('.pos-tile'));
    }));
    document.querySelectorAll('[data-add-combo]').forEach((button) => button.addEventListener('click', () => openCombo(comboLine(combos.get(Number(button.dataset.addCombo))))));
    document.querySelectorAll('[data-quick-combo]').forEach((button) => button.addEventListener('click', () => {
        const combo = combos.get(Number(button.dataset.quickCombo));
        if (combo.groups.length) { openCombo(comboLine(combo)); return; }
        addLine(comboLine(combo));
        render();
        bump(button.closest('.pos-tile'));
    }));
    document.getElementById('cart-clear').addEventListener('click', () => {
        if (confirm('Xóa hết món đang chọn?')) { lines = []; render(); }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === '/' && ! ['INPUT', 'TEXTAREA'].includes(document.activeElement?.tagName) && ! dialog.open) { event.preventDefault(); document.getElementById('product-search').focus(); }
    });

    zoneSelect?.addEventListener('change', render);
    surchargeBox?.addEventListener('change', render);

    let activeCategory = '';
    const applyFilter = () => {
        const normalize = (value) => value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');
        const query = normalize(document.getElementById('product-search').value.trim());
        let shown = 0;
        document.querySelectorAll('#product-list [data-section]').forEach((section) => {
            let sectionShown = 0;
            section.querySelectorAll('.pos-tile').forEach((row) => {
                const visible = (!activeCategory || row.dataset.category === activeCategory) && (!query || normalize(row.dataset.name).includes(query) || String(row.dataset.productId) === query);
                row.classList.toggle('d-none', !visible);
                sectionShown += visible ? 1 : 0;
            });
            section.classList.toggle('d-none', sectionShown === 0);
            shown += sectionShown;
        });
        document.getElementById('product-empty').classList.toggle('d-none', shown > 0);
    };
    document.getElementById('product-search').addEventListener('input', applyFilter);
    document.querySelectorAll('#category-filter [data-category]').forEach((button) => button.addEventListener('click', () => {
        activeCategory = button.dataset.category;
        document.querySelectorAll('#category-filter [data-category]').forEach((other) => other.classList.toggle('is-active', other === button));
        applyFilter();
    }));

    document.getElementById('counter-order-form').addEventListener('submit', (event) => {
        if (!lines.length) { event.preventDefault(); return; }
        const hidden = document.getElementById('cart-hidden-inputs');
        hidden.innerHTML = '';
        const add = (name, value) => { const input = document.createElement('input'); input.type = 'hidden'; input.name = name; input.value = value; hidden.append(input); };
        lines.forEach((line, index) => {
            if (line.comboId) {
                add(`items[${index}][combo_id]`, line.comboId);
                line.choices.forEach((choice) => add(`items[${index}][combo_choices][]`, choice));
            } else {
                add(`items[${index}][product_id]`, line.productId);
            }
            add(`items[${index}][quantity]`, line.quantity);
            if (line.sizeId) add(`items[${index}][size_id]`, line.sizeId);
            line.toppingIds.forEach((toppingId) => add(`items[${index}][topping_ids][]`, toppingId));
            Object.values(line.options || {}).forEach((valueId) => add(`items[${index}][option_value_ids][]`, valueId));
            if (line.note.trim()) add(`items[${index}][note]`, line.note.trim());
        });
        sessionStorage.setItem(storageKey, JSON.stringify(lines));
        submitButton.disabled = true;
    });

    document.getElementById('save-draft').addEventListener('click', async () => {
        const button = document.getElementById('save-draft');
        const status = document.getElementById('draft-status');
        button.disabled = true;
        try {
            const response = await fetch(@json(route('staff.pos.draft')), {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('[name=_token]').value},
                body: JSON.stringify({cart_key: @json($cartKey), lines, request_key: document.querySelector('[name=request_key]').value}),
            });
            if (!response.ok) throw new Error('Không lưu được đơn nháp. Kiểm tra món và thử lại.');
            status.textContent = lines.length ? 'Đã lưu đơn nháp. Mở lại màn gọi món này để tiếp tục.' : 'Đã xóa đơn nháp.';
        } catch (error) {
            status.textContent = error.message;
        } finally { button.disabled = false; }
    });
    render();
})();
</script>
@endif
@endsection
