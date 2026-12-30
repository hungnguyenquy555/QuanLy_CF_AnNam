<?php

namespace Tests\Feature\D02;

use App\Domains\Management\Services\D02_Product\ProductCatalogService;
use App\Models\User;
use App\Support\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The product list reads recipes, stock and sizes once for the whole list (docs/technical-debt.md).
 */
class D02ListQueryCountTest extends TestCase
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
        $this->actingAs($owner)->get('/mgmt/d02')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_the_list_shows_the_same_stock_and_cost_as_each_dish_on_its_own(): void
    {
        $dish = $this->dish('Bạc xỉu');
        $noRecipe = (int) DB::table('products')->insertGetId(['name' => 'Nước suối', 'category' => 'Đồ uống', 'price' => 10000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $short = $this->dish('Cà phê đậm');
        DB::table('product_recipes')->where('product_id', $short['id'])->whereNull('product_size_id')->where('ingredient_id', $this->beansId)->update(['quantity_milli' => 600000]);

        $service = app(ProductCatalogService::class);
        $list = $service->listProducts([], true);

        // Hạt: 600 g còn hạn trong kho mở, trừ 100 g đã giữ = 25 phần. Sữa chưa có lô: 800 / 100 = 8 phần.
        $this->assertSame(['has_recipe' => true, 'available' => true, 'max_servable' => 8, 'missing' => []], $list['bomMap'][$dish['id']]);
        $this->assertFalse($list['bomMap'][$noRecipe]['has_recipe']);
        $this->assertFalse($list['bomMap'][$short['id']]['available']);
        $this->assertSame(500000, $list['bomMap'][$short['id']]['missing'][0]['available_milli']);
        $this->assertSame(7000, $list['costMap'][$dish['id']]['estimated_cost']);
        $this->assertSame('76.6', $list['costMap'][$dish['id']]['gross_margin_pct']);
        $this->assertSame(9000, $list['costMap'][$dish['id']]['sizes'][0]['estimated_cost']);
        $this->assertNull($list['costMap'][$noRecipe]['estimated_cost']);
        foreach ([$dish['id'], $noRecipe, $short['id']] as $id) {
            $this->assertSame($service->checkBomAvailability($id), $list['bomMap'][$id]);
            $this->assertSame($service->calculateCostAndMargin($id), $list['costMap'][$id]);
        }
        $this->assertSame(Stock::estimatedCost($short['id'], $short['large']), $list['costMap'][$short['id']]['sizes'][0]['estimated_cost']);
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
