{{-- Public website layout (SRS A01): brand, navigation with the cart count, notices, quick contact buttons,
     and a footer with opening hours, address and map, every public page, policies and the configured social links. --}}
@php
    $siteCustomer = auth('customer')->user();
    $navItems = [
        ['route' => 'site.home', 'label' => 'Trang chủ', 'active' => request()->routeIs('site.home')],
        ['route' => 'site.menu', 'label' => 'Thực đơn', 'active' => request()->routeIs('site.menu', 'site.product')],
        ['route' => 'site.about', 'label' => 'Giới thiệu', 'active' => request()->routeIs('site.about')],
        ['route' => 'site.booking', 'label' => 'Đặt bàn', 'active' => request()->routeIs('site.booking*')],
        ['route' => 'site.posts', 'label' => 'Tin tức', 'active' => request()->routeIs('site.posts', 'site.post')],
        ['route' => 'site.reviews', 'label' => 'Đánh giá', 'active' => request()->routeIs('site.reviews*'), 'more' => true],
        ['route' => 'site.contact', 'label' => 'Cửa hàng', 'active' => request()->routeIs('site.contact*'), 'more' => true],
        ['route' => $siteCustomer ? 'customer.account' : 'customer.login', 'label' => $siteCustomer ? 'Tài khoản' : 'Đăng nhập', 'active' => request()->routeIs('customer.*'), 'more' => true],
    ];
    // Social links and the map link only open URLs the owner configured and that are http(s) (A01.12, A01.13).
    $siteSocials = array_filter([
        'Facebook' => (string) $shop['social_facebook'],
        'TikTok' => (string) $shop['social_tiktok'],
        'Instagram' => (string) $shop['social_instagram'],
        'Zalo' => (string) $shop['social_zalo'],
    ], fn (string $url): bool => \App\Support\Website::safeUrl($url));
    $sitePhone = trim((string) $shop['shop_phone']);
    $siteTel = $sitePhone !== '' ? \App\Support\Website::telHref($sitePhone) : null;
    $siteSms = $siteTel ? 'sms:'.substr($siteTel, 4) : null;
    $siteZalo = $siteSocials['Zalo'] ?? null;
    $siteFacebook = $siteSocials['Facebook'] ?? null;
    $siteAddress = trim((string) $shop['shop_address']);
    $siteMap = \App\Support\Website::safeUrl((string) $shop['map_url'])
        ? (string) $shop['map_url']
        : ($siteAddress !== '' ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($siteAddress) : null);
    // Open or closed right now, from the same opening hours the home page and the online order use (A01.11).
    $siteNow = \Carbon\CarbonImmutable::now();
    $siteHours = \App\Support\Website::hoursOn($siteNow->startOfDay());
    $siteOpen = \App\Support\Website::isOpen($siteNow);
    $siteStatus = null;
    if (\App\Support\Website::regularHours($siteNow->startOfDay()) !== null) {
        $siteNext = \App\Support\Website::hoursOn($siteNow->startOfDay()->addDay());
        $siteNextText = $siteNext ? ' · mở lúc '.$siteNext[0]->format('H:i').' ngày mai' : '';
        $siteStatus = match (true) {
            $siteHours === null => 'Hôm nay quán nghỉ'.$siteNextText,
            $siteOpen => 'Đang mở cửa · đóng lúc '.$siteHours[1]->format('H:i'),
            $siteNow->lt($siteHours[0]) => 'Đang đóng cửa · mở lúc '.$siteHours[0]->format('H:i').' hôm nay',
            default => 'Đang đóng cửa'.$siteNextText,
        };
    }
    $siteHoursText = $shop['opening_hours'] ?: $shop['open_time'].' – '.$shop['close_time'].' hằng ngày';
    $siteQuick = ($siteTel || $siteZalo || $siteFacebook) && ! request()->routeIs('site.cart', 'site.order');
@endphp
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ \App\Support\Brand::barColor('#2b1a12') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $shop['shop_name'])</title>
    <meta name="description" content="@yield('description', $shop['seo_description'] ?: ($shop['site_tagline'] ?: $shop['shop_name']))">
    @if($shop['seo_keywords'])<meta name="keywords" content="{{ $shop['seo_keywords'] }}">@endif
    <meta name="robots" content="{{ $shop['seo_robots_index'] === '1' ? 'index, follow' : 'noindex, nofollow' }}">
    <link rel="canonical" href="@yield('canonical', url()->current())">
    @if($shop['seo_og_image'])<meta property="og:image" content="{{ $shop['seo_og_image'] }}">@endif
    <meta property="og:site_name" content="{{ $shop['shop_name'] }}">
    <meta property="og:title" content="@yield('title', $shop['shop_name'])">
    <link rel="stylesheet" href="{{ asset('site.css') }}?v={{ filemtime(public_path('site.css')) }}">
    <link rel="stylesheet" href="{{ asset('cafe-theme.css') }}?v={{ filemtime(public_path('cafe-theme.css')) }}">
@include('partials.brand-head')
    <link rel="stylesheet" href="{{ asset('site-look.css') }}?v={{ filemtime(public_path('site-look.css')) }}">
    <script>
    // Runs before the page is drawn: marks that scripts work (the mobile menu collapses only then),
    // and swaps any picture that fails to load for a neutral placeholder (A01.09, A03.07).
    document.documentElement.className += ' js';
    (function () {
        var placeholder = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 300"><rect width="400" height="300" fill="#f1e7dc"/><g fill="none" stroke="#b89a7e" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"><path d="M150 135h90v35a45 45 0 0 1-90 0z"/><path d="M240 145h10a17 17 0 0 1 0 34h-12"/><path d="M135 232h130"/><path d="M178 112c-7-9 7-15 0-25M212 112c-7-9 7-15 0-25"/></g></svg>');
        document.addEventListener('error', function (event) {
            var img = event.target;
            if (!img || img.tagName !== 'IMG' || img.hasAttribute('onerror') || img.hasAttribute('data-fallback')) { return; }
            img.setAttribute('data-fallback', '');
            img.removeAttribute('srcset');
            img.src = placeholder;
        }, true);
    })();
    </script>
    @stack('head')
</head>
<body class="s-body{{ $siteQuick ? ' has-quick' : '' }}">
<a class="skip-link" href="#main">Bỏ qua tới nội dung chính</a>
<header class="s-header">
    <div class="s-wrap s-header-inner">
        <button class="s-menu-toggle" type="button" aria-expanded="false" aria-controls="site-nav" data-nav-toggle><span class="s-burger" aria-hidden="true"></span><span class="visually-hidden">Điều hướng</span></button>
        {{-- Wide screens show the last links of this list beside the cart or in the footer instead. --}}
        <nav class="s-nav" id="site-nav" aria-label="Điều hướng chính">
            @foreach($navItems as $item)
                <a href="{{ route($item['route']) }}" @class(['s-nav-more' => $item['more'] ?? false]) @if($item['active']) aria-current="page" @endif>{{ $item['label'] }}</a>
            @endforeach
        </nav>
        <a class="s-brand" href="{{ route('site.home') }}">@include('site.partials.wordmark')<span class="visually-hidden">, về trang chủ</span></a>
        <div class="s-tools">
            <a class="s-tool" href="{{ route('site.contact') }}" @if(request()->routeIs('site.contact*')) aria-current="page" @endif><svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 0 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>Cửa hàng</a>
            <a class="s-tool" href="{{ route($siteCustomer ? 'customer.account' : 'customer.login') }}" @if(request()->routeIs('customer.*')) aria-current="page" @endif><svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="3.6"/><path d="M5 20c.6-3.9 3.3-6 7-6s6.4 2.1 7 6"/></svg>{{ $siteCustomer ? 'Tài khoản' : 'Đăng nhập' }}</a>
            <a class="s-cart-link" href="{{ route('site.cart') }}" @if(request()->routeIs('site.cart')) aria-current="page" @endif><svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 8h14l1 13H4L5 8Z"/><path d="M9 10V6a3 3 0 0 1 6 0v4"/></svg><span class="s-cart-label">Giỏ hàng</span> <span class="s-cart-count" data-cart-count hidden>0</span></a>
        </div>
    </div>
</header>
@if(session('guest_notice') || $errors->any())
<div class="s-wrap s-notices">
    @if(session('guest_notice'))<div class="s-notice" role="status">{{ session('guest_notice') }}</div>@endif
    @if($errors->any())<div class="s-notice error" role="alert"><strong>Chưa thực hiện được:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
</div>
@endif
<main id="main" tabindex="-1">
@yield('content')
</main>
@if($siteQuick)
<div class="s-quick" role="group" aria-label="Liên hệ nhanh với quán">
    @if($siteFacebook)<a class="s-quick-btn facebook" href="{{ $siteFacebook }}" target="_blank" rel="noopener noreferrer"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false" fill="currentColor"><path d="M14 22v-9h3l.5-4H14V7c0-1.2.4-2 2-2h2V1.4A25 25 0 0 0 15 1c-3 0-5 1.8-5 5v3H7v4h3v9z"/></svg><span>Facebook</span></a>@endif
    @if($siteTel)<a class="s-quick-btn" href="{{ $siteTel }}"><svg class="s-icon" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M6.6 3.5h3l1.6 4.4-2.1 1.3a11.5 11.5 0 0 0 5.7 5.7l1.3-2.1 4.4 1.6v3a2 2 0 0 1-2.2 2A16.5 16.5 0 0 1 4.5 5.7a2 2 0 0 1 2.1-2.2z"/></svg><span>Gọi quán</span></a>@endif
    @if($siteSms)<a class="s-quick-btn sms" href="{{ $siteSms }}"><svg class="s-icon" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M4 5h16v11H10l-5 4v-4H4z"/></svg><span>Tin Nhắn SMS</span></a>@endif
    @if($siteZalo)<a class="s-quick-btn zalo" href="{{ $siteZalo }}" target="_blank" rel="noopener noreferrer"><img class="s-zalo-logo" src="{{ asset('zalo-logo.png') }}" width="32" height="32" alt=""><span>Liên hệ Zalo</span></a>@endif
</div>
@endif
<footer class="s-footer">
    <div class="s-wrap">
        <div class="s-footer-grid">
            <section class="s-footer-shop" aria-labelledby="footer-shop">
                <h2 id="footer-shop">@include('site.partials.wordmark')</h2>
                @if($shop['site_tagline'])<p>{{ $shop['site_tagline'] }}</p>@endif
                @if($siteAddress !== '')<p>{{ $siteAddress }}@if($siteMap)<br><a href="{{ $siteMap }}" target="_blank" rel="noopener noreferrer">Xem bản đồ chỉ đường</a>@endif</p>@endif
            </section>
            <section aria-labelledby="footer-hours">
                <h2 id="footer-hours">Giờ mở cửa</h2>
                @if($siteStatus)
                    <p class="s-open-now{{ $siteOpen ? ' open' : '' }}"><span class="dot" aria-hidden="true"></span>{{ $siteStatus }}</p>
                @endif
                <p>{{ $siteHoursText }}</p>
                @if($shop['closed_note'])<p>{{ $shop['closed_note'] }}</p>@endif
            </section>
            <nav aria-labelledby="footer-explore">
                <h2 id="footer-explore">Khám phá</h2>
                <ul>
                    <li><a href="{{ route('site.menu') }}">Thực đơn</a></li>
                    <li><a href="{{ route('site.cart') }}">Đặt món mang đi</a></li>
                    <li><a href="{{ route('site.booking') }}">Đặt bàn</a></li>
                    <li><a href="{{ route('site.about') }}">Giới thiệu quán</a></li>
                    <li><a href="{{ route('site.posts') }}">Tin tức và ưu đãi</a></li>
                    <li><a href="{{ route('site.reviews') }}">Đánh giá của khách</a></li>
                </ul>
            </nav>
            <nav aria-labelledby="footer-help">
                <h2 id="footer-help">Hỗ trợ</h2>
                <ul>
                    <li><a href="{{ route('site.faq') }}">Câu hỏi thường gặp</a></li>
                    <li><a href="{{ route('site.contact') }}">Liên hệ và góp ý</a></li>
                    @if($siteCustomer)
                        <li><a href="{{ route('customer.account') }}">Tài khoản của bạn</a></li>
                    @else
                        <li><a href="{{ route('customer.login') }}">Đăng nhập hoặc đăng ký</a></li>
                    @endif
                    @foreach(\App\Support\Website::POLICIES as $slug => $policy)
                        <li><a href="{{ route('site.policy', $slug) }}">{{ $policy['title'] }}</a></li>
                    @endforeach
                    <li><a href="{{ auth('web')->check() ? url('/staff') : route('login') }}" rel="nofollow">Quản lý quán (nhân viên)</a></li>
                </ul>
            </nav>
        </div>
        @if($siteTel || $siteSocials)
        <section class="s-follow" aria-labelledby="footer-social">
            <h2 id="footer-social">Theo dõi quán</h2>
            <div>
                @if($siteTel)<a class="call" href="{{ $siteTel }}"><svg class="s-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6.6 3.5h3l1.6 4.4-2.1 1.3a11.5 11.5 0 0 0 5.7 5.7l1.3-2.1 4.4 1.6v3a2 2 0 0 1-2.2 2A16.5 16.5 0 0 1 4.5 5.7a2 2 0 0 1 2.1-2.2z"/></svg>Gọi quán {{ $sitePhone }}</a>@endif
                @if($siteFacebook)<a class="facebook" href="{{ $siteFacebook }}" target="_blank" rel="noopener noreferrer"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false" fill="currentColor"><path d="M14 22v-9h3l.5-4H14V7c0-1.2.4-2 2-2h2V1.4A25 25 0 0 0 15 1c-3 0-5 1.8-5 5v3H7v4h3v9z"/></svg>Facebook</a>@endif
                @if($siteZalo)<a class="zalo" href="{{ $siteZalo }}" target="_blank" rel="noopener noreferrer"><img src="{{ asset('zalo-logo.png') }}" width="24" height="24" alt="">Liên hệ Zalo</a>@endif
                @foreach(array_diff_key($siteSocials, ['Facebook' => 1, 'Zalo' => 1]) as $label => $url)<a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $label }}</a>@endforeach
            </div>
        </section>
        @endif
        <div class="s-copy"><p>© {{ $siteNow->year }} {{ $shop['shop_name'] }}. Giá trên website chỉ là dự kiến cho tới khi quán xác nhận đơn.</p><a href="#top">Về đầu trang <span aria-hidden="true">↑</span></a></div>
    </div>
</footer>
<script>
(function () {
    // The floating contact buttons step aside while the footer, which has the same buttons, is on screen.
    var quick = document.querySelector('.s-quick');
    var footer = document.querySelector('.s-footer');
    if (!quick || !footer || !('IntersectionObserver' in window)) { return; }
    new IntersectionObserver(function (entries) { quick.classList.toggle('is-away', entries[0].isIntersecting); }).observe(footer);
})();
</script>
<script>
(function () {
    // Mobile menu: a button opens and closes the page list (Escape, a click outside or a chosen link closes it).
    var toggle = document.querySelector('[data-nav-toggle]');
    var nav = document.getElementById('site-nav');
    function setOpen(open) {
        nav.classList.toggle('open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    if (toggle && nav) {
        toggle.addEventListener('click', function () { setOpen(!nav.classList.contains('open')); });
        nav.addEventListener('click', function (event) { if (event.target.closest('a')) { setOpen(false); } });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && nav.classList.contains('open')) { setOpen(false); toggle.focus(); }
        });
        document.addEventListener('click', function (event) {
            if (nav.classList.contains('open') && !nav.contains(event.target) && !toggle.contains(event.target)) { setOpen(false); }
        });
        window.addEventListener('resize', function () {
            if (nav.classList.contains('open') && window.getComputedStyle(toggle).display === 'none') { setOpen(false); }
        });
    }

    // Item count on the cart link. The cart lives in this browser and expires after 24 hours (same rule as site-cart.js).
    function updateCartCount() {
        var badge = document.querySelector('[data-cart-count]');
        if (!badge) { return; }
        var count = 0;
        try {
            var cart = JSON.parse(localStorage.getItem('cafe-site-cart') || 'null');
            if (cart && Array.isArray(cart.items) && Date.now() - (cart.saved_at || 0) <= 24 * 60 * 60 * 1000) {
                count = cart.items.reduce(function (sum, line) { return sum + (parseInt(line && line.quantity, 10) || 0); }, 0);
            }
        } catch (e) {}
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.hidden = false;
    }
    updateCartCount();
    window.addEventListener('storage', function (event) { if (!event.key || event.key === 'cafe-site-cart') { updateCartCount(); } });
    window.addEventListener('pageshow', function (event) { if (event.persisted) { updateCartCount(); } });
})();
</script>
@stack('scripts')
</body>
</html>
