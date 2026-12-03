<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shop-wide settings the owner edits on the settings page, stored as key/value rows.
 */
class ShopSettings
{
    private const CACHE_KEY = 'shop_settings';

    /**
     * Default values used until the owner saves the settings page.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        'shop_name' => 'An Nam Café',
        'shop_address' => '',
        'shop_phone' => '',
        'opening_hours' => '',
        'receipt_footer' => 'Cảm ơn bạn đã ghé quán!',
        'bank_bin' => '',
        'bank_name' => '',
        'bank_account_number' => '',
        'bank_account_name' => '',
        'cashier_discount_limit' => '10',
        'kds_warn_minutes' => '10',
        'qr_base_mode' => 'auto',
        'qr_base_url' => '',
    ];

    /**
     * All settings merged over their defaults.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        $stored = Cache::rememberForever(self::CACHE_KEY, function (): array {
            if (! Schema::hasTable('settings')) {
                return [];
            }

            return DB::table('settings')->pluck('value', 'key')->map(fn ($value) => (string) $value)->all();
        });

        return array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? '';
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    /**
     * Save the given settings and return the keys whose value changed.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, array{from: string, to: string}>
     */
    public static function save(array $values): array
    {
        $current = self::all();
        $changes = [];
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            $value = trim((string) $value);
            if ($value === $current[$key]) {
                continue;
            }
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
            $changes[$key] = ['from' => $current[$key], 'to' => $value];
        }
        Cache::forget(self::CACHE_KEY);

        return $changes;
    }
}
