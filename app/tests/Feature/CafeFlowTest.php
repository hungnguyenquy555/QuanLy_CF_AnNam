<?php

namespace Tests\Feature;

use App\Http\Controllers\TwoFactorController;
use App\Models\User;
use App\Support\CashDrawer;
use App\Support\OrderLedger;
use App\Support\StaffRoles;
use App\Support\Stock;
use App\Support\TableBoard;
use App\Support\TableQrCard;
use App\Support\Totp;
use App\Support\VietQr;
use Database\Seeders\DemoCafeSeeder;
use Database\Seeders\SampleShopSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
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
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Cà phê', 'icon' => '☕', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê thử', 'category' => 'Cà phê', 'category_id' => $categoryId, 'price' => 35000,
            'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$tableId, $productId];
    }

    private function openShift(User $user, int $openingCash = 0): void
    {
        $this->actingAs($user)->post('/staff/shift/open', ['opening_cash' => $openingCash])->assertRedirect('/staff/shift');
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
        ])->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseCount('order_batches', 2);

        $cashier = User::factory()->create(['role' => 'cashier']);
        foreach ([1, 2] as $batchId) {
            $this->actingAs($cashier)->post('/staff/batches/'.$batchId.'/confirm')->assertRedirect();
            $this->actingAs($cashier)->post('/staff/items/'.$batchId.'/status', ['status' => 'preparing'])->assertRedirect();
            $this->actingAs($cashier)->post('/staff/items/'.$batchId.'/status', ['status' => 'ready'])->assertRedirect();
            $this->actingAs($cashier)->post('/staff/items/'.$batchId.'/status', ['status' => 'served'])->assertRedirect();
        }
        $this->openShift($cashier);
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
        $this->openShift($cashier);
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
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'pending']);
    }

    public function test_owner_can_configure_table_and_menu_and_generate_qr(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get('/admin')->assertOk();
        Storage::fake('public');
        $this->actingAs($owner)->post('/admin/areas', ['name' => 'Sân vườn', 'description' => 'Ngoài trời'])->assertSessionHas('success');
        $areaId = DB::table('areas')->value('id');
        $this->actingAs($owner)->post('/admin/tables', ['name' => 'Bàn sân 1', 'area_id' => $areaId])->assertRedirect();
        $this->assertDatabaseHas('cafe_tables', ['name' => 'Bàn sân 1', 'area_id' => $areaId, 'area' => 'Sân vườn']);
        $this->actingAs($owner)->post('/admin/categories', ['name' => 'Trà', 'icon' => '🍵'])->assertSessionHas('success');
        $categoryId = DB::table('categories')->value('id');
        $photo = new UploadedFile(public_path('menu-images/thumbs/p21.jpg'), 'tra.jpg', 'image/jpeg', null, true);
        $created = $this->actingAs($owner)->post('/admin/products', ['name' => 'Trà thử', 'category_id' => $categoryId, 'price' => 25000, 'image' => $photo]);
        $product = DB::table('products')->where('name', 'Trà thử')->first();
        $productId = $product->id;
        $created->assertRedirect('/admin/products/'.$productId);
        $this->assertSame('Trà', $product->category);
        $this->assertStringStartsWith('storage/products/', $product->image_path);
        Storage::disk('public')->assertExists(substr($product->image_path, strlen('storage/')));
        $this->actingAs($owner)->post('/admin/categories/'.$categoryId, ['name' => 'Trà trái cây', 'icon' => '🍑', 'sort_order' => 2])->assertSessionHas('success');
        $this->assertDatabaseHas('products', ['id' => $productId, 'category' => 'Trà trái cây']);
        $this->actingAs($owner)->post('/admin/categories/'.$categoryId.'/delete')->assertSessionHasErrors(['action' => 'Danh mục còn 1 món. Hãy chuyển món sang danh mục khác trước khi xóa.']);
        $this->actingAs($owner)->post('/admin/areas/'.$areaId, ['name' => 'Sân trước', 'sort_order' => 1])->assertSessionHas('success');
        $this->assertDatabaseHas('cafe_tables', ['name' => 'Bàn sân 1', 'area' => 'Sân trước']);
        $this->actingAs($owner)->post('/admin/areas/'.$areaId.'/delete')->assertSessionHasErrors('action');
        $this->actingAs($owner)->get('/admin/products')->assertOk()->assertSee($product->image_path);
        $this->actingAs($owner)->get('/admin/products/'.$productId)->assertOk()->assertSee('Trà thử');
        $this->actingAs($owner)->get('/admin/products?q=Trà')->assertOk()->assertSee('Trà thử');
        $this->actingAs($owner)->get('/admin/products?q=Không-có-món-này')->assertOk()->assertDontSee('Trà thử');
        $table = DB::table('cafe_tables')->first();
        $this->actingAs($owner)->get('/admin/tables/'.$table->id.'/qr.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get('/qr/'.$table->qr_token)->assertOk()->assertSee('Trà thử');
        $this->actingAs($owner)->get('/staff')->assertOk()->assertSee('Bàn sân 1');
    }

    public function test_admin_sections_are_owner_only(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $pages = ['/admin', '/admin/tables', '/admin/products', '/admin/products/'.$productId, '/admin/users'];
        foreach ($pages as $page) {
            $this->actingAs($owner)->get($page)->assertOk();
            $this->actingAs($cashier)->get($page)->assertForbidden();
        }
        $this->actingAs($owner)->get('/admin/products/999999')->assertNotFound();
        $this->actingAs($owner)->get('/admin/users')->assertSee($cashier->email);
    }

    public function test_only_owner_can_delete_table_without_history(): void
    {
        [$tableId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/admin/tables/'.$tableId.'/delete')->assertForbidden();
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId]);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get('/admin/tables')->assertOk()->assertSee('Xóa Bàn 01')->assertSee('Tải tất cả mã QR')->assertSee('data-qr-download="pdf"', false);
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/delete')->assertRedirect('/admin/tables');
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId, 'active' => false, 'live_name' => null]);
        $this->assertNotNull(DB::table('cafe_tables')->where('id', $tableId)->value('deleted_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.deleted', 'subject_id' => $tableId]);
        $this->get('/qr/test-token')->assertNotFound();
        $this->actingAs($owner)->get('/admin/tables')->assertOk()->assertDontSee('Xóa Bàn 01');
        $this->actingAs($owner)->post('/admin/tables', ['name' => 'Bàn 01'])->assertRedirect();
        $this->assertDatabaseCount('cafe_tables', 2);
    }

    public function test_table_with_open_session_cannot_be_deleted_but_closed_history_is_preserved(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/delete')->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId, 'deleted_at' => null]);
        $this->actingAs($owner)->get('/admin/tables')->assertOk()->assertSee('Hãy kết thúc phiên phục vụ trước');
        $this->actingAs($owner)->post('/staff/batches/1/reject', ['reason' => 'Đơn thử'])->assertRedirect();
        $this->actingAs($owner)->post('/staff/tables/'.$tableId.'/close-empty')->assertRedirect('/staff');
        $this->actingAs($owner)->get('/admin/tables')->assertOk()->assertSee('Xóa Bàn 01')->assertSee('Tải tất cả mã QR')->assertSee('data-qr-download="pdf"', false);
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/delete')->assertRedirect('/admin/tables');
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
        $this->assertSame(34, $assignedPhotos->pluck('source')->filter()->unique()->count());
        $this->assertSame(19, $assignedPhotos->filter(fn ($photo) => $photo['source'] === null)->count());
        $this->assertSame('menu-images/provided-sinh-to-bo.png', $photoCatalog[$photoProducts['Sinh tố bơ']]['file']);
        $this->assertSame('menu-images/provided-bot-san-day-hat-chia.png', $photoCatalog[$photoProducts['Bột sắn dây hạt chia']]['file']);
        $this->assertSame('menu-images/provided-sua-chua-lac-hoa-qua.png', $photoCatalog[$photoProducts['Sữa chua lắc (hoa quả)']]['file']);
        foreach ($assignedPhotos as $photo) {
            $this->assertFileExists(public_path($photo['file']));
        }

        $this->get('/qr/'.$demoTable->qr_token)->assertOk()->assertSee('Trải nghiệm mẫu')->assertSee($demoProduct->name)->assertSee('menu-images/thumbs/p01.jpg')->assertSee('Nước sấu')->assertSee('Nước dưa hấu')->assertSee('Nước ép lựu đỏ')->assertSee('Nước ép ổi')->assertSee('Ảnh bạn gửi')->assertSee('Nguồn ảnh minh họa')->assertDontSee('Cà phê thử')->assertDontSee('Trà sữa quế hoa')->assertDontSee('Trà Ô long đậu đỏ kem cheese')->assertDontSee('Nước sấu/dưa hấu');
        $this->get('/qr/'.$demoTable->qr_token.'/cart')->assertOk()->assertSee('Kiểm tra giỏ hàng')->assertDontSee('Cà phê thử');
        $this->get('/qr/test-token')->assertOk()->assertSee('Cà phê thử')->assertDontSee('Trải nghiệm mẫu');
        $this->post('/qr/'.$demoTable->qr_token.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $realProductId, 'quantity' => 1]]])->assertRedirect()->assertSessionHasErrors('action');
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $demoProduct->id, 'quantity' => 1]]])->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseCount('order_batches', 0);
    }

    public function test_owner_configures_sizes_and_server_uses_selected_size_price(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/products/'.$productId.'/sizes', ['name' => 'M', 'price' => 43000])->assertRedirect();
        $sizeId = DB::table('product_sizes')->where('product_id', $productId)->value('id');
        $this->get('/qr/test-token')->assertOk()->assertSee('M · 43.000');

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect()->assertSessionHasErrors('action');
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'size_id' => 9999, 'quantity' => 1]]])->assertRedirect()->assertSessionHasErrors('action');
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
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'pending']);
    }

    public function test_topping_price_is_counted_and_change_blocks_confirmation(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/products/'.$productId.'/toppings', ['name' => 'Kem cheese', 'price' => 7000])->assertRedirect();
        $toppingId = DB::table('product_toppings')->where('product_id', $productId)->value('id');
        $this->get('/qr/test-token')->assertOk()->assertSee('Kem cheese');
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'topping_ids' => [9999], 'quantity' => 1]]])->assertRedirect()->assertSessionHasErrors('action');

        $response = $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'topping_ids' => [$toppingId], 'quantity' => 2]]]);
        $response->assertRedirect();
        $this->assertDatabaseHas('order_items', ['product_id' => $productId, 'unit_price' => 42000, 'line_total' => 84000]);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Kem cheese');
        DB::table('product_toppings')->where('id', $toppingId)->update(['price' => 8000]);
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect()->assertSessionHasErrors('action');
    }

    public function test_confirm_reserves_stock_once_blocks_when_short_and_preparing_consumes_it(): void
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
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 50000, 'reserved_milli' => 40000]);
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 1, 'quantity_milli' => 40000, 'status' => 'reserved']);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseCount('stock_reservations', 1);

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $this->actingAs($owner)->post('/staff/batches/2/confirm')->assertRedirect()
            ->assertSessionHasErrors(['action' => 'Không đủ Cà phê hạt trong kho: còn dùng được 10 g, cần 20 g.']);
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 50000, 'reserved_milli' => 40000]);

        $this->actingAs($owner)->post('/staff/items/1/status', ['status' => 'preparing'])->assertRedirect();
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 10000, 'reserved_milli' => 0]);
        $this->assertDatabaseHas('stock_movements', ['type' => 'consume', 'order_batch_id' => 1, 'order_item_id' => 1, 'change_milli' => -40000]);
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 1, 'status' => 'consumed']);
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

    public function test_confirmed_item_can_be_cancelled_with_reason_and_unprepared_stock_is_restored(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($owner)->post('/admin/ingredients', ['name' => 'Cà phê hạt', 'unit' => 'g', 'low_stock' => 0])->assertRedirect();
        $ingredientId = DB::table('ingredients')->value('id');
        $this->actingAs($owner)->post('/admin/ingredients/'.$ingredientId.'/adjust', ['change' => 100, 'reason' => 'Tồn đầu'])->assertRedirect();
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $ingredientId, 'quantity' => 20])->assertRedirect();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [
            ['product_id' => $productId, 'quantity' => 2],
            ['product_id' => $productId, 'quantity' => 1],
        ]])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 100000, 'reserved_milli' => 60000]);

        $this->actingAs($cashier)->post('/staff/items/1/cancel', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($cashier)->post('/staff/items/1/cancel', ['reason' => 'Khách đổi ý'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('order_items', ['id' => 1, 'status' => 'cancelled', 'cancel_reason' => 'Khách đổi ý', 'cancelled_by' => $cashier->id]);
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 100000, 'reserved_milli' => 20000]);
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 1, 'status' => 'released']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'item.cancelled', 'subject_id' => 1]);
        $this->actingAs($cashier)->post('/staff/items/1/cancel', ['reason' => 'Lặp'])->assertRedirect()->assertSessionHasErrors('action');

        $this->actingAs($cashier)->post('/staff/items/2/status', ['status' => 'preparing'])->assertRedirect();
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 80000, 'reserved_milli' => 0]);
        $this->actingAs($cashier)->post('/staff/items/2/status', ['status' => 'ready'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/items/2/status', ['status' => 'served'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/items/2/cancel', ['reason' => 'Khách chê'])->assertRedirect()->assertSessionHasErrors('action');
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Lý do hủy: Khách đổi ý')->assertSee('35.000');
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/close-empty')->assertRedirect()->assertSessionHasErrors('action');
        $this->openShift($cashier);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 35000, 'request_key' => (string) Str::uuid()])->assertRedirect('/staff');
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
    }

    public function test_prepared_item_cancel_keeps_stock_and_fully_cancelled_table_is_released_without_payment(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/ingredients', ['name' => 'Sữa', 'unit' => 'ml', 'low_stock' => 0])->assertRedirect();
        $ingredientId = DB::table('ingredients')->value('id');
        $this->actingAs($owner)->post('/admin/ingredients/'.$ingredientId.'/adjust', ['change' => 500, 'reason' => 'Tồn đầu'])->assertRedirect();
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $ingredientId, 'quantity' => 100])->assertRedirect();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->actingAs($owner)->post('/staff/items/1/status', ['status' => 'preparing'])->assertRedirect();
        $this->actingAs($owner)->post('/staff/items/1/cancel', ['reason' => 'Làm đổ'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ingredients', ['id' => $ingredientId, 'stock_milli' => 400000]);
        $this->assertSame(1, DB::table('stock_movements')->where('order_batch_id', 1)->count());

        $this->actingAs($owner)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Giải phóng bàn (không có tiền cần thu)');
        $this->actingAs($owner)->post('/staff/tables/'.$tableId.'/close-empty')->assertRedirect('/staff');
        $this->assertDatabaseHas('table_sessions', ['id' => 1, 'status' => 'closed']);
        $this->assertDatabaseCount('payments', 0);
        $this->actingAs(User::factory()->create(['role' => 'barista']))->post('/staff/items/1/cancel', ['reason' => 'x'])->assertForbidden();
    }

    public function test_cashier_can_order_at_counter_and_it_goes_straight_to_the_bar(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Gọi món tại quầy');
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId.'/order')->assertOk()->assertSee('Cà phê thử');
        $payload = ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2, 'note' => 'Mang đi']]];
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', $payload)->assertRedirect('/staff/tables/'.$tableId);
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', $payload)->assertRedirect('/staff/tables/'.$tableId);
        $this->assertDatabaseCount('order_batches', 1);
        $this->assertDatabaseHas('order_batches', ['id' => 1, 'status' => 'confirmed', 'confirmed_by' => $cashier->id]);
        $this->assertDatabaseHas('order_items', ['order_batch_id' => 1, 'line_total' => 70000, 'status' => 'pending', 'note' => 'Mang đi']);
        $this->assertDatabaseHas('table_sessions', ['cafe_table_id' => $tableId, 'status' => 'active']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'batch.created_at_counter', 'subject_id' => 1]);
        $barista = User::factory()->create(['role' => 'barista']);
        $this->actingAs($barista)->get('/staff')->assertRedirect('/ops/c01');
        $this->actingAs($barista)->get('/ops/c01')->assertOk()->assertSee('Cà phê thử')->assertSee('/staff/batches/1/print', false);
        $this->actingAs($barista)->get('/staff/tables/'.$tableId.'/order')->assertForbidden();
        $this->actingAs($barista)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertForbidden();

        DB::table('products')->where('id', $productId)->update(['available' => false]);
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])
            ->assertRedirect()->assertSessionHasErrors(['action' => 'Món vừa chọn hiện không còn bán.']);
        $this->assertDatabaseCount('order_batches', 1);
    }

    public function test_counter_order_is_refused_without_trace_when_stock_is_short(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/ingredients', ['name' => 'Cà phê hạt', 'unit' => 'g', 'low_stock' => 0])->assertRedirect();
        $ingredientId = DB::table('ingredients')->value('id');
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $ingredientId, 'quantity' => 20])->assertRedirect();
        $this->actingAs($owner)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])
            ->assertRedirect()->assertSessionHasErrors('action');
        $this->assertDatabaseCount('order_batches', 0);
        $this->assertDatabaseCount('table_sessions', 0);
    }

    public function test_qr_order_limit_is_per_table_so_guests_on_shared_wifi_do_not_block_each_other(): void
    {
        [, $productId] = $this->setupCafe();
        DB::table('cafe_tables')->insert([
            'name' => 'Bàn 02', 'live_name' => 'Bàn 02', 'qr_token' => 'second-token', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = fn (string $token) => $this->post('/qr/'.$token.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $order('test-token')->assertRedirect()->assertSessionHasNoErrors();
        }
        $order('test-token')->assertRedirect()->assertSessionHasErrors('action');
        $order('second-token')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('order_batches', 11);
    }

    public function test_login_limit_is_per_email_so_one_mistyped_password_does_not_lock_out_other_staff(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'email' => 'cashier@annam.test']);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/login', ['email' => 'barista@annam.test', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'barista@annam.test', 'password' => 'wrong-password'])->assertSessionHasErrors('action');
        $this->post('/login', ['email' => 'cashier@annam.test', 'password' => 'password'])->assertRedirect('/staff');
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_owner_can_lock_and_unlock_staff_and_a_locked_account_is_signed_out_and_cannot_log_in(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'email' => 'cashier@annam.test']);
        $this->actingAs($owner)->get('/admin/users')->assertOk()->assertSee('Đang hoạt động')->assertSee('Quản lý');
        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/toggle-active')->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('users', ['id' => $cashier->id, 'active' => false]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.locked', 'subject_id' => $cashier->id, 'user_id' => $owner->id]);
        $this->actingAs($owner)->get('/admin/users')->assertOk()->assertSee('Đã khóa');

        $this->actingAs($cashier->fresh())->get('/staff')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => 'cashier@annam.test', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Tài khoản đã bị khóa. Hãy liên hệ chủ quán.']);
        $this->assertGuest();

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/toggle-active')->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.unlocked', 'subject_id' => $cashier->id]);
        auth()->logout();
        $this->post('/login', ['email' => 'cashier@annam.test', 'password' => 'password'])->assertRedirect('/staff');
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_owner_can_change_staff_role_and_reset_password_but_not_manage_owner_accounts(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $barista = User::factory()->create(['role' => 'barista', 'email' => 'barista@annam.test']);
        $this->actingAs($owner)->post('/admin/users/'.$barista->id.'/role', ['role' => 'cashier'])->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $barista->id, 'role' => 'cashier']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_changed', 'subject_id' => $barista->id]);
        $this->actingAs($owner)->post('/admin/users/'.$barista->id.'/role', ['role' => 'owner'])->assertSessionHasErrors('role');
        $this->assertDatabaseHas('users', ['id' => $barista->id, 'role' => 'cashier']);

        $this->actingAs($owner)->post('/admin/users/'.$barista->id.'/password', ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->actingAs($owner)->post('/admin/users/'.$barista->id.'/password', ['password' => 'mat-khau-moi-2026', 'password_confirmation' => 'mat-khau-moi-2026'])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_reset', 'subject_id' => $barista->id]);
        auth()->logout();
        $this->post('/login', ['email' => 'barista@annam.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'barista@annam.test', 'password' => 'mat-khau-moi-2026'])->assertRedirect('/staff');

        $this->actingAs($owner)->post('/admin/users/'.$owner->id.'/toggle-active')->assertForbidden();
        $this->actingAs($owner)->post('/admin/users/'.$owner->id.'/role', ['role' => 'cashier'])->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'role' => 'owner', 'active' => true]);
        $this->actingAs($barista->fresh())->post('/admin/users/'.$owner->id.'/toggle-active')->assertForbidden();
    }

    public function test_database_backup_is_scheduled_daily_with_retention(): void
    {
        $backup = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'cafe:backup'));
        $this->assertNotNull($backup);
        $this->assertStringContainsString('--keep=30', $backup->command);
        $this->assertSame('30 2 * * *', $backup->expression);
        $this->assertSame('Asia/Ho_Chi_Minh', $backup->timezone);
    }

    public function test_owner_settings_change_shop_details_on_screens_and_receipts(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->get('/admin/settings')->assertForbidden();
        $this->actingAs($cashier)->post('/admin/settings', ['shop_name' => 'Hack'])->assertForbidden();
        $this->actingAs($owner)->get('/admin/settings')->assertOk()->assertSee('Cấu hình quán');
        $this->actingAs($owner)->post('/admin/settings', [
            'shop_name' => 'Quán Gió Chiều', 'shop_address' => '12 Lê Lợi', 'shop_phone' => '0900000000',
            'opening_hours' => '7:00 – 22:00', 'receipt_footer' => 'Hẹn gặp lại!',
            'bank_bin' => '970436', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN A',
            'cashier_discount_limit' => 15, 'kds_warn_minutes' => 8,
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
        $this->actingAs($owner)->post('/admin/settings', ['shop_name' => '', 'cashier_discount_limit' => 200, 'kds_warn_minutes' => 8, 'bank_account_number' => 'abc'])
            ->assertSessionHasErrors(['shop_name', 'cashier_discount_limit', 'bank_account_number']);

        $this->get('/qr/test-token')->assertOk()->assertSee('Quán Gió Chiều');
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        $this->actingAs($cashier)->get('/staff/orders/1/print')->assertOk()
            ->assertSee('QUÁN GIÓ CHIỀU')->assertSee('12 Lê Lợi')->assertSee('Vietcombank')->assertSee('0123456789')->assertSee('Hẹn gặp lại!');
    }

    /**
     * Put one confirmed, served counter order of the given quantity on the test table.
     */
    private function servedCounterOrder(User $cashier, int $tableId, int $productId, int $quantity): void
    {
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => $quantity]]])->assertRedirect();
        $itemId = DB::table('order_items')->max('id');
        foreach (['preparing', 'ready', 'served'] as $status) {
            $this->actingAs($cashier)->post('/staff/items/'.$itemId.'/status', ['status' => $status])->assertRedirect();
        }
    }

    public function test_cash_shift_controls_payments_and_close_computes_expected_cash(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->servedCounterOrder($cashier, $tableId, $productId, 2);
        $pay = fn (array $data) => $this->actingAs($cashier)->post('/staff/orders/1/pay', $data + ['request_key' => (string) Str::uuid()]);

        $pay(['method' => 'cash', 'amount' => 70000])->assertRedirect()->assertSessionHasErrors(['action' => 'Chưa mở ca bán hàng. Hãy mở ca và nhập tiền đầu ca trước khi thu hoặc hoàn tiền.']);
        $this->openShift($cashier, 200000);
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 0])->assertSessionHasErrors('action');
        $this->assertDatabaseCount('cash_shifts', 1);

        $pay(['method' => 'cash', 'amount' => 80000])->assertSessionHasErrors('action');
        $pay(['method' => 'cash', 'amount' => 30000, 'tendered' => 20000])->assertSessionHasErrors('action');
        $pay(['method' => 'cash', 'amount' => 30000, 'tendered' => 50000])->assertRedirect()->assertSessionHas('success', 'Đã ghi nhận thanh toán. Còn phải thu 40.000 ₫. Tiền thối khách: 20.000 ₫.');
        $this->assertDatabaseHas('payments', ['amount' => 30000, 'tendered' => 50000, 'change_given' => 20000, 'cash_shift_id' => 1]);
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'open']);
        $pay(['method' => 'transfer', 'amount' => 40000])->assertSessionHasErrors('transfer_verified');
        $pay(['method' => 'transfer', 'amount' => 40000, 'transfer_verified' => '1', 'reference' => 'FT123'])->assertRedirect('/staff');
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
        $this->assertDatabaseHas('table_sessions', ['id' => 1, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', ['method' => 'transfer', 'reference' => 'FT123']);

        $this->actingAs($cashier)->post('/staff/shift/movement', ['type' => 'out', 'amount' => 15000, 'reason' => 'Mua đá'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/shift/movement', ['type' => 'in', 'amount' => 5000, 'reason' => 'Đổi tiền lẻ'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/shift/movement', ['type' => 'out', 'amount' => 999999, 'reason' => 'Quá tay'])->assertSessionHasErrors('action');
        $this->actingAs($cashier)->get('/staff/shift')->assertOk()->assertSee('220.000 ₫');

        $this->actingAs($cashier)->post('/staff/shift/close', ['counted_cash' => 210000])->assertSessionHasErrors('action');
        $this->assertDatabaseHas('cash_shifts', ['id' => 1, 'status' => 'open']);
        $this->actingAs($cashier)->post('/staff/shift/close', ['counted_cash' => 210000, 'close_note' => 'Thối nhầm'])->assertRedirect('/staff/shift')
            ->assertSessionHas('success', 'Đã chốt ca: tiền đếm thiếu 10.000 ₫.');
        $this->assertDatabaseHas('cash_shifts', ['id' => 1, 'status' => 'closed', 'expected_cash' => 220000, 'counted_cash' => 210000, 'difference' => -10000, 'open_marker' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.closed', 'subject_id' => 1]);
        $this->actingAs($cashier)->post('/staff/shift/movement', ['type' => 'in', 'amount' => 1000, 'reason' => 'Sau chốt'])->assertSessionHasErrors('action');
        $this->openShift($cashier);
        $this->assertDatabaseHas('cash_shifts', ['id' => 2, 'status' => 'open']);

        $barista = User::factory()->create(['role' => 'barista']);
        $this->actingAs($barista)->get('/staff/shift')->assertForbidden();
    }

    public function test_discount_respects_cashier_limit_and_reduces_amount_due(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->servedCounterOrder($cashier, $tableId, $productId, 2);
        $discount = fn (User $user, array $data) => $this->actingAs($user)->post('/staff/orders/1/discount', $data);

        $discount($cashier, ['type' => 'percent', 'value' => 10])->assertSessionHasErrors('reason');
        $discount($cashier, ['type' => 'percent', 'value' => 20, 'reason' => 'Khách quen'])->assertSessionHasErrors('action');
        $discount($cashier, ['type' => 'percent', 'value' => 10, 'reason' => 'Khách quen'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => 1, 'discount_amount' => 7000, 'discount_reason' => 'Khách quen', 'discount_by' => $cashier->id]);
        $discount($owner, ['type' => 'amount', 'value' => 80000, 'reason' => 'Quá tay'])->assertSessionHasErrors('action');
        $discount($owner, ['type' => 'amount', 'value' => 20000, 'reason' => 'Bù món chậm'])->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.discounted']);

        $this->openShift($cashier);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid()])->assertSessionHasErrors('action');
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 50000, 'request_key' => (string) Str::uuid()])->assertRedirect('/staff');
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
        $this->actingAs($cashier)->get('/staff/orders/1/print')->assertOk()->assertSee('Giảm giá')->assertSee('−20.000')->assertSee('HÓA ĐƠN THANH TOÁN');
        $discount($owner, ['type' => 'amount', 'value' => 0])->assertSessionHasErrors('action');
    }

    public function test_owner_refunds_overpayment_after_cancel_and_after_close_with_cash_drawer_effect(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->openShift($cashier, 100000);
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1], ['product_id' => $productId, 'quantity' => 1]]]);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'open']);
        $refund = fn (User $user, array $data) => $this->actingAs($user)->post('/staff/orders/1/refund', $data + ['request_key' => (string) Str::uuid()]);

        $refund($cashier, ['method' => 'cash', 'amount' => 35000, 'reason' => 'Thử'])->assertForbidden();
        $refund($owner, ['method' => 'cash', 'amount' => 35000, 'reason' => 'Chưa dư'])->assertSessionHasErrors('action');
        $this->actingAs($cashier)->post('/staff/items/2/cancel', ['reason' => 'Hết sữa'])->assertRedirect();
        $this->actingAs($owner)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Khách trả dư')->assertSee('Hoàn tiền');
        $refund($owner, ['method' => 'cash', 'amount' => 40000, 'reason' => 'Quá mức'])->assertSessionHasErrors('action');
        $refund($owner, ['method' => 'cash', 'amount' => 35000, 'reason' => 'Hoàn món hủy'])->assertRedirect();
        $this->assertDatabaseHas('refunds', ['order_id' => 1, 'amount' => 35000, 'cash_shift_id' => 1, 'user_id' => $owner->id]);

        foreach (['preparing', 'ready', 'served'] as $status) {
            $this->actingAs($cashier)->post('/staff/items/1/status', ['status' => $status])->assertRedirect();
        }
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
        $refund($owner, ['method' => 'transfer', 'amount' => 35000, 'reason' => 'Khách phàn nàn'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
        $refund($owner, ['method' => 'cash', 'amount' => 1, 'reason' => 'Hết tiền'])->assertSessionHasErrors('action');
        $this->actingAs($owner)->get('/staff/orders/1')->assertOk()->assertSee('Đã hoàn tiền');

        $shift = DB::table('cash_shifts')->find(1);
        $this->assertSame(135000, CashDrawer::summary($shift)['expected']);
    }

    public function test_takeaway_order_gets_daily_number_is_prepaid_and_completes_when_handed_over(): void
    {
        [, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $this->actingAs($barista)->get('/staff/takeaway/new')->assertForbidden();
        $this->actingAs($cashier)->get('/staff/takeaway/new')->assertOk()->assertSee('Đơn mang đi mới')->assertSee('Cà phê thử');
        $payload = ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]];
        $this->actingAs($cashier)->post('/staff/takeaway', $payload)->assertRedirect('/staff/orders/1')->assertSessionHas('success', 'Đã tạo đơn mang đi số 1 và chuyển đến pha chế.');
        $this->actingAs($cashier)->post('/staff/takeaway', $payload)->assertRedirect('/staff/orders/1');
        $this->actingAs($cashier)->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]])->assertRedirect('/staff/orders/2');
        $this->assertDatabaseHas('orders', ['id' => 1, 'channel' => 'takeaway', 'pickup_number' => 1, 'table_session_id' => null]);
        $this->assertDatabaseHas('orders', ['id' => 2, 'pickup_number' => 2]);
        $this->assertDatabaseCount('table_sessions', 0);

        $this->actingAs($barista)->get('/staff/kitchen')->assertOk()->assertSee('Mang đi #1')->assertSee('Mang đi #2');
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('Đơn mang đi đang mở');
        $this->actingAs($cashier)->get('/staff/orders/1')->assertOk()->assertSee('Mang đi #1')->assertSee('Thu tiền');
        $this->actingAs($cashier)->get('/staff/batches/1/print')->assertOk()->assertSee('Mang đi #1');

        $this->openShift($cashier);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 35000, 'tendered' => 50000, 'request_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHas('success', 'Đã thu đủ tiền. Đơn sẽ hoàn tất khi giao hết món. Tiền thối khách: 15.000 ₫.');
        $this->actingAs($barista)->post('/staff/items/1/status', ['status' => 'preparing']);
        $this->actingAs($barista)->post('/staff/items/1/status', ['status' => 'ready']);
        $this->actingAs($cashier)->post('/staff/items/1/status', ['status' => 'served'])->assertSessionHas('success', 'Đã giao món. Đơn đã thanh toán đủ nên được hoàn tất.');
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'completed']);
        $this->actingAs($cashier)->get('/staff/orders')->assertOk()->assertSee('Mang đi #1')->assertSee('Mang đi #2');
        $this->actingAs($cashier)->get('/staff/orders?channel=takeaway&status=completed')->assertOk()->assertSee('Mang đi #1')->assertDontSee('Mang đi #2');
    }

    private function addTable(string $name, string $token): int
    {
        return DB::table('cafe_tables')->insertGetId([
            'name' => $name, 'live_name' => $name, 'qr_token' => $token, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_owner_edits_table_details_and_qr_shows_table_name(): void
    {
        [$tableId] = $this->setupCafe();
        $this->addTable('Bàn 02', 'second-token');
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/admin/tables/'.$tableId.'/update', ['name' => 'X'])->assertForbidden();
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/update', ['name' => 'Bàn 02'])->assertSessionHasErrors('name');
        $areaId = DB::table('areas')->insertGetId(['name' => 'Tầng 2', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($owner)->post('/admin/tables/'.$tableId.'/update', ['name' => 'Bàn Cửa Sổ', 'area_id' => $areaId, 'capacity' => 4])->assertRedirect();
        $this->assertDatabaseHas('cafe_tables', ['id' => $tableId, 'name' => 'Bàn Cửa Sổ', 'live_name' => 'Bàn Cửa Sổ', 'area_id' => $areaId, 'area' => 'Tầng 2', 'capacity' => 4]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.updated', 'subject_id' => $tableId]);
        $this->actingAs($owner)->get('/admin/tables/'.$tableId.'/qr.svg')->assertOk()->assertSee('Bàn Cửa Sổ', false);
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('4 chỗ');
    }

    public function test_table_qr_links_prefer_the_machine_lan_ip_while_running_locally(): void
    {
        [$tableId] = $this->setupCafe();
        $token = DB::table('cafe_tables')->where('id', $tableId)->value('qr_token');
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        config(['app.url' => 'http://127.0.0.1:8000', 'app.lan_ip' => '192.168.1.50']);

        $lanLink = 'http://192.168.1.50:8000/qr/'.$token;
        $this->assertSame($lanLink, TableQrCard::menuUrl($token));
        $this->actingAs($owner)->get('http://127.0.0.1:8000/admin/tables')->assertOk()
            ->assertDontSee('chỉ máy này mở được')->assertSee('data-qr-link="'.$lanLink.'"', false);
        $this->actingAs($owner)->get('http://127.0.0.1:8000/admin/tables/'.$tableId.'/qr.svg')->assertOk()
            ->assertSee(TableQrCard::modules($lanLink)['path'], false);
        $this->actingAs($owner)->get('http://192.168.1.77:8000/admin/settings')->assertOk()
            ->assertSee('Mạng nội bộ & mã QR', false)->assertSee('192.168.1.50')->assertSee('Tự động · IP máy trong mạng nội bộ')
            ->assertSee('http://192.168.1.50:8000/login')->assertSee('data-use-address="http://192.168.1.77:8000"', false);

        config(['app.url' => 'https://cafe.example.vn']);
        $this->assertSame('https://cafe.example.vn/qr/'.$token, TableQrCard::menuUrl($token));

        $settings = ['shop_name' => 'An Nam Café', 'cashier_discount_limit' => 10, 'kds_warn_minutes' => 10];
        $this->actingAs($cashier)->post('/admin/settings', $settings + ['qr_base_mode' => 'custom', 'qr_base_url' => 'http://10.0.0.5:8080'])->assertForbidden();
        $this->actingAs($owner)->post('/admin/settings', $settings + ['qr_base_mode' => 'custom', 'qr_base_url' => ''])->assertSessionHasErrors('qr_base_url');
        $this->actingAs($owner)->post('/admin/settings', $settings + ['qr_base_mode' => 'custom', 'qr_base_url' => 'ftp://10.0.0.5'])->assertSessionHasErrors('qr_base_url');
        $this->actingAs($owner)->post('/admin/settings', $settings + ['qr_base_mode' => 'custom', 'qr_base_url' => 'http://10.0.0.5:8080/'])->assertSessionHasNoErrors();
        $this->assertSame('http://10.0.0.5:8080/qr/'.$token, TableQrCard::menuUrl($token));

        $this->actingAs($owner)->post('/admin/settings', $settings + ['qr_base_mode' => 'custom', 'qr_base_url' => 'http://127.0.0.1:8000'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get('/admin/tables')->assertOk()->assertSee('chỉ máy này mở được');
        $this->actingAs($owner)->get('/admin/settings')->assertOk()->assertSee('Chỉ máy này mở được');
    }

    public function test_guest_calls_staff_and_requests_bill_once_and_requests_clear_when_table_closes(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->from('/qr/test-token')->post('/qr/test-token/request', ['type' => 'request_bill'])->assertRedirect('/qr/test-token')->assertSessionHasErrors('action');
        $this->from('/qr/test-token')->post('/qr/test-token/request', ['type' => 'call_staff'])->assertSessionHas('guest_notice', 'Đã gọi nhân viên. Nhân viên sẽ đến ngay.');
        $this->from('/qr/test-token')->post('/qr/test-token/request', ['type' => 'call_staff'])->assertSessionHas('guest_notice', 'Yêu cầu đã được gửi trước đó, nhân viên đang đến.');
        $this->assertDatabaseCount('service_requests', 1);
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('Khách đang gọi')->assertSee('Gọi nhân viên');
        $this->actingAs($cashier)->post('/staff/requests/1/done')->assertRedirect();
        $this->assertDatabaseHas('service_requests', ['id' => 1, 'status' => 'done', 'handled_by' => $cashier->id]);
        $this->actingAs($cashier)->post('/staff/requests/1/done')->assertSessionHasErrors('action');

        $this->servedCounterOrder($cashier, $tableId, $productId, 1);
        $this->post('/qr/test-token/request', ['type' => 'request_bill'])->assertSessionHas('guest_notice');
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('data-status="bill"', false);
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Yêu cầu thanh toán');
        $this->openShift($cashier);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 35000, 'request_key' => (string) Str::uuid()])->assertRedirect('/staff');
        $this->assertDatabaseHas('service_requests', ['id' => 2, 'status' => 'done']);
        $this->get('/qr/test-token')->assertOk()->assertSee('Gọi nhân viên')->assertSee('Yêu cầu thanh toán');
    }

    public function test_cashier_transfers_a_table_to_a_free_table_and_merges_into_a_serving_table(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $secondId = $this->addTable('Bàn 02', 'second-token');
        $thirdId = $this->addTable('Bàn 03', 'third-token');
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $receipt = $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect();

        $this->actingAs($barista)->post('/staff/tables/'.$tableId.'/move', ['target_table_id' => $secondId])->assertForbidden();
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/move', ['target_table_id' => $secondId])->assertRedirect('/staff/tables/'.$secondId)
            ->assertSessionHas('success', 'Đã chuyển khách từ Bàn 01 sang Bàn 02.');
        $this->assertDatabaseHas('table_sessions', ['id' => 1, 'cafe_table_id' => $secondId, 'closed_at' => null]);
        $this->get($receipt->headers->get('Location'))->assertOk()->assertSee('Bàn 02');
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Bàn đang trống');

        $this->actingAs($cashier)->post('/staff/tables/'.$thirdId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]]);
        $this->openShift($cashier);
        $this->actingAs($cashier)->post('/staff/orders/2/pay', ['method' => 'cash', 'amount' => 20000, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/tables/'.$thirdId.'/move', ['target_table_id' => $secondId])->assertRedirect('/staff/tables/'.$secondId)
            ->assertSessionHas('success', 'Đã gộp Bàn 03 vào Bàn 02.');
        $this->assertDatabaseHas('orders', ['id' => 2, 'status' => 'merged']);
        $this->assertDatabaseHas('order_batches', ['id' => 2, 'order_id' => 1]);
        $this->assertDatabaseHas('payments', ['order_id' => 1, 'amount' => 20000]);
        $this->assertSame(['payable' => 105000, 'outstanding' => 85000], array_intersect_key(OrderLedger::summary(DB::table('orders')->find(1)), ['payable' => 0, 'outstanding' => 0]));
        $this->assertDatabaseHas('table_sessions', ['cafe_table_id' => $thirdId, 'status' => 'closed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'table.merged']);
        $this->actingAs($cashier)->post('/staff/tables/'.$secondId.'/move', ['target_table_id' => $secondId])->assertSessionHasErrors(['action' => 'Hãy chọn một bàn khác.']);
    }

    public function test_barista_screen_groups_batches_marks_add_ons_late_tickets_and_recent_cancellations(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $order = fn (int $quantity, string $note = '') => $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', [
            'request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => $quantity, 'note' => $note]],
        ])->assertRedirect();
        $order(1, 'Ít ngọt');
        $order(2);
        DB::table('order_batches')->where('id', 1)->update(['confirmed_at' => now()->subMinutes(12)]);

        $page = $this->actingAs($barista)->get('/staff/kitchen')->assertOk()
            ->assertSeeInOrder(['Lượt #1', 'Ít ngọt', 'Lượt #2', 'Gọi thêm'])->assertSee('ticket-late', false)->assertSee('Chờ pha: 3');
        $this->assertSame(1, substr_count($page->getContent(), 'Gọi thêm'));

        $this->actingAs($barista)->post('/staff/batches/2/advance', ['status' => 'ready'])->assertSessionHasErrors(['action' => 'Không còn món nào cần chuyển trạng thái trong lượt này.']);
        $this->actingAs($barista)->post('/staff/batches/2/advance', ['status' => 'preparing'])->assertSessionHas('success', 'Đã bắt đầu pha 1 món.');
        $this->assertDatabaseHas('order_items', ['id' => 2, 'status' => 'preparing']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'batch.preparing', 'subject_id' => 2]);

        $this->actingAs($cashier)->post('/staff/items/2/cancel', ['reason' => 'Khách đổi ý'])->assertRedirect();
        $this->actingAs($barista)->get('/staff/kitchen')->assertOk()->assertSee('Món vừa bị hủy')->assertSee('Khách đổi ý')->assertDontSee('Lượt #2');
        DB::table('order_items')->where('id', 2)->update(['cancelled_at' => now()->subMinutes(20)]);
        $this->actingAs($barista)->get('/staff/kitchen')->assertOk()->assertDontSee('Món vừa bị hủy');
    }

    public function test_pulse_changes_when_new_work_arrives_and_requires_login(): void
    {
        [, $productId] = $this->setupCafe();
        $barista = User::factory()->create(['role' => 'barista']);
        $this->getJson('/staff/pulse')->assertUnauthorized();
        $before = $this->actingAs($barista)->getJson('/staff/pulse')->assertOk()->assertJsonStructure(['state', 'alert'])->json();
        $this->assertSame($before, $this->actingAs($barista)->getJson('/staff/pulse')->json());

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        $afterOrder = $this->actingAs($barista)->getJson('/staff/pulse')->json();
        $this->assertNotSame($before['alert'], $afterOrder['alert']);
        $this->assertNotSame($before['state'], $afterOrder['state']);

        $this->post('/qr/test-token/request', ['type' => 'call_staff']);
        $this->assertNotSame($afterOrder['alert'], $this->actingAs($barista)->getJson('/staff/pulse')->json('alert'));
    }

    public function test_owner_purchases_by_pack_tracks_average_cost_waste_and_stocktake(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/ingredients', ['name' => 'Sữa tươi', 'unit' => 'ml', 'low_stock' => 500, 'purchase_unit' => 'hộp', 'purchase_factor' => 1000])->assertRedirect();
        $milkId = DB::table('ingredients')->value('id');
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/purchase', ['quantity' => 2, 'unit_choice' => 'purchase', 'total_cost' => 60000])
            ->assertSessionHas('success', 'Đã nhập 2.000 ml Sữa tươi. Giá vốn bình quân: 30 ₫/ml.');
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/purchase', ['quantity' => 1000, 'unit_choice' => 'base', 'total_cost' => 36000, 'note' => 'Đại lý A']);
        $this->assertDatabaseHas('ingredients', ['id' => $milkId, 'stock_milli' => 3000000]);
        $this->assertSame('32.0000', number_format((float) DB::table('ingredients')->where('id', $milkId)->value('avg_cost'), 4, '.', ''));
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $milkId, 'type' => 'purchase', 'change_milli' => 1000000, 'reason' => 'Nhập 1.000 ml · 36.000 ₫ · Đại lý A']);

        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $milkId, 'quantity' => 100]);
        $this->actingAs($owner)->get('/admin/inventory')->assertOk()->assertSee('1 hộp = 1.000 ml')->assertSee('~3.200 ₫')->assertSee('lãi gộp 91%');

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]]);
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/adjust', ['type' => 'stocktake', 'quantity' => 100])
            ->assertSessionHasErrors(['action' => 'Kho phải còn ít nhất 200 ml đang giữ cho món đã xác nhận. Hãy pha xong hoặc hủy món trước.']);
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/adjust', ['type' => 'waste', 'quantity' => 250, 'reason' => 'Sữa hết hạn'])
            ->assertSessionHas('success', 'Đã ghi hao hụt 250 ml Sữa tươi.');
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/adjust', ['type' => 'stocktake', 'quantity' => 2700])
            ->assertSessionHas('success', 'Đã kiểm kê Sữa tươi: chênh lệch −50 ml.');
        $this->assertDatabaseHas('ingredients', ['id' => $milkId, 'stock_milli' => 2700000, 'reserved_milli' => 200000]);
        $this->assertDatabaseHas('stock_movements', ['type' => 'waste', 'change_milli' => -250000, 'reason' => 'Sữa hết hạn']);
        $this->assertDatabaseHas('stock_movements', ['type' => 'stocktake', 'change_milli' => -50000]);

        $this->actingAs($owner)->post('/staff/items/1/status', ['status' => 'preparing']);
        $this->assertDatabaseHas('stock_movements', ['type' => 'consume', 'change_milli' => -200000, 'unit_cost' => 32]);
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/purchase', ['quantity' => 1, 'unit_choice' => 'base', 'total_cost' => 10])->assertRedirect();
        DB::table('ingredients')->where('id', $milkId)->update(['purchase_unit' => null, 'purchase_factor' => null]);
        $this->actingAs($owner)->post('/admin/ingredients/'.$milkId.'/purchase', ['quantity' => 1, 'unit_choice' => 'purchase', 'total_cost' => 10])
            ->assertSessionHasErrors(['action' => 'Nguyên liệu này chưa khai báo đơn vị nhập hàng.']);
        $this->actingAs(User::factory()->create(['role' => 'cashier']))->post('/admin/ingredients/'.$milkId.'/purchase', ['quantity' => 1, 'unit_choice' => 'base', 'total_cost' => 1])->assertForbidden();
    }

    public function test_size_specific_and_topping_recipes_drive_reservations(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $sizeM = DB::table('product_sizes')->insertGetId(['product_id' => $productId, 'name' => 'M', 'price' => 35000, 'created_at' => now(), 'updated_at' => now()]);
        $sizeL = DB::table('product_sizes')->insertGetId(['product_id' => $productId, 'name' => 'L', 'price' => 45000, 'created_at' => now(), 'updated_at' => now()]);
        $toppingId = DB::table('product_toppings')->insertGetId(['product_id' => $productId, 'name' => 'Thạch', 'price' => 5000, 'created_at' => now(), 'updated_at' => now()]);
        $otherProduct = DB::table('products')->insertGetId(['name' => 'Trà', 'category' => 'Trà', 'price' => 20000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $otherSize = DB::table('product_sizes')->insertGetId(['product_id' => $otherProduct, 'name' => 'M', 'price' => 20000, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Cà phê hạt' => 'g', 'Thạch' => 'g', 'Đường' => 'g'] as $name => $unit) {
            $this->actingAs($owner)->post('/admin/ingredients', ['name' => $name, 'unit' => $unit, 'low_stock' => 0]);
        }
        [$coffeeId, $jellyId, $sugarId] = DB::table('ingredients')->orderBy('id')->pluck('id')->all();
        foreach ([$coffeeId, $jellyId, $sugarId] as $ingredientId) {
            $this->actingAs($owner)->post('/admin/ingredients/'.$ingredientId.'/purchase', ['quantity' => 1000, 'unit_choice' => 'base', 'total_cost' => 100000]);
        }
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $coffeeId, 'quantity' => 20]);
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => $sugarId, 'quantity' => 10]);
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'product_size_id' => $sizeL, 'ingredient_id' => $coffeeId, 'quantity' => 30]);
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'product_size_id' => $otherSize, 'ingredient_id' => $coffeeId, 'quantity' => 5])->assertSessionHasErrors('product_size_id');
        $this->actingAs($owner)->post('/admin/topping-recipes', ['product_topping_id' => $toppingId, 'ingredient_id' => $jellyId, 'quantity' => 15])->assertRedirect();
        $this->actingAs($owner)->get('/admin/inventory')->assertOk()->assertSee('Size L:')->assertSee('có topping')->assertSee(route('admin.products.edit', $productId).'#cong-thuc');
        $this->actingAs($owner)->get('/admin/products/'.$productId)->assertOk()->assertSee('Công thức pha chế')->assertSee('Size L')->assertSee('riêng')->assertSee('30 g')->assertSee('Thạch · 15 g');
        $this->actingAs($owner)->from('/admin/products/'.$productId)->post('/admin/recipes', ['return_to' => 'recipe', 'product_id' => $productId, 'ingredient_id' => $sugarId, 'quantity' => 10])
            ->assertRedirect('/admin/products/'.$productId.'#cong-thuc');

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [
            ['product_id' => $productId, 'size_id' => $sizeM, 'quantity' => 1],
            ['product_id' => $productId, 'size_id' => $sizeL, 'topping_ids' => [$toppingId], 'quantity' => 2],
        ]])->assertRedirect();
        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 1, 'ingredient_id' => $coffeeId, 'quantity_milli' => 20000]);
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 2, 'ingredient_id' => $coffeeId, 'quantity_milli' => 60000]);
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 2, 'ingredient_id' => $sugarId, 'quantity_milli' => 20000]);
        $this->assertDatabaseHas('stock_reservations', ['order_item_id' => 2, 'ingredient_id' => $jellyId, 'quantity_milli' => 30000]);
        $this->assertDatabaseHas('ingredients', ['id' => $coffeeId, 'reserved_milli' => 80000]);
        $this->actingAs($owner)->post('/staff/batches/1/advance', ['status' => 'preparing'])->assertSessionHas('success', 'Đã bắt đầu pha 2 món.');
        $this->assertDatabaseHas('ingredients', ['id' => $coffeeId, 'stock_milli' => 920000, 'reserved_milli' => 0]);
        $this->assertDatabaseHas('ingredients', ['id' => $jellyId, 'stock_milli' => 970000, 'reserved_milli' => 0]);
    }

    public function test_owner_manages_drink_options_and_guest_choices_reach_the_bar(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $sugar = DB::table('option_groups')->where('name', 'Đường')->value('id');
        $ice = DB::table('option_groups')->where('name', 'Đá')->value('id');
        $halfSugar = DB::table('option_values')->where('name', '50% đường')->value('id');
        $noSugar = DB::table('option_values')->where('name', 'Không đường')->value('id');
        $hot = DB::table('option_values')->where('name', 'Nóng')->value('id');

        $this->actingAs(User::factory()->create(['role' => 'cashier']))->get('/admin/options')->assertForbidden();
        $this->actingAs($owner)->get('/admin/options')->assertOk()->assertSee('Nhiệt độ')->assertSee('Không đường');
        $this->get('/qr/test-token')->assertOk()->assertSee('data-configurable="0"', false);
        $this->actingAs($owner)->get('/staff/takeaway/new')->assertOk()->assertSee('data-simple="1"', false);
        $this->actingAs($owner)->post('/admin/options/assign', ['assignments' => [$productId => [$sugar, $ice]]])->assertSessionHas('success', 'Đã lưu tùy chọn cho 1 món.');
        $this->assertDatabaseCount('product_option_groups', 2);
        $this->get('/qr/test-token')->assertOk()->assertSee('50% đường')->assertSee('Ít đá')->assertDontSee('Nóng')
            ->assertSee('data-configurable="1"', false)->assertSee('Đường, Đá');
        $this->actingAs($owner)->get('/staff/takeaway/new')->assertOk()->assertSee('data-simple="0"', false)->assertDontSee('data-simple="1"', false);

        $bad = fn (array $optionIds) => $this->from('/qr/test-token/cart')->post('/qr/test-token/order', [
            'request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1, 'option_value_ids' => $optionIds]],
        ]);
        $bad([$halfSugar, $noSugar])->assertSessionHasErrors(['action' => 'Chỉ chọn một lựa chọn cho mục Đường.']);
        $bad([$hot])->assertSessionHasErrors(['action' => 'Tùy chọn đã chọn không còn áp dụng cho món này.']);
        $this->assertDatabaseCount('order_batches', 0);

        $payload = ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1, 'option_value_ids' => [$halfSugar]]]];
        $first = $this->post('/qr/test-token/order', $payload)->assertRedirect();
        $this->post('/qr/test-token/order', $payload)->assertRedirect($first->headers->get('Location'));
        $changed = $payload;
        $changed['items'][0]['option_value_ids'] = [$noSugar];
        $this->post('/qr/test-token/order', $changed)->assertSessionHasErrors('action');
        $this->assertDatabaseCount('order_batches', 1);
        $item = DB::table('order_items')->first();
        $this->assertSame([['group' => 'Đường', 'value' => '50% đường'], ['group' => 'Đá', 'value' => 'Đá bình thường']], json_decode($item->options_snapshot, true));
        $this->get($first->headers->get('Location'))->assertOk()->assertSee('50% đường · Đá bình thường');

        $this->actingAs($owner)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->actingAs($owner)->get('/staff/kitchen')->assertOk()->assertSee('50% đường');
        $this->actingAs($owner)->get('/staff/batches/1/print')->assertOk()->assertSee('50% đường · Đá bình thường');

        $bad([$halfSugar, $halfSugar])->assertSessionHasErrors(['action' => 'Tùy chọn đã chọn không còn áp dụng cho món này.']);
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [
            ['product_id' => $productId, 'quantity' => 1, 'option_value_ids' => [$halfSugar], 'note' => 'Ly 1'],
            ['product_id' => $productId, 'quantity' => 2, 'option_value_ids' => [$halfSugar], 'note' => 'Ly 2'],
        ]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('order_batches', 2);
    }

    public function test_option_values_keep_one_default_and_new_groups_can_be_created(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $defaultSugar = DB::table('option_values')->where('name', '100% đường')->value('id');
        $lessSugar = DB::table('option_values')->where('name', '70% đường')->value('id');
        $this->actingAs($owner)->post('/admin/options/values/'.$defaultSugar, ['action' => 'toggle'])
            ->assertSessionHasErrors(['action' => 'Không tắt được lựa chọn mặc định. Hãy chọn mặc định khác trước.']);
        $this->actingAs($owner)->post('/admin/options/values/'.$lessSugar, ['action' => 'default'])->assertSessionHas('success');
        $this->assertDatabaseHas('option_values', ['id' => $lessSugar, 'is_default' => true]);
        $this->assertDatabaseHas('option_values', ['id' => $defaultSugar, 'is_default' => false]);
        $this->actingAs($owner)->post('/admin/options/values/'.$defaultSugar, ['action' => 'toggle'])->assertSessionHas('success', 'Đã tắt “100% đường”.');

        $this->actingAs($owner)->post('/admin/options/groups', ['name' => 'Sữa', 'values' => "Bình thường\nNhiều sữa, Ít sữa"])->assertSessionHas('success');
        $milkGroup = DB::table('option_groups')->where('name', 'Sữa')->value('id');
        $this->assertSame(['Bình thường', 'Nhiều sữa', 'Ít sữa'], DB::table('option_values')->where('option_group_id', $milkGroup)->orderBy('sort_order')->pluck('name')->all());
        $this->assertDatabaseHas('option_values', ['option_group_id' => $milkGroup, 'name' => 'Bình thường', 'is_default' => true]);
        $this->actingAs($owner)->post('/admin/options/groups/'.$milkGroup.'/values', ['name' => 'Nhiều sữa'])->assertSessionHasErrors('name');
    }

    public function test_owner_turns_on_two_factor_and_sign_in_needs_a_fresh_code_or_recovery_code(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'email' => 'owner@example.test', 'password' => 'correct-horse-battery']);
        $this->actingAs($owner)->get('/account/two-factor')->assertOk()->assertSee('Khóa thủ công');
        $secret = session('two_factor.setup_secret');
        $step = Totp::step();
        $this->actingAs($owner)->post('/account/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($owner)->post('/account/two-factor', ['code' => Totp::code($secret, $step)])->assertRedirect('/account/two-factor')->assertSessionHas('recovery_codes');
        $recoveryCodes = session('recovery_codes');
        $this->assertCount(8, $recoveryCodes);
        $this->assertNotNull($owner->fresh()->two_factor_confirmed_at);
        $this->assertNotSame($secret, $owner->fresh()->two_factor_secret);

        $this->post('/logout');
        $this->assertGuest();
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'correct-horse-battery'])->assertRedirect('/login/two-factor');
        $this->assertGuest();
        $this->from('/login/two-factor')->post('/login/two-factor', ['code' => Totp::code($secret, $step)])->assertSessionHasErrors('code');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.two_factor_failed', 'subject_id' => $owner->id]);
        $this->post('/login/two-factor', ['code' => Totp::code($secret, $step + 1)])->assertRedirect('/staff');
        $this->assertAuthenticatedAs($owner);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'user_id' => $owner->id]);

        $this->post('/logout');
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'correct-horse-battery']);
        $this->post('/login/two-factor', ['code' => Totp::code($secret, $step + 1)])->assertSessionHasErrors('code');
        $this->post('/login/two-factor', ['code' => strtolower($recoveryCodes[0])])->assertRedirect('/staff');
        $this->assertAuthenticatedAs($owner);
        $this->post('/logout');
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'correct-horse-battery']);
        $this->post('/login/two-factor', ['code' => $recoveryCodes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->get('/login/two-factor')->assertOk();
        $this->travel(TwoFactorController::CHALLENGE_MINUTES + 1)->minutes();
        $this->get('/login/two-factor')->assertRedirect('/login');
    }

    public function test_owner_without_two_factor_is_sent_to_setup_when_the_shop_requires_it(): void
    {
        config(['cafe.require_owner_2fa' => true]);
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($owner)->get('/admin')->assertRedirect('/account/two-factor');
        $this->actingAs($owner)->get('/staff')->assertRedirect('/account/two-factor');
        $this->actingAs($cashier)->get('/staff')->assertOk();
        $owner->forceFill(['two_factor_secret' => Crypt::encryptString(Totp::generateSecret()), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($owner->fresh())->get('/admin')->assertOk();
    }

    /**
     * Point mail at a configured Gmail account and collect each 6-digit code that would be emailed.
     *
     * @param  array<int, string>  $codes
     */
    private function captureEmailCodes(array &$codes): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'annamcafe@gmail.com', 'mail.mailers.smtp.username' => 'annamcafe@gmail.com', 'mail.mailers.smtp.password' => 'app-password']);
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$codes) {
            preg_match('/\b(\d{6})\b/', $text, $matches);
            $codes[] = $matches[1];

            return null;
        });
    }

    public function test_owner_verifies_email_before_using_one_time_email_codes_at_sign_in(): void
    {
        $sentCodes = [];
        $this->captureEmailCodes($sentCodes);
        $secret = Totp::generateSecret();
        $owner = User::factory()->create(['role' => 'owner', 'email' => 'mail-owner@example.test', 'password' => 'correct-horse-battery']);
        $owner->forceFill(['two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => now()])->save();

        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'chuquan@gmail.com', 'current_password' => 'wrong', 'code' => Totp::code($secret, Totp::step())])->assertSessionHasErrors('current_password');
        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'chuquan@gmail.com', 'current_password' => 'correct-horse-battery', 'code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'chuquan@gmail.com', 'current_password' => 'correct-horse-battery', 'code' => Totp::code($secret, Totp::step())])->assertSessionHas('success');
        $this->assertNull($owner->fresh()->two_factor_email);
        $this->post('/account/two-factor/email/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/account/two-factor/email/verify', ['code' => $sentCodes[0]])->assertSessionHas('success');
        $this->assertSame('chuquan@gmail.com', $owner->fresh()->two_factor_email);
        $this->get('/account/two-factor')->assertOk()->assertSee('chuquan@gmail.com')->assertDontSee('SMS');

        $this->post('/logout');
        $this->post('/login', ['email' => $owner->email, 'password' => 'correct-horse-battery'])->assertRedirect('/login/two-factor');
        $this->get('/login/two-factor')->assertSee('ch•••@gmail.com');
        $this->post('/login/two-factor/email')->assertSessionHas('success');
        $this->post('/login/two-factor/email')->assertSessionHasErrors('code');
        $this->post('/login/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/login/two-factor', ['code' => $sentCodes[1]])->assertRedirect('/staff');
        $this->assertAuthenticatedAs($owner);
        $this->post('/logout');
        $this->post('/login', ['email' => $owner->email, 'password' => 'correct-horse-battery']);
        $this->post('/login/two-factor', ['code' => $sentCodes[1]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_email_can_be_the_first_factor_setup_without_scanning_a_qr_code(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'password' => 'correct-horse-battery']);
        $data = ['otp_email' => 'chuquan@gmail.com', 'current_password' => 'correct-horse-battery'];
        config(['mail.default' => 'log']);
        $this->actingAs($owner)->get('/account/two-factor')->assertOk()
            ->assertSee('Máy chủ chưa có hộp thư gửi mã')
            ->assertSee('Hộp thư gửi mã')
            ->assertSee('<button type="submit" class="btn btn-primary">Gửi mã xác nhận</button>', false);
        $this->post('/account/two-factor/email', $data)->assertSessionHasErrors('otp_email')
            ->assertSessionHas('_old_input.otp_email', $data['otp_email'])
            ->assertSessionMissing('_old_input.current_password');
        $this->assertNull($owner->fresh()->two_factor_confirmed_at);

        $sentCodes = [];
        $this->captureEmailCodes($sentCodes);
        $this->post('/account/two-factor/email', $data)->assertSessionHas('success');
        $this->assertNull($owner->fresh()->two_factor_confirmed_at);
        $this->post('/account/two-factor/email/verify', ['code' => $sentCodes[0]])->assertSessionHas('recovery_codes');
        $recoveryCodes = session('recovery_codes');
        $this->assertCount(8, $recoveryCodes);
        $this->assertNull($owner->fresh()->two_factor_secret);
        $this->assertNotNull($owner->fresh()->two_factor_confirmed_at);
        $this->post('/account/two-factor/email/remove', ['current_password' => $data['current_password'], 'code' => $recoveryCodes[0]])->assertSessionHasErrors('code');
        $this->assertNotNull($owner->fresh()->two_factor_email);
        $this->post('/logout');
        $this->post('/login', ['email' => $owner->email, 'password' => $data['current_password']])->assertRedirect('/login/two-factor');
        $this->post('/login/two-factor', ['code' => $recoveryCodes[1]])->assertRedirect('/staff');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_daily_report_counts_real_sales_cost_and_exports_csv(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($owner)->post('/admin/ingredients', ['name' => 'Cà phê hạt', 'unit' => 'g', 'low_stock' => 0]);
        $this->actingAs($owner)->post('/admin/ingredients/1/purchase', ['quantity' => 1000, 'unit_choice' => 'base', 'total_cost' => 300000]);
        $this->actingAs($owner)->post('/admin/recipes', ['product_id' => $productId, 'ingredient_id' => 1, 'quantity' => 20]);
        $this->servedCounterOrder($cashier, $tableId, $productId, 2);
        $this->openShift($cashier);
        $this->actingAs($owner)->post('/staff/orders/1/discount', ['type' => 'amount', 'value' => 10000, 'reason' => 'Khách quen']);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 60000, 'request_key' => (string) Str::uuid()])->assertRedirect('/staff');
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        $this->actingAs($cashier)->post('/staff/items/2/cancel', ['reason' => 'Hết sữa']);

        $this->actingAs($cashier)->get('/admin/reports')->assertForbidden();
        $page = $this->actingAs($owner)->get('/admin/reports')->assertOk();
        $page->assertViewHas('summary', fn (array $summary) => $summary['orders'] === 1 && $summary['gross'] === 70000 && $summary['discounts'] === 10000
            && $summary['net_sales'] === 60000 && $summary['collected_cash'] === 60000 && $summary['cogs'] === 12000 && $summary['gross_profit'] === 48000);
        $page->assertSee('Cà phê thử')->assertSee('Hết sữa')->assertSee('Khách quen')->assertSee('Tại bàn · 1 đơn');
        $this->actingAs($owner)->get('/admin/reports?from=2020-01-02&to=2020-01-01')->assertSessionHasErrors('to');

        $csv = $this->actingAs($owner)->get('/admin/reports?export=daily')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString(now()->toDateString().',1,70000,10000,0,60000,0', $csv);
        $products = $this->actingAs($owner)->get('/admin/reports?export=products')->streamedContent();
        $this->assertStringContainsString('"Cà phê thử",2,70000', $products);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.exported']);
    }

    public function test_audit_log_lists_sign_ins_and_price_changes_with_before_and_after(): void
    {
        [, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner', 'email' => 'boss@example.test']);
        $this->post('/login', ['email' => 'boss@example.test', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->actingAs($owner)->post('/admin/products/'.$productId.'/update', ['name' => 'Cà phê thử', 'category_id' => DB::table('categories')->value('id'), 'price' => 39000, 'available' => 1])->assertRedirect();
        $log = DB::table('audit_logs')->where('action', 'product.updated')->first();
        $this->assertSame(['from' => 35000, 'to' => 39000], json_decode($log->details, true)['changes']['price']);

        $this->actingAs(User::factory()->create(['role' => 'cashier']))->get('/admin/audit-logs')->assertForbidden();
        $this->actingAs($owner)->get('/admin/audit-logs')->assertOk()->assertSee('Đăng nhập sai')->assertSee('Sửa món')->assertSee('Giá: 35.000 ₫ → 39.000 ₫');
        $this->actingAs($owner)->get('/admin/audit-logs?action=auth.')->assertOk()->assertSee('Đăng nhập sai')->assertDontSee('Sửa món');
        $this->actingAs($owner)->get('/admin/audit-logs?user_id='.$owner->id)->assertOk()->assertSee('Sửa món')->assertDontSee('Đăng nhập sai');
    }

    public function test_floor_board_groups_tables_by_area_and_shows_what_each_table_needs(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $areaId = DB::table('areas')->insertGetId(['name' => 'Sân vườn', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $gardenId = $this->addTable('Sân 01', 'garden-token');
        $closedId = $this->addTable('Sân 02', 'closed-token');
        $readyId = $this->addTable('Sân 03', 'ready-token');
        DB::table('cafe_tables')->whereIn('id', [$gardenId, $closedId, $readyId])->update(['area_id' => $areaId, 'area' => 'Sân vườn']);
        DB::table('cafe_tables')->where('id', $closedId)->update(['active' => false]);

        $board = fn (): array => TableBoard::build();
        $statusOf = fn (array $built, int $id): string => $built['areas']->flatMap->tables->firstWhere('id', $id)->status;
        $built = $board();
        $this->assertSame(['Sân vườn', 'Chưa xếp khu vực'], $built['areas']->pluck('name')->all());
        $this->assertSame('free', $statusOf($built, $gardenId));
        $this->assertSame('inactive', $statusOf($built, $closedId));

        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]])->assertRedirect();
        $this->assertSame('new_order', $statusOf($board(), $tableId));
        $this->post('/qr/test-token/request', ['type' => 'call_staff']);
        $this->assertSame('call', $statusOf($board(), $tableId));
        $this->actingAs($cashier)->post('/staff/requests/1/done');
        $this->actingAs($cashier)->post('/staff/batches/1/confirm');
        $built = $board();
        $table = $built['areas']->flatMap->tables->firstWhere('id', $tableId);
        $this->assertSame('preparing', $table->status);
        $this->assertSame(70000, $table->outstanding);
        $this->assertSame(2, $table->items_open);

        $this->actingAs($cashier)->post('/staff/tables/'.$readyId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
        $itemId = DB::table('order_items')->max('id');
        foreach (['preparing', 'ready'] as $status) {
            $this->actingAs($barista)->post('/staff/items/'.$itemId.'/status', ['status' => $status]);
        }
        $this->assertSame('ready', $statusOf($board(), $readyId));
        $this->actingAs($cashier)->post('/staff/items/'.$itemId.'/status', ['status' => 'served']);
        $this->assertSame('serving', $statusOf($board(), $readyId));
        $this->post('/qr/ready-token/request', ['type' => 'request_bill']);
        $built = $board();
        $this->assertSame('bill', $statusOf($built, $readyId));
        $this->assertSame(1, $built['counts']['bill']);
        $this->assertSame(1, $built['counts']['free']);

        $this->actingAs($barista)->get('/staff/floor')->assertForbidden();
        $this->actingAs($cashier)->get('/staff/floor')->assertOk()
            ->assertSeeInOrder(['Sân vườn', 'Sân 01', 'Sân 02', 'Sân 03', 'Chưa xếp khu vực', 'Bàn 01'])
            ->assertSee('Yêu cầu thanh toán')->assertSee('35.000 ₫')->assertSee('data-status="inactive"', false);
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertSee('Sơ đồ bàn')->assertSee('data-status="preparing"', false);
    }

    public function test_sample_shop_seed_builds_areas_menu_details_and_stock_once(): void
    {
        $this->seed(DemoCafeSeeder::class);
        $oldToken = DB::table('cafe_tables')->where('name', 'Bàn Mẫu 01')->value('qr_token');
        $this->seed(SampleShopSeeder::class);
        $counts = fn (): array => collect(['areas', 'cafe_tables', 'ingredients', 'product_sizes', 'product_toppings', 'product_recipes', 'topping_recipes', 'product_option_groups', 'stock_movements'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
        $first = $counts();
        $this->seed(SampleShopSeeder::class);
        $this->assertSame($first, $counts());

        $this->assertSame(['Tầng 1', 'Tầng 2 máy lạnh', 'Sân vườn', 'Ban công'], DB::table('areas')->orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(24, $first['cafe_tables']);
        $this->assertSame(0, DB::table('cafe_tables')->where('is_demo', true)->count() + DB::table('products')->where('is_demo', true)->count());
        $this->assertDatabaseHas('cafe_tables', ['name' => 'Bàn 101', 'qr_token' => $oldToken, 'area' => 'Tầng 1']);
        $this->assertSame(0, DB::table('products')->whereNull('image_path')->count());
        $this->assertSame(0, DB::table('ingredients')->where('stock_milli', '<=', 0)->count());
        $phin = DB::table('products')->where('name', 'Cà phê phin nóng/đá')->first();
        $large = DB::table('product_sizes')->where('product_id', $phin->id)->where('name', 'L')->first();
        $this->assertSame($phin->price + 10000, (int) $large->price);
        $this->assertGreaterThan(Stock::estimatedCost($phin->id), Stock::estimatedCost($phin->id, $large->id));
        $this->assertGreaterThan(0, Stock::estimatedCost($phin->id));

        $this->get('/qr/'.$oldToken)->assertOk()->assertSee('Bàn 101')->assertSee('☕ Cà phê')->assertSee('L · 35.000 ₫')->assertSee('Thêm shot espresso')->assertDontSee('Trải nghiệm mẫu');
    }

    public function test_error_pages_use_the_shop_messages_instead_of_the_framework_defaults(): void
    {
        $this->get('/khong-co-trang-nay')->assertNotFound()->assertSee('Không tìm thấy trang')->assertSee('Về trang chính');
        $this->actingAs(User::factory()->create(['role' => 'barista']))->get('/admin/settings')->assertForbidden()->assertSee('Bạn không có quyền vào trang này');
    }

    /**
     * Add another active table with its own QR token.
     */
    private function extraTable(string $name, string $token): int
    {
        return DB::table('cafe_tables')->insertGetId([
            'name' => $name, 'live_name' => $name, 'qr_token' => $token, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_joined_tables_order_onto_one_bill_and_go_free_when_it_is_paid(): void
    {
        [$hostId, $productId] = $this->setupCafe();
        $joinedId = $this->extraTable('Bàn 02', 'second-token');
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);

        $this->actingAs($barista)->post('/staff/tables/'.$hostId.'/join', ['table_ids' => [$joinedId]])->assertForbidden();
        $this->actingAs($cashier)->post('/staff/tables/'.$hostId.'/join', ['table_ids' => [$joinedId]])->assertRedirect('/staff/tables/'.$hostId);
        $sessionId = DB::table('table_sessions')->where('cafe_table_id', $hostId)->whereNull('closed_at')->value('id');
        $this->assertSame($sessionId, DB::table('cafe_tables')->where('id', $joinedId)->value('joined_session_id'));

        $this->post('/qr/second-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]])->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('table_sessions', 1);
        $this->assertSame(2, DB::table('order_batches')->where('order_id', DB::table('orders')->value('id'))->count());

        $this->actingAs($cashier)->get('/staff/tables/'.$joinedId)->assertRedirect('/staff/tables/'.$hostId);
        $this->actingAs($cashier)->get('/staff/tables/'.$hostId)->assertOk()->assertSee('Bàn 01 + Bàn 02')->assertSee('Ghép chung');
        $this->actingAs($cashier)->get('/staff/floor')->assertOk()->assertSee('data-status="joined"', false)->assertSee('Chung với Bàn 01');

        $this->actingAs($cashier)->post('/staff/tables/'.$joinedId.'/unjoin')->assertRedirect('/staff/tables/'.$hostId);
        $this->assertNull(DB::table('cafe_tables')->where('id', $joinedId)->value('joined_session_id'));
        $this->actingAs($cashier)->post('/staff/tables/'.$hostId.'/join', ['table_ids' => [$joinedId]])->assertRedirect();

        foreach (DB::table('order_batches')->pluck('id') as $batchId) {
            $this->actingAs($cashier)->post('/staff/batches/'.$batchId.'/reject', ['reason' => 'Hết món'])->assertRedirect();
        }
        $this->servedCounterOrder($cashier, $hostId, $productId, 1);
        $this->openShift($cashier);
        $this->actingAs($cashier)->post('/staff/orders/1/pay', ['method' => 'cash', 'amount' => 35000, 'request_key' => (string) Str::uuid()])->assertRedirect('/staff');
        $this->assertNull(DB::table('cafe_tables')->where('id', $joinedId)->value('joined_session_id'));
        $this->actingAs($cashier)->get('/staff/tables/'.$joinedId)->assertOk()->assertSee('Bàn đang trống');
    }

    public function test_moving_or_merging_a_party_takes_its_joined_tables_along(): void
    {
        [$hostId, $productId] = $this->setupCafe();
        $joinedId = $this->extraTable('Bàn 02', 'second-token');
        $freeId = $this->extraTable('Bàn 03', 'third-token');
        $servingId = $this->extraTable('Bàn 04', 'fourth-token');
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/tables/'.$hostId.'/join', ['table_ids' => [$joinedId]])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/tables/'.$freeId.'/join', ['table_ids' => [$joinedId]])->assertSessionHasErrors();
        $this->assertDatabaseMissing('table_sessions', ['cafe_table_id' => $freeId]);

        $this->actingAs($cashier)->post('/staff/tables/'.$hostId.'/move', ['target_table_id' => $freeId])->assertRedirect('/staff/tables/'.$freeId);
        $this->actingAs($cashier)->get('/staff/tables/'.$joinedId)->assertRedirect('/staff/tables/'.$freeId);

        $this->servedCounterOrder($cashier, $servingId, $productId, 1);
        $this->actingAs($cashier)->post('/staff/tables/'.$freeId.'/move', ['target_table_id' => $servingId])->assertRedirect('/staff/tables/'.$servingId);
        $servingSession = DB::table('table_sessions')->where('cafe_table_id', $servingId)->whereNull('closed_at')->value('id');
        $this->assertSame($servingSession, DB::table('cafe_tables')->where('id', $joinedId)->value('joined_session_id'));
        $this->post('/qr/second-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 1]]])->assertRedirect();
        $this->assertSame(1, DB::table('orders')->where('status', 'open')->count());
    }

    public function test_transfer_payment_shows_a_vietqr_code_for_the_amount_being_collected(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $this->servedCounterOrder($cashier, $tableId, $productId, 2);

        $this->actingAs($cashier)->get('/staff/orders/1/transfer-qr')->assertNotFound();
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('Chưa tạo được mã QR');

        $this->actingAs($owner)->post('/admin/settings', [
            'shop_name' => 'Quán Gió Chiều', 'bank_bin' => '970436', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN A',
            'cashier_discount_limit' => 10, 'kds_warn_minutes' => 10,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('settings', ['key' => 'bank_name', 'value' => 'Vietcombank']);
        $this->assertSame(
            '00020101021238540010A00000072701240006970436011001234567890208QRIBFTTA53037045405350005802VN62220818DH1 QUAN GIO CHIEU63040B9B',
            VietQr::payload(35000, VietQr::note(DB::table('orders')->find(1))),
        );

        $this->actingAs($barista)->get('/staff/orders/1/transfer-qr')->assertForbidden();
        $this->actingAs($cashier)->get('/staff/orders/1/transfer-qr?amount=999999999')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('data-transfer-qr', false)->assertSee('DH1 QUAN GIO CHIEU');
        $this->actingAs($cashier)->get('/staff/orders/1/print')->assertOk()->assertSee('/staff/orders/1/transfer-qr', false);
    }

    public function test_each_role_sees_only_its_own_screens_and_quick_test_sign_in_is_opt_in(): void
    {
        $this->setupCafe();
        config(['cafe.demo_login' => false]);
        $this->get('/login')->assertOk()->assertDontSee('Đăng nhập nhanh để thử');
        $this->post('/login/demo/owner')->assertNotFound();
        $this->assertGuest();

        config(['cafe.demo_login' => true]);
        $this->get('/login')->assertOk()->assertSee('Đăng nhập nhanh để thử')
            ->assertSee('/login/demo/cashier', false)->assertSee('/login/demo/barista', false);
        $this->post('/login/demo/manager')->assertNotFound();

        $this->post('/login/demo/barista')->assertRedirect('/ops/c01');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'phache@quanmau.test', 'role' => 'barista', 'active' => true]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login']);
        $this->get('/staff')->assertRedirect('/ops/c01');
        $this->get('/ops/c01')->assertOk()->assertSee('Pha chế')
            ->assertDontSee('/staff/floor', false)->assertDontSee('/staff/orders', false)->assertDontSee('/admin/settings', false);
        foreach (['/staff/floor', '/staff/orders', '/staff/shift', '/staff/takeaway/new', '/admin'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->post('/logout');

        $this->post('/login/demo/cashier')->assertRedirect('/staff');
        $this->get('/staff')->assertOk()->assertSee('/staff/floor', false)->assertSee('/staff/orders', false)
            ->assertSee('/ops/c01', false)->assertDontSee('/admin/settings', false);
        $this->get('/staff/kitchen')->assertOk();
        $this->get('/admin')->assertForbidden();
        $this->post('/logout');

        $this->post('/login/demo/owner')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'chuquan@quanmau.test']);
        $admin = User::factory()->create(['email' => 'chuquan@quanmau.test', 'role' => 'owner']);
        $this->get('/login')->assertSee('/login/demo/owner', false);
        $this->post('/login/demo/owner')->assertRedirect('/staff');
        $this->assertAuthenticatedAs($admin);
        $this->post('/logout');
        $admin->forceFill(['two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $this->get('/login')->assertSee('/login/demo/owner', false);
        $this->post('/login/demo/owner')->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->artisan('cafe:reset-owner-2fa')
            ->expectsQuestion('Mật khẩu mới', 'mat-khau-moi-rat-dai')
            ->expectsQuestion('Nhập lại mật khẩu mới', 'mat-khau-moi-rat-dai')
            ->assertSuccessful();
        $this->assertNull($admin->fresh()->two_factor_confirmed_at);
        $this->post('/login', ['email' => 'chuquan@quanmau.test', 'password' => 'mat-khau-moi-rat-dai'])->assertRedirect('/staff');
        $this->get('/staff')->assertOk()->assertSee('/admin/settings', false);
        $this->post('/logout');
        $this->get('/login')->assertSee('/login/demo/owner', false);
        $this->assertDatabaseMissing('users', ['email' => 'demo.chuquan@quanmau.test']);

        $this->post('/login/demo/barista')->assertRedirect('/ops/c01');
        $this->assertSame(1, DB::table('users')->where('email', 'phache@quanmau.test')->count());
        $this->post('/logout');
        DB::table('users')->where('email', 'phache@quanmau.test')->update(['active' => false]);
        $this->post('/login/demo/barista')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();

        $retired = User::factory()->create(['email' => StaffRoles::RETIRED_DEMO_OWNER, 'role' => 'owner']);
        $this->artisan('cafe:retire-demo-owner')->assertSuccessful();
        $this->assertDatabaseMissing('users', ['id' => $retired->id]);

        $this->assertTrue(StaffRoles::demoLoginEnabled());
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertFalse(StaffRoles::demoLoginEnabled());
    }

    public function test_dish_photos_show_on_the_kitchen_orders_and_table_screens(): void
    {
        [$tableId, $productId] = $this->setupCafe();
        DB::table('products')->where('id', $productId)->update(['image_path' => 'menu-images/test-dish.jpg']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post('/staff/tables/'.$tableId.'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $productId, 'quantity' => 2]]])->assertRedirect();

        $this->actingAs(User::factory()->create(['role' => 'barista']))->get('/staff/kitchen')->assertOk()->assertSee('menu-images/test-dish.jpg')->assertSee('Tổng món cần pha');
        $this->actingAs($cashier)->get('/staff/orders')->assertOk()->assertSee('menu-images/test-dish.jpg')->assertSee('2 × Cà phê thử');
        $this->actingAs($cashier)->get('/staff/tables/'.$tableId)->assertOk()->assertSee('menu-images/test-dish.jpg');
    }
}
