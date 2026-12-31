<?php

namespace App\Support;

use Carbon\Carbon;
use Dotenv\Dotenv;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOException;
use RuntimeException;

/**
 * The demo shop shown to people who may buy the software, kept away from the real shop on the same computer.
 *
 * It lives in its own folder with its own database, uploads, caches and application key, and every command and web page of
 * it runs in a separate PHP process that never reads the real shop's .env. What goes into it is in CleanDemoShop.
 */
class CleanDemo
{
    public const SHOP_NAME = 'Cà phê Mẫu';

    public const PORT = 8126;

    /**
     * Every address and phone number in the demo is one of these; anything else means real data got in.
     */
    public const EMAIL_DOMAINS = ['quanmau.test', 'example.com'];

    public const PHONE_PATTERN = '/^0900000\d{3}$/';

    /**
     * Setting that says until when the demo has figures. Only a database made here has it.
     */
    public const MARK = 'clean_demo_until';

    private const NOTE = 'ban-demo.txt';

    /**
     * The folder asked for, or the usual one: inside storage, so it is neither in Git nor in the shop's backups.
     */
    public static function folder(?string $asked): string
    {
        return rtrim(str_replace('\\', '/', $asked ?: storage_path('app/demo')), '/');
    }

    public static function database(string $folder): string
    {
        return $folder.'/quan-mau.sqlite';
    }

    /**
     * Until when the demo in this folder has figures, or null when there is no demo made here.
     */
    public static function until(string $folder): ?Carbon
    {
        if (! is_file(self::database($folder))) {
            return null;
        }
        try {
            $found = (new PDO('sqlite:'.self::database($folder), options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]))
                ->query('select value from settings where key = \''.self::MARK.'\'')->fetchColumn();
        } catch (PDOException) {
            return null;
        }

        return $found ? Carbon::parse($found) : null;
    }

    /**
     * Why the demo must not be written to this folder, or null when it may be.
     */
    public static function refusal(string $folder): ?string
    {
        $used = (string) config('database.connections.'.config('database.default').'.database');
        if (self::isSameFile(self::database($folder), $used)) {
            return 'Tệp này đang là dữ liệu của quán. Hãy chọn thư mục khác.';
        }
        if (is_dir($folder) && ! is_file($folder.'/'.self::NOTE) && count(scandir($folder)) > 2) {
            return 'Thư mục này đang có tệp khác. Hãy chọn một thư mục trống.';
        }

        return null;
    }

    /**
     * Whether two paths lead to one file, also through another spelling, a link or a mapped drive.
     */
    private static function isSameFile(string $first, string $second): bool
    {
        $name = fn (string $path): string => strtolower(str_replace('\\', '/', realpath($path) ?: $path));
        if ($name($first) === $name($second)) {
            return true;
        }
        $a = is_file($first) ? stat($first) : false;
        $b = is_file($second) ? stat($second) : false;

        return $a && $b && $a['ino'] !== 0 && [$a['dev'], $a['ino']] === [$b['dev'], $b['ino']];
    }

    public static function prepareFolder(string $folder): void
    {
        foreach (['kho/app/public', 'kho/app/private', 'kho/framework/cache/data', 'kho/framework/sessions', 'kho/framework/views', 'kho/logs'] as $part) {
            File::ensureDirectoryExists($folder.'/'.$part);
        }
        file_put_contents($folder.'/'.self::NOTE, "Quán mẫu do lệnh cafe:make-clean-demo dựng, không có dữ liệu của quán thật. Xóa cả thư mục này lúc nào cũng được.\n");
        if (! is_file($folder.'/khoa.txt')) {
            file_put_contents($folder.'/khoa.txt', 'base64:'.base64_encode(random_bytes(32)));
        }
    }

    /**
     * A PHP process of the demo. Everything the real shop's .env sets is taken out of its environment first, so its
     * mailbox, keys and backup place cannot leak in; what the demo needs is then set here.
     *
     * @param  array<int, string>  $arguments
     */
    public static function process(string $folder, string $database, array $arguments, int $port = self::PORT): PendingProcess
    {
        $envFile = app()->environmentFilePath();
        $inherited = is_file($envFile) ? array_keys(Dotenv::parse((string) file_get_contents($envFile))) : [];
        $own = [
            'CAFE_ENV_PATH' => $folder, 'LARAVEL_STORAGE_PATH' => $folder.'/kho', 'VIEW_COMPILED_PATH' => $folder.'/kho/framework/views',
            'APP_CONFIG_CACHE' => $folder.'/config.php', 'APP_ROUTES_CACHE' => $folder.'/routes.php', 'APP_EVENTS_CACHE' => $folder.'/events.php',
            'APP_NAME' => self::SHOP_NAME, 'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => trim((string) file_get_contents($folder.'/khoa.txt')),
            'APP_URL' => 'http://localhost:'.$port, 'APP_LOCALE' => 'vi', 'APP_TIMEZONE' => (string) config('app.timezone'), 'BCRYPT_ROUNDS' => '4',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '',
            'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'database', 'SESSION_COOKIE' => 'quan_mau', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'single',
            'MAIL_MAILER' => 'array', 'MAIL_FROM_ADDRESS' => 'quan@quanmau.test',
            'CAFE_DEMO_LOGIN' => 'true', 'CAFE_REQUIRE_OWNER_2FA' => 'false',
            'CAFE_BACKUP_KEY' => '', 'CAFE_BACKUP_DISK' => '', 'CAFE_BACKUP_PATH' => $folder.'/sao-luu', 'CAFE_BACKUP_OFFSITE_PATH' => $folder.'/sao-luu-ngoai',
        ];

        return Process::path(base_path())->env($own + array_fill_keys($inherited, false))
            ->command([PHP_BINARY, '-d', 'memory_limit=1G', ...$arguments]);
    }

    /**
     * The demo's web server. Pictures sent to it stay in the demo's folder; scripts/demo-router.php serves them from there.
     */
    public static function server(string $folder, int $port, string $listen = '0.0.0.0'): PendingProcess
    {
        return self::process($folder, self::database($folder), ['-S', $listen.':'.$port, '-t', public_path(), base_path('../scripts/demo-router.php')], $port)
            ->forever()->quietly();
    }

    /**
     * Stops when this process is not one of the demo's own: checked before the first row is written.
     */
    public static function assertOwnProcess(): void
    {
        $folder = (string) getenv('CAFE_ENV_PATH');
        $inside = fn (string $path): bool => $folder !== '' && str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $folder).'/');
        if (! $inside((string) DB::connection()->getDatabaseName()) || ! $inside(storage_path()) || app()->environmentPath() !== $folder) {
            throw new RuntimeException('Dừng: lệnh này chỉ chạy bên trong cafe:make-clean-demo.');
        }
    }

    /**
     * What is wrong with the finished demo; empty when it may be shown to anyone.
     *
     * @return array<int, string>
     */
    public static function problems(): array
    {
        $problems = [];
        foreach (Schema::getTables() as $table) {
            foreach (DB::table($table['name'])->cursor() as $row) {
                foreach ((array) $row as $column => $value) {
                    if (is_string($value) && ($found = self::foreignText($value)) !== null) {
                        $problems[$table['name'].'.'.$column] = $table['name'].'.'.$column.': '.$found;
                    }
                }
            }
        }
        if (DB::select('PRAGMA foreign_key_check') !== []) {
            $problems[] = 'Có dòng trỏ tới dữ liệu không tồn tại.';
        }
        if (DB::table('ingredients')->where('stock_milli', '<', 0)->orWhere('reserved_milli', '<', 0)->exists()) {
            $problems[] = 'Có nguyên liệu bị âm kho.';
        }
        $moved = DB::table('stock_movements')->groupBy('ingredient_id')->selectRaw('ingredient_id, sum(change_milli) total')->pluck('total', 'ingredient_id');
        foreach (DB::table('ingredients')->get(['id', 'name', 'stock_milli']) as $ingredient) {
            if ((int) $ingredient->stock_milli !== (int) ($moved[$ingredient->id] ?? 0)) {
                $problems[] = 'Tồn kho '.$ingredient->name.' không khớp sổ kho.';
            }
        }
        foreach (DB::table('orders')->where('status', 'completed')->get() as $order) {
            if ((int) OrderLedger::summary($order)['outstanding'] !== 0) {
                $problems[] = 'Đơn #'.$order->id.' đã xong mà chưa thu đủ tiền.';
            }
        }

        return array_values($problems);
    }

    /**
     * An address, phone number or shop name that does not belong in the demo, or null.
     */
    public static function foreignText(string $text): ?string
    {
        preg_match_all('/[\w.+-]+@([\w-]+(?:\.[\w-]+)+)/u', $text, $emails, PREG_SET_ORDER);
        foreach ($emails as [$email, $domain]) {
            if (! in_array(strtolower($domain), self::EMAIL_DOMAINS, true)) {
                return 'email lạ '.$email;
            }
        }
        preg_match_all('/(?<![\w.-])(?:\+?84|0)(?:[ .-]?\d){9}(?![\w-])/u', $text, $phones);
        foreach ($phones[0] as $phone) {
            $digits = preg_replace('/^\+?84/', '0', preg_replace('/[^\d+]/', '', $phone));
            if (preg_match(self::PHONE_PATTERN, $digits) !== 1) {
                return 'số điện thoại lạ '.$phone;
            }
        }

        return preg_match('/(?<!\p{L})an[ _-]?nam(?!\p{L})|annam/iu', $text, $name) === 1 ? 'tên quán thật "'.$name[0].'"' : null;
    }
}
