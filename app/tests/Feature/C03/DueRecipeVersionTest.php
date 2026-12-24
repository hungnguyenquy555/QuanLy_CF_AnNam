<?php

namespace Tests\Feature\C03;

use App\Domains\Operations\Services\C03_Bom\RecipeService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DueRecipeVersionTest extends TestCase
{
    use RefreshDatabase;

    private int $coffeeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(9));
        $this->coffeeId = (int) DB::table('ingredients')->insertGetId(['name' => 'Cà phê hạt', 'unit' => 'g', 'stock_milli' => 1000000, 'avg_cost' => '200', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function product(string $name): int
    {
        $id = (int) DB::table('products')->insertGetId(['name' => $name, 'category' => 'Cà phê', 'price' => 35000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_recipes')->insert(['product_id' => $id, 'ingredient_id' => $this->coffeeId, 'quantity_milli' => 18000, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /**
     * An approved version whose effective time has passed.
     *
     * @param  list<int>  $ingredientIds
     */
    private function due(int $productId, array $ingredientIds, int $version = 2, int $quantity = 20000): int
    {
        return (int) DB::table('recipe_versions')->insertGetId([
            'product_id' => $productId, 'version' => $version, 'reason' => 'Thử', 'created_at' => now(), 'updated_at' => now(),
            'payload' => json_encode(['status' => 'scheduled', 'effective_at' => now()->subMinute()->toIso8601String(), 'lines' => array_map(fn (int $id): array => [
                'ingredient_id' => $id, 'net_milli' => $quantity, 'waste_mode' => 'included', 'waste_percent' => '0.00', 'quantity_milli' => $quantity, 'takeaway' => false,
            ], $ingredientIds)]),
        ]);
    }

    private function versionStatus(int $versionId): string
    {
        return json_decode((string) DB::table('recipe_versions')->where('id', $versionId)->value('payload'), true)['status'];
    }

    private function liveQuantity(int $productId): int
    {
        return (int) DB::table('product_recipes')->where('product_id', $productId)->sum('quantity_milli');
    }

    public function test_a_broken_due_version_does_not_hold_back_the_next_one(): void
    {
        [$first, $second] = [$this->product('Cà phê sữa đá'), $this->product('Bạc xỉu')];
        $broken = $this->due($first, [999999]);
        $good = $this->due($second, [$this->coffeeId]);
        Log::spy();

        $this->assertSame(['applied' => 1, 'failed' => 1], app(RecipeService::class)->runDueVersions());

        $this->assertSame(['scheduled', 'active'], [$this->versionStatus($broken), $this->versionStatus($good)]);
        $this->assertSame([18000, 20000], [$this->liveQuantity($first), $this->liveQuantity($second)]);

        // Later runs of the same day fail again, say so with the exit code, and do not repeat the warning.
        $this->artisan('cafe:recipes-apply-due')->expectsOutputToContain('lỗi 1')->assertExitCode(1);
        $this->assertSame(0, app(RecipeService::class)->applyDueVersions());
        $this->actingAs(User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]))->get('/ops/c03')->assertOk();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['version_id'] === $broken
            && $context['product_id'] === $first && $context['reason'] !== '' && ! str_contains($message, 'insert into'))->once();
    }

    public function test_a_due_version_without_ingredients_never_wipes_the_live_recipe(): void
    {
        $product = $this->product('Cà phê đen');
        $empty = $this->due($product, []);
        Log::spy();

        $this->assertSame(['applied' => 0, 'failed' => 1], app(RecipeService::class)->runDueVersions());
        $this->assertSame(['scheduled', 18000], [$this->versionStatus($empty), $this->liveQuantity($product)]);
    }

    public function test_the_newest_of_two_due_versions_becomes_the_live_recipe(): void
    {
        $product = $this->product('Cà phê muối');
        $older = $this->due($product, [$this->coffeeId], 2, 20000);
        $newer = $this->due($product, [$this->coffeeId], 3, 25000);

        $this->artisan('cafe:recipes-apply-due')->assertExitCode(0);
        $this->assertSame(['archived', 'active', 25000], [$this->versionStatus($older), $this->versionStatus($newer), $this->liveQuantity($product)]);
    }
}
