<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Shows whether the program that runs timed work (closing shifts, daily backup, recipes, stocktakes) is running.
 */
class SchedulerHeartbeat
{
    private const KEY = 'cafe:scheduler-heartbeat';

    private const ALIVE_MINUTES = 3;

    public static function beat(): void
    {
        Cache::forever(self::KEY, now()->timestamp);
    }

    public static function lastBeat(): ?CarbonImmutable
    {
        $timestamp = Cache::get(self::KEY);

        return $timestamp === null ? null : CarbonImmutable::createFromTimestamp((int) $timestamp, config('app.timezone'));
    }

    public static function isAlive(): bool
    {
        return self::lastBeat()?->greaterThan(now()->subMinutes(self::ALIVE_MINUTES)) ?? false;
    }
}
