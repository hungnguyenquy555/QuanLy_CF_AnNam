<?php

namespace App\Domains\Operations\Services\C05_Supplier;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * JSON metadata store in `settings` for C05 extensions (contacts, protected bank details,
 * payment terms, supplier-ingredient SKU mappings, quote validity metadata) without adding migrations,
 * plus safe runtime column inspection for existing tables.
 */
final class SupplierSettingsStore
{
    public const PROFILES_KEY = 'c05.supplier_profiles';

    public const INGREDIENTS_KEY = 'c05.supplier_ingredients';

    public const QUOTE_META_KEY = 'c05.quote_meta';

    /** @var array<string, list<string>> */
    private static array $columnCache = [];

    /**
     * @return array<string, mixed>
     */
    public static function getJson(string $key): array
    {
        $raw = DB::table('settings')->where('key', $key)->value('value');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function putJson(string $key, array $data): void
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
        $now = now();
        $exists = DB::table('settings')->where('key', $key)->exists();

        if ($exists) {
            DB::table('settings')->where('key', $key)->update([
                'value' => $encoded,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('settings')->insert([
                'key' => $key,
                'value' => $encoded,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{
     *   contacts: list<array<string, mixed>>,
     *   bank: array<string, mixed>|null,
     *   payment_terms: array{term_days: int, credit_limit: int|null, due_warning_days: int, description: string|null}
     * }
     */
    public static function normalizeProfile(array $entry): array
    {
        $terms = is_array($entry['payment_terms'] ?? null) ? $entry['payment_terms'] : [];

        return [
            'contacts' => array_values(is_array($entry['contacts'] ?? null) ? $entry['contacts'] : []),
            'bank' => is_array($entry['bank'] ?? null) && $entry['bank'] !== [] ? $entry['bank'] : null,
            'payment_terms' => [
                'term_days' => max(0, (int) ($terms['term_days'] ?? 0)),
                'credit_limit' => isset($terms['credit_limit']) && $terms['credit_limit'] !== null ? (int) $terms['credit_limit'] : null,
                'due_warning_days' => max(1, (int) ($terms['due_warning_days'] ?? 3)),
                'description' => isset($terms['description']) && trim((string) $terms['description']) !== '' ? (string) $terms['description'] : null,
            ],
        ];
    }

    /**
     * @return array<int, array{
     *   contacts: list<array<string, mixed>>,
     *   bank: array<string, mixed>|null,
     *   payment_terms: array{term_days: int, credit_limit: int|null, due_warning_days: int, description: string|null}
     * }>
     */
    public static function allProfiles(): array
    {
        $all = self::getJson(self::PROFILES_KEY);
        $result = [];
        foreach ($all as $supplierId => $entry) {
            if (is_array($entry)) {
                $result[(int) $supplierId] = self::normalizeProfile($entry);
            }
        }

        return $result;
    }

    /**
     * @return array{
     *   contacts: list<array<string, mixed>>,
     *   bank: array<string, mixed>|null,
     *   payment_terms: array{term_days: int, credit_limit: int|null, due_warning_days: int, description: string|null}
     * }
     */
    public static function getProfile(int $supplierId): array
    {
        $all = self::getJson(self::PROFILES_KEY);
        $entry = is_array($all[(string) $supplierId] ?? null) ? $all[(string) $supplierId] : [];

        return self::normalizeProfile($entry);
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    public static function saveProfile(int $supplierId, array $profile): void
    {
        $all = self::getJson(self::PROFILES_KEY);
        $all[(string) $supplierId] = $profile;
        self::putJson(self::PROFILES_KEY, $all);
    }

    public static function deleteProfile(int $supplierId): void
    {
        $all = self::getJson(self::PROFILES_KEY);
        if (array_key_exists((string) $supplierId, $all)) {
            unset($all[(string) $supplierId]);
            self::putJson(self::PROFILES_KEY, $all);
        }

        $ing = self::getJson(self::INGREDIENTS_KEY);
        if (array_key_exists((string) $supplierId, $ing)) {
            unset($ing[(string) $supplierId]);
            self::putJson(self::INGREDIENTS_KEY, $ing);
        }
    }

    /**
     * @return array<int, array<string, mixed>> Keyed by ingredient_id
     */
    public static function getSupplierIngredients(int $supplierId): array
    {
        $all = self::getJson(self::INGREDIENTS_KEY);
        $raw = is_array($all[(string) $supplierId] ?? null) ? $all[(string) $supplierId] : [];
        $result = [];
        foreach ($raw as $ingId => $row) {
            if (is_array($row)) {
                $result[(int) $ingId] = $row;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function saveSupplierIngredients(int $supplierId, array $items): void
    {
        $all = self::getJson(self::INGREDIENTS_KEY);
        $normalized = [];
        foreach ($items as $ingId => $row) {
            $normalized[(string) $ingId] = $row;
        }
        $all[(string) $supplierId] = $normalized;
        self::putJson(self::INGREDIENTS_KEY, $all);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function allSupplierIngredients(): array
    {
        $all = self::getJson(self::INGREDIENTS_KEY);
        $result = [];
        foreach ($all as $supplierId => $items) {
            if (is_array($items)) {
                $result[(string) $supplierId] = $items;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getQuoteMeta(int $quoteId): array
    {
        $all = self::getJson(self::QUOTE_META_KEY);

        return is_array($all[(string) $quoteId] ?? null) ? $all[(string) $quoteId] : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function allQuoteMeta(): array
    {
        $all = self::getJson(self::QUOTE_META_KEY);
        $result = [];
        foreach ($all as $quoteId => $meta) {
            if (is_array($meta)) {
                $result[(string) $quoteId] = $meta;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function saveQuoteMeta(int $quoteId, array $meta): void
    {
        $all = self::getJson(self::QUOTE_META_KEY);
        $all[(string) $quoteId] = $meta;
        self::putJson(self::QUOTE_META_KEY, $all);
    }

    /**
     * Inspect table columns safely and cache per connection + table.
     *
     * @return list<string>
     */
    public static function columns(string $table): array
    {
        $cacheKey = DB::getDefaultConnection().':'.$table;
        if (! array_key_exists($cacheKey, self::$columnCache)) {
            self::$columnCache[$cacheKey] = Schema::hasTable($table)
                ? array_values(Schema::getColumnListing($table))
                : [];
        }

        return self::$columnCache[$cacheKey];
    }

    /**
     * Pick the first existing column name from candidates.
     *
     * @param  list<string>  $candidates
     */
    public static function firstColumn(string $table, array $candidates): ?string
    {
        $cols = self::columns($table);
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }

        return null;
    }
}
