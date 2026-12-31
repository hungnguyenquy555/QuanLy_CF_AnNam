@php
    $brand = \App\Support\Brand::color();
    $brandDark = \App\Support\Brand::darkColor();
    $ink = '#2b1a10';
    $font = "'Inter', 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";
    $shopName = $shop['shop_name'];
    $shopSize = mb_strlen($shopName) > 22 ? 28 : (mb_strlen($shopName) > 16 ? 32 : 38);
    $tableSize = (int) min(60, floor(540 / max(1, mb_strlen($table->name) * 0.58)));
    $panel = ['x' => 125, 'y' => 236, 'size' => 380];
    $qrSize = 330;
    $qrX = $panel['x'] + ($panel['size'] - $qrSize) / 2;
    $qrY = $panel['y'] + ($panel['size'] - $qrSize) / 2;
    $unit = $qrSize / $qr['count'];
    $finders = [[0, 0], [$qr['count'] - 7, 0], [0, $qr['count'] - 7]];
    $logoPx = $qr['logo'] * $unit;
    $footer = collect([$shop['shop_phone'] ? 'ĐT '.$shop['shop_phone'] : null, $shop['shop_address'] ?: null])->filter()->implode(' · ') ?: 'Gọi món ngay tại bàn, không cần tải ứng dụng';
@endphp
<svg xmlns="http://www.w3.org/2000/svg" width="{{ \App\Support\TableQrCard::WIDTH }}" height="{{ \App\Support\TableQrCard::HEIGHT }}" viewBox="0 0 {{ \App\Support\TableQrCard::WIDTH }} {{ \App\Support\TableQrCard::HEIGHT }}" font-family="{{ $font }}">
    <defs>
        <filter id="panel-shadow" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="0" dy="10" stdDeviation="14" flood-color="{{ $brandDark }}" flood-opacity=".22"/></filter>
        <linearGradient id="header-fill" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="{{ $brand === \App\Support\Brand::DEFAULT_COLOR ? '#8b5032' : $brand }}"/><stop offset="1" stop-color="{{ $brandDark }}"/></linearGradient>
        <symbol id="cup" viewBox="0 0 64 64"><path fill="currentColor" d="M10 24h36v14c0 9.9-8.1 18-18 18S10 47.9 10 38V24zm36 4h3a8 8 0 0 1 0 16h-4.2a18 18 0 0 0 1.2-4H49a4 4 0 0 0 0-8h-3v-4zM20 6c2 3-2 5 0 9M28 4c2 3-2 6 0 10M36 6c2 3-2 5 0 9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></symbol>
    </defs>
    <rect width="100%" height="100%" fill="#fbf7f2"/>
    <path d="M0 0H630V230Q315 300 0 230Z" fill="url(#header-fill)"/>
    <circle cx="560" cy="40" r="90" fill="#fff" opacity=".05"/>
    <circle cx="40" cy="190" r="70" fill="#fff" opacity=".05"/>
    <circle cx="315" cy="62" r="30" fill="#fff" opacity=".14"/>
    <use href="#cup" x="297" y="44" width="36" height="36" color="#fff"/>
    <text x="315" y="138" text-anchor="middle" font-size="{{ $shopSize }}" font-weight="800" fill="#fff">{{ $shopName }}</text>
    <text x="315" y="176" text-anchor="middle" font-size="16" font-weight="600" letter-spacing="3" fill="#fff" fill-opacity=".82">QUÉT MÃ · XEM MENU · GỌI MÓN</text>

    <rect x="{{ $panel['x'] }}" y="{{ $panel['y'] }}" width="{{ $panel['size'] }}" height="{{ $panel['size'] }}" rx="34" fill="#fff" filter="url(#panel-shadow)"/>
    <g transform="translate({{ $qrX }} {{ $qrY }}) scale({{ $unit }})">
        <path d="{{ $qr['path'] }}" fill="{{ $ink }}" shape-rendering="crispEdges"/>
        @foreach($finders as [$fx, $fy])
            <rect x="{{ $fx + .5 }}" y="{{ $fy + .5 }}" width="6" height="6" rx="1.6" fill="none" stroke="{{ $brand }}" stroke-width="1"/>
            <rect x="{{ $fx + 2 }}" y="{{ $fy + 2 }}" width="3" height="3" rx=".8" fill="{{ $ink }}"/>
        @endforeach
    </g>
    <rect x="{{ 315 - $logoPx / 2 + 3 }}" y="{{ $qrY + $qrSize / 2 - $logoPx / 2 + 3 }}" width="{{ $logoPx - 6 }}" height="{{ $logoPx - 6 }}" rx="14" fill="{{ $brand }}"/>
    <use href="#cup" x="{{ 315 - $logoPx * .3 }}" y="{{ $qrY + $qrSize / 2 - $logoPx * .3 }}" width="{{ $logoPx * .6 }}" height="{{ $logoPx * .6 }}" color="#fff"/>

    <text x="315" y="{{ $panel['y'] + $panel['size'] + 82 }}" text-anchor="middle" font-size="{{ $tableSize }}" font-weight="800" fill="{{ $ink }}">{{ $table->name }}</text>
    @if($areaName)
    <text x="315" y="{{ $panel['y'] + $panel['size'] + 120 }}" text-anchor="middle" font-size="20" font-weight="600" fill="{{ $brand }}" letter-spacing="1">{{ mb_strtoupper($areaName) }}</text>
    @endif
    <line x1="150" y1="800" x2="480" y2="800" stroke="#e3d6c8" stroke-width="2" stroke-dasharray="2 8" stroke-linecap="round"/>
    <text x="315" y="840" text-anchor="middle" font-size="16" fill="#8a7d72">{{ \Illuminate\Support\Str::limit($footer, 60) }}</text>
</svg>
