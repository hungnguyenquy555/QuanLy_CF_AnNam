<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MenuDeleteTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: int, 1: int}
     */
    private function menu(): array
    {
        DB::table('cafe_tables')->insert([
            'name' => 'Bàn 01', 'live_name' => 'Bàn 01', 'qr_token' => 'test-token', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Cà phê', 'icon' => '☕', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $product = fn (string $name): int => DB::table('products')->insertGetId([
            'name' => $name, 'category' => 'Cà phê', 'category_id' => $categoryId, 'price' => 35000,
            'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$product('Cà phê đã bán'), $product('Món chưa bán')];
    }

    public function test_owner_deletes_a_sold_item_which_leaves_every_menu_but_keeps_history_and_can_be_restored(): void
    {
        [$soldId] = $this->menu();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $soldId, 'quantity' => 1]]])->assertRedirect();

        $this->actingAs($owner)->get('/admin/products')->assertOk()->assertSee('Cà phê đã bán')->assertSee(route('admin.products.delete', $soldId));
        $this->actingAs($owner)->post(route('admin.products.delete', $soldId))
            ->assertRedirect(route('admin.products'))->assertSessionHas('success');

        $this->assertNotNull(DB::table('products')->where('id', $soldId)->value('discontinued_at'));
        $this->assertSame(1, DB::table('order_items')->where('product_id', $soldId)->count());
        $this->actingAs($owner)->get('/admin/products')->assertOk()->assertDontSee(route('admin.products.delete', $soldId))->assertSee('Món đã xóa (1)');
        $this->actingAs($owner)->get('/admin/products?status=deleted')->assertOk()->assertSee('Cà phê đã bán')->assertSee('Khôi phục');
        $this->actingAs($owner)->get('/admin/products/'.$soldId)->assertNotFound();
        $this->actingAs($owner)->post('/admin/products/'.$soldId.'/update', ['name' => 'X', 'category_id' => 1, 'price' => 1, 'available' => 1])->assertSessionHasErrors();
        $this->assertSame('Cà phê đã bán', DB::table('products')->where('id', $soldId)->value('name'));
        $this->get('/qr/test-token')->assertOk()->assertDontSee('Cà phê đã bán');
        $this->get('/menu')->assertOk()->assertDontSee('Cà phê đã bán');
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $soldId, 'quantity' => 1]]])
            ->assertSessionHasErrors();

        $this->actingAs($owner)->post(route('admin.products.restore', $soldId))->assertRedirect(route('admin.products.edit', $soldId));
        $restored = DB::table('products')->find($soldId);
        $this->assertNull($restored->discontinued_at);
        $this->assertFalse((bool) $restored->available);
    }

    public function test_an_item_never_sold_is_removed_for_good_and_only_the_owner_can_delete(): void
    {
        [, $unsoldId] = $this->menu();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)->post(route('admin.products.delete', $unsoldId))->assertForbidden();

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post(route('admin.products.delete', $unsoldId))->assertRedirect(route('admin.products'));
        $this->assertDatabaseMissing('products', ['id' => $unsoldId]);
        $this->actingAs($owner)->post(route('admin.products.delete', $unsoldId))->assertNotFound();
    }
}
