<?php

namespace Tests\Feature\D02;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D02BulkAndImportExportTest extends TestCase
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
            'code' => 'CAPHE',
            'slug' => Str::slug($name),
            'icon' => '☕',
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_bulk_update_preview_and_idempotent_commit(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $p1 = (int) DB::table('products')->insertGetId([
            'sku' => 'BLK-1',
            'name' => 'Món 1',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 30000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $p2 = (int) DB::table('products')->insertGetId([
            'sku' => 'BLK-2',
            'name' => 'Món 2',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 40000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Preview delta +5000
        $this->actingAs($owner)
            ->postJson('/mgmt/d02/bulk/preview', [
                'product_ids' => [$p1, $p2],
                'action' => 'adjust_price_delta',
                'price_value' => '5000',
                'reason' => 'Tăng giá đồng loạt',
            ])
            ->assertOk()
            ->assertJson(['valid_count' => 2, 'error_count' => 0]);

        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'product_ids' => [$p1, $p2],
            'action' => 'adjust_price_delta',
            'price_value' => '5000',
            'reason' => 'Tăng giá đồng loạt',
        ];

        $this->actingAs($owner)->postJson('/mgmt/d02/bulk/commit', $payload)->assertOk()->assertJson(['updated_count' => 2]);
        // Replay with same key -> does not add 5000 a second time!
        $this->actingAs($owner)->postJson('/mgmt/d02/bulk/commit', $payload)->assertOk()->assertJson(['_replayed' => true]);

        $this->assertDatabaseHas('products', ['id' => $p1, 'price' => 35000]);
        $this->assertDatabaseHas('products', ['id' => $p2, 'price' => 45000]);
        $this->assertSame(2, DB::table('product_price_histories')->count());

        // Same idempotency_key with different payload -> 409 Conflict
        $this->actingAs($owner)->postJson('/mgmt/d02/bulk/commit', [
            'idempotency_key' => $key,
            'product_ids' => [$p1],
            'action' => 'adjust_price_delta',
            'price_value' => '1000',
        ])->assertStatus(409);
    }

    public function test_import_validation_error_rolls_back_atomically_with_zero_partial_writes(): void
    {
        $owner = $this->owner();
        $this->createCategory('Cà phê');

        // Row 1 valid, Row 2 invalid category & float price -> MUST rollback everything!
        $csv = "sku,name,category,price,available\n"
            ."IMP-OK,Cà phê mới,Cà phê,35000,1\n"
            ."IMP-BAD,Món lỗi,Danh mục không tồn tại,35000.5,1\n";

        $file = UploadedFile::fake()->createWithContent('import_err.csv', $csv);

        $this->actingAs($owner)
            ->postJson('/mgmt/d02/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJson([
                'valid_count' => 1,
                'error_count' => 1,
                'can_commit' => false,
            ]);

        $fileForCommit = UploadedFile::fake()->createWithContent('import_err2.csv', $csv);
        $this->actingAs($owner)
            ->postJson('/mgmt/d02/import/commit', [
                'idempotency_key' => (string) Str::uuid(),
                'file' => $fileForCommit,
            ])
            ->assertStatus(422);

        // Zero partial writes! IMP-OK must NOT exist in DB!
        $this->assertDatabaseMissing('products', ['sku' => 'IMP-OK']);
        $this->assertDatabaseMissing('products', ['sku' => 'IMP-BAD']);
    }

    public function test_import_csv_commit_succeeds_and_is_idempotent(): void
    {
        $owner = $this->owner();
        $this->createCategory('Cà phê');

        // Template download works
        $this->actingAs($owner)
            ->get('/mgmt/d02/import/template')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $csv = "sku,name,category,price,short_description,available\n"
            ."IMP-01,Phin sữa đá,Cà phê,35000,Đậm vị,1\n"
            ."IMP-02,Phin đen nóng,Cà phê,29000,Truyền thống,0\n";

        $key = (string) Str::uuid();
        $file1 = UploadedFile::fake()->createWithContent('ok.csv', $csv);
        $this->actingAs($owner)
            ->postJson('/mgmt/d02/import/commit', [
                'idempotency_key' => $key,
                'file' => $file1,
            ])
            ->assertOk()
            ->assertJson(['created' => 2, 'updated' => 0]);

        $this->assertDatabaseHas('products', ['sku' => 'IMP-01', 'price' => 35000, 'available' => 1]);
        $this->assertDatabaseHas('products', ['sku' => 'IMP-02', 'price' => 29000, 'available' => 0]);

        // Replay with same idempotency_key -> replayed without duplicating
        $file2 = UploadedFile::fake()->createWithContent('ok.csv', $csv);
        $this->actingAs($owner)
            ->postJson('/mgmt/d02/import/commit', [
                'idempotency_key' => $key,
                'file' => $file2,
            ])
            ->assertOk()
            ->assertJson(['_replayed' => true]);
    }

    public function test_export_excludes_cost_for_manager_and_returns_403_when_requesting_include_cost(): void
    {
        $owner = $this->owner();
        $manager = User::factory()->create(['role' => 'manager']);
        $accountant = User::factory()->create(['role' => 'accountant']);
        $catId = $this->createCategory();

        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'EXP-01',
            'name' => 'Americano',
            'category_id' => $catId,
            'category' => 'Cà phê',
            'price' => 40000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ingId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Arabica',
            'unit' => 'g',
            'stock_milli' => 10000,
            'avg_cost' => 1000,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 12000, // 12000 VND
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Manager export without include_cost -> succeeds, NO cost columns
        $mgrResp = $this->actingAs($manager)->get('/mgmt/d02/export?format=csv')->assertOk();
        $mgrCsv = $mgrResp->getContent();
        $this->assertStringContainsString('EXP-01', $mgrCsv);
        $this->assertStringNotContainsString('gia_von_uoc_tinh', $mgrCsv);
        $this->assertStringNotContainsString('bien_loi_nhuan_pct', $mgrCsv);

        // Manager explicitly requesting include_cost=1 -> 403 Forbidden
        $this->actingAs($manager)->get('/mgmt/d02/export?format=csv&include_cost=1')->assertForbidden();

        // Owner & Accountant get cost columns
        $ownerCsv = $this->actingAs($owner)->get('/mgmt/d02/export?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString('gia_von_uoc_tinh', $ownerCsv);
        $this->assertStringContainsString('12000', $ownerCsv);

        $accCsv = $this->actingAs($accountant)->get('/mgmt/d02/export?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString('gia_von_uoc_tinh', $accCsv);

        // XLSX export works cleanly (non-empty ZIP signature PK)
        $xlsxBin = $this->actingAs($owner)->get('/mgmt/d02/export?format=xlsx')->assertOk()->getContent();
        $this->assertStringStartsWith('PK', $xlsxBin);
    }
}
