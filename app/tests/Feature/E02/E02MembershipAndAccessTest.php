<?php

namespace Tests\Feature\E02;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class E02MembershipAndAccessTest extends TestCase
{
    use E02LoyaltyTestHelpers;
    use RefreshDatabase;

    /**
     * E02.02–E02.05: khai báo hạng (tên, thứ tự, ngưỡng điểm/chi tiêu, ưu đãi, quyền lợi có điều kiện và giới hạn).
     */
    public function test_tiers_are_declared_with_thresholds_and_benefits(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)->postJson('/crm/e02/tiers', ['code' => 'bac', 'name' => 'Bạc', 'sort_order' => 'x'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/crm/e02/tiers', ['code' => 'bac', 'name' => 'Bạc', 'sort_order' => 1, 'min_spend' => 1.5])
            ->assertStatus(422)->assertJsonValidationErrors('min_spend');
        $this->actingAs($owner)->postJson('/crm/e02/tiers', ['code' => 'dong', 'name' => 'Đồng', 'sort_order' => 0])->assertCreated();
        $tierId = $this->actingAs($owner)->postJson('/crm/e02/tiers', [
            'code' => 'bac', 'name' => 'Bạc', 'sort_order' => 1, 'min_points' => 100, 'min_spend' => 1_000_000, 'discount_percent' => 5,
            'benefits' => [['title' => 'Tặng 1 ly size L', 'condition' => 'Đơn từ 100.000đ', 'limit' => 2]],
        ])->assertCreated()->json('data.id');
        $this->actingAs($owner)->postJson('/crm/e02/tiers', ['code' => 'bac', 'name' => 'Bạc 2', 'sort_order' => 2])->assertStatus(422);

        $this->actingAs($owner)->putJson('/crm/e02/tiers/'.$tierId, [
            'name' => 'Bạc', 'sort_order' => 1, 'min_points' => 200, 'min_spend' => 1_000_000, 'discount_percent' => 5,
            'benefits' => [['title' => 'Tặng 1 ly size L', 'condition' => 'Đơn từ 100.000đ', 'limit' => 2]],
        ])->assertOk()->assertJsonPath('data.min_points', 200);
        $this->actingAs($owner)->postJson('/crm/e02/tiers/'.$tierId.'/toggle')->assertOk()->assertJsonPath('data.active', 0);

        $tier = DB::table('membership_tiers')->find($tierId);
        $this->assertSame([['title' => 'Tặng 1 ly size L', 'condition' => 'Đơn từ 100.000đ', 'limit' => 2]], json_decode($tier->benefits, true));
        $this->assertDatabaseHas('audit_logs', ['action' => 'loyalty.tier.updated', 'subject_id' => $tierId]);
        $this->actingAs($owner)->get('/crm/e02')->assertOk()->assertSee('Tặng 1 ly size L')->assertSee('Tạm dừng');
    }

    /**
     * E02.03 lên hạng theo điểm + chi tiêu trong kỳ; E02.04 duy trì/hạ hạng khi xét lại kỳ sau.
     */
    public function test_tier_review_upgrades_by_period_and_downgrades_only_when_allowed(): void
    {
        $owner = $this->makeStaff('owner');
        DB::table('membership_tiers')->insert([
            ['code' => 'dong', 'name' => 'Đồng', 'min_points' => 0, 'min_spend' => 0, 'sort_order' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'vang', 'name' => 'Vàng', 'min_points' => 100, 'min_spend' => 150_000, 'sort_order' => 2, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->actingAs($owner)->postJson('/crm/e02/tiers/review', ['period_months' => 0])->assertStatus(422);

        $big = $this->customer('Khách Thân Thiết');
        $small = $this->customer('Khách Mới');
        $this->completedOrder($big, 200_000);
        $this->completedOrder($small, 50_000);

        $this->actingAs($owner)->postJson('/crm/e02/tiers/review', ['period_months' => 12])->assertOk()
            ->assertJsonPath('data.reviewed', 2)->assertJsonPath('data.upgraded', 2);
        $this->assertSame('vang', DB::table('customer_loyalty')->where('customer_id', $big)->value('tier'));
        $this->assertSame('dong', DB::table('customer_loyalty')->where('customer_id', $small)->value('tier'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'loyalty.tier.changed', 'subject_id' => $big]);

        $this->travel(14)->months();
        $this->actingAs($owner)->postJson('/crm/e02/tiers/review', ['period_months' => 12])->assertOk()->assertJsonPath('data.downgraded', 0);
        $this->assertSame('vang', DB::table('customer_loyalty')->where('customer_id', $big)->value('tier'));
        $this->actingAs($owner)->postJson('/crm/e02/tiers/review', ['period_months' => 12, 'allow_downgrade' => true])->assertOk()
            ->assertJsonPath('data.downgraded', 1);
        $this->assertSame('dong', DB::table('customer_loyalty')->where('customer_id', $big)->value('tier'));
        $this->actingAs($owner)->get('/crm/e02/members/'.$big)->assertOk()->assertSee('Đồng');
    }

    /**
     * E02.16, E02.17: thẻ điện tử (mã, hạng, trạng thái) và QR token có hạn, không lộ thông tin cá nhân.
     */
    public function test_member_card_and_limited_qr_token_without_personal_data(): void
    {
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $customerId = $this->customer('Trần Thị Bí Mật', ['email' => 'bimat@example.test', 'phone' => '0988777666']);
        $this->completedOrder($customerId, 100_000);

        $card = $this->actingAs($cashier)->getJson('/crm/e02/members/'.$customerId)->assertOk()->json('card');
        $this->assertSame('TV'.str_pad((string) $customerId, 6, '0', STR_PAD_LEFT), $card['member_code']);
        $this->assertSame(100, $card['points']);
        $this->assertSame('active', $card['status']);

        $qr = $this->actingAs($cashier)->getJson('/crm/e02/members/'.$customerId.'/qr')->assertOk()->json('data');
        foreach (['Trần', 'bimat', '0988777666'] as $secret) {
            $this->assertStringNotContainsString($secret, $qr['token']);
            $this->assertStringNotContainsString($secret, base64_decode(explode(',', $qr['svg_data_uri'], 2)[1]));
        }
        $this->actingAs($owner)->get('/crm/e02/members/'.$customerId.'/qr')->assertOk()->assertSee('Mã QR thành viên');

        $resolved = $this->actingAs($cashier)->postJson('/crm/e02/qr/resolve', ['token' => $qr['token']])->assertOk()->json('data');
        $this->assertSame($customerId, $resolved['customer_id']);
        $this->assertArrayNotHasKey('email', $resolved);
        $this->assertArrayNotHasKey('phone', $resolved);
        $this->actingAs($cashier)->postJson('/crm/e02/qr/resolve', ['token' => $qr['token'].'x'])->assertStatus(422);

        $this->travel(16)->minutes();
        $this->actingAs($cashier)->postJson('/crm/e02/qr/resolve', ['token' => $qr['token']])->assertStatus(422);

        $target = $this->customer('Hồ sơ chính');
        DB::table('customers')->where('id', $customerId)->update(['merged_into_id' => $target]);
        $this->actingAs($owner)->getJson('/crm/e02/members/'.$customerId.'/qr')->assertStatus(409);
        $this->actingAs($owner)->getJson('/crm/e02/members/'.$customerId)->assertOk()->assertJsonPath('card.status', 'merged');
    }

    /**
     * E02.20: thống kê phát hành, dùng, hết hạn, thu hồi, khách quay lại; trang rỗng hiển thị "Chưa có dữ liệu".
     */
    public function test_program_statistics_and_empty_state(): void
    {
        $owner = $this->makeStaff('owner');
        $this->actingAs($owner)->get('/crm/e02')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->getJson('/crm/e02/stats')->assertOk()->assertJsonPath('data.returning_rate_percent', null);

        $loyal = $this->customer('Khách Quay Lại');
        $once = $this->customer('Khách Một Lần');
        $this->completedOrder($loyal, 100_000);
        $this->completedOrder($loyal, 50_000);
        $this->completedOrder($once, 30_000);
        $this->actingAs($owner)->postJson('/crm/e02/members/'.$loyal.'/redeem-voucher', ['points' => 40, 'request_key' => (string) Str::uuid()])->assertCreated();

        $stats = $this->actingAs($owner)->getJson('/crm/e02/stats?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->json('data');
        $this->assertSame(180, $stats['issued']);
        $this->assertSame(40, $stats['redeemed']);
        $this->assertSame(0, $stats['expired']);
        $this->assertSame(2, $stats['buying_members']);
        $this->assertSame(1, $stats['returning_members']);
        $this->assertSame(50, $stats['returning_rate_percent']);
        $this->assertSame(140, $stats['outstanding_points']);
        $this->actingAs($owner)->getJson('/crm/e02/stats?from=2026-12-07&to=2026-12-01')->assertStatus(422);
        $this->actingAs($owner)->get('/crm/e02')->assertOk()->assertSee('Khách Quay Lại');
    }

    /**
     * Quyền ở server: vai trò không có quyền nhận 403; thu ngân chỉ tra cứu; marketing xem nhưng không điều chỉnh.
     */
    public function test_server_side_permissions_block_unauthorized_roles(): void
    {
        $customerId = $this->customer();
        $orderId = $this->openOrder($customerId, 50_000);
        $writes = [
            ['post', '/crm/e02/tiers', ['code' => 'x', 'name' => 'X', 'sort_order' => 1]],
            ['post', '/crm/e02/tiers/review', ['period_months' => 12]],
            ['post', '/crm/e02/members/'.$customerId.'/adjust', ['direction' => 'add', 'points' => 10, 'reason' => 'Thử quyền', 'request_key' => (string) Str::uuid()]],
            ['post', '/crm/e02/members/'.$customerId.'/redeem-voucher', ['points' => 10, 'request_key' => (string) Str::uuid()]],
            ['post', '/crm/e02/orders/'.$orderId.'/points', ['points' => 10, 'request_key' => (string) Str::uuid()]],
            ['post', '/crm/e02/orders/'.$orderId.'/points/release', ['reason' => 'Thử quyền']],
            ['post', '/crm/e02/expire', ['valid_months' => 12]],
            ['post', '/crm/e02/reconcile-cancellations', []],
            ['post', '/crm/e02/bonus/birthday', ['points' => 10, 'mode' => 'day', 'date' => '2026-12-07']],
            ['post', '/crm/e02/bonus/event', ['event_code' => 'X', 'event_name' => 'X', 'points' => 1, 'customer_ids' => [$customerId], 'max_recipients' => 1, 'request_key' => (string) Str::uuid()]],
        ];
        $reads = ['/crm/e02', '/crm/e02/stats', '/crm/e02/members/'.$customerId, '/crm/e02/members/'.$customerId.'/qr'];

        foreach (['waiter', 'barista', 'warehouse', 'accountant'] as $role) {
            $user = $this->makeStaff($role);
            foreach ($reads as $url) {
                $this->actingAs($user)->getJson($url)->assertForbidden();
            }
            $this->actingAs($user)->postJson('/crm/e02/qr/resolve', ['token' => 'abc'])->assertForbidden();
            foreach ($writes as [$method, $url, $data]) {
                $this->actingAs($user)->json($method, $url, $data)->assertForbidden();
            }
        }

        foreach (['cashier', 'manager', 'marketing'] as $role) {
            $user = $this->makeStaff($role);
            foreach ($writes as [$method, $url, $data]) {
                $this->actingAs($user)->json($method, $url, $data)->assertForbidden();
            }
            $this->actingAs($user)->getJson('/crm/e02/members/'.$customerId)->assertOk();
        }
        $this->actingAs($this->makeStaff('cashier'))->getJson('/crm/e02')->assertForbidden();
        $this->actingAs($this->makeStaff('marketing'))->getJson('/crm/e02')->assertOk();

        DB::table('role_permissions')->insert(['role' => 'cashier', 'permission' => 'crm.lookup', 'allowed' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->makeStaff('cashier'))->getJson('/crm/e02/members/'.$customerId)->assertForbidden();

        $this->assertSame(0, DB::table('loyalty_transactions')->count());
        $this->assertSame(0, DB::table('membership_tiers')->count());
        $this->assertSame(0, (int) DB::table('orders')->where('id', $orderId)->value('points_discount'));
    }
}
