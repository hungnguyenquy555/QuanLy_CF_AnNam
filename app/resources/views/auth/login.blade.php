<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Đăng nhập · {{ $shop['shop_name'] }}</title>
    <script>try{var t=localStorage.getItem('theme');if(t==='dark'||t==='light')document.documentElement.setAttribute('data-bs-theme',t)}catch(e){}</script>
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}?v={{ filemtime(public_path('cafe-metis.css')) }}">
@include('partials.brand-head')
    <script type="module" src="{{ asset('vendor/metis/metis-cafe.js') }}"></script>
</head>
<body class="login-page">
<div class="login-shell">
    <section class="login-visual" aria-label="Giới thiệu quán">
        @if($heroImage)<img class="login-visual-photo" src="{{ $heroImage }}" alt="" fetchpriority="high">@endif
        <div class="login-visual-shade"></div>
        <div class="login-visual-content">
            <span class="login-visual-chip"><i class="bi bi-cup-hot-fill"></i> {{ $shop['shop_name'] }}</span>
            <h2>Từ mã QR tại bàn<br>đến ly cà phê trên tay khách.</h2>
            <ul class="login-steps">
                <li><span><i class="bi bi-qr-code-scan"></i></span>Khách quét QR, chọn món, size và topping</li>
                <li><span><i class="bi bi-check2-circle"></i></span>Quầy xác nhận, phiếu chuyển sang pha chế</li>
                <li><span><i class="bi bi-cash-coin"></i></span>Thu tiền mặt hoặc VietQR, in hóa đơn</li>
            </ul>
            @if($dishes->isNotEmpty())
            <div class="login-dishes" aria-label="Món trong thực đơn">
                @foreach($dishes as $dish)
                <figure class="login-dish">
                    <img src="{{ \App\Support\ProductImage::url($dish->image_path) }}" alt="" loading="lazy">
                    <figcaption><strong>{{ $dish->name }}</strong><span>{{ number_format($dish->price, 0, ',', '.') }} ₫</span></figcaption>
                </figure>
                @endforeach
            </div>
            @endif
        </div>
        @if($heroCredit)
        <p class="login-credit">Ảnh: @if($heroCredit['source'])<a href="{{ $heroCredit['source'] }}" target="_blank" rel="noopener noreferrer">{{ $heroCredit['author'] }}</a>@else{{ $heroCredit['author'] }}@endif · @if($heroCredit['license_url'])<a href="{{ $heroCredit['license_url'] }}" target="_blank" rel="noopener noreferrer">{{ $heroCredit['license'] }}</a>@else{{ $heroCredit['license'] }}@endif</p>
        @endif
    </section>

    <main class="login-main">
        <div class="login-topbar">
            <a class="login-brand" href="{{ url('/') }}">
                <img src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="38" height="38">
                <span><strong>{{ $shop['shop_name'] }}</strong><small>Hệ thống vận hành quán</small></span>
            </a>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-theme-toggle aria-label="Đổi giao diện sáng / tối">
                <i class="bi bi-sun-fill theme-icon-light"></i>
                <i class="bi bi-moon-fill theme-icon-dark d-none"></i>
            </button>
        </div>

        <div class="login-card">
            <div class="login-heading">
                <h1>Chào mừng trở lại 👋</h1>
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

            <form class="login-form" method="post" action="/login">
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="login-email">Email</label>
                    <div class="login-field">
                        <i class="bi bi-envelope"></i>
                        <input type="email" class="form-control" id="login-email" name="email" value="{{ old('email') }}" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" placeholder="ban@tenquan.vn" required @if(! $demoAccounts) autofocus @endif>
                    </div>
                </div>
                <div class="mb-4">
                    <div class="d-flex justify-content-between align-items-baseline">
                        <label class="form-label" for="login-password">Mật khẩu</label>
                        @if($canResetPassword)<a class="small" href="{{ route('f01.password.forgot') }}">Quên mật khẩu?</a>@endif
                    </div>
                    <div class="login-field">
                        <i class="bi bi-lock"></i>
                        <input type="password" class="form-control" id="login-password" name="password" autocomplete="current-password" autocapitalize="none" autocorrect="off" spellcheck="false" placeholder="Nhập mật khẩu" required>
                        <button type="button" class="login-eye" data-toggle-password aria-label="Hiện mật khẩu" aria-pressed="false"><i class="bi bi-eye"></i></button>
                    </div>
                </div>
                @include('partials.captcha-widget')
                <button type="submit" class="btn btn-primary btn-lg w-100 login-submit">Đăng nhập <i class="bi bi-arrow-right ms-1"></i></button>
            </form>

            @if($demoAccounts)
            <section class="login-demo" aria-labelledby="login-demo-title">
                <div class="login-divider"><span id="login-demo-title">Đăng nhập nhanh để thử</span></div>
                <div class="login-roles">
                    @foreach($demoAccounts as $role => $account)
                    <form method="post" action="{{ route('login.demo', $role) }}">
                        @csrf
                        <button type="submit" class="login-role login-role-{{ $role }}">
                            <span class="login-role-icon"><i class="bi {{ $account['icon'] }}"></i></span>
                            <span class="login-role-text"><strong>{{ \App\Support\StaffRoles::label($role) }}</strong><small>{{ $account['summary'] }}</small></span>
                            <i class="bi bi-chevron-right login-role-go"></i>
                        </button>
                    </form>
                    @endforeach
                </div>
                <p class="login-demo-note"><i class="bi bi-exclamation-triangle me-1"></i>Chế độ thử đang bật (<code>CAFE_DEMO_LOGIN</code>). Ai mở được trang này cũng vào được, hãy tắt trước khi quán hoạt động thật.</p>
            </section>
            @endif
        </div>

        @if(! $canResetPassword)<p class="login-legal">Quên mật khẩu? Liên hệ chủ quán để được cấp lại.</p>@endif
    </main>
</div>
<script>
document.querySelector('[data-toggle-password]')?.addEventListener('click', (event) => {
    const button = event.currentTarget;
    const input = document.getElementById('login-password');
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(show));
    button.setAttribute('aria-label', show ? 'Ẩn mật khẩu' : 'Hiện mật khẩu');
    button.querySelector('i').className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
});
</script>
</body>
</html>
