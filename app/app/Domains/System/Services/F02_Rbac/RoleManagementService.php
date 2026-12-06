<?php

namespace App\Domains\System\Services\F02_Rbac;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Facades\DB;

/**
 * Quản lý vai trò, ma trận quyền và gán vai trò (F02.01..F02.05, F02.15, F02.17).
 * Chống tự nâng quyền: người cấp không chủ quán chỉ được thay đổi những quyền chính mình đang có,
 * không sửa vai trò mình đang giữ, không gán vai trò cho chính mình, không đụng tới vai trò chủ quán.
 */
final class RoleManagementService
{
    public function __construct(private readonly AccessPolicy $policy) {}

    /**
     * Danh sách vai trò kèm quyền hiệu lực và số tài khoản đang gán.
     *
     * @return list<array<string, mixed>>
     */
    public function listRoles(): array
    {
        $roles = DB::table('roles')->orderByDesc('is_system')->orderBy('id')->get();

        return $roles->map(function (object $role): array {
            return [
                'id' => (int) $role->id,
                'code' => $role->code,
                'name' => $role->name,
                'description' => $role->description,
                'active' => (bool) $role->active,
                'is_system' => (bool) $role->is_system,
                'permissions' => $this->policy->rolePermissions($role->code),
                'assigned_count' => $this->assignedUserIds($role->code)->count(),
                'discount_max_percent' => $this->policy->roleLimit('discount_max_percent', $role->code),
                'refund_max_amount' => $this->policy->roleLimit('refund_max_amount', $role->code),
            ];
        })->values()->all();
    }

    /**
     * F02.01: tạo vai trò với mã, tên và danh sách quyền hợp lệ.
     *
     * @param  array{code: string, name: string, description?: string|null, permissions?: list<string>}  $data
     */
    public function create(object $actor, array $data): object
    {
        $permissions = $this->normalizePermissions($data['permissions'] ?? []);
        $this->guardGrant($actor, $permissions);

        return DB::transaction(function () use ($actor, $data, $permissions): object {
            $code = strtolower(trim($data['code']));
            abort_if(DB::table('roles')->where('code', $code)->lockForUpdate()->exists(), 422, 'Mã vai trò đã tồn tại.');

            $id = (int) DB::table('roles')->insertGetId([
                'code' => $code,
                'name' => trim($data['name']),
                'description' => $data['description'] ?? null,
                'active' => true,
                'is_system' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->writeMatrix($code, $permissions);

            AuditService::record('role.created', 'role', $id, ['code' => $code], null, [
                'code' => $code, 'name' => trim($data['name']), 'permissions' => $permissions,
            ], actorId: (int) $actor->id);

            return DB::table('roles')->where('id', $id)->first();
        });
    }

    /**
     * F02.02: thay quyền theo quyền người cấp, ghi trước/sau.
     *
     * @param  array{name?: string, description?: string|null, permissions?: list<string>}  $data
     */
    public function update(object $actor, int $roleId, array $data): object
    {
        $role = $this->findRole($roleId);
        abort_if($role->code === 'owner', 403, 'Vai trò chủ quán luôn có toàn quyền, không chỉnh sửa được.');
        $this->guardNotOwnRole($actor, $role->code);

        $before = $this->policy->rolePermissions($role->code);
        $after = array_key_exists('permissions', $data) ? $this->normalizePermissions($data['permissions'] ?? []) : $before;
        $changed = array_values(array_unique(array_merge(array_diff($after, $before), array_diff($before, $after))));
        $this->guardGrant($actor, $changed);

        return DB::transaction(function () use ($actor, $role, $data, $before, $after, $changed): object {
            $fields = ['updated_at' => now()];
            if (isset($data['name'])) {
                $fields['name'] = trim($data['name']);
            }
            if (array_key_exists('description', $data)) {
                $fields['description'] = $data['description'];
            }
            DB::table('roles')->where('id', $role->id)->update($fields);
            $this->writeMatrix($role->code, $after);

            AuditService::record('role.permissions_updated', 'role', (int) $role->id, [
                'code' => $role->code,
                'granted' => array_values(array_diff($after, $before)),
                'revoked' => array_values(array_diff($before, $after)),
                'changed_count' => count($changed),
            ], [
                'name' => $role->name, 'description' => $role->description, 'permissions' => $before,
            ], [
                'name' => $fields['name'] ?? $role->name,
                'description' => array_key_exists('description', $fields) ? $fields['description'] : $role->description,
                'permissions' => $after,
            ], actorId: (int) $actor->id);

            return DB::table('roles')->where('id', $role->id)->first();
        });
    }

    /**
     * F02.04: sao chép nhóm quyền của vai trò mẫu sang vai trò mới, kiểm tra quyền cấp.
     */
    public function cloneRole(object $actor, int $sourceId, string $code, string $name): object
    {
        $source = $this->findRole($sourceId);
        if ($source->code === 'owner') {
            abort_unless($this->policy->isOwner($actor), 403, 'Chỉ chủ quán được sao chép nhóm quyền chủ quán.');
        }
        $permissions = $source->code === 'owner' ? PermissionCatalog::codes() : $this->policy->rolePermissions($source->code);

        $role = $this->create($actor, [
            'code' => $code,
            'name' => $name,
            'description' => 'Sao chép từ '.$source->name,
            'permissions' => $permissions,
        ]);
        AuditService::record('role.cloned', 'role', (int) $role->id, ['source_role' => $source->code, 'code' => $role->code], actorId: (int) $actor->id);

        return $role;
    }

    /**
     * F02.03: ngừng sử dụng vai trò; tài khoản còn gán phải được chuyển sang vai trò khác. Không xóa lịch sử.
     *
     * @return array{role: object, reassigned_users: list<int>}
     */
    public function deactivate(object $actor, int $roleId, string $reason, ?string $reassignTo): array
    {
        $role = $this->findRole($roleId);
        abort_if($role->code === 'owner', 422, 'Không thể ngừng vai trò chủ quán.');
        abort_unless((bool) $role->active, 422, 'Vai trò đã ngừng sử dụng.');
        $this->guardNotOwnRole($actor, $role->code);

        $assigned = $this->assignedUserIds($role->code)->all();
        if ($assigned !== [] && ($reassignTo === null || $reassignTo === '')) {
            abort(422, 'Còn '.count($assigned).' tài khoản đang giữ vai trò này. Chọn vai trò thay thế trước khi ngừng.');
        }
        if ($reassignTo !== null && $reassignTo !== '') {
            abort_if($reassignTo === $role->code, 422, 'Vai trò thay thế phải khác vai trò đang ngừng.');
            abort_if($reassignTo === 'owner', 403, 'Không được chuyển tài khoản sang vai trò chủ quán.');
            abort_unless(DB::table('roles')->where('code', $reassignTo)->where('active', true)->exists(), 422, 'Vai trò thay thế không hợp lệ hoặc đã ngừng.');
            $this->guardGrant($actor, $this->policy->rolePermissions($reassignTo));
        }

        return DB::transaction(function () use ($actor, $role, $reason, $reassignTo, $assigned): array {
            if ($reassignTo !== null && $reassignTo !== '') {
                DB::table('users')->where('role', $role->code)->update(['role' => $reassignTo, 'updated_at' => now()]);
                $rows = DB::table('user_roles')->where('role_code', $role->code)->lockForUpdate()->get();
                foreach ($rows as $row) {
                    $duplicate = DB::table('user_roles')->where('user_id', $row->user_id)->where('role_code', $reassignTo)
                        ->where(fn ($q) => $row->branch_id === null ? $q->whereNull('branch_id') : $q->where('branch_id', $row->branch_id))
                        ->exists();
                    if ($duplicate) {
                        DB::table('user_roles')->where('id', $row->id)->delete();
                    } else {
                        DB::table('user_roles')->where('id', $row->id)->update([
                            'role_code' => $reassignTo, 'assigned_by' => $actor->id, 'updated_at' => now(),
                        ]);
                    }
                }
            }
            DB::table('roles')->where('id', $role->id)->update(['active' => false, 'updated_at' => now()]);

            AuditService::record('role.deactivated', 'role', (int) $role->id, [
                'code' => $role->code, 'reassigned_to' => $reassignTo, 'reassigned_users' => $assigned,
            ], ['active' => true], ['active' => false], $reason, actorId: (int) $actor->id);

            return ['role' => DB::table('roles')->where('id', $role->id)->first(), 'reassigned_users' => array_map('intval', $assigned)];
        });
    }

    public function activate(object $actor, int $roleId): object
    {
        $role = $this->findRole($roleId);
        abort_if((bool) $role->active, 422, 'Vai trò đang được sử dụng.');
        $this->guardGrant($actor, $this->policy->rolePermissions($role->code));

        DB::table('roles')->where('id', $role->id)->update(['active' => true, 'updated_at' => now()]);
        AuditService::record('role.activated', 'role', (int) $role->id, ['code' => $role->code], ['active' => false], ['active' => true], actorId: (int) $actor->id);

        return DB::table('roles')->where('id', $role->id)->first();
    }

    /**
     * F02.05/F02.12: gán nhiều vai trò (kèm phạm vi chi nhánh) cho một tài khoản, không vượt quyền người cấp.
     *
     * @param  list<array{code: string, branch_id?: int|null}>  $assignments
     * @return list<array{role_code: string, branch_id: int|null}>
     */
    public function assignRoles(object $actor, int $targetUserId, array $assignments): array
    {
        $target = DB::table('users')->where('id', $targetUserId)->first();
        abort_unless($target !== null, 404, 'Không tìm thấy tài khoản.');
        $actorIsOwner = $this->policy->isOwner($actor);
        abort_if((int) $actor->id === (int) $target->id && ! $actorIsOwner, 403, 'Không được tự gán vai trò cho chính mình.');
        abort_if(! $actorIsOwner && in_array('owner', RbacService::rolesOf($target), true), 403, 'Không có quyền thay đổi vai trò của chủ quán.');

        $wanted = [];
        foreach ($assignments as $assignment) {
            $code = strtolower(trim((string) $assignment['code']));
            $branchId = isset($assignment['branch_id']) && $assignment['branch_id'] !== '' ? (int) $assignment['branch_id'] : null;
            abort_unless(DB::table('roles')->where('code', $code)->where('active', true)->exists(), 422, 'Vai trò không hợp lệ hoặc đã ngừng: '.$code);
            if ($branchId !== null) {
                abort_unless(DB::table('branches')->where('id', $branchId)->exists(), 422, 'Chi nhánh không tồn tại.');
                abort_unless(RbacService::canAccessBranch($branchId, $actor), 403, 'Không có quyền gán vai trò ở chi nhánh này.');
            }
            $wanted[$code.'|'.($branchId ?? '')] = ['role_code' => $code, 'branch_id' => $branchId];
        }
        $wanted = array_values($wanted);

        $beforeRows = DB::table('user_roles')->where('user_id', $target->id)->orderBy('id')->get(['role_code', 'branch_id'])
            ->map(fn (object $row): array => ['role_code' => $row->role_code, 'branch_id' => $row->branch_id === null ? null : (int) $row->branch_id])
            ->values()->all();
        $beforeCodes = array_column($beforeRows, 'role_code');
        $afterCodes = array_column($wanted, 'role_code');

        foreach (array_unique(array_merge(array_diff($afterCodes, $beforeCodes), array_diff($beforeCodes, $afterCodes))) as $code) {
            abort_if($code === 'owner' && ! $actorIsOwner, 403, 'Chỉ chủ quán được gán hoặc gỡ vai trò chủ quán.');
            $this->guardGrant($actor, $this->policy->rolePermissions($code));
        }

        $losesOwner = in_array('owner', $beforeCodes, true) && ! in_array('owner', $afterCodes, true) && $target->role !== 'owner';
        if ($losesOwner) {
            abort_if((int) $actor->id === (int) $target->id, 422, 'Chủ quán không được tự gỡ vai trò chủ quán của mình.');
            $this->assertAnotherOwnerRemains((int) $target->id);
        }

        return DB::transaction(function () use ($actor, $target, $wanted, $beforeRows): array {
            DB::table('user_roles')->where('user_id', $target->id)->delete();
            foreach ($wanted as $row) {
                DB::table('user_roles')->insert([
                    'user_id' => $target->id,
                    'role_code' => $row['role_code'],
                    'branch_id' => $row['branch_id'],
                    'assigned_by' => $actor->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            AuditService::record('user.roles_assigned', 'user', (int) $target->id, [
                'primary_role' => $target->role,
            ], ['roles' => $beforeRows], ['roles' => $wanted], actorId: (int) $actor->id);

            return $wanted;
        });
    }

    /**
     * F02.15/F02.17: đặt ngưỡng giảm giá (%) và hạn mức hoàn tiền (VND, số nguyên) theo vai trò.
     */
    public function setLimits(object $actor, string $roleCode, ?int $discountMaxPercent, ?int $refundMaxAmount): void
    {
        abort_unless(DB::table('roles')->where('code', $roleCode)->exists(), 422, 'Vai trò không tồn tại.');
        abort_if($roleCode === 'owner', 422, 'Chủ quán không bị giới hạn ngưỡng.');
        $this->guardNotOwnRole($actor, $roleCode);
        if (! $this->policy->isOwner($actor)) {
            $this->guardGrant($actor, ['orders.discount_approve', 'refunds.approve']);
        }

        DB::transaction(function () use ($actor, $roleCode, $discountMaxPercent, $refundMaxAmount): void {
            $before = [
                'discount_max_percent' => $this->policy->roleLimit('discount_max_percent', $roleCode),
                'refund_max_amount' => $this->policy->roleLimit('refund_max_amount', $roleCode),
            ];
            $after = ['discount_max_percent' => $discountMaxPercent, 'refund_max_amount' => $refundMaxAmount];
            foreach ($after as $kind => $value) {
                $key = AccessPolicy::limitKey($kind, $roleCode);
                if ($value === null) {
                    DB::table('settings')->where('key', $key)->delete();
                } else {
                    DB::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $value, 'updated_at' => now(), 'created_at' => now()]);
                }
            }
            $roleId = (int) DB::table('roles')->where('code', $roleCode)->value('id');
            AuditService::record('role.limits_updated', 'role', $roleId, ['code' => $roleCode], $before, $after, actorId: (int) $actor->id);
        });
    }

    /**
     * Chặn tự nâng quyền: người cấp không phải chủ quán chỉ được thay đổi quyền mình đang có.
     *
     * @param  list<string>  $permissions
     */
    public function guardGrant(object $actor, array $permissions): void
    {
        if ($this->policy->isOwner($actor)) {
            return;
        }
        foreach ($permissions as $permission) {
            abort_if(in_array($permission, PermissionCatalog::OWNER_ONLY, true), 403, 'Chỉ chủ quán được cấp hoặc thu hồi quyền: '.$permission);
            abort_unless($this->policy->allows($actor, $permission), 403, 'Không thể cấp quyền vượt quá quyền của bạn: '.$permission);
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    public function assignedUserIds(string $roleCode): \Illuminate\Support\Collection
    {
        return DB::table('users')->where('role', $roleCode)->pluck('id')
            ->merge(DB::table('user_roles')->where('role_code', $roleCode)->pluck('user_id'))
            ->map(fn ($id): int => (int) $id)->unique()->values();
    }

    private function findRole(int $roleId): object
    {
        $role = DB::table('roles')->where('id', $roleId)->first();
        abort_unless($role !== null, 404, 'Không tìm thấy vai trò.');

        return $role;
    }

    private function guardNotOwnRole(object $actor, string $roleCode): void
    {
        if ($this->policy->isOwner($actor)) {
            return;
        }
        abort_if(in_array($roleCode, RbacService::rolesOf($actor), true), 403, 'Không được tự thay đổi vai trò mình đang giữ.');
    }

    /**
     * @param  mixed  $permissions
     * @return list<string>
     */
    private function normalizePermissions(mixed $permissions): array
    {
        $clean = [];
        foreach ((array) $permissions as $permission) {
            $permission = trim((string) $permission);
            abort_unless(PermissionCatalog::exists($permission), 422, 'Quyền không hợp lệ: '.$permission);
            $clean[] = $permission;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Ghi tường minh mọi quyền trong danh mục (true/false) để ma trận đã lưu ghi đè mặc định.
     *
     * @param  list<string>  $allowed
     */
    private function writeMatrix(string $roleCode, array $allowed): void
    {
        foreach (PermissionCatalog::codes() as $permission) {
            DB::table('role_permissions')->updateOrInsert(
                ['role' => $roleCode, 'permission' => $permission],
                ['allowed' => in_array($permission, $allowed, true), 'updated_at' => now(), 'created_at' => now()],
            );
        }
    }

    private function assertAnotherOwnerRemains(int $exceptUserId): void
    {
        $primaryOwners = DB::table('users')->where('role', 'owner')->where('active', true)->where('id', '!=', $exceptUserId)->pluck('id');
        $extraOwners = DB::table('user_roles as ur')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('ur.role_code', 'owner')->where('u.active', true)->where('u.id', '!=', $exceptUserId)->pluck('u.id');

        abort_if($primaryOwners->merge($extraOwners)->unique()->isEmpty(), 422, 'Không thể gỡ chủ quán cuối cùng đang hoạt động.');
    }
}
