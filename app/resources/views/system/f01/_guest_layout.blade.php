<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', ($shop['shop_name'] ?? 'An Nam Café'))</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('an-nam-logo.svg') }}">
    <script>try{var t=localStorage.getItem('theme');if(t==='dark'||t==='light')document.documentElement.setAttribute('data-bs-theme',t)}catch(e){}</script>
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}">
    <script type="module" src="{{ asset('vendor/metis/metis-cafe.js') }}"></script>
</head>
<body>
<div class="auth-layout">
    <main class="auth-main">
        <div class="auth-topbar">
            <a class="auth-brand" href="{{ url('/') }}">
                <img src="{{ asset('an-nam-logo.svg') }}" alt="">
                <span>{{ $shop['shop_name'] ?? 'An Nam Café' }}</span>
            </a>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-theme-toggle aria-label="Đổi giao diện sáng / tối">
                <i class="bi bi-sun-fill theme-icon-light"></i>
                <i class="bi bi-moon-fill theme-icon-dark d-none"></i>
            </button>
        </div>

        <div class="auth-body">
            @if($errors->any())
                <div class="alert alert-danger py-2 px-3 small" role="alert">
                    @foreach($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            @endif
            @if(session('success'))
                <div class="alert alert-success py-2 px-3 small" role="alert">{{ session('success') }}</div>
            @endif
            @if(session('warning'))
                <div class="alert alert-warning py-2 px-3 small" role="alert">{{ session('warning') }}</div>
            @endif

            @yield('content')
        </div>

        <p class="auth-legal">Hệ thống vận hành nội bộ · Bảo mật phiên & xác thực hai lớp.</p>
    </main>

    <aside class="auth-aside">
        <div class="auth-aside-inner">
            <p class="auth-quote">Xác thực an toàn, kiểm soát phiên đăng nhập và nhật ký truy cập theo thời gian thực.</p>
            <ul class="auth-points">
                <li><i class="bi bi-check"></i><span>Tách biệt tài khoản nhân viên và tài khoản khách hàng website.</span></li>
                <li><i class="bi bi-check"></i><span>Giới hạn số lần thử sai và khóa tạm thời tự động khi có dấu hiệu bất thường.</span></li>
                <li><i class="bi bi-check"></i><span>Hỗ trợ xác thực hai lớp TOTP và đăng xuất từ xa trên từng thiết bị.</span></li>
            </ul>
        </div>
    </aside>
</div>
</body>
</html>
