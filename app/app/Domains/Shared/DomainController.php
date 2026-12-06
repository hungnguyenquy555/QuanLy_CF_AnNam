<?php

namespace App\Domains\Shared;

use App\Http\Controllers\Controller;

/**
 * Base Controller for all 54 SRS Domain Controllers (A01..F10).
 * Provides standardized RBAC, branch-scope, idempotency and audit helpers.
 */
abstract class DomainController extends Controller
{
    protected function requireRoles(array $roles): void
    {
        RbacService::requireRoles($roles);
    }

    protected function requirePermission(string $permission): void
    {
        RbacService::requirePermission($permission);
    }

    protected function requireBranch(int $branchId): void
    {
        RbacService::requireBranchAccess($branchId);
    }

    protected function defaultBranchId(): int
    {
        return RbacService::defaultBranchId();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    protected function idempotent(string $scope, string $key, array $payload, callable $callback, string $guard = 'web'): array
    {
        return IdempotencyService::run($scope, $key, $payload, $callback, guard: $guard);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    protected function auditAction(
        string $action,
        string $subjectType,
        int $subjectId,
        array $details = [],
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?int $branchId = null
    ): int {
        return AuditService::record($action, $subjectType, $subjectId, $details, $before, $after, $reason, $branchId);
    }
}
