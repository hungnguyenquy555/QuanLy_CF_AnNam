<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's sending mailbox (Gmail with an app password), set by the owner on the settings page.
 *
 * The app password is stored encrypted with the application key and is never sent back to a page.
 * It lives outside ShopSettings::DEFAULTS so it is never shared with every view.
 */
class ShopMailbox
{
    private const CACHE_KEY = 'shop_mailbox';

    public const ADDRESS_KEY = 'mail_gmail_address';

    public const PASSWORD_KEY = 'mail_gmail_password';

    /**
     * Point the mailer at the stored Gmail mailbox, when the owner has set one.
     */
    public static function apply(): void
    {
        $stored = self::stored();
        if ($stored === null) {
            return;
        }
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.username' => $stored['address'],
            'mail.mailers.smtp.password' => $stored['password'],
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => $stored['address'],
            'mail.from.name' => ShopSettings::get('shop_name') ?: (string) config('app.name'),
        ]);
    }

    /**
     * The sending address saved on the settings page, or null when none is saved.
     */
    public static function savedAddress(): ?string
    {
        return self::stored()['address'] ?? null;
    }

    /**
     * Google shows the app password as "abcd efgh ijkl mnop". Copied from the page, the gaps are often
     * non-breaking or zero-width spaces, not plain spaces, so strip every kind of space and dash.
     */
    public static function normalizeAppPassword(string $appPassword): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{1680}\x{2000}-\x{200D}\x{2028}\x{2029}\x{202F}\x{205F}\x{2060}\x{3000}\x{FEFF}\-]+/u', '', $appPassword);
    }

    /**
     * Save the Gmail address and app password, then use them for this request too.
     */
    public static function save(string $address, string $appPassword): void
    {
        $now = now();
        DB::table('settings')->updateOrInsert(['key' => self::ADDRESS_KEY], ['value' => strtolower(trim($address)), 'updated_at' => $now, 'created_at' => $now]);
        DB::table('settings')->updateOrInsert(['key' => self::PASSWORD_KEY], ['value' => Crypt::encryptString(self::normalizeAppPassword($appPassword)), 'updated_at' => $now, 'created_at' => $now]);
        Cache::forget(self::CACHE_KEY);
        self::apply();
    }

    /**
     * Remove the saved mailbox; sending falls back to the server's own mail settings.
     */
    public static function clear(): void
    {
        DB::table('settings')->whereIn('key', [self::ADDRESS_KEY, self::PASSWORD_KEY])->delete();
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Whether email can leave the server at all (not only written to the log).
     */
    public static function configured(): bool
    {
        return TwoFactorEmail::configured();
    }

    /**
     * Send a plain-text email through the shop mailbox. Returns false instead of throwing when sending fails.
     */
    public static function sendText(string $to, string $subject, string $body): bool
    {
        if (! self::configured()) {
            return false;
        }
        try {
            Mail::raw($body, fn ($message) => $message->to($to)->subject($subject));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Shop email failed', ['subject' => $subject, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return array{address: string, password: string}|null
     */
    private static function stored(): ?array
    {
        try {
            if (! self::databaseReady()) {
                return null;
            }
            $values = Cache::rememberForever(self::CACHE_KEY, function (): array {
                if (! Schema::hasTable('settings')) {
                    return [];
                }

                return DB::table('settings')->whereIn('key', [self::ADDRESS_KEY, self::PASSWORD_KEY])->pluck('value', 'key')->all();
            });
            $address = (string) ($values[self::ADDRESS_KEY] ?? '');
            $password = (string) ($values[self::PASSWORD_KEY] ?? '');
            if ($address === '' || $password === '') {
                return null;
            }

            return ['address' => $address, 'password' => Crypt::decryptString($password)];
        } catch (\Throwable $e) {
            // A missing database or a changed application key must not take the whole site down.
            Log::warning('Shop mailbox unavailable', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private static function databaseReady(): bool
    {
        $connection = (string) config('database.default');
        if (config("database.connections.{$connection}.driver") !== 'sqlite') {
            return true;
        }
        $database = (string) config("database.connections.{$connection}.database");

        return $database === ':memory:' || ($database !== '' && is_file($database));
    }
}
