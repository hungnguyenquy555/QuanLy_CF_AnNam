<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Đăng nhập · {{ $shop['shop_name'] }}</title>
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
                <span>{{ $shop['shop_name'] }}</span>
            </a>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-theme-toggle aria-label="Đổi giao diện sáng / tối">
                <i class="bi bi-sun-fill theme-icon-light"></i>
                <i class="bi bi-moon-fill theme-icon-dark d-none"></i>
            </button>
        </div>

        <div class="auth-body">
            <div class="auth-heading">
                <span class="badge text-bg-light border mb-2">Hệ thống vận hành</span>
                <h1>Chào mừng trở lại</h1>
                <p>Đăng nhập bằng tài khoản nhân viên được chủ quán cấp.</p>
            </div>

            @if($errors->any())
                <div class="alert alert-danger py-2 px-3 small" role="alert">
                    @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
                </div>
            @endif
            @if(session('success'))
                <div class="alert alert-success py-2 px-3 small" role="alert">{{ session('success') }}</div>
            @endif

            <form class="auth-form" method="post" action="/login">
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="login-email">Email</label>
                    <input type="email" class="form-control" id="login-email" name="email" value="{{ old('email') }}" autocomplete="username" placeholder="ban@annam.vn" required autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="login-password">Mật khẩu</label>
                    <input type="password" class="form-control" id="login-password" name="password" autocomplete="current-password" placeholder="Nhập mật khẩu" required>
                </div>
                <button type="submit" class="btn btn-primary w-100">Đăng nhập</button>
            </form>
        </div>

        <p class="auth-legal">Quên mật khẩu? Liên hệ chủ quán để được cấp lại.</p>
    </main>

    <aside class="auth-aside">
        <div class="auth-aside-inner">
            <p class="auth-quote">Gọi món bằng QR, quầy xác nhận, pha chế và thu tiền trên cùng một màn hình.</p>
            <ul class="auth-points">
                <li><i class="bi bi-check"></i><span>Khách quét QR tại bàn để gửi món, không cần đăng nhập.</span></li>
                <li><i class="bi bi-check"></i><span>Chỉ lượt đã được quầy xác nhận mới chuyển sang pha chế.</span></li>
                <li><i class="bi bi-check"></i><span>Giá tính lại trên máy chủ; mỗi thao tác quan trọng đều có nhật ký.</span></li>
            </ul>
        </div>
    </aside>
</div>
</body>
</html>
