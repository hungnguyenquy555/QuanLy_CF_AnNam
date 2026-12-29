@extends('layouts.cafe')
@section('title', 'Giỏ hàng · '.$table->name.' · '.$shop['shop_name'])
@section('content')
@include('guest.partials.header', ['back' => route('qr.menu', $table->qr_token)])
<main class="g-main">
    @include('guest.partials.notices')
    @if($table->is_demo)
        <div class="g-notice demo"><strong>Trải nghiệm mẫu</strong><span>Đơn thử vẫn vào màn hình quầy nhưng không tính vào báo cáo.</span></div>
    @endif
    <div class="g-progress" aria-label="Bước 2 trên 3"><span>Chọn món</span><i class="on"></i><b>Kiểm tra giỏ</b><i></i><span>Chờ xác nhận</span></div>
    <h1 class="g-page-title">Kiểm tra giỏ hàng</h1>
    <p class="g-page-sub">Xem lại món, thêm ghi chú rồi gửi cho quán. Bạn thanh toán sau khi dùng món.</p>

    <div id="cart-items"></div>
    <a class="g-link-add" id="add-more" href="{{ route('qr.menu', $table->qr_token) }}">@include('guest.partials.icon', ['name' => 'plus']) Thêm món khác</a>

    <div id="cart-empty" class="g-empty" hidden>
        <div class="g-empty-icon">🛒</div>
        <strong>Giỏ hàng đang trống</strong>
        <span>Hãy chọn vài món ngon từ menu nhé.</span>
        <p><a class="g-btn" href="{{ route('qr.menu', $table->qr_token) }}">Xem menu</a></p>
    </div>

    <form id="checkout-form" method="post" action="/qr/{{ $table->qr_token }}/order">
        @csrf
        <input type="hidden" name="request_key" id="request-key">
        <div id="order-lines"></div>
        <div class="g-summary">
            <div class="g-summary-row"><span>Số món</span><span id="summary-count">0</span></div>
            <div class="g-summary-row total"><span>Tạm tính</span><span id="checkout-total">0 ₫</span></div>
            <p>Giá được quán kiểm tra lại khi xác nhận. Thanh toán tại quầy hoặc chuyển khoản sau khi dùng món.</p>
        </div>
        <div class="g-checkout-bar"><div><button class="g-btn block" type="submit" id="submit-order">@include('guest.partials.icon', ['name' => 'send']) Gửi món cho quán · <span id="submit-total">0 ₫</span></button></div></div>
    </form>
</main>
<script src="{{ asset('combo-picker.js') }}?v={{ filemtime(public_path('combo-picker.js')) }}"></script>
<script>
(() => {
    const storageKey = 'an-nam-cart:{{ $table->qr_token }}';
    const MAX_QTY = 20;
    const products = new Map(@json($products).map((product) => [String(product.id), product]));
    const sizes = @json($sizes);
    const toppings = @json($toppings);
    const options = @json($options);
    const combos = new Map(@json($combos).map((combo) => [String(combo.id), combo]));
    const money = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
    const readCart = () => { try { return JSON.parse(sessionStorage.getItem(storageKey) || '{}'); } catch { return {}; } };
    const writeCart = (cart) => sessionStorage.setItem(storageKey, JSON.stringify(cart));
    const el = (tag, className, text) => { const node = document.createElement(tag); if (className) { node.className = className; } if (text !== undefined) { node.textContent = text; } return node; };

    // Combos are kept as "combo:id:choice,choice", dishes as "id:size:toppings:options".
    function resolveCombo(key, line) {
        const [, id, choicePart] = key.split(':');
        const combo = combos.get(id), choices = (choicePart || '').split(',').filter(Boolean), quantity = Number(line.quantity);
        if (! combo || ! Number.isInteger(quantity) || quantity < 1 || quantity > MAX_QTY || ! ComboPicker.fits(combo, choices)) { return null; }
        return { combo, choices, product: combo, size: null, quantity, selectedToppings: [], selectedOptions: ComboPicker.dishes(combo, choices).map((name) => ({ name })), unitPrice: ComboPicker.price(combo, choices) };
    }

    function resolve(key, line) {
        if (key.startsWith('combo:')) { return resolveCombo(key, line); }
        const [id, sizeId, toppingPart, optionPart] = key.split(':');
        const product = products.get(id);
        const productSizes = sizes[id] || [];
        const size = sizeId ? productSizes.find((item) => String(item.id) === sizeId) : null;
        const quantity = Number(line.quantity);
        const selectedToppings = (toppingPart || '').split(',').filter(Boolean).map((toppingId) => (toppings[id] || []).find((item) => String(item.id) === toppingId));
        const groups = options[id] || [];
        const selectedOptions = (optionPart || '').split(',').filter(Boolean).map((optionId) => {
            for (const group of groups) { const value = group.values.find((item) => String(item.id) === optionId); if (value) { return { group: group.id, id: value.id, name: value.name }; } }
            return null;
        });
        if (! product || ! Number.isInteger(quantity) || quantity < 1 || quantity > MAX_QTY) { return null; }
        if ((sizeId && ! size) || (! sizeId && productSizes.length) || selectedToppings.some((item) => ! item)) { return null; }
        if (selectedOptions.some((item) => ! item) || new Set(selectedOptions.map((item) => item.group)).size !== selectedOptions.length) { return null; }
        const unitPrice = Number(size ? size.price : product.price) + selectedToppings.reduce((sum, item) => sum + Number(item.price), 0);
        return { id, product, size, quantity, selectedToppings, selectedOptions, unitPrice };
    }

    function changeQuantity(key, delta) {
        const cart = readCart();
        const next = Number(cart[key]?.quantity || 0) + delta;
        if (next <= 0) { delete cart[key]; } else if (next <= MAX_QTY) { cart[key].quantity = next; }
        writeCart(cart); render();
    }

    function render() {
        const cart = readCart(), container = document.getElementById('cart-items');
        container.replaceChildren();
        let total = 0, count = 0, changed = false;
        for (const [key, line] of Object.entries(cart)) {
            const resolved = resolve(key, line);
            if (! resolved) { delete cart[key]; changed = true; continue; }
            const { combo, product, size, quantity, selectedToppings, selectedOptions, unitPrice } = resolved;
            count += quantity; total += unitPrice * quantity;

            const row = el('article', 'g-cart-line');
            const thumb = el('span', 'g-thumb');
            if (product.image) { const img = el('img'); img.src = product.image; img.alt = ''; img.loading = 'lazy'; thumb.append(img); } else { thumb.append(el('span', 'g-thumb-fallback', combo ? '🎁' : '☕')); }
            const info = el('div', 'g-cart-info');
            info.append(el('strong', '', product.name + (size ? ' · Size ' + size.name : '')));
            if (selectedOptions.length) { info.append(el('span', 'g-meta', selectedOptions.map((item) => item.name).join(' · '))); }
            if (selectedToppings.length) { info.append(el('span', 'g-meta', '+ ' + selectedToppings.map((item) => item.name).join(', '))); }
            info.append(el('span', 'g-meta', money(unitPrice) + ' / phần'));
            const note = el('input'); note.type = 'text'; note.maxLength = 300; note.placeholder = '✎ Ghi chú: ít ngọt, nhiều đá…'; note.value = line.note || '';
            note.setAttribute('aria-label', 'Ghi chú cho ' + product.name);
            note.addEventListener('input', () => { const current = readCart(); if (current[key]) { current[key].note = note.value; writeCart(current); } });
            info.append(note);
            const bottom = el('div', 'g-cart-bottom');
            const stepper = el('div', 'g-stepper'); stepper.setAttribute('role', 'group'); stepper.setAttribute('aria-label', 'Số lượng ' + product.name);
            const minus = el('button', '', quantity === 1 ? '🗑' : '−'); minus.type = 'button'; minus.setAttribute('aria-label', quantity === 1 ? 'Bỏ ' + product.name : 'Giảm ' + product.name); minus.addEventListener('click', () => changeQuantity(key, -1));
            const plus = el('button', '', '+'); plus.type = 'button'; plus.disabled = quantity >= MAX_QTY; plus.setAttribute('aria-label', 'Tăng ' + product.name); plus.addEventListener('click', () => changeQuantity(key, 1));
            stepper.append(minus, el('span', '', String(quantity)), plus);
            bottom.append(stepper, el('span', 'g-line-total', money(unitPrice * quantity)));
            info.append(bottom);
            row.append(thumb, info);
            container.append(row);
        }
        if (changed) { writeCart(cart); }
        document.getElementById('cart-empty').hidden = count > 0;
        document.getElementById('checkout-form').hidden = count === 0;
        document.getElementById('add-more').hidden = count === 0;
        document.getElementById('summary-count').textContent = count;
        document.getElementById('checkout-total').textContent = money(total);
        document.getElementById('submit-total').textContent = money(total);
    }

    document.getElementById('checkout-form').addEventListener('submit', (event) => {
        const box = document.getElementById('order-lines');
        box.replaceChildren();
        let index = 0;
        const hidden = (name, value) => { const input = el('input'); input.type = 'hidden'; input.name = name; input.value = value; box.append(input); };
        for (const [key, line] of Object.entries(readCart())) {
            const resolved = resolve(key, line);
            if (! resolved) { continue; }
            if (resolved.combo) {
                hidden('items[' + index + '][combo_id]', resolved.combo.id);
                resolved.choices.forEach((choice, position) => hidden('items[' + index + '][combo_choices][' + position + ']', choice));
            } else {
                hidden('items[' + index + '][product_id]', resolved.id);
            }
            hidden('items[' + index + '][quantity]', line.quantity);
            hidden('items[' + index + '][note]', line.note || '');
            if (resolved.size) { hidden('items[' + index + '][size_id]', resolved.size.id); }
            resolved.selectedToppings.forEach((topping, position) => hidden('items[' + index + '][topping_ids][' + position + ']', topping.id));
            if (! resolved.combo) { resolved.selectedOptions.forEach((option, position) => hidden('items[' + index + '][option_value_ids][' + position + ']', option.id)); }
            index++;
        }
        if (! index) { event.preventDefault(); render(); return; }
        const requestKey = document.getElementById('request-key');
        if (! requestKey.value) { requestKey.value = crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16)); }
        document.getElementById('submit-order').disabled = true;
    });

    render();
})();
</script>
@endsection
