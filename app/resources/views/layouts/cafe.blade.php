<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="{{ \App\Support\Brand::barColor('#3b2418') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $shop['shop_name'])</title>
    <link rel="stylesheet" href="{{ asset('guest-app.css') }}?v={{ filemtime(public_path('guest-app.css')) }}">
    <link rel="stylesheet" href="{{ asset('cafe-theme.css') }}?v={{ filemtime(public_path('cafe-theme.css')) }}">
@include('partials.brand-head')
    @stack('head')
</head>
<body class="g-body @yield('body-class')">
@yield('content')
</body>
</html>
