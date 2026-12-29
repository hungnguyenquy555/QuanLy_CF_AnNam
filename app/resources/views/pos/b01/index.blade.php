@extends('layouts.metis')
@section('title', 'Màn hình bán hàng POS · '.$shop['shop_name'])
@section('topbar', 'Bán hàng POS')

@section('content')
<x-page-header title="Màn hình bán hàng" subtitle="Chọn món, tùy chỉnh, gửi đến quầy pha chế. Giá luôn do máy chủ tính.">
    <a class="btn btn-outline-secondary" href="{{ route($usesOrderPage ? 'staff.floor' : 'b02.index') }}"><i class="bi bi-grid-3x3-gap me-1"></i> Sơ đồ bàn</a>
    @if($usesOrderPage)<a class="btn btn-outline-secondary" href="{{ route('staff.orders') }}"><i class="bi bi-receipt me-1"></i> Đơn &amp; thanh toán</a>@endif
</x-page-header>

@unless($shiftOpen)
    <div class="alert alert-warning py-2">Chưa mở ca bán hàng. Bạn vẫn gửi món được, nhưng cần mở ca trước khi thu tiền.</div>
@endunless

<div id="pos-error" class="alert alert-danger py-2 d-none" role="alert"></div>
<div id="pos-ok" class="alert alert-success py-2 d-none" role="status"></div>

<div class="row g-3" id="pos-root">
    <div class="col-lg-8">
        <div class="card mb-3">
            <div class="card-body py-2">
                <div class="row g-2 align-items-center">
                    <div class="col-md-5">
                        <input class="form-control" id="pos-search" type="search" placeholder="Tìm món theo tên hoặc mã" aria-label="Tìm món">
                    </div>
                    <div class="col-md-7 d-flex flex-wrap gap-1" id="pos-categories">
                        <button type="button" class="btn btn-sm btn-primary" data-category="">Tất cả</button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-category="combo" id="pos-combo-filter" @if(count($combos) === 0) hidden @endif>🎁 Combo</button>
                        @foreach($categories as $category)
                            <button type="button" class="btn btn-sm btn-outline-primary" data-category="{{ $category['id'] }}">{{ $category['icon'] }} {{ $category['name'] }} ({{ $category['count'] }})</button>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header py-2">Bán chạy
                @if($bestSellers['source'] === 'statistics')<small class="text-muted">· theo thống kê 30 ngày</small>
                @elseif($bestSellers['source'] === 'configured')<small class="text-muted">· món nổi bật theo cấu hình</small>@endif
            </div>
            <div class="card-body py-2 d-flex flex-wrap gap-2" id="pos-best">
                @forelse($bestSellers['products'] as $product)
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-pick="{{ $product['id'] }}">{{ $product['name'] }}</button>
                @empty
                    <span class="text-muted small">Chưa có dữ liệu</span>
                @endforelse
            </div>
        </div>

        <div class="row g-2 mb-2" id="pos-combos" aria-label="Combo"></div>
        <div class="row g-2" id="pos-products"></div>
        <p class="text-muted" id="pos-products-empty" hidden>Chưa có dữ liệu món phù hợp.</p>
    </div>

    <div class="col-lg-4">
        <div class="card position-sticky" style="top: 1rem">
            <div class="card-header py-2 d-flex justify-content-between"><span>Đơn đang tạo</span><small class="text-muted" id="pos-draft-code"></small></div>
            <div class="card-body">
                <div class="mb-2">
                    <label class="form-label small mb-1" for="pos-channel">Hình thức bán</label>
                    <select class="form-select form-select-sm" id="pos-channel">
                        @foreach($channels as $channel)
                            <option value="{{ $channel['code'] }}">{{ $channel['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-2" id="pos-table-wrap">
                    <label class="form-label small mb-1" for="pos-table">Bàn phục vụ</label>
                    <select class="form-select form-select-sm" id="pos-table">
                        <option value="">Chọn bàn</option>
                        @forelse($tables as $table)
                            <option value="{{ $table['id'] }}">{{ $table['name'] }}@if($table['area']) · {{ $table['area'] }}@endif · {{ $table['status'] === 'serving' ? 'đang phục vụ' : 'trống' }}</option>
                        @empty
                            <option value="" disabled>Chưa có bàn hoạt động</option>
                        @endforelse
                    </select>
                </div>
                <div id="pos-delivery-wrap" hidden>
                    <select class="form-select form-select-sm mb-1" id="pos-zone" aria-label="Khu vực giao">
                        <option value="">Chọn khu vực giao</option>
                        @foreach($deliveryZones as $zone)
                            <option value="{{ $zone['id'] }}">{{ $zone['name'] }} (phí {{ number_format($zone['fee'], 0, ',', '.') }} ₫)</option>
                        @endforeach
                    </select>
                    <input class="form-control form-control-sm mb-1" id="pos-recipient" placeholder="Người nhận" maxlength="80">
                    <input class="form-control form-control-sm mb-1" id="pos-phone" placeholder="Số điện thoại" maxlength="25">
                    <input class="form-control form-control-sm mb-2" id="pos-address" placeholder="Địa chỉ giao" maxlength="255">
                </div>

                <ul class="list-group list-group-flush mb-2" id="pos-lines"></ul>
                <p class="text-muted small" id="pos-lines-empty">Chưa có món nào.</p>

                <dl class="row mb-2 small">
                    <dt class="col-7">Tạm tính</dt><dd class="col-5 text-end" id="pos-subtotal">0 ₫</dd>
                    <dt class="col-7">Phí giao hàng</dt><dd class="col-5 text-end" id="pos-delivery-fee">0 ₫</dd>
                    <dt class="col-7 fw-bold">Tổng cộng</dt><dd class="col-5 text-end fw-bold" id="pos-total">0 ₫</dd>
                </dl>
                <p class="text-muted small mb-2">{{ $usesOrderPage ? 'Thẻ thành viên và giảm giá' : 'Giảm giá' }} và mã voucher nhập ở bước thu tiền.</p>

                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary flex-fill" id="pos-save">Lưu nháp</button>
                    <button type="button" class="btn btn-primary flex-fill" id="pos-send">Gửi pha chế</button>
                </div>
                <div class="mt-2 d-none" id="pos-after"></div>
            </div>
        </div>
        @if(count($drafts))
            <div class="card mt-3">
                <div class="card-header py-2">Nháp của bạn</div>
                <ul class="list-group list-group-flush">
                    @foreach($drafts as $draft)
                        <li class="list-group-item d-flex justify-content-between align-items-center small">
                            <span>{{ $draft['code'] }} · {{ $draft['cart_key'] }} · {{ $draft['lines_count'] }} dòng</span>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-restore="{{ $draft['cart_key'] }}">Mở</button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</div>

<dialog id="pos-dialog" class="border rounded p-3" style="max-width: 420px; width: 95%">
    <form method="dialog" id="pos-dialog-form">
        <h2 class="h6" id="pos-dialog-title"></h2>
        <div id="pos-dialog-body"></div>
        <label class="form-label small mt-2 mb-1" for="pos-dialog-qty">Số lượng</label>
        <input class="form-control form-control-sm mb-2" id="pos-dialog-qty" type="number" min="1" max="99" value="1">
        <label class="form-label small mb-1" for="pos-dialog-note">Ghi chú pha chế</label>
        <input class="form-control form-control-sm mb-3" id="pos-dialog-note" maxlength="300" placeholder="Ví dụ: ít ngọt, không ống hút">
        <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="pos-dialog-cancel">Hủy</button>
            <button type="submit" class="btn btn-sm btn-primary" value="ok">Thêm vào đơn</button>
        </div>
    </form>
</dialog>
@endsection

@push('scripts')
<script src="{{ asset('combo-picker.js') }}?v={{ filemtime(public_path('combo-picker.js')) }}"></script>
<script>
(() => {
    const routes = {
        products: @json(route('b01.products')),
        detail: (id) => @json(url('/pos/b01/products')) + '/' + id,
        price: @json(route('b01.price')),
        save: @json(route('b01.drafts.save')),
        draft: (key) => @json(url('/pos/b01/drafts')) + '/' + key,
        send: @json(route('b01.send')),
        order: (id) => @json(url($usesOrderPage ? '/staff/orders' : '/pos/b04/orders')) + '/' + id,
    };
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const money = (n) => new Intl.NumberFormat('vi-VN').format(n) + ' ₫';
    // crypto.randomUUID only exists on https and localhost; the POS machine opens the shop's LAN address over http.
    const uuid = () => crypto.randomUUID ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
    const state = { lines: [], category: '', q: '', requestKey: uuid(), products: @json($products), combos: @json($combos) };
    const $ = (id) => document.getElementById(id);

    const api = async (url, method = 'GET', body = null) => {
        const response = await fetch(url, {
            method, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: body ? JSON.stringify(body) : null,
        });
        const json = await response.json().catch(() => ({}));
        if (!response.ok) { throw new Error(json.message || 'Không thực hiện được thao tác.'); }
        return json;
    };
    const showError = (message) => { $('pos-error').textContent = message; $('pos-error').classList.toggle('d-none', !message); };
    const showOk = (message) => { $('pos-ok').textContent = message; $('pos-ok').classList.toggle('d-none', !message); };
    const cartKey = () => $('pos-channel').value === 'dine_in' ? ($('pos-table').value ? 'table-' + $('pos-table').value : 'dine_in') : $('pos-channel').value;
    const tableId = () => $('pos-channel').value === 'dine_in' && $('pos-table').value ? Number($('pos-table').value) : null;

    const plain = (value) => value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');
    // Combos show with "Tất cả" and under their own button; a search looks at the combo's name and its dishes.
    const renderCombos = () => {
        const box = $('pos-combos');
        box.innerHTML = '';
        const shown = state.category && state.category !== 'combo' ? [] : state.combos.filter((combo) => plain(combo.name + ' ' + combo.summary).includes(plain(state.q)));
        shown.forEach((combo) => {
            const col = document.createElement('div');
            col.className = 'col-12 col-md-6 col-xl-4';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-outline-primary w-100 text-start h-100';
            btn.dataset.combo = combo.id;
            const name = document.createElement('div'); name.className = 'fw-semibold'; name.textContent = '🎁 ' + combo.name;
            const price = document.createElement('div'); price.className = 'small'; price.textContent = money(combo.price);
            const dishes = document.createElement('div'); dishes.className = 'small'; dishes.textContent = combo.summary;
            btn.append(name, price, dishes);
            col.append(btn);
            box.append(col);
        });
        $('pos-combo-filter').hidden = state.combos.length === 0;
        return shown.length;
    };

    const renderProducts = () => {
        const comboCount = renderCombos();
        const products = state.category === 'combo' ? [] : state.products;
        const box = $('pos-products');
        box.innerHTML = '';
        products.forEach((product) => {
            const col = document.createElement('div');
            col.className = 'col-6 col-md-4 col-xl-3';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn w-100 text-start h-100 ' + (product.sold_out ? 'btn-outline-secondary disabled' : 'btn-outline-primary');
            btn.disabled = product.sold_out;
            btn.dataset.pick = product.id;
            const name = document.createElement('div'); name.className = 'fw-semibold'; name.textContent = product.name;
            const price = document.createElement('div'); price.className = 'small';
            price.textContent = product.sold_out ? (product.sold_out_reason || 'Hết món') : ((product.from_price ? 'Từ ' : '') + money(product.price));
            btn.append(name, price);
            col.append(btn);
            box.append(col);
        });
        $('pos-products-empty').hidden = products.length + comboCount > 0;
    };

    const loadProducts = async () => {
        const params = new URLSearchParams({ channel: $('pos-channel').value });
        if (state.category && state.category !== 'combo') { params.set('category_id', state.category); }
        if (state.q) { params.set('q', state.q); }
        if (tableId()) { params.set('table_id', tableId()); }
        const result = await api(routes.products + '?' + params);
        state.products = result.products;
        state.combos = result.combos;
        renderProducts();
    };

    const payload = () => ({
        channel: $('pos-channel').value, table_id: tableId(), delivery_zone_id: $('pos-zone').value || null,
        lines: state.lines.map(({ product_id, size_id, topping_ids, option_value_ids, combo_id, combo_choices, quantity, note }) => (combo_id
            ? { combo_id, combo_choices, quantity, note }
            : { product_id, size_id, topping_ids, option_value_ids, quantity, note })),
    });

    const renderTotals = (priced) => {
        const list = $('pos-lines');
        list.innerHTML = '';
        (priced?.lines || []).forEach((line, index) => {
            const li = document.createElement('li');
            li.className = 'list-group-item px-0 small';
            const extras = [line.size, ...line.options.map((o) => o.value), ...line.toppings.map((t) => '+' + t.name)].filter(Boolean).join(' · ');
            const title = document.createElement('div'); title.className = 'd-flex justify-content-between';
            const label = document.createElement('span'); label.textContent = line.quantity + ' × ' + line.name;
            const amount = document.createElement('span'); amount.textContent = money(line.line_total);
            title.append(label, amount);
            li.append(title);
            if (extras) { const e = document.createElement('div'); e.className = 'text-muted'; e.textContent = extras; li.append(e); }
            if (line.note) { const n = document.createElement('div'); n.className = 'text-muted fst-italic'; n.textContent = 'Ghi chú: ' + line.note; li.append(n); }
            const ctl = document.createElement('div'); ctl.className = 'd-flex gap-1 mt-1';
            [['−', -1], ['+', 1]].forEach(([text, delta]) => {
                const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-secondary py-0'; b.textContent = text;
                b.addEventListener('click', () => changeQty(index, delta)); ctl.append(b);
            });
            const del = document.createElement('button'); del.type = 'button'; del.className = 'btn btn-sm btn-outline-danger py-0'; del.textContent = 'Xóa';
            del.addEventListener('click', () => changeQty(index, -999)); ctl.append(del);
            li.append(ctl);
            list.append(li);
        });
        $('pos-lines-empty').hidden = state.lines.length > 0;
        $('pos-subtotal').textContent = money(priced?.subtotal || 0);
        $('pos-delivery-fee').textContent = money(priced?.delivery_fee || 0);
        $('pos-total').textContent = money(priced?.total || 0);
    };

    const reprice = async () => {
        showError('');
        if (state.lines.length === 0) { renderTotals(null); return; }
        try {
            const priced = await api(routes.price, 'POST', payload());
            // Dòng hiển thị theo thứ tự đã gộp ở máy chủ.
            state.lines = priced.lines.map((l) => l.input);
            renderTotals(priced);
        } catch (error) { showError(error.message); }
    };

    const changeQty = (index, delta) => {
        const line = state.lines[index];
        if (!line) { return; }
        line.quantity += delta;
        if (line.quantity <= 0) { state.lines.splice(index, 1); } else { line.quantity = Math.min(line.quantity, 99); }
        reprice();
    };

    const addLine = (line) => { state.lines.push(line); reprice(); };

    const openCombo = (comboId) => {
        const combo = state.combos.find((item) => item.id === Number(comboId));
        if (!combo) { return; }
        showError('');
        ComboPicker.open(combo, { max: 20, buttonClass: 'btn btn-primary' }, ({ choices, quantity, note }) => addLine({ combo_id: combo.id, combo_choices: choices, quantity, note: note || null }));
    };

    const openPicker = async (productId) => {
        showError('');
        try {
            const detail = await api(routes.detail(productId) + '?channel=' + $('pos-channel').value + (tableId() ? '&table_id=' + tableId() : ''));
            const needsDialog = detail.sizes.length > 0 || detail.toppings.length > 0 || detail.option_groups.length > 0;
            if (!needsDialog) { addLine({ product_id: detail.id, size_id: null, topping_ids: [], option_value_ids: [], quantity: 1, note: null }); return; }
            $('pos-dialog-title').textContent = detail.name;
            const body = $('pos-dialog-body');
            body.innerHTML = '';
            const makeGroup = (title, type, name, items, checkedFn) => {
                const wrap = document.createElement('fieldset'); wrap.className = 'mb-2';
                const legend = document.createElement('legend'); legend.className = 'small fw-semibold mb-1'; legend.textContent = title; wrap.append(legend);
                items.forEach((item) => {
                    const label = document.createElement('label'); label.className = 'me-3 small';
                    const input = document.createElement('input'); input.type = type; input.name = name; input.value = item.id; input.checked = checkedFn(item); input.className = 'me-1';
                    label.append(input, document.createTextNode(item.name + (item.price ? ' (+' + money(item.price) + ')' : item.price_delta ? ' (+' + money(item.price_delta) + ')' : '')));
                    wrap.append(label);
                });
                body.append(wrap);
            };
            if (detail.sizes.length) { makeGroup('Size', 'radio', 'size', detail.sizes.map((s) => ({ ...s, name: s.name + ' – ' + money(s.price), price: 0 })), (s, i) => s === detail.sizes[0] || false); body.querySelector('input[name=size]').checked = true; }
            detail.option_groups.forEach((group) => makeGroup(group.name, 'radio', 'opt-' + group.id, group.values, (v) => v.is_default));
            if (detail.toppings.length) { makeGroup('Topping', 'checkbox', 'topping', detail.toppings, () => false); }
            $('pos-dialog-qty').value = 1; $('pos-dialog-note').value = '';
            const dialog = $('pos-dialog');
            dialog.returnValue = '';
            dialog.onclose = () => {
                if (dialog.returnValue !== 'ok') { return; }
                const size = body.querySelector('input[name=size]:checked');
                addLine({
                    product_id: detail.id, size_id: size ? Number(size.value) : null,
                    topping_ids: [...body.querySelectorAll('input[name=topping]:checked')].map((i) => Number(i.value)),
                    option_value_ids: [...body.querySelectorAll('input[type=radio]:checked')].filter((i) => i.name.startsWith('opt-')).map((i) => Number(i.value)),
                    quantity: Math.max(1, Math.min(99, Number($('pos-dialog-qty').value) || 1)),
                    note: $('pos-dialog-note').value.trim() || null,
                });
            };
            dialog.showModal();
        } catch (error) { showError(error.message); }
    };

    document.addEventListener('click', (event) => {
        const pick = event.target.closest('[data-pick]');
        if (pick) { openPicker(pick.dataset.pick); return; }
        const combo = event.target.closest('[data-combo]');
        if (combo) { openCombo(combo.dataset.combo); return; }
        const cat = event.target.closest('[data-category]');
        if (cat) {
            state.category = cat.dataset.category;
            document.querySelectorAll('#pos-categories button').forEach((b) => { b.className = 'btn btn-sm ' + (b === cat ? 'btn-primary' : 'btn-outline-primary'); });
            loadProducts(); // Đổi nhóm không động đến state.lines nên đơn nháp được giữ nguyên.
            return;
        }
        const restore = event.target.closest('[data-restore]');
        if (restore) { restoreDraft(restore.dataset.restore); }
    });
    $('pos-dialog-cancel').addEventListener('click', () => $('pos-dialog').close('cancel'));
    let searchTimer;
    $('pos-search').addEventListener('input', (event) => { clearTimeout(searchTimer); searchTimer = setTimeout(() => { state.q = event.target.value.trim(); loadProducts(); }, 250); });

    const syncChannel = () => {
        const channel = $('pos-channel').value;
        $('pos-table-wrap').hidden = channel !== 'dine_in';
        $('pos-delivery-wrap').hidden = channel !== 'delivery';
        loadProducts(); reprice();
    };
    $('pos-channel').addEventListener('change', syncChannel);
    $('pos-table').addEventListener('change', () => { loadProducts(); });
    $('pos-zone').addEventListener('change', reprice);

    const restoreDraft = async (key) => {
        try {
            const { draft } = await api(routes.draft(key));
            if (!draft) { showError('Nháp không còn (đã gửi hoặc đã xóa).'); return; }
            state.lines = draft.lines; state.requestKey = draft.request_key;
            $('pos-draft-code').textContent = draft.code;
            if (key.startsWith('table-')) { $('pos-channel').value = 'dine_in'; $('pos-table').value = key.replace('table-', ''); } else if (key !== 'dine_in') { $('pos-channel').value = key; }
            syncChannel();
        } catch (error) { showError(error.message); }
    };

    $('pos-save').addEventListener('click', async () => {
        try {
            const result = await api(routes.save, 'POST', { cart_key: cartKey(), request_key: state.requestKey, lines: payload().lines });
            if (result.already_sent) { showError('Nháp này đã được gửi pha chế.'); return; }
            $('pos-draft-code').textContent = result.code || '';
            showOk(result.cleared ? 'Đã xóa nháp.' : 'Đã lưu nháp ' + result.code + '.');
        } catch (error) { showError(error.message); }
    });

    $('pos-send').addEventListener('click', async () => {
        showError(''); showOk('');
        const button = $('pos-send'); button.disabled = true;
        const body = { ...payload(), request_key: state.requestKey, cart_key: cartKey(), delivery: null };
        delete body.delivery_zone_id;
        if (body.channel === 'delivery') { body.delivery = { zone_id: Number($('pos-zone').value) || null, recipient: $('pos-recipient').value, phone: $('pos-phone').value, address: $('pos-address').value }; }
        try {
            // Mất mạng rồi bấm lại: cùng request_key nên máy chủ chỉ tạo tối đa một đơn.
            const result = await api(routes.send, 'POST', body);
            showOk('Đã gửi đơn ' + (result.order_code || '#' + result.order_id) + ' đến quầy pha chế. Tổng tạm tính ' + money(result.payable) + '.');
            if (result.print_warning) { showError(result.print_warning); }
            const after = $('pos-after'); after.classList.remove('d-none'); after.innerHTML = '';
            const link = document.createElement('a'); link.className = 'btn btn-sm btn-outline-primary'; link.href = routes.order(result.order_id); link.textContent = 'Xem đơn & thanh toán';
            after.append(link);
            state.lines = []; state.requestKey = uuid(); $('pos-draft-code').textContent = '';
            renderTotals(null);
        } catch (error) { showError(error.message); } finally { button.disabled = false; }
    });

    renderProducts(); syncChannel();
})();
</script>
@endpush
