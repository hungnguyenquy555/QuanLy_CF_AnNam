<?php

namespace App\Domains\Operations\Services\C02_Ingredient;

use App\Domains\Shared\InventoryService;

/**
 * Unit definitions, dimension compatibility guards, and exact bcmath conversions (C02.07, C02.08, BR-03).
 */
final class IngredientUnitService
{
    public const MASS_UNITS = ['g', 'gram', 'kg', 'kilogram', 'mg', 'lạng'];

    public const VOLUME_UNITS = ['ml', 'l', 'lít', 'lit', 'cl'];

    public const COUNT_UNITS = [
        'cái', 'chiếc', 'ly', 'nắp', 'ống', 'quả', 'trái', 'viên', 'gói',
        'hộp', 'chai', 'lon', 'túi', 'bao', 'thùng', 'lốc', 'cuộn', 'tờ', 'bịch', 'vỉ',
    ];

    public const RECOMMENDED_BASE_UNITS = ['g', 'ml', 'cái'];

    public const RECOMMENDED_PURCHASE_UNITS = ['kg', 'lít', 'hộp', 'thùng', 'bao', 'chai', 'gói', 'túi', 'lốc', 'cái'];

    /**
     * Normalize a validated numeric string into standard decimal string without floating point.
     */
    public static function normalizeDecimalString(string|int $value): string
    {
        $clean = trim((string) $value);
        $clean = str_replace(',', '.', $clean);
        abort_unless(preg_match('/^-?\d+(\.\d+)?$/', $clean) === 1, 422, 'Giá trị số lượng không hợp lệ.');

        return $clean;
    }

    /**
     * Convert a decimal string/integer in base unit into exact milli-units (BIGINT).
     */
    public static function toMilli(string|int $decimal): int
    {
        return InventoryService::decimalToMilli(self::normalizeDecimalString($decimal));
    }

    /**
     * Convert milli-units to exact DECIMAL(12,3) string.
     */
    public static function toDecimal(int $milli): string
    {
        return InventoryService::milliToDecimal($milli);
    }

    /**
     * Format milli-units for human Vietnamese display.
     */
    public static function format(int $milli): string
    {
        return InventoryService::format($milli);
    }

    /**
     * Format a DECIMAL unit cost / factor string for Vietnamese display without float (e.g. "1234.5600" -> "1.234,56").
     */
    public static function formatDecimal(string|int|null $value, int $scale = 2): string
    {
        $clean = trim((string) ($value ?? '0'));
        if ($clean === '' || preg_match('/^-?\d+(\.\d+)?$/', $clean) !== 1) {
            $clean = '0';
        }

        $negative = str_starts_with($clean, '-');
        $abs = ltrim($clean, '-');
        $half = '0.'.str_repeat('0', $scale).'5';
        $rounded = bcadd($abs, $half, $scale);
        [$intPart, $fraction] = array_pad(explode('.', $rounded, 2), 2, '');
        $grouped = strrev(implode('.', str_split(strrev($intPart), 3)));
        $fraction = rtrim($fraction, '0');

        return ($negative && bccomp($rounded, '0', $scale) !== 0 ? '-' : '').$grouped.($fraction !== '' ? ','.$fraction : '');
    }

    /**
     * Classify unit dimension: mass, volume, count, or custom.
     */
    public static function dimension(string $unit): string
    {
        $normalized = mb_strtolower(trim($unit));
        if (in_array($normalized, self::MASS_UNITS, true)) {
            return 'mass';
        }
        if (in_array($normalized, self::VOLUME_UNITS, true)) {
            return 'volume';
        }
        if (in_array($normalized, self::COUNT_UNITS, true)) {
            return 'count';
        }

        return 'custom';
    }

    /**
     * Enforce BR-03 / C02.08: never allow direct conversion between mass (g/kg) and volume (ml/lít).
     */
    public static function assertCompatibleUnits(string $baseUnit, ?string $purchaseUnit, ?string $purchaseFactor): void
    {
        $cleanPurchase = $purchaseUnit !== null ? trim($purchaseUnit) : '';
        if ($cleanPurchase === '' && ($purchaseFactor === null || trim($purchaseFactor) === '')) {
            return;
        }

        abort_if($cleanPurchase === '' || $purchaseFactor === null || trim($purchaseFactor) === '', 422, 'Đơn vị mua và hệ số quy đổi phải được khai báo cùng nhau.');

        $normalizedFactor = self::normalizeDecimalString($purchaseFactor);
        abort_if(bccomp($normalizedFactor, '0', 3) <= 0, 422, 'Hệ số quy đổi đơn vị mua phải lớn hơn 0.');

        $baseDim = self::dimension($baseUnit);
        $purchaseDim = self::dimension($cleanPurchase);

        if (($baseDim === 'mass' && $purchaseDim === 'volume') || ($baseDim === 'volume' && $purchaseDim === 'mass')) {
            abort(422, 'Không được quy đổi trực tiếp giữa đơn vị khối lượng ('.$baseUnit.') và đơn vị thể tích ('.$cleanPurchase.').');
        }

        if (mb_strtolower(trim($baseUnit)) === mb_strtolower($cleanPurchase) && bccomp($normalizedFactor, '1', 3) !== 0) {
            abort(422, 'Đơn vị mua trùng đơn vị cơ sở thì hệ số quy đổi phải bằng 1.');
        }
    }

    /**
     * Convert an input quantity (either base unit or purchase unit) into exact base milli-units.
     */
    public static function inputToBaseMilli(string|int $quantity, string $unitChoice, object $ingredient): int
    {
        $qty = self::normalizeDecimalString($quantity);
        abort_if(bccomp($qty, '0', 3) <= 0, 422, 'Số lượng phải lớn hơn 0.');

        if ($unitChoice === 'purchase') {
            abort_if(
                empty($ingredient->purchase_unit) || $ingredient->purchase_factor === null || bccomp((string) $ingredient->purchase_factor, '0', 3) <= 0,
                422,
                'Nguyên liệu này chưa khai báo đơn vị mua và hệ số quy đổi.'
            );
            $baseQty = bcmul($qty, (string) $ingredient->purchase_factor, 6);

            return (int) bcmul($baseQty, '1000', 0);
        }

        return (int) bcmul($qty, '1000', 0);
    }
}
