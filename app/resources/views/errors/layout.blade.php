<!doctype html>
<html lang="vi" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · An Nam Cafe</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('an-nam-logo.svg') }}">
    <link rel="stylesheet" href="{{ asset('vendor/metis/metis-cafe.css') }}">
    <link rel="stylesheet" href="{{ asset('cafe-metis.css') }}">
</head>
<body class="bg-body-tertiary">
<main class="min-vh-100 d-flex align-items-center justify-content-center p-4">
    <div class="card text-center" style="max-width:440px;width:100%">
        <div class="card-body p-4">
            <img src="{{ asset('an-nam-logo.svg') }}" alt="" width="48" height="48" class="mb-3">
            <p class="text-muted small mb-1">Mã lỗi {{ $code }}</p>
            <h1 class="h4 mb-2">{{ $title }}</h1>
            <p class="text-muted mb-4">{{ $message }}</p>
            <div class="d-flex justify-content-center gap-2">
                <a class="btn btn-outline-secondary" href="javascript:history.back()">Quay lại</a>
                <a class="btn btn-primary" href="{{ url('/') }}">Về trang chính</a>
            </div>
        </div>
    </div>
</main>
</body>
</html>
