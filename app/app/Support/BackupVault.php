<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Where backups live: the folder on this computer, their encryption and the copy kept away from the shop (F07.12–F07.15).
 *
 * Encrypted files use the "ANBK2" format: magic + 8 random bytes, then frames of 4-byte length + 16-byte tag +
 * AES-256-GCM ciphertext, so a large database never has to fit in memory. Every frame is tied to its position and the
 * last one is marked, so a cut or reordered file is refused. The older single-block "ANBK1" files can still be opened.
 *
 * The key (CAFE_BACKUP_KEY, base64 of 32 random bytes) must also be stored outside the shop computer, e.g. in the
 * owner's password manager: without it an encrypted backup cannot be restored.
 */
class BackupVault
{
    private const OLD_MAGIC = 'ANBK1';

    private const MAGIC = 'ANBK2';

    private const FRAME_BYTES = 1048576;

    private const PREFIX = 'sao-luu-';

    /**
     * Backups made before the software got a neutral name start with "an-nam-"; they are listed, restored and cleaned up
     * like the others. The first group is the moment a backup was made.
     */
    private const NAME_PATTERN = '/^(?:sao-luu|an-nam)-(\d{8}-\d{6}-[0-9a-f]{6})\.(zip|zip\.enc|sql|sql\.gz\.enc)$/';

    /**
     * The folder on this computer that holds the backups.
     */
    public static function directory(): string
    {
        $directory = (string) config('cafe.backup.path');
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    /**
     * Name for a new backup: its time down to the microsecond, so names sort in the order the backups were made.
     */
    public static function newName(): string
    {
        return self::PREFIX.now()->format('Ymd-His').'-'.(new \DateTimeImmutable)->format('u').'.zip';
    }

    /**
     * Backups on this computer, oldest first.
     *
     * @return Collection<int, string>
     */
    public static function localFiles(): Collection
    {
        return collect(File::files(self::directory()))
            ->map(fn (\SplFileInfo $file): string => $file->getPathname())
            ->filter(fn (string $path): bool => preg_match(self::NAME_PATTERN, basename($path)) === 1)
            ->sortBy(fn (string $path): string => self::moment($path))
            ->values();
    }

    public static function latestLocal(): ?string
    {
        return self::localFiles()->last();
    }

    public static function hasBackupFromToday(): bool
    {
        return str_starts_with(self::moment((string) self::latestLocal()), now()->format('Ymd').'-');
    }

    public static function isEncrypted(string $path): bool
    {
        return str_ends_with($path, '.enc');
    }

    /**
     * Run with a private temporary folder next to the backups. It holds customer data, so it is always removed, also
     * the ones left behind when the computer was switched off in the middle of a backup.
     *
     * @template TResult
     *
     * @param  callable(string): TResult  $callback
     * @return TResult
     */
    public static function inTemporaryFolder(callable $callback): mixed
    {
        foreach (File::glob(self::directory().DIRECTORY_SEPARATOR.'tam-*', GLOB_ONLYDIR) as $leftover) {
            if (filemtime($leftover) < now()->subDay()->timestamp) {
                File::deleteDirectory($leftover);
            }
        }
        $folder = self::directory().DIRECTORY_SEPARATOR.'tam-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($folder);
        try {
            return $callback($folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    public static function key(): ?string
    {
        $encoded = (string) config('cafe.backup.key');
        if ($encoded === '') {
            return null;
        }
        $key = base64_decode(preg_replace('/^base64:/', '', $encoded), true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('CAFE_BACKUP_KEY phải là chuỗi base64 của đúng 32 byte.');
        }

        return $key;
    }

    /**
     * Name of the filesystem disk that receives copies, or null when no off-site copy is configured.
     */
    public static function disk(): ?string
    {
        $disk = (string) config('cafe.backup.disk');

        return $disk === '' ? null : $disk;
    }

    public static function encryptFile(string $source, string $target, string $key): void
    {
        $in = self::open($source, 'rb');
        $out = self::open($target, 'wb');
        try {
            $prefix = random_bytes(8);
            self::write($out, self::MAGIC.$prefix);
            $size = (int) fstat($in)['size'];
            $position = 0;
            do {
                $plain = (string) stream_get_contents($in, self::FRAME_BYTES);
                $isLast = ftell($in) >= $size;
                $tag = '';
                $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $prefix.pack('N', $position), $tag, self::frameLabel($position, $isLast));
                if ($cipher === false) {
                    throw new RuntimeException('Không mã hóa được bản sao lưu.');
                }
                self::write($out, pack('N', strlen($cipher)).$tag.$cipher);
                $position++;
            } while (! $isLast);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Decrypt either format. A wrong key or a damaged file throws and leaves no half-written target behind.
     */
    public static function decryptFile(string $source, string $target, string $key): void
    {
        $in = self::open($source, 'rb');
        $magic = (string) fread($in, strlen(self::MAGIC));
        if ($magic === self::OLD_MAGIC) {
            fclose($in);
            File::put($target, self::decryptSingleBlock((string) file_get_contents($source), $key));

            return;
        }
        if ($magic !== self::MAGIC) {
            fclose($in);
            throw new RuntimeException('Tệp không phải bản sao lưu đã mã hóa của phần mềm này.');
        }

        $out = self::open($target, 'wb');
        $isComplete = false;
        try {
            $size = (int) fstat($in)['size'];
            $prefix = (string) fread($in, 8);
            $position = 0;
            do {
                $header = (string) fread($in, 20);
                $length = strlen($header) === 20 ? unpack('N', $header)[1] : PHP_INT_MAX;
                $cipher = $length <= self::FRAME_BYTES ? (string) stream_get_contents($in, $length) : '';
                $isLast = ftell($in) >= $size;
                $plain = strlen($cipher) === $length
                    ? openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $prefix.pack('N', $position), substr($header, 4), self::frameLabel($position, $isLast))
                    : false;
                if ($plain === false) {
                    throw new RuntimeException('Sai khóa CAFE_BACKUP_KEY hoặc tệp sao lưu đã bị hỏng.');
                }
                self::write($out, $plain);
                $position++;
            } while (! $isLast);
            $isComplete = true;
        } finally {
            fclose($in);
            fclose($out);
            if (! $isComplete) {
                File::delete($target);
            }
        }
    }

    /**
     * Whether the off-site disk already holds this backup.
     */
    public static function isShipped(string $localPath): bool
    {
        $name = basename($localPath);
        $disk = Storage::disk(self::disk());

        return $disk->exists($name) && $disk->size($name) === filesize($localPath);
    }

    /**
     * Copy an encrypted backup to the off-site disk, then read it back and check that every byte arrived.
     */
    public static function ship(string $localPath): string
    {
        $disk = self::disk() ?? throw new RuntimeException('Chưa cấu hình CAFE_BACKUP_DISK.');
        if (! self::isEncrypted($localPath)) {
            throw new RuntimeException('Chỉ gửi bản đã mã hóa ra ngoài máy. Hãy đặt CAFE_BACKUP_KEY.');
        }
        $name = basename($localPath);
        $source = self::open($localPath, 'rb');
        try {
            $isWritten = Storage::disk($disk)->writeStream($name, $source);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
        $copy = $isWritten ? Storage::disk($disk)->readStream($name) : null;
        if (! is_resource($copy)) {
            throw new RuntimeException('Không ghi được bản sao lưu lên ổ "'.$disk.'".');
        }
        $checksum = hash_init('sha256');
        hash_update_stream($checksum, $copy);
        fclose($copy);
        if (! hash_equals((string) hash_file('sha256', $localPath), hash_final($checksum))) {
            Storage::disk($disk)->delete($name);
            throw new RuntimeException('Bản sao trên ổ "'.$disk.'" không khớp bản gốc.');
        }

        return $name;
    }

    /**
     * Keep only the newest $keep backups on this computer, 0 to keep all. Returns how many were removed.
     */
    public static function pruneLocal(int $keep): int
    {
        $outdated = self::outdated(self::localFiles(), $keep);
        $outdated->each(fn (string $path) => File::delete($path));

        return $outdated->count();
    }

    /**
     * Keep only the newest $keep backups on the off-site disk, 0 to keep all. Returns how many were removed.
     */
    public static function pruneRemote(int $keep): int
    {
        $disk = self::disk();
        if ($disk === null) {
            return 0;
        }
        $files = collect(Storage::disk($disk)->files())->filter(fn (string $file): bool => preg_match(self::NAME_PATTERN, $file) === 1)->sortBy(fn (string $file): string => self::moment($file))->values();
        $outdated = self::outdated($files, $keep);
        $outdated->each(fn (string $file) => Storage::disk($disk)->delete($file));

        return $outdated->count();
    }

    /**
     * @param  Collection<int, string>  $files  oldest first
     * @return Collection<int, string>
     */
    private static function outdated(Collection $files, int $keep): Collection
    {
        return $keep === 0 ? collect() : $files->slice(0, max(0, $files->count() - $keep));
    }

    /**
     * When a backup was made, from its name and whatever its prefix, as text that sorts by time; empty for other files.
     */
    private static function moment(string $path): string
    {
        return preg_match(self::NAME_PATTERN, basename($path), $matches) === 1 ? $matches[1] : '';
    }

    private static function frameLabel(int $position, bool $isLast): string
    {
        return self::MAGIC.pack('N', $position).($isLast ? 'last' : 'more');
    }

    private static function decryptSingleBlock(string $sealed, string $key): string
    {
        $offset = strlen(self::OLD_MAGIC);
        $plain = strlen($sealed) < $offset + 28 ? false : openssl_decrypt(substr($sealed, $offset + 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($sealed, $offset, 12), substr($sealed, $offset + 12, 16), self::OLD_MAGIC);
        $plain = $plain === false ? false : @gzdecode($plain);
        if ($plain === false) {
            throw new RuntimeException('Sai khóa CAFE_BACKUP_KEY hoặc tệp sao lưu đã bị hỏng.');
        }

        return $plain;
    }

    /**
     * @return resource
     */
    private static function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);
        if ($handle === false) {
            throw new RuntimeException('Không mở được tệp '.$path.'.');
        }

        return $handle;
    }

    /**
     * @param  resource  $handle
     */
    private static function write($handle, string $bytes): void
    {
        if (@fwrite($handle, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Không ghi được tệp sao lưu (ổ đĩa đầy?).');
        }
    }
}
