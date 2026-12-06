<?php

namespace Tests\Feature\D03;

use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D03ModifierTest extends TestCase
{
    use RefreshDatabase;

    private function createOwner(): User
    {
        return User::factory()->create(['role' => 'owner']);
    }

    private function createProduct(string $name = 'Trà sữa Ô long', int $price = 40000): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'category' => 'Trà sữa',
            'price' => $price,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createIngredient(string $name = 'Trân châu đen', string $unit = 'g', int $stockMilli = 500000, int $reservedMilli = 0): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'name' => $name,
            'unit' => $unit,
            'stock_milli' => $stockMilli,
            'reserved_milli' => $reservedMilli,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_rbac_blocks_unauthorized_roles_and_allows_owner_and_manager(): void
    {
        $owner = $this->createOwner();
        $manager = User::factory()->create(['role' => 'manager']);
        $productId = $this->createProduct();
        $ingredientId = $this->createIngredient();

        $sizeId = (int) DB::table('product_sizes')->insertGetId([
            'product_id' => $productId,
            'name' => 'M',
            'price' => 40000,
            'available' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $topGroupId = (int) DB::table('option_groups')->insertGetId([
            'code' => 'TOP_RBAC',
            'name' => 'Nhóm Topping RBAC',
            'required' => false,
            'min_select' => 0,
            'max_select' => 2,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $toppingId = (int) DB::table('product_toppings')->insertGetId([
            'product_id' => $productId,
            'code' => 'TP_RBAC',
            'name' => 'Trân châu RBAC',
            'price' => 7000,
            'max_quantity' => 2,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $optGroupId = (int) DB::table('option_groups')->where('name', 'Đường')->value('id');
        $optValueId = (int) DB::table('option_values')->where('option_group_id', $optGroupId)->value('id');

        $this->get('/mgmt/d03')->assertRedirect('/login');

        $this->actingAs($owner)->get('/mgmt/d03')->assertOk()->assertSee('Size, Topping');
        $this->actingAs($manager)->get('/mgmt/d03')->assertOk()->assertSee('Size, Topping');
        $this->actingAs($manager)->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'size_id' => $sizeId,
        ])->assertOk();

        $writeEndpoints = [
            ['/mgmt/d03/products/'.$productId.'/sizes', ['name' => 'L', 'pricing_mode' => 'fixed', 'price' => 45000]],
            ['/mgmt/d03/sizes/'.$sizeId, ['name' => 'M2', 'price' => 41000]],
            ['/mgmt/d03/products/'.$productId.'/sizes/pricing', ['pricing_mode' => 'fixed', 'entries' => [['size_id' => $sizeId, 'price' => 40000]]]],
            ['/mgmt/d03/topping-groups', ['code' => 'TOP_NEW', 'name' => 'Nhóm mới', 'max_select' => 2]],
            ['/mgmt/d03/topping-groups/'.$topGroupId, ['name' => 'Nhóm sửa', 'max_select' => 3]],
            ['/mgmt/d03/toppings', ['name' => 'Topping mới', 'price' => 5000, 'product_ids' => [$productId]]],
            ['/mgmt/d03/toppings/assign', ['source_topping_id' => $toppingId, 'product_ids' => [$productId]]],
            ['/mgmt/d03/toppings/sync-stock', ['auto_enable' => false]],
            ['/mgmt/d03/toppings/'.$toppingId, ['price' => 8000]],
            ['/mgmt/d03/toppings/'.$toppingId.'/availability', ['available' => false]],
            ['/mgmt/d03/toppings/'.$toppingId.'/recipe', ['ingredient_id' => $ingredientId, 'quantity_decimal' => '20.000']],
            ['/mgmt/d03/option-groups', ['name' => 'Nhóm test', 'values' => ['A', 'B']]],
            ['/mgmt/d03/option-groups/assign', ['assignments' => [$productId => [$optGroupId]]]],
            ['/mgmt/d03/option-groups/'.$optGroupId, ['name' => 'Đường sửa']],
            ['/mgmt/d03/option-groups/'.$optGroupId.'/defaults', ['default_value_ids' => [$optValueId]]],
            ['/mgmt/d03/option-groups/'.$optGroupId.'/values', ['name' => '200% đường']],
            ['/mgmt/d03/option-values/'.$optValueId, ['action' => 'default']],
        ];

        foreach (['cashier', 'barista', 'waiter', 'warehouse', 'accountant', 'marketing'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get('/mgmt/d03')->assertForbidden();
            $this->actingAs($user)->postJson('/mgmt/d03/validate-selection', [
                'product_id' => $productId,
                'size_id' => $sizeId,
            ])->assertForbidden();

            foreach ($writeEndpoints as [$uri, $payload]) {
                $this->actingAs($user)->postJson($uri, $payload)->assertForbidden();
            }
        }

        // Manager without catalog.edit permission gets 200 on view/validate and 403 on write operations
        DB::table('role_permissions')->updateOrInsert(
            ['role' => 'manager', 'permission' => 'catalog.edit'],
            ['allowed' => false, 'created_at' => now(), 'updated_at' => now()]
        );
        $this->actingAs($manager)->get('/mgmt/d03')->assertOk();
        $this->actingAs($manager)->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'size_id' => $sizeId,
        ])->assertOk();
        $this->actingAs($manager)->postJson('/mgmt/d03/products/'.$productId.'/sizes', [
            'name' => 'XL',
            'pricing_mode' => 'fixed',
            'price' => 50000,
        ])->assertForbidden();
        $this->actingAs($manager)->postJson('/mgmt/d03/toppings/'.$toppingId.'/availability', [
            'available' => false,
        ])->assertForbidden();

        // Manager without catalog.view permission gets 403 on view and validate-selection
        DB::table('role_permissions')->updateOrInsert(
            ['role' => 'manager', 'permission' => 'catalog.view'],
            ['allowed' => false, 'created_at' => now(), 'updated_at' => now()]
        );
        $this->actingAs($manager)->get('/mgmt/d03')->assertForbidden();
        $this->actingAs($manager)->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'size_id' => $sizeId,
        ])->assertForbidden();
    }

    public function test_empty_state_shows_no_fake_data(): void
    {
        $owner = $this->createOwner();
        $this->actingAs($owner)
            ->get('/mgmt/d03')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu sản phẩm')
            ->assertSee('Chưa có dữ liệu nhóm topping')
            ->assertSee('Chưa có dữ liệu topping theo sản phẩm');
    }

    public function test_d03_01_to_d03_03_size_creation_delta_pricing_history_idempotency_and_snapshot_preservation(): void
    {
        $owner = $this->createOwner();
        $productId = $this->createProduct('Cà phê sữa đá', 35000);
        $this->actingAs($owner);

        // D03.01 + D03.03: fixed size S (delta -5000 => 30000), M (fixed 35000), L (delta +10000 => 45000)
        $keyS = (string) Str::uuid();
        $payloadS = [
            'name' => 'S',
            'code' => 'SZ_S',
            'pricing_mode' => 'delta',
            'price_delta' => -5000,
            'sort_order' => 1,
            'request_key' => $keyS,
        ];
        $this->postJson('/mgmt/d03/products/'.$productId.'/sizes', $payloadS)->assertStatus(201);
        // Idempotent replay creates no duplicate
        $this->postJson('/mgmt/d03/products/'.$productId.'/sizes', $payloadS)->assertStatus(201);
        $this->assertDatabaseCount('product_sizes', 1);

        // Same idempotency key with different payload returns 409 conflict
        $this->postJson('/mgmt/d03/products/'.$productId.'/sizes', [
            'name' => 'S',
            'pricing_mode' => 'delta',
            'price_delta' => -3000,
            'sort_order' => 1,
            'request_key' => $keyS,
        ])->assertStatus(409);

        // Reject float money
        $this->postJson('/mgmt/d03/products/'.$productId.'/sizes', [
            'name' => 'M',
            'pricing_mode' => 'fixed',
            'price' => 35000.5,
        ])->assertStatus(422);

        $this->postJson('/mgmt/d03/products/'.$productId.'/sizes', [
            'name' => 'L',
            'pricing_mode' => 'delta',
            'price_delta' => 10000,
            'sort_order' => 3,
        ])->assertStatus(201);

        $sizeS = DB::table('product_sizes')->where('product_id', $productId)->where('name', 'S')->first();
        $sizeL = DB::table('product_sizes')->where('product_id', $productId)->where('name', 'L')->first();
        $this->assertSame(30000, (int) $sizeS->price);
        $this->assertSame(45000, (int) $sizeL->price);

        // Create historical order item snapshot using size L
        $orderId = DB::table('orders')->insertGetId(['channel' => 'dine_in', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        $batchId = DB::table('order_batches')->insertGetId(['order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(32), 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'product_size_id' => $sizeL->id,
            'name_snapshot' => 'Cà phê sữa đá',
            'size_name_snapshot' => 'L',
            'unit_price' => 45000,
            'quantity' => 1,
            'line_total' => 45000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D03.02: No hard-delete route exists; update size L name & price & status; history & audit recorded; order_items snapshot preserved
        $this->deleteJson('/mgmt/d03/sizes/'.$sizeL->id)->assertStatus(405);

        $sizeEffectiveAt = now()->addMinutes(30)->toDateTimeString();
        $this->postJson('/mgmt/d03/sizes/'.$sizeL->id, [
            'name' => 'L (500ml)',
            'pricing_mode' => 'fixed',
            'price' => 48000,
            'available' => false,
            'effective_at' => $sizeEffectiveAt,
            'reason' => 'Điều chỉnh giá nguyên liệu',
        ])->assertOk();

        $this->assertDatabaseHas('product_sizes', ['id' => $sizeL->id, 'name' => 'L (500ml)', 'price' => 48000, 'available' => 0]);
        $this->assertDatabaseHas('product_price_histories', ['product_size_id' => $sizeL->id, 'old_price' => 45000, 'new_price' => 48000]);
        $this->assertDatabaseHas('order_items', ['id' => $itemId, 'size_name_snapshot' => 'L', 'unit_price' => 45000, 'line_total' => 45000]);
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'size_id' => $sizeL->id,
        ])->assertStatus(422);

        $sizeAudit = DB::table('audit_logs')
            ->where('action', 'd03.size.updated')
            ->where('subject_type', 'product_size')
            ->where('subject_id', $sizeL->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($sizeAudit);
        $this->assertSame('Điều chỉnh giá nguyên liệu', $sizeAudit->reason);
        $sizeAuditDetails = json_decode((string) $sizeAudit->details, true);
        $this->assertSame($sizeEffectiveAt, $sizeAuditDetails['effective_at'] ?? null);

        // D03.03: Batch apply consistent delta pricing model
        $this->postJson('/mgmt/d03/products/'.$productId.'/sizes/pricing', [
            'pricing_mode' => 'delta',
            'entries' => [
                ['size_id' => $sizeS->id, 'price_delta' => -2000],
                ['size_id' => $sizeL->id, 'price_delta' => 15000],
            ],
            'reason' => 'Đồng bộ bảng giá delta',
            'request_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertDatabaseHas('product_sizes', ['id' => $sizeS->id, 'price' => 33000]);
        $this->assertDatabaseHas('product_sizes', ['id' => $sizeL->id, 'price' => 50000]);
    }

    public function test_d03_04_to_d03_09_topping_groups_assignment_max_quantity_and_server_validation(): void
    {
        $owner = $this->createOwner();
        $productA = $this->createProduct('Trà sữa A', 40000);
        $productB = $this->createProduct('Cà phê B', 30000);
        $pearlId = $this->createIngredient('Trân châu trắng', 'g', 100000);
        $this->actingAs($owner);

        // D03.04: Invalid group bounds rejected
        $this->postJson('/mgmt/d03/topping-groups', [
            'code' => 'TOP_INVALID',
            'name' => 'Nhóm lỗi',
            'required' => true,
            'min_select' => 0,
            'max_select' => 2,
        ])->assertStatus(422);

        $this->postJson('/mgmt/d03/topping-groups', [
            'code' => 'TRAN_CHAU',
            'name' => 'Nhóm Trân châu',
            'required' => false,
            'min_select' => 0,
            'max_select' => 2,
        ])->assertStatus(201);
        $topGroup = DB::table('option_groups')->where('code', 'TOP_TRAN_CHAU')->first();
        $this->assertNotNull($topGroup);

        // D03.05 + D03.07 + D03.09: Create topping with idempotency, linked ingredient & max_quantity=2
        $topKey = (string) Str::uuid();
        $topPayload = [
            'topping_group_id' => $topGroup->id,
            'code' => 'TC_TRANG',
            'name' => 'Trân châu trắng',
            'price' => 7000,
            'max_quantity' => 2,
            'ingredient_id' => $pearlId,
            'quantity_decimal' => '25.5',
            'product_ids' => [$productA],
            'request_key' => $topKey,
        ];
        $this->postJson('/mgmt/d03/toppings', $topPayload)->assertStatus(201);
        $this->postJson('/mgmt/d03/toppings', $topPayload)->assertStatus(201);
        $this->assertDatabaseCount('product_toppings', 1);

        $toppingA = DB::table('product_toppings')->where('product_id', $productA)->first();
        $this->assertSame('TC_TRANG', $toppingA->code);
        $this->assertSame(7000, (int) $toppingA->price);
        $this->assertSame(2, (int) $toppingA->max_quantity);
        $this->assertDatabaseHas('topping_recipes', ['product_topping_id' => $toppingA->id, 'ingredient_id' => $pearlId, 'quantity_milli' => 25500]);

        // D03.08: Product B does NOT have toppingA assigned -> rejected on validate-selection
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productB,
            'topping_ids' => [$toppingA->id],
        ])->assertStatus(422);

        // Assign toppingA to productB via D03.08
        $this->postJson('/mgmt/d03/toppings/assign', [
            'source_topping_id' => $toppingA->id,
            'product_ids' => [$productB],
        ])->assertOk();
        $this->assertDatabaseHas('product_toppings', ['product_id' => $productB, 'name' => 'Trân châu trắng', 'price' => 7000]);

        // Add 2 more toppings to Product A to test topping group max_select=2
        $this->postJson('/mgmt/d03/toppings', [
            'topping_group_id' => $topGroup->id,
            'code' => 'THACH_DAO',
            'name' => 'Thạch đào',
            'price' => 6000,
            'max_quantity' => 2,
            'product_ids' => [$productA],
        ])->assertStatus(201);
        $this->postJson('/mgmt/d03/toppings', [
            'topping_group_id' => $topGroup->id,
            'code' => 'KEM_CHEESE',
            'name' => 'Kem cheese',
            'price' => 9000,
            'max_quantity' => 1,
            'product_ids' => [$productA],
        ])->assertStatus(201);

        $allTopA = DB::table('product_toppings')->where('product_id', $productA)->orderBy('id')->pluck('id')->all();

        // D03.09: Exceeding per-topping max_quantity (3 > 2) rejected
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productA,
            'toppings' => [['id' => $toppingA->id, 'quantity' => 3]],
        ])->assertStatus(422);

        // D03.04 + D03.09: Exceeding topping group max_select (3 > 2) rejected
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productA,
            'topping_group_id' => $topGroup->id,
            'topping_ids' => $allTopA,
        ])->assertStatus(422);

        // Valid selection (2 × 7000 = 14000 surcharge; client tampered price ignored!)
        $resp = $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productA,
            'topping_group_id' => $topGroup->id,
            'toppings' => [['id' => $toppingA->id, 'quantity' => 2]],
            'quantity' => 2,
            'unit_price' => 1000, // client tamper attempt
        ])->assertOk();

        $resp->assertJsonPath('unit_price', 54000)
            ->assertJsonPath('line_total', 108000)
            ->assertJsonPath('topping_surcharge', 14000);
    }

    public function test_d03_18_disabling_topping_and_stock_sync_preserves_old_order_snapshots(): void
    {
        $owner = $this->createOwner();
        $productId = $this->createProduct('Trà đào', 35000);
        $jellyIng = $this->createIngredient('Thạch dừa', 'g', 100000, 0);
        $this->actingAs($owner);

        $this->postJson('/mgmt/d03/toppings', [
            'code' => 'THACH_DUA',
            'name' => 'Thạch dừa',
            'price' => 8000,
            'max_quantity' => 3,
            'ingredient_id' => $jellyIng,
            'quantity_decimal' => '30',
            'product_ids' => [$productId],
        ])->assertStatus(201);

        $topping = DB::table('product_toppings')->where('product_id', $productId)->first();

        // Simulate existing order item snapshot
        $orderId = DB::table('orders')->insertGetId(['channel' => 'takeaway', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        $batchId = DB::table('order_batches')->insertGetId(['order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(32), 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Trà đào',
            'unit_price' => 43000,
            'quantity' => 1,
            'line_total' => 43000,
            'topping_ids' => json_encode([$topping->id]),
            'toppings_snapshot' => json_encode([['name' => 'Thạch dừa', 'price' => 8000]]),
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D03.02/D03.18: No hard-delete route exists for toppings
        $this->deleteJson('/mgmt/d03/toppings/'.$topping->id)->assertStatus(405);

        // D03.06: Update topping info with effective_at & verify full audit log
        $effectiveAt = now()->addHour()->toDateTimeString();
        $this->postJson('/mgmt/d03/toppings/'.$topping->id, [
            'price' => 10000,
            'effective_at' => $effectiveAt,
            'reason' => 'Tăng giá topping',
        ])->assertOk();

        $toppingAudit = DB::table('audit_logs')
            ->where('action', 'd03.topping.updated')
            ->where('subject_type', 'product_topping')
            ->where('subject_id', $topping->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($toppingAudit);
        $this->assertSame('Tăng giá topping', $toppingAudit->reason);
        $toppingAuditDetails = json_decode((string) $toppingAudit->details, true);
        $this->assertSame($effectiveAt, $toppingAuditDetails['effective_at'] ?? null);
        $this->assertSame(8000, (int) ($toppingAuditDetails['changes']['price']['from'] ?? 0));
        $this->assertSame(10000, (int) ($toppingAuditDetails['changes']['price']['to'] ?? 0));

        // D03.18: Manual disable -> outbox published, new orders rejected, old order_item snapshot intact!
        $this->postJson('/mgmt/d03/toppings/'.$topping->id.'/availability', [
            'available' => false,
            'reason' => 'Hết hàng tại quầy',
        ])->assertOk();

        $this->assertDatabaseHas('product_toppings', ['id' => $topping->id, 'available' => 0]);
        $this->assertDatabaseHas('outbox_events', ['event_type' => 'topping.availability_changed', 'aggregate_id' => $topping->id]);
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'topping_ids' => [$topping->id],
        ])->assertStatus(422);

        $oldItem = DB::table('order_items')->find($itemId);
        $this->assertSame([['name' => 'Thạch dừa', 'price' => 8000]], json_decode($oldItem->toppings_snapshot, true));
        $this->assertSame(43000, (int) $oldItem->unit_price);
        $this->assertSame(43000, (int) $oldItem->line_total);

        // Re-enable manually, then drop available stock below 30g (reserved_milli = 80g => available = 20g < 30g)
        $this->postJson('/mgmt/d03/toppings/'.$topping->id.'/availability', ['available' => true])->assertOk();
        DB::table('ingredients')->where('id', $jellyIng)->update(['reserved_milli' => 80000]);

        $syncKey = (string) Str::uuid();
        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => true, 'request_key' => $syncKey])
            ->assertOk()
            ->assertJsonPath('disabled.0', $topping->id);
        // Idempotent replay with same request_key does not create duplicate sync audit log
        $syncAuditCount = DB::table('audit_logs')->where('action', 'd03.topping.stock_synced')->count();
        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => true, 'request_key' => $syncKey])
            ->assertOk()
            ->assertJsonPath('disabled.0', $topping->id);
        $this->assertSame($syncAuditCount, DB::table('audit_logs')->where('action', 'd03.topping.stock_synced')->count());
        // Same request_key with different payload returns 409 conflict
        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => false, 'request_key' => $syncKey])
            ->assertStatus(409);
        $this->assertDatabaseHas('product_toppings', ['id' => $topping->id, 'available' => 0]);

        // Replenish stock and sync with auto_enable=1
        DB::table('ingredients')->where('id', $jellyIng)->update(['reserved_milli' => 0, 'stock_milli' => 200000]);
        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => true, 'request_key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('enabled.0', $topping->id);
        $this->assertDatabaseHas('product_toppings', ['id' => $topping->id, 'available' => 1]);

        // Inactive ingredient disables topping even with high stock_milli, and stays disabled until active=true
        DB::table('ingredients')->where('id', $jellyIng)->update(['active' => false]);
        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => true, 'request_key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('disabled.0', $topping->id);
        $this->assertDatabaseHas('product_toppings', ['id' => $topping->id, 'available' => 0]);

        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => true, 'request_key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('enabled', []);
        $this->assertDatabaseHas('product_toppings', ['id' => $topping->id, 'available' => 0]);

        DB::table('ingredients')->where('id', $jellyIng)->update(['active' => true]);
        $this->postJson('/mgmt/d03/toppings/sync-stock', ['auto_enable' => true, 'request_key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('enabled.0', $topping->id);
        $this->assertDatabaseHas('product_toppings', ['id' => $topping->id, 'available' => 1]);
    }

    public function test_d03_10_to_d03_17_option_groups_required_min_max_defaults_price_delta_and_bom_link(): void
    {
        $owner = $this->createOwner();
        $productId = $this->createProduct('Latte', 45000);
        $oatMilk = $this->createIngredient('Sữa yến mạch', 'ml', 500000);
        $this->actingAs($owner);

        // D03.10..D03.12: Standard seeded groups exist (Nhiệt độ, Đường, Đá)
        $sugarId = (int) DB::table('option_groups')->where('name', 'Đường')->value('id');
        $iceId = (int) DB::table('option_groups')->where('name', 'Đá')->value('id');
        $tempId = (int) DB::table('option_groups')->where('name', 'Nhiệt độ')->value('id');
        $this->assertGreaterThan(0, $sugarId);
        $this->assertGreaterThan(0, $iceId);
        $this->assertGreaterThan(0, $tempId);

        // D03.13 + D03.14 + D03.15 + D03.16 + D03.17: Custom group "Loại sữa & Shot" with required=true, min=1, max=2, price_delta & ingredient link
        $this->postJson('/mgmt/d03/option-groups', [
            'code' => 'OPT_MILK_SHOT',
            'name' => 'Loại sữa & Shot',
            'required' => true,
            'min_select' => 1,
            'max_select' => 2,
            'values' => [
                ['name' => 'Sữa tươi chuẩn', 'price_delta' => 0, 'is_default' => true],
                ['name' => 'Sữa yến mạch', 'price_delta' => 12000, 'ingredient_id' => $oatMilk, 'quantity_decimal' => '150.5'],
                ['name' => 'Thêm 1 shot Espresso', 'price_delta' => 10000],
            ],
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(201);

        $customGroup = DB::table('option_groups')->where('code', 'OPT_MILK_SHOT')->first();
        $stdMilk = DB::table('option_values')->where('option_group_id', $customGroup->id)->where('name', 'Sữa tươi chuẩn')->first();
        $oatVal = DB::table('option_values')->where('option_group_id', $customGroup->id)->where('name', 'Sữa yến mạch')->first();
        $shotVal = DB::table('option_values')->where('option_group_id', $customGroup->id)->where('name', 'Thêm 1 shot Espresso')->first();

        $this->assertSame(12000, (int) $oatVal->price_delta);
        $this->assertSame($oatMilk, (int) $oatVal->ingredient_id);
        $this->assertSame(150500, (int) $oatVal->quantity_milli);

        // D03.15: Trying to set 3 defaults when max_select=2 is rejected (422)
        $this->postJson('/mgmt/d03/option-groups/'.$customGroup->id.'/defaults', [
            'default_value_ids' => [$stdMilk->id, $oatVal->id, $shotVal->id],
        ])->assertStatus(422);

        // Setting 0 defaults when required=true, min=1 is rejected (422)
        $this->postJson('/mgmt/d03/option-groups/'.$customGroup->id.'/defaults', [
            'default_value_ids' => [],
        ])->assertStatus(422);

        // Setting 1 valid default within [min=1, max=2] succeeds
        $this->postJson('/mgmt/d03/option-groups/'.$customGroup->id.'/defaults', [
            'default_value_ids' => [$oatVal->id],
        ])->assertOk();
        $this->assertDatabaseHas('option_values', ['id' => $oatVal->id, 'is_default' => 1]);
        $this->assertDatabaseHas('option_values', ['id' => $stdMilk->id, 'is_default' => 0]);

        // Assign Sugar + Custom group to product
        $this->postJson('/mgmt/d03/option-groups/assign', [
            'assignments' => [$productId => [$sugarId, $customGroup->id]],
        ])->assertOk();

        // Selection exceeding max_select (3 > 2) is rejected
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'option_value_ids' => [$stdMilk->id, $oatVal->id, $shotVal->id],
        ])->assertStatus(422);

        // Choosing 2 options within max_select=2 succeeds via ModifierValidationService
        $multiRes = $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'option_value_ids' => [$oatVal->id, $shotVal->id],
            'quantity' => 1,
        ])->assertOk();
        $multiRes->assertJsonPath('unit_price', 67000)
            ->assertJsonPath('option_surcharge', 22000);

        // Omitting option_value_ids applies defaults: Đường -> 100% đường (0), Loại sữa & Shot -> Sữa yến mạch (+12000, 150.5ml)
        $defaultRes = $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'quantity' => 2,
        ])->assertOk();

        $defaultRes->assertJsonPath('unit_price', 57000)
            ->assertJsonPath('line_total', 114000)
            ->assertJsonPath('option_surcharge', 12000)
            ->assertJsonPath('bom_preview.0.ingredient_id', $oatMilk)
            ->assertJsonPath('bom_preview.0.quantity_milli', 301000);

        // Verify integration with Shared MoneyService & InventoryService
        $priced = MoneyService::priceLines([
            ['product_id' => $productId, 'quantity' => 1, 'option_value_ids' => [$oatVal->id]],
        ]);
        $this->assertSame(57000, $priced[0]['unit_price']);

        $reqs = InventoryService::requirementsForItem((object) [
            'product_id' => $productId,
            'product_size_id' => null,
            'topping_ids' => '[]',
            'option_value_ids' => json_encode([$oatVal->id]),
            'quantity' => 2,
        ]);
        $this->assertSame([$oatMilk => 301000], $reqs);
    }

    public function test_index_view_renders_populated_sizes_toppings_options_and_price_histories(): void
    {
        $owner = $this->createOwner();
        $productId = $this->createProduct('Cà phê Muối', 42000);
        $milkId = $this->createIngredient('Kem béo', 'ml', 200000);
        $this->actingAs($owner);

        $this->post('/mgmt/d03/products/'.$productId.'/sizes', [
            'name' => 'L',
            'pricing_mode' => 'fixed',
            'price' => 49000,
            'sort_order' => 1,
        ])->assertRedirect();

        $this->post('/mgmt/d03/topping-groups', [
            'code' => 'TOP_KEM',
            'name' => 'Nhóm Kem',
            'min_select' => 0,
            'max_select' => 2,
        ])->assertRedirect();

        $group = DB::table('option_groups')->where('code', 'TOP_KEM')->first();
        $this->post('/mgmt/d03/toppings', [
            'topping_group_id' => $group->id,
            'code' => 'KEM_MUOI',
            'name' => 'Kem muối biển',
            'price' => 8000,
            'max_quantity' => 2,
            'ingredient_id' => $milkId,
            'quantity_decimal' => '30.000',
            'product_ids' => [$productId],
        ])->assertRedirect();

        $this->get('/mgmt/d03')
            ->assertOk()
            ->assertSee('Cà phê Muối')
            ->assertSee('Kem muối biển')
            ->assertSee('Nhóm Kem')
            ->assertSee('30.000 ml')
            ->assertSee('Nhiệt độ')
            ->assertSee('Đường')
            ->assertSee('Đá');
    }

    public function test_d03_option_value_updates_topping_group_updates_and_topping_recipe_endpoint(): void
    {
        $owner = $this->createOwner();
        $productId = $this->createProduct('Trà xanh', 38000);
        $syrupId = $this->createIngredient('Syrup đường mía', 'ml', 300000);
        $jellyId = $this->createIngredient('Thạch nha đam', 'g', 150000);
        $this->actingAs($owner);

        // Update topping group bounds
        $this->postJson('/mgmt/d03/topping-groups', [
            'code' => 'THACH',
            'name' => 'Nhóm Thạch',
            'min_select' => 0,
            'max_select' => 2,
        ])->assertStatus(201);
        $topGroupId = (int) DB::table('option_groups')->where('code', 'TOP_THACH')->value('id');
        $this->postJson('/mgmt/d03/topping-groups/'.$topGroupId, [
            'name' => 'Nhóm Thạch Cao Cấp',
            'required' => true,
            'min_select' => 1,
            'max_select' => 3,
        ])->assertOk();
        $this->assertDatabaseHas('option_groups', ['id' => $topGroupId, 'name' => 'Nhóm Thạch Cao Cấp', 'required' => 1, 'min_select' => 1, 'max_select' => 3]);

        // Create topping without recipe, then attach recipe via endpoint
        $this->postJson('/mgmt/d03/toppings', [
            'topping_group_id' => $topGroupId,
            'code' => 'NHA_DAM',
            'name' => 'Thạch nha đam',
            'price' => 6000,
            'product_ids' => [$productId],
        ])->assertStatus(201);
        $toppingId = (int) DB::table('product_toppings')->where('product_id', $productId)->value('id');
        $this->postJson('/mgmt/d03/toppings/'.$toppingId.'/recipe', [
            'ingredient_id' => $jellyId,
            'quantity_decimal' => '20.250',
        ])->assertOk();
        $this->assertDatabaseHas('topping_recipes', ['product_topping_id' => $toppingId, 'ingredient_id' => $jellyId, 'quantity_milli' => 20250]);

        // Update option group (Đường) & add value with price_delta + ingredient delta, test default/toggle rules
        $sugarId = (int) DB::table('option_groups')->where('name', 'Đường')->value('id');
        $this->postJson('/mgmt/d03/option-groups/'.$sugarId, [
            'code' => 'OPT_SUGAR',
            'required' => true,
            'min_select' => 1,
            'max_select' => 1,
        ])->assertOk();

        $this->postJson('/mgmt/d03/option-groups/'.$sugarId.'/values', [
            'name' => 'Thêm 120% đường',
            'price_delta' => 3000,
            'ingredient_id' => $syrupId,
            'quantity_decimal' => '15.500',
        ])->assertStatus(201);

        $extraSugar = DB::table('option_values')->where('option_group_id', $sugarId)->where('name', 'Thêm 120% đường')->first();
        $this->assertSame(3000, (int) $extraSugar->price_delta);
        $this->assertSame(15500, (int) $extraSugar->quantity_milli);

        // Cannot disable current default
        $defaultSugar = DB::table('option_values')->where('option_group_id', $sugarId)->where('is_default', true)->first();
        $this->postJson('/mgmt/d03/option-values/'.$defaultSugar->id, ['action' => 'toggle'])->assertStatus(409);

        // Switch default to extraSugar, then disable old default
        $this->postJson('/mgmt/d03/option-values/'.$extraSugar->id, ['action' => 'default'])->assertOk();
        $this->assertDatabaseHas('option_values', ['id' => $extraSugar->id, 'is_default' => 1]);
        $this->postJson('/mgmt/d03/option-values/'.$defaultSugar->id, ['action' => 'toggle'])->assertOk();
        $this->assertDatabaseHas('option_values', ['id' => $defaultSugar->id, 'available' => 0]);

        // Update extraSugar price_delta and ingredient delta
        $this->postJson('/mgmt/d03/option-values/'.$extraSugar->id, [
            'price_delta' => 5000,
            'ingredient_id' => $syrupId,
            'quantity_decimal' => '20',
        ])->assertOk();
        $this->assertDatabaseHas('option_values', ['id' => $extraSugar->id, 'price_delta' => 5000, 'quantity_milli' => 20000]);
    }

    public function test_d03_14_to_d03_17_edge_cases_required_min_max_float_rejection_and_bom_precision(): void
    {
        $owner = $this->createOwner();
        $productId = $this->createProduct('Matcha Latte', 48000);
        $milkIng = $this->createIngredient('Sữa tươi', 'ml', 500000);
        $this->actingAs($owner);

        // D03.14: Required group with min_select=0 must be rejected (422)
        $this->postJson('/mgmt/d03/option-groups', [
            'code' => 'OPT_BAD_REQ',
            'name' => 'Nhóm lỗi bắt buộc',
            'required' => true,
            'min_select' => 0,
            'max_select' => 1,
            'values' => ['A', 'B'],
        ])->assertStatus(422);

        // D03.15: Explicit 1 default when min_select=2 must be rejected (422)
        $this->postJson('/mgmt/d03/option-groups', [
            'code' => 'OPT_BAD_DEF',
            'name' => 'Nhóm lỗi mặc định',
            'required' => true,
            'min_select' => 2,
            'max_select' => 3,
            'values' => [
                ['name' => 'Opt 1', 'is_default' => true],
                ['name' => 'Opt 2', 'is_default' => false],
                ['name' => 'Opt 3', 'is_default' => false],
            ],
        ])->assertStatus(422);

        // D03.16: Float price_delta in option group creation must be rejected (422)
        $this->postJson('/mgmt/d03/option-groups', [
            'code' => 'OPT_FLOAT_PRICE',
            'name' => 'Nhóm lỗi float',
            'required' => true,
            'min_select' => 1,
            'max_select' => 1,
            'values' => [
                ['name' => 'Opt Float', 'price_delta' => 5000.5, 'is_default' => true],
            ],
        ])->assertStatus(422);

        // D03.14 + D03.15: String textarea values with min_select=2 auto-fills 2 defaults within [min=2, max=3]
        $this->postJson('/mgmt/d03/option-groups', [
            'code' => 'OPT_MIXINS',
            'name' => 'Hương vị thêm',
            'required' => true,
            'min_select' => 2,
            'max_select' => 3,
            'values' => "Vani\nCaramel\nHạt dẻ\nQuế",
        ])->assertStatus(201);

        $mixinGroup = DB::table('option_groups')->where('code', 'OPT_MIXINS')->first();
        $mixinVals = DB::table('option_values')->where('option_group_id', $mixinGroup->id)->orderBy('id')->get();
        $this->assertSame(2, $mixinVals->filter(fn ($v) => (bool) $v->is_default)->count());

        // Add priced option value & test float price_delta rejection on storeOptionValue
        $this->postJson('/mgmt/d03/option-groups/'.$mixinGroup->id.'/values', [
            'name' => 'Sốt socola',
            'price_delta' => 7500.25,
        ])->assertStatus(422);

        $this->postJson('/mgmt/d03/option-groups/'.$mixinGroup->id.'/values', [
            'name' => 'Sốt socola',
            'price_delta' => 7000,
        ])->assertStatus(201);
        $chocoVal = DB::table('option_values')->where('option_group_id', $mixinGroup->id)->where('name', 'Sốt socola')->first();

        // D03.10..D03.12 + D03.14: Assign Đường, Đá, Nhiệt độ + Mixin group to product
        $sugarId = (int) DB::table('option_groups')->where('name', 'Đường')->value('id');
        $iceId = (int) DB::table('option_groups')->where('name', 'Đá')->value('id');
        $tempId = (int) DB::table('option_groups')->where('name', 'Nhiệt độ')->value('id');

        $this->postJson('/mgmt/d03/option-groups/assign', [
            'assignments' => [$productId => [$tempId, $sugarId, $iceId, $mixinGroup->id]],
        ])->assertOk();

        // Choosing fewer than min_select (1 < 2) for Mixin group is rejected (422)
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'option_value_ids' => [$mixinVals[0]->id],
        ])->assertStatus(422);

        // Choosing more than max_select (4 > 3) for Mixin group is rejected (422)
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'option_value_ids' => [$mixinVals[0]->id, $mixinVals[1]->id, $mixinVals[2]->id, $chocoVal->id],
        ])->assertStatus(422);

        // Choosing valid 2 options including Sốt socola (+7000) ignores tampered client price_delta/unit_price
        $validResp = $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'option_value_ids' => [$mixinVals[0]->id, $chocoVal->id],
            'quantity' => 2,
            'price_delta' => 0,
            'unit_price' => 1000,
            'line_total' => 1000,
        ])->assertOk();

        $validResp->assertJsonPath('unit_price', 55000)
            ->assertJsonPath('line_total', 110000)
            ->assertJsonPath('option_surcharge', 7000);

        // D03.17: Reject >3 decimal places on topping recipe & option value BOM delta
        $this->postJson('/mgmt/d03/toppings', [
            'code' => 'TP_MILK_FOAM',
            'name' => 'Milk foam',
            'price' => 9000,
            'ingredient_id' => $milkIng,
            'quantity_decimal' => '25.1234',
            'product_ids' => [$productId],
        ])->assertStatus(422);

        $this->postJson('/mgmt/d03/toppings', [
            'code' => 'TP_MILK_FOAM',
            'name' => 'Milk foam',
            'price' => 9000,
            'max_quantity' => 2,
            'product_ids' => [$productId],
        ])->assertStatus(201);
        $foamId = (int) DB::table('product_toppings')->where('product_id', $productId)->where('code', 'TP_MILK_FOAM')->value('id');

        // Float topping quantity rejected (422)
        $this->postJson('/mgmt/d03/validate-selection', [
            'product_id' => $productId,
            'toppings' => [['id' => $foamId, 'quantity' => 1.5]],
        ])->assertStatus(422);

        $this->postJson('/mgmt/d03/toppings/'.$foamId.'/recipe', [
            'ingredient_id' => $milkIng,
            'quantity_decimal' => '25.1234',
        ])->assertStatus(422);

        // Negative BOM delta on option value (e.g. "Ít sữa" -10.500 ml) stored via decimalToMilli & clamped >= 0 in InventoryService
        $this->postJson('/mgmt/d03/option-groups/'.$mixinGroup->id.'/values', [
            'name' => 'Giảm sữa',
            'price_delta' => 0,
            'ingredient_id' => $milkIng,
            'quantity_decimal' => '-10.500',
        ])->assertStatus(201);
        $lessMilk = DB::table('option_values')->where('option_group_id', $mixinGroup->id)->where('name', 'Giảm sữa')->first();
        $this->assertSame(-10500, (int) $lessMilk->quantity_milli);
        $this->assertSame('-10.500', InventoryService::milliToDecimal((int) $lessMilk->quantity_milli));

        // Base product recipe 50ml + negative delta -10.5ml = 39.5ml (39500 milli)
        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $milkIng,
            'quantity_milli' => 50000,
            'takeaway' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reqs = InventoryService::requirementsForItem((object) [
            'product_id' => $productId,
            'product_size_id' => null,
            'topping_ids' => '[]',
            'option_value_ids' => json_encode([$lessMilk->id]),
            'quantity' => 1,
        ]);
        $this->assertSame([$milkIng => 39500], $reqs);
    }
}
