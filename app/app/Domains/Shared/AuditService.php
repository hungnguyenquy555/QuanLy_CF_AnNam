<?php

namespace App\Domains\Shared;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit trail with automatic secret/PII masking (BR-04, BR-05, F04).
 */
final class AuditService
{
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'secret', 'two_factor_secret',
        'two_factor_recovery_codes', 'recovery_codes', 'token', 'otp', 'code_hash', 'api_key',
        'access_token', 'refresh_token', 'card_number', 'cvv', 'authorization',
    ];

    /**
     * Append an immutable audit log record.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(
        string $action,
        string $subjectType,
        int $subjectId,
        array $details = [],
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?int $branchId = null,
        ?int $actorId = null
    ): int {
        $req = request();
        $resolvedActor = $actorId ?? Auth::guard('web')->id();
        $maskedDetails = self::maskSensitive($details);
        $maskedBefore = $before !== null ? self::maskSensitive($before) : null;
        $maskedAfter = $after !== null ? self::maskSensitive($after) : null;

        return (int) DB::table('audit_logs')->insertGetId([
            'user_id' => $resolvedActor,
            'branch_id' => $branchId,
            'action' => mb_substr($action, 0, 100),
            'subject_type' => mb_substr($subjectType, 0, 80),
            'subject_id' => $subjectId,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'request_id' => $req ? mb_substr((string) ($req->header('X-Request-Id') ?: ''), 0, 64) ?: null : null,
            'ip_address' => $req?->ip(),
            'details' => json_encode($maskedDetails, JSON_UNESCAPED_UNICODE),
            'before_snapshot' => $maskedBefore !== null ? json_encode($maskedBefore, JSON_UNESCAPED_UNICODE) : null,
            'after_snapshot' => $maskedAfter !== null ? json_encode($maskedAfter, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Compute changed fields between $before and $after, masking sensitive keys.
     *
     * @param  object|array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(object|array $before, array $after): array
    {
        $beforeArr = self::maskSensitive((array) $before);
        $afterArr = self::maskSensitive($after);
        $changes = [];
        foreach ($afterArr as $field => $newVal) {
            $oldVal = $beforeArr[$field] ?? null;
            if ((string) $oldVal !== (string) $newVal) {
                $changes[$field] = ['from' => $oldVal, 'to' => $newVal];
            }
        }

        return $changes;
    }

    /**
     * Mask secrets, tokens and passwords recursively before persisting.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function maskSensitive(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $lower = strtolower((string) $key);
            $isSecret = false;
            foreach (self::SENSITIVE_KEYS as $needle) {
                if ($lower === $needle || str_contains($lower, $needle)) {
                    $isSecret = true;
                    break;
                }
            }
            if ($isSecret) {
                $clean[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $clean[$key] = self::maskSensitive($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
