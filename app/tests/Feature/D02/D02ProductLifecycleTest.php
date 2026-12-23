<?php

namespace Tests\Feature\D02;

use App\Domains\Management\Services\D02_Product\ProductCatalogService;
use App\Models\User;
use App\Support\OrderItems;
use App\Support\Website;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class D02ProductLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create([
            'role' => 'owner',
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function createCategory(string $name = 'Cà phê'): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'code' => Str::upper(Str::slug($name, '')),
            'slug' => Str::slug($name),
            'icon' => '☕',
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_owner_can_create_draft_product_sanitize_description_and_publish(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory('Cà phê phin');

        $this->actingAs($owner)
            ->post('/mgmt/d02', [
                'sku' => 'cf-den-01',
                'name' => 'Cà phê đen đá',
                'category_id' => $catId,
                'price' => 29000,
                'status' => 'draft',
                'short_description' => 'Đậm vị Robusta rang mộc',
                'description' => '<p>Cà phê phin nguyên chất</p><script>alert(1)</script>',
                'ingredients' => 'Cà phê Robusta, đá viên',
                'allergens' => 'Không',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect();

        $product = DB::table('products')->where('sku', 'CF-DEN-01')->first();
        $this->assertNotNull($product);
        $this->assertSame(0, (int) $product->available);
        $this->assertSame('Bản nháp', $product->sold_out_reason);
        $this->assertStringNotContainsString('<script>', (string) $product->description);
        $this->assertStringContainsString('Cà phê phin nguyên chất', (string) $product->description);

        // Publish (D02.02)
        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$product->id.'/publish')
            ->assertRedirect();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'available' => 1,
            'sold_out_reason' => null,
        ]);
    }

    public function test_duplicate_product_creates_draft_without_copying_price_history(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();

        $sourceId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-SRC',
            'name' => 'Bạc xỉu',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 35000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_sizes')->insert([
            'product_id' => $sourceId,
            'name' => 'L',
            'price' => 42000,
            'available' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_price_histories')->insert([
            'product_id' => $sourceId,
            'old_price' => 30000,
            'new_price' => 35000,
            'reason' => 'Tăng giá cũ',
            'changed_by' => $owner->id,
            'effective_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$sourceId.'/duplicate', ['sku' => 'SP-COPY'])
            ->assertRedirect();

        $copy = DB::table('products')->where('sku', 'SP-COPY')->first();
        $this->assertNotNull($copy);
        $this->assertSame('Bạc xỉu (Bản sao)', $copy->name);
        $this->assertSame(0, (int) $copy->available);
        $this->assertSame('Bản nháp', $copy->sold_out_reason);
        $this->assertDatabaseHas('product_sizes', ['product_id' => $copy->id, 'name' => 'L', 'price' => 42000]);
        $this->assertSame(0, DB::table('product_price_histories')->where('product_id', $copy->id)->count());
    }

    public function test_discontinue_preserves_orders_and_blocks_hard_delete_while_unused_draft_can_delete(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();

        $usedId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-USED',
            'name' => 'Trà sen vàng',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 45000,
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
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId,
            'product_id' => $usedId,
            'name_snapshot' => 'Trà sen vàng',
            'unit_price' => 45000,
            'quantity' => 1,
            'line_total' => 45000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Hard delete must be blocked with 409
        $this->actingAs($owner)
            ->deleteJson('/mgmt/d02/'.$usedId)
            ->assertStatus(409);

        // Discontinue succeeds and preserves order_items
        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$usedId.'/discontinue', ['reason' => 'Ngừng món theo mùa'])
            ->assertRedirect();

        $used = DB::table('products')->find($usedId);
        $this->assertNotNull($used->discontinued_at);
        $this->assertSame(0, (int) $used->available);
        $this->assertDatabaseHas('order_items', ['product_id' => $usedId, 'unit_price' => 45000]);

        // Unused draft can be deleted
        $draftId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-DRAFT',
            'name' => 'Nháp xóa',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 20000,
            'available' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($owner)
            ->delete('/mgmt/d02/'.$draftId)
            ->assertRedirect();
        $this->assertDatabaseMissing('products', ['id' => $draftId]);
    }

    public function test_primary_and_gallery_images_upload_reorder_and_delete(): void
    {
        Storage::fake('public');
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-IMG',
            'name' => 'Matcha Latte',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 50000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $file1 = UploadedFile::fake()->createWithContent('m1.png', $pngBytes);
        $file2 = UploadedFile::fake()->createWithContent('m2.png', $pngBytes);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/images', [
                'images' => [$file1, $file2],
                'alt_texts' => ['Matcha góc chính', 'Matcha góc nghiêng'],
            ])
            ->assertRedirect();

        $images = DB::table('product_images')->where('product_id', $productId)->orderBy('sort_order')->get();
        $this->assertCount(2, $images);
        $this->assertDatabaseHas('products', ['id' => $productId, 'image_path' => $images[0]->path]);

        // Reorder and set second as primary
        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/images/reorder', [
                'ordered_ids' => [$images[1]->id, $images[0]->id],
                'alt_texts' => [$images[1]->id => 'Ảnh 2 ưu tiên'],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('product_images', [
            'id' => $images[1]->id,
            'sort_order' => 1,
            'alt_text' => 'Ảnh 2 ưu tiên',
        ]);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/images/'.$images[1]->id.'/primary')
            ->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $productId, 'image_path' => $images[1]->path]);

        $this->actingAs($owner)
            ->delete('/mgmt/d02/'.$productId.'/images/'.$images[0]->id)
            ->assertRedirect();
        $this->assertCount(1, DB::table('product_images')->where('product_id', $productId)->get());
    }

    public function test_featured_new_season_sale_hours_and_related_products_filtering(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $mainId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-MAIN',
            'name' => 'Cà phê trứng',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 55000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $activeRelId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-REL1',
            'name' => 'Bánh sừng bò',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 30000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $discontinuedRelId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-REL2',
            'name' => 'Bánh cũ ngừng bán',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 25000,
            'available' => false,
            'discontinued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$mainId, [
                'sku' => 'SP-MAIN',
                'name' => 'Cà phê trứng',
                'category_id' => $catId,
                'price' => 55000,
                'available' => 1,
                'is_featured' => 1,
                'new_until' => '2026-12-31',
                'season_start' => '2026-12-01',
                'season_end' => '2026-12-31',
                'sale_hours' => [
                    'start' => '08:00',
                    'end' => '18:00',
                    'days' => [1, 2, 3, 4, 5],
                    'channels' => ['dine_in', 'takeaway'],
                    'exceptions' => '25/12/2026, 2026-12-24, 31/02/2027',
                ],
                'related_product_ids' => [$mainId, $activeRelId, $discontinuedRelId],
            ])
            ->assertRedirect();

        $updated = DB::table('products')->find($mainId);
        $this->assertSame(1, (int) $updated->is_featured);
        $this->assertSame([$activeRelId], json_decode((string) $updated->related_product_ids, true));
        $this->assertSame(['2026-12-25', '2026-12-24'], json_decode((string) $updated->sale_hours, true)['exceptions']);

        $svc = app(ProductCatalogService::class);
        // Monday 10:00 dine_in inside season -> sellable
        $ok = $svc->isSellableNow($updated, Carbon::parse('2026-12-07 10:00:00'), 'dine_in');
        $this->assertTrue($ok['sellable']);

        // Exception day -> blocked
        $exc = $svc->isSellableNow($updated, Carbon::parse('2026-12-25 10:00:00'), 'dine_in');
        $this->assertFalse($exc['sellable']);

        // Disallowed channel delivery -> blocked
        $chan = $svc->isSellableNow($updated, Carbon::parse('2026-12-07 10:00:00'), 'delivery');
        $this->assertFalse($chan['sellable']);

        // Outside hours -> blocked
        $late = $svc->isSellableNow($updated, Carbon::parse('2026-12-07 21:00:00'), 'dine_in');
        $this->assertFalse($late['sellable']);
    }

    public function test_sold_out_locks_both_pos_and_website_and_separates_bom_availability(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-BOM',
            'name' => 'Espresso',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 35000,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ingId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Hạt Arabica',
            'unit' => 'g',
            'stock_milli' => 5000, // 5g
            'reserved_milli' => 0,
            'low_stock_milli' => 1000,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 18000, // needs 18g, only 5g available
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Manual status is still available=1, while BOM check reports unavailable (D02.24 separation)
        $svc = app(ProductCatalogService::class);
        $bom = $svc->checkBomAvailability($productId);
        $this->assertTrue($bom['has_recipe']);
        $this->assertFalse($bom['available']);
        $this->assertSame(0, $bom['max_servable']);

        // Now mark manually sold out (D02.23) -> locks both POS and Website
        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/availability', [
                'available' => 0,
                'sold_out_reason' => 'Hết hạt rang',
                'sold_out_until' => '2026-12-07 12:00',
            ])
            ->assertRedirect();

        $this->assertFalse(OrderItems::catalog(false)->contains('id', $productId));
        $webProduct = Website::menuProducts()->firstWhere('id', $productId);
        $this->assertNotNull($webProduct);
        $this->assertFalse($webProduct->orderable);
    }

    public function test_recipe_version_and_kitchen_station_linking(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        DB::table('kitchen_stations')->insert([
            'code' => 'BAR-PHA',
            'name' => 'Quầy pha máy',
            'sla_minutes' => 5,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ingId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Sữa tươi',
            'unit' => 'ml',
            'stock_milli' => 1000000,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-LATTE',
            'name' => 'Latte nóng',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $verId = (int) DB::table('recipe_versions')->insertGetId([
            'product_id' => $productId,
            'product_size_id' => null,
            'version' => 2,
            'payload' => json_encode([
                ['ingredient_id' => $ingId, 'quantity_milli' => 180000],
            ]),
            'reason' => 'Chuẩn hóa 180ml sữa',
            'created_by' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->post('/mgmt/d02/'.$productId.'/recipe-link', [
                'station_code' => 'BAR-PHA',
                'recipe_version_id' => $verId,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', ['id' => $productId, 'station_code' => 'BAR-PHA']);
        $this->assertDatabaseHas('product_recipes', [
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 180000,
            'version' => 2,
        ]);
    }

    public function test_d02_blade_views_render_cleanly(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'SP-VIEW',
            'name' => 'Trà vải hoa hồng',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->get('/mgmt/d02')->assertOk()->assertSee('Trà vải hoa hồng');
        $this->actingAs($owner)->get('/mgmt/d02/create')->assertOk()->assertSee('Thêm sản phẩm mới');
        $this->actingAs($owner)->get('/mgmt/d02/'.$productId)->assertOk()->assertSee('Giá bán theo Size');
        $this->actingAs($owner)->get('/mgmt/d02/'.$productId.'/cost')->assertOk()->assertSee('Tổng hợp giá vốn & biên lợi nhuận gộp', false);
        $this->actingAs($owner)->get('/mgmt/d02/import')->assertOk()->assertSee('Nhập sản phẩm từ Excel / CSV');
        $this->actingAs($owner)->get('/mgmt/d02/bulk')->assertOk()->assertSee('Cập nhật hàng loạt sản phẩm');
    }
}
