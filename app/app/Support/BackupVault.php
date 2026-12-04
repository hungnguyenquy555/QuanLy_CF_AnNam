<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Encrypted backups kept away from the shop computer (F07.12–F07.15).
 *
 * File format: "ANBK1" + 12-byte IV + 16-byte GCM tag + AES-256-GCM ciphertext of the gzip-compressed dump.
 * The key (CAFE_BACKUP_KEY, base64 of 32 random bytes) must be stored outside the shop computer too, e.g. in the
 * owner's password manager: without it a backup cannot be restored.
 */
class BackupVault
{
    private const MAGIC = 'ANBK1';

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

    public static function encrypt(string $plain, string $key): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(gzencode($plain, 6), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::MAGIC);
        if ($cipher === false) {
            throw new RuntimeException('Không mã hóa được bản sao lưu.');
        }

        return self::MAGIC.$iv.$tag.$cipher;
    }

    public static function decrypt(string $sealed, string $key): string
    {
        if (! str_starts_with($sealed, self::MAGIC) || strlen($sealed) < strlen(self::MAGIC) + 28) {
            throw new RuntimeException('Tệp không phải bản sao lưu đã mã hóa của An Nam.');
        }
        $offset = strlen(self::MAGIC);
        $plain = openssl_decrypt(substr($sealed, $offset + 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($sealed, $offset, 12), substr($sealed, $offset + 12, 16), self::MAGIC);
        $plain = $plain === false ? false : gzdecode($plain);
        if ($plain === false) {
            throw new RuntimeException('Sai khóa CAFE_BACKUP_KEY hoặc tệp sao lưu đã bị hỏng.');
        }

        return $plain;
    }

    /**
     * Copy a sealed backup to the off-site disk, read it back and check it is byte-identical and decrypts.
     */
    public static function ship(string $localPath, string $key): string
    {
        $disk = self::disk() ?? throw new RuntimeException('Chưa cấu hình CAFE_BACKUP_DISK.');
        $name = basename($localPath);
        $contents = file_get_contents($localPath);
        if (! Storage::disk($disk)->put($name, $contents)) {
            throw new RuntimeException('Không ghi được bản sao lưu lên ổ "'.$disk.'".');
        }
        $copy = Storage::disk($disk)->get($name);
        if ($copy === null || ! hash_equals(hash('sha256', $contents), hash('sha256', $copy))) {
            throw new RuntimeException('Bản sao trên ổ "'.$disk.'" không khớp bản gốc.');
        }
        self::decrypt($copy, $key);

        return $name;
    }

    /**
     * Keep only the newest $keep backups on the off-site disk. Returns how many were removed.
     */
    public static function pruneRemote(int $keep): int
    {
        $disk = self::disk();
        if ($disk === null || $keep === 0) {
            return 0;
        }
        $files = collect(Storage::disk($disk)->files())->filter(fn (string $file) => str_starts_with($file, 'an-nam-'))->sort()->values();
        $outdated = $files->slice(0, max(0, $files->count() - $keep));
        $outdated->each(fn (string $file) => Storage::disk($disk)->delete($file));

        return $outdated->count();
    }
}
