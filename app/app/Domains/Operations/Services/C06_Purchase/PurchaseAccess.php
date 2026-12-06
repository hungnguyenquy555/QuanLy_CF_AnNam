<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\RbacService;

/**
 * Server-side RBAC matrix for module C06 (Quản lý mua hàng và nhập hàng).
 *
 * - Tạo yêu cầu mua, tạo PO nháp, lập & kiểm nhận hàng kho, trả hàng NCC: owner, manager, warehouse.
 * - Phê duyệt PR/PO: owner, manager.
 * - Xem giá nhập / giá vốn / công nợ & thực hiện thanh toán / nhận hoàn tiền NCC: chỉ owner và accountant.
 * - barista, waiter, cashier, marketing: 403 toàn bộ module C06.
 */
final class PurchaseAccess
{
    public static function canView(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'manager', 'warehouse', 'accountant'], $user)) {
            return false;
        }

        return RbacService::allowed('purchasing.manage', $user)
            || RbacService::allowed('inventory.manage', $user)
            || RbacService::allowed('inventory.view', $user)
            || RbacService::allowed('inventory.cost_view', $user)
            || RbacService::allowed('debts.manage', $user);
    }

    public static function canManage(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'manager', 'warehouse'], $user)) {
            return false;
        }

        return RbacService::allowed('purchasing.manage', $user)
            || RbacService::allowed('inventory.manage', $user);
    }

    public static function canApprove(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'manager'], $user)) {
            return false;
        }

        return RbacService::allowed('purchasing.manage', $user)
            || RbacService::allowed('inventory.manage', $user);
    }

    public static function canViewFinance(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'accountant'], $user)) {
            return false;
        }

        return RbacService::allowed('inventory.cost_view', $user)
            || RbacService::allowed('debts.manage', $user);
    }

    public static function canManagePayments(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'accountant'], $user)) {
            return false;
        }

        return RbacService::allowed('debts.manage', $user);
    }

    public static function isOwner(?object $user = null): bool
    {
        return in_array('owner', RbacService::rolesOf($user), true);
    }

    /**
     * @return array{view: bool, manage: bool, approve: bool, finance: bool, payments: bool, owner: bool}
     */
    public static function matrix(?object $user = null): array
    {
        return [
            'view' => self::canView($user),
            'manage' => self::canManage($user),
            'approve' => self::canApprove($user),
            'finance' => self::canViewFinance($user),
            'payments' => self::canManagePayments($user),
            'owner' => self::isOwner($user),
        ];
    }
}
