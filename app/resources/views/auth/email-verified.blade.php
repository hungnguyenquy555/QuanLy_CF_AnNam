<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Xác thực email · {{ $shop['shop_name'] }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('an-nam-logo.svg') }}">
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}">
</head>
<body>
<div class="auth-layout">
    <main class="auth-main">
        <div class="auth-topbar">
            <a class="auth-brand" href="{{ url('/') }}">
                <img src="{{ asset('an-nam-logo.svg') }}" alt="">
                <span>{{ $shop['shop_name'] }}</span>
            </a>
        </div>
        <div class="auth-body">
            @if($valid)
                <div class="auth-heading">
                    <h1><i class="bi bi-patch-check-fill text-success me-2"></i>Đã xác thực email</h1>
                    <p>Cảm ơn {{ $name }}. Email tài khoản của bạn đã được xác thực, bạn có thể đăng nhập bình thường.</p>
                </div>
            @else
                <div class="auth-heading">
                    <h1><i class="bi bi-x-circle-fill text-danger me-2"></i>Link không còn dùng được</h1>
                    <p>Link này đã hết hạn hoặc email tài khoản đã đổi. Đăng nhập để nhận link mới, hoặc nhờ chủ quán gửi lại.</p>
                </div>
            @endif
            <a class="btn btn-primary w-100" href="{{ route('login') }}">Đến trang đăng nhập</a>
        </div>
    </main>
</div>
</body>
</html>
