<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Domains\Shared\RbacService;
use App\Support\StaffRoles;
use Illuminate\Support\Facades\DB;

/**
 * Someone who can be told something, with what decides which page they can open.
 */
final class NotificationRecipient
{
    /** @var list<string>|null */
    private ?array $permissions = null;

    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public readonly int $id,
        public readonly string $role,
        public readonly array $roles,
        public readonly ?int $branchId,
    ) {}

    /**
     * Everyone who can sign in.
     *
     * @return list<self>
     */
    public static function active(): array
    {
        $extraRoles = DB::table('user_roles')->get(['user_id', 'role_code'])->groupBy('user_id');

        return DB::table('users')->where('active', true)->whereNull('deleted_at')->orderBy('id')->get(['id', 'role', 'branch_id'])
            ->map(fn (object $user): self => new self(
                (int) $user->id,
                (string) $user->role,
                array_values(array_unique([(string) $user->role, ...($extraRoles[$user->id] ?? collect())->pluck('role_code')])),
                $user->branch_id !== null ? (int) $user->branch_id : null,
            ))->all();
    }

    public function is(string ...$anyOf): bool
    {
        return array_intersect($anyOf, $this->roles) !== [];
    }

    public function can(string ...$anyOf): bool
    {
        if ($this->is('owner')) {
            return true;
        }
        $this->permissions ??= RbacService::permissionsOf((object) ['id' => $this->id, 'role' => $this->role]);

        return array_intersect($anyOf, $this->permissions) !== [];
    }

    /**
     * Whether an older screen opens for this person: those look at the main role only.
     */
    public function opens(string $olderScreen): bool
    {
        return StaffRoles::can($this->role, $olderScreen);
    }
}
