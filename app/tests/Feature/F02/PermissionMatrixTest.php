<?php

namespace Tests\Feature\F02;

use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F02_Rbac\PermissionCatalog;
use App\Models\User;
use App\Support\StaffRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The owner hands out permissions to all seven staff roles, and every role works on its own screens (F02).
 */
class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
    }

    /**
     * Every ticked box, the way the page sends them.
     *
     * @return list<string>
     */
    private function tickedBoxes(): array
    {
        $boxes = [];
        foreach (array_keys(StaffRoles::assignable()) as $role) {
            foreach (array_diff(RbacService::permissionsOfRole($role), PermissionCatalog::OWNER_ONLY) as $permission) {
                $boxes[] = $role.'|'.$permission;
            }
        }

        return $boxes;
    }

    public function test_the_owner_sees_all_seven_roles_with_what_each_may_do_now(): void
    {
        $this->actingAs($this->staff('owner'));
        $html = $this->get(route('admin.system'))->assertOk()->getContent();

        $this->assertCount(7, StaffRoles::assignable());
        foreach (StaffRoles::assignable() as $role => $label) {
            $this->assertStringContainsString('aria-label="'.$label.': Xem đơn hàng"', $html);
            $this->assertStringNotContainsString('value="'.$role.'|settings.manage"', $html);
        }
        preg_match_all('/name="allowed\[\]" value="([^"]+)"[^>]*\schecked/', $html, $ticked);
        $this->assertEqualsCanonicalizing($this->tickedBoxes(), $ticked[1]);
    }

    public function test_saving_changes_only_the_boxes_that_were_changed(): void
    {
        $this->actingAs($this->staff('owner'));
        $waiter = $this->staff('waiter');
        $this->assertTrue(RbacService::allowed('orders.create', $waiter));
        $rowsBefore = DB::table('role_permissions')->count();
        $boxes = $this->tickedBoxes();

        $this->post(route('admin.system.permissions'), ['allowed' => $boxes])->assertSessionHasNoErrors();
        $this->assertSame($rowsBefore, DB::table('role_permissions')->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'system.permissions_updated']);

        $changed = [...array_diff($boxes, ['waiter|orders.create']), 'waiter|inventory.view', 'manager|settings.manage', 'owner|orders.view', 'waiter|khong.co'];
        $this->post(route('admin.system.permissions'), ['allowed' => $changed])->assertSessionHasNoErrors();

        $this->assertFalse(RbacService::allowed('orders.create', $waiter));
        $this->assertTrue(RbacService::allowed('inventory.view', $waiter));
        $this->assertTrue(StaffRoles::allowed('waiter', 'inventory.view'));
        $this->assertFalse(RbacService::allowed('settings.manage', $this->staff('manager')));
        $this->assertSame($rowsBefore + 2, DB::table('role_permissions')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'system.permissions_updated')->count());
    }

    public function test_only_the_owner_hands_out_permissions(): void
    {
        foreach (array_keys(StaffRoles::assignable()) as $role) {
            $this->actingAs($this->staff($role))->post(route('admin.system.permissions'), ['allowed' => []])->assertForbidden();
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'system.permissions_updated']);
    }

    public function test_a_manager_opens_the_full_order_page_and_takes_the_money(): void
    {
        $productId = (int) DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa', 'category' => 'Cà phê', 'price' => 50000, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->staff('manager'))->post('/staff/shift/open', ['opening_cash' => 100000])->assertSessionHasNoErrors();
        $this->post('/staff/takeaway', [
            'request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $orderId = (int) DB::table('orders')->max('id');

        $this->get(route('staff.orders.show', $orderId))->assertOk()->assertSee('Thu tiền');
        $this->post(route('staff.orders.pay', $orderId), ['method' => 'cash', 'amount' => 100000, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(100000, (int) DB::table('payments')->where('order_id', $orderId)->sum('amount'));

        $this->post(route('admin.system.permissions'), ['allowed' => []])->assertForbidden();
        $this->get(route('admin.settings'))->assertForbidden();
    }

    public function test_a_waiter_sees_guests_calling_and_marks_them_done(): void
    {
        $tableId = (int) DB::table('cafe_tables')->insertGetId([
            'name' => 'Bàn 7', 'live_name' => 'Bàn 7', 'qr_token' => Str::random(40), 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sessionId = (int) DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $tableId, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $callId = (int) DB::table('service_requests')->insertGetId([
            'cafe_table_id' => $tableId, 'table_session_id' => $sessionId, 'type' => 'call_staff', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $waiter = $this->staff('waiter');

        $this->actingAs($this->staff('barista'))->post(route('staff.requests.done', $callId))->assertForbidden();
        $this->actingAs($waiter)->get(route('b02.index'))->assertOk()->assertSee('Khách đang gọi')->assertSee('Gọi nhân viên');
        $this->from(route('b02.index'))->post(route('staff.requests.done', $callId))->assertRedirect(route('b02.index'));
        $this->assertDatabaseHas('service_requests', ['id' => $callId, 'status' => 'done', 'handled_by' => $waiter->id]);
        $this->get(route('b02.index'))->assertOk()->assertDontSee('Khách đang gọi');
    }
}
