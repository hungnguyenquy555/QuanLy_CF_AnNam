<?php

namespace Tests\Feature\D02;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Hardening pass for D02: rounding, size delta, delete guard, XLSX import/export,
 * formula-injection guard, malformed import payloads, image ordering and server-side RBAC.
 */
class D02HardeningTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
    }

    private function createCategory(string $name = 'Cà phê', string $code = 'CAPHE'): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'code' => $code,
            'slug' => Str::slug($name),
            'icon' => '☕',
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createProduct(int $categoryId, string $sku, int $price, string $name = 'Món thử'): int
    {
        return (int) DB::table('products')->insertGetId([
            'sku' => $sku,
            'name' => $name,
            'category_id' => $categoryId,
            'category' => 'Cà phê',
            'price' => $price,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Build a minimal XLSX workbook. Strings go through sharedStrings, integers are numeric cells.
     *
     * @param  list<list<string|int>>  $rows
     */
    private function buildXlsx(array $rows): string
    {
        $shared = [];
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $r => $row) {
            $sheet .= '<row r="'.($r + 1).'">';
            foreach ($row as $c => $value) {
                $ref = chr(65 + $c).($r + 1);
                if (is_int($value)) {
                    $sheet .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                } else {
                    $shared[] = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $sheet .= '<c r="'.$ref.'" t="s"><v>'.(count($shared) - 1).'</v></c>';
                }
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';

        $sst = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($shared).'" uniqueCount="'.count($shared).'">';
        foreach ($shared as $text) {
            $sst .= '<si><t>'.$text.'</t></si>';
        }
        $sst .= '</sst>';

        $tmp = tempnam(sys_get_temp_dir(), 'd02_test_');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->addFromString('xl/sharedStrings.xml', $sst);
        $zip->close();

        $binary = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $binary;
    }

    private function sheetXmlFromXlsx(string $binary): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'd02_read_');
        file_put_contents($tmp, $binary);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        return $xml;
    }

    public function test_bulk_percent_rounds_half_up_to_integer_vnd_and_rejects_non_integer_amounts(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = $this->createProduct($catId, 'PCT-1', 35555);

        // 35555 * 1.10 = 39110.5 -> half-up 39111 (truncation would give 39110).
        $this->actingAs($owner)->postJson('/mgmt/d02/bulk/commit', [
            'idempotency_key' => (string) Str::uuid(),
            'product_ids' => [$productId],
            'action' => 'adjust_price_percent',
            'price_value' => '10',
        ])->assertOk()->assertJson(['updated_count' => 1]);

        $this->assertSame(39111, (int) DB::table('products')->where('id', $productId)->value('price'));
        $this->assertDatabaseHas('product_price_histories', ['product_id' => $productId, 'old_price' => 35555, 'new_price' => 39111]);

        foreach ([
            ['adjust_price_fixed', '35000.5'],
            ['adjust_price_delta', '1e3'],
            ['adjust_price_percent', '1e2'],
        ] as [$action, $value]) {
            $this->actingAs($owner)->postJson('/mgmt/d02/bulk/preview', [
                'product_ids' => [$productId],
                'action' => $action,
                'price_value' => $value,
            ])->assertOk()->assertJson(['valid_count' => 0, 'error_count' => 1]);
        }
    }

    public function test_new_size_form_supports_delta_and_absolute_requires_price(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = $this->createProduct($catId, 'SZ-1', 35000);

        $this->actingAs($owner)->get('/mgmt/d02/'.$productId)
            ->assertOk()
            ->assertSee('name="sizes[0][price_delta]"', false)
            ->assertSee('name="sold_out_until"', false);

        // Same payload shape as the "Thêm size" form: empty absolute price, delta filled.
        $this->actingAs($owner)->post('/mgmt/d02/'.$productId.'/sizes', [
            'sizes' => [['name' => 'S', 'price_mode' => 'delta', 'price' => '', 'price_delta' => -5000]],
        ])->assertRedirect();
        $this->assertDatabaseHas('product_sizes', ['product_id' => $productId, 'name' => 'S', 'price' => 30000]);

        $this->actingAs($owner)->postJson('/mgmt/d02/'.$productId.'/sizes', [
            'sizes' => [['name' => 'XL', 'price_mode' => 'absolute', 'price' => '']],
        ])->assertStatus(422);
        $this->assertDatabaseMissing('product_sizes', ['product_id' => $productId, 'name' => 'XL']);
    }

    public function test_hard_delete_blocked_when_price_history_exists(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = $this->createProduct($catId, 'DEL-1', 30000);

        $this->actingAs($owner)->post('/mgmt/d02/'.$productId, [
            'sku' => 'DEL-1',
            'name' => 'Món thử',
            'category_id' => $catId,
            'price' => 32000,
            'available' => 1,
        ])->assertRedirect();

        $this->actingAs($owner)->deleteJson('/mgmt/d02/'.$productId)->assertStatus(409);
        $this->assertDatabaseHas('products', ['id' => $productId]);
        $this->assertDatabaseHas('product_price_histories', ['product_id' => $productId, 'old_price' => 30000, 'new_price' => 32000]);
    }

    public function test_sold_out_until_must_be_a_valid_date(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = $this->createProduct($catId, 'SO-1', 30000);

        $this->actingAs($owner)->postJson('/mgmt/d02/'.$productId.'/availability', [
            'available' => 0,
            'sold_out_until' => 'không phải ngày',
        ])->assertStatus(422);
        $this->assertSame(1, (int) DB::table('products')->where('id', $productId)->value('available'));

        $this->actingAs($owner)->postJson('/mgmt/d02/'.$productId.'/availability', [
            'available' => 0,
            'sold_out_reason' => 'Hết sữa',
            'sold_out_until' => '2026-12-07 12:00',
        ])->assertOk();
        $product = DB::table('products')->find($productId);
        $this->assertSame(0, (int) $product->available);
        $this->assertSame('2026-12-07 12:00', json_decode((string) $product->sale_hours, true)['sold_out_until']);
    }

    public function test_xlsx_import_preview_commit_and_atomic_rollback(): void
    {
        $owner = $this->owner();
        $this->createCategory('Cà phê', 'CAPHE');

        $good = $this->buildXlsx([
            ['sku', 'name', 'category', 'price', 'available'],
            ['XL-01', 'Bạc xỉu XLSX', 'Cà phê', 32000, 1],
            ['XL-02', 'Cold brew XLSX', 'CAPHE', 45000, 0],
        ]);

        $this->actingAs($owner)->postJson('/mgmt/d02/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('san-pham.xlsx', $good),
        ])->assertOk()->assertJson(['total_count' => 2, 'valid_count' => 2, 'error_count' => 0, 'can_commit' => true]);

        $this->actingAs($owner)->postJson('/mgmt/d02/import/commit', [
            'idempotency_key' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('san-pham.xlsx', $good),
        ])->assertOk()->assertJson(['created' => 2, 'updated' => 0]);

        $this->assertDatabaseHas('products', ['sku' => 'XL-01', 'name' => 'Bạc xỉu XLSX', 'price' => 32000, 'available' => 1]);
        $this->assertDatabaseHas('products', ['sku' => 'XL-02', 'price' => 45000, 'available' => 0]);

        // One bad row (unknown category) -> nothing written, existing row not updated either.
        $bad = $this->buildXlsx([
            ['sku', 'name', 'category', 'price', 'available'],
            ['XL-01', 'Bạc xỉu đổi tên', 'Cà phê', 99000, 1],
            ['XL-03', 'Món lỗi', 'Không có', 30000, 1],
        ]);
        $this->actingAs($owner)->postJson('/mgmt/d02/import/commit', [
            'idempotency_key' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('loi.xlsx', $bad),
        ])->assertStatus(422);

        $this->assertDatabaseHas('products', ['sku' => 'XL-01', 'name' => 'Bạc xỉu XLSX', 'price' => 32000]);
        $this->assertDatabaseMissing('products', ['sku' => 'XL-03']);
        $this->assertSame(0, DB::table('product_price_histories')->count());
    }

    public function test_xlsx_export_hides_cost_for_manager_and_round_trips_into_import(): void
    {
        $owner = $this->owner();
        $manager = User::factory()->create(['role' => 'manager']);
        $catId = $this->createCategory('Cà phê', 'CAPHE');
        $productId = $this->createProduct($catId, 'RT-01', 40000, 'Americano');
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
            'quantity_milli' => 12000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager)->get('/mgmt/d02/export?format=xlsx&include_cost=1')->assertForbidden();

        $managerXlsx = $this->actingAs($manager)->get('/mgmt/d02/export?format=xlsx')->assertOk()->getContent();
        $managerSheet = $this->sheetXmlFromXlsx($managerXlsx);
        $this->assertStringContainsString('RT-01', $managerSheet);
        $this->assertStringNotContainsString('gia_von_uoc_tinh', $managerSheet);
        $this->assertStringNotContainsString('12000', $managerSheet);

        $ownerSheet = $this->sheetXmlFromXlsx($this->actingAs($owner)->get('/mgmt/d02/export?format=xlsx')->assertOk()->getContent());
        $this->assertStringContainsString('gia_von_uoc_tinh', $ownerSheet);
        $this->assertStringContainsString('12000', $ownerSheet);

        // The exported workbook (without cost) is accepted back by the importer and updates by SKU.
        $this->actingAs($owner)->postJson('/mgmt/d02/import/commit', [
            'idempotency_key' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('danh-sach-san-pham.xlsx', $managerXlsx),
        ])->assertOk()->assertJson(['created' => 0, 'updated' => 1]);
    }

    public function test_manager_index_hides_cost_columns(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $accountant = User::factory()->create(['role' => 'accountant']);
        $catId = $this->createCategory();
        $this->createProduct($catId, 'IDX-1', 40000, 'Latte');

        $this->actingAs($manager)->get('/mgmt/d02')->assertOk()->assertSee('Latte')->assertDontSee('Biên gộp');
        $this->actingAs($accountant)->get('/mgmt/d02')->assertOk()->assertSee('Biên gộp');
    }

    public function test_export_neutralises_spreadsheet_formula_injection(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $this->createProduct($catId, 'INJ-1', 30000, '=HYPERLINK("http://x","bấm")');

        $csv = $this->actingAs($owner)->get('/mgmt/d02/export?format=csv&include_cost=0')->assertOk()->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringNotContainsString(',"=HYPERLINK', $csv);
    }

    public function test_import_commit_rejects_malformed_rows_json(): void
    {
        $owner = $this->owner();
        $this->createCategory();

        foreach (['{"sku":"X"}', '[["X","Y"]]', '[{"sku":["X"]}]', 'not-json'] as $payload) {
            $this->actingAs($owner)->postJson('/mgmt/d02/import/commit', [
                'idempotency_key' => (string) Str::uuid(),
                'rows_json' => $payload,
            ])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('products')->count());

        $this->actingAs($owner)->postJson('/mgmt/d02/import/commit', [
            'idempotency_key' => (string) Str::uuid(),
            'rows_json' => json_encode([['sku' => 'JS-1', 'name' => 'Trà gừng', 'category' => 'Cà phê', 'price' => 25000, 'available' => 1]]),
        ])->assertOk()->assertJson(['created' => 1]);
        $this->assertDatabaseHas('products', ['sku' => 'JS-1', 'price' => 25000]);
    }

    public function test_gallery_reorder_by_positions_form(): void
    {
        $owner = $this->owner();
        $catId = $this->createCategory();
        $productId = $this->createProduct($catId, 'IMG-1', 30000);
        $first = (int) DB::table('product_images')->insertGetId(['product_id' => $productId, 'path' => 'uploads/products/a.png', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $second = (int) DB::table('product_images')->insertGetId(['product_id' => $productId, 'path' => 'uploads/products/b.png', 'sort_order' => 2, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->get('/mgmt/d02/'.$productId)->assertOk()->assertSee('name="positions['.$first.']"', false);

        $this->actingAs($owner)->post('/mgmt/d02/'.$productId.'/images/reorder', [
            'positions' => [$first => 2, $second => 1],
            'alt_texts' => [$second => 'Ảnh mặt trước'],
        ])->assertRedirect();

        $this->assertDatabaseHas('product_images', ['id' => $second, 'sort_order' => 1, 'alt_text' => 'Ảnh mặt trước']);
        $this->assertDatabaseHas('product_images', ['id' => $first, 'sort_order' => 2]);
    }

    public function test_server_side_403_matrix_for_write_and_cost_routes(): void
    {
        $catId = $this->createCategory();
        $productId = $this->createProduct($catId, 'RB-1', 30000);
        $imageId = (int) DB::table('product_images')->insertGetId(['product_id' => $productId, 'path' => 'uploads/products/r.png', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $accountant = User::factory()->create(['role' => 'accountant']);
        $writes = [
            ['post', '/mgmt/d02/'.$productId, ['name' => 'X', 'category_id' => $catId, 'price' => 1, 'available' => 1]],
            ['post', '/mgmt/d02/'.$productId.'/publish', []],
            ['post', '/mgmt/d02/'.$productId.'/duplicate', []],
            ['post', '/mgmt/d02/'.$productId.'/availability', ['available' => 0]],
            ['post', '/mgmt/d02/'.$productId.'/sizes', ['sizes' => [['name' => 'L', 'price' => 1]]]],
            ['post', '/mgmt/d02/'.$productId.'/channel-prices', ['channel_prices' => ['dine_in' => 1]]],
            ['post', '/mgmt/d02/'.$productId.'/recipe-link', []],
            ['post', '/mgmt/d02/'.$productId.'/images/reorder', ['ordered_ids' => [$imageId]]],
            ['post', '/mgmt/d02/'.$productId.'/images/'.$imageId.'/primary', []],
            ['delete', '/mgmt/d02/'.$productId.'/images/'.$imageId, []],
            ['delete', '/mgmt/d02/'.$productId, []],
            ['post', '/mgmt/d02/bulk/commit', ['idempotency_key' => 'k1', 'product_ids' => [$productId], 'action' => 'set_sold_out']],
            ['post', '/mgmt/d02/import/commit', ['idempotency_key' => 'k2', 'rows_json' => '[]']],
            ['get', '/mgmt/d02/create', []],
            ['get', '/mgmt/d02/bulk', []],
            ['get', '/mgmt/d02/import', []],
        ];
        foreach ($writes as [$method, $uri, $data]) {
            $this->actingAs($accountant)->{$method.'Json'}($uri, $data)->assertForbidden();
        }
        $this->assertDatabaseHas('products', ['id' => $productId, 'price' => 30000, 'available' => 1]);
        $this->assertDatabaseHas('product_images', ['id' => $imageId]);

        $warehouse = User::factory()->create(['role' => 'warehouse']);
        foreach (['/mgmt/d02', '/mgmt/d02/'.$productId, '/mgmt/d02/export', '/mgmt/d02/import/template', '/mgmt/d02/'.$productId.'/price-histories', '/mgmt/d02/'.$productId.'/cost'] as $uri) {
            $this->actingAs($warehouse)->getJson($uri)->assertForbidden();
        }

        // Manager may edit the catalogue (catalog.edit) but never see cost.
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager)->postJson('/mgmt/d02/'.$productId.'/channel-prices', ['channel_prices' => ['delivery' => 33000]])->assertOk();
        $this->actingAs($manager)->getJson('/mgmt/d02/'.$productId.'/cost')->assertForbidden();
    }
}
