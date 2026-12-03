<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · An Nam Cafe</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('an-nam-logo.svg') }}">
    <script>try{var t=localStorage.getItem('theme');if(t==='dark'||t==='light')document.documentElement.setAttribute('data-bs-theme',t)}catch(e){}</script>
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}?v={{ @filemtime(public_path('cafe-metis.css')) }}">
</head>
<body class="error-page">
<main class="error-card">
    <img src="{{ asset('an-nam-logo.svg') }}" alt="" width="44" height="44">
    <span class="error-code">{{ $code }}</span>
    <h1>{{ $title }}</h1>
    <p>{{ $message }}</p>
    <div class="d-flex justify-content-center flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="javascript:history.back()"><i class="bi bi-arrow-left me-1"></i> Quay lại</a>
        <a class="btn btn-primary" href="{{ url('/') }}">Về trang chính</a>
    </div>
</main>
</body>
</html>
