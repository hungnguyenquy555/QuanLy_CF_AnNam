<?php

namespace App\Support;

use App\Domains\Shared\RbacService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Which of the older screens each staff role works on, the role names, and the test accounts for quick sign-in.
 * The menu and the screen opened after signing in are in StaffMenu.
 */
class StaffRoles
{
    /**
     * @var array<string, string>
     */
    public const LABELS = [
        'owner' => 'Chủ quán',
        'manager' => 'Quản lý',
        'cashier' => 'Quầy / thu ngân',
        'waiter' => 'Phục vụ',
        'barista' => 'Pha chế',
        'warehouse' => 'Thủ kho',
        'accountant' => 'Kế toán',
        'marketing' => 'Marketing',
    ];

    /**
     * Older screens open to each role. The owner sees everything; staff see only the screens of their own job.
     *
     * @var array<string, list<string>>
     */
    public const SCREENS = [
        'owner' => ['dashboard', 'floor', 'kitchen', 'orders', 'deliveries', 'shift', 'admin'],
        'manager' => ['dashboard', 'floor', 'kitchen', 'orders', 'deliveries', 'shift'],
        'cashier' => ['dashboard', 'floor', 'kitchen', 'orders', 'deliveries', 'shift'],
        'barista' => ['kitchen', 'deliveries'],
    ];

    /**
     * Quick sign-in accounts offered on the sign-in page when CAFE_DEMO_LOGIN is on (never in production).
     * Accounts marked "existing" are real accounts that must already exist; they are never created here, and an
     * account with two-factor sign-in still has to enter its code.
     *
     * @var array<string, array{email: string, name: string, icon: string, summary: string, existing?: bool}>
     */
    public const DEMO_ACCOUNTS = [
        'owner' => ['email' => 'chuquan@quanmau.test', 'name' => 'Chủ quán', 'icon' => 'bi-shield-check', 'summary' => 'Toàn quyền: báo cáo, thực đơn, kho, bàn & QR, nhân viên, cấu hình.', 'existing' => true],
        'cashier' => ['email' => 'thungan@quanmau.test', 'name' => 'Thử · Thu ngân', 'icon' => 'bi-cash-coin', 'summary' => 'Vận hành, sơ đồ bàn, gọi món tại quầy, xem màn pha chế, thu tiền, ca & két.'],
        'barista' => ['email' => 'phache@quanmau.test', 'name' => 'Thử · Pha chế', 'icon' => 'bi-cup-hot', 'summary' => 'Chỉ màn pha chế: nhận phiếu, bắt đầu pha, báo xong.'],
    ];

    /**
     * The old automatically created test owner, replaced by the shop's real owner account for quick sign-in.
     */
    public const RETIRED_DEMO_OWNER = 'demo.chuquan@quanmau.test';

    /**
     * Quick sign-in buttons available only in the explicitly enabled, non-production demo mode.
     *
     * @return array<string, array{email: string, name: string, icon: string, summary: string, existing?: bool}>
     */
    public static function quickAccounts(): array
    {
        if (! self::demoLoginEnabled()) {
            return [];
        }

        return array_filter(self::DEMO_ACCOUNTS, fn (array $account): bool => ! ($account['existing'] ?? false)
            || User::query()->where('email', $account['email'])->where('active', true)->where('role', 'owner')->exists());
    }

    /**
     * Whether this account is one of the quick sign-in buttons: anyone may enter it, so a second factor protects nothing.
     */
    public static function isQuickAccount(string $email): bool
    {
        return in_array($email, array_column(self::quickAccounts(), 'email'), true);
    }

    public static function can(?string $role, string $screen): bool
    {
        return in_array($screen, self::SCREENS[$role] ?? [], true);
    }

    public static function allowed(?string $role, string $permission): bool
    {
        if ($role === 'owner') {
            return true;
        }
        $stored = DB::table('role_permissions')->where('role', $role)->where('permission', $permission)->value('allowed');

        return $stored === null ? RbacService::allowsByDefault((string) $role, $permission) : (bool) $stored;
    }

    public static function label(?string $role): string
    {
        return self::LABELS[$role] ?? 'Nhân viên';
    }

    /**
     * The roles an owner gives to staff accounts, with their names. The owner role is never handed out this way.
     *
     * @return array<string, string>
     */
    public static function assignable(): array
    {
        return array_diff_key(self::LABELS, ['owner' => true]);
    }

    public static function demoLoginEnabled(): bool
    {
        return (bool) config('cafe.demo_login') && ! app()->isProduction();
    }
}
