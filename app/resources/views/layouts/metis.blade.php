@php
    $currentUser = auth()->user();
    $roleLabel = ['owner' => 'Chủ quán', 'cashier' => 'Quầy / thu ngân', 'barista' => 'Pha chế'][$currentUser->role] ?? 'Nhân viên';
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
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}">
    <script type="module" src="{{ asset('vendor/metis/metis-cafe.js') }}"></script>
    @stack('head')
</head>
<body class="admin-layout">
<a href="#main-content" class="skip-link">Bỏ qua tới nội dung chính</a>
<div class="admin-app">
    <div class="admin-wrapper" id="admin-wrapper">
        <header class="admin-header">
            <nav class="navbar navbar-expand-lg navbar-light bg-white border-bottom">
                <div class="container-fluid">
                    <a class="navbar-brand d-flex align-items-center" href="{{ route('staff.dashboard') }}">
                        <img src="{{ asset('an-nam-logo.svg') }}" alt="" width="32" height="32" class="me-2">
                        <span class="h5 mb-0 fw-bold text-primary-emphasis">{{ $shop['shop_name'] }}</span>
                    </a>
                    <button class="hamburger-menu" type="button" data-sidebar-toggle aria-label="Thu gọn / mở thanh bên">
                        <i class="bi bi-list"></i>
                    </button>
                    <div class="topbar-title flex-grow-1 mx-3 d-none d-md-block">
                        <span class="text-muted small">@yield('topbar', 'Tổng quan')</span>
                    </div>
                    <div class="navbar-nav flex-row align-items-center ms-auto">
                        <button class="btn btn-outline-secondary me-2" type="button" data-theme-toggle data-bs-toggle="tooltip" data-bs-placement="bottom" title="Đổi giao diện sáng / tối" aria-label="Đổi giao diện sáng / tối">
                            <i class="bi bi-sun-fill theme-icon-light"></i>
                            <i class="bi bi-moon-fill theme-icon-dark d-none"></i>
                        </button>
                        <div class="dropdown">
                            <button class="btn btn-outline-secondary d-flex align-items-center" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <span class="user-initial me-2" aria-hidden="true">{{ mb_strtoupper(mb_substr($currentUser->name, 0, 1)) }}</span>
                                <span class="d-none d-md-inline text-start lh-sm">
                                    <span class="d-block fw-semibold">{{ $currentUser->name }}</span>
                                    <small class="d-block text-muted">{{ $roleLabel }}</small>
                                </span>
                                <i class="bi bi-chevron-down ms-2"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><h6 class="dropdown-header">{{ $currentUser->email }}</h6></li>
                                <li><a class="dropdown-item" href="{{ route('account.password') }}"><i class="bi bi-key me-2"></i>Đổi mật khẩu</a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li>
                                    <form action="/logout" method="post">@csrf
                                        <button class="dropdown-item" type="submit"><i class="bi bi-box-arrow-right me-2"></i>Đăng xuất</button>
                                    </form>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </nav>
        </header>

        <aside class="admin-sidebar" id="admin-sidebar">
            <div class="sidebar-content">
                <nav class="sidebar-nav" aria-label="Điều hướng chính">
                    <ul class="nav flex-column">
                        <li class="nav-item mt-2"><small class="text-muted px-3 text-uppercase fw-bold">Không gian làm việc</small></li>
                        <li class="nav-item">
                            @php $isOpsPage = request()->is('staff*') && ! request()->is('staff/orders*') && ! request()->is('staff/shift*') && ! request()->is('staff/kitchen*') && ! request()->is('staff/floor*'); @endphp
                            <a class="nav-link {{ $isOpsPage ? 'active' : '' }}" href="{{ route('staff.dashboard') }}" @if($isOpsPage) aria-current="page" @endif>
                                <i class="bi bi-cup-hot"></i><span>Vận hành</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link {{ request()->is('staff/floor*') ? 'active' : '' }}" href="{{ route('staff.floor') }}" @if(request()->is('staff/floor*')) aria-current="page" @endif>
                                <i class="bi bi-grid-3x3-gap"></i><span>Sơ đồ bàn</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link {{ request()->is('staff/kitchen*') ? 'active' : '' }}" href="{{ route('staff.kitchen') }}" @if(request()->is('staff/kitchen*')) aria-current="page" @endif>
                                <i class="bi bi-fire"></i><span>Màn pha chế</span>
                            </a>
                        </li>
                        @if(in_array($currentUser->role, ['owner', 'cashier'], true))
                        @foreach([
                            ['route' => 'staff.orders', 'match' => 'staff/orders*', 'icon' => 'bi-receipt', 'label' => 'Đơn hàng'],
                            ['route' => 'staff.shift', 'match' => 'staff/shift*', 'icon' => 'bi-safe', 'label' => 'Ca & két tiền'],
                        ] as $staffLink)
                        <li class="nav-item">
                            <a class="nav-link {{ request()->is($staffLink['match']) ? 'active' : '' }}" href="{{ route($staffLink['route']) }}" @if(request()->is($staffLink['match'])) aria-current="page" @endif>
                                <i class="bi {{ $staffLink['icon'] }}"></i><span>{{ $staffLink['label'] }}</span>
                            </a>
                        </li>
                        @endforeach
                        @endif
                        @if($currentUser->role === 'owner')
                        <li class="nav-item mt-3"><small class="text-muted px-3 text-uppercase fw-bold">Quản trị</small></li>
                        @foreach([
                            ['route' => 'admin.dashboard', 'match' => 'admin', 'icon' => 'bi-speedometer2', 'label' => 'Tổng quan'],
                            ['route' => 'admin.reports', 'match' => 'admin/reports*', 'icon' => 'bi-graph-up', 'label' => 'Báo cáo'],
                            ['route' => 'admin.tables', 'match' => 'admin/tables*', 'icon' => 'bi-qr-code', 'label' => 'Bàn & mã QR'],
                            ['route' => 'admin.products', 'match' => 'admin/products*', 'icon' => 'bi-journal-text', 'label' => 'Thực đơn'],
                            ['route' => 'admin.options', 'match' => 'admin/options*', 'icon' => 'bi-sliders', 'label' => 'Tùy chọn món'],
                            ['route' => 'admin.inventory', 'match' => 'admin/inventory*', 'icon' => 'bi-box-seam', 'label' => 'Kho & công thức'],
                            ['route' => 'admin.users', 'match' => 'admin/users*', 'icon' => 'bi-people', 'label' => 'Nhân viên'],
                            ['route' => 'admin.audit-logs', 'match' => 'admin/audit-logs*', 'icon' => 'bi-clock-history', 'label' => 'Nhật ký thao tác'],
                            ['route' => 'admin.settings', 'match' => 'admin/settings*', 'icon' => 'bi-gear', 'label' => 'Cấu hình quán'],
                        ] as $adminLink)
                        <li class="nav-item">
                            <a class="nav-link {{ request()->is($adminLink['match']) ? 'active' : '' }}" href="{{ route($adminLink['route']) }}" @if(request()->is($adminLink['match'])) aria-current="page" @endif>
                                <i class="bi {{ $adminLink['icon'] }}"></i><span>{{ $adminLink['label'] }}</span>
                            </a>
                        </li>
                        @endforeach
                        @endif
                        <li class="nav-item mt-3"><small class="text-muted px-3 text-uppercase fw-bold">Tài khoản</small></li>
                        <li class="nav-item">
                            <a class="nav-link {{ request()->is('account/password*') ? 'active' : '' }}" href="{{ route('account.password') }}" @if(request()->is('account/password*')) aria-current="page" @endif>
                                <i class="bi bi-key"></i><span>Đổi mật khẩu</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link {{ request()->is('account/two-factor*') ? 'active' : '' }}" href="{{ route('account.two-factor') }}" @if(request()->is('account/two-factor*')) aria-current="page" @endif>
                                <i class="bi bi-shield-lock"></i><span>Xác thực 2 lớp</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <form action="/logout" method="post">@csrf
                                <button type="submit" class="nav-link w-100 border-0 bg-transparent text-start"><i class="bi bi-box-arrow-right"></i><span>Đăng xuất</span></button>
                            </form>
                        </li>
                    </ul>
                </nav>
            </div>
        </aside>

        <div class="sidebar-backdrop" aria-hidden="true"></div>

        <main id="main-content" class="admin-main">
            <div class="container-fluid p-4">
                @if(session('success'))
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle me-2"></i>{{ session('success') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
                    </div>
                @endif
                @if(session('warning'))
                    <div class="alert alert-warning" role="alert"><i class="bi bi-shield-exclamation me-2"></i>{{ session('warning') }}</div>
                @endif
                @if($currentUser->role === 'owner' && $currentUser->two_factor_confirmed_at === null && ! request()->is('account/two-factor*'))
                    <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2" role="alert">
                        <span><i class="bi bi-shield-exclamation me-2"></i>Tài khoản chủ quán chưa bật xác thực 2 lớp. Nên bật trước khi dùng thật để tránh lộ mật khẩu.</span>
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
