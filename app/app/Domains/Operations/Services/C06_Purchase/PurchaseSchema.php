<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema introspection & settings metadata helper for module C06.
 * Keeps C06 compatible with existing migrations without adding new tables or columns.
 */
final class PurchaseSchema
{
    /**
     * @var array<string, list<string>>
     */
    private static array $columnCache = [];

    /**
     * @return list<string>
     */
    public static function columns(string $table): array
    {
        if (! isset(self::$columnCache[$table])) {
            self::$columnCache[$table] = Schema::hasTable($table)
                ? Schema::getColumnListing($table)
                : [];
        }

        return self::$columnCache[$table];
    }

    public static function has(string $table, string $column): bool
    {
        return in_array($column, self::columns($table), true);
    }

    /**
     * Keep only keys that exist as columns on $table.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function filter(string $table, array $values): array
    {
        $allowed = array_flip(self::columns($table));

        return array_intersect_key($values, $allowed);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getMeta(string $key): array
    {
        $raw = DB::table('settings')->where('key', $key)->value('value');
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function putMeta(string $key, array $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        $now = now();
        $exists = DB::table('settings')->where('key', $key)->exists();
        if ($exists) {
            DB::table('settings')->where('key', $key)->update([
                'value' => $json,
                'updated_at' => $now,
            ]);

            return;
        }

        DB::table('settings')->insert([
            'key' => $key,
            'value' => $json,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Default approval limit (VND) for manager role on POs; owner has no limit.
     */
    public static function managerApprovalLimit(): int
    {
        $raw = DB::table('settings')->where('key', 'c06.manager_approval_limit')->value('value');
        if ($raw !== null && is_numeric($raw)) {
            return max(0, (int) $raw);
        }

        return 20_000_000;
    }

    public static function setManagerApprovalLimit(int $limitVnd): void
    {
        abort_if($limitVnd < 0, 422, 'Hạn mức phê duyệt không được âm.');
        $now = now();
        $exists = DB::table('settings')->where('key', 'c06.manager_approval_limit')->exists();
        if ($exists) {
            DB::table('settings')->where('key', 'c06.manager_approval_limit')->update([
                'value' => (string) $limitVnd,
                'updated_at' => $now,
            ]);

            return;
        }
        DB::table('settings')->insert([
            'key' => 'c06.manager_approval_limit',
            'value' => (string) $limitVnd,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
