<?php

namespace App\Domains\System\Services\F01_Auth;

use App\Domains\Shared\AuditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-account wrong-password counter with a growing temporary lock (F01.09): every 5th wrong password in a row locks the
 * account, for 15, 30, then 60 minutes. The staff sign-in (CafeController::login) and the website sign-in of customers
 * (CustomerAccountController::login, A08) ask it before letting anyone in. The email+IP and IP limits (F01.12) are the "login" rate limiter in AppServiceProvider.
 */
class LoginAttemptService
{
    /** Wrong passwords it takes to lock an account, counted anew after each lock has run out. */
    public const MAX_FAILED_BEFORE_LOCK = 5;

    public const BASE_LOCK_MINUTES = 15;

    public const MAX_LOCK_MINUTES = 60;

    /**
     * When a temporarily locked account opens again; null when it is not locked.
     */
    public function lockedUntil(object $account): ?Carbon
    {
        $lockedUntil = ($account->locked_until ?? null) !== null ? Carbon::parse($account->locked_until) : null;

        return $lockedUntil?->isFuture() ? $lockedUntil : null;
    }

    /**
     * Count one wrong password of a staff account. Returns when the account opens again if this attempt locked it.
     */
    public function countFailure(int $userId, ?string $userAgent): ?Carbon
    {
        return $this->count('users', $userId, 'auth.account_temp_locked', 'user', $userAgent);
    }

    /**
     * The same for a customer of the website.
     */
    public function countCustomerFailure(int $customerId, ?string $userAgent): ?Carbon
    {
        return $this->customersHaveLock() ? $this->count('customers', $customerId, 'auth.customer_temp_locked', 'customer', $userAgent) : null;
    }

    /**
     * Start a customer's count again: after a right password or a new one.
     */
    public function clearCustomer(int $customerId): void
    {
        if ($this->customersHaveLock()) {
            DB::table('customers')->where('id', $customerId)->update(['failed_login_count' => 0, 'locked_until' => null]);
        }
    }

    /**
     * The shop opens a customer's account, or takes back wrong passwords that have not locked it yet (E01). False when there
     * was nothing to take back, so a second press writes no second entry.
     */
    public function unlockCustomer(int $customerId): bool
    {
        if (! $this->customersHaveLock()) {
            return false;
        }

        return DB::transaction(function () use ($customerId): bool {
            $customer = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first();
            if ($this->lockedUntil($customer) === null && (int) $customer->failed_login_count === 0) {
                return false;
            }
            $this->clearCustomer($customerId);
            AuditService::record('auth.customer_unlocked', 'customer', $customerId, [],
                ['failed_login_count' => (int) $customer->failed_login_count, 'locked_until' => $customer->locked_until],
                ['failed_login_count' => 0, 'locked_until' => null]);

            return true;
        }, 3);
    }

    /**
     * False until the migration add_login_lock_to_customers has run: customers then sign in as before, without a lock.
     */
    private function customersHaveLock(): bool
    {
        return Schema::hasColumns('customers', ['failed_login_count', 'locked_until']);
    }

    private function count(string $table, int $accountId, string $action, string $subjectType, ?string $userAgent): ?Carbon
    {
        return DB::transaction(function () use ($table, $accountId, $action, $subjectType, $userAgent): ?Carbon {
            $account = DB::table($table)->where('id', $accountId)->lockForUpdate()->first();
            // Another sign-in sent at the same moment has just locked the account: leave that lock and its count alone.
            if ($runningLock = $this->lockedUntil($account)) {
                return $runningLock;
            }
            $failedCount = (int) $account->failed_login_count + 1;
            $lockedUntil = null;
            if ($failedCount % self::MAX_FAILED_BEFORE_LOCK === 0) {
                $tier = intdiv($failedCount, self::MAX_FAILED_BEFORE_LOCK) - 1;
                $lockedUntil = now()->addMinutes(min(self::MAX_LOCK_MINUTES, self::BASE_LOCK_MINUTES * (1 << min($tier, 4))));
            }
            DB::table($table)->where('id', $accountId)->update(['failed_login_count' => $failedCount, 'locked_until' => $lockedUntil, 'updated_at' => now()]);

            if ($lockedUntil !== null) {
                $device = DeviceAgentParser::parse($userAgent);
                AuditService::record($action, $subjectType, $accountId, [
                    'email_masked' => DeviceAgentParser::maskEmail($account->email),
                    'device' => $device['device_label'],
                    'device_type' => $device['device_type'],
                    'user_agent' => $device['raw_short'],
                    'failed_login_count' => $failedCount,
                    'locked_until' => $lockedUntil->toIso8601String(),
                    'status' => 'temp_locked',
                ], branchId: ($account->branch_id ?? null) ? (int) $account->branch_id : null, actorId: null);
            }

            return $lockedUntil;
        }, 3);
    }

    public static function lockedMessage(Carbon $lockedUntil, string $wayOut = 'bấm "Quên mật khẩu?" hoặc nhờ chủ quán mở khóa'): string
    {
        return 'Tài khoản đang tạm khóa vì nhập sai mật khẩu nhiều lần. Hãy thử lại sau '.max(1, (int) ceil(now()->diffInMinutes($lockedUntil)))
            .' phút, '.$wayOut.'.';
    }
}
