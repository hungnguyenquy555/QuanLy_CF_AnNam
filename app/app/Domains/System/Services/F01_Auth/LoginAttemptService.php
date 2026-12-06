<?php

namespace App\Domains\System\Services\F01_Auth;

use App\Domains\Shared\AuditService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-account failed-login counter with exponential temporary lockout, plus email+IP / IP rate limits (F01.09, F01.12).
 *
 * The public sign-in page stays CafeController::login (/login) and the 2FA challenge stays TwoFactorController.
 * This service is the credential check that the chief is asked to call from CafeController::login
 * (docs/contract-requests/F01.md); it never signs anyone in by itself.
 */
class LoginAttemptService
{
    public const MAX_FAILED_BEFORE_LOCK = 5;

    public const BASE_LOCK_MINUTES = 15;

    public const MAX_LOCK_MINUTES = 60;

    public const RATE_LIMIT_EMAIL_IP_MAX = 5;

    public const RATE_LIMIT_IP_MAX = 30;

    public const RATE_LIMIT_DECAY_SECONDS = 60;

    /**
     * Validate credentials, apply rate-limiting and temporary lockout rules, and return next auth state.
     *
     * @return array{status: string, user?: User, retry_after?: int, locked_until?: Carbon}
     */
    public function attemptLogin(string $email, string $password, string $ip, ?string $userAgent): array
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $emailIpKey = $this->emailIpLimiterKey($normalizedEmail, $ip);
        $ipKey = $this->ipLimiterKey($ip);

        if (RateLimiter::tooManyAttempts($emailIpKey, self::RATE_LIMIT_EMAIL_IP_MAX)) {
            $retryAfter = RateLimiter::availableIn($emailIpKey);
            $this->recordAnonymousFailure($normalizedEmail, $ip, $userAgent, 'rate_limited');

            return ['status' => 'rate_limited', 'retry_after' => max(1, $retryAfter)];
        }

        if (RateLimiter::tooManyAttempts($ipKey, self::RATE_LIMIT_IP_MAX)) {
            $retryAfter = RateLimiter::availableIn($ipKey);
            $this->recordAnonymousFailure($normalizedEmail, $ip, $userAgent, 'ip_rate_limited');

            return ['status' => 'rate_limited', 'retry_after' => max(1, $retryAfter)];
        }

        $user = User::query()->where('email', $normalizedEmail)->first();

        if (! $user) {
            RateLimiter::hit($emailIpKey, self::RATE_LIMIT_DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::RATE_LIMIT_DECAY_SECONDS);
            $this->recordAnonymousFailure($normalizedEmail, $ip, $userAgent, 'invalid_credentials');

            return ['status' => 'invalid_credentials'];
        }

        if ($user->locked_until !== null && Carbon::parse($user->locked_until)->isFuture()) {
            $lockedUntil = Carbon::parse($user->locked_until);
            AuditService::record(
                'auth.login_blocked',
                'user',
                (int) $user->id,
                $this->loginDetails($user->email, $userAgent, ['reason' => 'temp_locked', 'locked_until' => $lockedUntil->toIso8601String()]),
                branchId: $user->branch_id ? (int) $user->branch_id : null,
                actorId: null
            );

            return ['status' => 'temp_locked', 'locked_until' => $lockedUntil];
        }

        if (! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($emailIpKey, self::RATE_LIMIT_DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::RATE_LIMIT_DECAY_SECONDS);

            $lockedUntil = $this->registerFailedAttempt((int) $user->id, $user->email, $userAgent);
            if ($lockedUntil !== null) {
                return ['status' => 'temp_locked', 'locked_until' => $lockedUntil];
            }

            return ['status' => 'invalid_credentials'];
        }

        RateLimiter::clear($emailIpKey);

        // Only a caller who already knows the password learns that the account is disabled.
        if (! $user->active) {
            AuditService::record(
                'auth.login_blocked',
                'user',
                (int) $user->id,
                $this->loginDetails($user->email, $userAgent, ['reason' => 'account_disabled']),
                branchId: $user->branch_id ? (int) $user->branch_id : null,
                actorId: null
            );

            return ['status' => 'blocked'];
        }

        if ($user->two_factor_confirmed_at !== null) {
            return ['status' => 'two_factor_required', 'user' => $user];
        }

        $this->markLoginSucceeded($user, false, $userAgent);

        return ['status' => 'authenticated', 'user' => $user];
    }

    private function markLoginSucceeded(User $user, bool $twoFactor, ?string $userAgent): void
    {
        $now = now();
        DB::table('users')->where('id', $user->id)->update([
            'failed_login_count' => 0,
            'locked_until' => null,
            'last_login_at' => $now,
            'updated_at' => $now,
        ]);

        $user->failed_login_count = 0;
        $user->locked_until = null;
        $user->last_login_at = $now;

        AuditService::record(
            'auth.login',
            'user',
            (int) $user->id,
            $this->loginDetails($user->email, $userAgent, [
                'two_factor' => $twoFactor,
                'status' => 'success',
            ]),
            branchId: $user->branch_id ? (int) $user->branch_id : null,
            actorId: (int) $user->id
        );
    }

    private function registerFailedAttempt(
        int $userId,
        string $email,
        ?string $userAgent,
        string $auditAction = 'auth.login_failed'
    ): ?Carbon {
        return DB::transaction(function () use ($userId, $email, $userAgent, $auditAction): ?Carbon {
            $row = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if (! $row) {
                return null;
            }

            $failedCount = (int) ($row->failed_login_count ?? 0) + 1;
            $lockedUntil = null;

            if ($failedCount >= self::MAX_FAILED_BEFORE_LOCK) {
                $tier = intdiv($failedCount - self::MAX_FAILED_BEFORE_LOCK, self::MAX_FAILED_BEFORE_LOCK);
                $minutes = min(self::MAX_LOCK_MINUTES, self::BASE_LOCK_MINUTES * (1 << min($tier, 4)));
                $lockedUntil = now()->addMinutes($minutes);
            }

            DB::table('users')->where('id', $userId)->update([
                'failed_login_count' => $failedCount,
                'locked_until' => $lockedUntil,
                'updated_at' => now(),
            ]);

            $branchId = $row->branch_id ? (int) $row->branch_id : null;

            AuditService::record(
                $auditAction,
                'user',
                $userId,
                $this->loginDetails($email, $userAgent, [
                    'failed_login_count' => $failedCount,
                    'status' => 'failed',
                ]),
                branchId: $branchId,
                actorId: null
            );

            if ($lockedUntil !== null) {
                AuditService::record(
                    'auth.account_temp_locked',
                    'user',
                    $userId,
                    $this->loginDetails($email, $userAgent, [
                        'failed_login_count' => $failedCount,
                        'locked_until' => $lockedUntil->toIso8601String(),
                        'status' => 'temp_locked',
                    ]),
                    branchId: $branchId,
                    actorId: null
                );
            }

            return $lockedUntil;
        }, 3);
    }

    private function recordAnonymousFailure(string $email, string $ip, ?string $userAgent, string $reason): void
    {
        AuditService::record(
            'auth.login_failed',
            'user',
            0,
            $this->loginDetails($email, $userAgent, [
                'reason' => $reason,
                'ip' => $ip,
                'status' => 'failed',
            ]),
            actorId: null
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function loginDetails(string $email, ?string $userAgent, array $extra = []): array
    {
        $parsed = DeviceAgentParser::parse($userAgent);

        return array_merge([
            'email_masked' => DeviceAgentParser::maskEmail($email),
            'device' => $parsed['device_label'],
            'device_type' => $parsed['device_type'],
            'user_agent' => $parsed['raw_short'],
        ], $extra);
    }

    private function emailIpLimiterKey(string $email, string $ip): string
    {
        return 'f01-login:email_ip:'.$email.'|'.$ip;
    }

    private function ipLimiterKey(string $ip): string
    {
        return 'f01-login:ip:'.$ip;
    }
}
