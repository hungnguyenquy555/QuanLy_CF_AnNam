<?php

/**
 * Bản thực hành An Nam Café: dùng đúng mã nguồn của web thật nhưng dữ liệu, ảnh tải lên và bộ nhớ đệm để riêng.
 * Mọi tệp PHP trong thư mục này nạp tệp này trước tiên.
 */
const THUC_HANH_CONG = 8125;

function duongDan(string $phan = ''): string
{
    return str_replace('\\', '/', __DIR__).($phan === '' ? '' : '/'.$phan);
}

function maNguon(): string
{
    return str_replace('\\', '/', dirname(__DIR__, 2)).'/app';
}

/** Đặt mọi biến môi trường của bản thực hành, để không bao giờ chạm vào dữ liệu thật. */
function datMoiTruong(string $coSoDuLieu): void
{
    $kho = duongDan('du-lieu/kho');
    foreach (['', '/app/public', '/app/private', '/framework/cache/data', '/framework/sessions', '/framework/views', '/logs'] as $con) {
        if (! is_dir($kho.$con)) {
            mkdir($kho.$con, 0777, true);
        }
    }
    $dem = duongDan('du-lieu/dem');
    if (! is_dir($dem)) {
        mkdir($dem, 0777, true);
    }
    $bien = [
        'APP_ENV' => 'local', 'APP_DEBUG' => 'true', 'APP_URL' => 'http://localhost:'.THUC_HANH_CONG,
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $coSoDuLieu, 'DB_URL' => '',
        'SESSION_COOKIE' => 'thuc_hanh_annam', 'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
        'MAIL_MAILER' => 'array', 'CAFE_DEMO_LOGIN' => 'false', 'CAFE_REQUIRE_OWNER_2FA' => 'false',
        'CAFE_BACKUP_PATH' => duongDan('du-lieu/sao-luu'), 'CAFE_BACKUP_OFFSITE_PATH' => duongDan('du-lieu/sao-luu-ngoai'),
        'APP_CONFIG_CACHE' => $dem.'/config.php', 'APP_ROUTES_CACHE' => $dem.'/routes.php', 'APP_EVENTS_CACHE' => $dem.'/events.php',
        'LARAVEL_STORAGE_PATH' => $kho,
    ];
    foreach ($bien as $ten => $giaTri) {
        putenv("$ten=$giaTri");
        $_ENV[$ten] = $_SERVER[$ten] = $giaTri;
    }
}

/** Dừng ngay nếu ứng dụng không trỏ vào dữ liệu thực hành. */
function chanDuLieuThat(): void
{
    $dangDung = str_replace('\\', '/', (string) Illuminate\Support\Facades\DB::connection()->getDatabaseName());
    if (! str_starts_with($dangDung, duongDan('du-lieu/'))) {
        throw new RuntimeException('Dừng: ứng dụng không trỏ vào dữ liệu thực hành.');
    }
}
