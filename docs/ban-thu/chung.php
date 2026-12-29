<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Bản thử An Nam Café (http://localhost:8123/login): cùng mã nguồn với web thật, dữ liệu để riêng trong du-lieu/.
 * du-lieu/ là bản sao có tên khách và nhân viên của quán nên không đưa lên GitHub (xem .gitignore).
 */
const BAN_THU_CONG = 8123;

function choThu(string $phan = ''): string
{
    return str_replace('\\', '/', __DIR__).($phan === '' ? '' : '/'.$phan);
}

function maNguonThu(): string
{
    return str_replace('\\', '/', dirname(__DIR__, 2)).'/app';
}

/** Đặt biến môi trường cho bản thử, kể cả nơi để bộ nhớ đệm cấu hình, để không bao giờ dùng nhầm dữ liệu quán thật. */
function datMoiTruongThu(string $coSoDuLieu): void
{
    foreach (['kho/app/public', 'kho/app/private', 'kho/framework/cache/data', 'kho/framework/sessions', 'kho/framework/views', 'kho/logs', 'dem', 'sao-luu', 'sao-luu-ngoai'] as $con) {
        if (! is_dir(choThu("du-lieu/$con"))) {
            mkdir(choThu("du-lieu/$con"), 0777, true);
        }
    }
    foreach ([
        'APP_ENV' => 'local', 'APP_URL' => 'http://localhost:'.BAN_THU_CONG,
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $coSoDuLieu, 'DB_URL' => '',
        'SESSION_COOKIE' => 'thu_annam', 'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array',
        'CAFE_DEMO_LOGIN' => 'true', 'CAFE_REQUIRE_OWNER_2FA' => 'false',
        'CAFE_BACKUP_PATH' => choThu('du-lieu/sao-luu'), 'CAFE_BACKUP_OFFSITE_PATH' => choThu('du-lieu/sao-luu-ngoai'),
        'APP_CONFIG_CACHE' => choThu('du-lieu/dem/config.php'), 'APP_ROUTES_CACHE' => choThu('du-lieu/dem/routes.php'), 'APP_EVENTS_CACHE' => choThu('du-lieu/dem/events.php'),
        'LARAVEL_STORAGE_PATH' => choThu('du-lieu/kho'),
    ] as $ten => $giaTri) {
        putenv("$ten=$giaTri");
        $_ENV[$ten] = $_SERVER[$ten] = $giaTri;
    }
}

/** Chạy các migration mà bản thử còn thiếu so với mã nguồn; dữ liệu đang có giữ nguyên. */
function nangCapBanThu(string $coSoDuLieu): void
{
    datMoiTruongThu($coSoDuLieu);
    require_once maNguonThu().'/vendor/autoload.php';
    $app = require maNguonThu().'/bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();
    chanNgoaiBanThu();
    Artisan::call('migrate', ['--force' => true]);
    echo trim(preg_replace('/\s+/', ' ', Artisan::output()))."\n";
}

/** Dừng ngay nếu ứng dụng không trỏ vào thư mục dữ liệu của bản thử. */
function chanNgoaiBanThu(): void
{
    if (! str_starts_with(str_replace('\\', '/', (string) DB::connection()->getDatabaseName()), choThu('du-lieu/'))) {
        throw new RuntimeException('Dừng: ứng dụng không trỏ vào dữ liệu bản thử.');
    }
}
