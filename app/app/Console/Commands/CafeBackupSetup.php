<?php

namespace App\Console\Commands;

use App\Support\BackupVault;
use App\Support\EnvFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('cafe:backup-setup {folder : Thư mục trên USB, ổ cứng rời hoặc thư mục Google Drive/OneDrive}')]
#[Description('Chọn nơi cất bản sao lưu ngoài máy, tạo khóa mã hóa nếu chưa có rồi sao lưu ngay')]
class CafeBackupSetup extends Command
{
    public function handle(): int
    {
        $folder = rtrim(str_replace('\\', '/', trim((string) $this->argument('folder'))), '/');
        if (! is_dir($folder) && ! @mkdir($folder, recursive: true)) {
            $this->error('Không mở được thư mục '.$folder.'. Kiểm tra USB đã cắm hoặc Google Drive đã đăng nhập chưa.');

            return self::FAILURE;
        }
        $project = strtolower(str_replace('\\', '/', (string) realpath(base_path('..'))));
        if (str_starts_with(strtolower(str_replace('\\', '/', (string) realpath($folder))).'/', $project.'/')) {
            $this->error('Thư mục này nằm trong chính dự án: hỏng máy là mất cả hai. Hãy chọn USB, ổ cứng rời hoặc thư mục đồng bộ.');

            return self::FAILURE;
        }
        if (@file_put_contents($folder.'/.an-nam-ghi-thu', 'ok') === false) {
            $this->error('Không ghi được vào '.$folder.'.');

            return self::FAILURE;
        }
        unlink($folder.'/.an-nam-ghi-thu');

        $values = ['CAFE_BACKUP_DISK' => 'offsite', 'CAFE_BACKUP_OFFSITE_PATH' => $folder];
        $isNewKey = BackupVault::key() === null;
        if ($isNewKey) {
            $values['CAFE_BACKUP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
            config(['cafe.backup.key' => $values['CAFE_BACKUP_KEY']]);
        }
        EnvFile::set($values);
        $this->callSilently('config:clear');
        config(['cafe.backup.disk' => 'offsite', 'filesystems.disks.offsite.root' => $folder]);
        Storage::forgetDisk('offsite');
        $this->info('Đã chọn nơi cất bản sao: '.$folder);
        if (strtolower(substr($folder, 0, 2)) === substr($project, 0, 2)) {
            $this->warn('Thư mục này cùng ổ đĩa với dự án. Nó chỉ an toàn khi được Google Drive hoặc OneDrive đồng bộ lên mạng.');
        }

        $status = $this->call('cafe:backup');
        if ($isNewKey) {
            $this->warn('Hãy chép khóa ở dòng CAFE_BACKUP_KEY trong app/.env vào một nơi khác máy này. Mất khóa là không mở được bản sao lưu.');
        }
        $this->line('Nếu web đang chạy, hãy tắt rồi mở lại để bộ hẹn giờ dùng nơi cất mới.');

        return $status;
    }
}
