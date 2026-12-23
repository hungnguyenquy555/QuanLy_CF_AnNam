<?php

namespace App\Domains\System\Services\F01_Auth;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Handles profile updates, login history queries, and administrative account locking/unlocking (F01.09, F01.10, F01.11).
 */
class AccountSecurityService
{
    public const LOGIN_HISTORY_ACTIONS = [
        'auth.login',
        'auth.login_failed',
        'auth.login_blocked',
        'auth.login_unverified_email',
        'auth.logout',
        'auth.two_factor_failed',
        'auth.recovery_code_used',
        'auth.account_temp_locked',
        'f01.account_locked',
        'f01.account_unlocked',
        'f01.session_revoked',
        'f01.other_sessions_revoked',
        'f01.all_sessions_revoked',
        'user.password_changed',
        'user.two_factor_enabled',
        'user.two_factor_disabled',
        'f01.password_reset_requested',
        'f01.password_reset_completed',
        'f01.profile_updated',
    ];

    public const ACTION_LABELS = [
        'auth.login' => 'Đăng nhập thành công',
        'auth.login_failed' => 'Đăng nhập thất bại',
        'auth.login_blocked' => 'Đăng nhập bị chặn (tài khoản khóa)',
        'auth.login_unverified_email' => 'Đăng nhập bị chặn (email chưa xác thực)',
        'auth.logout' => 'Đăng xuất',
        'auth.two_factor_failed' => 'Xác thực 2 lớp thất bại',
        'auth.recovery_code_used' => 'Dùng mã khôi phục 2FA',
        'auth.account_temp_locked' => 'Khóa tạm thời do sai nhiều lần',
        'f01.account_locked' => 'Quản trị viên khóa tài khoản',
        'f01.account_unlocked' => 'Quản trị viên mở khóa tài khoản',
        'f01.session_revoked' => 'Thu hồi phiên từ xa',
        'f01.other_sessions_revoked' => 'Đăng xuất các thiết bị khác',
        'f01.all_sessions_revoked' => 'Thu hồi toàn bộ phiên',
        'user.password_changed' => 'Đổi mật khẩu',
        'user.two_factor_enabled' => 'Bật xác thực hai lớp',
        'user.two_factor_disabled' => 'Tắt xác thực hai lớp',
        'f01.password_reset_requested' => 'Yêu cầu khôi phục mật khẩu',
        'f01.password_reset_completed' => 'Khôi phục mật khẩu thành công',
        'f01.profile_updated' => 'Cập nhật hồ sơ tài khoản',
    ];

    public function __construct(
        private readonly SessionAndDeviceService $sessions,
    ) {}

    /**
     * Update user profile (name, phone, email, avatar) with re-authentication when sensitive fields change (F01.11).
     * A new email counts as unverified: the old address proved nothing about it.
     *
     * @param  array{name: string, email: string, phone?: string|null}  $data
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function updateProfile(
        User $user,
        array $data,
        ?UploadedFile $avatar = null,
        ?string $currentPassword = null
    ): array {
        $newName = trim((string) $data['name']);
        $newEmail = mb_strtolower(trim((string) $data['email']));
        $newPhone = isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null;

        $sensitiveChanged = $newEmail !== mb_strtolower((string) $user->email)
            || $newPhone !== ($user->phone !== null ? (string) $user->phone : null);

        if ($sensitiveChanged) {
            if ($currentPassword === null || $currentPassword === '' || ! Hash::check($currentPassword, (string) $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'Cần nhập đúng mật khẩu hiện tại khi thay đổi email hoặc số điện thoại.',
                ]);
            }
        }

        $oldAvatarPath = $user->avatar_path;
        $newAvatarPath = $oldAvatarPath;
        if ($avatar !== null) {
            $newAvatarPath = Storage::disk('local')->putFile('f01/avatars', $avatar);
        }

        $before = [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_path' => $user->avatar_path,
        ];

        $after = [
            'name' => $newName,
            'email' => $newEmail,
            'phone' => $newPhone,
            'avatar_path' => $newAvatarPath,
        ];

        $diff = AuditService::diff($before, $after);

        $verification = isset($diff['email']) ? ['email_verified_at' => null, 'remember_token' => null] : [];
        DB::transaction(function () use ($user, $after, $diff, $verification): void {
            DB::table('users')->where('id', $user->id)->update([
                'name' => $after['name'],
                'email' => $after['email'],
                'phone' => $after['phone'],
                'avatar_path' => $after['avatar_path'],
                'updated_at' => now(),
            ] + $verification);

            $employee = DB::table('employees')->where('user_id', $user->id)->first();
            if ($employee) {
                DB::table('employees')->where('id', $employee->id)->update([
                    'full_name' => $after['name'],
                    'phone' => $after['phone'],
                    'avatar_path' => $after['avatar_path'],
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'f01.profile_updated',
                'user',
                (int) $user->id,
                ['changed_fields' => array_keys($diff)],
                $before = [
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'has_avatar' => ! empty($user->avatar_path),
                ],
                [
                    'name' => $after['name'],
                    'email' => $after['email'],
                    'phone' => $after['phone'],
                    'has_avatar' => ! empty($after['avatar_path']),
                ],
                branchId: $user->branch_id ? (int) $user->branch_id : null,
                actorId: (int) $user->id
            );
        }, 3);

        if ($avatar !== null && $oldAvatarPath && $oldAvatarPath !== $newAvatarPath && str_starts_with((string) $oldAvatarPath, 'f01/avatars/')) {
            Storage::disk('local')->delete((string) $oldAvatarPath);
        }

        $user->refresh();

        return $diff;
    }

    /**
     * Query login & security history from audit_logs, strictly scoped to self unless actor has elevated permissions (F01.10).
     *
     * @param  array{user_id?: mixed, action?: mixed, ip?: mixed, from?: mixed, to?: mixed}  $filters
     */
    public function getLoginHistory(User $actor, array $filters, bool $canViewAll): LengthAwarePaginator
    {
        $requestedUserId = ! empty($filters['user_id']) ? (int) $filters['user_id'] : null;

        if (! $canViewAll && $requestedUserId !== null && $requestedUserId !== (int) $actor->id) {
            abort(403, 'Tài khoản không có quyền xem lịch sử đăng nhập của nhân viên khác.');
        }

        $query = DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.subject_id')
            ->whereIn('al.action', self::LOGIN_HISTORY_ACTIONS)
            ->where('al.subject_type', 'user');

        if (! $canViewAll) {
            $query->where('al.subject_id', (int) $actor->id);
        } else {
            if (! RbacService::hasAnyRole(['owner'], $actor)) {
                $accessibleBranchIds = $this->accessibleBranchIdsFor($actor);
                $query->where(function ($q) use ($accessibleBranchIds, $actor): void {
                    $q->whereIn('u.branch_id', $accessibleBranchIds)
                        ->orWhereNull('u.branch_id')
                        ->orWhere('al.subject_id', (int) $actor->id);
                });
            }

            if ($requestedUserId !== null) {
                $query->where('al.subject_id', $requestedUserId);
            }
        }

        if (! empty($filters['action']) && in_array((string) $filters['action'], self::LOGIN_HISTORY_ACTIONS, true)) {
            $query->where('al.action', (string) $filters['action']);
        }

        if (! empty($filters['ip'])) {
            $ip = '%'.trim((string) $filters['ip']).'%';
            $query->where(fn ($q) => $q->where('al.ip_address', 'like', $ip)->orWhere('al.details->ip', 'like', $ip));
        }

        if (! empty($filters['from'])) {
            $query->whereDate('al.created_at', '>=', (string) $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->whereDate('al.created_at', '<=', (string) $filters['to']);
        }

        $paginator = $query
            ->orderByDesc('al.id')
            ->select([
                'al.id',
                'al.user_id',
                'al.subject_id',
                'al.action',
                'al.ip_address',
                'al.reason',
                'al.details',
                'al.created_at',
                'u.name as subject_name',
                'u.email as subject_email',
                'u.role as subject_role',
            ])
            ->paginate(20)
            ->withQueryString();

        $paginator->getCollection()->transform(function (object $row): object {
            $details = json_decode((string) ($row->details ?? '{}'), true);
            $details = is_array($details) ? $details : [];
            $row->details_array = $details;
            $row->ip_address ??= $details['ip'] ?? null;
            $row->action_label = self::ACTION_LABELS[$row->action] ?? $row->action;
            $row->device_label = $details['device'] ?? 'Không rõ thiết bị';

            return $row;
        });

        return $paginator;
    }

    /**
     * List staff accounts for security administration (F01.09).
     *
     * @param  array{q?: mixed, state?: mixed}  $filters
     * @return Collection<int, object>
     */
    public function listManagedUsers(User $actor, array $filters): Collection
    {
        $sessionCounts = DB::table('sessions')
            ->whereNotNull('user_id')
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime', 120))->timestamp)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as session_count')
            ->pluck('session_count', 'user_id');

        $query = DB::table('users as u')
            ->leftJoin('branches as b', 'b.id', '=', 'u.branch_id')
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'u.role',
                'u.branch_id',
                'u.active',
                'u.failed_login_count',
                'u.locked_until',
                'u.last_login_at',
                'u.two_factor_confirmed_at',
                'b.name as branch_name',
            ])
            ->whereNull('u.deleted_at')
            ->orderBy('u.id');

        if (! RbacService::hasAnyRole(['owner'], $actor)) {
            $branchIds = $this->accessibleBranchIdsFor($actor);
            $query->where(function ($q) use ($branchIds): void {
                $q->whereIn('u.branch_id', $branchIds)->orWhereNull('u.branch_id');
            });
        }

        if (! empty($filters['q'])) {
            $kw = '%'.mb_strtolower(trim((string) $filters['q'])).'%';
            $query->where(function ($q) use ($kw): void {
                $q->whereRaw('LOWER(u.name) like ?', [$kw])
                    ->orWhereRaw('LOWER(u.email) like ?', [$kw]);
            });
        }

        $state = (string) ($filters['state'] ?? '');
        if ($state === 'locked') {
            $query->where(function ($q): void {
                $q->where('u.active', false)
                    ->orWhere('u.locked_until', '>', now());
            });
        } elseif ($state === 'active') {
            $query->where('u.active', true)
                ->where(function ($q): void {
                    $q->whereNull('u.locked_until')->orWhere('u.locked_until', '<=', now());
                });
        }

        return $query->get()->map(function (object $user) use ($sessionCounts): object {
            $user->active_sessions = (int) ($sessionCounts[$user->id] ?? 0);
            $user->is_temp_locked = $user->locked_until !== null && now()->lt($user->locked_until);

            return $user;
        });
    }

    /**
     * Administratively lock an account and revoke all active sessions immediately (F01.09).
     */
    public function lockUserAccount(int $targetUserId, string $reason, User $actor): int
    {
        return DB::transaction(function () use ($targetUserId, $reason, $actor): int {
            $target = DB::table('users')->where('id', $targetUserId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($target !== null, 404, 'Không tìm thấy tài khoản.');
            abort_if((int) $target->id === (int) $actor->id, 422, 'Không thể tự khóa tài khoản đang đăng nhập.');

            $this->guardManageableTarget($target, $actor);

            if ($target->role === 'owner') {
                $otherOwners = DB::table('users')
                    ->where('role', 'owner')
                    ->where('active', true)
                    ->where('id', '!=', $target->id)
                    ->count();
                abort_if($otherOwners === 0, 422, 'Không thể khóa tài khoản Chủ quán hoạt động cuối cùng.');
            }

            if ($target->branch_id !== null) {
                RbacService::requireBranchAccess((int) $target->branch_id);
            }

            DB::table('users')->where('id', $targetUserId)->update([
                'active' => false,
                'remember_token' => null,
                'updated_at' => now(),
            ]);

            $revoked = DB::table('sessions')->where('user_id', $targetUserId)->delete();

            AuditService::record(
                'f01.account_locked',
                'user',
                $targetUserId,
                ['revoked_sessions' => $revoked],
                ['active' => (bool) $target->active],
                ['active' => false],
                trim($reason),
                $target->branch_id ? (int) $target->branch_id : null,
                (int) $actor->id
            );

            return $revoked;
        }, 3);
    }

    /**
     * Unlock a permanently or temporarily locked account and reset failed login counters (F01.09).
     */
    public function unlockUserAccount(int $targetUserId, string $reason, User $actor): void
    {
        DB::transaction(function () use ($targetUserId, $reason, $actor): void {
            $target = DB::table('users')->where('id', $targetUserId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($target !== null, 404, 'Không tìm thấy tài khoản.');

            $this->guardManageableTarget($target, $actor);

            if ($target->branch_id !== null) {
                RbacService::requireBranchAccess((int) $target->branch_id);
            }

            DB::table('users')->where('id', $targetUserId)->update([
                'active' => true,
                'failed_login_count' => 0,
                'locked_until' => null,
                'updated_at' => now(),
            ]);

            AuditService::record(
                'f01.account_unlocked',
                'user',
                $targetUserId,
                [],
                [
                    'active' => (bool) $target->active,
                    'failed_login_count' => (int) ($target->failed_login_count ?? 0),
                    'locked_until' => $target->locked_until,
                ],
                [
                    'active' => true,
                    'failed_login_count' => 0,
                    'locked_until' => null,
                ],
                trim($reason),
                $target->branch_id ? (int) $target->branch_id : null,
                (int) $actor->id
            );
        }, 3);
    }

    public function guardManageableTarget(object $target, User $actor): void
    {
        if (RbacService::hasAnyRole(['owner'], $actor)) {
            return;
        }

        $targetRoles = DB::table('user_roles')->where('user_id', $target->id)->pluck('role_code')->all();
        $targetRoles[] = (string) $target->role;

        abort_if(
            in_array('owner', $targetRoles, true) || in_array('manager', $targetRoles, true),
            403,
            'Chỉ Chủ quán mới có quyền thao tác bảo mật trên tài khoản Chủ quán hoặc Quản lý.'
        );
    }

    /**
     * @return list<int>
     */
    private function accessibleBranchIdsFor(User $actor): array
    {
        $ids = [];
        if (! empty($actor->branch_id)) {
            $ids[] = (int) $actor->branch_id;
        }
        $extra = DB::table('user_roles')
            ->where('user_id', $actor->id)
            ->whereNotNull('branch_id')
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $merged = array_values(array_unique(array_merge($ids, $extra)));

        return $merged !== [] ? $merged : [RbacService::defaultBranchId()];
    }
}
