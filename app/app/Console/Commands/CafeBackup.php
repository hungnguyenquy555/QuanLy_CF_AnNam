<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

#[Signature('cafe:backup {--keep=30 : Số bản sao lưu gần nhất được giữ lại, 0 để giữ tất cả}')]
#[Description('Sao lưu cơ sở dữ liệu MySQL vào thư mục riêng của ứng dụng')]
class CafeBackup extends Command
{
    /**
     * Dump the database, then remove backups older than the newest --keep files.
     */
    public function handle(): int
    {
        if (config('database.default') !== 'mysql') {
            $this->error('Lệnh sao lưu hiện hỗ trợ kết nối MySQL.');

            return self::FAILURE;
        }

        $database = config('database.connections.mysql');
        $binary = collect([
            env('MYSQLDUMP_BINARY'),
            'C:/Program Files/MySQL/MySQL Server 8.4/bin/mysqldump.exe',
            'mysqldump',
        ])->first(fn (?string $path) => $path !== null && ($path === 'mysqldump' || is_file($path)));
        $directory = storage_path('app/private/backups');
        File::ensureDirectoryExists($directory);
        $filename = 'an-nam-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql';
        $path = $directory.DIRECTORY_SEPARATOR.$filename;

        $process = new Process([
            $binary,
            '--host='.$database['host'],
            '--port='.$database['port'],
            '--user='.$database['username'],
            '--single-transaction',
            '--quick',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file='.$path,
            $database['database'],
        ], null, ['MYSQL_PWD' => (string) ($database['password'] ?? '')]);
        $process->setTimeout(300);
        try {
            $process->run();
        } catch (ProcessStartFailedException $exception) {
            $this->error('Không tìm thấy mysqldump: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! $process->isSuccessful() || ! is_file($path) || filesize($path) === 0) {
            File::delete($path);
            $this->error('Sao lưu thất bại: '.trim($process->getErrorOutput()));

            return self::FAILURE;
        }

        $this->info('Đã sao lưu: '.$path);
        $this->line('SHA-256: '.hash_file('sha256', $path));

        $removed = $this->pruneOldBackups($directory, max(0, (int) $this->option('keep')));
        if ($removed > 0) {
            $this->line('Đã xóa '.$removed.' bản sao lưu cũ.');
        }

        return self::SUCCESS;
    }

    /**
     * Keep only the newest backups; file names start with a sortable timestamp.
     */
    private function pruneOldBackups(string $directory, int $keep): int
    {
        if ($keep === 0) {
            return 0;
        }
        $backups = collect(File::glob($directory.DIRECTORY_SEPARATOR.'an-nam-*.sql'))->sort()->values();
        $outdated = $backups->slice(0, max(0, $backups->count() - $keep));
        $outdated->each(fn (string $file) => File::delete($file));

        return $outdated->count();
    }
}
