<?php

namespace App\Domains\Shared;

use App\Support\StaffRoles;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Server-side RBAC + multi-role + branch scope guard (SRS Section 2, BR-05, F02, F08).
 * Deny-by-default: only explicit permissions or owner role pass.
 */
final class RbacService
{
    public const SYSTEM_ROLES = [
        'owner' => 'Chủ quán',
        'manager' => 'Quản lý',
        'cashier' => 'Thu ngân',
        'waiter' => 'Phục vụ',
        'barista' => 'Pha chế',
        'warehouse' => 'Thủ kho',
        'accountant' => 'Kế toán',
        'marketing' => 'Marketing / CMS',
    ];

    /**
     * Default permission matrix per SRS Section 2 when no explicit override exists in role_permissions.
     *
     * @var array<string, list<string>>
     */
    private const DEFAULT_PERMISSIONS = [
        'manager' => [
            'orders.view', 'orders.create', 'orders.pay', 'orders.discount', 'orders.cancel', 'orders.refund',
            'shifts.view', 'shifts.approve', 'catalog.view', 'catalog.edit', 'inventory.view', 'inventory.manage',
            'kitchen.operate', 'reports.view', 'hr.view', 'crm.view', 'audit.view',
        ],
        'cashier' => [
            'orders.view', 'orders.create', 'orders.pay', 'orders.discount', 'orders.refund',
            'shifts.own', 'catalog.view', 'kitchen.operate', 'crm.lookup', 'reports.own_shift',
        ],
        'waiter' => [
            'orders.view', 'orders.create', 'tables.manage', 'catalog.view', 'kitchen.serve',
        ],
        'barista' => [
            'orders.view', 'kitchen.operate', 'catalog.view', 'recipes.instructions',
        ],
        'warehouse' => [
            'inventory.view', 'inventory.manage', 'purchasing.manage', 'suppliers.manage', 'catalog.view',
        ],
        'accountant' => [
            'orders.view', 'shifts.view', 'finance.manage', 'debts.manage', 'payroll.manage',
            'reports.view', 'reports.profit', 'inventory.cost_view', 'audit.view',
        ],
        'marketing' => [
            'cms.manage', 'seo.manage', 'promotions.manage', 'vouchers.manage', 'campaigns.manage', 'crm.view',
        ],
    ];

    /**
     * All effective role codes assigned to a user (primary role + user_roles).
     *
     * @return list<string>
     */
    public static function rolesOf(?object $user = null): array
    {
        $user ??= Auth::guard('web')->user();
        if (! $user) {
            return [];
        }

        $roles = $user->role ? [(string) $user->role] : [];
        $extra = DB::table('user_roles')->where('user_id', $user->id)->pluck('role_code')->all();

        return array_values(array_unique(array_merge($roles, $extra)));
    }

    public static function hasAnyRole(array $allowedRoles, ?object $user = null): bool
    {
        $roles = self::rolesOf($user);
        if (in_array('owner', $roles, true)) {
            return true;
        }

        return count(array_intersect($roles, $allowedRoles)) > 0;
    }

    public static function allowed(string $permission, ?object $user = null): bool
    {
        $user ??= Auth::guard('web')->user();
        if (! $user || (isset($user->active) && ! $user->active)) {
            return false;
        }

        $roles = self::rolesOf($user);
        if (in_array('owner', $roles, true)) {
            return true;
        }

        foreach ($roles as $role) {
            $stored = DB::table('role_permissions')->where('role', $role)->where('permission', $permission)->value('allowed');
            if ($stored !== null) {
                if ((bool) $stored) {
                    return true;
                }

                continue;
            }
            if (StaffRoles::allowed($role, $permission) || in_array($permission, self::DEFAULT_PERMISSIONS[$role] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every permission a staff member holds, read with two queries: the same answers as allowed(), for pages that need
     * many at once (the menu). The owner may do everything, so check for that role first.
     *
     * @return list<string>
     */
    public static function permissionsOf(?object $user = null): array
    {
        $user ??= Auth::guard('web')->user();
        if (! $user || (isset($user->active) && ! $user->active)) {
            return [];
        }

        $roles = self::rolesOf($user);
        $stored = DB::table('role_permissions')->whereIn('role', $roles)->get(['role', 'permission', 'allowed'])->groupBy('role');
        $held = [];
        foreach ($roles as $role) {
            $byDefault = array_fill_keys(self::DEFAULT_PERMISSIONS[$role] ?? [], true);
            $chosen = ($stored[$role] ?? collect())->pluck('allowed', 'permission')->all();
            $held += array_filter([...$byDefault, ...$chosen]);
        }

        return array_keys($held);
    }

    /**
     * The permissions of one role: what the owner saved, or the usual ones of the role where nothing was saved.
     *
     * @return list<string>
     */
    public static function permissionsOfRole(string $role): array
    {
        $chosen = DB::table('role_permissions')->where('role', $role)->pluck('allowed', 'permission')->all();

        return array_keys(array_filter([...array_fill_keys(self::DEFAULT_PERMISSIONS[$role] ?? [], true), ...$chosen]));
    }

    /**
     * Whether a role usually holds a permission, before the owner changes it.
     */
    public static function allowsByDefault(string $role, string $permission): bool
    {
        return in_array($permission, self::DEFAULT_PERMISSIONS[$role] ?? [], true);
    }

    public static function requireRoles(array $allowedRoles): void
    {
        $user = Auth::guard('web')->user();
        abort_unless($user && (! isset($user->active) || $user->active) && self::hasAnyRole($allowedRoles, $user), 403, 'Tài khoản không có quyền truy cập chức năng này.');
    }

    public static function requirePermission(string $permission): void
    {
        abort_unless(self::allowed($permission), 403, 'Tài khoản không có quyền thao tác này.');
    }

    public static function defaultBranchId(): int
    {
        $branch = DB::table('branches')->where('is_default', true)->first()
            ?? DB::table('branches')->where('active', true)->orderBy('id')->first();

        if ($branch) {
            return (int) $branch->id;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Cơ sở chính',
            'code' => 'MAIN',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function canAccessBranch(int $branchId, ?object $user = null): bool
    {
        $user ??= Auth::guard('web')->user();
        if (! $user) {
            return false;
        }
        if (in_array('owner', self::rolesOf($user), true)) {
            return true;
        }
        if (! empty($user->branch_id) && (int) $user->branch_id === $branchId) {
            return true;
        }
        if (DB::table('user_roles')->where('user_id', $user->id)->where('branch_id', $branchId)->exists()) {
            return true;
        }

        // Single-branch V1 fallback when user has no explicit branch restriction yet.
        return empty($user->branch_id) && ! DB::table('user_roles')->where('user_id', $user->id)->whereNotNull('branch_id')->exists();
    }

    public static function requireBranchAccess(int $branchId): void
    {
        abort_unless(self::canAccessBranch($branchId), 403, 'Không có quyền truy cập dữ liệu của chi nhánh này.');
    }
}
