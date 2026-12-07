<?php

namespace Tests\Feature\E03;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E03.05..E03.25 — Nghiệm thu Rule Engine (priority, stackable, Happy Hour, qua ngày, lễ, sinh nhật, khách mới,
 * hạng, sản phẩm, danh mục, combo, mua X tặng Y + tồn BOM, ngân sách, giới hạn lượt, đơn cũ giữ giá & thống kê E03.25).
 */
class E03RuleEngineAndStatsTest extends TestCase
{
    use E03TestHelpers;
    use RefreshDatabase;

    public function test_e03_05_06_23_24_priority_conflict_stackable_never_negative_and_old_orders_keep_snapshot(): void
    {
        $owner = $this->makeStaff('owner');
        $coffeeId = $this->makeProduct('Cà phê sữa đá', 50000);

        // 1. Hai khuyến mãi xung đột (stackable = false): ưu tiên cao hơn (priority=30) thắng priority=10
        $lowPromo = $this->createAndActivatePromo($owner, [
            'code' => 'LOW10',
            'name' => 'Giảm 10%',
            'kind' => 'percent',
            'value' => 10,
            'priority' => 10,
            'stackable' => false,
        ]);
        $highPromo = $this->createAndActivatePromo($owner, [
            'code' => 'HIGH25',
            'name' => 'Giảm 25%',
            'kind' => 'percent',
            'value' => 25,
            'priority' => 30,
            'stackable' => false,
        ]);

        $orderId = $this->makeOpenOrder([['product_id' => $coffeeId, 'quantity' => 2]]); // 100.000đ

        $eval = $this->actingAs($owner)
            ->postJson('/crm/e03/evaluate', ['order_id' => $orderId])
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $eval['applied']);
        $this->assertSame($highPromo, $eval['applied'][0]['promotion_id']);
        $this->assertSame(25000, $eval['total_discount']);
        $this->assertSame(75000, $eval['subtotal_after_discount']);
        $this->assertCount(1, $eval['rejected']);
        $this->assertSame($lowPromo, $eval['rejected'][0]['promotion_id']);
        $this->assertStringContainsString('Xung đột', $eval['rejected'][0]['reason']);

        // Áp dụng lên đơn & replay idempotency không nhân đôi lượt dùng
        $applyKey = (string) Str::uuid();
        $this->actingAs($owner)
            ->postJson('/crm/e03/orders/' . $orderId . '/apply', ['request_key' => $applyKey])
            ->assertOk()
            ->assertJsonPath('data.total_discount', 25000);

        $this->actingAs($owner)
            ->postJson('/crm/e03/orders/' . $orderId . '/apply', ['request_key' => $applyKey])
            ->assertOk()
            ->assertJsonPath('data._replayed', true);

        $this->assertSame(1, (int) DB::table('promotions')->where('id', $highPromo)->value('usage_count'));
        $this->assertSame(25000, (int) DB::table('promotions')->where('id', $highPromo)->value('budget_used'));

        // Sửa & tạm dừng HIGH25 -> đơn cũ GIỮ NGUYÊN số giảm giá 25.000đ
        $this->actingAs($owner)->putJson('/crm/e03/' . $highPromo, [
            'name' => 'Giảm 5%',
            'kind' => 'percent',
            'value' => 5,
            'priority' => 30,
        ])->assertOk();
        $this->actingAs($owner)->postJson('/crm/e03/' . $highPromo . '/pause')->assertOk();
        $this->actingAs($owner)->postJson('/crm/e03/' . $lowPromo . '/pause')->assertOk();

        $oldOrder = DB::table('orders')->find($orderId);
        $this->assertSame(25000, (int) $oldOrder->discount_amount);
        $this->assertStringContainsString('HIGH25#v1:-25000', (string) $oldOrder->discount_reason);

        // 2. Cộng dồn tuần tự (stackable = true), không bao giờ giảm dưới 0
        $stackPct = $this->createAndActivatePromo($owner, [
            'code' => 'STACK20',
            'name' => 'Cộng dồn 20%',
            'kind' => 'percent',
            'value' => 20,
            'priority' => 20,
            'stackable' => true,
        ]);
        $stackFixed = $this->createAndActivatePromo($owner, [
            'code' => 'STACK150K',
            'name' => 'Cộng dồn 150k',
            'kind' => 'fixed_amount',
            'value' => 150000,
            'priority' => 10,
            'stackable' => true,
        ]);

        $order2 = $this->makeOpenOrder([['product_id' => $coffeeId, 'quantity' => 2]]); // 100.000đ
        $eval2 = $this->actingAs($owner)
            ->postJson('/crm/e03/evaluate', ['order_id' => $order2])
            ->assertOk()
            ->json('data');

        // 20% của 100.000 = 20.000; còn 80.000 -> fixed 150.000 bị chặn trần ở 80.000 -> tổng 100.000, còn 0đ!
        $this->assertCount(2, $eval2['applied']);
        $this->assertSame($stackPct, $eval2['applied'][0]['promotion_id']);
        $this->assertSame(20000, $eval2['applied'][0]['discount_amount']);
        $this->assertSame($stackFixed, $eval2['applied'][1]['promotion_id']);
        $this->assertSame(80000, $eval2['applied'][1]['discount_amount']);
        $this->assertSame(100000, $eval2['total_discount']);
        $this->assertSame(0, $eval2['subtotal_after_discount']);
    }

    public function test_e03_07_buy_x_get_y_checks_availability_bom_stock_and_per_order_limit(): void
    {
        $owner = $this->makeStaff('owner');
        $coffeeId = $this->makeProduct('Americano', 40000);
        $cakeId = $this->makeProduct('Bánh sừng bò', 25000);
        // Bánh cần 100g bột (100000 milli); hiện kho chỉ còn 50g -> không đủ tặng!
        $flourId = $this->makeIngredientWithBom($cakeId, 100000, 50000, 500);

        $bxyId = $this->createAndActivatePromo($owner, [
            'code' => 'MUA2TANG1',
            'name' => 'Mua 2 Americano tặng 1 Bánh',
            'kind' => 'buy_x_get_y',
            'value' => 0,
            'conditions' => [
                'buy_x_get_y' => [
                    'buy_qty' => 2,
                    'get_qty' => 1,
                    'target_product_ids' => [$coffeeId],
                    'gift_product_id' => $cakeId,
                ],
                'per_order_limit' => 1,
            ],
        ]);

        $orderId = $this->makeOpenOrder([['product_id' => $coffeeId, 'quantity' => 4]]); // 160.000đ

        // Hết tồn BOM món tặng -> từ chối áp dụng
        $blockedEval = $this->actingAs($owner)
            ->postJson('/crm/e03/evaluate', ['order_id' => $orderId])
            ->assertOk()
            ->json('data');

        $this->assertSame(0, $blockedEval['total_discount']);
        $this->assertSame($bxyId, $blockedEval['rejected'][0]['promotion_id']);
        $this->assertStringContainsString('tồn kho', $blockedEval['rejected'][0]['reason']);

        // Nhập đủ tồn kho (500g = 500000 milli) -> áp dụng thành công, giới hạn 1 lượt tặng/đơn dù mua 4 ly
        DB::table('ingredients')->where('id', $flourId)->update(['stock_milli' => 500000]);

        $applied = $this->actingAs($owner)
            ->postJson('/crm/e03/orders/' . $orderId . '/apply', ['request_key' => (string) Str::uuid()])
            ->assertOk()
            ->json('data');

        $this->assertSame(25000, $applied['total_discount']);
        $this->assertSame(160000, $applied['subtotal_after_discount']);
        // Dòng bánh tặng được thêm vào đơn (1 cái) và đã reserve đúng 100g bột
        $this->assertSame(100000, (int) DB::table('ingredients')->where('id', $flourId)->value('reserved_milli'));
        $this->assertDatabaseHas('order_items', [
            'product_id' => $cakeId,
            'quantity' => 1,
            'note' => 'Quà tặng KM: MUA2TANG1',
        ]);
        $this->assertSame(25000, (int) DB::table('order_items')->sum('discount_allocated'));
    }

    public function test_e03_08_combo_promotion_applies_to_combo_orders(): void
    {
        $owner = $this->makeStaff('owner');
        $p1 = $this->makeProduct('Trà đào', 40000);
        $p2 = $this->makeProduct('Bánh mì', 30000);

        $comboId = (int) DB::table('combo_deals')->insertGetId([
            'code' => 'CB-SANG',
            'name' => 'Combo Sáng',
            'price' => 60000,
            'active' => true,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('combo_items')->insert([
            ['combo_id' => $comboId, 'product_id' => $p1, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['combo_id' => $comboId, 'product_id' => $p2, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $promoId = $this->createAndActivatePromo($owner, [
            'code' => 'KMCOMBO10K',
            'name' => 'Giảm thêm 10k Combo Sáng',
            'kind' => 'combo',
            'value' => 10000,
            'conditions' => [
                'combo_ids' => [$comboId],
                'combo_discount_mode' => 'fixed_amount',
            ],
        ]);

        $orderId = $this->makeOpenOrder([
            ['product_id' => $p1, 'quantity' => 1, 'unit_price' => 35000, 'note' => 'COMBO:CB-SANG#v1'],
            ['product_id' => $p2, 'quantity' => 1, 'unit_price' => 25000, 'note' => 'COMBO:CB-SANG#v1'],
        ]);

        $res = $this->actingAs($owner)
            ->postJson('/crm/e03/orders/' . $orderId . '/apply', ['request_key' => (string) Str::uuid()])
            ->assertOk()
            ->json('data');

        $this->assertSame(10000, $res['total_discount']);
        $this->assertSame($promoId, $res['applied'][0]['promotion_id']);
    }

    public function test_e03_09_to_e03_22_filters_happy_hour_overnight_holiday_birthday_new_customer_tier_channel_branch_and_budget(): void
    {
        $owner = $this->makeStaff('owner');
        $mainBranchId = $this->defaultBranchId();
        $otherBranchId = (int) DB::table('branches')->insertGetId([
            'name' => 'Chi nhánh 2', 'code' => 'CN2', 'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true, 'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $catTea = $this->makeCategory('Trà');
        $catCoffee = $this->makeCategory('Cà phê');
        $teaId = $this->makeProduct('Trà sen vàng', 45000, $catTea);
        $coffeeId = $this->makeProduct('Bạc xỉu', 35000, $catCoffee);

        // 1. Happy Hour qua ngày (22:00 - 02:00) áp dụng tối Thứ 6 (day=5) + kênh dine_in + danh mục Trà + chi nhánh chính
        $overnightId = $this->createAndActivatePromo($owner, [
            'code' => 'NIGHT20',
            'name' => 'Đêm Thứ 6 giảm 20%',
            'kind' => 'percent',
            'value' => 20,
            'conditions' => [
                'happy_hour' => ['enabled' => true, 'start_hm' => '22:00', 'end_hm' => '02:00'],
                'days_of_week' => [5],
                'channels' => ['dine_in'],
                'branch_ids' => [$mainBranchId],
                'category_ids' => [$catTea],
            ],
        ]);

        $orderDineIn = $this->makeOpenOrder([['product_id' => $teaId, 'quantity' => 1]], [
            'channel' => 'dine_in', 'branch_id' => $mainBranchId,
        ]);
        $orderTakeaway = $this->makeOpenOrder([['product_id' => $teaId, 'quantity' => 1]], [
            'channel' => 'takeaway', 'branch_id' => $mainBranchId,
        ]);
        $orderOtherBranch = $this->makeOpenOrder([['product_id' => $teaId, 'quantity' => 1]], [
            'channel' => 'dine_in', 'branch_id' => $otherBranchId,
        ]);

        // Du hành tới 01:00 sáng Thứ 7 (vẫn thuộc ca qua ngày Thứ 6 22:00-02:00)
        $this->travelTo(CarbonImmutable::create(2026, 12, 5, 1, 0, 0, 'Asia/Ho_Chi_Minh')); // Saturday 01:00
        $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $orderDineIn])
            ->assertOk()->assertJsonPath('data.total_discount', 9000);
        // Sai kênh -> không áp
        $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $orderTakeaway])
            ->assertOk()->assertJsonPath('data.total_discount', 0);
        // Sai chi nhánh -> không áp
        $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $orderOtherBranch])
            ->assertOk()->assertJsonPath('data.total_discount', 0);

        // Hết khung giờ (03:00 sáng Thứ 7) -> không áp
        $this->travelTo(CarbonImmutable::create(2026, 12, 5, 3, 0, 0, 'Asia/Ho_Chi_Minh'));
        $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $orderDineIn])
            ->assertOk()->assertJsonPath('data.total_discount', 0);

        $this->actingAs($owner)->postJson('/crm/e03/' . $overnightId . '/pause')->assertOk();

        // 2. Sinh nhật (±3 ngày) + hạng Gold + ngân sách 30.000đ + giới hạn 1 lượt/khách
        $this->travelTo(CarbonImmutable::create(2026, 5, 10, 10, 0, 0, 'Asia/Ho_Chi_Minh'));
        $custGold = $this->makeCustomer(['birthday' => '1995-05-12']); // cách 2 ngày -> trong cửa sổ ±3
        $this->setCustomerLoyalty($custGold, 'gold', 500);
        $custSilver = $this->makeCustomer(['birthday' => '1995-05-12']);
        $this->setCustomerLoyalty($custSilver, 'silver', 200);

        $bdayPromo = $this->createAndActivatePromo($owner, [
            'code' => 'BDAYGOLD',
            'name' => 'Sinh nhật hạng Vàng',
            'kind' => 'fixed_amount',
            'value' => 30000,
            'budget_limit' => 30000,
            'conditions' => [
                'birthday' => ['enabled' => true, 'window_days' => 3, 'limit_per_year' => 1],
                'tiers' => ['gold'],
                'per_customer_limit' => 1,
            ],
        ]);

        $orderSilver = $this->makeOpenOrder([['product_id' => $coffeeId, 'quantity' => 2]], ['customer_id' => $custSilver]);
        $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $orderSilver])
            ->assertOk()->assertJsonPath('data.total_discount', 0);

        $orderGold1 = $this->makeOpenOrder([['product_id' => $coffeeId, 'quantity' => 2]], ['customer_id' => $custGold]);
        $this->actingAs($owner)->postJson('/crm/e03/orders/' . $orderGold1 . '/apply', ['request_key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.total_discount', 30000);

        // Ngân sách đã dùng hết 30.000 / 30.000 -> đơn tiếp theo bị chặn dù đổi khách hàng khác
        $custGold2 = $this->makeCustomer(['birthday' => '1992-05-10']);
        $this->setCustomerLoyalty($custGold2, 'gold', 500);
        $orderGold2 = $this->makeOpenOrder([['product_id' => $coffeeId, 'quantity' => 2]], ['customer_id' => $custGold2]);
        $evalExhausted = $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $orderGold2])
            ->assertOk()->json('data');
        $this->assertSame(0, $evalExhausted['total_discount']);
        $this->assertStringContainsString('ngân sách', $evalExhausted['rejected'][0]['reason']);

        $this->actingAs($owner)->postJson('/crm/e03/' . $bdayPromo . '/pause')->assertOk();

        // 3. Khách hàng mới (new_customer) + Ngày lễ (holiday) + Sản phẩm cụ thể (product_ids) + min_order
        $holidayPromo = $this->createAndActivatePromo($owner, [
            'code' => 'NEWCUST29',
            'name' => 'Lễ Quốc Khánh cho khách mới',
            'kind' => 'fixed_amount',
            'value' => 15000,
            'min_order' => 40000,
            'conditions' => [
                'holiday' => ['enabled' => true, 'dates' => ['2026-09-02']],
                'new_customer' => true,
                'product_ids' => [$teaId],
            ],
        ]);

        $this->travelTo(CarbonImmutable::create(2026, 9, 2, 11, 0, 0, 'Asia/Ho_Chi_Minh'));
        $newCust = $this->makeCustomer();
        $newOrder = $this->makeOpenOrder([['product_id' => $teaId, 'quantity' => 1]], ['customer_id' => $newCust]);
        $this->actingAs($owner)->postJson('/crm/e03/orders/' . $newOrder . '/apply', ['request_key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.total_discount', 15000);

        // Hoàn tất đơn đầu tiên -> khách không còn là khách mới
        $this->completeOrder($newOrder, $owner);
        $secondOrder = $this->makeOpenOrder([['product_id' => $teaId, 'quantity' => 1]], ['customer_id' => $newCust]);
        $evalNotNew = $this->actingAs($owner)->postJson('/crm/e03/evaluate', ['order_id' => $secondOrder])
            ->assertOk()->json('data');
        $this->assertSame(0, $evalNotNew['total_discount']);
        $this->assertSame($holidayPromo, $evalNotNew['rejected'][0]['promotion_id']);
        $this->assertStringContainsString('khách hàng mới', $evalNotNew['rejected'][0]['reason']);
    }

    public function test_e03_25_stats_reconcile_real_orders_hide_profit_for_marketing_manager_and_show_empty_state(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $marketing = $this->makeStaff('marketing');
        $manager = $this->makeStaff('manager');

        // Trạng thái rỗng hiển thị "Chưa có dữ liệu"
        $this->actingAs($owner)->get('/crm/e03')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/crm/e03/stats')->assertOk()->assertSee('Chưa có dữ liệu');

        $productId = $this->makeProduct('Matcha Latte', 50000);
        $this->makeIngredientWithBom($productId, 10000, 100000, 1500); // 10g * 1500 = 15.000đ COGS/ly

        $promoId = $this->createAndActivatePromo($owner, [
            'code' => 'MATCHA20',
            'name' => 'Giảm 20% Matcha',
            'kind' => 'percent',
            'value' => 20,
        ]);

        // Đơn thật 2 ly = 100.000đ, giảm 20.000đ -> thuần 80.000đ, COGS = 30.000đ -> lãi gộp = 50.000đ
        $orderId = $this->makeOpenOrder([
            ['product_id' => $productId, 'quantity' => 2, 'cogs_amount' => 30000],
        ]);
        $this->actingAs($owner)->postJson('/crm/e03/orders/' . $orderId . '/apply', ['request_key' => (string) Str::uuid()])->assertOk();
        $this->completeOrder($orderId, $owner);

        // Đơn demo hoàn tất KHÔNG được tính vào thống kê
        $this->makeOpenOrder([
            ['product_id' => $productId, 'quantity' => 1, 'cogs_amount' => 15000],
        ], ['is_demo' => true, 'status' => 'completed', 'completed_at' => now(), 'discount_amount' => 10000]);

        $today = now()->toDateString();

        // Owner & Accountant thấy đầy đủ COGS & gross_profit
        foreach ([$owner, $accountant] as $profitViewer) {
            $json = $this->actingAs($profitViewer)
                ->getJson('/crm/e03/stats?from=' . $today . '&to=' . $today)
                ->assertOk()
                ->json('data');

            $this->assertTrue($json['has_data']);
            $this->assertTrue($json['can_view_profit']);
            $this->assertSame(1, $json['summary']['orders_count']);
            $this->assertSame(20000, $json['summary']['discount_total']);
            $this->assertSame(80000, $json['summary']['net_revenue']);
            $this->assertSame(30000, $json['summary']['cogs']);
            $this->assertSame(50000, $json['summary']['gross_profit']);
            $this->assertSame($promoId, $json['rows'][0]['promotion_id']);

            $this->actingAs($profitViewer)->get('/crm/e03/stats?from=' . $today . '&to=' . $today)
                ->assertOk()
                ->assertSee('Lãi gộp sau khuyến mãi')
                ->assertSee('30.000')
                ->assertSee('50.000');
        }

        // Marketing & Manager bị ẨN hoàn toàn COGS & gross_profit ở server, và nhận 403 nếu cố truyền include_profit=1
        foreach ([$marketing, $manager] as $nonProfitViewer) {
            $json = $this->actingAs($nonProfitViewer)
                ->getJson('/crm/e03/stats?from=' . $today . '&to=' . $today)
                ->assertOk()
                ->json('data');

            $this->assertFalse($json['can_view_profit']);
            $this->assertSame(1, $json['summary']['orders_count']);
            $this->assertSame(20000, $json['summary']['discount_total']);
            $this->assertSame(80000, $json['summary']['net_revenue']);
            $this->assertArrayNotHasKey('cogs', $json['summary']);
            $this->assertArrayNotHasKey('gross_profit', $json['summary']);
            $this->assertArrayNotHasKey('cogs', $json['rows'][0]);
            $this->assertArrayNotHasKey('gross_profit', $json['rows'][0]);

            $this->actingAs($nonProfitViewer)
                ->get('/crm/e03/stats?from=' . $today . '&to=' . $today)
                ->assertOk()
                ->assertDontSee('Lãi gộp sau khuyến mãi')
                ->assertDontSee('Giá vốn (COGS):');

            $this->actingAs($nonProfitViewer)
                ->getJson('/crm/e03/stats?include_profit=1')
                ->assertForbidden();
        }
    }
}
