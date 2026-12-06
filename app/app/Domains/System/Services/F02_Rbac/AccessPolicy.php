<?php

namespace App\Domains\System\Services\F02_Rbac;

use App\Domains\Shared\RbacService;
use Illuminate\Support\Facades\DB;

/**
 * Bộ kiểm quyền F02: RBAC đa vai trò + phạm vi chi nhánh + vai trò ngừng dùng (F02.05..F02.20).
 * Từng vai trò được đánh giá qua RbacService::allowed (đọc ma trận role_permissions đã lưu rồi mới tới mặc định),
 * nên ma trận lưu ở F02 là nguồn sự thật duy nhất. Lớp này bổ sung hai điều RbacService chưa xét
 * (xem docs/contract-requests/F02.md): vai trò đã ngừng (roles.active = false) và vai trò gán theo chi nhánh.
 */
final class AccessPolicy
{
    public const DECISION_ALLOWED = 'allowed';

    public const DECISION_DENIED = 'denied';

    public const DECISION_NEEDS_APPROVAL = 'needs_approval';

    /**
     * Trạng thái món đã bắt đầu pha trở đi (hủy phải ghi hao hụt, BR-03).
     */
    private const AFTER_PREP_STATUSES = ['preparing', 'ready', 'served', 'done'];

    /**
     * Trường dữ liệu chỉ người có quyền lợi nhuận/giá vốn được xuất (F02.11, F02.14).
     */
    private const COST_FIELDS = ['cost', 'cogs', 'unit_cost', 'cost_amount', 'gross_profit', 'profit', 'margin', 'expense', 'expenses'];

    /**
     * Vai trò đang có hiệu lực của tài khoản trong một chi nhánh (null = không lọc chi nhánh).
     *
     * @return list<string>
     */
    public function scopedRoles(object $user, ?int $branchId = null): array
    {
        if (isset($user->active) && ! $user->active) {
            return [];
        }

        $roles = [];
        if (! empty($user->role) && ($branchId === null || empty($user->branch_id) || (int) $user->branch_id === $branchId || $user->role === 'owner')) {
            $roles[] = (string) $user->role;
        }

        $assigned = DB::table('user_roles')->where('user_id', $user->id)->get(['role_code', 'branch_id']);
        foreach ($assigned as $row) {
            if ($branchId === null || $row->branch_id === null || (int) $row->branch_id === $branchId) {
                $roles[] = (string) $row->role_code;
            }
        }

        $roles = array_values(array_unique($roles));
        $inactive = DB::table('roles')->whereIn('code', $roles)->where('active', false)->pluck('code')->all();

        return array_values(array_diff($roles, $inactive));
    }

    public function isOwner(object $user, ?int $branchId = null): bool
    {
        return in_array('owner', $this->scopedRoles($user, $branchId), true);
    }

    /**
     * Quyền của riêng một vai trò theo ma trận đã lưu (rồi tới mặc định SRS mục 2).
     */
    public function roleAllows(string $role, string $permission): bool
    {
        if ($role === 'owner') {
            return true;
        }

        return RbacService::allowed($permission, (object) ['id' => 0, 'role' => $role, 'active' => true]);
    }

    /**
     * F02.05/F02.06/F02.07/F02.08/F02.12: hợp nhất quyền các vai trò trong phạm vi; deny mặc định.
     */
    public function allows(object $user, string $permission, ?int $branchId = null): bool
    {
        foreach ($this->scopedRoles($user, $branchId) as $role) {
            if ($this->roleAllows($role, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function rolePermissions(string $role): array
    {
        return array_values(array_filter(PermissionCatalog::codes(), fn (string $code): bool => $this->roleAllows($role, $code)));
    }

    /**
     * @return list<string>
     */
    public function effectivePermissions(object $user, ?int $branchId = null): array
    {
        return array_values(array_filter(PermissionCatalog::codes(), fn (string $code): bool => $this->allows($user, $code, $branchId)));
    }

    /**
     * F02.13: phạm vi doanh thu được xem.
     *
     * @return 'all'|'own_shift'|'none'
     */
    public function revenueScope(object $user, ?int $branchId = null): string
    {
        if ($this->allows($user, 'reports.view', $branchId)) {
            return 'all';
        }

        return $this->allows($user, 'reports.own_shift', $branchId) ? 'own_shift' : 'none';
    }

    /**
     * F02.14: được xem lợi nhuận/chi phí và giá vốn hay không.
     *
     * @return array{profit: bool, cost: bool}
     */
    public function profitVisibility(object $user, ?int $branchId = null): array
    {
        return [
            'profit' => $this->allows($user, 'reports.profit', $branchId),
            'cost' => $this->allows($user, 'inventory.cost_view', $branchId),
        ];
    }

    /**
     * F02.11: được xuất không và chỉ những trường được phép xem.
     *
     * @param  list<string>  $fields
     * @return list<string>|null null khi không có quyền xuất
     */
    public function exportableFields(object $user, array $fields, ?int $branchId = null): ?array
    {
        if (! $this->allows($user, 'reports.export', $branchId)) {
            return null;
        }
        $visibility = $this->profitVisibility($user, $branchId);
        $canSeeCost = $visibility['profit'] && $visibility['cost'];

        return array_values(array_filter($fields, fn (string $field): bool => $canSeeCost || ! in_array($field, self::COST_FIELDS, true)));
    }

    /**
     * F02.15: giảm giá theo ngưỡng % của vai trò; vượt ngưỡng cần người khác duyệt.
     */
    public function discountDecision(object $user, int $percent, ?int $branchId = null): string
    {
        if ($this->isOwner($user, $branchId)) {
            return self::DECISION_ALLOWED;
        }
        if (! $this->allows($user, 'orders.discount', $branchId)) {
            return self::DECISION_DENIED;
        }
        $limit = $this->bestLimit($user, 'discount_max_percent', $branchId, 'orders.discount');

        return $limit !== null && $percent <= $limit ? self::DECISION_ALLOWED : self::DECISION_NEEDS_APPROVAL;
    }

    /**
     * F02.17: hoàn tiền theo hạn mức VND (số nguyên) của vai trò; vượt hạn mức cần duyệt.
     */
    public function refundDecision(object $user, int $amount, ?int $branchId = null): string
    {
        if ($this->isOwner($user, $branchId)) {
            return self::DECISION_ALLOWED;
        }
        if (! $this->allows($user, 'orders.refund', $branchId)) {
            return self::DECISION_DENIED;
        }
        $limit = $this->bestLimit($user, 'refund_max_amount', $branchId, 'orders.refund');

        return $limit !== null && $amount <= $limit ? self::DECISION_ALLOWED : self::DECISION_NEEDS_APPROVAL;
    }

    /**
     * F02.16: hủy món/đơn — bắt buộc lý do, món đã pha cần quyền riêng.
     */
    public function cancelDecision(object $user, string $itemStatus, ?string $reason, ?int $branchId = null): string
    {
        if (trim((string) $reason) === '') {
            return 'reason_required';
        }
        if (! $this->allows($user, 'orders.cancel', $branchId)) {
            return self::DECISION_DENIED;
        }
        if (in_array($itemStatus, self::AFTER_PREP_STATUSES, true) && ! $this->allows($user, 'orders.cancel_after_prep', $branchId)) {
            return self::DECISION_NEEDS_APPROVAL;
        }

        return self::DECISION_ALLOWED;
    }

    /**
     * F02.10/F02.18: tách quyền tạo và duyệt — người tạo không tự duyệt chứng từ của mình (trừ chủ quán).
     */
    public function approvalDecision(object $user, string $approvePermission, ?int $creatorId, ?int $branchId = null): string
    {
        if (! $this->allows($user, $approvePermission, $branchId)) {
            return self::DECISION_DENIED;
        }
        if ($creatorId !== null && (int) $user->id === $creatorId && ! $this->isOwner($user, $branchId)) {
            return 'self_approval_forbidden';
        }

        return self::DECISION_ALLOWED;
    }

    /**
     * F02.09: chỉ xóa bản ghi chưa bị tham chiếu.
     */
    public function deleteDecision(object $user, string $deletePermission, bool $referenced, ?int $branchId = null): string
    {
        if (! $this->allows($user, $deletePermission, $branchId)) {
            return self::DECISION_DENIED;
        }

        return $referenced ? 'referenced' : self::DECISION_ALLOWED;
    }

    /**
     * F02.18: giới hạn tạo/duyệt/post phiếu điều chỉnh kho.
     *
     * @return array{create: bool, approve: bool, post: bool}
     */
    public function inventoryAdjustAbilities(object $user, ?int $branchId = null): array
    {
        return [
            'create' => $this->allows($user, 'inventory.adjust_create', $branchId),
            'approve' => $this->allows($user, 'inventory.adjust_approve', $branchId),
            'post' => $this->allows($user, 'inventory.adjust_post', $branchId),
        ];
    }

    /**
     * F02.19: tách hướng dẫn, định lượng và giá vốn của công thức.
     *
     * @return array{instructions: bool, quantities: bool, cost: bool}
     */
    public function recipeVisibility(object $user, ?int $branchId = null): array
    {
        return [
            'instructions' => $this->allows($user, 'recipes.instructions', $branchId),
            'quantities' => $this->allows($user, 'recipes.quantities', $branchId),
            'cost' => $this->allows($user, 'inventory.cost_view', $branchId),
        ];
    }

    /**
     * F02.20: tách xem, sửa, xuất, hợp nhất và xử lý yêu cầu riêng tư.
     *
     * @return array{lookup: bool, view: bool, edit: bool, export: bool, merge: bool, privacy: bool}
     */
    public function customerAbilities(object $user, ?int $branchId = null): array
    {
        $abilities = [];
        foreach (['lookup', 'view', 'edit', 'export', 'merge', 'privacy'] as $ability) {
            $abilities[$ability] = $this->allows($user, 'crm.'.$ability, $branchId);
        }

        return $abilities;
    }

    public static function limitKey(string $kind, string $role): string
    {
        return 'f02.'.$kind.'.'.$role;
    }

    public function roleLimit(string $kind, string $role): ?int
    {
        $value = DB::table('settings')->where('key', self::limitKey($kind, $role))->value('value');

        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Ngưỡng cao nhất trong các vai trò có quyền tương ứng; chưa đặt ngưỡng = cần duyệt (deny mặc định).
     */
    private function bestLimit(object $user, string $kind, ?int $branchId, string $permission): ?int
    {
        $best = null;
        foreach ($this->scopedRoles($user, $branchId) as $role) {
            if (! $this->roleAllows($role, $permission)) {
                continue;
            }
            $limit = $this->roleLimit($kind, $role);
            if ($limit !== null && ($best === null || $limit > $best)) {
                $best = $limit;
            }
        }

        return $best;
    }
}
