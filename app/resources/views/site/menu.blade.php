@extends('layouts.site')
@section('title', 'Thực đơn · '.$shop['shop_name'])
@section('description', 'Thực đơn của '.$shop['shop_name'].': giá theo size, topping và món đang còn bán.')
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Thực đơn</h1><p>Giá có thể khác theo size và topping. Món tạm hết vẫn hiện để bạn biết.</p></div></div>
<section class="s-section">
    <div class="s-wrap">
        <form class="s-toolbar" role="search" method="get" action="{{ route('site.menu') }}" data-menu-filter>
            <div class="s-field"><label for="menu-search">Tìm món</label><input id="menu-search" name="q" type="search" value="{{ $search }}" maxlength="100" placeholder="Ví dụ: bac xiu, trà đào" autocomplete="off"></div>
            <div class="s-field"><label for="menu-category">Danh mục</label>
                <select id="menu-category" name="danh-muc"><option value="">Tất cả</option>@foreach($categories->keys() as $name)<option value="{{ $name }}" @selected($selected === (string) $name)>{{ $name }}</option>@endforeach</select></div>
            <div class="s-field"><label for="menu-price">Khoảng giá</label>
                <select id="menu-price" name="gia"><option value="">Mọi mức giá</option>@foreach($priceRanges as $key => $range)<option value="{{ $key }}" data-min="{{ $range['min'] }}" data-max="{{ $range['max'] }}" @selected($price === $key)>{{ $range['label'] }}</option>@endforeach</select></div>
            <div class="s-field"><label for="menu-sort">Sắp xếp</label>
                <select id="menu-sort" name="sap-xep">@foreach($sorts as $key => $label)<option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>@endforeach</select></div>
            <noscript><button class="s-btn small" type="submit">Lọc món</button></noscript>
        </form>
        @php $visibleTotal = 0; @endphp
        @forelse($categories as $name => $items)
            @php
                $shown = $items->where('matches', true)->count();
                $sectionHidden = $shown === 0 || ($selected !== '' && $selected !== (string) $name);
                $visibleTotal += $sectionHidden ? 0 : $shown;
            @endphp
            <section class="s-menu-category" data-category="{{ $name }}" @if($sectionHidden) hidden @endif>
                <h2 class="s-category-title">{{ $items->first()->category_icon }} {{ $name }}</h2>
                <div class="s-grid" data-grid>@foreach($items as $product)@include('site.partials.product-card')@endforeach</div>
            </section>
        @empty
            <p class="s-empty">Quán đang cập nhật thực đơn.</p>
        @endforelse
        <p class="s-empty" data-no-results role="status" @if($visibleTotal > 0 || $categories->isEmpty()) hidden @endif>Không tìm thấy món phù hợp. Hãy thử từ khóa khác hoặc bỏ bớt bộ lọc.</p>
        @if($photoCredits->isNotEmpty())
            <details class="s-post-meta" style="margin-top:24px">
                <summary>Nguồn ảnh minh họa</summary>
                <p>Ảnh giúp bạn hình dung món; cách trình bày thực tế tại quán có thể khác.</p>
                <ul>@foreach($photoCredits as $photo)<li>{{ $photo['label'] }}: @if($photo['source'])<a href="{{ $photo['source'] }}" target="_blank" rel="noopener noreferrer">{{ $photo['author'] }}</a>@else{{ $photo['author'] }}@endif @if($photo['license_url'])· <a href="{{ $photo['license_url'] }}" target="_blank" rel="noopener noreferrer">{{ $photo['license'] }}</a>@endif</li>@endforeach</ul>
            </details>
        @endif
    </div>
</section>
@push('scripts')
<script>
(function () {
    // Live filter (SRS A03.02–A03.05). The server already applied the same filter from the address, so this only
    // re-runs it as the guest types and keeps the address in step for sharing or reloading.
    var form = document.querySelector('[data-menu-filter]');
    var sections = document.querySelectorAll('.s-menu-category');
    if (!form || !sections.length) return;
    var plain = function (text) { return (text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd'); };
    var search = form.elements['q'];
    var category = form.elements['danh-muc'];
    var price = form.elements['gia'];
    var sort = form.elements['sap-xep'];
    var byOrder = function (a, b) { return a.dataset.order - b.dataset.order; };
    var compare = {
        'gia-tang': function (a, b) { return a.dataset.price - b.dataset.price || byOrder(a, b); },
        'gia-giam': function (a, b) { return b.dataset.price - a.dataset.price || byOrder(a, b); },
        'pho-bien': function (a, b) { return b.dataset.popular - a.dataset.popular || byOrder(a, b); }
    };
    function apply() {
        var query = plain(search.value.trim());
        var range = price.options[price.selectedIndex];
        var min = range && range.value ? Number(range.dataset.min || 0) : 0;
        var max = range && range.value && range.dataset.max ? Number(range.dataset.max) : Infinity;
        var visibleTotal = 0;
        sections.forEach(function (section) {
            var grid = section.querySelector('[data-grid]');
            var cards = Array.prototype.slice.call(grid.children);
            cards.sort(compare[sort.value] || byOrder).forEach(function (card) { grid.appendChild(card); });
            var shown = 0;
            cards.forEach(function (card) {
                var cardPrice = Number(card.dataset.price);
                var ok = (!query || plain(card.dataset.name).indexOf(query) !== -1) && cardPrice >= min && cardPrice <= max;
                card.hidden = !ok;
                if (ok) shown++;
            });
            section.hidden = shown === 0 || (category.value !== '' && section.dataset.category !== category.value);
            if (!section.hidden) visibleTotal += shown;
        });
        document.querySelector('[data-no-results]').hidden = visibleTotal > 0;
        var params = new URLSearchParams();
        if (search.value.trim()) params.set('q', search.value.trim());
        if (category.value) params.set('danh-muc', category.value);
        if (price.value) params.set('gia', price.value);
        if (sort.value && sort.value !== 'thu-tu') params.set('sap-xep', sort.value);
        var address = params.toString();
        try { history.replaceState(null, '', location.pathname + (address ? '?' + address : '')); } catch (e) {}
    }
    form.addEventListener('submit', function (event) { event.preventDefault(); apply(); });
    [search, category, price, sort].forEach(function (input) { input.addEventListener('input', apply); input.addEventListener('change', apply); });
    apply();
})();
</script>
@endpush
@endsection
