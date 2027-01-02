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
     * Screens finished in 2026 that the owner reaches from the menu.
     */
    private const NEW_SCREENS = [
        'b05.index', 'b06.index',
        'c01.index', 'c02.index', 'c03.index', 'c04.index', 'c05.index', 'c06.index', 'c07.index', 'c08.index',
        'd01.index', 'd03.index', 'd04.index', 'd05.index', 'd06.index', 'd07.index',
        'd08.index', 'd09.index', 'd10.index', 'd11.index', 'd13.index',
        'e01.index', 'e03.index', 'e04.index',
    ];

    /**
     * Jobs with two screens: the one left out of the menu => the one the owner chose for it on 2026-12-23 and 24, and for
     * the overview on 2027-01-02.
     */
    private const LEFT_OUT_SCREENS = [
        'b01.index' => 'staff.floor',
        'b02.index' => 'staff.floor',
        'd02.index' => 'admin.products',
        'b02.manage' => 'admin.tables',
        'staff.kitchen' => 'c01.index',
        'staff.reservations' => 'c07.index',
        'staff.deliveries' => 'c08.index',
        'staff.shift' => 'b06.index',
        'admin.options' => 'd03.index',
        'admin.inventory' => 'c02.index',
        'admin.warehouse' => 'c04.index',
        'admin.suppliers' => 'c05.index',
        'admin.purchasing' => 'c06.index',
        'd12.index' => 'admin.dashboard',
        'admin.reports' => 'd13.index',
        'admin.business' => 'd08.index',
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

    /**
     * @return list<string>
     */
    private function markedFor(User $user, string $path): array
    {
        $links = array_merge(...array_column(StaffMenu::for($user, $path), 'links'));

        return array_column(array_filter($links, fn (array $link): bool => $link['active']), 'route');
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
        $offered = $this->offeredTo($user);

        foreach ($offered as $route) {
            $page = $this->actingAs($user)->get(route($route));
            $this->assertSame(200, $page->status(), "$role mở $route");
            foreach (array_diff(array_keys(self::LEFT_OUT_SCREENS), $offered) as $leftOut) {
                $this->assertStringNotContainsString('href="'.route($leftOut).'"', $page->getContent(), "$route dẫn $role tới $leftOut");
            }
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

    public function test_the_owner_is_offered_the_chosen_screen_of_every_job(): void
    {
        $offered = $this->offeredTo(User::factory()->create(['role' => 'owner']));

        $this->assertSame([], array_values(array_diff([...self::NEW_SCREENS, ...self::LEFT_OUT_SCREENS], $offered)));
        $this->assertSame([], array_values(array_intersect(array_keys(self::LEFT_OUT_SCREENS), $offered)));
        foreach (['admin.users', 'd05.index', 'admin.crm', 'e01.index'] as $bothStay) {
            $this->assertContains($bothStay, $offered);
        }
        $this->assertSame($offered, array_values(array_unique($offered)));
    }

    public function test_a_screen_left_out_of_the_menu_still_opens_and_marks_the_chosen_one(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        foreach (self::LEFT_OUT_SCREENS as $leftOut => $chosen) {
            $this->actingAs($owner)->get(route($leftOut))->assertOk();
            $this->assertSame([$chosen], $this->markedFor($owner, ltrim(route($leftOut, absolute: false), '/')), $leftOut);
        }
    }

    public function test_the_overview_is_the_admin_page_for_the_owner_and_stays_the_same_for_the_office(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $overview = array_values(array_filter(
            array_merge(...array_column(StaffMenu::for($owner, 'mgmt/d12'), 'links')),
            fn (array $link): bool => $link['label'] === 'Tổng quan',
        ));
        $this->assertSame(['admin.dashboard'], array_column($overview, 'route'));
        $this->assertSame(['admin.dashboard'], $this->markedFor($owner, 'admin'));
        $this->assertSame(['d13.index'], $this->markedFor($owner, 'admin/reports'));

        // The admin page opens for the owner only.
        foreach (['manager', 'accountant'] as $role) {
            $person = User::factory()->create(['role' => $role]);
            $this->assertSame(['d12.index'], array_values(array_intersect(['admin.dashboard', 'd12.index'], $this->offeredTo($person))), $role);
            $this->assertSame(route('d12.index'), StaffMenu::home($person), $role);
        }
    }

    public function test_staff_see_one_screen_per_job_and_only_their_own_part(): void
    {
        $offered = [];
        foreach (array_keys(RbacService::SYSTEM_ROLES) as $role) {
            $offered[$role] = $this->offeredTo(User::factory()->create(['role' => $role]));
            foreach (self::LEFT_OUT_SCREENS as $leftOut => $chosen) {
                $this->assertLessThan(2, count(array_intersect([$chosen, $leftOut], $offered[$role])), "$role thấy cả $chosen lẫn $leftOut");
            }
        }
        $this->assertSame([], array_diff(['staff.floor', 'b05.index', 'b06.index', 'c07.index', 'c08.index'], $offered['cashier']));
        // The chosen screen does not open for waiters, so they keep the other one.
        $this->assertSame([], array_diff(['b01.index', 'b02.index'], $offered['waiter']));
        $this->assertSame([], array_diff(['staff.dashboard', 'staff.floor', 'staff.orders', 'b02.manage', 'd02.index'], $offered['manager']));
        $this->assertContains('staff.deliveries', $offered['barista']);

        foreach (['cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            foreach (['d07.index', 'd08.index', 'd09.index', 'admin.dashboard', 'd12.index', 'd13.index', 'admin.settings', 'admin.users'] as $officeOnly) {
                $this->assertNotContains($officeOnly, $offered[$role], "$role không được thấy $officeOnly");
            }
            $this->assertContains('d07.my-payslips', $offered[$role]);
        }
    }

    public function test_the_operations_page_links_only_to_screens_the_cashier_may_open(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->get(route('staff.dashboard'))->assertOk()
            ->assertSee('Mở ca</a>', false)->assertSee(route('b06.index'))->assertSee(route('c01.index'));

        $this->denyEverythingTo('cashier');
        $this->actingAs($cashier)->get(route('staff.dashboard'))->assertOk()
            ->assertSee('Chưa mở ca bán hàng')->assertDontSee(route('b06.index'))->assertDontSee(route('c01.index'));
    }

    public function test_the_screen_in_use_is_marked_and_its_group_unfolded(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->assertSame(['staff.dashboard'], $this->markedFor($owner, 'staff'));
        $this->assertSame(['staff.floor'], $this->markedFor($owner, 'staff/tables/5'));
        $this->assertSame(['staff.orders'], $this->markedFor($owner, 'pos/b04/orders/5'));
        $this->assertSame(['b04.reconcile'], $this->markedFor($owner, 'pos/b04/reconcile'));
        $this->assertSame(['d06.index'], $this->markedFor($owner, 'mgmt/d06/requests'));
        $this->assertSame(['d06.me'], $this->markedFor($owner, 'mgmt/d06/me'));
        $this->assertSame(['admin.products'], $this->markedFor($owner, 'admin/products/12'));
        $this->assertSame([], $this->markedFor($owner, 'account/password'));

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
