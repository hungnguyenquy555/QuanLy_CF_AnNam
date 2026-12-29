{{-- Website cart (SRS A04) and pickup checkout (A06.01–A06.10). The cart lives in this browser (SiteCart, 24 hours).
     Prices and availability are checked on the server before ordering, and again when the order is placed. --}}
@extends('layouts.site')
@php
    $slotOptions = collect($slots)->map(fn ($slot) => [
        'value' => $slot->format('Y-m-d H:i'),
        'label' => ($slot->isToday() ? 'Hôm nay' : $slot->format('d/m')).' '.$slot->format('H:i'),
    ])->values();
    $canOrder = $slotOptions->isNotEmpty();
    $ordersPaused = (string) $shop['online_order_enabled'] !== '1';
    $phoneHref = $shop['shop_phone'] ? \App\Support\Website::telHref($shop['shop_phone']) : null;
@endphp
@section('title', 'Giỏ hàng · '.$shop['shop_name'])
@section('description', 'Xem lại món đã chọn, chọn giờ đến lấy và gửi đơn mang đi tới '.$shop['shop_name'].'.')

@push('head')
<style>
    .s-cart-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; flex-wrap: wrap; }
    .s-cart-head h2, .s-cart-side h2 { margin: 0 0 8px; font-size: 1.25rem; }
    .s-check-status { margin: 4px 0 8px; color: var(--s-muted); }
    .s-check-status.is-error { color: var(--s-red); font-weight: 600; }
    .s-check-status.is-ok { color: var(--s-green); }
    .s-check-actions { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 8px; }
    .s-line.with-thumb { grid-template-columns: 56px minmax(0, 1fr) auto; }
    .s-line-thumb { width: 56px; height: 56px; border-radius: 10px; object-fit: cover; background: #f1e7dc; }
    .s-line-price { text-align: right; white-space: nowrap; }
    .s-line-price strong { display: block; }
    .s-line.is-bad { background: #fff7f6; }
    .s-line.is-bad .s-line-price strong { color: var(--s-muted); text-decoration: line-through; }
    .s-line .s-line-changed { color: var(--s-caramel-dark); }
    .s-line .s-qty button { width: 34px; height: 34px; }
    .s-line .s-qty input { width: 42px; }
    .s-note-editor { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
    .s-note-editor input { flex: 1 1 220px; padding: 8px 10px; border: 1px solid #9c8b7a; border-radius: 8px; font: inherit; }
    .s-cart-foot { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin: 12px 0 0; }
    .s-cart-foot small, .s-total-note { color: var(--s-muted); }
    .s-total-note { margin: 8px 0 0; }
    .s-cart-side { display: grid; gap: 16px; }
    .s-cart-notice { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; background: #fff8ec; border: 1px solid #f0dcc0; border-radius: 12px; padding: 12px 16px; margin-bottom: 16px; }
    .s-cart-notice-actions { display: inline-flex; gap: 12px; }
    .s-linklike { background: none; border: 0; padding: 0; color: var(--s-caramel-dark); text-decoration: underline; cursor: pointer; font: inherit; font-weight: 600; }
    @media (max-width: 560px) {
        .s-line { grid-template-columns: minmax(0, 1fr); }
        .s-line.with-thumb { grid-template-columns: 44px minmax(0, 1fr); }
        .s-line-thumb { width: 44px; height: 44px; }
        .s-line-price { grid-column: -2; text-align: left; }
    }
</style>
@endpush

@section('content')
<section class="s-page-head">
    <div class="s-wrap">
        <h1>Giỏ hàng</h1>
        <p>Đặt trước, đến quán lấy món và thanh toán tại quầy.</p>
    </div>
</section>

<section class="s-section">
    <div class="s-wrap" id="cart-app" data-check-url="{{ route('site.cart.check') }}" data-product-url="{{ route('site.product', 999999999) }}">
        <noscript>
            <p class="s-notice error">Giỏ hàng cần bật JavaScript để hoạt động.@if($phoneHref) Bạn có thể <a href="{{ $phoneHref }}">gọi quán {{ $shop['shop_phone'] }}</a> để đặt món.@endif</p>
        </noscript>

        <div class="s-cart-notice" data-notice role="status" aria-live="polite" hidden>
            <span data-notice-text></span>
            <span class="s-cart-notice-actions" data-notice-actions></span>
        </div>

        <div class="s-empty" data-cart-empty hidden>
            <p><strong>Giỏ hàng đang trống.</strong></p>
            <p>Chọn món trong thực đơn rồi quay lại đây để đặt mang đi.</p>
            <p><a class="s-btn" href="{{ route('site.menu') }}">Xem thực đơn</a></p>
        </div>

        <div class="s-two" data-cart-filled hidden>
            <div class="s-panel">
                <div class="s-cart-head">
                    <h2>Món đã chọn</h2>
                    <a href="{{ route('site.menu') }}">+ Thêm món</a>
                </div>
                <p class="s-check-status" data-check-status role="status" aria-live="polite">Đang kiểm tra giá và tình trạng món…</p>
                <div class="s-check-actions">
                    <button class="s-btn light small" type="button" data-retry hidden>Thử lại</button>
                    <button class="s-btn danger small" type="button" data-drop-bad hidden>Xóa các món không đặt được</button>
                </div>
                <div data-lines></div>
                <div class="s-cart-foot">
                    <small>Giỏ hàng được lưu trên trình duyệt này trong 24 giờ.</small>
                    <button class="s-btn danger small" type="button" data-clear>Xóa toàn bộ giỏ hàng</button>
                </div>
            </div>

            <div class="s-cart-side">
                <div class="s-panel" aria-labelledby="cart-total-heading">
                    <h2 id="cart-total-heading">Tổng tiền</h2>
                    <div class="s-sum"><span>Tạm tính</span><span data-subtotal>—</span></div>
                    <div class="s-sum"><span>Giảm giá</span><span>Không có</span></div>
                    <div data-fees><div class="s-sum"><span>Phụ phí</span><span>Không có</span></div></div>
                    <div class="s-sum total"><span>Tổng cộng</span><span data-total>—</span></div>
                    <p class="s-total-note"><small>Giá được kiểm tra lại với quán khi gửi đơn. Số tiền cuối cùng là số quán xác nhận.</small></p>
                </div>

                @if($canOrder)
                <form class="s-panel s-form" id="checkout-form" method="post" action="{{ route('site.order.store') }}">
                    @csrf
                    <h2>Thông tin nhận món</h2>
                    <input type="hidden" name="request_key" data-request-key>
                    <input type="hidden" name="expected_total" data-expected-total>
                    <div data-item-inputs></div>
                    <div class="s-field">
                        <label for="order-name">Tên người nhận</label>
                        <input id="order-name" name="name" required maxlength="80" autocomplete="name" value="{{ old('name', $customer?->name) }}" @error('name') aria-invalid="true" @enderror>
                    </div>
                    <div class="s-field">
                        <label for="order-phone">Số điện thoại</label>
                        <input id="order-phone" name="phone" type="tel" inputmode="tel" required maxlength="20" pattern="\+?[0-9 .]{8,15}" title="8 đến 15 chữ số" autocomplete="tel" value="{{ old('phone', $customer?->phone) }}" aria-describedby="order-phone-help" @error('phone') aria-invalid="true" @enderror>
                        <small id="order-phone-help">Quán chỉ dùng số này để liên hệ về đơn.</small>
                    </div>
                    <div class="s-field">
                        <label for="order-pickup">Giờ đến lấy món</label>
                        <select id="order-pickup" name="pickup_at" required aria-describedby="order-pickup-help" @error('pickup_at') aria-invalid="true" @enderror>
                            @foreach($slotOptions as $slot)
                                <option value="{{ $slot['value'] }}" @selected(old('pickup_at') === $slot['value'])>{{ $slot['label'] }}</option>
                            @endforeach
                        </select>
                        <small id="order-pickup-help">Sớm nhất khoảng {{ (int) $shop['pickup_lead_minutes'] }} phút sau khi đặt, muộn nhất {{ $shop['close_time'] }}. Giờ lấy món được chốt khi quán xác nhận đơn.</small>
                    </div>
                    <div class="s-field">
                        <label for="order-voucher">Mã voucher (không bắt buộc)</label>
                        <input id="order-voucher" name="voucher_code" maxlength="40" value="{{ old('voucher_code') }}" placeholder="Ví dụ: GIAM10">
                    </div>
                    <fieldset class="s-choice-group">
                        <legend>Thanh toán khi nhận món</legend>
                        <label class="s-check"><input type="radio" name="pay_method" value="cash" @checked(old('pay_method', 'cash') === 'cash')> <span>Tiền mặt tại quầy</span></label>
                        <label class="s-check"><input type="radio" name="pay_method" value="transfer" @checked(old('pay_method') === 'transfer')> <span>Chuyển khoản tại quầy</span></label>
                    </fieldset>
                    <div class="s-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                    <p><small>Quán hiện chỉ nhận đơn <strong>mang đi</strong>: bạn đến quầy lấy món, chưa có giao hàng tận nơi. Đơn được nhận khi quán xác nhận, và bạn có thể hủy trước lúc đó. Xem <a href="{{ route('site.policy', 'thanh-toan-hoan-tien') }}">chính sách thanh toán và hoàn tiền</a>.</small></p>
                    @error('action')
                        <p class="s-notice error" data-submit-error>Chưa gửi được đơn: {{ $message }}</p>
                    @enderror
                    <button class="s-btn" type="submit" data-submit disabled><span data-submit-label>Gửi đơn</span><span data-submit-total></span></button>
                    <p data-submit-slow hidden><small>Đơn đang được gửi lâu hơn bình thường. Nếu trang chưa chuyển, bạn có thể bấm gửi lại: quán sẽ không nhận trùng đơn.</small></p>
                    @if(! $customer)
                        <p><small>Không cần tài khoản. <a href="{{ route('customer.login', ['next' => '/gio-hang']) }}">Đăng nhập</a> nếu bạn muốn lưu lịch sử đơn.</small></p>
                    @endif
                </form>
                @else
                <div class="s-panel" role="status">
                    <h2>Chưa nhận đơn trực tuyến</h2>
                    @if($ordersPaused)
                        <p>Quán đang tạm dừng nhận đặt món trên website.</p>
                    @else
                        <p>Hiện đã ngoài giờ nhận đơn mang đi trực tuyến. Quán nhận đơn trong giờ mở cửa ({{ $shop['open_time'] }} – {{ $shop['close_time'] }}).</p>
                    @endif
                    <p>Giỏ hàng vẫn được giữ trên trình duyệt này để bạn đặt khi quán nhận đơn.</p>
                    @if($phoneHref)
                        <p><a class="s-btn light" href="{{ $phoneHref }}">Gọi quán {{ $shop['shop_phone'] }}</a></p>
                    @endif
                </div>
                @endif
            </div>
        </div>
    </div>
</section>

@push('scripts')
<script src="{{ asset('site-cart.js') }}?v={{ filemtime(public_path('site-cart.js')) }}"></script>
<script>
(function () {
    var root = document.getElementById('cart-app');
    if (!root || !window.SiteCart) { return; }

    var STORAGE_KEY = 'an-nam-site-cart';
    var EDIT_KEY = 'an-nam-site-cart-edit';
    var MAX_LINES = 30;
    var MAX_QTY = 20;
    var RECHECK_AFTER_MS = 10 * 60 * 1000;
    var SLOW_SUBMIT_MS = 20 * 1000;
    var checkUrl = root.getAttribute('data-check-url');
    var productUrl = root.getAttribute('data-product-url');
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrf = csrfMeta ? csrfMeta.getAttribute('content') : '';
    var has = Object.prototype.hasOwnProperty;

    function find(selector) { return root.querySelector(selector); }
    var els = {
        notice: find('[data-notice]'),
        noticeText: find('[data-notice-text]'),
        noticeActions: find('[data-notice-actions]'),
        empty: find('[data-cart-empty]'),
        filled: find('[data-cart-filled]'),
        lines: find('[data-lines]'),
        status: find('[data-check-status]'),
        retry: find('[data-retry]'),
        dropBad: find('[data-drop-bad]'),
        subtotal: find('[data-subtotal]'),
        fees: find('[data-fees]'),
        total: find('[data-total]'),
        clear: find('[data-clear]')
    };
    var form = document.getElementById('checkout-form');
    var submit = form ? form.querySelector('[data-submit]') : null;
    var submitLabel = form ? form.querySelector('[data-submit-label]') : null;
    var submitTotal = form ? form.querySelector('[data-submit-total]') : null;
    var submitSlow = form ? form.querySelector('[data-submit-slow]') : null;
    var submitError = form ? form.querySelector('[data-submit-error]') : null;
    var requestKey = form ? form.querySelector('[data-request-key]') : null;

    var state = {
        cart: SiteCart.load(),
        results: {},
        fees: [],
        canOrder: !!form,
        checking: false,
        problem: null,
        checkedAt: 0,
        seq: 0,
        timer: null,
        noteOpen: null,
        noteDraft: null,
        notice: null,
        editing: null,
        submitting: false,
        submittedSignature: null,
        slowTimer: null,
        clearArmed: false,
        clearTimer: null
    };

    // ---- helpers -------------------------------------------------------------------------------------------
    function money(amount) { return SiteCart.money(Math.round(Number(amount) || 0)); }

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (name) {
            var value = attrs[name];
            if (name === 'text') { node.textContent = value; }
            else if (value === true) { node.setAttribute(name, ''); }
            else if (value !== null && value !== undefined && value !== false) { node.setAttribute(name, String(value)); }
        });
        (children || []).forEach(function (child) { if (child) { node.appendChild(child); } });
        return node;
    }

    function uuid() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') { return window.crypto.randomUUID(); }
        var bytes = new Uint8Array(16);
        if (window.crypto && window.crypto.getRandomValues) { window.crypto.getRandomValues(bytes); }
        else { for (var i = 0; i < 16; i++) { bytes[i] = Math.floor(Math.random() * 256); } }
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        var hex = Array.prototype.map.call(bytes, function (b) { return (b + 256).toString(16).slice(1); }).join('');
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }

    function clock(timestamp) {
        var date = new Date(timestamp);
        return ('0' + date.getHours()).slice(-2) + ':' + ('0' + date.getMinutes()).slice(-2);
    }

    function ids(value, max) {
        return (Array.isArray(value) ? value : []).map(function (v) { return parseInt(v, 10); })
            .filter(function (v) { return v > 0; }).slice(0, max);
    }

    function texts(value) {
        return (Array.isArray(value) ? value : []).filter(function (v) { return v !== null && v !== undefined && v !== ''; }).map(String);
    }

    // A clean copy of a stored line, or null when it cannot be ordered at all (for example a damaged entry).
    function normalize(raw) {
        if (!raw || typeof raw !== 'object') { return null; }
        var productId = parseInt(raw.product_id, 10);
        var comboId = parseInt(raw.combo_id, 10);
        if (!(productId > 0) && !(comboId > 0)) { return null; }
        var sizeId = parseInt(raw.size_id, 10);
        var line = {
            product_id: comboId > 0 ? null : productId,
            name: String(raw.name || 'Món').slice(0, 120),
            image: typeof raw.image === 'string' ? raw.image : null,
            size_id: sizeId > 0 ? sizeId : null,
            size_name: raw.size_name ? String(raw.size_name) : null,
            topping_ids: ids(raw.topping_ids, 5),
            topping_names: texts(raw.topping_names),
            option_value_ids: ids(raw.option_value_ids, 10),
            option_names: texts(raw.option_names),
            note: String(raw.note || '').trim().slice(0, 300),
            quantity: Math.max(1, Math.min(MAX_QTY, parseInt(raw.quantity, 10) || 1)),
            unit_price: Math.max(0, parseInt(raw.unit_price, 10) || 0)
        };
        if (comboId > 0) {
            line.combo_id = comboId;
            line.combo_choices = texts(raw.combo_choices).slice(0, 20);
        }
        line.key = SiteCart.lineKey(line);
        return line;
    }

    // Drop damaged lines and merge lines with the same choices, so each line in the list is unique.
    function sanitize() {
        var raw = Array.isArray(state.cart.items) ? state.cart.items : [];
        var clean = [];
        var byKey = {};
        raw.forEach(function (item) {
            var line = normalize(item);
            if (!line) { return; }
            if (has.call(byKey, line.key)) {
                byKey[line.key].quantity = Math.min(MAX_QTY, byKey[line.key].quantity + line.quantity);
                return;
            }
            byKey[line.key] = line;
            clean.push(line);
        });
        var changed = JSON.stringify(clean) !== JSON.stringify(raw);
        state.cart.items = clean;
        if (changed) { persist(); }
    }

    function persist() {
        if (state.cart.items.length) { SiteCart.save(state.cart); } else { SiteCart.clear(); }
        updateBadge();
    }

    function updateBadge() {
        var badge = document.querySelector('[data-cart-count]');
        if (!badge) { return; }
        var count = state.cart.items.reduce(function (sum, line) { return sum + line.quantity; }, 0);
        badge.textContent = String(count);
        badge.hidden = count === 0;
    }

    // What an order request would contain, to tell whether the cart changed since it was sent.
    function signature() {
        return JSON.stringify(state.cart.items.map(function (line) {
            return [line.combo_id || line.product_id, line.combo_choices || line.size_id, line.topping_ids, line.option_value_ids, line.quantity, line.note];
        }));
    }

    function findByKey(key, skipIndex) {
        for (var i = 0; i < state.cart.items.length; i++) {
            if (i !== skipIndex && state.cart.items[i].key === key) { return state.cart.items[i]; }
        }
        return null;
    }

    // ---- server check results (kept per line choice, so a quantity change needs no new request) --------------
    function resultFor(line) { return has.call(state.results, line.key) ? state.results[line.key] : null; }
    function allChecked() { return state.cart.items.every(function (line) { return resultFor(line) !== null; }); }
    function badLines() { return state.cart.items.filter(function (line) { var result = resultFor(line); return !!result && !result.ok; }); }
    function unitPrice(line) { var result = resultFor(line); return result && result.ok ? result.unit_price : line.unit_price; }

    function totals() {
        var subtotal = state.cart.items.reduce(function (sum, line) {
            var result = resultFor(line);
            return result && !result.ok ? sum : sum + unitPrice(line) * line.quantity;
        }, 0);
        var fees = state.fees.reduce(function (sum, fee) { return sum + (Number(fee && fee.amount) || 0); }, 0);
        return { subtotal: subtotal, fees: fees, total: subtotal + fees };
    }

    function ready() {
        var count = state.cart.items.length;
        return !!form && count > 0 && count <= MAX_LINES && !state.checking && !state.problem && !state.submitting
            && state.canOrder && allChecked() && badLines().length === 0;
    }

    function scheduleCheck(delay) {
        state.seq += 1;
        state.checking = true;
        state.problem = null;
        clearTimeout(state.timer);
        state.timer = setTimeout(runCheck, delay || 0);
    }

    function runCheck() {
        var seq = state.seq;
        var items = state.cart.items.slice();
        if (!items.length) { state.checking = false; render(); return; }
        if (items.length > MAX_LINES) { state.checking = false; state.problem = 'too-many'; render(); return; }
        var body = JSON.stringify({
            items: items.map(function (line) {
                if (line.combo_id) { return { combo_id: line.combo_id, combo_choices: line.combo_choices, quantity: line.quantity }; }
                return { product_id: line.product_id, size_id: line.size_id, topping_ids: line.topping_ids, option_value_ids: line.option_value_ids, quantity: line.quantity };
            })
        });
        fetch(checkUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        }).then(function (response) {
            if (response.status === 419) { throw new Error('expired'); }
            if (response.status === 429) { throw new Error('busy'); }
            if (!response.ok) { throw new Error('error'); }
            return response.json();
        }).then(function (data) {
            if (seq !== state.seq) { return; }
            if (!data || !Array.isArray(data.lines)) { throw new Error('error'); }
            var changed = false;
            data.lines.forEach(function (result) {
                var line = items[result.index];
                if (!line) { return; }
                if (result.ok) {
                    var price = Math.max(0, parseInt(result.unit_price, 10) || 0);
                    state.results[line.key] = { ok: true, unit_price: price, previous: line.unit_price !== price ? line.unit_price : null };
                    if (line.unit_price !== price) { line.unit_price = price; changed = true; }
                } else {
                    state.results[line.key] = { ok: false, error: String(result.error || 'Món này hiện không đặt được.') };
                }
            });
            state.fees = Array.isArray(data.fees) ? data.fees : [];
            state.canOrder = !!form && data.can_order !== false;
            state.checking = false;
            state.checkedAt = Date.now();
            if (changed) { persist(); }
            render();
        }).catch(function (error) {
            if (seq !== state.seq) { return; }
            state.checking = false;
            state.problem = error && (error.message === 'busy' || error.message === 'expired') ? error.message : 'error';
            render();
        });
    }

    // ---- rendering ---------------------------------------------------------------------------------------
    function setNotice(text, actions) { state.notice = { text: text, actions: actions || [] }; }

    function renderNotice() {
        var notice = state.notice;
        if (state.editing) {
            notice = {
                text: 'Bạn đã bỏ “' + state.editing.line.name + '” ra để chọn lại size/topping nhưng chưa thêm lựa chọn mới.',
                actions: [['Khôi phục món cũ', restoreEdited], ['Bỏ qua', dismissEdited]]
            };
        }
        els.notice.hidden = !notice;
        els.noticeActions.textContent = '';
        if (!notice) { return; }
        els.noticeText.textContent = notice.text;
        notice.actions.forEach(function (action) {
            var button = el('button', { type: 'button', 'class': 's-linklike', text: action[0] });
            button.addEventListener('click', action[1]);
            els.noticeActions.appendChild(button);
        });
    }

    function noteEditor(line, index) {
        var input = el('input', {
            type: 'text', maxlength: '300', placeholder: 'Ví dụ: ít ngọt, không ống hút',
            'data-note-input': index, 'data-focus': 'note-' + index, 'aria-label': 'Ghi chú cho ' + line.name
        });
        input.value = state.noteDraft !== null ? state.noteDraft : line.note;
        return el('div', { 'class': 's-note-editor' }, [
            input,
            el('button', { type: 'button', 'class': 's-btn small', 'data-note-save': index, text: 'Lưu ghi chú' }),
            el('button', { type: 'button', 'class': 's-btn light small', 'data-note-cancel': index, text: 'Hủy' })
        ]);
    }

    function renderLine(line, index) {
        var details = [line.size_name ? 'Size ' + line.size_name : ''].concat(line.option_names).filter(Boolean).join(' · ');
        var toppings = line.topping_names.join(', ');
        var image = /^(\/|https?:\/\/)/.test(line.image || '') ? line.image : null;
        var info = el('div', null, [
            el('strong', { text: line.name }),
            details ? el('small', { text: details }) : null,
            toppings ? el('small', { text: '+ ' + toppings }) : null,
            line.note ? el('small', { text: 'Ghi chú: ' + line.note }) : null,
            el('small', { 'class': 's-line-error', 'data-line-error': true, hidden: true }),
            el('small', { 'class': 's-line-changed', 'data-line-changed': true, hidden: true }),
            el('div', { 'class': 's-line-actions' }, [
                el('div', { 'class': 's-qty' }, [
                    el('button', { type: 'button', 'data-step': '-1', 'data-index': index, 'data-focus': 'minus-' + index, 'aria-label': 'Giảm số lượng ' + line.name, text: '−' }),
                    el('input', { type: 'number', min: '1', max: String(MAX_QTY), step: '1', inputmode: 'numeric', value: String(line.quantity), 'data-qty': index, 'data-focus': 'qty-' + index, 'aria-label': 'Số lượng ' + line.name }),
                    el('button', { type: 'button', 'data-step': '1', 'data-index': index, 'data-focus': 'plus-' + index, 'aria-label': 'Tăng số lượng ' + line.name, text: '+' })
                ]),
                el('button', { type: 'button', 'class': 's-btn light small', 'data-note-toggle': index, 'data-focus': 'note-toggle-' + index, 'aria-expanded': state.noteOpen === index ? 'true' : 'false', text: line.note ? 'Sửa ghi chú' : 'Thêm ghi chú' }),
                line.combo_id ? null : el('a', { href: productUrl.replace('999999999', String(line.product_id)), 'data-edit': index, text: 'Đổi size/topping' }),
                el('button', { type: 'button', 'class': 's-btn danger small', 'data-remove': index, 'aria-label': 'Xóa ' + line.name + ' khỏi giỏ', text: 'Xóa' })
            ]),
            state.noteOpen === index ? noteEditor(line, index) : null
        ]);
        var price = el('div', { 'class': 's-line-price' }, [
            el('strong', { 'data-line-total': true }),
            el('small', { 'data-line-unit': true })
        ]);
        var row = el('div', { 'class': 's-line' + (image ? ' with-thumb' : ''), 'data-line': index }, [
            image ? el('img', { 'class': 's-line-thumb', src: image, alt: '', width: '56', height: '56', loading: 'lazy' }) : null,
            info,
            price
        ]);
        patchLine(row, line);
        return row;
    }

    // Update the parts of a line that change with a quantity or a server check, without rebuilding inputs.
    function patchLine(row, line) {
        var result = resultFor(line);
        var bad = !!result && !result.ok;
        var previous = result && result.ok && result.previous !== null ? result.previous : null;
        var unit = unitPrice(line);
        row.classList.toggle('is-bad', bad);
        var error = row.querySelector('[data-line-error]');
        error.hidden = !bad;
        error.textContent = bad ? result.error : '';
        var changed = row.querySelector('[data-line-changed]');
        changed.hidden = previous === null;
        changed.textContent = previous === null ? '' : 'Giá đã cập nhật theo giá hiện tại (trước đây ' + money(previous) + ' / món).';
        row.querySelector('[data-line-total]').textContent = money(unit * line.quantity);
        row.querySelector('[data-line-unit]').textContent = money(unit) + ' / món' + (!result && state.checking ? ' · đang kiểm tra' : '');
    }

    function patchLines() {
        state.cart.items.forEach(function (line, index) {
            var row = els.lines.querySelector('[data-line="' + index + '"]');
            if (row) { patchLine(row, line); }
        });
    }

    function renderSummary() {
        var sums = totals();
        var checked = allChecked() && !state.checking && !state.problem;
        var bad = badLines().length;
        var estimate = checked ? '' : ' (dự kiến)';
        els.subtotal.textContent = money(sums.subtotal) + estimate;
        els.total.textContent = money(sums.total) + estimate;
        els.fees.textContent = '';
        if (checked && state.fees.length) {
            state.fees.forEach(function (fee) {
                els.fees.appendChild(el('div', { 'class': 's-sum' }, [
                    el('span', { text: String(fee.label || fee.name || 'Phụ phí') }),
                    el('span', { text: money(fee.amount) })
                ]));
            });
        } else {
            els.fees.appendChild(el('div', { 'class': 's-sum' }, [el('span', { text: 'Phụ phí' }), el('span', { text: 'Không có' })]));
        }

        var text = 'Giá và tình trạng món đã được kiểm tra lúc ' + clock(state.checkedAt) + '.';
        var tone = 'is-ok';
        if (state.problem === 'too-many') { text = 'Giỏ hàng có quá ' + MAX_LINES + ' dòng món. Hãy bớt món để đặt.'; tone = 'is-error'; }
        else if (state.problem === 'busy') { text = 'Bạn thao tác hơi nhanh. Đợi vài giây rồi bấm “Thử lại”.'; tone = 'is-error'; }
        else if (state.problem === 'expired') { text = 'Phiên làm việc đã hết hạn. Hãy tải lại trang để kiểm tra giá.'; tone = 'is-error'; }
        else if (state.problem === 'error') { text = 'Chưa kiểm tra được giá với quán. Hãy bấm “Thử lại”.'; tone = 'is-error'; }
        else if (state.checking || !allChecked()) { text = 'Đang kiểm tra giá và tình trạng món…'; tone = ''; }
        else if (bad) { text = bad + ' món hiện không đặt được. Hãy xóa hoặc đổi món đó để tiếp tục.'; tone = 'is-error'; }
        else if (form && !state.canOrder) { text = 'Quán vừa ngừng nhận đơn trực tuyến. Giỏ hàng vẫn được giữ, bạn có thể gọi quán hoặc quay lại sau.'; tone = 'is-error'; }
        els.status.textContent = text;
        els.status.className = 's-check-status' + (tone ? ' ' + tone : '');
        els.retry.hidden = !(state.problem === 'error' || state.problem === 'busy');
        els.dropBad.hidden = !(bad && !state.checking);

        if (submit) {
            submit.disabled = !ready();
            submitTotal.textContent = checked && !bad && !state.submitting ? '· ' + money(sums.total) : '';
        }
    }

    function render() {
        var hasItems = state.cart.items.length > 0;
        renderNotice();
        els.empty.hidden = hasItems;
        els.filled.hidden = !hasItems;
        updateBadge();
        if (!hasItems) { return; }
        var active = document.activeElement;
        var focus = active && root.contains(active) ? active.getAttribute('data-focus') : null;
        els.lines.textContent = '';
        state.cart.items.forEach(function (line, index) { els.lines.appendChild(renderLine(line, index)); });
        if (focus) {
            var target = els.lines.querySelector('[data-focus="' + focus + '"]');
            if (target) { target.focus(); }
        }
        renderSummary();
    }

    // ---- cart actions ------------------------------------------------------------------------------------
    function setQuantity(index, value) {
        var line = state.cart.items[index];
        if (!line) { return; }
        line.quantity = Math.max(1, Math.min(MAX_QTY, parseInt(value, 10) || 1));
        var input = els.lines.querySelector('[data-qty="' + index + '"]');
        if (input) { input.value = String(line.quantity); }
        persist();
        patchLines();
        renderSummary();
    }

    function insertLine(line, index) {
        var clean = normalize(line);
        if (!clean) { return; }
        var twin = findByKey(clean.key, -1);
        if (twin) { twin.quantity = Math.min(MAX_QTY, twin.quantity + clean.quantity); }
        else { state.cart.items.splice(Math.max(0, Math.min(index, state.cart.items.length)), 0, clean); }
        persist();
        if (!allChecked()) { scheduleCheck(0); }
    }

    function removeLine(index) {
        var line = state.cart.items[index];
        if (!line) { return; }
        state.cart.items.splice(index, 1);
        state.noteOpen = null;
        state.noteDraft = null;
        persist();
        setNotice('Đã xóa “' + line.name + '” khỏi giỏ.', [['Hoàn tác', function () {
            insertLine(line, index);
            setNotice('Đã thêm lại “' + line.name + '”.');
            render();
        }]]);
        render();
    }

    function saveNote(index) {
        var line = state.cart.items[index];
        var input = els.lines.querySelector('[data-note-input="' + index + '"]');
        if (!line || !input) { return; }
        var oldKey = line.key;
        line.note = input.value.trim().slice(0, 300);
        line.key = SiteCart.lineKey(line);
        if (line.key !== oldKey && has.call(state.results, oldKey)) { state.results[line.key] = state.results[oldKey]; }
        var twin = findByKey(line.key, index);
        if (twin) {
            twin.quantity = Math.min(MAX_QTY, twin.quantity + line.quantity);
            state.cart.items.splice(index, 1);
            setNotice('Đã gộp vào dòng có cùng lựa chọn và ghi chú.');
        }
        state.noteOpen = null;
        state.noteDraft = null;
        persist();
        render();
        var toggle = els.lines.querySelector('[data-focus="note-toggle-' + (twin ? state.cart.items.indexOf(twin) : index) + '"]');
        if (toggle) { toggle.focus(); }
    }

    // "Đổi size/topping": take the line out and open the dish page. When the guest comes back without adding a
    // new choice, the cart offers to put the old line back.
    function startEdit(index) {
        var line = state.cart.items[index];
        if (!line) { return; }
        var before = {};
        state.cart.items.forEach(function (other, i) { if (i !== index) { before[other.key] = other.quantity; } });
        var marker = { line: line, index: index, before: before, at: Date.now() };
        try { sessionStorage.setItem(EDIT_KEY, JSON.stringify(marker)); } catch (e) { return; }
        state.cart.items.splice(index, 1);
        state.editing = marker;
        state.noteOpen = null;
        persist();
        // Redraw after the click so the link is still in the page while the browser follows it.
        setTimeout(render, 0);
    }

    function clearMarker() {
        try { sessionStorage.removeItem(EDIT_KEY); } catch (e) { /* storage unavailable */ }
    }

    function applyEditMarker() {
        var marker = null;
        try { marker = JSON.parse(sessionStorage.getItem(EDIT_KEY) || 'null'); } catch (e) { marker = null; }
        state.editing = null;
        if (!marker || !marker.line || !marker.before || Date.now() - (marker.at || 0) > 6 * 60 * 60 * 1000) {
            if (marker) { clearMarker(); }
            return;
        }
        var productId = parseInt(marker.line.product_id, 10);
        var replaced = state.cart.items.some(function (line) {
            return line.product_id === productId && (!has.call(marker.before, line.key) || line.quantity > marker.before[line.key]);
        });
        if (replaced) {
            clearMarker();
            setNotice('Đã đổi lựa chọn cho “' + String(marker.line.name || 'món') + '”.');
            return;
        }
        state.editing = marker;
    }

    function restoreEdited() {
        var marker = state.editing;
        clearMarker();
        state.editing = null;
        if (marker) {
            insertLine(marker.line, parseInt(marker.index, 10) || 0);
            setNotice('Đã khôi phục “' + String(marker.line.name || 'món') + '”.');
        }
        render();
    }

    function dismissEdited() {
        clearMarker();
        state.editing = null;
        state.notice = null;
        render();
    }

    function disarmClear() {
        clearTimeout(state.clearTimer);
        state.clearArmed = false;
        els.clear.textContent = 'Xóa toàn bộ giỏ hàng';
    }

    // ---- events ------------------------------------------------------------------------------------------
    els.lines.addEventListener('click', function (event) {
        var target = event.target.closest('button, a');
        if (!target || !els.lines.contains(target)) { return; }
        if (target.hasAttribute('data-step')) {
            var stepIndex = parseInt(target.getAttribute('data-index'), 10);
            var stepLine = state.cart.items[stepIndex];
            if (stepLine) { setQuantity(stepIndex, stepLine.quantity + parseInt(target.getAttribute('data-step'), 10)); }
        } else if (target.hasAttribute('data-remove')) {
            removeLine(parseInt(target.getAttribute('data-remove'), 10));
        } else if (target.hasAttribute('data-note-toggle')) {
            var noteIndex = parseInt(target.getAttribute('data-note-toggle'), 10);
            state.noteOpen = state.noteOpen === noteIndex ? null : noteIndex;
            state.noteDraft = null;
            render();
            var noteInput = els.lines.querySelector('[data-note-input="' + noteIndex + '"]');
            if (noteInput) { noteInput.focus(); }
        } else if (target.hasAttribute('data-note-save')) {
            saveNote(parseInt(target.getAttribute('data-note-save'), 10));
        } else if (target.hasAttribute('data-note-cancel')) {
            state.noteOpen = null;
            state.noteDraft = null;
            render();
        } else if (target.hasAttribute('data-edit')) {
            startEdit(parseInt(target.getAttribute('data-edit'), 10));
        }
    });

    els.lines.addEventListener('change', function (event) {
        if (event.target.hasAttribute('data-qty')) { setQuantity(parseInt(event.target.getAttribute('data-qty'), 10), event.target.value); }
    });

    els.lines.addEventListener('input', function (event) {
        if (event.target.hasAttribute('data-note-input')) { state.noteDraft = event.target.value; }
    });

    els.lines.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target.hasAttribute('data-note-input')) {
            event.preventDefault();
            saveNote(parseInt(event.target.getAttribute('data-note-input'), 10));
        } else if (event.key === 'Escape' && event.target.hasAttribute('data-note-input')) {
            state.noteOpen = null;
            state.noteDraft = null;
            render();
        }
    });

    els.retry.addEventListener('click', function () {
        scheduleCheck(0);
        render();
    });

    els.dropBad.addEventListener('click', function () {
        var removed = badLines();
        state.cart.items = state.cart.items.filter(function (line) { return removed.indexOf(line) === -1; });
        persist();
        setNotice('Đã xóa ' + removed.length + ' món không đặt được.');
        render();
    });

    // Clearing the whole cart asks twice (SRS A04.07), then can still be undone while the page is open.
    els.clear.addEventListener('click', function () {
        if (!state.clearArmed) {
            state.clearArmed = true;
            els.clear.textContent = 'Chắc chắn? Bấm lần nữa để xóa hết';
            state.clearTimer = setTimeout(disarmClear, 5000);
            return;
        }
        disarmClear();
        var previous = state.cart.items.slice();
        state.cart.items = [];
        state.noteOpen = null;
        state.noteDraft = null;
        clearMarker();
        state.editing = null;
        persist();
        setNotice('Đã xóa toàn bộ giỏ hàng.', [['Hoàn tác', function () {
            state.cart.items = previous;
            persist();
            setNotice('Đã khôi phục giỏ hàng.');
            if (!allChecked()) { scheduleCheck(0); }
            render();
        }]]);
        render();
    });

    if (form) {
        form.addEventListener('submit', function (event) {
            if (!ready()) {
                event.preventDefault();
                renderSummary();
                return;
            }
            if (Date.now() - state.checkedAt > RECHECK_AFTER_MS) {
                event.preventDefault();
                state.results = {};
                setNotice('Giỏ hàng để hơi lâu nên giá được kiểm tra lại. Xem lại tổng tiền rồi bấm “Gửi đơn” lần nữa.');
                scheduleCheck(0);
                render();
                return;
            }
            var box = form.querySelector('[data-item-inputs]');
            box.textContent = '';
            function hidden(name, value) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = String(value);
                box.appendChild(input);
            }
            state.cart.items.forEach(function (line, i) {
                var prefix = 'items[' + i + ']';
                if (line.combo_id) {
                    hidden(prefix + '[combo_id]', line.combo_id);
                    line.combo_choices.forEach(function (choice) { hidden(prefix + '[combo_choices][]', choice); });
                } else {
                    hidden(prefix + '[product_id]', line.product_id);
                }
                if (line.size_id) { hidden(prefix + '[size_id]', line.size_id); }
                line.topping_ids.forEach(function (id) { hidden(prefix + '[topping_ids][]', id); });
                line.option_value_ids.forEach(function (id) { hidden(prefix + '[option_value_ids][]', id); });
                hidden(prefix + '[quantity]', line.quantity);
                if (line.note) { hidden(prefix + '[note]', line.note); }
            });
            form.querySelector('[data-expected-total]').value = String(totals().total);
            state.submitting = true;
            state.submittedSignature = signature();
            submit.disabled = true;
            submitLabel.textContent = 'Đang gửi đơn…';
            submitTotal.textContent = '';
            if (submitError) { submitError.hidden = true; }
            if (submitSlow) { submitSlow.hidden = true; }
            // Still on this page after a while: the network is slow or the request was stopped. Sending again keeps
            // the same request key, so the shop never gets the order twice.
            clearTimeout(state.slowTimer);
            state.slowTimer = setTimeout(function () {
                state.submitting = false;
                submitLabel.textContent = 'Gửi lại đơn';
                if (submitSlow) { submitSlow.hidden = false; }
                renderSummary();
            }, SLOW_SUBMIT_MS);
        });
    }

    // restored: the page came back from the browser's Back/Forward cache. If it was left while an order was being
    // sent and the cart is unchanged, keep the request key so sending again cannot make a second order.
    function init(restored) {
        var resend = !!restored && state.submittedSignature !== null;
        clearTimeout(state.slowTimer);
        state.cart = SiteCart.load();
        state.results = {};
        state.fees = [];
        state.canOrder = !!form;
        state.checking = false;
        state.problem = null;
        state.noteOpen = null;
        state.noteDraft = null;
        state.notice = null;
        state.submitting = false;
        sanitize();
        disarmClear();
        if (form) {
            resend = resend && !!requestKey.value && signature() === state.submittedSignature;
            if (!resend) {
                requestKey.value = uuid();
                state.submittedSignature = null;
            }
            submitLabel.textContent = resend ? 'Gửi lại đơn' : 'Gửi đơn';
            if (submitSlow) { submitSlow.hidden = !resend; }
        }
        applyEditMarker();
        if (state.cart.items.length) { scheduleCheck(0); }
        render();
    }

    // Coming back with the browser's Back button restores an old copy of the page: read the cart again.
    window.addEventListener('pageshow', function (event) { if (event.persisted) { init(true); } });

    // The cart changed in another tab (for example a dish added from the menu).
    window.addEventListener('storage', function (event) {
        if ((event.key !== null && event.key !== STORAGE_KEY) || state.submitting) { return; }
        state.cart = SiteCart.load();
        sanitize();
        applyEditMarker();
        if (!allChecked()) { scheduleCheck(300); }
        render();
    });

    init(false);
})();
</script>
@endpush
@endsection
