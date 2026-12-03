<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoCafeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CafeFlowTest extends TestCase
{
    use RefreshDatabase;

    private function setupCafe(): array
    {
        $tableId = DB::table('cafe_tables')->insertGetId([
            'name' => 'Bàn 01', 'live_name' => 'Bàn 01', 'qr_token' => 'test-token', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê thử', 'category' => 'Cà phê', 'price' => 35000,
            'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$tableId, $productId];
    }

    public function test_guest_order_needs_staff_confirmation_and_duplicate_request_creates_one_batch(): void
    {
        [, $productId] = $this->setupCafe();
        $payload = ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2, 'note' => 'Ít đá']]];
        $first = $this->post('/qr/test-token/order', $payload);
        $first->assertRedirect();
        $this->get($first->headers->get('Location'))->assertOk()->assertSee('Chờ xác nhận');
        $this->post('/qr/test-token/order', $payload)->assertRedirect($first->headers->get('Location'));
        $this->assertDatabaseCount('order_batches', 1);
        $this->assertDatabaseHas('order_batches', ['status' => 'pending']);
        $this->assertDatabaseHas('order_items', ['unit_price' => 35000, 'line_total' => 70000, 'status' => 'pending']);

        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->actingAs($cashier)->get('/staff/batches/1/print')->assertOk()->assertSee('PHIẾU PHA CHẾ')->assertSee('Cà phê thử');
        $this->actingAs($cashier)->get('/staff/orders/1/print')->assertOk()->assertSee('PHIẾU TẠM TÍNH')->assertSee('70.000');
        $this->actingAs($cashier)->get('/staff/tables/1')->assertOk()->assertSee('70.000');
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'confirmed']);
        $this->assertDatabaseHas('order_items', ['id' => 1, 'status' => 'pending']);
    }

    public function test_two_guests_share_a_table_without_sharing_receipts_and_next_visit_gets_a_new_session(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $firstKey = (string) Str::uuid();
        $first = $this->post('/qr/test-token/order', [
            'request_key' => $firstKey,
            'items' => [['product_id' => $productId, 'quantity' => 1, 'note' => 'Ít đá']],
        ]);
        $second = $this->post('/qr/test-token/order', [
            'request_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productId, 'quantity' => 1, 'note' => 'Không đường']],
        ]);

        $first->assertRedirect();
        $second->assertRedirect();
        $this->assertNotSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->assertDatabaseCount('table_sessions', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_batches', 2);
        $this->get($first->headers->get('Location'))->assertOk()->assertSee('Ít đá')->assertDontSee('Không đường');
        $this->get($second->headers->get('Location'))->assertOk()->assertSee('Không đường')->assertDontSee('Ít đá');

        $this->post('/qr/test-token/order', [
            'request_key' => $firstKey,
            'items' => [['product_id' => $productId, 'quantity' => 2, 'note' => 'Ít đá']],
        ])->assertStatus(409);
        $this->assertDatabaseCount('order_batches', 2);

        $cashier = User::factory()->create(['role' => 'cashier']);
        foreach ([1, 2] as $batchId) {
            $this->actingAs($cashier)->post('/staff/batches/'.$batchId.'/confirm')->assertRedirect();
            $this->actingAs($cashier)->post('/staff/items/'.$batchId.'/status', ['status' => 'preparing'])->assertRedirect();
            $this->actingAs($cashier)->post('/staff/items/'.$batchId.'/status', ['status' => 'ready'])->assertRedirect();
            $this->actingAs($cashier)->post('/staff/items/'.$batchId.'/status', ['status' => 'served'])->assertRedirect();
        }
        $this->actingAs($cashier)->post('/staff/orders/1/pay', [
            'method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid(),
        ])->assertRedirect('/staff');
        $this->get($first->headers->get('Location'))->assertStatus(410);
        $this->get($second->headers->get('Location'))->assertStatus(410);

        $third = $this->post('/qr/test-token/order', [
            'request_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productId, 'quantity' => 1]],
        ]);
        $third->assertRedirect();
        $this->assertDatabaseCount('table_sessions', 2);
        $this->assertDatabaseHas('table_sessions', ['id' => 2, 'cafe_table_id' => $tableId, 'status' => 'pending']);
        $this->get($third->headers->get('Location'))->assertOk();
    }

    public function test_barista_cannot_take_payment_and_checkout_closes_table_once(): void
    {
        [, $productId] = $this->setupCafe();
        $receipt = $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        $receipt->assertRedirect();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->actingAs($barista)->post('/staff/items/1/status', ['status' => 'preparing'])->assertRedirect();
        $this->actingAs($barista)->post('/staff/items/1/status', ['status' => 'ready'])->assertRedirect();
        $this->actingAs($barista)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 35000, 'request_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($barista)->get('/staff/orders/1/print')->assertForbidden();
        $this->actingAs($cashier)->post('/staff/items/1/status', ['status' => 'served'])->assertRedirect();
        $key = (string) Str::uuid();
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 35000, 'request_key' => $key])->assertRedirect('/staff');
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
        $this->assertDatabaseHas('table_sessions', ['id' => 1, 'status' => 'closed']);
        $this->assertDatabaseCount('payments', 1);
        $this->get($receipt->headers->get('Location'))->assertStatus(410);
    }

    public function test_price_change_blocks_confirmation(): void
    {
        [, $productId] = $this->setupCafe();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        DB::table('products')->where('id', $productId)->update(['price' => 40000]);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertStatus(409);
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'pending']);
    }

    public function test_owner_can_configure_table_and_menu_and_generate_qr(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get('/admin')->assertOk();
        $this->actingAs($owner)->post('/admin/tables', ['name' => 'Bàn sân 1', 'area' => 'Sân'])->assertRedirect();
        $this->actingAs($owner)->post('/admin/products', ['name' => 'Trà thử', 'category' => 'Trà', 'price' => 25000])->assertRedirect();
        $table = DB::table('cafe_tables')->first();
        $this->actingAs($owner)->get('/admin/tables/'.$table->id.'/qr.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get('/qr/'.$table->qr_token)->assertOk()->assertSee('Trà thử');
        $this->actingAs($owner)->get('/staff')->assertOk()->assertSee('Bàn sân 1');
    }

    public function test_only_owner_can_delete_table_without_history(): void
    {
        [$tableId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/admin/tables/'.$tableId.'/delete')->assertForbidden();
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId]);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('Xóa Bàn 01');
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/delete')->assertRedirect('/admin');
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId, 'active' => false, 'live_name' => null]);
        $this->assertNotNull(DB::table('cafe_tables')->where('id', $tableId)->value('deleted_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.deleted', 'subject_id' => $tableId]);
        $this->get('/qr/test-token')->assertNotFound();
        $this->actingAs($owner)->get('/admin')->assertOk()->assertDontSee('Xóa Bàn 01');
        $this->actingAs($owner)->post('/admin/tables', ['name' => 'Bàn 01', 'area' => 'Sân'])->assertRedirect();
        $this->assertDatabaseCount('cafe_tables', 2);
    }

    public function test_table_with_open_session_cannot_be_deleted_but_closed_history_is_preserved(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/delete')->assertStatus(409);
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId, 'deleted_at' => null]);
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('Hãy kết thúc phiên phục vụ trước');
        $this->actingAs($owner)->post('/staff/batches/1/reject', ['reason' => 'Đơn thử'])->assertRedirect();
        $this->actingAs($owner)->post('/staff/tables/'.$tableId.'/close-empty')->assertRedirect('/staff');
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('Xóa Bàn 01');
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/delete')->assertRedirect('/admin');
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId, 'active' => false, 'live_name' => null]);
        $this->assertDatabaseHas('table_sessions', ['cafe_table_id' => $tableId, 'status' => 'closed']);
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'rejected']);
        $this->get('/qr/test-token')->assertNotFound();
    }

    public function test_demo_seed_is_idempotent_and_guest_menu_is_separate(): void
    {
        [, $realProductId] = $this->setupCafe();
        $this->seed(DemoCafeSeeder::class);
        $this->seed(DemoCafeSeeder::class);
        $this->assertDatabaseCount('cafe_tables', 3);
        $this->assertSame(53, DB::table('products')->where('is_demo', true)->where('available', true)->count());
        $this->assertDatabaseHas('products', ['name' => 'Nước ép dứa (mix cà rốt)', 'price' => 40000, 'is_demo' => true]);
        $this->assertDatabaseHas('products', ['name' => 'Nước dừa (hạt chia)', 'price' => 40000, 'is_demo' => true]);
        foreach (['Nước sấu', 'Nước dưa hấu', 'Nước ép lựu đỏ', 'Nước ép ổi'] as $juice) {
            $this->assertDatabaseHas('products', ['name' => $juice, 'price' => 40000, 'is_demo' => true, 'available' => true]);
        }
        $this->assertDatabaseHas('products', ['name' => 'Trà hoa cúc táo đỏ', 'price' => 35000, 'is_demo' => true, 'available' => true]);
        $this->assertDatabaseHas('products', ['name' => 'Bơ già dừa non', 'price' => 45000, 'is_demo' => true, 'available' => true]);
        $this->assertDatabaseCount('product_sizes', 0);
        $demoTable = DB::table('cafe_tables')->where('is_demo', true)->first();
        $demoProduct = DB::table('products')->where('is_demo', true)->where('available', true)->first();
        $photoCatalog = config('menu_photos.photos');
        $photoProducts = config('menu_photos.products');
        $demoNames = DB::table('products')->where('is_demo', true)->where('available', true)->pluck('name');
        $assignedPhotos = $demoNames->map(fn ($name) => $photoCatalog[$photoProducts[$name] ?? ''] ?? null);
        $this->assertSame(53, $assignedPhotos->filter()->count());
        $this->assertSame(53, $assignedPhotos->pluck('file')->unique()->count());
        $this->assertSame(36, $assignedPhotos->pluck('source')->filter()->unique()->count());
        $this->assertSame(17, $assignedPhotos->filter(fn ($photo) => $photo['source'] === null)->count());
        $this->assertSame('menu-images/provided-sua-chua-lac-hoa-qua.png', $photoCatalog[$photoProducts['Sữa chua lắc (hoa quả)']]['file']);
        foreach ($assignedPhotos as $photo) {
            $this->assertFileExists(public_path($photo['file']));
        }

        $this->get('/qr/'.$demoTable->qr_token)->assertOk()->assertSee('Trải nghiệm mẫu')->assertSee($demoProduct->name)->assertSee('menu-images/p01.jpg')->assertSee('Nước sấu')->assertSee('Nước dưa hấu')->assertSee('Nước ép lựu đỏ')->assertSee('Nước ép ổi')->assertSee('Ảnh bạn gửi')->assertSee('Nguồn ảnh minh họa')->assertDontSee('Cà phê thử')->assertDontSee('Trà sữa quế hoa')->assertDontSee('Trà Ô long đậu đỏ kem cheese')->assertDontSee('Nước sấu/dưa hấu');
        $this->get('/qr/'.$demoTable->qr_token.'/cart')->assertOk()->assertSee('Kiểm tra giỏ hàng')->assertDontSee('Cà phê thử');
        $this->get('/qr/test-token')->assertOk()->assertSee('Cà phê thử')->assertDontSee('Trải nghiệm mẫu');
        $this->post('/qr/'.$demoTable->qr_token.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $realProductId, 'quantity' => 1]]])->assertStatus(422);
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $demoProduct->id, 'quantity' => 1]]])->assertStatus(422);
        $this->assertDatabaseCount('order_batches', 0);
    }

    public function test_owner_configures_sizes_and_server_uses_selected_size_price(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/products/'.$productId.'/sizes', ['name' => 'M', 'price' => 43000])->assertRedirect();
        $sizeId = DB::table('product_sizes')->where('product_id', $productId)->value('id');
        $this->get('/qr/test-token')->assertOk()->assertSee('M · 43.000');

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertStatus(422);
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'size_id' => 9999, 'quantity' => 1]]])->assertStatus(422);
        $response = $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'size_id' => $sizeId, 'quantity' => 2]]]);
        $response->assertRedirect();
        $this->assertDatabaseHas('order_items', ['product_id' => $productId, 'product_size_id' => $sizeId, 'size_name_snapshot' => 'M', 'unit_price' => 43000, 'line_total' => 86000]);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Size M');
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect();
    }

    public function test_size_price_change_blocks_staff_confirmation(): void
    {
        [, $productId] = $this->setupCafe();
        $sizeId = DB::table('product_sizes')->insertGetId(['product_id' => $productId, 'name' => 'L', 'price' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'size_id' => $sizeId, 'quantity' => 1]]])->assertRedirect();
        DB::table('product_sizes')->where('id', $sizeId)->update(['price' => 55000]);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertStatus(409);
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'pending']);
    }

    public function test_topping_price_is_counted_and_change_blocks_confirmation(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/products/'.$productId.'/toppings', ['name' => 'Kem cheese', 'price' => 7000])->assertRedirect();
        $toppingId = DB::table('product_toppings')->where('product_id', $productId)->value('id');
        $this->get('/qr/test-token')->assertOk()->assertSee('Kem cheese');
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'topping_ids' => [9999], 'quantity' => 1]]])->assertStatus(422);

        $response = $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'topping_ids' => [$toppingId], 'quantity' => 2]]]);
        $response->assertRedirect();
        $this->assertDatabaseHas('order_items', ['product_id' => $productId, 'unit_price' => 42000, 'line_total' => 84000]);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Kem cheese');
        DB::table('product_toppings')->where('id', $toppingId)->update(['price' => 8000]);
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertStatus(409);
    }

    public function test_recipe_deducts_stock_once_and_blocks_when_insufficient(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/ingredients', ['name' => 'Cà phê hạt', 'unit' => 'g', 'low_stock' => 10])->assertRedirect();
        $ingredientId = DB::table('ingredients')->value('id');
        $this->actingAs($owner)->post('/admin/ingredients/'.$ingredientId.'/adjust', ['change' => 50, 'reason' => 'Tồn đầu'])->assertRedirect();
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $ingredientId, 'quantity' => 20])->assertRedirect();
        $this->actingAs($owner)->get('/admin/inventory')->assertOk()->assertSee('Cà phê hạt')->assertSee('Cà phê thử');
        $this->actingAs(User::factory()->create(['role' => 'barista']))->get('/admin/inventory')->assertForbidden();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]])->assertRedirect();
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 10000]);
        $this->assertDatabaseHas('stock_movements', ['order_batch_id' => 1, 'change_milli' => -40000]);
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertStatus(409);
        $this->assertSame(1, DB::table('stock_movements')->where('order_batch_id', 1)->count());

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $this->actingAs($owner)->post('/staff/batches/2/confirm')->assertStatus(409);
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 10000]);
    }

    public function test_rejected_only_request_can_be_closed_without_payment(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/batches/1/reject', ['reason' => 'Bàn chưa có khách'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/close-empty')->assertRedirect('/staff');
        $this->assertDatabaseHas('table_sessions', ['id' => 1, 'status' => 'closed']);
        $this->assertDatabaseCount('payments', 0);
    }
}
