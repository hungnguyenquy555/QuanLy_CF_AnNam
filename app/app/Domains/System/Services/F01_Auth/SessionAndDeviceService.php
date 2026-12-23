<?php

namespace App\Domains\System\Services\F01_Auth;

use App\Domains\Shared\AuditService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Manages active database sessions, parsed device metadata, and remote session revocation (F01.06, F01.07, F01.08).
 */
class SessionAndDeviceService
{
    /**
     * List all stored sessions for a user with parsed device/OS labels and expiry status.
     *
     * @return Collection<int, object>
     */
    public function listUserSessions(int $userId, ?string $currentSessionId = null): Collection
    {
        $lifetimeSeconds = max(60, (int) config('session.lifetime', 120) * 60);

        return DB::table('sessions')
            ->where('user_id', $userId)
            ->orderByDesc('last_activity')
            ->get(['id', 'user_id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(function (object $row) use ($currentSessionId, $lifetimeSeconds): object {
                $parsed = DeviceAgentParser::parse($row->user_agent);
                $lastActivityAt = Carbon::createFromTimestamp((int) $row->last_activity, config('app.timezone'));
                $expiresAt = Carbon::createFromTimestamp((int) $row->last_activity + $lifetimeSeconds, config('app.timezone'));
                $isExpired = $expiresAt->isPast();
                $isCurrent = $currentSessionId !== null && hash_equals($currentSessionId, (string) $row->id);

                return (object) [
                    'id' => (string) $row->id,
                    'masked_id' => mb_substr((string) $row->id, 0, 8).'…'.mb_substr((string) $row->id, -4),
                    'ip_address' => $row->ip_address ?: 'Không rõ IP',
                    'device_label' => $parsed['device_label'],
                    'browser' => $parsed['browser'],
                    'os' => $parsed['os'],
                    'device_type' => $parsed['device_type'],
                    'user_agent_short' => $parsed['raw_short'],
                    'last_activity_at' => $lastActivityAt,
                    'expires_at' => $expiresAt,
                    'is_expired' => $isExpired,
                    'is_current' => $isCurrent,
                    'status_label' => $isCurrent ? 'Phiên hiện tại' : ($isExpired ? 'Đã hết hạn' : 'Đang hoạt động'),
                ];
            });
    }

    /**
     * Revoke a specific session belonging strictly to the given user (F01.08).
     */
    public function revokeOwnSession(User $user, string $sessionId): bool
    {
        return DB::transaction(function () use ($user, $sessionId): bool {
            $session = DB::table('sessions')
                ->where('id', $sessionId)
                ->where('user_id', $user->id)
                ->first();

            if (! $session) {
                return false;
            }

            DB::table('sessions')
                ->where('id', $sessionId)
                ->where('user_id', $user->id)
                ->delete();

            AuditService::record(
                'f01.session_revoked',
                'user',
                (int) $user->id,
                [
                    'session_prefix' => mb_substr($sessionId, 0, 8),
                    'session_ip' => $session->ip_address,
                    'device' => DeviceAgentParser::parse($session->user_agent)['device_label'],
                ],
                branchId: $user->branch_id ? (int) $user->branch_id : null,
                actorId: (int) $user->id
            );

            return true;
        }, 3);
    }

    /**
     * Revoke all other sessions of the current user except the active session (F01.08).
     */
    public function revokeOtherSessions(User $user, string $currentSessionId): int
    {
        return DB::transaction(function () use ($user, $currentSessionId): int {
            $deleted = DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $currentSessionId)
                ->delete();

            $user->forceFill([
                'remember_token' => Str::random(60),
            ])->save();

            AuditService::record(
                'f01.other_sessions_revoked',
                'user',
                (int) $user->id,
                ['revoked_count' => $deleted],
                branchId: $user->branch_id ? (int) $user->branch_id : null,
                actorId: (int) $user->id
            );

            return $deleted;
        }, 3);
    }

    /**
     * Administrative remote sign-out of all sessions of a target user.
     */
    public function revokeAllUserSessions(int $targetUserId, int $actorId, string $reason, ?int $branchId = null): int
    {
        return DB::transaction(function () use ($targetUserId, $actorId, $reason, $branchId): int {
            $deleted = DB::table('sessions')->where('user_id', $targetUserId)->delete();

            DB::table('users')->where('id', $targetUserId)->update([
                'remember_token' => null,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'f01.all_sessions_revoked',
                'user',
                $targetUserId,
                ['revoked_count' => $deleted],
                reason: $reason,
                branchId: $branchId,
                actorId: $actorId
            );

            return $deleted;
        }, 3);
    }
}
