<?php

namespace Tests\Feature\D02;

use App\Domains\Management\Services\D02_Product\ProductCatalogService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D02PricingCostAndRbacTest extends TestCase
{
    use RefreshDatabase;

    private function createCategory(): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => 'Trà & Cà phê',
            'code' => 'TRACF',
            'slug' => 'tra-ca-phe',
            'icon' => '☕',
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_price_change_35k_to_40k_records_history_and_keeps_old_order_item_at_35k(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
        $catId = $this->createCategory();

        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-35K',
            'name' => 'Cà phê sữa',
            'category_id' => $catId,
            'category' => 'Trà & Cà phê',
            'price' => 35000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = (int) DB::table('orders')->insertGetId([
            'table_session_id' => null,
            'channel' => 'takeaway',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(40),
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderItemId = (int) DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Cà phê sữa',
            'unit_price' => 35000,
            'quantity' => 2,
            'line_total' => 70000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId, [
                'sku' => 'SP-35K',
                'name' => 'Cà phê sữa',
                'category_id' => $catId,
                'price' => 40000,
                'available' => 1,
                'price_change_reason' => 'Tăng giá theo mùa',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', ['id' => $productId, 'price' => 40000]);
        $this->assertDatabaseHas('product_price_histories', [
            'product_id' => $productId,
            'product_size_id' => null,
            'old_price' => 35000,
            'new_price' => 40000,
            'reason' => 'Tăng giá theo mùa',
            'changed_by' => $owner->id,
        ]);
        // Non-retroactive: old order item stays 35000!
        $this->assertDatabaseHas('order_items', [
            'id' => $orderItemId,
            'unit_price' => 35000,
            'line_total' => 70000,
        ]);
    }

    public function test_size_pricing_absolute_and_delta_with_price_history(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-SIZE',
            'name' => 'Trà sữa',
            'category_id' => $catId,
            'category' => 'Trà & Cà phê',
            'price' => 35000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Add size M (absolute 35000) and size L (delta +10000 = 45000)
        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/sizes', [
                'sizes' => [
                    ['name' => 'M', 'price_mode' => 'absolute', 'price' => 35000, 'available' => 1, 'sort_order' => 1],
                    ['name' => 'L', 'price_mode' => 'delta', 'price_delta' => 10000, 'available' => 1, 'sort_order' => 2],
                ],
            ])
            ->assertRedirect();

        $sizeL = DB::table('product_sizes')->where('product_id', $productId)->where('name', 'L')->first();
        $this->assertNotNull($sizeL);
        $this->assertSame(45000, (int) $sizeL->price);

        // Update size L to 48000 -> price history with product_size_id recorded
        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/sizes', [
                'reason' => 'Điều chỉnh size L',
                'sizes' => [
                    ['id' => $sizeL->id, 'name' => 'L', 'price_mode' => 'absolute', 'price' => 48000, 'available' => 1, 'sort_order' => 2],
                ],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('product_price_histories', [
            'product_id' => $productId,
            'product_size_id' => $sizeL->id,
            'old_price' => 45000,
            'new_price' => 48000,
        ]);
    }

    public function test_channel_pricing_priority_and_branch_fallback(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-CH',
            'name' => 'Cold Brew',
            'category_id' => $catId,
            'category' => 'Trà & Cà phê',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/channel-prices', [
                'channel_prices' => [
                    'dine_in' => 45000,
                    'takeaway' => 42000,
                    'delivery' => 49000,
                ],
            ])
            ->assertRedirect();

        $product = DB::table('products')->find($productId);
        $svc = app(ProductCatalogService::class);
        $this->assertSame(45000, $svc->resolveEffectivePrice($product, null, 'dine_in', 1));
        $this->assertSame(42000, $svc->resolveEffectivePrice($product, null, 'takeaway', 1));
        $this->assertSame(42000, $svc->resolveEffectivePrice($product, null, 'pickup', 1));
        $this->assertSame(49000, $svc->resolveEffectivePrice($product, null, 'delivery', 1));
    }

    public function test_cost_and_margin_visible_only_with_cost_permission_and_403_for_others(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
        $accountant = User::factory()->create(['role' => 'accountant']);
        $manager = User::factory()->create(['role' => 'manager']);
        $cashier = User::factory()->create(['role' => 'cashier']);

        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-COST',
            'name' => 'Cappuccino',
            'category_id' => $catId,
            'category' => 'Trà & Cà phê',
            'price' => 50000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ingId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt',
            'unit' => 'g',
            'stock_milli' => 100000,
            'avg_cost' => 1000, // 1000 VND per g
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 15000, // 15g -> cost = 15000 VND
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Owner & Accountant can read cost endpoint (D02.17, D02.18)
        $this->actingAs($owner)
            ->getJson('/mgmt/d02/'.$productId.'/cost')
            ->assertOk()
            ->assertJson([
                'estimated_cost' => 15000,
                'gross_profit' => 35000,
                'gross_margin_pct' => '70.0',
            ]);

        $this->actingAs($accountant)
            ->getJson('/mgmt/d02/'.$productId.'/cost')
            ->assertOk()
            ->assertJson(['estimated_cost' => 15000]);

        // Manager & Warehouse (no inventory.cost_view) get 403 on cost endpoint & cost card hidden on edit view
        foreach ([$manager, User::factory()->create(['role' => 'warehouse'])] as $nonCostRole) {
            $this->actingAs($nonCostRole)
                ->getJson('/mgmt/d02/'.$productId.'/cost')
                ->assertForbidden();
        }

        $this->actingAs($manager)
            ->get('/mgmt/d02/'.$productId)
            ->assertOk()
            ->assertDontSee('Giá vốn BOM');

        // Cashier gets 403 on cost endpoint
        $this->actingAs($cashier)
            ->getJson('/mgmt/d02/'.$productId.'/cost')
            ->assertForbidden();
    }

    public function test_unauthorized_roles_get_403_on_d02_routes(): void
    {
        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-RBAC',
            'name' => 'Trà chanh',
            'category_id' => $catId,
            'category' => 'Trà & Cà phê',
            'price' => 25000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['cashier', 'barista', 'waiter', 'warehouse', 'marketing'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get('/mgmt/d02')->assertForbidden();
            $this->actingAs($user)->post('/mgmt/d02', [
                'name' => 'Hack',
                'category_id' => $catId,
                'price' => 10000,
            ])->assertForbidden();
            $this->actingAs($user)->post('/mgmt/d02/'.$productId.'/discontinue')->assertForbidden();
        }

        // Accountant can view/export cost, but cannot mutate products
        $accountant = User::factory()->create(['role' => 'accountant']);
        $this->actingAs($accountant)->get('/mgmt/d02')->assertOk();
        $this->actingAs($accountant)->post('/mgmt/d02', [
            'name' => 'Blocked',
            'category_id' => $catId,
            'price' => 10000,
        ])->assertForbidden();
    }
}
