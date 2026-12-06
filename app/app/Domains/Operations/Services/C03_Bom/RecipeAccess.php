<?php

namespace App\Domains\Operations\Services\C03_Bom;

use App\Domains\Shared\RbacService;

/**
 * C03.18: Separate permissions for viewing preparation instructions, ingredient quantities and costs,
 * and for editing / approving recipes. All checks run on the server.
 */
final class RecipeAccess
{
    public static function canManage(): bool
    {
        if (RbacService::allowed('recipes.manage')) {
            return true;
        }

        return RbacService::hasAnyRole(['owner', 'manager'])
            && (RbacService::allowed('inventory.manage') || RbacService::allowed('catalog.edit'));
    }

    public static function canApprove(): bool
    {
        return RbacService::hasAnyRole(['owner', 'manager']) && self::canManage();
    }

    public static function canViewQuantities(): bool
    {
        return self::canManage()
            || RbacService::allowed('inventory.view')
            || RbacService::allowed('recipes.view');
    }

    public static function canViewCost(): bool
    {
        return RbacService::allowed('inventory.cost_view')
            || RbacService::allowed('reports.profit')
            || RbacService::allowed('recipes.cost_view')
            || RbacService::hasAnyRole(['owner', 'manager']);
    }

    public static function canViewInstructions(): bool
    {
        return RbacService::allowed('recipes.instructions') || self::canViewQuantities();
    }

    public static function canViewAny(): bool
    {
        return self::canViewInstructions() || self::canViewCost();
    }

    /**
     * @return array{manage: bool, approve: bool, quantities: bool, cost: bool, instructions: bool}
     */
    public static function matrix(): array
    {
        return [
            'manage' => self::canManage(),
            'approve' => self::canApprove(),
            'quantities' => self::canViewQuantities(),
            'cost' => self::canViewCost(),
            'instructions' => self::canViewInstructions(),
        ];
    }
}
