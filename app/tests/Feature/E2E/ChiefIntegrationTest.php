<?php

namespace Tests\Feature\E2E;

use App\Domains\Shared\InventoryService;
use App\Support\Stock;
use Database\Seeders\DemoCafeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Chief integration checks for contract requests B04 (public webhook route) and C03 (Stock option deltas,
 * takeaway-only packaging, VND rounding without float).
 */
class ChiefIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_b04_webhook_route_is_public_without_csrf_and_verifies_signature(): void
    {
        DB::table('system_integrations')->insert([
            'kind' => 'payment_provider', 'name' => 'vietqr', 'active' => true,
            'config' => json_encode(['webhook_secret' => 'test-secret']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $body = json_encode(['transaction_id' => 'TX-1', 'payment_id' => 999999, 'amount' => 35000, 'status' => 'success']);

        $this->call('POST', '/pos/b04/webhook/vietqr', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => 'bad',
        ], $body)->assertStatus(401);

        $this->call('POST', '/pos/b04/webhook/unknown', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertStatus(404);

        $this->call('POST', '/pos/b04/webhook/vietqr', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertOk()->assertJson(['result' => 'unknown_payment', 'payment_id' => 999999]);
    }

    public function test_stock_requirements_apply_option_deltas_and_skip_takeaway_packaging_for_dine_in(): void
    {
        $this->seed(DemoCafeSeeder::class);
        $productId = (int) DB::table('products')->value('id');
        DB::table('product_recipes')->where('product_id', $productId)->delete();
        $milk = DB::table('ingredients')->insertGetId(['name' => 'Sữa test', 'unit' => 'ml', 'stock_milli' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $cup = DB::table('ingredients')->insertGetId(['name' => 'Ly giấy test', 'unit' => 'cái', 'stock_milli' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_recipes')->insert([
            ['product_id' => $productId, 'ingredient_id' => $milk, 'quantity_milli' => 30000, 'takeaway' => false, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $productId, 'ingredient_id' => $cup, 'quantity_milli' => 1000, 'takeaway' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $groupId = DB::table('option_groups')->insertGetId(['name' => 'Sữa test', 'created_at' => now(), 'updated_at' => now()]);
        $lessMilk = DB::table('option_values')->insertGetId([
            'option_group_id' => $groupId, 'name' => 'Ít sữa', 'ingredient_id' => $milk, 'quantity_milli' => -10000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $noMilk = DB::table('option_values')->insertGetId([
            'option_group_id' => $groupId, 'name' => 'Không sữa', 'ingredient_id' => $milk, 'quantity_milli' => -50000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $dineIn = Stock::requirementsForItem((object) [
            'product_id' => $productId, 'quantity' => 2, 'channel' => 'dine_in', 'option_value_ids' => json_encode([$lessMilk]),
        ]);
        $takeaway = Stock::requirementsForItem((object) [
            'product_id' => $productId, 'quantity' => 2, 'channel' => 'takeaway', 'option_value_ids' => json_encode([$noMilk]),
        ]);

        $this->assertSame([$milk => 40000], $dineIn);
        $this->assertSame([$cup => 2000], $takeaway);
        $this->assertSame($dineIn, InventoryService::requirementsForItem((object) [
            'product_id' => $productId, 'quantity' => 2, 'channel' => 'dine_in', 'option_value_ids' => json_encode([$lessMilk]),
        ]));
    }

    public function test_round_vnd_rounds_half_away_from_zero_without_float(): void
    {
        $this->assertSame(12346, InventoryService::roundVnd('12345.5000'));
        $this->assertSame(12345, InventoryService::roundVnd('12345.4999'));
        $this->assertSame(-12346, InventoryService::roundVnd('-12345.5000'));
        $this->assertSame(9007199254740993, InventoryService::roundVnd('9007199254740992.5000'));
    }
}
