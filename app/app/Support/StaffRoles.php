<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Which screens each staff role works on, where it lands after signing in, and the test accounts for quick sign-in.
 */
class StaffRoles
{
    /**
     * @var array<string, string>
     */
    public const LABELS = [
        'owner' => 'Chủ quán',
        'cashier' => 'Quầy / thu ngân',
        'barista' => 'Pha chế',
    ];

    /**
     * Screens shown to each role. The owner sees everything; staff see only the screens of their own job.
     *
     * @var array<string, list<string>>
     */
    public const SCREENS = [
        'owner' => ['dashboard', 'floor', 'kitchen', 'orders', 'shift', 'admin'],
        'cashier' => ['dashboard', 'floor', 'kitchen', 'orders', 'shift'],
        'barista' => ['kitchen'],
    ];

    /**
     * Quick sign-in accounts offered on the sign-in page when CAFE_DEMO_LOGIN is on (never in production).
     * Accounts marked "existing" are real accounts that must already exist; they are never created here, and an
     * account with two-factor sign-in still has to enter its code.
     *
     * @var array<string, array{email: string, name: string, icon: string, summary: string, existing?: bool}>
     */
    public const DEMO_ACCOUNTS = [
        'owner' => ['email' => 'admin@annam.local', 'name' => 'Chủ quán', 'icon' => 'bi-shield-check', 'summary' => 'Tài khoản admin@annam.local · toàn quyền: báo cáo, thực đơn, kho, bàn & QR, nhân viên, cấu hình.', 'existing' => true],
        'cashier' => ['email' => 'demo.thungan@annam.test', 'name' => 'Thử · Thu ngân', 'icon' => 'bi-cash-coin', 'summary' => 'Vận hành, sơ đồ bàn, gọi món tại quầy, xem màn pha chế, thu tiền, ca & két.'],
        'barista' => ['email' => 'demo.phache@annam.test', 'name' => 'Thử · Pha chế', 'icon' => 'bi-cup-hot', 'summary' => 'Chỉ màn pha chế: nhận phiếu, bắt đầu pha, báo xong.'],
    ];

    /**
     * The old automatically created test owner, replaced by the shop's real owner account for quick sign-in.
     */
    public const RETIRED_DEMO_OWNER = 'demo.chuquan@annam.test';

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

        return $stored === null ? false : (bool) $stored;
    }

    /**
     * The first screen a role opens after signing in.
     */
    public static function home(?string $role): string
    {
        return self::can($role, 'dashboard') ? route('staff.dashboard') : route('staff.kitchen');
    }

    public static function label(?string $role): string
    {
        return self::LABELS[$role] ?? 'Nhân viên';
    }

    public static function demoLoginEnabled(): bool
    {
        return (bool) config('cafe.demo_login') && ! app()->isProduction();
    }
}
