<?php

namespace App\Domains\Management\Services\D05_Employee;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Staff login accounts, role assignment, account lock/recovery, and resignation (D05.11, D05.12, D05.14..D05.16).
 */
class EmployeeAccountService
{
    /**
     * Create a login account linked to an existing employee profile without storing raw passwords (D05.11).
     *
     * @param  array<string, mixed>  $data
     */
    public function createAccount(int $employeeId, array $data, ?string $idempotencyKey, object $actor): int
    {
        $role = (string) $data['role'];
        $this->guardRoleAssignmentPermission($role, $actor);

        $extraRoles = $this->normalizeExtraRoles($data['extra_roles'] ?? [], $role, $actor);
        $email = mb_strtolower(trim((string) $data['email']));

        $execute = function () use ($employeeId, $data, $role, $extraRoles, $email, $actor): array {
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');
            abort_if($employee->status === 'resigned' || $employee->resigned_at !== null, 422, 'Nhân viên đã nghỉ việc, không thể tạo tài khoản đăng nhập.');
            abort_if($employee->user_id !== null, 422, 'Nhân viên này đã được cấp tài khoản đăng nhập.');

            if ($employee->branch_id !== null) {
                RbacService::requireBranchAccess((int) $employee->branch_id);
            }

            $this->assertRolesExistAndActive(array_merge([$role], $extraRoles));
            abort_if(DB::table('users')->where('email', $email)->exists(), 422, 'Email đã được sử dụng cho tài khoản khác.');

            $branchId = $employee->branch_id !== null
                ? (int) $employee->branch_id
                : RbacService::defaultBranchId();

            $user = new User();
            $user->name = $employee->full_name;
            $user->email = $email;
            $user->password = (string) $data['password'];
            $user->role = $role;
            $user->branch_id = $branchId;
            $user->phone = $employee->phone;
            $user->avatar_path = $employee->avatar_path;
            $user->active = true;
            $user->save();

            $allRoles = array_values(array_unique(array_merge([$role], $extraRoles)));
            $this->syncUserRoles((int) $user->id, $allRoles, $branchId, (int) $actor->id);

            $employeeUpdate = [
                'user_id' => $user->id,
                'updated_at' => now(),
            ];
            if (empty($employee->email)) {
                $employeeUpdate['email'] = $email;
            }
            if ($employee->branch_id === null) {
                $employeeUpdate['branch_id'] = $branchId;
            }
            DB::table('employees')->where('id', $employeeId)->update($employeeUpdate);

            AuditService::record(
                'd05.account_created',
                'user',
                (int) $user->id,
                [
                    'employee_id' => $employeeId,
                    'employee_code' => $employee->code,
                    'email' => $email,
                    'roles' => $allRoles,
                ],
                null,
                [
                    'user_id' => $user->id,
                    'role' => $role,
                    'roles' => $allRoles,
                    'branch_id' => $branchId,
                    'active' => true,
                ],
                null,
                $branchId,
                (int) $actor->id
            );

            return [
                'resource_type' => 'user',
                'resource_id' => (int) $user->id,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd05.account.create',
                $idempotencyKey,
                [
                    'employee_id' => $employeeId,
                    'email' => $email,
                    'role' => $role,
                    'extra_roles' => $extraRoles,
                ],
                $execute,
                (int) $actor->id
            );

            return (int) $result['resource_id'];
        }

        $result = DB::transaction($execute, 3);

        return (int) $result['resource_id'];
    }

    /**
     * Assign primary and optional additional roles to an employee's account (D05.12).
     *
     * @param  list<string>  $extraRoles
     */
    public function assignRoles(int $employeeId, string $primaryRole, array $extraRoles, ?string $reason, object $actor): void
    {
        $this->guardRoleAssignmentPermission($primaryRole, $actor);
        $cleanExtras = $this->normalizeExtraRoles($extraRoles, $primaryRole, $actor);
        $allRoles = array_values(array_unique(array_merge([$primaryRole], $cleanExtras)));

        DB::transaction(function () use ($employeeId, $primaryRole, $allRoles, $reason, $actor): void {
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');
            abort_if($employee->user_id === null, 422, 'Nhân viên chưa có tài khoản đăng nhập để gán vai trò.');

            $user = DB::table('users')->where('id', $employee->user_id)->lockForUpdate()->first();
            abort_unless($user !== null, 404, 'Không tìm thấy tài khoản liên kết.');

            $this->guardManageableTargetUser($user, $actor);
            if (RbacService::hasAnyRole(['owner'], $user) && ! in_array('owner', $allRoles, true)) {
                $this->assertNotLastActiveOwner((int) $user->id);
            }

            $this->assertRolesExistAndActive($allRoles);

            $branchId = $employee->branch_id !== null
                ? (int) $employee->branch_id
                : ($user->branch_id !== null ? (int) $user->branch_id : RbacService::defaultBranchId());

            if ($employee->branch_id !== null) {
                RbacService::requireBranchAccess((int) $employee->branch_id);
            }

            $oldRoles = DB::table('user_roles')->where('user_id', $user->id)->pluck('role_code')->all();

            DB::table('users')->where('id', $user->id)->update([
                'role' => $primaryRole,
                'branch_id' => $branchId,
                'updated_at' => now(),
            ]);

            $this->syncUserRoles((int) $user->id, $allRoles, $branchId, (int) $actor->id);

            AuditService::record(
                'd05.roles_assigned',
                'user',
                (int) $user->id,
                ['employee_id' => $employeeId],
                ['role' => $user->role, 'roles' => $oldRoles],
                ['role' => $primaryRole, 'roles' => $allRoles],
                $reason ? trim($reason) : null,
                $branchId,
                (int) $actor->id
            );
        }, 3);
    }

    /**
     * Lock employee account and immediately revoke all active sessions (D05.14).
     */
    public function lockAccount(int $employeeId, ?string $reason, object $actor): void
    {
        DB::transaction(function () use ($employeeId, $reason, $actor): void {
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');
            abort_if($employee->user_id === null, 422, 'Nhân viên chưa có tài khoản đăng nhập để khóa.');

            $user = DB::table('users')->where('id', $employee->user_id)->lockForUpdate()->first();
            abort_unless($user !== null, 404, 'Không tìm thấy tài khoản liên kết.');

            abort_if((int) $user->id === (int) $actor->id, 422, 'Không thể tự khóa tài khoản đang đăng nhập.');
            $this->guardManageableTargetUser($user, $actor);
            if (RbacService::hasAnyRole(['owner'], $user)) {
                $this->assertNotLastActiveOwner((int) $user->id);
            }
            if ($employee->branch_id !== null) {
                RbacService::requireBranchAccess((int) $employee->branch_id);
            }

            DB::table('users')->where('id', $user->id)->update([
                'active' => false,
                'remember_token' => null,
                'updated_at' => now(),
            ]);

            $revokedSessions = $this->revokeUserSessions((int) $user->id);

            $oldStatus = $employee->status;
            if ($employee->status !== 'resigned') {
                DB::table('employees')->where('id', $employeeId)->update([
                    'status' => 'suspended',
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd05.account_locked',
                'user',
                (int) $user->id,
                ['employee_id' => $employeeId, 'revoked_sessions' => $revokedSessions],
                ['active' => (bool) $user->active, 'employee_status' => $oldStatus],
                ['active' => false, 'employee_status' => $employee->status === 'resigned' ? 'resigned' : 'suspended'],
                $reason ? trim($reason) : 'Khóa tài khoản nhân viên',
                $employee->branch_id ? (int) $employee->branch_id : null,
                (int) $actor->id
            );
        }, 3);
    }

    /**
     * Unlock account after verification and strip out-of-scope or inactive roles (D05.15).
     */
    public function unlockAccount(int $employeeId, ?string $reason, object $actor): void
    {
        DB::transaction(function () use ($employeeId, $reason, $actor): void {
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');
            abort_if($employee->user_id === null, 422, 'Nhân viên chưa có tài khoản đăng nhập.');
            abort_if($employee->status === 'resigned' || $employee->resigned_at !== null, 422, 'Nhân viên đã nghỉ việc, không thể khôi phục tài khoản trực tiếp.');

            $user = DB::table('users')->where('id', $employee->user_id)->lockForUpdate()->first();
            abort_unless($user !== null, 404, 'Không tìm thấy tài khoản liên kết.');

            $this->guardManageableTargetUser($user, $actor);
            if ($employee->branch_id !== null) {
                RbacService::requireBranchAccess((int) $employee->branch_id);
            }

            $branchId = $employee->branch_id !== null
                ? (int) $employee->branch_id
                : ($user->branch_id !== null ? (int) $user->branch_id : RbacService::defaultBranchId());

            $activeRoleCodes = DB::table('roles')->where('active', true)->pluck('code')->all();
            $currentPrimary = in_array($user->role, $activeRoleCodes, true) ? (string) $user->role : 'waiter';
            if ($currentPrimary === 'owner' && ! RbacService::hasAnyRole(['owner'], $actor)) {
                $currentPrimary = 'waiter';
            }

            // Strip any stale out-of-scope user_roles (wrong branch, inactive role, or unauthorized owner escalation).
            $existingUserRoles = DB::table('user_roles')->where('user_id', $user->id)->get();
            $removedRoles = [];
            $keptRoles = [$currentPrimary];

            foreach ($existingUserRoles as $ur) {
                $roleOk = in_array($ur->role_code, $activeRoleCodes, true);
                $branchOk = $ur->branch_id === null || (int) $ur->branch_id === $branchId;
                $ownerOk = $ur->role_code !== 'owner' || $currentPrimary === 'owner';

                if ($roleOk && $branchOk && $ownerOk) {
                    $keptRoles[] = (string) $ur->role_code;
                } else {
                    $removedRoles[] = [
                        'role_code' => $ur->role_code,
                        'branch_id' => $ur->branch_id,
                    ];
                }
            }

            $keptRoles = array_values(array_unique($keptRoles));
            $this->syncUserRoles((int) $user->id, $keptRoles, $branchId, (int) $actor->id);

            DB::table('users')->where('id', $user->id)->update([
                'active' => true,
                'role' => $currentPrimary,
                'branch_id' => $branchId,
                'failed_login_count' => 0,
                'locked_until' => null,
                'updated_at' => now(),
            ]);

            DB::table('employees')->where('id', $employeeId)->update([
                'status' => 'active',
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd05.account_unlocked',
                'user',
                (int) $user->id,
                [
                    'employee_id' => $employeeId,
                    'kept_roles' => $keptRoles,
                    'stripped_out_of_scope_roles' => $removedRoles,
                ],
                ['active' => (bool) $user->active, 'employee_status' => $employee->status],
                ['active' => true, 'employee_status' => 'active', 'branch_id' => $branchId],
                $reason ? trim($reason) : 'Kiểm tra và khôi phục tài khoản',
                $branchId,
                (int) $actor->id
            );
        }, 3);
    }

    /**
     * Record employee resignation, deactivate login account and revoke sessions while preserving history (D05.16).
     */
    public function resignEmployee(int $employeeId, string $resignedAt, ?string $handoverNote, ?string $reason, object $actor): void
    {
        DB::transaction(function () use ($employeeId, $resignedAt, $handoverNote, $reason, $actor): void {
            $employee = DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');
            abort_if($employee->status === 'resigned', 422, 'Nhân viên đã được ghi nhận nghỉ việc trước đó.');

            if ($employee->branch_id !== null) {
                RbacService::requireBranchAccess((int) $employee->branch_id);
            }

            $revokedSessions = 0;
            $userId = $employee->user_id ? (int) $employee->user_id : null;

            if ($userId !== null) {
                $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
                if ($user) {
                    abort_if((int) $user->id === (int) $actor->id, 422, 'Không thể tự ghi nhận nghỉ việc cho tài khoản đang đăng nhập.');
                    $this->guardManageableTargetUser($user, $actor);
                    if (RbacService::hasAnyRole(['owner'], $user)) {
                        $this->assertNotLastActiveOwner((int) $user->id);
                    }

                    DB::table('users')->where('id', $userId)->update([
                        'active' => false,
                        'remember_token' => null,
                        'updated_at' => now(),
                    ]);

                    $revokedSessions = $this->revokeUserSessions($userId);
                }
            }

            $cleanHandover = $handoverNote !== null && trim($handoverNote) !== '' ? trim($handoverNote) : null;
            $newContractNote = $employee->contract_note;
            if ($cleanHandover !== null) {
                $prefix = $newContractNote ? $newContractNote."\n" : '';
                $newContractNote = $prefix.'[Bàn giao nghỉ việc '.$resignedAt.'] '.$cleanHandover;
            }

            DB::table('employees')->where('id', $employeeId)->update([
                'status' => 'resigned',
                'resigned_at' => $resignedAt,
                'contract_note' => $newContractNote,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd05.employee_resigned',
                'employee',
                $employeeId,
                [
                    'user_id' => $userId,
                    'resigned_at' => $resignedAt,
                    'handover_note' => $cleanHandover,
                    'revoked_sessions' => $revokedSessions,
                    'history_preserved' => true,
                ],
                ['status' => $employee->status, 'resigned_at' => $employee->resigned_at],
                ['status' => 'resigned', 'resigned_at' => $resignedAt, 'account_active' => false],
                $reason ? trim($reason) : 'Ghi nhận nhân viên nghỉ việc',
                $employee->branch_id ? (int) $employee->branch_id : null,
                (int) $actor->id
            );
        }, 3);
    }

    public function revokeUserSessions(int $userId): int
    {
        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->delete();
    }

    private function guardRoleAssignmentPermission(string $role, object $actor): void
    {
        if ($role === 'owner' && ! RbacService::hasAnyRole(['owner'], $actor)) {
            abort(403, 'Chỉ chủ quán mới được phép cấp vai trò chủ quán.');
        }
    }

    private function guardManageableTargetUser(object $targetUser, object $actor): void
    {
        if (RbacService::hasAnyRole(['owner'], $targetUser) && ! RbacService::hasAnyRole(['owner'], $actor)) {
            abort(403, 'Không có quyền thay đổi tài khoản chủ quán.');
        }
    }

    private function assertNotLastActiveOwner(int $userId): void
    {
        $otherActiveOwners = DB::table('users as u')
            ->where('u.active', true)
            ->where('u.id', '!=', $userId)
            ->where(function ($sub): void {
                $sub->where('u.role', 'owner')
                    ->orWhereExists(function ($ur): void {
                        $ur->selectRaw('1')
                            ->from('user_roles as ur')
                            ->whereColumn('ur.user_id', 'u.id')
                            ->where('ur.role_code', 'owner');
                    });
            })
            ->count();

        abort_if($otherActiveOwners === 0, 422, 'Không thể khóa hoặc hạ quyền tài khoản chủ quán duy nhất đang hoạt động.');
    }

    /**
     * @param  mixed  $rawExtras
     * @return list<string>
     */
    private function normalizeExtraRoles(mixed $rawExtras, string $primaryRole, object $actor): array
    {
        if (! is_array($rawExtras)) {
            return [];
        }

        $cleaned = [];
        foreach ($rawExtras as $code) {
            $code = trim((string) $code);
            if ($code === '' || $code === $primaryRole) {
                continue;
            }
            $this->guardRoleAssignmentPermission($code, $actor);
            $cleaned[] = $code;
        }

        return array_values(array_unique($cleaned));
    }

    /**
     * @param  list<string>  $roleCodes
     */
    private function assertRolesExistAndActive(array $roleCodes): void
    {
        $activeRoles = DB::table('roles')->where('active', true)->pluck('code')->all();
        foreach ($roleCodes as $code) {
            abort_unless(in_array($code, $activeRoles, true), 422, 'Vai trò không hợp lệ hoặc đã ngừng kích hoạt: '.$code);
        }
    }

    /**
     * @param  list<string>  $roleCodes
     */
    private function syncUserRoles(int $userId, array $roleCodes, int $branchId, int $assignedBy): void
    {
        DB::table('user_roles')->where('user_id', $userId)->delete();

        foreach (array_values(array_unique($roleCodes)) as $code) {
            DB::table('user_roles')->insert([
                'user_id' => $userId,
                'role_code' => $code,
                'branch_id' => $branchId,
                'assigned_by' => $assignedBy,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
