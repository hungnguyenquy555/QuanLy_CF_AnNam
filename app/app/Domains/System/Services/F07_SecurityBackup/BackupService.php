<?php

namespace App\Domains\System\Services\F07_SecurityBackup;

use App\Models\User;
use App\Support\BackupVault;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The daily backup routine (F07.12–F07.15), shared by the schedule, the "back up now" button and the restore command.
 */
class BackupService
{
    public const ALERT_TITLE = 'Sao lưu chưa thành công';

    public function __construct(private BackupArchive $archive) {}

    /**
     * Make a backup, keep the newest $keep and send a copy away from this computer. With $onlyWhatIsMissing, a backup
     * already made today is not repeated, but it is still sent when its off-site copy did not arrive.
     *
     * @return array{path: string, removed: int, offsite: ?string, offsite_error: ?string}
     */
    public function run(int $keep, bool $onlyWhatIsMissing = false): array
    {
        try {
            $path = $onlyWhatIsMissing ? $this->usableBackupFromToday() : null;
            $path ??= $this->createLocal();
        } catch (Throwable $exception) {
            $this->alertOwners('Máy chủ chưa tạo được bản sao lưu: '.$exception->getMessage());

            throw $exception;
        }
        $result = ['path' => $path, 'removed' => BackupVault::pruneLocal($keep), 'offsite' => null, 'offsite_error' => null];
        if (BackupVault::disk() === null) {
            return $result;
        }

        try {
            $result['offsite'] = BackupVault::isShipped($path) ? basename($path) : BackupVault::ship($path);
            BackupVault::pruneRemote($keep);
        } catch (Throwable $exception) {
            $result['offsite_error'] = $exception->getMessage();
            $this->alertOwners('Đã sao lưu trên máy quán nhưng chưa gửi được bản sao ra ngoài máy: '.$exception->getMessage());
        }

        return $result;
    }

    /**
     * Make one backup on this computer. The finished file is opened and checked before it gets its final name, so a
     * file in the backup folder is always complete.
     */
    public function createLocal(): string
    {
        $key = BackupVault::key();

        return BackupVault::inTemporaryFolder(function (string $folder) use ($key): string {
            $file = $folder.DIRECTORY_SEPARATOR.BackupVault::newName();
            $this->archive->create($file, includeAppKey: $key !== null);
            if ($key === null) {
                $this->archive->verify($file);
            } else {
                BackupVault::encryptFile($file, $file.'.enc', $key);
                $file .= '.enc';
                $this->open($file, $folder, fn (string $zip): array => $this->archive->verify($zip));
            }
            $path = BackupVault::directory().DIRECTORY_SEPARATOR.basename($file);
            if (! rename($file, $path)) {
                throw new RuntimeException('Không lưu được tệp '.$path.'.');
            }

            return $path;
        });
    }

    /**
     * Give the callback the backup as a readable zip, decrypting it into the temporary folder first when needed.
     *
     * @template TResult
     *
     * @param  callable(string): TResult  $callback
     * @return TResult
     */
    public function open(string $file, string $folder, callable $callback): mixed
    {
        if (! BackupVault::isEncrypted($file)) {
            return $callback($file);
        }
        $key = BackupVault::key() ?? throw new RuntimeException('Bản sao lưu đã mã hóa. Hãy đặt CAFE_BACKUP_KEY trong app/.env.');
        $zip = $folder.DIRECTORY_SEPARATOR.'da-giai-ma.zip';
        BackupVault::decryptFile($file, $zip, $key);

        return $callback($zip);
    }

    private function usableBackupFromToday(): ?string
    {
        $latest = BackupVault::hasBackupFromToday() ? BackupVault::latestLocal() : null;

        return $latest !== null && BackupVault::key() !== null && ! BackupVault::isEncrypted($latest) ? null : $latest;
    }

    /**
     * Put the problem on the owners' bell, once until someone has read it. A broken database must not hide the cause.
     */
    private function alertOwners(string $message): void
    {
        try {
            if (DB::table('system_notifications')->where('title', self::ALERT_TITLE)->whereNull('read_at')->exists()) {
                return;
            }
            foreach (User::where('role', 'owner')->where('active', true)->pluck('id') as $ownerId) {
                DB::table('system_notifications')->insert([
                    'user_id' => $ownerId, 'title' => self::ALERT_TITLE, 'message' => mb_substr($message, 0, 500),
                    'level' => 'danger', 'event' => 'system.error', 'link' => '/admin/system#tab=sao-luu', 'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
