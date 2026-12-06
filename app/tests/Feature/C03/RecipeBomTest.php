<?php

namespace Tests\Feature\C03;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecipeBomTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    private int $coffeeId;

    private int $milkId;

    private int $cupId;

    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function seedCatalog(): void
    {
        $this->productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa đá', 'category' => 'Cà phê', 'price' => 35000, 'available' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->coffeeId = $this->makeIngredient('Cà phê hạt', 'g', 1000000, '200.0000');
        $this->milkId = $this->makeIngredient('Sữa đặc', 'ml', 500000, '100.0000');
        $this->cupId = $this->makeIngredient('Ly nhựa mang đi', 'cái', 100000, '1000.0000');
    }

    private function makeIngredient(string $name, string $unit, int $stockMilli, string $avgCost, bool $semi = false): int
    {
        return DB::table('ingredients')->insertGetId([
            'name' => $name, 'unit' => $unit, 'stock_milli' => $stockMilli, 'reserved_milli' => 0,
            'avg_cost' => $avgCost, 'is_semi_finished' => $semi, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function draft(User $user, array $lines, ?int $sizeId = null, array $extra = []): int
    {
        $response = $this->actingAs($user)->postJson('/ops/c03/products/'.$this->productId.'/drafts', array_merge([
            'request_key' => $this->key(), 'product_size_id' => $sizeId, 'lines' => $lines,
        ], $extra))->assertCreated();

        return (int) $response->json('resource_id');
    }

    private function approve(User $user, int $versionId): void
    {
        $this->actingAs($user)->postJson('/ops/c03/versions/'.$versionId.'/activate', ['request_key' => $this->key()])
            ->assertOk()->assertJsonPath('status', 'active');
    }

    private function versionStatus(int $versionId): string
    {
        return (string) json_decode((string) DB::table('recipe_versions')->where('id', $versionId)->value('payload'), true)['status'];
    }

    public function test_c03_create_draft_validates_positive_quantities_and_activation_is_idempotent(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');

        foreach (['0', '-5', 'abc', '1.2345'] as $bad) {
            $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', [
                'request_key' => $this->key(), 'lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => $bad]],
            ])->assertStatus(422);
        }
        $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', [
            'request_key' => $this->key(), 'lines' => [
                ['ingredient_id' => $this->coffeeId, 'quantity' => '20'],
                ['ingredient_id' => $this->coffeeId, 'quantity' => '10'],
            ],
        ])->assertStatus(422);

        $key = $this->key();
        $payload = ['request_key' => $key, 'lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '20'], ['ingredient_id' => $this->milkId, 'quantity' => '30.5']], 'reason' => 'Công thức đầu'];
        $first = $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', $payload)->assertCreated();
        $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', $payload)
            ->assertCreated()->assertJsonPath('resource_id', $first->json('resource_id'))->assertJsonPath('_replayed', true);
        $this->assertSame(1, DB::table('recipe_versions')->count());
        $this->assertSame(0, DB::table('product_recipes')->count(), 'Bản nháp chưa được áp dụng vào kho.');

        $versionId = (int) $first->json('resource_id');
        $activateKey = $this->key();
        $this->actingAs($owner)->postJson('/ops/c03/versions/'.$versionId.'/activate', ['request_key' => $activateKey])
            ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('_replayed', false);
        $this->actingAs($owner)->postJson('/ops/c03/versions/'.$versionId.'/activate', ['request_key' => $activateKey])
            ->assertOk()->assertJsonPath('_replayed', true);
        $this->actingAs($owner)->postJson('/ops/c03/versions/'.$versionId.'/activate', ['request_key' => $this->key()])->assertStatus(409);

        $this->assertDatabaseHas('product_recipes', ['product_id' => $this->productId, 'ingredient_id' => $this->coffeeId, 'quantity_milli' => 20000, 'version' => 1]);
        $this->assertDatabaseHas('product_recipes', ['product_id' => $this->productId, 'ingredient_id' => $this->milkId, 'quantity_milli' => 30500]);
        $payloadRow = json_decode((string) DB::table('recipe_versions')->find($versionId)->payload, true);
        $this->assertSame('active', $payloadRow['status']);
        $this->assertSame($owner->id, $payloadRow['approved_by']);
        $this->assertNotNull($payloadRow['effective_at']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'recipe.version_activated', 'subject_id' => $versionId]);

        $this->actingAs($owner)->get('/ops/c03')->assertOk()->assertSee('Cà phê sữa đá')->assertSee('v1');
        $this->actingAs($owner)->get('/ops/c03/products/'.$this->productId)->assertOk()->assertSee('Đang áp dụng')->assertSee('Sữa đặc');
    }

    public function test_c03_edit_creates_new_version_and_keeps_used_version_immutable(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $v1 = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20']]);
        $this->approve($owner, $v1);

        $this->actingAs($owner)->putJson('/ops/c03/versions/'.$v1, ['lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '25']]])->assertStatus(409);
        $this->actingAs($owner)->postJson('/ops/c03/versions/'.$v1.'/discard')->assertStatus(409);

        $v2 = (int) $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', [
            'request_key' => $this->key(), 'start_from_live' => true,
        ])->assertCreated()->json('resource_id');
        $this->assertSame(2, (int) DB::table('recipe_versions')->where('id', $v2)->value('version'));
        $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', ['request_key' => $this->key(), 'start_from_live' => true])->assertStatus(409);

        $this->actingAs($owner)->putJson('/ops/c03/versions/'.$v2, ['lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '30']], 'reason' => 'Đậm hơn'])->assertOk();
        $this->assertSame(20000, (int) DB::table('product_recipes')->where('product_id', $this->productId)->value('quantity_milli'), 'Sửa nháp không đổi công thức đang dùng.');

        $this->approve($owner, $v2);
        $this->assertSame('archived', $this->versionStatus($v1));
        $this->assertSame('active', $this->versionStatus($v2));
        $this->assertDatabaseHas('product_recipes', ['product_id' => $this->productId, 'ingredient_id' => $this->coffeeId, 'quantity_milli' => 30000, 'version' => 2]);
        $this->assertSame(20000, json_decode((string) DB::table('recipe_versions')->find($v1)->payload, true)['lines'][0]['quantity_milli']);
    }

    public function test_c03_size_recipe_copy_and_future_effective_version(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $sizeL = DB::table('product_sizes')->insertGetId(['product_id' => $this->productId, 'name' => 'L', 'price' => 45000, 'created_at' => now(), 'updated_at' => now()]);
        $base = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20'], ['ingredient_id' => $this->milkId, 'quantity' => '30']]);
        $this->approve($owner, $base);

        $copy = $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/copy', [
            'request_key' => $this->key(), 'product_size_id' => $sizeL, 'source_product_id' => $this->productId,
        ])->assertCreated();
        $copyId = (int) $copy->json('resource_id');
        $copied = json_decode((string) DB::table('recipe_versions')->find($copyId)->payload, true);
        $this->assertCount(2, $copied['lines']);
        $this->assertSame(['product_id' => $this->productId, 'product_size_id' => null, 'version' => 1], $copied['source']);

        $this->actingAs($owner)->putJson('/ops/c03/versions/'.$copyId, ['lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '28']]])->assertOk();
        $this->actingAs($owner)->postJson('/ops/c03/versions/'.$copyId.'/activate', [
            'request_key' => $this->key(), 'effective_at' => now()->addDay()->toDateTimeString(),
        ])->assertOk()->assertJsonPath('status', 'scheduled');
        $this->assertFalse(DB::table('product_recipes')->where('product_size_id', $sizeL)->exists());

        $this->travel(2)->days();
        $this->actingAs($owner)->get('/ops/c03')->assertOk();
        $this->assertSame('active', $this->versionStatus($copyId));
        $this->assertDatabaseHas('product_recipes', ['product_size_id' => $sizeL, 'ingredient_id' => $this->coffeeId, 'quantity_milli' => 28000]);

        $estimate = $this->actingAs($owner)->getJson('/ops/c03/products/'.$this->productId.'/estimate?size_id='.$sizeL)->assertOk();
        $this->assertSame([(string) $this->coffeeId => 28000, (string) $this->milkId => 30000], array_map('intval', $estimate->json('data.requirements')));
    }

    public function test_c03_waste_rate_is_never_counted_twice(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', [
            'request_key' => $this->key(), 'lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '20', 'waste_mode' => 'included', 'waste_percent' => '5']],
        ])->assertStatus(422);
        $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', [
            'request_key' => $this->key(), 'lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '20', 'waste_mode' => 'factor', 'waste_percent' => '0']],
        ])->assertStatus(422);

        $versionId = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20', 'waste_mode' => 'factor', 'waste_percent' => '10']]);
        $this->approve($owner, $versionId);
        $this->assertDatabaseHas('product_recipes', ['ingredient_id' => $this->coffeeId, 'quantity_milli' => 22000, 'waste_percent' => '10.00']);
        $payload = json_decode((string) DB::table('recipe_versions')->find($versionId)->payload, true);
        $this->assertSame(20000, $payload['lines'][0]['net_milli']);
    }

    public function test_c03_topping_option_delta_takeaway_packaging_cost_and_margin(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $versionId = $this->draft($owner, [
            ['ingredient_id' => $this->coffeeId, 'quantity' => '20'],
            ['ingredient_id' => $this->milkId, 'quantity' => '30'],
            ['ingredient_id' => $this->cupId, 'quantity' => '1', 'takeaway' => true],
        ]);
        $this->approve($owner, $versionId);

        $toppingId = DB::table('product_toppings')->insertGetId(['product_id' => $this->productId, 'name' => 'Thêm shot', 'price' => 10000, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($owner)->postJson('/ops/c03/toppings/'.$toppingId, ['lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '0']]])->assertStatus(422);
        $this->actingAs($owner)->postJson('/ops/c03/toppings/'.$toppingId, ['lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '10']]])->assertOk();
        $this->assertDatabaseHas('topping_recipes', ['product_topping_id' => $toppingId, 'ingredient_id' => $this->coffeeId, 'quantity_milli' => 10000]);

        $lessMilk = (int) DB::table('option_values')->insertGetId([
            'option_group_id' => DB::table('option_groups')->insertGetId(['name' => 'Độ ngọt C03', 'created_at' => now(), 'updated_at' => now()]),
            'name' => 'Ít sữa', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($owner)->postJson('/ops/c03/options/'.$lessMilk, ['ingredient_id' => $this->milkId, 'quantity' => '-10'])->assertOk();
        $this->assertDatabaseHas('option_values', ['id' => $lessMilk, 'ingredient_id' => $this->milkId, 'quantity_milli' => -10000]);

        // Tại quán: 20 g × 200 + 30 ml × 100 = 7.000 ₫; giá 35.000 ₫ → biên 28.000 ₫ = 80,00%.
        $this->actingAs($owner)->getJson('/ops/c03/products/'.$this->productId.'/estimate')->assertOk()
            ->assertJsonPath('data.estimated_cost', 7000)->assertJsonPath('data.net_price', 35000)
            ->assertJsonPath('data.margin', 28000)->assertJsonPath('data.margin_bp', 8000);

        // Mang đi + topping + ít sữa: 30 g × 200 + 20 ml × 100 + 1 ly × 1.000 = 9.000 ₫; giá 45.000 ₫.
        $query = http_build_query(['channel' => 'takeaway', 'topping_ids' => [$toppingId], 'option_value_ids' => [$lessMilk]]);
        $this->actingAs($owner)->getJson('/ops/c03/products/'.$this->productId.'/estimate?'.$query)->assertOk()
            ->assertJsonPath('data.estimated_cost', 9000)->assertJsonPath('data.net_price', 45000)
            ->assertJsonPath('data.margin', 36000)->assertJsonPath('data.requirements.'.$this->cupId, 1000);

        $this->actingAs($owner)->get('/ops/c03')->assertOk()->assertSee('Thêm shot')->assertSee('Ít sữa');
    }

    public function test_c03_semi_finished_formula_rejects_cycles(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $syrup = $this->makeIngredient('Syrup đường nâu', 'ml', 0, '0', true);
        $base = $this->makeIngredient('Cốt cà phê', 'ml', 0, '0', true);

        $this->actingAs($owner)->postJson('/ops/c03/semi-finished/'.$base, [
            'yield_quantity' => '500', 'components' => [['ingredient_id' => $this->coffeeId, 'quantity' => '100'], ['ingredient_id' => $syrup, 'quantity' => '50']],
        ])->assertOk();
        $this->actingAs($owner)->postJson('/ops/c03/semi-finished/'.$syrup, [
            'yield_quantity' => '100', 'components' => [['ingredient_id' => $base, 'quantity' => '10']],
        ])->assertStatus(422);
        $this->actingAs($owner)->postJson('/ops/c03/semi-finished/'.$syrup, [
            'yield_quantity' => '1000', 'components' => [['ingredient_id' => $this->milkId, 'quantity' => '200']],
        ])->assertOk();

        // Giá vốn ước tính của bán thành phẩm lấy theo công thức: (100 g × 200 + 50 ml × 20) / 500 ml = 42 ₫/ml.
        $versionId = $this->draft($owner, [['ingredient_id' => $base, 'quantity' => '100']]);
        $this->approve($owner, $versionId);
        $this->actingAs($owner)->getJson('/ops/c03/products/'.$this->productId.'/estimate')->assertOk()->assertJsonPath('data.estimated_cost', 4200);
    }

    public function test_c03_availability_subtracts_reserved_stock(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $versionId = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20'], ['ingredient_id' => $this->milkId, 'quantity' => '30']]);
        $this->approve($owner, $versionId);
        DB::table('ingredients')->where('id', $this->milkId)->update(['stock_milli' => 100000, 'reserved_milli' => 10000]);

        // Sữa: (100 - 10) / 30 = 3 phần; cà phê: 1000 / 20 = 50 phần.
        $this->actingAs($owner)->getJson('/ops/c03/products/'.$this->productId.'/estimate')->assertOk()
            ->assertJsonPath('data.availability.portions', 3)
            ->assertJsonPath('data.availability.limiting.0.ingredient_id', $this->milkId);
        $this->actingAs($owner)->getJson('/ops/c03')->assertOk()->assertJsonPath('variants.0.available_portions', 3);
    }

    public function test_c03_order_after_recipe_change_uses_new_quantities_and_history_is_unchanged(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $v1 = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20']]);
        $this->approve($owner, $v1);

        $send = fn (): int => (int) $this->actingAs($cashier)->postJson('/pos/b01/send', [
            'request_key' => $this->key(), 'channel' => 'takeaway', 'lines' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->assertCreated()->json('order_id');
        $itemOf = fn (int $orderId): int => (int) DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)->value('i.id');
        $start = fn (int $itemId) => $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $this->key()])->assertOk();
        $consumed = fn (int $itemId): int => (int) DB::table('stock_movements')->where('order_item_id', $itemId)->where('type', 'consume')->sum('change_milli');

        $itemA = $itemOf($send());
        $start($itemA);
        $cogsA = (int) DB::table('order_items')->where('id', $itemA)->value('cogs_amount');
        $this->assertSame(-20000, $consumed($itemA));
        $this->assertSame(4000, $cogsA);

        $itemB = $itemOf($send()); // xác nhận trước khi đổi công thức: giữ chỗ 20 g.

        $v2 = (int) $this->actingAs($owner)->postJson('/ops/c03/products/'.$this->productId.'/drafts', [
            'request_key' => $this->key(), 'lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '30']],
        ])->assertCreated()->json('resource_id');
        $this->approve($owner, $v2);

        $itemC = $itemOf($send());
        $start($itemB);
        $start($itemC);

        $this->assertSame(-20000, $consumed($itemA), 'Lượng đã tiêu hao của đơn cũ không đổi.');
        $this->assertSame(-20000, $consumed($itemB), 'Đơn xác nhận trước khi đổi công thức trừ theo snapshot giữ chỗ.');
        $this->assertSame(-30000, $consumed($itemC), 'Đơn gửi sau khi đổi công thức trừ theo định lượng mới.');
        $this->assertSame(1000000 - 70000, (int) DB::table('ingredients')->where('id', $this->coffeeId)->value('stock_milli'));

        // C03.17: đổi giá nguyên liệu và tính lại giá vốn dự kiến không sửa giá vốn lịch sử.
        DB::table('ingredients')->where('id', $this->coffeeId)->update(['avg_cost' => '300.0000']);
        $this->actingAs($owner)->postJson('/ops/c03/costs/recalculate')->assertOk()->assertJsonPath('recalculated', 1);
        $this->assertSame($cogsA, (int) DB::table('order_items')->where('id', $itemA)->value('cogs_amount'));
        $snapshot = json_decode((string) DB::table('settings')->where('key', 'c03.estimated_costs')->value('value'), true);
        $this->assertSame(9000, $snapshot[$this->productId.':0']['cost']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'recipe.cost_recalculated']);
    }

    public function test_c03_instructions_sla_and_private_media_for_barista(): void
    {
        Storage::fake('local');
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $barista = $this->makeStaff('barista');
        $versionId = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20']], null, [
            'steps' => "Xay 20 g cà phê\nPha phin 4 phút\nThêm sữa đặc và đá", 'sla_seconds' => 240, 'station_code' => 'BAR',
        ]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->actingAs($owner)->post('/ops/c03/versions/'.$versionId.'/media', [
            'file' => UploadedFile::fake()->createWithContent('buoc-1.png', $png),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->actingAs($barista)->get('/ops/c03/versions/'.$versionId.'/media/0')->assertForbidden();
        $this->approve($owner, $versionId);

        $guide = $this->actingAs($barista)->getJson('/ops/c03/products/'.$this->productId.'/instructions')->assertOk();
        $guide->assertJsonPath('data.steps.1', 'Pha phin 4 phút')->assertJsonPath('data.sla_seconds', 240)
            ->assertJsonPath('data.station_code', 'BAR')->assertJsonPath('data.lines', null)
            ->assertJsonPath('data.media.0.name', 'buoc-1.png');
        $this->actingAs($barista)->get('/ops/c03/products/'.$this->productId.'/instructions')->assertOk()
            ->assertSee('Pha phin 4 phút')->assertDontSee('Cà phê hạt');
        $this->actingAs($barista)->get('/ops/c03/versions/'.$versionId.'/media/0')->assertOk();
        $this->assertDatabaseHas('product_recipes', ['product_id' => $this->productId, 'sla_seconds' => 240]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'recipe.media_attached', 'subject_id' => $versionId]);
    }

    public function test_c03_permissions_separate_instructions_quantities_costs_and_editing(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $versionId = $this->draft($owner, [['ingredient_id' => $this->coffeeId, 'quantity' => '20']]);
        $this->approve($owner, $versionId);
        $product = '/ops/c03/products/'.$this->productId;
        $newDraft = ['request_key' => $this->key(), 'lines' => [['ingredient_id' => $this->coffeeId, 'quantity' => '25']]];

        $barista = $this->makeStaff('barista');
        $this->actingAs($barista)->get('/ops/c03')->assertOk()->assertSee('Hướng dẫn')->assertDontSee('Giá vốn dự kiến');
        $this->actingAs($barista)->get($product)->assertForbidden();
        $this->actingAs($barista)->getJson($product.'/estimate')->assertForbidden();
        $this->actingAs($barista)->postJson($product.'/drafts', $newDraft)->assertForbidden();

        $cashier = $this->makeStaff('cashier');
        $this->actingAs($cashier)->get('/ops/c03')->assertForbidden();
        $this->actingAs($cashier)->getJson($product.'/instructions')->assertForbidden();

        $warehouse = $this->makeStaff('warehouse');
        $this->actingAs($warehouse)->get($product)->assertOk()->assertSee('Cà phê hạt')->assertDontSee('Giá vốn ước tính');
        $this->actingAs($warehouse)->getJson($product.'/estimate')->assertForbidden();
        $this->actingAs($warehouse)->postJson($product.'/drafts', $newDraft)->assertForbidden();

        $accountant = $this->makeStaff('accountant');
        $this->actingAs($accountant)->getJson($product.'/estimate')->assertOk()
            ->assertJsonPath('data.estimated_cost', 4000)->assertJsonPath('data.requirements', null);
        $this->actingAs($accountant)->get($product)->assertForbidden();
        $this->actingAs($accountant)->postJson('/ops/c03/toppings/1', ['lines' => []])->assertForbidden();

        $manager = $this->makeStaff('manager');
        $draftId = (int) $this->actingAs($manager)->postJson($product.'/drafts', $newDraft)->assertCreated()->json('resource_id');
        $this->actingAs($manager)->postJson('/ops/c03/versions/'.$draftId.'/activate', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($manager)->getJson($product.'/estimate')->assertForbidden();
        $this->assertDatabaseHas('product_recipes', ['product_id' => $this->productId, 'quantity_milli' => 25000]);
    }

    public function test_c03_empty_state_shows_no_fake_data(): void
    {
        $owner = $this->makeStaff('owner');
        $this->actingAs($owner)->get('/ops/c03')->assertOk()->assertSee('Chưa có dữ liệu');
    }
}
