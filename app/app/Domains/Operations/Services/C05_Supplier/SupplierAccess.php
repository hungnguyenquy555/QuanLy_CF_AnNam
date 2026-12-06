<?php

namespace App\Domains\Operations\Services\C05_Supplier;

use App\Domains\Shared\RbacService;

/**
 * Server-side RBAC matrix for Module C05 — Quản lý nhà cung cấp (SRS C05.01..C05.13).
 *
 * Strict separation:
 * - Basic supplier profile, catalog linking, quotes, documents, evaluations: owner, manager, warehouse.
 * - Debts, bank/payment details, detailed purchase cost/value, recording payments: ONLY owner & accountant.
 */
final class SupplierAccess
{
    public static function canManageSuppliers(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'manager', 'warehouse'], $user)) {
            return false;
        }

        return RbacService::allowed('suppliers.manage', $user)
            || RbacService::allowed('inventory.manage', $user);
    }

    public static function canViewFinance(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'accountant'], $user)) {
            return false;
        }

        return RbacService::allowed('debts.manage', $user)
            || RbacService::allowed('finance.manage', $user)
            || RbacService::allowed('inventory.cost_view', $user);
    }

    public static function canRecordPayment(?object $user = null): bool
    {
        if (! RbacService::hasAnyRole(['owner', 'accountant'], $user)) {
            return false;
        }

        return RbacService::allowed('debts.manage', $user)
            || RbacService::allowed('finance.manage', $user);
    }

    public static function canViewSuppliers(?object $user = null): bool
    {
        return self::canManageSuppliers($user)
            || self::canViewFinance($user)
            || (RbacService::hasAnyRole(['owner', 'manager', 'warehouse', 'accountant'], $user)
                && RbacService::allowed('suppliers.view', $user));
    }

    public static function requireView(): void
    {
        abort_unless(self::canViewSuppliers(), 403, 'Tài khoản không có quyền xem thông tin nhà cung cấp.');
    }

    public static function requireManage(): void
    {
        abort_unless(self::canManageSuppliers(), 403, 'Tài khoản không có quyền quản lý hồ sơ nhà cung cấp.');
    }

    public static function requireFinanceView(): void
    {
        abort_unless(self::canViewFinance(), 403, 'Chỉ chủ quán hoặc kế toán mới được xem công nợ, giá vốn và thông tin ngân hàng nhà cung cấp.');
    }

    public static function requirePaymentWrite(): void
    {
        abort_unless(self::canRecordPayment(), 403, 'Chỉ chủ quán hoặc kế toán mới được thao tác thanh toán, công nợ và thông tin ngân hàng nhà cung cấp.');
    }

    /**
     * @return array{view: bool, manage: bool, finance: bool, payment: bool}
     */
    public static function matrix(?object $user = null): array
    {
        return [
            'view' => self::canViewSuppliers($user),
            'manage' => self::canManageSuppliers($user),
            'finance' => self::canViewFinance($user),
            'payment' => self::canRecordPayment($user),
        ];
    }
}
