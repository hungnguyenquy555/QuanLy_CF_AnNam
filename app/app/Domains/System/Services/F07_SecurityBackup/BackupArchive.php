<?php

namespace App\Domains\System\Services\F07_SecurityBackup;

use App\Support\BackupVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use SQLite3;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Packs everything needed to bring the shop back into one zip file, and opens it again (F07.12–F07.15): the database,
 * the uploaded photos and documents, and a list with checksums and row counts to prove that nothing is missing.
 */
class BackupArchive
{
    private const MANIFEST = 'manifest.json';

    private const APP_KEY_FILE = 'app-key.txt';

    /**
     * Disks holding files people uploaded: menu photos, logos, contracts, receipts, avatars.
     */
    private const UPLOAD_DISKS = ['public', 'local'];

    /**
     * Tables whose row counts are shown to the owner and compared again after unpacking.
     */
    private const COUNTED_TABLES = ['orders', 'order_items', 'payments', 'products', 'ingredients', 'stock_movements', 'customers', 'users', 'audit_logs'];

    /**
     * Write a backup of the running shop. The application key goes in only when the file will be encrypted.
     *
     * @return array{format: int, created_at: string, driver: string, database: string, database_sha256: string, rows: array<string, int>, app_key_fingerprint: string, files: array<string, string>}
     */
    public function create(string $zipPath, bool $includeAppKey = false): array
    {
        return BackupVault::inTemporaryFolder(function (string $folder) use ($zipPath, $includeAppKey): array {
            $database = $this->exportDatabase($folder);
            $uploads = $this->uploads();
            $manifest = [
                'format' => 1,
                'created_at' => now()->toIso8601String(),
                'driver' => DB::connection()->getDriverName(),
                'database' => basename($database),
                'database_sha256' => hash_file('sha256', $database),
                'rows' => $this->rowCounts($database),
                'app_key_fingerprint' => self::fingerprint((string) config('app.key')),
                'files' => array_map(fn (string $path): string => hash_file('sha256', $path), $uploads),
            ];

            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Không tạo được tệp '.$zipPath.'.');
            }
            $zip->addFile($database, basename($database));
            foreach ($uploads as $entry => $path) {
                $zip->addFile($path, $entry);
            }
            if ($includeAppKey) {
                $zip->addFromString(self::APP_KEY_FILE, (string) config('app.key'));
            }
            $zip->addFromString(self::MANIFEST, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            if (! @$zip->close()) {
                throw new RuntimeException('Không ghi được tệp sao lưu (ổ đĩa đầy?).');
            }

            return $manifest;
        });
    }

    /**
     * Unpack into a temporary folder and check every checksum, the database itself and its row counts.
     *
     * @return array<string, mixed> the backup's own list of contents
     */
    public function verify(string $zipPath): array
    {
        return $this->withUnpacked($zipPath, fn (array $manifest): array => $manifest);
    }

    /**
     * Replace the running SQLite database and the uploaded files with the ones in the backup. Files uploaded after the
     * backup was made are left where they are.
     *
     * @return array<string, mixed> the backup's own list of contents
     */
    public function restore(string $zipPath): array
    {
        self::requireSqlite();

        return $this->withUnpacked($zipPath, function (array $manifest, string $folder): array {
            if ($manifest['driver'] !== 'sqlite') {
                throw new RuntimeException('Bản sao lưu này lấy từ '.$manifest['driver'].', không nạp thẳng vào SQLite được.');
            }
            $live = $this->livePath();
            DB::purge();
            $this->replaceDatabase($folder.DIRECTORY_SEPARATOR.$manifest['database'], $live);
            foreach (array_keys($manifest['files']) as $entry) {
                [, $disk, $name] = explode('/', $entry, 3);
                $stream = fopen($folder.DIRECTORY_SEPARATOR.$entry, 'rb');
                Storage::disk($disk)->writeStream($name, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            return $manifest;
        });
    }

    /**
     * Copy the database files as they are, for a database too damaged to be backed up the normal way.
     */
    public function copyDamagedDatabase(): string
    {
        self::requireSqlite();
        $target = BackupVault::directory().DIRECTORY_SEPARATOR.'du-lieu-hong-'.now()->format('Ymd-His').'.sqlite';
        foreach (['', '-wal', '-shm'] as $part) {
            if (is_file($this->livePath().$part) && ! copy($this->livePath().$part, $target.$part)) {
                throw new RuntimeException('Không chép được dữ liệu hiện tại sang '.$target.'.');
            }
        }

        return $target;
    }

    /**
     * The application key stored in an encrypted backup, needed to read two-factor secrets on another computer.
     */
    public function appKey(string $zipPath): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $key = (string) $zip->getFromName(self::APP_KEY_FILE);
        $zip->close();

        return $key === '' ? null : $key;
    }

    /**
     * A short mark that tells two application keys apart without revealing them.
     */
    public static function fingerprint(string $appKey): string
    {
        // This text is part of the mark stored in every backup made so far: changing it would make them all look foreign.
        return substr(hash('sha256', 'an-nam-app-key|'.$appKey), 0, 12);
    }

    public static function requireSqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Khôi phục tự động chỉ dùng cho SQLite. Với MySQL: giải mã bản sao lưu bằng cafe:backup-decrypt, giải nén rồi nạp tệp database.sql bằng lệnh mysql.');
        }
    }

    private function livePath(): string
    {
        return (string) DB::connection()->getConfig('database');
    }

    private function exportDatabase(string $folder): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => $this->exportSqlite($folder.DIRECTORY_SEPARATOR.'database.sqlite'),
            'mysql', 'mariadb' => $this->exportMysql($folder.DIRECTORY_SEPARATOR.'database.sql'),
            default => throw new RuntimeException('Chưa hỗ trợ sao lưu loại cơ sở dữ liệu này.'),
        };
    }

    /**
     * A consistent copy taken while the shop keeps selling, including writes still waiting in the -wal file.
     */
    private function exportSqlite(string $target): string
    {
        DB::statement('VACUUM INTO ?', [$target]);

        return $target;
    }

    private function exportMysql(string $target): string
    {
        $database = DB::connection()->getConfig();
        $binary = collect([
            config('cafe.backup.mysqldump'),
            'C:/Program Files/MySQL/MySQL Server 8.4/bin/mysqldump.exe',
            'mysqldump',
        ])->first(fn (?string $path): bool => $path !== null && ($path === 'mysqldump' || is_file($path)));

        $process = new Process([
            $binary,
            '--host='.$database['host'],
            '--port='.$database['port'],
            '--user='.$database['username'],
            '--single-transaction',
            '--quick',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file='.$target,
            $database['database'],
        ], null, ['MYSQL_PWD' => (string) ($database['password'] ?? '')]);
        $process->setTimeout(300);
        try {
            $process->run();
        } catch (ProcessStartFailedException $exception) {
            throw new RuntimeException('Không tìm thấy mysqldump: '.$exception->getMessage(), previous: $exception);
        }
        if (! $process->isSuccessful() || ! is_file($target) || filesize($target) === 0) {
            throw new RuntimeException('mysqldump báo lỗi: '.trim($process->getErrorOutput()));
        }

        return $target;
    }

    /**
     * Every uploaded file except earlier backups, also when new backups go to another folder than the usual one.
     *
     * @return array<string, string> name inside the backup => path on this computer
     */
    private function uploads(): array
    {
        $backupFolders = array_map(
            fn (string $folder): string => realpath($folder).DIRECTORY_SEPARATOR,
            array_filter([BackupVault::directory(), Storage::disk('local')->path('backups')], 'is_dir'),
        );
        $files = [];
        foreach (self::UPLOAD_DISKS as $disk) {
            foreach (Storage::disk($disk)->allFiles() as $name) {
                $path = Storage::disk($disk)->path($name);
                if (basename($name) !== '.gitignore' && ! Str::startsWith((string) realpath($path), $backupFolders)) {
                    $files['files/'.$disk.'/'.$name] = $path;
                }
            }
        }

        return $files;
    }

    /**
     * @param  callable(array<string, mixed>, string): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function withUnpacked(string $zipPath, callable $callback): array
    {
        return BackupVault::inTemporaryFolder(function (string $folder) use ($zipPath, $callback): array {
            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Không mở được tệp sao lưu: tệp bị hỏng hoặc không phải bản sao lưu của phần mềm này.');
            }
            $manifest = json_decode((string) $zip->getFromName(self::MANIFEST), true);
            $isExtracted = is_array($manifest) && @$zip->extractTo($folder);
            $zip->close();
            if (! $isExtracted || ! isset($manifest['database'], $manifest['database_sha256'], $manifest['driver'], $manifest['files'], $manifest['rows'])) {
                throw new RuntimeException('Tệp sao lưu bị hỏng hoặc thiếu bảng kê nội dung.');
            }

            foreach ([$manifest['database'] => $manifest['database_sha256']] + $manifest['files'] as $entry => $checksum) {
                $path = $folder.DIRECTORY_SEPARATOR.$entry;
                if (! is_file($path) || ! hash_equals($checksum, (string) hash_file('sha256', $path))) {
                    throw new RuntimeException('Bản sao lưu bị thiếu hoặc hỏng phần "'.$entry.'".');
                }
            }
            if ($manifest['driver'] === 'sqlite') {
                $this->checkSqlite($folder.DIRECTORY_SEPARATOR.$manifest['database'], $manifest['rows']);
            }

            return $callback($manifest, $folder);
        });
    }

    /**
     * @param  array<string, int>  $expectedRows
     */
    private function checkSqlite(string $path, array $expectedRows): void
    {
        $database = $this->openSqlite($path);
        $verdict = $database->querySingle('PRAGMA integrity_check');
        $database->close();
        if ($verdict !== 'ok') {
            throw new RuntimeException('Cơ sở dữ liệu trong bản sao lưu bị hỏng: '.$verdict);
        }
        if ($this->rowCounts($path) != $expectedRows) {
            throw new RuntimeException('Số dòng dữ liệu trong bản sao lưu không khớp bảng kê.');
        }
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(string $databasePath): array
    {
        if (! str_ends_with($databasePath, '.sqlite')) {
            return [];
        }
        $database = $this->openSqlite($databasePath);
        $rows = [];
        foreach (self::COUNTED_TABLES as $table) {
            if ($database->querySingle("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = '".$table."'") === 1) {
                $rows[$table] = (int) $database->querySingle('SELECT count(*) FROM "'.$table.'"');
            }
        }
        $database->close();

        return $rows;
    }

    private function replaceDatabase(string $snapshot, string $live): void
    {
        $source = $this->openSqlite($snapshot);
        $target = null;
        try {
            $target = $this->openSqlite($live);
            $isReplaced = $source->backup($target);
        } catch (Throwable) {
            $isReplaced = false;
        } finally {
            $target?->close();
            $source->close();
        }
        if ($isReplaced) {
            return;
        }

        // SQLite cannot write into a badly damaged file: take its place instead.
        foreach (['', '-wal', '-shm'] as $part) {
            if (is_file($live.$part) && ! @unlink($live.$part)) {
                throw new RuntimeException('Cơ sở dữ liệu đang được dùng nên chưa thay được. Hãy tắt web rồi chạy lại lệnh khôi phục.');
            }
        }
        if (! copy($snapshot, $live)) {
            throw new RuntimeException('Không ghi được cơ sở dữ liệu tại '.$live.'.');
        }
    }

    private function openSqlite(string $path): SQLite3
    {
        $database = new SQLite3($path);
        $database->enableExceptions(true);
        $database->busyTimeout(10000);

        return $database;
    }
}
