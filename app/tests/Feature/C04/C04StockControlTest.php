<?php

namespace Tests\Feature\C04;

use App\Domains\Shared\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class C04StockControlTest extends TestCase
{
    use InteractsWithC04Stock;
    use RefreshDatabase;

    public function test_c04_08_adjustment_needs_manager_approval_and_posts_once(): void
    {
        $manager = $this->c04User('manager');
        $warehouseKeeper = $this->c04User('warehouse');
        $sugar = $this->ingredient('Đường cát', 'g');
        $milk = $this->ingredient('Sữa đặc', 'g');
        $this->actingAs($manager);
        $this->receive($sugar, '5', 50000)->assertCreated();
        $this->receive($milk, '5', 100000)->assertCreated();

        $key = (string) Str::uuid();
        $payload = [
            'warehouse_id' => $this->mainWarehouseId(),
            'reason' => 'Đếm lại sau ca tối',
            'request_key' => $key,
            'lines' => [
                ['ingredient_id' => $sugar, 'change' => '2'],
                ['ingredient_id' => $milk, 'change' => '-1.5', 'note' => 'Hộp móp'],
            ],
        ];
        $adjustmentId = $this->actingAs($warehouseKeeper)->postJson('/ops/c04/adjustments', $payload)->assertCreated()->json('stocktake_id');
        $this->actingAs($warehouseKeeper)->postJson('/ops/c04/adjustments', $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(1, DB::table('stocktakes')->where('request_key', $key)->count());
        $this->assertSame(5000, $this->stockOf($sugar));

        $this->actingAs($warehouseKeeper)->postJson('/ops/c04/stocktakes/'.$adjustmentId.'/approve')->assertForbidden();

        $this->actingAs($manager)->postJson('/ops/c04/stocktakes/'.$adjustmentId.'/approve')->assertOk()->assertJsonPath('posted_lines', 2);
        $this->actingAs($manager)->postJson('/ops/c04/stocktakes/'.$adjustmentId.'/approve')->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame(7000, $this->stockOf($sugar));
        $this->assertSame(3500, $this->stockOf($milk));
        $this->assertSame(1, DB::table('stock_movements')->where('ingredient_id', $sugar)->where('type', 'adjustment')->count());
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $milk, 'type' => 'adjustment', 'change_milli' => -1500]);
        $this->assertDatabaseHas('stocktake_lines', ['stocktake_id' => $adjustmentId, 'ingredient_id' => $milk, 'value_delta' => -30000]);
        $this->assertDatabaseHas('stocktakes', ['id' => $adjustmentId, 'status' => 'posted', 'approved_by' => $manager->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stocktake.approved_posted', 'subject_id' => $adjustmentId]);

        $this->actingAs($manager)->postJson('/ops/c04/adjustments', [
            'warehouse_id' => $this->mainWarehouseId(),
            'reason' => 'Âm kho',
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $milk, 'change' => '-10']],
        ])->assertStatus(422);
    }

    public function test_c04_10_to_14_stocktake_snapshot_compare_submit_approve(): void
    {
        $warehouseKeeper = $this->c04User('warehouse');
        $manager = $this->c04User('manager');
        $beans = $this->ingredient('Hạt Arabica', 'g', ['category' => 'Cà phê']);
        $this->ingredient('Ly giấy', 'cái', ['category' => 'Bao bì']);
        $this->actingAs($warehouseKeeper);
        $this->receive($beans, '10', 100000)->assertCreated();

        $this->postJson('/ops/c04/stocktakes', [
            'kind' => 'adhoc', 'warehouse_id' => $this->mainWarehouseId(), 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $stocktakeId = $this->postJson('/ops/c04/stocktakes', [
            'kind' => 'periodic',
            'warehouse_id' => $this->mainWarehouseId(),
            'category' => 'Cà phê',
            'reason' => 'Kiểm kê cuối tháng 12',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('stocktake_id');
        $this->assertSame(1, DB::table('stocktake_lines')->where('stocktake_id', $stocktakeId)->count());
        $this->assertDatabaseHas('stocktake_lines', ['stocktake_id' => $stocktakeId, 'ingredient_id' => $beans, 'system_milli' => 10000]);

        $this->postJson('/ops/c04/stocktakes/'.$stocktakeId.'/counts', [
            'counts' => [$beans => ['counted' => '9.5', 'note' => 'Rơi vãi']],
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->outbound('issue', $beans, '1')->assertCreated();
        $this->getJson('/ops/c04/stocktakes/'.$stocktakeId)->assertOk()
            ->assertJsonPath('lines.0.system_milli', 10000)
            ->assertJsonPath('lines.0.counted_milli', 9500)
            ->assertJsonPath('lines.0.delta_milli', -500)
            ->assertJsonPath('lines.0.moved_since_milli', -1000)
            ->assertJsonMissingPath('lines.0.value_delta');

        $this->postJson('/ops/c04/stocktakes/'.$stocktakeId.'/submit')->assertOk();
        $this->postJson('/ops/c04/stocktakes/'.$stocktakeId.'/counts', ['counts' => [$beans => ['counted' => '1']]])->assertStatus(409);
        $this->postJson('/ops/c04/stocktakes/'.$stocktakeId.'/approve')->assertForbidden();
        $this->assertSame(9000, $this->stockOf($beans));

        $this->actingAs($manager)->postJson('/ops/c04/stocktakes/'.$stocktakeId.'/approve')->assertOk();
        $this->assertSame(8500, $this->stockOf($beans));
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $beans, 'type' => 'stocktake', 'change_milli' => -500]);
        $this->assertDatabaseHas('stocktake_lines', ['stocktake_id' => $stocktakeId, 'value_delta' => -5000]);

        $rejectedId = $this->actingAs($warehouseKeeper)->postJson('/ops/c04/stocktakes', [
            'kind' => 'adhoc', 'warehouse_id' => $this->mainWarehouseId(), 'reason' => 'Nghi thất thoát', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('stocktake_id');
        $this->actingAs($manager)->postJson('/ops/c04/stocktakes/'.$rejectedId.'/reject', ['reason' => 'Đếm lại'])->assertOk();
        $this->assertDatabaseHas('stocktakes', ['id' => $rejectedId, 'status' => 'rejected', 'kind' => 'adhoc']);

        $this->actingAs($manager)->get('/ops/c04/stocktakes')->assertOk()->assertSee('Kiểm kê cuối tháng 12', false);
        $this->get('/ops/c04/stocktakes/'.$stocktakeId)->assertOk()->assertSee('Hạt Arabica');
    }

    public function test_c04_15_history_shows_source_actor_and_balance_after(): void
    {
        $manager = $this->c04User('manager');
        $this->actingAs($manager);
        $tea = $this->ingredient('Trà đen', 'g');
        $receiptId = $this->receive($tea, '3', 30000)->json('document_id');
        $this->outbound('issue', $tea, '1')->assertCreated();

        $movements = $this->getJson('/ops/c04/movements?ingredient_id='.$tea)->assertOk()->json('movements');
        $this->assertCount(2, $movements);
        $this->assertSame(2000, (int) $movements[0]['balance_after_milli']);
        $this->assertSame(3000, (int) $movements[1]['balance_after_milli']);
        $this->assertSame($manager->name, $movements[1]['user_name']);
        $this->assertStringContainsString('Phiếu kho #'.$receiptId, $movements[1]['source']);
        $this->assertArrayNotHasKey('value', $movements[0]);

        $this->get('/ops/c04/movements')->assertOk()->assertSee('Trà đen')->assertSee('Xuất kho');
    }

    public function test_c04_16_to_18_low_over_and_expiring_alerts_with_configurable_days(): void
    {
        $manager = $this->c04User('manager');
        $this->actingAs($manager);
        $low = $this->ingredient('Siro caramel', 'ml', ['stock_milli' => 3000, 'low_stock_milli' => 5000]);
        $over = $this->ingredient('Ống hút', 'cái', ['stock_milli' => 3000, 'max_stock_milli' => 1000]);
        $soon = $this->ingredient('Sữa chua', 'g');
        DB::table('stock_lots')->insert([
            'ingredient_id' => $soon, 'warehouse_id' => $this->mainWarehouseId(), 'code' => 'SC-01',
            'expires_on' => now()->addDays(5)->toDateString(), 'quantity_milli' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ingredients')->where('id', $soon)->update(['stock_milli' => 1000]);
        DB::table('settings')->insert([
            'key' => 'c02.warehouse_thresholds',
            'value' => json_encode([$over.':'.$this->mainWarehouseId() => ['low_stock_milli' => 4000, 'max_stock_milli' => null]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $alerts = $this->getJson('/ops/c04')->assertOk()->json('alerts');
        $lowIds = collect($alerts['low'])->pluck('ingredient_id')->all();
        $this->assertContains($low, $lowIds);
        $this->assertContains($over, $lowIds);
        $this->assertSame([$over], collect($alerts['over'])->pluck('ingredient_id')->all());
        $this->assertSame('SC-01', $alerts['expiring'][0]['code']);
        $this->assertSame(7, $alerts['expiry_days']);

        $this->postJson('/ops/c04/settings/expiry', ['days' => 3])->assertOk();
        $alerts = $this->getJson('/ops/c04')->assertOk()->json('alerts');
        $this->assertSame([], $alerts['expiring']);
        $this->assertSame(3, $alerts['expiry_days']);

        $this->get('/ops/c04')->assertOk()->assertSee('Siro caramel')->assertSee('Cảnh báo tồn kho vượt mức');
    }

    public function test_c04_05_to_07_23_24_26_kitchen_flow_is_classified_without_double_counting(): void
    {
        $owner = $this->c04User('owner');
        $this->actingAs($owner);
        $beans = $this->ingredient('Cà phê pha máy', 'g');
        $this->receive($beans, '100', 2000000)->assertCreated();
        $itemIds = $this->confirmedOrderWithTwoCups($beans, $owner->id);

        $this->assertSame(50000, (int) DB::table('ingredients')->where('id', $beans)->value('reserved_milli'));
        $this->getJson('/ops/c04/reports')->assertOk()->assertJsonCount(2, 'kitchen.reserved');

        InventoryService::consumeForItem($itemIds[0]);
        InventoryService::consumeForItem($itemIds[0]);
        InventoryService::classifyCancelledAfterPrep($itemIds[0], 'Khách đổi ý sau khi pha');
        $this->assertTrue(InventoryService::releaseForItem($itemIds[1]));
        InventoryService::consumeReprepareForItem($itemIds[0], 'Pha lại do đổ', (string) Str::uuid());

        $this->assertSame(50000, $this->stockOf($beans));
        $this->assertSame(0, (int) DB::table('ingredients')->where('id', $beans)->value('reserved_milli'));

        $report = $this->getJson('/ops/c04/reports')->assertOk()->json();
        $this->assertSame([], $report['kitchen']['reserved']);
        $this->assertCount(1, $report['kitchen']['cancelled']);
        $this->assertCount(1, $report['kitchen']['remakes']);
        $row = collect($report['consumption']['rows'])->firstWhere('ingredient_id', $beans);
        $this->assertSame(0, $row['sales']['quantity_milli']);
        $this->assertSame(50000, $row['waste']['quantity_milli']);
        $this->assertSame(1000000, $row['waste']['cost']);
        $this->assertSame(1000000, $report['valuation']['total']);
        $this->assertSame(0, $report['valuation']['mismatches']);

        $this->get('/ops/c04/reports')->assertOk()->assertSee('Hao hụt do khách hủy món đã pha')->assertSee('Khách đổi ý sau khi pha');
    }

    public function test_c04_25_production_issues_inputs_and_receives_output_once(): void
    {
        $this->actingAs($this->c04User('owner'));
        $coffee = $this->ingredient('Bột cà phê', 'g');
        $sugar = $this->ingredient('Đường nước', 'g');
        $base = $this->ingredient('Cốt cà phê', 'ml', ['is_semi_finished' => true]);
        $this->receive($coffee, '1000', 200000)->assertCreated();
        $this->receive($sugar, '1000', 20000)->assertCreated();
        DB::table('settings')->insert([
            'key' => 'c02.semi_finished_recipes',
            'value' => json_encode([(string) $base => [
                'yield_milli' => 1000000,
                'components' => [
                    ['ingredient_id' => $coffee, 'quantity_milli' => 100000],
                    ['ingredient_id' => $sugar, 'quantity_milli' => 50000],
                ],
            ]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $payload = ['ingredient_id' => $base, 'warehouse_id' => $this->mainWarehouseId(), 'quantity' => '500', 'request_key' => (string) Str::uuid()];
        $this->postJson('/ops/c04/production', $payload)->assertCreated()->assertJsonPath('total_cost', 10500);
        $this->postJson('/ops/c04/production', $payload)->assertOk()->assertJsonPath('_replayed', true);

        $this->assertSame(950000, $this->stockOf($coffee));
        $this->assertSame(975000, $this->stockOf($sugar));
        $this->assertSame(500000, $this->stockOf($base));
        $this->assertSame(21, (int) round((float) DB::table('ingredients')->where('id', $base)->value('avg_cost')));
        $this->assertSame(1, DB::table('stock_documents')->where('kind', 'production')->count());
        $this->assertSame(2, DB::table('stock_movements')->where('type', 'production_out')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('type', 'production_in')->count());

        $this->postJson('/ops/c04/production', array_merge($payload, ['request_key' => (string) Str::uuid(), 'quantity' => '100000']))->assertStatus(409);
        $this->assertSame(500000, $this->stockOf($base));
    }

    public function test_c04_27_28_valuation_and_export_respect_cost_permission(): void
    {
        $owner = $this->c04User('owner');
        $this->actingAs($owner);
        $beans = $this->ingredient('Hạt Culi', 'g');
        $this->receive($beans, '2', 300000)->assertCreated();

        $manager = $this->c04User('manager');
        $this->actingAs($manager)->getJson('/ops/c04/reports')->assertOk()->assertJsonPath('valuation', null);
        $csv = $this->actingAs($manager)->get('/ops/c04/export/balances')->assertOk()->streamedContent();
        $this->assertStringContainsString('Hạt Culi', $csv);
        $this->assertStringNotContainsString('Giá trị', $csv);

        $accountant = $this->c04User('accountant');
        $this->actingAs($accountant)->getJson('/ops/c04/reports')->assertOk()
            ->assertJsonPath('valuation.total', 300000)
            ->assertJsonPath('valuation.method', 'Bình quân gia quyền di động');
        $csv = $this->actingAs($accountant)->get('/ops/c04/export/balances')->assertOk()->streamedContent();
        $this->assertStringContainsString('300000', $csv);
        $lots = $this->actingAs($accountant)->get('/ops/c04/export/lots')->assertOk()->streamedContent();
        $this->assertStringContainsString('PN-', $lots);
        $movements = $this->actingAs($accountant)->get('/ops/c04/export/movements?ingredient_id='.$beans)->assertOk()->streamedContent();
        $this->assertStringContainsString('Nhập kho', $movements);
        $this->assertDatabaseHas('audit_logs', ['action' => 'inventory.exported', 'user_id' => $accountant->id]);

        $this->actingAs($this->c04User('waiter'))->get('/ops/c04/export/balances')->assertForbidden();
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function confirmedOrderWithTwoCups(int $ingredientId, int $userId): array
    {
        $productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê đen', 'category' => 'Cà phê', 'price' => 30000, 'available' => true,
            'is_demo' => false, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $productId, 'ingredient_id' => $ingredientId, 'quantity_milli' => 25000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'channel' => 'takeaway', 'source' => 'pos', 'status' => 'open', 'is_demo' => false,
            'discount_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(48),
            'status' => 'confirmed', 'source' => 'pos', 'confirmed_by' => $userId, 'confirmed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $items = [];
        foreach ([1, 2] as $unused) {
            $items[] = (int) DB::table('order_items')->insertGetId([
                'order_batch_id' => $batchId, 'product_id' => $productId, 'name_snapshot' => 'Cà phê đen',
                'unit_price' => 30000, 'quantity' => 1, 'line_total' => 30000, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        InventoryService::reserveForBatch($batchId);

        return [$items[0], $items[1]];
    }
}
