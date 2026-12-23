<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Dates the way the shop writes them: 16/12/2026, or 16/12/2026 21:14 when the value has a time.
 */
class VnDate
{
    /**
     * Anything that is not a stored date is returned unchanged, so labels can pass through.
     */
    public static function show(mixed $value, string $empty = '—'): string
    {
        if ($value === null || $value === '') {
            return $empty;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y H:i');
        }
        $text = (string) $value;
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $text) !== 1) {
            return $text;
        }

        try {
            $date = CarbonImmutable::parse($text)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return $text;
        }

        return $date->format(strlen($text) === 10 ? 'd/m/Y' : 'd/m/Y H:i');
    }
}
