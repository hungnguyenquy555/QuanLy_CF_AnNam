<?php

namespace App\Console\Commands;

use App\Domains\System\Services\F07_SecurityBackup\BackupService;
use App\Support\BackupVault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('cafe:backup {--keep=30 : Số bản sao lưu gần nhất được giữ lại, 0 để giữ tất cả} {--if-missing : Chỉ làm phần còn thiếu của hôm nay}')]
#[Description('Sao lưu dữ liệu và ảnh, giấy tờ đã tải lên; mã hóa (CAFE_BACKUP_KEY) và gửi bản sao ra ngoài máy (CAFE_BACKUP_DISK)')]
class CafeBackup extends Command
{
    /**
     * Report failure when no copy left this computer: a backup on the same disk does not survive a broken disk.
     */
    public function handle(BackupService $backups): int
    {
        $onlyWhatIsMissing = (bool) $this->option('if-missing');
        if ($onlyWhatIsMissing && BackupVault::disk() === null && BackupVault::hasBackupFromToday()) {
            $this->line('Hôm nay đã có bản sao lưu.');

            return self::SUCCESS;
        }

        try {
            $result = $backups->run(max(0, (int) $this->option('keep')), $onlyWhatIsMissing);
        } catch (Throwable $exception) {
            $this->error('Sao lưu thất bại: '.$exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Đã sao lưu và mở thử thành công: '.$result['path']);
        $this->line('SHA-256: '.hash_file('sha256', $result['path']));
        if ($result['removed'] > 0) {
            $this->line('Đã xóa '.$result['removed'].' bản sao lưu cũ.');
        }
        if ($result['offsite'] !== null) {
            $this->info('Đã gửi bản mã hóa ra ổ "'.BackupVault::disk().'": '.$result['offsite'].' (đã đọc lại, khớp từng byte).');

            return self::SUCCESS;
        }
        $this->warn($result['offsite_error'] !== null
            ? 'Chưa gửi được bản sao ra ngoài máy: '.$result['offsite_error']
            : 'Bản sao lưu mới chỉ nằm trên máy này. Chọn nơi cất ngoài máy bằng lệnh: php artisan cafe:backup-setup "E:\SaoLuuAnNam"');

        return self::FAILURE;
    }
}
