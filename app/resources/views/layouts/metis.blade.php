@php
    $currentUser = auth()->user();
    $roleLabel = \App\Support\StaffRoles::label($currentUser->role);
    $isOpsPage = request()->is('staff') || request()->is('staff/');
@endphp
<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $shop['shop_name'])</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('an-nam-logo.svg') }}">
    <script>try{var t=localStorage.getItem('theme');if(t==='dark'||t==='light')document.documentElement.setAttribute('data-bs-theme',t)}catch(e){}</script>
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}?v={{ filemtime(public_path('cafe-metis.css')) }}">
    <link rel="stylesheet" href="{{ asset('cafe-theme.css') }}?v={{ filemtime(public_path('cafe-theme.css')) }}">
    <script type="module" src="{{ asset('vendor/metis/metis-cafe.js') }}"></script>
    @stack('head')
</head>
<body class="admin-layout">
<a href="#main-content" class="skip-link">Bỏ qua tới nội dung chính</a>
@php
    $canSee = fn (string $screen): bool => \App\Support\StaffRoles::can($currentUser->role, $screen);
    $navGroups = [
        'Bán hàng' => array_values(array_filter([
            $canSee('dashboard') ? ['route' => 'staff.dashboard', 'active' => $isOpsPage, 'icon' => 'bi-cup-hot', 'label' => 'Vận hành'] : null,
            $canSee('floor') ? ['route' => 'staff.floor', 'active' => request()->is('staff/floor*') || request()->is('staff/tables*'), 'icon' => 'bi-grid-3x3-gap', 'label' => 'Sơ đồ bàn'] : null,
            $canSee('kitchen') ? ['route' => 'c01.index', 'active' => request()->is('ops/c01*') || request()->is('staff/kitchen*'), 'icon' => 'bi-fire', 'label' => 'Màn pha chế'] : null,
            $canSee('orders') ? ['route' => 'staff.orders', 'active' => request()->is('staff/orders*') || request()->is('staff/takeaway*'), 'icon' => 'bi-receipt', 'label' => 'Đơn hàng'] : null,
            $canSee('orders') ? ['route' => 'staff.reservations', 'active' => request()->is('staff/reservations*'), 'icon' => 'bi-calendar-check', 'label' => 'Đặt bàn'] : null,
            ['route' => 'staff.deliveries', 'active' => request()->is('staff/deliveries*'), 'icon' => 'bi-truck', 'label' => 'Giao hàng'],
            $canSee('shift') ? ['route' => 'staff.shift', 'active' => request()->is('staff/shift*'), 'icon' => 'bi-safe', 'label' => 'Ca & két tiền'] : null,
            $canSee('shift') ? ['route' => 'e02.paid-cards', 'active' => request()->is('crm/e02/paid-cards*'), 'icon' => 'bi-person-badge', 'label' => 'Thẻ thành viên'] : null,
            $canSee('shift') ? ['route' => 'd06.qr-board', 'active' => request()->is('mgmt/d06/qr'), 'icon' => 'bi-qr-code-scan', 'label' => 'Mã QR chấm công'] : null,
            ['route' => 'd06.me', 'active' => request()->is('mgmt/d06/me*') || request()->is('mgmt/d06/scan*'), 'icon' => 'bi-person-check', 'label' => 'Chấm công của tôi'],
        ])),
        'Quản lý' => $currentUser->role === 'owner' ? [
            ['route' => 'admin.dashboard', 'active' => request()->is('admin'), 'icon' => 'bi-speedometer2', 'label' => 'Tổng quan'],
            ['route' => 'admin.reports', 'active' => request()->is('admin/reports*'), 'icon' => 'bi-bar-chart-line', 'label' => 'Báo cáo'],
            ['route' => 'admin.products', 'active' => request()->is('admin/products*'), 'icon' => 'bi-journal-text', 'label' => 'Thực đơn'],
            ['route' => 'admin.options', 'active' => request()->is('admin/options*'), 'icon' => 'bi-sliders', 'label' => 'Tùy chọn món'],
            ['route' => 'admin.inventory', 'active' => request()->is('admin/inventory*'), 'icon' => 'bi-box-seam', 'label' => 'Kho & công thức'],
            ['route' => 'admin.warehouse', 'active' => request()->is('admin/warehouse*'), 'icon' => 'bi-boxes', 'label' => 'Chứng từ & lô kho'],
            ['route' => 'admin.suppliers', 'active' => request()->is('admin/suppliers*'), 'icon' => 'bi-building', 'label' => 'Nhà cung cấp'],
            ['route' => 'admin.purchasing', 'active' => request()->is('admin/purchasing*'), 'icon' => 'bi-bag-check', 'label' => 'Mua hàng'],
            ['route' => 'admin.tables', 'active' => request()->is('admin/tables*'), 'icon' => 'bi-qr-code', 'label' => 'Bàn & mã QR'],
            ['route' => 'admin.website', 'active' => request()->is('admin/website*'), 'icon' => 'bi-globe2', 'label' => 'Website'],
            ['route' => 'admin.users', 'active' => request()->is('admin/users*'), 'icon' => 'bi-people', 'label' => 'Nhân viên'],
            ['route' => 'admin.business', 'active' => request()->is('admin/business*'), 'icon' => 'bi-diagram-3', 'label' => 'Combo & tài chính'],
            ['route' => 'admin.crm', 'active' => request()->is('admin/crm*'), 'icon' => 'bi-person-hearts', 'label' => 'CRM & Marketing'],
        ] : [],
        'Hệ thống' => $currentUser->role === 'owner' ? [
            ['route' => 'admin.settings', 'active' => request()->is('admin/settings*'), 'icon' => 'bi-gear', 'label' => 'Cấu hình quán'],
            ['route' => 'admin.audit-logs', 'active' => request()->is('admin/audit-logs*'), 'icon' => 'bi-clock-history', 'label' => 'Nhật ký thao tác'],
            ['route' => 'admin.system', 'active' => request()->is('admin/system*'), 'icon' => 'bi-cpu', 'label' => 'Hệ thống'],
        ] : [],
    ];
@endphp
<div class="admin-app">
    <div class="admin-wrapper" id="admin-wrapper">
        <header class="admin-header">
            <nav class="navbar">
                <div class="container-fluid">
                    <button class="hamburger-menu" type="button" data-sidebar-toggle aria-label="Thu gọn / mở thanh bên"><i class="bi bi-list"></i></button>
                    <a class="header-mobile-brand" href="{{ \App\Support\StaffRoles::home($currentUser->role) }}"><img src="{{ asset('an-nam-logo.svg') }}" alt="" width="30" height="30"><span>{{ $shop['shop_name'] }}</span></a>
                    <span class="header-title">@yield('topbar', 'Tổng quan')</span>
                    <div class="header-actions">
                        @if(in_array($currentUser->role, ['owner', 'cashier'], true) && ! request()->is('staff/takeaway*'))
                            <a class="btn btn-primary d-none d-sm-inline-flex" href="{{ route('staff.takeaway.new') }}"><i class="bi bi-bag-plus me-1"></i> Đơn mang đi</a>
                        @endif
                        @if($currentUser->role === 'owner')
                        <a class="btn btn-outline-secondary header-icon-btn position-relative" href="{{ route('admin.system') }}#thong-bao" title="Thông báo hệ thống" aria-label="Thông báo hệ thống">
                            <i class="bi bi-bell"></i>
                            @if(($systemNotificationCount ?? 0) > 0)<span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger">{{ $systemNotificationCount }}</span>@endif
                        </a>
                        @endif
                        <button class="btn btn-outline-secondary header-icon-btn" type="button" data-theme-toggle title="Đổi giao diện sáng / tối" aria-label="Đổi giao diện sáng / tối">
                            <i class="bi bi-sun theme-icon-light"></i>
                            <i class="bi bi-moon-stars theme-icon-dark d-none"></i>
                        </button>
                        <div class="dropdown">
                            <button class="btn user-menu-btn d-flex align-items-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <span class="user-initial" aria-hidden="true">{{ mb_strtoupper(mb_substr($currentUser->name, 0, 1)) }}</span>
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
            <a class="sidebar-brand" href="{{ \App\Support\StaffRoles::home($currentUser->role) }}">
                <img src="{{ asset('an-nam-logo.svg') }}" alt="" width="34" height="34">
                <span><strong>{{ $shop['shop_name'] }}</strong><small>{{ $roleLabel }}</small></span>
            </a>
            <div class="sidebar-content">
                <nav class="sidebar-nav" aria-label="Điều hướng chính">
                    @foreach($navGroups as $groupLabel => $links)
                        @continue($links === [])
                        <div class="nav-section">{{ $groupLabel }}</div>
                        <ul class="nav flex-column">
                            @foreach($links as $link)
                            <li class="nav-item">
                                <a class="nav-link {{ $link['active'] ? 'active' : '' }}" href="{{ route($link['route']) }}" @if($link['active']) aria-current="page" @endif>
                                    <i class="bi {{ $link['icon'] }}"></i><span>{{ $link['label'] }}</span>
                                </a>
                            </li>
                            @endforeach
                        </ul>
                    @endforeach
                </nav>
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
                @if($currentUser->role === 'owner' && $currentUser->two_factor_confirmed_at === null && ! request()->is('account/two-factor*'))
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
</body>
</html>
