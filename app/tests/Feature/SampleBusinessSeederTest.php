<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoCafeSeeder;
use Database\Seeders\SampleBusinessSeeder;
use Database\Seeders\SampleShopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SampleBusinessSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_the_menu_again_neither_doubles_a_dish_nor_brings_back_a_removed_one(): void
    {
        $this->seed(DemoCafeSeeder::class);
        $this->seed(SampleShopSeeder::class);
        $dishes = DB::table('products')->count();
        DB::table('products')->where('name', 'Trà chanh')->update(['price' => 33000]);
        DB::table('products')->where('name', 'Americano')->update(['available' => false, 'discontinued_at' => now()]);

        $this->seed(DemoCafeSeeder::class);
        $this->seed(SampleShopSeeder::class);

        $this->assertSame($dishes, DB::table('products')->count());
        $this->assertSame($dishes, DB::table('products')->distinct()->count('name'));
        $this->assertSame(33000, (int) DB::table('products')->where('name', 'Trà chanh')->value('price'));
        $this->assertNotNull(DB::table('products')->where('name', 'Americano')->value('discontinued_at'));
        $this->assertFalse((bool) DB::table('products')->where('name', 'Americano')->value('available'));
    }

    public function test_sample_business_data_fills_the_empty_modules_once_and_the_pages_show_it(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        User::factory()->create(['role' => 'cashier']);
        User::factory()->create(['role' => 'barista']);
        $this->seed(DemoCafeSeeder::class);
        $this->seed(SampleShopSeeder::class);
        $ledgers = [DB::table('stock_movements')->count(), DB::table('finance_cash_book')->count(), DB::table('orders')->count()];

        $this->seed(SampleBusinessSeeder::class);
        $tables = ['employees', 'work_shifts', 'work_schedules', 'suppliers', 'purchase_orders', 'purchase_order_lines', 'customers', 'customer_loyalty',
            'membership_tiers', 'loyalty_programs', 'promotions', 'marketing_vouchers', 'combo_deals', 'reviews', 'site_posts', 'reservations',
            'delivery_zones', 'kitchen_stations', 'business_assets', 'business_debts'];
        $counts = collect($tables)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()]);
        $counts->each(fn (int $count, string $table) => $this->assertGreaterThan(0, $count, $table.' trống'));
        $this->assertSame(14, $counts['work_schedules']);
        $this->assertSame($ledgers, [DB::table('stock_movements')->count(), DB::table('finance_cash_book')->count(), DB::table('orders')->count()]);

        $this->seed(SampleBusinessSeeder::class);
        $this->assertSame($counts->all(), collect($tables)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all());

        $this->get('/tin-tuc')->assertOk()->assertSee('Đêm nhạc acoustic cuối tuần');
        $this->get('/danh-gia')->assertOk()->assertSee('Minh Thư (mẫu)')->assertDontSee('Ngọc Ánh (mẫu)');
        $this->actingAs($owner)->get('/admin/suppliers')->assertOk()->assertSee('Cà phê Đắk Lắk Xanh');
        $this->actingAs($owner)->get('/admin/purchasing')->assertOk();
        $this->actingAs($owner)->get('/mgmt/d05')->assertOk()->assertSee('Trần Minh Anh');
        $this->actingAs($owner)->get('/crm/e02')->assertOk()->assertSee('Quà sinh nhật');
        foreach (['/crm/e01', '/crm/e03', '/crm/e04', '/mgmt/d04', '/mgmt/d06', '/mgmt/d10', '/mgmt/d11', '/ops/c05', '/ops/c06', '/ops/c07', '/ops/c08'] as $page) {
            $this->actingAs($owner)->get($page)->assertOk();
        }

        // The column holds a JSON list: MySQL refuses anything else, SQLite keeps it but the profile then shows no tag.
        $tags = DB::table('customers')->whereNotNull('tags')->pluck('tags');
        $this->assertNotEmpty($tags);
        $this->assertSame([['vip']], $tags->map(fn (string $list): mixed => json_decode($list, true))->unique()->values()->all());
    }
}
