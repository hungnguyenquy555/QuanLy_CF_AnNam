<?php

namespace App\Console\Commands;

use App\Domains\System\Services\F07_SecurityBackup\BackupArchive;
use App\Domains\System\Services\F07_SecurityBackup\BackupService;
use App\Support\BackupVault;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('cafe:restore {file? : Tệp sao lưu, bỏ trống để dùng bản mới nhất} {--check : Chỉ mở thử và kiểm tra, không thay dữ liệu} {--force : Khôi phục mà không hỏi lại}')]
#[Description('Kiểm tra một bản sao lưu, hoặc đưa dữ liệu quán về đúng lúc sao lưu')]
class CafeRestore extends Command
{
    private const ROW_LABELS = ['orders' => 'đơn hàng', 'payments' => 'lần thu tiền', 'products' => 'món', 'ingredients' => 'nguyên liệu', 'customers' => 'khách', 'users' => 'tài khoản'];

    public function handle(BackupService $backups, BackupArchive $archive): int
    {
        $file = $this->argument('file') ?? BackupVault::latestLocal();
        if ($file === null || ! is_file($file)) {
            $this->error($file === null ? 'Chưa có bản sao lưu nào trên máy này.' : 'Không thấy tệp '.$file.'.');

            return self::FAILURE;
        }

        try {
            return BackupVault::inTemporaryFolder(fn (string $folder): int => $backups->open($file, $folder, function (string $zip) use ($file, $backups, $archive): int {
                $manifest = $archive->verify($zip);
                $this->describe($file, $manifest);
                if ($this->option('check')) {
                    $this->info('Bản sao lưu dùng được: đủ tệp, dữ liệu không hỏng, số dòng khớp.');

                    return self::SUCCESS;
                }
                BackupArchive::requireSqlite();
                if (! $this->option('force') && ! $this->confirm('Thay toàn bộ dữ liệu hiện tại bằng bản này? Mọi thay đổi sau lúc sao lưu sẽ không còn trên web.')) {
                    $this->warn('Chưa thay đổi gì.');

                    return self::FAILURE;
                }
                $this->line('Dữ liệu trước khi khôi phục được cất tại: '.$this->keepCurrentData($backups, $archive));
                $archive->restore($zip);
                $this->finish($file, $manifest, $archive->appKey($zip));

                return self::SUCCESS;
            }));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function describe(string $file, array $manifest): void
    {
        $counts = collect(self::ROW_LABELS)
            ->filter(fn (string $label, string $table): bool => isset($manifest['rows'][$table]))
            ->map(fn (string $label, string $table): string => number_format($manifest['rows'][$table], 0, ',', '.').' '.$label);
        $this->line('Tệp: '.$file);
        $this->line('Sao lưu lúc: '.Carbon::parse($manifest['created_at'])->timezone(config('app.timezone'))->format('H:i d/m/Y'));
        $this->line('Bên trong: '.$counts->push(count($manifest['files']).' ảnh và giấy tờ')->implode(', ').'.');
    }

    /**
     * The state being replaced is kept too, so a restore can itself be undone.
     */
    private function keepCurrentData(BackupService $backups, BackupArchive $archive): string
    {
        try {
            return $backups->createLocal();
        } catch (Throwable) {
            return $archive->copyDamagedDatabase();
        }
    }

    /**
     * Bring an older backup up to the current version, sign everyone out and leave a trace in the history.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function finish(string $file, array $manifest, ?string $appKey): void
    {
        $this->callSilently('migrate', ['--force' => true]);
        DB::table('sessions')->delete();
        $this->callSilently('cache:clear');
        DB::table('audit_logs')->insert([
            'user_id' => null, 'action' => 'system.backup_restored', 'subject_type' => 'system', 'subject_id' => 0,
            'details' => json_encode(['file' => basename($file), 'backup_from' => $manifest['created_at']], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->info('Đã khôi phục xong. Mọi người cần đăng nhập lại.');
        if ($manifest['app_key_fingerprint'] !== BackupArchive::fingerprint((string) config('app.key'))) {
            $this->warn('Bản sao lưu đến từ máy có APP_KEY khác. Mã xác thực 2 lớp và mật khẩu hộp thư chỉ đọc được khi app/.env dùng đúng khóa cũ'.($appKey === null ? '.' : ', là dòng:'));
            if ($appKey !== null) {
                $this->line('APP_KEY='.$appKey);
            }
        }
    }
}
