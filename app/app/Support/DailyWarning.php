<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Warnings from jobs that run every minute: the same subject and reason are written once a day, not on every run.
 */
final class DailyWarning
{
    /**
     * @param  string  $key  what the warning is about, such as "d06:auto-close:12"
     * @param  array<string, mixed>  $context
     */
    public static function write(string $key, string $message, string|Throwable $reason, array $context = []): void
    {
        $reason = $reason instanceof Throwable ? self::reasonOf($reason) : $reason;
        if (rescue(fn (): bool => Cache::add('daily-warning:'.$key.':'.md5($reason), true, now()->endOfDay()), true, false)) {
            Log::warning($message.': '.$reason, $context + ['reason' => $reason]);
        }
    }

    /**
     * For a database error, the database's own words without the SQL: the values in it (times, names, phone numbers)
     * change on every run and do not belong in a log.
     */
    private static function reasonOf(Throwable $exception): string
    {
        if ($exception instanceof QueryException) {
            $exception = $exception->getPrevious() ?? $exception;
        }

        return $exception->getMessage() ?: $exception::class;
    }
}
