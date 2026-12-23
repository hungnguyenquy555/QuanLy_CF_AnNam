<?php

namespace Tests\Feature;

use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F02_Rbac\PermissionCatalog;
use App\Models\User;
use App\Support\StaffMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffMenuTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Screens finished in 2026 that no page linked to before.
     */
    private const NEW_SCREENS = [
        'b01.index', 'b02.index', 'b05.index', 'b06.index',
        'c02.index', 'c03.index', 'c04.index', 'c05.index', 'c06.index', 'c07.index', 'c08.index',
        'd01.index', 'd02.index', 'd03.index', 'd04.index', 'd05.index', 'd06.index', 'd07.index',
        'd08.index', 'd09.index', 'd10.index', 'd11.index', 'd12.index', 'd13.index',
        'e01.index', 'e03.index', 'e04.index',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return array_combine(array_keys(RbacService::SYSTEM_ROLES), array_map(fn (string $role): array => [$role], array_keys(RbacService::SYSTEM_ROLES)));
    }

    /**
     * @return list<string>
     */
    private function offeredTo(User $user): array
    {
        return array_column(array_merge(...array_column(StaffMenu::for($user), 'links')), 'route');
    }

    private function denyEverythingTo(string $role): void
    {
        DB::table('role_permissions')->where('role', $role)->delete();
        DB::table('role_permissions')->insert(array_map(fn (string $permission): array => [
            'role' => $role, 'permission' => $permission, 'allowed' => false, 'created_at' => now(), 'updated_at' => now(),
        ], PermissionCatalog::codes()));
    }

    #[DataProvider('roles')]
    public function test_every_offered_screen_opens_whatever_the_owner_switches_off(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);

        foreach ($this->offeredTo($user) as $route) {
            $this->assertSame(200, $this->actingAs($user)->get(route($route))->status(), "$role mở $route");
        }

        $this->denyEverythingTo($role);
        foreach ($this->offeredTo($user) as $route) {
            $this->assertSame(200, $this->actingAs($user)->get(route($route))->status(), "$role mở $route khi bị tắt mọi quyền");
        }
    }

    #[DataProvider('roles')]
    public function test_everybody_lands_on_a_screen_they_may_open_after_signing_in(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'password' => 'mat-khau-dung']);

        $this->followingRedirects()->post('/login', ['email' => $user->email, 'password' => 'mat-khau-dung'])->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->followingRedirects()->get('/staff')->assertOk();

        $this->denyEverythingTo($role);
        $this->followingRedirects()->get(StaffMenu::home($user))->assertOk();
    }

    public function test_the_owner_is_offered_every_new_screen_next_to_the_older_one(): void
    {
        $offered = $this->offeredTo(User::factory()->create(['role' => 'owner']));

        $this->assertSame([], array_values(array_diff(self::NEW_SCREENS, $offered)));
        foreach (['staff.floor', 'staff.shift', 'staff.reservations', 'staff.deliveries', 'admin.products', 'admin.inventory', 'admin.business', 'admin.crm'] as $older) {
            $this->assertContains($older, $offered);
        }
        $this->assertSame($offered, array_values(array_unique($offered)));
    }

    public function test_staff_see_one_screen_per_job_and_only_their_own_part(): void
    {
        $cashier = $this->offeredTo(User::factory()->create(['role' => 'cashier']));
        foreach (['staff.floor' => 'b02.index', 'staff.shift' => 'b06.index', 'staff.reservations' => 'c07.index', 'staff.deliveries' => 'c08.index'] as $older => $newer) {
            $this->assertContains($older, $cashier);
            $this->assertNotContains($newer, $cashier);
        }
        $this->assertContains('b05.index', $cashier);

        $waiter = $this->offeredTo(User::factory()->create(['role' => 'waiter']));
        $this->assertContains('b02.index', $waiter);
        $this->assertNotContains('staff.floor', $waiter);

        foreach (['cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $offered = $this->offeredTo(User::factory()->create(['role' => $role]));
            foreach (['d07.index', 'd08.index', 'd09.index', 'd12.index', 'd13.index', 'admin.settings', 'admin.users'] as $officeOnly) {
                $this->assertNotContains($officeOnly, $offered, "$role không được thấy $officeOnly");
            }
            $this->assertContains('d07.my-payslips', $offered);
        }
    }

    public function test_the_screen_in_use_is_marked_and_its_group_unfolded(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $marked = fn (string $path): array => array_column(array_filter(array_merge(...array_column(StaffMenu::for($owner, $path), 'links')), fn (array $link): bool => $link['active']), 'route');

        $this->assertSame(['staff.dashboard'], $marked('staff'));
        $this->assertSame(['staff.floor'], $marked('staff/tables/5'));
        $this->assertSame(['d06.index'], $marked('mgmt/d06/requests'));
        $this->assertSame(['d06.me'], $marked('mgmt/d06/me'));
        $this->assertSame(['b02.manage'], $marked('pos/b02/manage'));
        $this->assertSame(['admin.products'], $marked('admin/products/12'));
        $this->assertSame([], $marked('account/password'));

        $open = array_column(array_filter(StaffMenu::for($owner, 'mgmt/d09/entries'), fn (array $group): bool => $group['open']), 'label');
        $this->assertSame(['Tài chính'], $open);
        $this->actingAs($owner)->get(route('d09.index'))->assertOk()->assertSeeInOrder(['Sổ quỹ', 'Mới']);
    }

    public function test_reading_all_permissions_at_once_agrees_with_asking_one_by_one(): void
    {
        DB::table('role_permissions')->upsert([
            ['role' => 'cashier', 'permission' => 'orders.refund', 'allowed' => false],
            ['role' => 'cashier', 'permission' => 'audit.view', 'allowed' => true],
            ['role' => 'waiter', 'permission' => 'orders.refund', 'allowed' => true],
        ], ['role', 'permission'], ['allowed']);
        $users = collect(self::roles())->flatten()->reject(fn (string $role): bool => $role === 'owner')
            ->map(fn (string $role): User => User::factory()->create(['role' => $role]));
        $twoJobs = User::factory()->create(['role' => 'cashier']);
        DB::table('user_roles')->insert(['user_id' => $twoJobs->id, 'role_code' => 'waiter']);

        foreach ($users->push($twoJobs) as $user) {
            $askedOneByOne = array_values(array_filter(PermissionCatalog::codes(), fn (string $code): bool => RbacService::allowed($code, $user)));
            $readAtOnce = array_values(array_intersect(PermissionCatalog::codes(), RbacService::permissionsOf($user)));
            $this->assertSame($askedOneByOne, $readAtOnce, $user->role);
        }
        $this->assertSame([], RbacService::permissionsOf(User::factory()->create(['role' => 'manager', 'active' => false])));
    }
}
