<?php

namespace Tests\Feature\C02;

use App\Domains\Operations\Services\C02_Ingredient\IngredientUnitService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * C02 hardening pass (2026-12-06): RBAC 403 on every route, cost visibility, idempotency conflicts, BR-04 audit/no hard delete.
 */
class C02HardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function seedIngredient(array $overrides = []): int
    {
        return DB::table('ingredients')->insertGetId($overrides + [
            'code' => 'CF-HAT',
            'name' => 'Cà phê hạt rang',
            'category' => 'Cà phê',
            'unit' => 'g',
            'purchase_unit' => 'kg',
            'purchase_factor' => '1000.000',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function writeRoutes(int $ingredientId, int $warehouseId): array
    {
        return [
            ['postJson', '/ops/c02/categories', ['code' => 'SUA', 'name' => 'Sữa']],
            ['putJson', '/ops/c02/categories/CAPHE', ['code' => 'CAPHE', 'name' => 'Cà phê mới']],
            ['deleteJson', '/ops/c02/categories/CAPHE', []],
            ['postJson', '/ops/c02/ingredients', ['name' => 'Sữa đặc', 'unit' => 'g']],
            ['putJson', '/ops/c02/ingredients/'.$ingredientId, ['name' => 'Đổi tên', 'unit' => 'g']],
            ['postJson', '/ops/c02/ingredients/'.$ingredientId.'/image', ['remove_image' => true]],
            ['postJson', '/ops/c02/ingredients/'.$ingredientId.'/toggle-active', ['active' => false]],
            ['postJson', '/ops/c02/ingredients/'.$ingredientId.'/opening-stock', ['quantity' => '1', 'total_cost' => 1000, 'idempotency_key' => (string) Str::uuid()]],
            ['postJson', '/ops/c02/ingredients/'.$ingredientId.'/purchase', ['quantity' => '1', 'unit_choice' => 'base', 'total_cost' => 1000, 'idempotency_key' => (string) Str::uuid()]],
            ['postJson', '/ops/c02/ingredients/'.$ingredientId.'/thresholds', ['warehouse_id' => $warehouseId, 'low_stock' => '10']],
            ['postJson', '/ops/c02/ingredients/'.$ingredientId.'/semi-finished-recipe', ['yield_quantity' => '1', 'components' => [['ingredient_id' => $ingredientId, 'quantity' => '1']]]],
        ];
    }

    public function test_roles_without_inventory_permissions_get_403_on_every_read_and_write_route(): void
    {
        $ingredientId = $this->seedIngredient();
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'code' => 'KHO-T', 'name' => 'Kho thử', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('settings')->insert([
            'key' => 'c02.ingredient_categories',
            'value' => json_encode([['code' => 'CAPHE', 'name' => 'Cà phê', 'description' => null]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $snapshot = (array) DB::table('ingredients')->find($ingredientId);

        // Locked-out warehouse role: explicit role_permissions override removes inventory.view / inventory.manage.
        foreach (['inventory.view', 'inventory.manage'] as $permission) {
            DB::table('role_permissions')->insert([
                'role' => 'warehouse', 'permission' => $permission, 'allowed' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach (['waiter', 'barista', 'cashier', 'marketing', 'warehouse'] as $role) {
            $user = $this->createUser($role);
            $this->actingAs($user);

            $this->get('/ops/c02')->assertForbidden();
            $this->getJson('/ops/c02')->assertForbidden();
            $this->getJson('/ops/c02/categories')->assertForbidden();
            $this->get('/ops/c02/ingredients/'.$ingredientId)->assertForbidden();

            foreach ($this->writeRoutes($ingredientId, $warehouseId) as [$method, $uri, $payload]) {
                $this->{$method}($uri, $payload)->assertForbidden();
            }
        }

        // Accountant: may view (inventory.cost_view) but every write is 403.
        $accountant = $this->createUser('accountant');
        $this->actingAs($accountant);
        $this->get('/ops/c02')->assertOk();
        $this->get('/ops/c02/ingredients/'.$ingredientId)->assertOk();
        foreach ($this->writeRoutes($ingredientId, $warehouseId) as [$method, $uri, $payload]) {
            $this->{$method}($uri, $payload)->assertForbidden();
        }

        // Nothing changed.
        $this->assertSame($snapshot, (array) DB::table('ingredients')->find($ingredientId));
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('stock_lots', 0);
    }

    public function test_cost_fields_are_hidden_without_inventory_cost_view_in_html_and_json(): void
    {
        $ingredientId = $this->seedIngredient();
        $semiId = $this->seedIngredient([
            'code' => 'SYR-01',
            'name' => 'Nước đường nấu sẵn',
            'unit' => 'ml',
            'purchase_unit' => null,
            'purchase_factor' => null,
            'is_semi_finished' => true,
        ]);

        // Warehouse keeper (inventory.manage, no inventory.cost_view) records the purchase: 2 kg = 2000 g for 500.000 ₫.
        $warehouse = $this->createUser('warehouse');
        $this->actingAs($warehouse);
        $purchase = $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '2',
            'unit_choice' => 'purchase',
            'total_cost' => 500000,
            'note' => 'NCC An Phú',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('stock_milli', 2000000);
        $this->assertArrayNotHasKey('avg_cost', $purchase->json());
        $this->assertStringNotContainsString('Giá vốn', (string) $purchase->json('message'));

        $this->postJson('/ops/c02/ingredients/'.$semiId.'/semi-finished-recipe', [
            'yield_quantity' => '1000',
            'components' => [['ingredient_id' => $ingredientId, 'quantity' => '500']],
        ])->assertOk();

        // JSON list
        $list = $this->getJson('/ops/c02?q=CF-HAT')->assertOk();
        $this->assertNull($list->json('summary.total_value_vnd'));
        $row = $list->json('ingredients.0');
        $this->assertSame(2000000, (int) $row['stock_milli']);
        $this->assertArrayNotHasKey('avg_cost', $row);
        $this->assertArrayNotHasKey('stock_value_vnd', $row);

        // JSON detail
        $detail = $this->getJson('/ops/c02/ingredients/'.$ingredientId)->assertOk();
        $this->assertArrayNotHasKey('avg_cost', $detail->json('ingredient'));
        $this->assertArrayNotHasKey('unit_cost', $detail->json('movements.0'));
        $this->assertStringNotContainsString('₫', (string) $detail->json('movements.0.reason'));
        $this->assertStringContainsString('NCC An Phú', (string) $detail->json('movements.0.reason'));
        $this->assertArrayNotHasKey('unit_cost', $detail->json('purchaseHistory.0'));

        $semiDetail = $this->getJson('/ops/c02/ingredients/'.$semiId)->assertOk();
        $this->assertArrayNotHasKey('batch_cost_vnd', $semiDetail->json('semiFinishedRecipe'));
        $this->assertArrayNotHasKey('line_cost_vnd', $semiDetail->json('semiFinishedRecipe.components.0'));
        $this->assertArrayNotHasKey('avg_cost', $semiDetail->json('activeIngredientsForSemi.0'));

        // HTML
        $this->get('/ops/c02')->assertOk()
            ->assertSee('Cà phê hạt rang')
            ->assertDontSee('Giá vốn BQ')
            ->assertDontSee('Giá trị tồn kho')
            ->assertDontSee('500.000 ₫');
        $this->get('/ops/c02/ingredients/'.$ingredientId)->assertOk()
            ->assertSee('NCC An Phú')
            ->assertDontSee('Giá vốn bình quân')
            ->assertDontSee('Đơn giá vốn')
            ->assertDontSee('500.000 ₫');
        $this->get('/ops/c02/ingredients/'.$semiId)->assertOk()
            ->assertDontSee('Giá vốn ước tính');

        // Accountant (inventory.cost_view) sees costs.
        $accountant = $this->createUser('accountant');
        $this->actingAs($accountant);
        $costList = $this->getJson('/ops/c02?q=CF-HAT')->assertOk()
            ->assertJsonPath('ingredients.0.stock_value_vnd', 500000)
            ->assertJsonPath('summary.total_value_vnd', 500000);
        $this->assertSame(0, bccomp((string) $costList->json('ingredients.0.avg_cost'), '250', 4));
        $this->get('/ops/c02')->assertOk()->assertSee('Giá vốn BQ')->assertSee('500.000 ₫')->assertSee('250 ₫/g', false);
        $this->get('/ops/c02/ingredients/'.$ingredientId)->assertOk()->assertSee('Giá vốn bình quân')->assertSee('500.000 ₫');
    }

    public function test_purchase_idempotency_replays_once_and_conflicts_on_changed_payload(): void
    {
        $ingredientId = $this->seedIngredient();
        $this->actingAs($this->createUser('manager'));

        $key = (string) Str::uuid();
        $payload = [
            'quantity' => '1.5',
            'unit_choice' => 'purchase',
            'total_cost' => 300000,
            'lot_code' => 'LO-IDEM',
            'request_key' => $key,
        ];

        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', $payload)
            ->assertOk()->assertJsonPath('stock_milli', 1500000)->assertJsonPath('_replayed', false);
        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', $payload)
            ->assertOk()->assertJsonPath('stock_milli', 1500000)->assertJsonPath('_replayed', true);

        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', ['total_cost' => 310000] + $payload)
            ->assertStatus(409);

        // Missing key is rejected (no silent duplicate risk).
        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '1',
            'unit_choice' => 'base',
            'total_cost' => 1000,
        ])->assertStatus(422);

        $this->assertSame(1500000, (int) DB::table('ingredients')->where('id', $ingredientId)->value('stock_milli'));
        $this->assertSame(0, bccomp((string) DB::table('ingredients')->where('id', $ingredientId)->value('stock_decimal'), '1500.000', 3));
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame(1, DB::table('stock_lots')->where('ingredient_id', $ingredientId)->count());
    }

    public function test_br04_ingredient_cannot_be_hard_deleted_changes_are_audited_and_history_survives_deactivation(): void
    {
        $this->actingAs($this->createUser('owner'));

        $ingredientId = (int) $this->postJson('/ops/c02/ingredients', [
            'code' => 'SUA-TUOI',
            'name' => 'Sữa tươi',
            'unit' => 'ml',
            'purchase_unit' => 'lít',
            'purchase_factor' => '1000',
        ])->assertCreated()->json('ingredient.id');

        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '2',
            'unit_choice' => 'purchase',
            'total_cost' => 64000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('stock_milli', 2000000);

        $this->putJson('/ops/c02/ingredients/'.$ingredientId, [
            'code' => 'SUA-TUOI',
            'name' => 'Sữa tươi không đường',
            'unit' => 'ml',
            'purchase_unit' => 'lít',
            'purchase_factor' => '1000',
        ])->assertOk();

        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/toggle-active', ['active' => false, 'reason' => 'Đổi nhà cung cấp'])
            ->assertOk()->assertJsonPath('ingredient.active', 0);

        // No hard-delete endpoint exists for ingredients.
        $this->deleteJson('/ops/c02/ingredients/'.$ingredientId)->assertStatus(405);
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'active' => false]);

        foreach (['ingredient.created', 'stock.purchased', 'ingredient.updated', 'ingredient.deactivated'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'subject_type' => 'ingredient', 'subject_id' => $ingredientId]);
        }

        // Deactivated ingredient still exposes its stock history; it can no longer be used in new semi-finished formulas.
        $this->get('/ops/c02/ingredients/'.$ingredientId)->assertOk()
            ->assertSee('ngừng sử dụng')
            ->assertSee('Nhập 2 lít');
        $this->getJson('/ops/c02?status=inactive')->assertOk()->assertJsonCount(1, 'ingredients');

        $semiId = $this->seedIngredient(['code' => 'KEM-01', 'name' => 'Kem sữa', 'unit' => 'ml', 'purchase_unit' => null, 'purchase_factor' => null, 'is_semi_finished' => true]);
        $this->postJson('/ops/c02/ingredients/'.$semiId.'/semi-finished-recipe', [
            'yield_quantity' => '500',
            'components' => [['ingredient_id' => $ingredientId, 'quantity' => '400']],
        ])->assertStatus(422);

        // A raw (non semi-finished) ingredient cannot carry a production formula.
        $rawId = $this->seedIngredient(['code' => 'DUONG', 'name' => 'Đường', 'purchase_unit' => null, 'purchase_factor' => null]);
        $this->postJson('/ops/c02/ingredients/'.$rawId.'/semi-finished-recipe', [
            'yield_quantity' => '1',
            'components' => [['ingredient_id' => $semiId, 'quantity' => '1']],
        ])->assertStatus(422);
    }

    public function test_quantities_and_costs_use_exact_decimal_strings(): void
    {
        $ingredientId = $this->seedIngredient();
        $this->actingAs($this->createUser('owner'));

        // 0.333 kg = 333 g at 100.000 ₫ -> avg 300.3003 ₫/g, kept as DECIMAL string (no float drift).
        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '0.333',
            'unit_choice' => 'purchase',
            'total_cost' => 100000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('stock_milli', 333000)
            ->assertJsonPath('stock_decimal', '333.000');

        // Quantities with more than 3 decimals are rejected; money must be an integer VND amount.
        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '0.0001',
            'unit_choice' => 'base',
            'total_cost' => 1000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);
        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '1',
            'unit_choice' => 'base',
            'total_cost' => 1000.5,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        // Movement text keeps whole quantities intact (regression: "10 kg" was logged as "1 kg").
        $this->postJson('/ops/c02/ingredients/'.$ingredientId.'/purchase', [
            'quantity' => '10',
            'unit_choice' => 'purchase',
            'total_cost' => 2500000,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('stock_milli', 10333000);
        $latestReason = (string) DB::table('stock_movements')->where('ingredient_id', $ingredientId)->orderByDesc('id')->value('reason');
        $this->assertStringStartsWith('Nhập 10 kg (= ', $latestReason);

        $this->assertSame('1.234,57', IngredientUnitService::formatDecimal('1234.5650'));
        $this->assertSame('250', IngredientUnitService::formatDecimal('250.0000'));
        $this->assertSame('1.000', IngredientUnitService::formatDecimal('1000.000', 3));
        $this->assertSame('0,5', IngredientUnitService::formatDecimal('0.500', 3));
    }
}
