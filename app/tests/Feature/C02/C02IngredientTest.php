<?php

namespace Tests\Feature\C02;

use App\Domains\Shared\InventoryService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class C02IngredientTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = 'owner'): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    public function test_rbac_blocks_waiter_and_cashier_with_403_and_allows_owner_manager_warehouse(): void
    {
        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'CF-01',
            'name' => 'Cà phê Robusta',
            'unit' => 'g',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['waiter', 'cashier', 'barista'] as $blockedRole) {
            $user = $this->createUser($blockedRole);
            $this->actingAs($user)->get('/ops/c02')->assertStatus(403);
            $this->actingAs($user)->postJson('/ops/c02/ingredients', [
                'name' => 'Test '.$blockedRole,
                'unit' => 'g',
            ])->assertStatus(403);
            $this->actingAs($user)->putJson('/ops/c02/ingredients/'.$ingredientId, [
                'name' => 'Updated '.$blockedRole,
                'unit' => 'g',
            ])->assertStatus(403);
            $this->actingAs($user)->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
                'quantity' => '1',
                'unit_choice' => 'base',
                'total_cost' => 10000,
                'idempotency_key' => (string) Str::uuid(),
            ])->assertStatus(403);
        }

        // Accountant can view costs but cannot mutate
        $accountant = $this->createUser('accountant');
        $this->actingAs($accountant)->get('/ops/c02')->assertOk();
        $this->actingAs($accountant)->postJson('/ops/c02/ingredients', [
            'name' => 'Blocked Accountant',
            'unit' => 'g',
        ])->assertStatus(403);

        // Manager and warehouse can view and create
        foreach (['warehouse', 'manager', 'owner'] as $allowedRole) {
            $user = $this->createUser($allowedRole);
            $this->actingAs($user)->get('/ops/c02')->assertOk();
            $this->actingAs($user)->postJson('/ops/c02/ingredients', [
                'code' => 'CODE-'.strtoupper($allowedRole),
                'name' => 'Nguyên liệu '.$allowedRole,
                'unit' => 'g',
                'low_stock' => '100',
            ])->assertCreated();
        }
    }

    public function test_c02_01_category_crud_syncs_ingredients_and_blocks_deleting_in_use_category(): void
    {
        $warehouse = $this->createUser('warehouse');
        $this->actingAs($warehouse);

        $this->postJson('/ops/c02/categories', [
            'code' => 'caphe',
            'name' => 'Cà phê hạt',
            'description' => 'Các loại hạt rang xay',
        ])->assertCreated()->assertJsonPath('category.code', 'CAPHE');

        $this->postJson('/ops/c02/ingredients', [
            'code' => 'CF-ARA',
            'name' => 'Arabica Cầu Đất',
            'category' => 'Cà phê hạt',
            'unit' => 'g',
        ])->assertCreated();

        // Cannot delete while in use
        $this->deleteJson('/ops/c02/categories/CAPHE')->assertStatus(409);

        // Renaming category updates linked ingredients
        $this->putJson('/ops/c02/categories/CAPHE', [
            'code' => 'CAPHE',
            'name' => 'Cà phê đặc sản',
            'description' => 'Cập nhật mô tả',
        ])->assertOk();

        $this->assertDatabaseHas('ingredients', [
            'code' => 'CF-ARA',
            'category' => 'Cà phê đặc sản',
        ]);

        // Unused category can be deleted
        $this->postJson('/ops/c02/categories', [
            'code' => 'UNUSED',
            'name' => 'Nhóm trống',
        ])->assertCreated();
        $this->deleteJson('/ops/c02/categories/UNUSED')->assertOk();
    }

    private function fakePng(string $name = 'sample.png'): UploadedFile
    {
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        return UploadedFile::fake()->createWithContent($name, $pngBytes);
    }

    public function test_c02_02_05_06_07_08_create_ingredient_code_uniqueness_image_and_unit_conversion_guards(): void
    {
        Storage::fake('public');
        $owner = $this->createUser('owner');
        $this->actingAs($owner);

        // Reject mass <-> volume conversion (g <-> ml)
        $this->postJson('/ops/c02/ingredients', [
            'code' => 'BAD-UNIT',
            'name' => 'Sữa đặc lỗi đơn vị',
            'unit' => 'g',
            'purchase_unit' => 'ml',
            'purchase_factor' => '1000',
        ])->assertStatus(422);

        // Create ingredient with image, unique code, packaging & storage metadata
        $image = $this->fakePng('arabica.png');
        $response = $this->post('/ops/c02/ingredients', [
            'code' => 'cf-001',
            'name' => 'Hạt Arabica',
            'category' => 'Cà phê',
            'unit' => 'g',
            'purchase_unit' => 'kg',
            'purchase_factor' => '1000',
            'low_stock' => '500',
            'max_stock' => '10000',
            'storage_location' => 'Kho chính / Kệ A1',
            'storage_condition' => 'Khô ráo < 25°C',
            'shelf_life_days' => 180,
            'is_packaging' => false,
            'is_semi_finished' => false,
            'image' => $image,
        ]);
        $response->assertRedirect();

        $ing = DB::table('ingredients')->where('code', 'CF-001')->first();
        $this->assertNotNull($ing);
        $this->assertSame('Hạt Arabica', $ing->name);
        $this->assertSame(500000, (int) $ing->low_stock_milli);
        $this->assertSame(10000000, (int) $ing->max_stock_milli);
        $this->assertNotNull($ing->image_path);
        Storage::disk('public')->assertExists(substr($ing->image_path, strlen('storage/')));

        // Duplicate code (case-insensitive) rejected
        $this->postJson('/ops/c02/ingredients', [
            'code' => 'CF-001',
            'name' => 'Hạt khác',
            'unit' => 'g',
        ])->assertStatus(422);

        // Replace image via dedicated endpoint
        $newImage = $this->fakePng('arabica2.png');
        $this->postJson('/ops/c02/ingredients/'.$ing->id.'/image', [
            'image' => $newImage,
        ])->assertOk();
        $updated = DB::table('ingredients')->find($ing->id);
        $this->assertNotSame($ing->image_path, $updated->image_path);
        Storage::disk('public')->assertMissing(substr($ing->image_path, strlen('storage/')));
        Storage::disk('public')->assertExists(substr($updated->image_path, strlen('storage/')));
    }

    public function test_c02_09_opening_stock_is_idempotent_and_only_allowed_once(): void
    {
        $warehouse = $this->createUser('warehouse');
        $this->actingAs($warehouse);

        $ingId = DB::table('ingredients')->insertGetId([
            'code' => 'SUA-01',
            'name' => 'Sữa tươi thanh trùng',
            'unit' => 'ml',
            'low_stock_milli' => 1000000,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $key = (string) Str::uuid();
        $payload = [
            'quantity' => '5.500',
            'total_cost' => 165000,
            'lot_code' => 'TON-SUA-01',
            'expires_on' => now()->addDays(10)->toDateString(),
            'idempotency_key' => $key,
        ];

        // First call creates opening movement + lot
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/opening-stock', $payload)
            ->assertOk()
            ->assertJsonPath('stock_milli', 5500)
            ->assertJsonPath('_replayed', false);

        // Replay with same key & same payload returns stored response without duplicate movement
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/opening-stock', $payload)
            ->assertOk()
            ->assertJsonPath('_replayed', true);

        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingId,
            'type' => 'opening',
            'change_milli' => 5500,
        ]);
        $this->assertDatabaseHas('stock_lots', [
            'ingredient_id' => $ingId,
            'code' => 'TON-SUA-01',
            'quantity_milli' => 5500,
        ]);

        // Same key with different payload -> 409 conflict
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/opening-stock', [
            'quantity' => '6.000',
            'total_cost' => 180000,
            'idempotency_key' => $key,
        ])->assertStatus(409);

        // Different key after opening already set -> 409 conflict
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/opening-stock', [
            'quantity' => '1.000',
            'total_cost' => 30000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);
    }

    public function test_c02_12_13_purchase_unit_conversion_moving_average_and_idempotency(): void
    {
        // SRS §2: manager sees cost only when granted ("Mặc định không") -> grant inventory.cost_view explicitly.
        DB::table('role_permissions')->insert([
            'role' => 'manager', 'permission' => 'inventory.cost_view', 'allowed' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manager = $this->createUser('manager');
        $this->actingAs($manager);

        // Base unit: g, purchase unit: kg (1 kg = 1000 g)
        $ingId = DB::table('ingredients')->insertGetId([
            'code' => 'CF-HAT',
            'name' => 'Cà phê hạt rang',
            'unit' => 'g',
            'purchase_unit' => 'kg',
            'purchase_factor' => '1000.000',
            'low_stock_milli' => 500000,
            'max_stock_milli' => 5000000, // max 5000 g
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Purchase 2 kg = 2000 g for 500,000 VND -> avg_cost = 250.0000 VND/g
        $key1 = (string) Str::uuid();
        $buy1 = [
            'quantity' => '2',
            'unit_choice' => 'purchase',
            'total_cost' => 500000,
            'lot_code' => 'LO-CF-01',
            'expires_on' => now()->addDays(60)->toDateString(),
            'note' => 'NCC A',
            'idempotency_key' => $key1,
        ];

        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', $buy1)
            ->assertOk()
            ->assertJsonPath('quantity_milli', 2000000)
            ->assertJsonPath('stock_milli', 2000000)
            ->assertJsonPath('stock_decimal', '2000.000')
            ->assertJsonPath('avg_cost', '250.0000');

        // Idempotent replay
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', $buy1)
            ->assertOk()
            ->assertJsonPath('_replayed', true);
        $this->assertDatabaseCount('stock_movements', 1);

        // Purchase 1 kg = 1000 g for 310,000 VND -> moving avg = (500000 + 310000) / 3000 = 270.0000 VND/g
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', [
            'quantity' => '1',
            'unit_choice' => 'purchase',
            'total_cost' => 310000,
            'lot_code' => 'LO-CF-02',
            'expires_on' => now()->addDays(90)->toDateString(),
            'note' => 'NCC B',
            'idempotency_key' => (string) Str::uuid(),
        ])
            ->assertOk()
            ->assertJsonPath('stock_milli', 3000000)
            ->assertJsonPath('stock_decimal', '3000.000')
            ->assertJsonPath('avg_cost', '270.0000');

        // Both purchase prices are preserved in history (never overwritten)
        $movements = DB::table('stock_movements')->where('ingredient_id', $ingId)->orderBy('id')->get();
        $this->assertCount(2, $movements);
        $this->assertSame(0, bccomp((string) $movements[0]->unit_cost, '250.0000', 4));
        $this->assertSame(0, bccomp((string) $movements[1]->unit_cost, '310.0000', 4));

        // Exceeding max_stock_milli (3000 + 3000 = 6000 > 5000) is blocked 409
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', [
            'quantity' => '3',
            'unit_choice' => 'purchase',
            'total_cost' => 800000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Owner/manager override with allow_over_max + note succeeds
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', [
            'quantity' => '3',
            'unit_choice' => 'purchase',
            'total_cost' => 810000,
            'allow_over_max' => true,
            'note' => 'Nhập dự trữ dịp lễ',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('stock_milli', 6000000);

        // Expired lot rejected 422
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', [
            'quantity' => '1',
            'unit_choice' => 'purchase',
            'total_cost' => 250000,
            'expires_on' => now()->subDay()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);
    }

    public function test_c02_03_04_cannot_change_base_unit_after_movements_and_deactivation_warns_recipes_preserving_history(): void
    {
        $owner = $this->createUser('owner');
        $this->actingAs($owner);

        // Create ingredient without movements: unit change IS allowed
        $ingId = DB::table('ingredients')->insertGetId([
            'code' => 'TRA-01',
            'name' => 'Trà Ô long',
            'unit' => 'g',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson('/ops/c02/ingredients/'.$ingId, [
            'code' => 'TRA-01',
            'name' => 'Trà Ô long',
            'unit' => 'kg',
        ])->assertOk();
        $this->assertDatabaseHas('ingredients', ['id' => $ingId, 'unit' => 'kg']);

        // Change back to g, then record opening stock movement
        $this->putJson('/ops/c02/ingredients/'.$ingId, [
            'code' => 'TRA-01',
            'name' => 'Trà Ô long',
            'unit' => 'g',
        ])->assertOk();

        $this->postJson('/ops/c02/ingredients/'.$ingId.'/opening-stock', [
            'quantity' => '100',
            'total_cost' => 50000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        // Now changing base unit MUST fail with 409
        $this->putJson('/ops/c02/ingredients/'.$ingId, [
            'code' => 'TRA-01',
            'name' => 'Trà Ô long',
            'unit' => 'ml',
        ])->assertStatus(409);

        // Attach to a product recipe
        $productId = DB::table('products')->insertGetId([
            'name' => 'Trà Ô long kem cheese',
            'category' => 'Trà',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Deactivate ingredient -> warns about dependent recipe, preserves movements & recipes
        $res = $this->postJson('/ops/c02/ingredients/'.$ingId.'/toggle-active', [
            'active' => false,
            'reason' => 'Ngừng nhập dòng trà này',
        ])->assertOk();

        $res->assertJsonPath('ingredient.active', 0);
        $this->assertNotEmpty($res->json('dependent_recipes'));
        $this->assertStringContainsString('Trà Ô long kem cheese', (string) $res->json('warning'));
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $ingId, 'type' => 'opening']);
        $this->assertDatabaseHas('product_recipes', ['ingredient_id' => $ingId, 'product_id' => $productId]);

        // Cannot purchase deactivated ingredient
        $this->postJson('/ops/c02/ingredients/'.$ingId.'/purchase', [
            'quantity' => '10',
            'unit_choice' => 'base',
            'total_cost' => 5000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);
    }

    public function test_c02_10_18_19_20_warehouse_thresholds_packaging_semi_finished_and_filters(): void
    {
        $owner = $this->createUser('owner');
        $this->actingAs($owner);

        $warehouseId = (int) DB::table('warehouses')->value('id');
        $secondWhId = DB::table('warehouses')->insertGetId([
            'code' => 'KHO2',
            'name' => 'Kho quầy bar',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Raw ingredient
        $sugarId = DB::table('ingredients')->insertGetId([
            'code' => 'DUONG-01',
            'name' => 'Đường cát trắng',
            'category' => 'Đường',
            'unit' => 'g',
            'stock_milli' => 2000000,
            'stock_decimal' => '2000.000',
            'avg_cost' => '20.0000',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Packaging item (C02.18)
        $cupId = DB::table('ingredients')->insertGetId([
            'code' => 'LY-500',
            'name' => 'Ly nhựa 500ml',
            'category' => 'Bao bì',
            'unit' => 'cái',
            'stock_milli' => 50000,
            'stock_decimal' => '50.000',
            'low_stock_milli' => 100000,
            'is_packaging' => true,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Semi-finished item (C02.19)
        $syrupId = DB::table('ingredients')->insertGetId([
            'code' => 'SYR-DUONG',
            'name' => 'Nước đường pha chế',
            'category' => 'Bán thành phẩm',
            'unit' => 'ml',
            'is_semi_finished' => true,
            'shelf_life_days' => 14,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Save per-warehouse thresholds (C02.10, C02.11)
        $this->postJson('/ops/c02/ingredients/'.$cupId.'/thresholds', [
            'warehouse_id' => $secondWhId,
            'low_stock' => '200',
            'max_stock' => '2000',
        ])->assertOk()->assertJsonPath('thresholds.low_stock_milli', 200000);

        // Save semi-finished recipe (C02.19)
        $this->postJson('/ops/c02/ingredients/'.$syrupId.'/semi-finished-recipe', [
            'yield_quantity' => '1500',
            'instructions' => 'Đun sôi 1000g đường với 700ml nước lọc.',
            'components' => [
                ['ingredient_id' => $sugarId, 'quantity' => '1000'],
            ],
        ])->assertOk()->assertJsonPath('semi_finished_recipe.yield_milli', 1500000);

        // Self-reference blocked 422
        $this->postJson('/ops/c02/ingredients/'.$syrupId.'/semi-finished-recipe', [
            'yield_quantity' => '1000',
            'components' => [
                ['ingredient_id' => $syrupId, 'quantity' => '500'],
            ],
        ])->assertStatus(422);

        // Search & filter tests (C02.20)
        $this->getJson('/ops/c02?q=LY-500')->assertOk()->assertJsonCount(1, 'ingredients');
        $this->getJson('/ops/c02?type=packaging')->assertOk()->assertJsonCount(1, 'ingredients');
        $this->getJson('/ops/c02?type=semi_finished')->assertOk()->assertJsonCount(1, 'ingredients');
        $this->getJson('/ops/c02?stock_state=low')->assertOk()->assertJsonCount(2, 'ingredients'); // cup (50<100) + syrup (0<=0)

        // Detail page renders cleanly in Vietnamese
        $this->get('/ops/c02/ingredients/'.$syrupId)
            ->assertOk()
            ->assertSee('Nước đường pha chế')
            ->assertSee('Đường cát trắng');

        // Verify warehouse exists & InventoryService milli helper consistency
        $this->assertSame(1500000, InventoryService::decimalToMilli('1500'));
        $this->assertGreaterThan(0, $warehouseId);
    }

    public function test_c02_02_03_06_14_15_16_17_20_auto_code_expiry_storage_remove_image_and_empty_state(): void
    {
        Storage::fake('public');
        $owner = $this->createUser('owner');
        $this->actingAs($owner);

        // Empty state renders "Chưa có dữ liệu"
        $this->get('/ops/c02')->assertOk()->assertSee('Chưa có dữ liệu');

        // Auto-generate code when omitted, no shelf life (non-perishable)
        $this->postJson('/ops/c02/ingredients', [
            'name' => 'Ống hút giấy',
            'category' => 'Bao bì',
            'unit' => 'cái',
            'is_packaging' => true,
            'storage_location' => 'Kho phụ / Kệ B2',
            'storage_condition' => 'Khô ráo, tránh ẩm',
        ])->assertCreated();

        $straw = DB::table('ingredients')->where('name', 'Ống hút giấy')->first();
        $this->assertNotNull($straw);
        $this->assertStringStartsWith('NL-', (string) $straw->code);
        $this->assertNull($straw->shelf_life_days);

        // Purchase non-perishable item without expires_on
        $this->postJson('/ops/c02/ingredients/'.$straw->id.'/purchase', [
            'quantity' => '500',
            'unit_choice' => 'base',
            'total_cost' => 150000,
            'lot_code' => 'LO-ONG-01',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertDatabaseHas('stock_lots', [
            'ingredient_id' => $straw->id,
            'code' => 'LO-ONG-01',
            'expires_on' => null,
        ]);

        // Update storage location & condition without altering old movement
        $movementBefore = DB::table('stock_movements')->where('ingredient_id', $straw->id)->first();
        $this->putJson('/ops/c02/ingredients/'.$straw->id, [
            'code' => $straw->code,
            'name' => 'Ống hút giấy phi 8',
            'unit' => 'cái',
            'storage_location' => 'Kho chính / Kệ C1',
            'storage_condition' => 'Đóng thùng kín',
        ])->assertOk();

        $movementAfter = DB::table('stock_movements')->where('ingredient_id', $straw->id)->first();
        $this->assertSame($movementBefore->reason, $movementAfter->reason);
        $this->assertSame($movementBefore->unit_cost, $movementAfter->unit_cost);

        // Reject invalid non-image file upload (422)
        $badFile = UploadedFile::fake()->create('script.txt', 10, 'text/plain');
        $this->postJson('/ops/c02/ingredients/'.$straw->id.'/image', [
            'image' => $badFile,
        ])->assertStatus(422);

        // Upload & remove image
        $this->postJson('/ops/c02/ingredients/'.$straw->id.'/image', [
            'image' => $this->fakePng('straw.png'),
        ])->assertOk();
        $this->postJson('/ops/c02/ingredients/'.$straw->id.'/image', [
            'remove_image' => true,
        ])->assertOk();
        $this->assertNull(DB::table('ingredients')->where('id', $straw->id)->value('image_path'));

        // Filter by expiry=no_expiry and category
        $this->getJson('/ops/c02?expiry=no_expiry&q='.$straw->code)->assertOk()->assertJsonCount(1, 'ingredients');

        // Auto-expiry calculation from shelf_life_days
        $milkId = DB::table('ingredients')->insertGetId([
            'code' => 'SUA-AUTO',
            'name' => 'Sữa hạt tự động hạn',
            'unit' => 'ml',
            'shelf_life_days' => 10,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->postJson('/ops/c02/ingredients/'.$milkId.'/purchase', [
            'quantity' => '1000',
            'unit_choice' => 'base',
            'total_cost' => 45000,
            'auto_expiry' => true,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();
        $this->assertDatabaseHas('stock_lots', [
            'ingredient_id' => $milkId,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);
    }
}
