<?php

namespace Tests\Feature\E01;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E01.07..E01.15, E01.17, E01.19 — Lịch sử mua, chi tiêu thuần, phân loại, tìm kiếm/lọc, nhóm, tra cứu tại quầy.
 */
class E01CustomerInsightTest extends TestCase
{
    use E01CrmTestHelpers;
    use RefreshDatabase;

    public function test_history_net_spend_count_last_purchase_and_favorites_use_only_valid_orders(): void
    {
        $owner = $this->makeStaff('owner');
        $customer = $this->customer(['code' => 'KH-000001']);
        $latte = $this->product('Latte', 50000);
        $tea = $this->product('Trà đào', 30000);

        $first = $this->order($customer, $latte, 2, 50000, 'completed', now()->subDays(10)->toDateTimeString());
        $this->order($customer, $tea, 2, 30000, 'completed', now()->subDays(2)->toDateTimeString());
        $this->order($customer, $tea, 5, 30000, 'cancelled');
        $this->order($customer, $tea, 9, 30000, 'completed', null, true);
        $this->refund($first, 20000, $owner);

        $response = $this->actingAs($owner)->getJson('/crm/e01/customers/'.$customer)->assertOk();
        $response->assertJsonPath('data.orders_count', 2)
            ->assertJsonPath('data.net_spend', 100000 + 60000 - 20000);
        $this->assertStringStartsWith(now()->subDays(2)->toDateString(), (string) $response->json('data.last_at'));
        $this->assertStringStartsWith(now()->subDays(10)->toDateString(), (string) $response->json('data.first_at'));

        $history = collect($response->json('history'));
        $this->assertCount(4, $history);
        $refunded = $history->firstWhere('id', $first);
        $this->assertSame(80000, $refunded['net']);
        $this->assertSame(20000, $refunded['refunds'][0]['amount']);
        $this->assertFalse($history->firstWhere('status', 'cancelled')['valid']);

        // Món yêu thích theo tần suất trong đơn hợp lệ + danh sách tự lưu.
        DB::table('customer_favorites')->insert(['customer_id' => $customer, 'product_id' => $latte, 'created_at' => now()]);
        $favorites = $this->actingAs($owner)->getJson('/crm/e01/customers/'.$customer)->json('favorites');
        $this->assertSame(['product_id' => $latte, 'name' => 'Latte', 'quantity' => 2], $favorites['frequent'][0]);
        $this->assertSame(2, $favorites['frequent'][1]['quantity']);
        $this->assertSame('Latte', $favorites['saved'][0]['name']);

        // Theo kỳ: chỉ đơn và hoàn trong kỳ.
        $period = $this->actingAs($owner)->getJson('/crm/e01/customers/'.$customer.'?from='.now()->subDays(5)->toDateString().'&to='.now()->toDateString())
            ->assertOk()->json('period.stats');
        $this->assertSame(1, $period['orders_count']);
        $this->assertSame(60000 - 20000, $period['net_spend']);
        $this->assertSame(20000, $period['refund_total']);
    }

    public function test_customers_are_classified_new_loyal_vip_and_lapsed(): void
    {
        $owner = $this->makeStaff('owner');
        $product = $this->product();

        $new = $this->customer(['name' => 'Khách Mới']);
        $this->order($new, $product, 1, 30000, 'completed', now()->subDays(5)->toDateTimeString());

        $loyal = $this->customer(['name' => 'Khách Thân']);
        foreach (range(1, 5) as $i) {
            $this->order($loyal, $product, 1, 30000, 'completed', now()->subDays(40 + $i)->toDateTimeString());
        }

        $vip = $this->customer(['name' => 'Khách Vàng']);
        $this->loyalty($vip, 12000, 'gold');

        $vipGroupMember = $this->customer(['name' => 'Khách Nhóm VIP']);
        $segment = DB::table('crm_segments')->insertGetId(['name' => 'VIP duyệt', 'kind' => 'vip', 'rules' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('crm_segment_members')->insert(['segment_id' => $segment, 'customer_id' => $vipGroupMember, 'created_at' => now(), 'updated_at' => now()]);

        $lapsed = $this->customer(['name' => 'Khách Lâu']);
        $this->order($lapsed, $product, 1, 30000, 'completed', now()->subDays(90)->toDateTimeString());

        $rows = collect($this->actingAs($owner)->getJson('/crm/e01')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['new'], $rows[$new]['classes']);
        $this->assertSame(['loyal'], $rows[$loyal]['classes']);
        $this->assertSame(['vip'], $rows[$vip]['classes']);
        $this->assertSame(['vip'], $rows[$vipGroupMember]['classes']);
        $this->assertSame(['lapsed'], $rows[$lapsed]['classes']);

        $lapsedOnly = $this->actingAs($owner)->getJson('/crm/e01?class=lapsed')->assertOk()->json('data');
        $this->assertSame([$lapsed], array_column($lapsedOnly, 'id'));
        $this->actingAs($owner)->getJson('/crm/e01?class=khac')->assertStatus(422);
    }

    public function test_search_and_filters_by_name_code_contact_group_tier_and_tag(): void
    {
        $owner = $this->makeStaff('owner');
        $an = $this->customer(['name' => 'Nguyễn Văn An', 'code' => 'KH-000001', 'phone' => '0901234567', 'tags' => json_encode(['khách văn phòng'])]);
        $binh = $this->customer(['name' => 'Trần Bình', 'code' => 'KH-000002', 'email' => 'binh@example.com']);
        $this->loyalty($binh, 4000, 'silver');

        $ids = fn (array $query): array => array_column($this->actingAs($owner)->getJson('/crm/e01?'.http_build_query($query))->assertOk()->json('data'), 'id');

        $this->assertSame([$an], $ids(['q' => 'Văn An']));
        $this->assertSame([$binh], $ids(['q' => 'KH-000002']));
        $this->assertSame([$an], $ids(['q' => '1234567']));
        $this->assertSame([$binh], $ids(['q' => 'binh@']));
        $this->assertSame([$binh], $ids(['tier' => 'silver']));
        $this->assertSame([$an], $ids(['tier' => 'none']));
        $this->assertSame([$an], $ids(['tag' => 'Khách văn phòng']));

        // Nhóm tĩnh và nhóm điều kiện động (E01.17).
        $static = $this->actingAs($owner)->postJson('/crm/e01/groups', ['name' => 'Khách sự kiện', 'kind' => 'manual', 'customer_ids' => [$binh]])
            ->assertCreated()->json('data.id');
        $this->assertSame([$binh], $ids(['group_id' => $static]));
        $this->actingAs($owner)->postJson('/crm/e01/groups/'.$static.'/members', ['customer_ids' => [$an]])->assertOk()->assertJsonPath('added', 1);
        $this->assertSame([$an, $binh], $ids(['group_id' => $static]));

        $dynamic = $this->actingAs($owner)->postJson('/crm/e01/groups', ['name' => 'Dân văn phòng', 'kind' => 'dynamic', 'rules' => ['tag' => 'khách văn phòng']])
            ->assertCreated()->json('data.id');
        $this->assertSame([$an], $ids(['group_id' => $dynamic]));
        $this->actingAs($owner)->postJson('/crm/e01/groups', ['name' => 'Rỗng', 'kind' => 'dynamic'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/crm/e01/groups/'.$dynamic.'/members', ['customer_ids' => [$binh]])->assertStatus(422);

        // Khách gắn nhãn mới tự vào nhóm động.
        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$binh.'/tags', ['tags' => ['khách văn phòng']])->assertOk();
        $this->assertSame([$an, $binh], $ids(['group_id' => $dynamic]));

        $manager = $this->makeStaff('manager');
        $this->actingAs($manager)->postJson('/crm/e01/groups', ['name' => 'X', 'kind' => 'manual'])->assertForbidden();
        $this->actingAs($manager)->getJson('/crm/e01/groups')->assertOk();
    }

    public function test_cashier_can_only_look_up_by_exact_contact_and_sees_masked_data(): void
    {
        $cashier = $this->makeStaff('cashier');
        $id = $this->customer(['name' => 'Lê Hoa', 'code' => 'KH-000005', 'phone' => '0987654321', 'email' => 'hoa@example.com']);
        $this->loyalty($id, 250, 'silver');
        $verified = $this->customer(['name' => 'Mai', 'code' => 'KH-000006', 'email' => 'mai@example.com', 'email_verified_at' => now()]);

        $this->actingAs($cashier)->getJson('/crm/e01/lookup?q=098 765 4321')->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.phone', '098****321')
            ->assertJsonPath('data.points', 250)
            ->assertJsonMissingPath('data.email');
        $this->actingAs($cashier)->getJson('/crm/e01/lookup?q=KH-000005')->assertOk()->assertJsonPath('data.id', $id);
        $this->actingAs($cashier)->getJson('/crm/e01/lookup?q=4321')->assertNotFound();
        // Chỉ tìm theo email đã xác minh.
        $this->actingAs($cashier)->getJson('/crm/e01/lookup?q=hoa@example.com')->assertNotFound();
        $this->actingAs($cashier)->getJson('/crm/e01/lookup?q=MAI@example.com')->assertOk()->assertJsonPath('data.id', $verified);

        // Thu ngân không duyệt danh sách, không xem hồ sơ, không xuất hàng loạt.
        $this->actingAs($cashier)->get('/crm/e01')->assertOk()->assertSee('Tra cứu khách hàng tại quầy')->assertDontSee('Lê Hoa');
        $this->actingAs($cashier)->getJson('/crm/e01/customers/'.$id)->assertForbidden();
        $this->actingAs($cashier)->get('/crm/e01/export')->assertForbidden();
        $this->actingAs($cashier)->getJson('/crm/e01/duplicates')->assertForbidden();

        $waiter = $this->makeStaff('waiter');
        $this->actingAs($waiter)->getJson('/crm/e01')->assertForbidden();
        $this->actingAs($waiter)->getJson('/crm/e01/lookup?q=0987654321')->assertForbidden();
        $this->actingAs($waiter)->postJson('/crm/e01/customers', ['name' => 'X', 'email' => 'x@example.com', 'request_key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_pages_render_with_empty_state(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)->get('/crm/e01')->assertOk()->assertSee('Chưa có dữ liệu')->assertSee('Thêm khách hàng');
        $this->actingAs($owner)->get('/crm/e01/groups')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/crm/e01/duplicates')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/crm/e01/import')->assertOk()->assertSee('Nhập danh sách khách hàng');
        $this->actingAs($owner)->get('/crm/e01/lookup')->assertOk()->assertSee('Chưa có dữ liệu');

        $id = $this->customer(['code' => 'KH-000001']);
        $this->actingAs($owner)->get('/crm/e01/customers/'.$id)->assertOk()->assertSee('KH-000001')->assertSee('Chưa có dữ liệu');

    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/crm/e01')->assertRedirect();
        $this->getJson('/crm/e01/lookup?q=0987654321')->assertUnauthorized();
    }
}
