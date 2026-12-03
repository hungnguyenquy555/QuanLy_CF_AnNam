@extends('layouts.metis')
@section('title', $heading.' · '.$shop['shop_name'])
@section('topbar', $table ? 'Gọi món tại quầy' : 'Đơn mang đi')
@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('staff.dashboard') }}">Vận hành</a></li>
        @if($table)<li class="breadcrumb-item"><a href="{{ $backUrl }}">{{ $table->name }}</a></li>@endif
        <li class="breadcrumb-item active" aria-current="page">{{ $table ? 'Gọi món tại quầy' : 'Đơn mang đi mới' }}</li>
    </ol>
</nav>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">{{ $heading }}</h1>
        <p class="text-muted mb-0">{{ $table ? 'Món ghi tại quầy được xác nhận ngay và chuyển thẳng đến pha chế.' : 'Đơn được cấp số thứ tự, chuyển thẳng đến pha chế; thu tiền ở bước tiếp theo.' }}</p>
    </div>
    <a class="btn btn-outline-secondary" href="{{ $backUrl }}"><i class="bi bi-arrow-left me-1"></i> {{ $table ? 'Về chi tiết bàn' : 'Về vận hành' }}</a>
</div>

@if($catalog->isEmpty())
    <div class="empty-state"><i class="bi bi-journal-x"></i><strong>Chưa có món đang bán</strong><span>Thêm món hoặc bật lại món trong mục Thực đơn.</span></div>
@else
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header">
                <div class="input-group mb-2">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" type="search" id="product-search" placeholder="Tìm món..." aria-label="Tìm món">
                </div>
                <div class="d-flex flex-wrap gap-1" id="category-filter" role="group" aria-label="Lọc danh mục">
                    <button type="button" class="btn btn-sm btn-primary" data-category="">Tất cả</button>
                    @foreach($catalog->unique('category') as $categoryProduct)
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-category="{{ $categoryProduct['category'] }}">{{ $categoryProduct['icon'] }} {{ $categoryProduct['category'] }}</button>
                    @endforeach
                </div>
            </div>
            <ul class="list-group list-group-flush counter-product-list" id="product-list">
                @foreach($catalog as $product)
                <li class="list-group-item d-flex justify-content-between align-items-center gap-2" data-product-id="{{ $product['id'] }}" data-name="{{ mb_strtolower($product['name']) }}" data-category="{{ $product['category'] }}">
                    <div class="d-flex align-items-center gap-2 min-w-0">
                        @if($product['image'])<img src="{{ $product['image'] }}" alt="" width="44" height="44" class="rounded object-fit-cover flex-shrink-0" loading="lazy">@else<span class="rounded bg-body-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:44px;height:44px">{{ $product['icon'] ?: '☕' }}</span>@endif
                        <div>
                        <div class="fw-semibold">{{ $product['name'] }}</div>
                        <small class="text-muted">{{ $product['category'] }} · {{ count($product['sizes']) ? 'từ '.number_format(collect($product['sizes'])->min('price'),0,',','.') : number_format($product['price'],0,',','.') }} ₫</small>
                        </div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-add-product="{{ $product['id'] }}"><i class="bi bi-plus-lg"></i> Thêm</button>
                </li>
                @endforeach
            </ul>
        </div>
    </div>

    <div class="col-lg-5">
        <form method="post" action="{{ $formAction }}" id="counter-order-form" class="card counter-cart">
            @csrf
            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-receipt me-2"></i>Món đã chọn</h2>
                <span class="badge text-bg-light border" id="cart-count">0 món</span>
            </div>
            <div class="card-body" id="cart-lines">
                <p class="text-muted small mb-0" id="cart-empty">Chưa chọn món. Bấm “Thêm” ở danh sách bên trái.</p>
            </div>
            <div class="card-footer">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-muted">Tạm tính</span>
                    <strong class="h5 mb-0" id="cart-total">0 ₫</strong>
                </div>
                <div id="cart-hidden-inputs"></div>
                <button class="btn btn-primary w-100" type="submit" id="cart-submit" disabled><i class="bi bi-send me-1"></i> Ghi món & chuyển pha chế</button>
                <div class="form-text">Giá được máy chủ kiểm tra lại khi ghi món.</div>
            </div>
        </form>
    </div>
</div>

<template id="cart-line-template">
    <div class="cart-line border-bottom pb-3 mb-3">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <strong data-line-name></strong>
            <button type="button" class="btn btn-sm btn-link text-danger p-0" data-line-remove>Bỏ</button>
        </div>
        <div class="row g-2 align-items-end">
            <div class="col-5" data-line-size-wrap>
                <label class="form-label small mb-1">Size</label>
                <select class="form-select form-select-sm" data-line-size></select>
            </div>
            <div class="col-4">
                <label class="form-label small mb-1">Số lượng</label>
                <div class="input-group input-group-sm">
                    <button class="btn btn-outline-secondary" type="button" data-line-minus aria-label="Giảm">−</button>
                    <input class="form-control text-center" type="number" min="1" max="20" value="1" data-line-qty aria-label="Số lượng">
                    <button class="btn btn-outline-secondary" type="button" data-line-plus aria-label="Tăng">+</button>
                </div>
            </div>
            <div class="col-3 text-end"><span class="fw-semibold small" data-line-total></span></div>
        </div>
        <div class="row g-2 mt-1" data-line-options></div>
        <div class="mt-2" data-line-toppings-wrap>
            <div class="small text-muted mb-1">Topping</div>
            <div class="d-flex flex-wrap gap-2" data-line-toppings></div>
        </div>
        <input class="form-control form-control-sm mt-2" maxlength="300" placeholder="Ghi chú (ít đá, ít đường...)" data-line-note aria-label="Ghi chú">
    </div>
</template>

<script>
(() => {
    const catalog = new Map(@json($catalog).map((product) => [product.id, product]));
    const storageKey = 'an-nam-counter-cart:{{ $cartKey }}';
    const restoreAfterError = @json($errors->any());
    const formatMoney = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
    const linesBox = document.getElementById('cart-lines');
    const emptyText = document.getElementById('cart-empty');
    const template = document.getElementById('cart-line-template');
    const submitButton = document.getElementById('cart-submit');
    let lines = [];

    if (restoreAfterError) {
        try { lines = JSON.parse(sessionStorage.getItem(storageKey) || '[]').filter((line) => catalog.has(line.productId)); } catch { lines = []; }
    } else {
        sessionStorage.removeItem(storageKey);
    }

    const unitPrice = (line) => {
        const product = catalog.get(line.productId);
        const size = product.sizes.find((item) => item.id === line.sizeId);
        const toppingTotal = product.toppings.filter((item) => line.toppingIds.includes(item.id)).reduce((sum, item) => sum + item.price, 0);
        return (size ? size.price : product.price) + toppingTotal;
    };

    const render = () => {
        linesBox.querySelectorAll('.cart-line').forEach((element) => element.remove());
        emptyText.classList.toggle('d-none', lines.length > 0);
        lines.forEach((line, index) => {
            line.options = line.options || {};
            const product = catalog.get(line.productId);
            const node = template.content.firstElementChild.cloneNode(true);
            node.querySelector('[data-line-name]').textContent = product.name;
            const sizeSelect = node.querySelector('[data-line-size]');
            if (product.sizes.length) {
                product.sizes.forEach((size) => sizeSelect.add(new Option(size.name + ' · ' + formatMoney(size.price), size.id, false, size.id === line.sizeId)));
                sizeSelect.addEventListener('change', () => { line.sizeId = Number(sizeSelect.value); render(); });
            } else {
                node.querySelector('[data-line-size-wrap]').innerHTML = '<span class="small text-muted">' + formatMoney(product.price) + ' / ly</span>';
            }
            const toppingsBox = node.querySelector('[data-line-toppings]');
            if (product.toppings.length) {
                product.toppings.forEach((topping) => {
                    const id = 'line-' + index + '-topping-' + topping.id;
                    const wrap = document.createElement('div');
                    wrap.className = 'form-check form-check-inline me-0';
                    const input = document.createElement('input');
                    input.className = 'form-check-input'; input.type = 'checkbox'; input.id = id; input.checked = line.toppingIds.includes(topping.id);
                    input.addEventListener('change', () => {
                        line.toppingIds = input.checked ? [...line.toppingIds, topping.id] : line.toppingIds.filter((value) => value !== topping.id);
                        render();
                    });
                    const label = document.createElement('label');
                    label.className = 'form-check-label small'; label.htmlFor = id;
                    label.textContent = topping.name + ' +' + formatMoney(topping.price);
                    wrap.append(input, label);
                    toppingsBox.append(wrap);
                });
            } else {
                node.querySelector('[data-line-toppings-wrap]').remove();
            }
            const optionsBox = node.querySelector('[data-line-options]');
            (product.options || []).forEach((group) => {
                const col = document.createElement('div');
                col.className = 'col-6';
                const select = document.createElement('select');
                select.className = 'form-select form-select-sm';
                select.setAttribute('aria-label', group.name);
                group.values.forEach((value) => select.add(new Option(value.name, value.id, false, line.options[group.id] === value.id)));
                select.addEventListener('change', () => { line.options[group.id] = Number(select.value); });
                const label = document.createElement('label');
                label.className = 'form-label small mb-1';
                label.textContent = group.name;
                col.append(label, select);
                optionsBox.append(col);
            });
            const qtyInput = node.querySelector('[data-line-qty]');
            qtyInput.value = line.quantity;
            const setQty = (value) => { line.quantity = Math.min(20, Math.max(1, Number(value) || 1)); render(); };
            qtyInput.addEventListener('change', () => setQty(qtyInput.value));
            node.querySelector('[data-line-minus]').addEventListener('click', () => setQty(line.quantity - 1));
            node.querySelector('[data-line-plus]').addEventListener('click', () => setQty(line.quantity + 1));
            const noteInput = node.querySelector('[data-line-note]');
            noteInput.value = line.note;
            noteInput.addEventListener('input', () => { line.note = noteInput.value; });
            node.querySelector('[data-line-remove]').addEventListener('click', () => { lines.splice(index, 1); render(); });
            node.querySelector('[data-line-total]').textContent = formatMoney(unitPrice(line) * line.quantity);
            linesBox.append(node);
        });
        const count = lines.reduce((sum, line) => sum + line.quantity, 0);
        document.getElementById('cart-count').textContent = count + ' món';
        document.getElementById('cart-total').textContent = formatMoney(lines.reduce((sum, line) => sum + unitPrice(line) * line.quantity, 0));
        submitButton.disabled = lines.length === 0;
    };

    document.querySelectorAll('[data-add-product]').forEach((button) => button.addEventListener('click', () => {
        const product = catalog.get(Number(button.dataset.addProduct));
        const defaults = Object.fromEntries((product.options || []).map((group) => [group.id, (group.values.find((value) => value.is_default) || group.values[0]).id]));
        lines.push({ productId: product.id, sizeId: product.sizes.length ? product.sizes[0].id : null, toppingIds: [], options: defaults, quantity: 1, note: '' });
        render();
    }));

    let activeCategory = '';
    const applyFilter = () => {
        const query = document.getElementById('product-search').value.trim().toLowerCase();
        document.querySelectorAll('#product-list [data-product-id]').forEach((row) => {
            const visible = (!activeCategory || row.dataset.category === activeCategory) && (!query || row.dataset.name.includes(query));
            row.classList.toggle('d-none', !visible);
        });
    };
    document.getElementById('product-search').addEventListener('input', applyFilter);
    document.querySelectorAll('#category-filter [data-category]').forEach((button) => button.addEventListener('click', () => {
        activeCategory = button.dataset.category;
        document.querySelectorAll('#category-filter [data-category]').forEach((other) => {
            other.classList.toggle('btn-primary', other === button);
            other.classList.toggle('btn-outline-secondary', other !== button);
        });
        applyFilter();
    }));

    document.getElementById('counter-order-form').addEventListener('submit', (event) => {
        if (!lines.length) { event.preventDefault(); return; }
        const hidden = document.getElementById('cart-hidden-inputs');
        hidden.innerHTML = '';
        const add = (name, value) => { const input = document.createElement('input'); input.type = 'hidden'; input.name = name; input.value = value; hidden.append(input); };
        lines.forEach((line, index) => {
            add(`items[${index}][product_id]`, line.productId);
            add(`items[${index}][quantity]`, line.quantity);
            if (line.sizeId) add(`items[${index}][size_id]`, line.sizeId);
            line.toppingIds.forEach((toppingId) => add(`items[${index}][topping_ids][]`, toppingId));
            Object.values(line.options || {}).forEach((valueId) => add(`items[${index}][option_value_ids][]`, valueId));
            if (line.note.trim()) add(`items[${index}][note]`, line.note.trim());
        });
        sessionStorage.setItem(storageKey, JSON.stringify(lines));
        submitButton.disabled = true;
    });

    render();
})();
</script>
@endif
@endsection
