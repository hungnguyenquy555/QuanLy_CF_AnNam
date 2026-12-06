<?php

namespace App\Domains\Shared;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transactional outbox publisher for reliable KDS, notification and integration events (BR-06, F03, F09).
 */
final class OutboxService
{
    /**
     * Enqueue an event in the same DB transaction as the business state change.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function publish(
        string $eventType,
        string $aggregateType,
        int $aggregateId,
        array $payload = [],
        ?int $branchId = null
    ): string {
        $uuid = (string) Str::uuid();
        DB::table('outbox_events')->insert([
            'event_uuid' => $uuid,
            'event_type' => $eventType,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            'branch_id' => $branchId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $uuid;
    }
}
