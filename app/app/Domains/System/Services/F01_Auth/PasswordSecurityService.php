<?php

namespace App\Domains\System\Services\F01_Auth;

use App\Domains\Shared\AuditService;
use App\Models\User;
use App\Support\ShopMailbox;
use App\Support\ShopNetwork;
use App\Support\ShopSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Staff "forgot password": non-enumerating, throttled, one-time expiring reset tokens (F01.04).
 *
 * Changing a known password stays CafeController::changePassword (/account/password).
 */
class PasswordSecurityService
{
    public const RESET_EXPIRE_MINUTES = 60;

    public const RESET_EMAIL_IP_MAX = 3;

    public const RESET_IP_MAX = 15;

    public const RESET_DECAY_SECONDS = 900;

    /**
     * Issue a one-time password reset token without revealing whether the account exists (F01.04).
     *
     * @return array{rate_limited: bool, retry_after?: int}
     */
    public function requestReset(string $email, string $ip): array
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $emailIpKey = 'f01-reset:email_ip:'.$normalizedEmail.'|'.$ip;
        $ipKey = 'f01-reset:ip:'.$ip;

        if (RateLimiter::tooManyAttempts($emailIpKey, self::RESET_EMAIL_IP_MAX)) {
            return ['rate_limited' => true, 'retry_after' => max(1, RateLimiter::availableIn($emailIpKey))];
        }

        if (RateLimiter::tooManyAttempts($ipKey, self::RESET_IP_MAX)) {
            return ['rate_limited' => true, 'retry_after' => max(1, RateLimiter::availableIn($ipKey))];
        }

        RateLimiter::hit($emailIpKey, self::RESET_DECAY_SECONDS);
        RateLimiter::hit($ipKey, self::RESET_DECAY_SECONDS);

        $user = User::query()
            ->where('email', $normalizedEmail)
            ->where('active', true)
            ->first();

        if (! $user) {
            return ['rate_limited' => false];
        }

        $plainToken = Str::random(64);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $normalizedEmail],
            [
                'token' => hash('sha256', $plainToken),
                'created_at' => now(),
            ]
        );

        // The shop's own address, never the one in the request: anyone can ask for a reset under a made-up host name.
        // The email address is deliberately kept out of the URL; the user types it again on the form.
        $resetUrl = ShopNetwork::url(route('f01.password.reset', ['token' => $plainToken], false));
        $shop = ShopSettings::get('shop_name');
        $text = "Chào {$user->name},\n\n"
            ."Bạn (hoặc ai đó) vừa yêu cầu đặt lại mật khẩu tài khoản nhân viên {$shop}.\n"
            .'Bấm vào liên kết dưới đây để đặt mật khẩu mới. Liên kết chỉ dùng được một lần, trong '.self::RESET_EXPIRE_MINUTES." phút:\n{$resetUrl}\n\n"
            .'Nếu bạn không yêu cầu, hãy bỏ qua thư này. Mật khẩu của bạn vẫn như cũ.';
        // Sent after the answer, so that a slower answer does not tell which emails have an account.
        defer(fn () => ShopMailbox::sendText($normalizedEmail, "Đặt lại mật khẩu tài khoản · {$shop}", $text));

        AuditService::record(
            'f01.password_reset_requested',
            'user',
            (int) $user->id,
            ['email_masked' => DeviceAgentParser::maskEmail($normalizedEmail)],
            branchId: $user->branch_id ? (int) $user->branch_id : null,
            actorId: null
        );

        return ['rate_limited' => false];
    }

    /**
     * Validate and consume a one-time reset token, reset password, and revoke all active sessions.
     */
    public function resetPassword(string $email, string $plainToken, string $newPassword): bool
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $tokenHash = hash('sha256', trim($plainToken));

        return DB::transaction(function () use ($normalizedEmail, $tokenHash, $newPassword): bool {
            $record = DB::table('password_reset_tokens')
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->first();

            if (! $record || empty($record->created_at)) {
                return false;
            }

            $expired = Carbon::parse($record->created_at)->addMinutes(self::RESET_EXPIRE_MINUTES)->isPast();
            $matches = hash_equals((string) $record->token, $tokenHash);

            if ($expired || ! $matches) {
                if ($expired) {
                    DB::table('password_reset_tokens')->where('email', $normalizedEmail)->delete();
                }

                return false;
            }

            $user = User::query()->where('email', $normalizedEmail)->lockForUpdate()->first();
            if (! $user || ! $user->active) {
                return false;
            }

            // Consume the token immediately so it can never be reused.
            DB::table('password_reset_tokens')->where('email', $normalizedEmail)->delete();

            $user->forceFill([
                'password' => $newPassword,
                'remember_token' => Str::random(60),
                'failed_login_count' => 0,
                'locked_until' => null,
            ])->save();

            $revokedSessions = DB::table('sessions')->where('user_id', $user->id)->delete();

            AuditService::record(
                'f01.password_reset_completed',
                'user',
                (int) $user->id,
                ['revoked_sessions' => $revokedSessions],
                branchId: $user->branch_id ? (int) $user->branch_id : null,
                actorId: (int) $user->id
            );

            return true;
        }, 3);
    }
}
