<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'An Nam Cafe')</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('an-nam-logo.svg') }}">
    <style>
        :root{font-family:system-ui,-apple-system,Segoe UI,sans-serif;color:#2b251e;background:#f7f3ed;font-size:16px}
        *{box-sizing:border-box}body{margin:0}a{color:#7b3f25;text-decoration:none}a:hover{text-decoration:underline}
        header{background:#3a241c;color:#fff;padding:14px max(18px,calc((100vw - 1180px)/2));display:flex;align-items:center;justify-content:space-between;gap:16px}
        header a{color:#fff}header strong{font-family:Georgia,serif;font-size:1.4rem;letter-spacing:.04em}.public-brand{display:flex;align-items:center;gap:11px}.public-brand img{width:42px;height:42px;flex:none}
        nav{display:flex;gap:18px;align-items:center}main{max-width:1180px;margin:0 auto;padding:28px 18px 60px}
        h1,h2,h3{font-family:Georgia,serif;line-height:1.2}h1{font-size:2.2rem;margin:0 0 8px}h2{font-size:1.45rem}
        .muted{color:#6c6259}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:16px}
        .card{background:#fff;border:1px solid #e6ddd1;border-radius:16px;padding:20px;box-shadow:0 5px 18px #3a241c0a}
        .section{margin-top:32px}.row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
        .stack{display:grid;gap:12px}.pill{display:inline-block;border-radius:999px;padding:5px 11px;background:#eee1d2;color:#6e3d28;font-size:.88rem;font-weight:600}
        .pill.pending{background:#fff0c2;color:#74510b}.pill.ready{background:#dff3dc;color:#236532}.pill.bad{background:#fbe3df;color:#a43629}
        button,.button{appearance:none;border:0;border-radius:10px;background:#8b4b2c;color:white;padding:11px 16px;font:inherit;font-weight:650;cursor:pointer;display:inline-block;text-align:center}
        button:hover,.button:hover{background:#6e361f;text-decoration:none}button.secondary,.button.secondary{background:#eee5d9;color:#3a241c}
        button.danger{background:#a83e35}button:disabled{opacity:.5;cursor:not-allowed}
        input,select,textarea{font:inherit;border:1px solid #cfc2b4;border-radius:9px;padding:10px;background:white;color:#2b251e;max-width:100%}
        input[type=number]{width:90px}input[type=checkbox]{width:auto}textarea{width:100%;min-height:65px}label{display:grid;gap:6px;font-weight:600}
        form.inline{display:inline-flex;align-items:center;gap:8px}.notice{padding:13px 16px;border-radius:10px;margin:16px 0;background:#e5f2df;color:#275331}
        .notice.error{background:#fbe3df;color:#8a2b22}.list{width:100%;border-collapse:collapse;background:#fff}
        .list th,.list td{padding:12px;border-bottom:1px solid #eadfd4;text-align:left;vertical-align:top}.list th{background:#f3ebe1}
        .price{font-weight:750;color:#803d24}.nowrap{white-space:nowrap}.actions{display:flex;gap:8px;flex-wrap:wrap}
        @media(max-width:650px){header{align-items:flex-start;flex-direction:column}nav{flex-wrap:wrap}h1{font-size:1.8rem}.list{display:block;overflow-x:auto}}
    </style>
    @if(auth()->check() && !(request()->is('qr/*') || request()->is('request/*')))<link rel="stylesheet" href="{{ asset('dashboard.css') }}">@endif
    @if(request()->is('qr/*') || request()->is('request/*'))<link rel="stylesheet" href="{{ asset('guest-order.css') }}">@endif
    @stack('head')
</head>
<body class="{{ auth()->check() && !(request()->is('qr/*') || request()->is('request/*')) ? 'dashboard-body' : ((request()->is('qr/*') || request()->is('request/*')) ? 'qr-body' : 'guest-body') }}">
@if(auth()->check() && !(request()->is('qr/*') || request()->is('request/*')))
<div class="app-shell">
    <aside class="sidebar">
        <a class="brand" href="{{ route('staff.dashboard') }}"><img class="brand-logo" src="{{ asset('an-nam-logo.svg') }}" alt="" width="36" height="36"><span><strong>An Nam Café</strong><small>HỆ THỐNG QUẢN LÝ</small></span></a>
        <div class="nav-caption">KHÔNG GIAN LÀM VIỆC</div>
        <nav class="side-nav" aria-label="Điều hướng chính">
            <a class="nav-link {{ request()->is('staff*') ? 'active' : '' }}" href="{{ route('staff.dashboard') }}"><span class="nav-symbol">◫</span> Vận hành</a>
            @if(auth()->user()->role === 'owner')
                <a class="nav-link {{ request()->is('admin*') ? 'active' : '' }}" href="{{ route('admin.dashboard') }}"><span class="nav-symbol">▦</span> Quản trị</a>
            @endif
        </nav>
        <div class="sidebar-bottom">
            <div class="nav-caption">TÀI KHOẢN</div>
            <a class="nav-link {{ request()->is('account*') ? 'active' : '' }}" href="{{ route('account.password') }}"><span class="nav-symbol">⚙</span> Đổi mật khẩu</a>
            <form action="/logout" method="post">@csrf <button class="nav-link logout-link" type="submit"><span class="nav-symbol">↪</span> Đăng xuất</button></form>
        </div>
    </aside>
    <div class="app-content">
        <header class="topbar">
            <div class="topbar-context"><span class="topbar-overline">AN NAM CAFE</span><strong>@yield('topbar', 'Tổng quan')</strong></div>
            <details class="user-menu">
                <summary class="topbar-user"><span class="user-avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span><span><strong>{{ auth()->user()->name }}</strong><small>{{ ['owner'=>'Chủ quán','cashier'=>'Quầy / thu ngân','barista'=>'Pha chế'][auth()->user()->role] ?? 'Nhân viên' }}</small></span><span class="user-chevron">⌄</span></summary>
                <div class="user-dropdown">
                    <a href="{{ route('account.password') }}">Đổi mật khẩu</a>
                    <form action="/logout" method="post">@csrf <button type="submit">Đăng xuất</button></form>
                </div>
            </details>
        </header>
        <main class="dashboard-main">
            @if(session('success')) <div class="notice">{{ session('success') }}</div> @endif
            @if($errors->any()) <div class="notice error"><strong>Cần kiểm tra:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
            @yield('content')
        </main>
    </div>
</div>
@else
<header><a class="public-brand" href="{{ url('/') }}"><img src="{{ asset('an-nam-logo.svg') }}" alt="" width="42" height="42"><strong>An Nam Café</strong></a></header>
<main>
    @if(session('success')) <div class="notice">{{ session('success') }}</div> @endif
    @if($errors->any()) <div class="notice error"><strong>Cần kiểm tra:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    @yield('content')
</main>
@endif
</body>
</html>
