<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\E02\E02LoyaltyTestHelpers;
use Tests\TestCase;

/**
 * A page only offers buttons the signed-in role may use, and old addresses open with today's data.
 */
class LinksMatchPermissionsTest extends TestCase
{
    use E02LoyaltyTestHelpers;
    use RefreshDatabase;

    public function test_only_roles_that_may_export_invoices_see_the_export_button(): void
    {
        $this->actingAs($this->makeStaff('cashier'))->get('/pos/b05')->assertOk()->assertDontSee('/pos/b05/export', false);
        $this->get('/pos/b05/export')->assertForbidden();

        $this->actingAs($this->makeStaff('manager'))->get('/pos/b05')->assertOk()->assertSee('/pos/b05/export', false);
        $this->get('/pos/b05/export')->assertOk();
    }

    public function test_bar_statistics_link_to_the_bar_screen_only_for_roles_that_may_open_it(): void
    {
        $back = 'class="page-back" href="'.route('c01.index').'"';

        $this->actingAs($this->makeStaff('accountant'))->get('/ops/c01/stats')->assertOk()->assertDontSee($back, false);
        $this->get('/ops/c01')->assertForbidden();

        $this->actingAs($this->makeStaff('owner'))->get('/ops/c01/stats')->assertOk()->assertSee($back, false);
        $this->get('/ops/c01')->assertOk();
    }

    public function test_member_page_sends_the_cashier_back_to_a_list_the_cashier_may_open(): void
    {
        $member = '/crm/e02/members/'.$this->customer();
        $list = 'class="page-back" href="'.route('e02.index').'"';
        $paidCards = 'class="page-back" href="'.route('e02.paid-cards').'"';

        $this->actingAs($this->makeStaff('cashier'))->get($member)->assertOk()->assertSee($paidCards, false)->assertDontSee($list, false);
        $this->get(route('e02.paid-cards'))->assertOk();

        $this->actingAs($this->makeStaff('owner'))->get($member)->assertOk()->assertSee($list, false);
    }

    public function test_the_old_purchasing_page_opens_with_every_status_of_a_purchase_order(): void
    {
        $owner = $this->makeStaff('owner');
        $supplier = DB::table('suppliers')->insertGetId(['code' => 'NCC-THU', 'name' => 'Nhà cung cấp thử', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['draft', 'approved', 'partial', 'completed', 'received', 'cancelled'] as $status) {
            DB::table('purchase_orders')->insert([
                'supplier_id' => $supplier, 'user_id' => $owner->id, 'status' => $status,
                'request_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($owner)->get('/admin/purchasing')->assertOk()->assertSee('Hoàn tất nhận hàng')->assertSee('Đã hủy');
        $this->assertSame(6, DB::table('purchase_orders')->count());
    }
}
