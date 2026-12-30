<?php

namespace Tests\Feature\C03;

use App\Domains\Operations\Services\C03_Bom\RecipeCostingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The recipe list reads recipes and stock once for the whole list (docs/technical-debt.md).
 */
class RecipeListQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private int $beansId;

    private int $milkId;

    protected function setUp(): void
    {
        parent::setUp();
        $open = (int) DB::table('warehouses')->insertGetId(['name' => 'Kho quầy', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $closed = (int) DB::table('warehouses')->insertGetId(['name' => 'Kho đã đóng', 'active' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->beansId = $this->ingredient('Cà phê hạt', 1000000, 100000, '200');
        $this->milkId = $this->ingredient('Sữa tươi', 800000, 0, '30');
        $this->lot($this->beansId, $open, 600000, null);
        $this->lot($this->beansId, $open, 300000, now()->subDay()->toDateString());
        $this->lot($this->beansId, $closed, 100000, null);
    }

    private function ingredient(string $name, int $stock, int $reserved, string $cost): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'name' => $name, 'unit' => 'g', 'stock_milli' => $stock, 'reserved_milli' => $reserved, 'avg_cost' => $cost, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lot(int $ingredientId, int $warehouseId, int $quantity, ?string $expiresOn): void
    {
        DB::table('stock_lots')->insert([
            'ingredient_id' => $ingredientId, 'warehouse_id' => $warehouseId, 'code' => 'LO-'.$ingredientId.'-'.$quantity, 'quantity_milli' => $quantity, 'expires_on' => $expiresOn, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @return array{id: int, large: int}
     */
    private function dish(string $name): array
    {
        $id = (int) DB::table('products')->insertGetId(['name' => $name, 'category' => 'Đồ uống', 'price' => 30000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $large = (int) DB::table('product_sizes')->insertGetId(['product_id' => $id, 'name' => 'L', 'price' => 40000, 'available' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[null, $this->beansId, 20000], [null, $this->milkId, 100000], [$large, $this->beansId, 30000]] as [$sizeId, $ingredientId, $quantity]) {
            DB::table('product_recipes')->insert(['product_id' => $id, 'product_size_id' => $sizeId, 'ingredient_id' => $ingredientId, 'quantity_milli' => $quantity, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['id' => $id, 'large' => $large];
    }

    private function queriesOfTheList(User $owner): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($owner)->get('/ops/c03')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_the_list_shows_the_same_portions_as_each_variant_on_its_own(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'active' => true, 'two_factor_confirmed_at' => now()]);
        $dish = $this->dish('Bạc xỉu');
        $short = $this->dish('Cà phê đậm');
        DB::table('product_recipes')->where('product_id', $short['id'])->where('product_size_id', $short['large'])->update(['quantity_milli' => 100000]);
        DB::table('products')->insert(['name' => 'Nước suối', 'category' => 'Đồ uống', 'price' => 10000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);

        $variants = collect($this->actingAs($owner)->getJson('/ops/c03')->assertOk()->json('variants'))->keyBy('key');

        // Hạt: 600 g còn hạn trong kho mở, trừ 100 g đã giữ. Sữa chưa có lô: 800 / 100 = 8 phần.
        $this->assertSame(8, $variants[$dish['id'].':0']['available_portions']);
        $this->assertSame(8, $variants[$dish['id'].':'.$dish['large']]['available_portions']);
        $this->assertSame(5, $variants[$short['id'].':'.$short['large']]['available_portions']);
        $this->assertNull($variants->firstWhere('product_name', 'Nước suối')['available_portions']);
        $costing = app(RecipeCostingService::class);
        foreach ($variants->where('line_count', '>', 0) as $variant) {
            $single = $costing->availability($costing->requirements($variant['product_id'], $variant['product_size_id']))['portions'];
            $this->assertSame($single, $variant['available_portions'], $variant['key']);
        }
    }

    public function test_more_dishes_do_not_mean_more_queries(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'active' => true, 'two_factor_confirmed_at' => now()]);
        $this->dish('Món 1');
        $this->queriesOfTheList($owner);
        $few = $this->queriesOfTheList($owner);
        foreach (range(2, 15) as $number) {
            $this->dish('Món '.$number);
        }

        $this->assertSame($few, $this->queriesOfTheList($owner));
        $this->assertLessThanOrEqual(40, $few);
    }
}
