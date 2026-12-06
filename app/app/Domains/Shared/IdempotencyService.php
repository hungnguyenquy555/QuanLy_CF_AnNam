<?php

namespace App\Domains\Shared;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Guaranteed idempotent execution with payload hash verification (BR-06, F09.12..F09.14).
 * Same scope + key + same payload replays the stored response; different payload aborts 409.
 */
final class IdempotencyService
{
    /**
     * Execute $callback inside a DB transaction at most once per ($scope, $key).
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    public static function run(
        string $scope,
        string $key,
        array $payload,
        callable $callback,
        ?int $actorId = null,
        string $guard = 'web',
        int $ttlHours = 72
    ): array {
        $normalizedKey = trim($key);
        abort_if($normalizedKey === '' || strlen($normalizedKey) > 100, 422, 'Khóa chống trùng lặp không hợp lệ.');

        $hash = self::hashPayload($payload);
        $actorId ??= Auth::guard($guard)->id();

        return DB::transaction(function () use ($scope, $normalizedKey, $hash, $callback, $actorId, $guard, $ttlHours): array {
            $existing = DB::table('idempotency_records')
                ->where('scope', $scope)
                ->where('idempotency_key', $normalizedKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                abort_if(
                    ! hash_equals((string) $existing->payload_hash, $hash),
                    409,
                    'Khóa chống trùng lặp đã được sử dụng với dữ liệu khác.'
                );

                $decoded = json_decode((string) ($existing->response_payload ?? '{}'), true);

                return is_array($decoded) ? $decoded + ['_replayed' => true] : ['_replayed' => true];
            }

            $result = $callback();
            if (! is_array($result)) {
                $result = ['value' => $result];
            }

            DB::table('idempotency_records')->insert([
                'scope' => $scope,
                'idempotency_key' => $normalizedKey,
                'actor_guard' => $guard,
                'actor_id' => $actorId,
                'payload_hash' => $hash,
                'resource_type' => isset($result['resource_type']) ? (string) $result['resource_type'] : null,
                'resource_id' => isset($result['resource_id']) ? (int) $result['resource_id'] : null,
                'status_code' => isset($result['status_code']) ? (int) $result['status_code'] : 200,
                'response_payload' => json_encode($result, JSON_UNESCAPED_UNICODE),
                'expires_at' => now()->addHours($ttlHours),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $result + ['_replayed' => false];
        }, 3);
    }

    /**
     * Canonical SHA-256 hash of an associative payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function hashPayload(array $payload): string
    {
        $canonical = self::canonicalize($payload);

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?: '{}');
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map([self::class, 'canonicalize'], $value);
    }
}
