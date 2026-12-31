@php
    $currentUser = auth()->user();
    $roleLabel = \App\Support\StaffRoles::label($currentUser->role);
    $staffHome = \App\Support\StaffMenu::home($currentUser);
@endphp
<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $shop['shop_name'])</title>
    <script>try{var t=localStorage.getItem('theme');if(t==='dark'||t==='light')document.documentElement.setAttribute('data-bs-theme',t)}catch(e){}</script>
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}?v={{ filemtime(public_path('cafe-metis.css')) }}">
    <link rel="stylesheet" href="{{ asset('cafe-theme.css') }}?v={{ filemtime(public_path('cafe-theme.css')) }}">
@include('partials.brand-head')
    <script type="module" src="{{ asset('vendor/metis/metis-cafe.js') }}"></script>
    <script defer src="{{ asset('cafe-notify.js') }}?v={{ filemtime(public_path('cafe-notify.js')) }}"></script>
    @stack('head')
</head>
<body class="admin-layout">
<a href="#main-content" class="skip-link">Bỏ qua tới nội dung chính</a>
<div class="admin-app">
    <div class="admin-wrapper" id="admin-wrapper">
        <header class="admin-header">
            <nav class="navbar">
                <div class="container-fluid">
                    <button class="hamburger-menu" type="button" data-sidebar-toggle aria-label="Thu gọn / mở thanh bên"><i class="bi bi-list"></i></button>
                    <a class="header-mobile-brand" href="{{ $staffHome }}"><img src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="30" height="30"><span>{{ \App\Support\Brand::shortName() }}</span></a>
                    <span class="header-title">@yield('topbar', 'Tổng quan')</span>
                    <div class="header-actions">
                        @if(in_array($currentUser->role, ['owner', 'manager', 'cashier'], true) && ! request()->is('staff/takeaway*'))
                            <a class="btn btn-primary d-none d-sm-inline-flex" href="{{ route('staff.takeaway.new') }}"><i class="bi bi-bag-plus me-1"></i> Đơn mang đi</a>
                        @endif
                        <div class="dropdown" data-notify="{{ $currentUser->id }}" data-notify-feed="{{ route('f03.feed', absolute: false) }}">
                            <button class="btn btn-outline-secondary header-icon-btn position-relative" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Thông báo" aria-label="Thông báo">
                                <i class="bi bi-bell"></i>
                                <span class="notify-count" data-notify-count @if($unreadNotificationCount === 0) hidden @endif>{{ $unreadNotificationCount > 99 ? '99+' : $unreadNotificationCount }}</span>
                            </button>
                            <div class="dropdown-menu dropdown-menu-end notify-menu">
                                <div class="notify-menu-head">
                                    <strong>Thông báo</strong>
                                    <form method="post" action="{{ route('f03.read-all') }}" data-notify-read-all @if($unreadNotificationCount === 0) hidden @endif>@csrf<button class="btn btn-link btn-sm p-0">Đánh dấu đã đọc hết</button></form>
                                </div>
                                <div class="notify-list" data-notify-list><p class="notify-none">Đang tải…</p></div>
                                <a class="notify-menu-all" href="{{ route('f03.index') }}">Xem tất cả</a>
                            </div>
                        </div>
                        <button class="btn btn-outline-secondary header-icon-btn" type="button" data-theme-toggle title="Đổi giao diện sáng / tối" aria-label="Đổi giao diện sáng / tối">
                            <i class="bi bi-sun theme-icon-light"></i>
                            <i class="bi bi-moon-stars theme-icon-dark d-none"></i>
                        </button>
                        <div class="dropdown">
                            <button class="btn user-menu-btn d-flex align-items-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                @if($avatarUrl = $currentUser->ownAvatarUrl())
                                    <img class="user-initial object-fit-cover" src="{{ $avatarUrl }}" alt="">
                                @else
                                    <span class="user-initial" aria-hidden="true">{{ mb_strtoupper(mb_substr($currentUser->name, 0, 1)) }}</span>
                                @endif
                                <span class="d-none d-md-inline text-start lh-sm">
                                    <span class="d-block fw-semibold small">{{ $currentUser->name }}</span>
                                    <small class="d-block text-muted" style="font-size:.72rem">{{ $roleLabel }}</small>
                                </span>
                                <i class="bi bi-chevron-down small text-muted"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><h6 class="dropdown-header">{{ $currentUser->email }}</h6></li>
                                <li><a class="dropdown-item" href="{{ route('f01.profile') }}"><i class="bi bi-person-badge me-2"></i>Hồ sơ của tôi</a></li>
                                <li><a class="dropdown-item" href="{{ route('f01.sessions') }}"><i class="bi bi-phone me-2"></i>Thiết bị đang đăng nhập</a></li>
                                <li><a class="dropdown-item" href="{{ route('account.password') }}"><i class="bi bi-key me-2"></i>Đổi mật khẩu</a></li>
                                <li><a class="dropdown-item" href="{{ route('account.two-factor') }}"><i class="bi bi-shield-lock me-2"></i>Xác thực 2 lớp</a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li>
                                    <form action="/logout" method="post">@csrf
                                        <button class="dropdown-item text-danger" type="submit"><i class="bi bi-box-arrow-right me-2"></i>Đăng xuất</button>
                                    </form>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </nav>
        </header>

        <aside class="admin-sidebar" id="admin-sidebar">
            <a class="sidebar-brand" href="{{ $staffHome }}">
                <img src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="34" height="34">
                <span><strong>{{ \App\Support\Brand::shortName() }}</strong><small>{{ $roleLabel }}</small></span>
            </a>
            <div class="sidebar-content">
                <nav class="sidebar-nav" aria-label="Điều hướng chính">
                    @foreach(\App\Support\StaffMenu::for($currentUser, request()->path()) as $group)
                        <details class="nav-group" data-nav-group="{{ $group['label'] }}" @if($group['open']) open @endif>
                            <summary class="nav-section"><i class="bi {{ $group['icon'] }}" aria-hidden="true"></i><span>{{ $group['label'] }}</span><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                            <ul class="nav flex-column">
                                @foreach($group['links'] as $link)
                                <li class="nav-item">
                                    <a class="nav-link {{ $link['active'] ? 'active' : '' }}" href="{{ route($link['route']) }}" @if($link['active']) aria-current="page" @endif>
                                        <i class="bi {{ $link['icon'] }}" aria-hidden="true"></i><span>{{ $link['label'] }}</span>@if($link['isNew'])<span class="nav-new">Mới</span>@endif
                                    </a>
                                </li>
                                @endforeach
                            </ul>
                        </details>
                    @endforeach
                </nav>
                <script>
                    // Groups the person unfolds stay unfolded on the next page, and the current screen stays in view.
                    (() => {
                        const groups = [...document.querySelectorAll('[data-nav-group]')];
                        let unfolded = [];
                        try { unfolded = JSON.parse(localStorage.getItem('cafe-menu') || '[]'); } catch (error) { /* storage is off */ }
                        groups.forEach((group) => {
                            if (unfolded.includes(group.dataset.navGroup)) group.open = true;
                            group.querySelector('summary').addEventListener('click', () => setTimeout(() => {
                                try { localStorage.setItem('cafe-menu', JSON.stringify(groups.filter((item) => item.open).map((item) => item.dataset.navGroup))); } catch (error) { /* storage is off */ }
                            }));
                        });
                        document.querySelector('.sidebar-nav .nav-link.active')?.scrollIntoView({ block: 'nearest' });
                    })();
                </script>
            </div>
        </aside>

        <div class="sidebar-backdrop" aria-hidden="true"></div>

        <main id="main-content" class="admin-main">
            <div class="container-fluid">
                @if(auth()->user() && auth()->user()->role !== 'owner' && auth()->user()->email_verified_at === null && \App\Support\ShopMailbox::configured())
                    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 py-2" role="status">
                        <span><i class="bi bi-envelope-exclamation me-2"></i>Email {{ auth()->user()->email }} chưa được xác thực.</span>
                        <form method="post" action="{{ route('account.verify-email.send') }}">@csrf<button class="btn btn-sm btn-warning">Gửi link xác thực</button></form>
                    </div>
                @endif
                @if(session('success'))
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle me-2"></i>{{ session('success') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
                    </div>
                @endif
                @if(session('info'))
                    <div class="alert alert-info alert-dismissible fade show" role="alert">
                        <i class="bi bi-link-45deg me-2"></i>{{ session('info') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
                    </div>
                @endif
                @if(session('warning'))
                    <div class="alert alert-warning" role="alert"><i class="bi bi-shield-exclamation me-2"></i>{{ session('warning') }}</div>
                @endif
                @if($currentUser->role === 'owner' && $currentUser->two_factor_confirmed_at === null && ! request()->is('account/two-factor*') && ! \App\Support\StaffRoles::isQuickAccount($currentUser->email))
                    <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2" role="alert">
                        <span><i class="bi bi-shield-exclamation me-2"></i>Chưa bật xác thực 2 lớp cho tài khoản chủ quán.</span>
                        <a class="btn btn-sm btn-warning" href="{{ route('account.two-factor') }}">Bật ngay</a>
                    </div>
                @endif
                @if($errors->any())
                    <div class="alert alert-danger" role="alert">
                        <strong><i class="bi bi-exclamation-triangle me-2"></i>Cần kiểm tra:</strong>
                        <ul class="mb-0 mt-1">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </div>
                @endif
                @yield('content')
            </div>
        </main>
    </div>
</div>
@stack('scripts')
</body>
</html>
