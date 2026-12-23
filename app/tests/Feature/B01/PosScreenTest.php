<?php

namespace Tests\Feature\B01;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosScreenTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function makeProduct(string $name, int $price, bool $available = true): int
    {
        return DB::table('products')->insertGetId([
            'name' => $name,
            'category' => 'Cà phê',
            'price' => $price,
            'available' => $available,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeTable(string $name, bool $active = true): int
    {
        return DB::table('cafe_tables')->insertGetId([
            'name' => $name,
            'live_name' => $name,
            'active' => $active,
            'qr_token' => Str::random(32),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_b01_screen_lists_products_tables_and_renders_page(): void
    {
        $cashier = $this->makeStaff('cashier');
        $this->makeProduct('Cà phê sữa đá', 29000);
        $this->makeTable('Bàn 01');

        $this->actingAs($cashier)->get('/pos/b01')->assertOk()->assertSee('Bàn 01')->assertSee('Gửi pha chế')
            ->assertSee(json_encode(route('b01.send')), false)
            ->assertSee(json_encode(url('/staff/orders')), false);
        $this->actingAs($this->makeStaff('waiter'))->get('/pos/b01')->assertOk()
            ->assertSee(json_encode(url('/pos/b04/orders')), false)
            ->assertDontSee(route('staff.orders').'"', false);

        $this->actingAs($cashier)->getJson('/pos/b01')
            ->assertOk()
            ->assertJsonPath('products.0.name', 'Cà phê sữa đá')
            ->assertJsonPath('shiftOpen', false);

        $this->actingAs($cashier)->getJson('/pos/b01/products?q=sữa')
            ->assertOk()
            ->assertJsonCount(1, 'products');
    }

    public function test_b01_price_is_computed_on_server_and_identical_lines_are_merged(): void
    {
        $cashier = $this->makeStaff('cashier');
        $productId = $this->makeProduct('Bạc xỉu', 32000);

        $this->actingAs($cashier)->postJson('/pos/b01/price', [
            'channel' => 'takeaway',
            'lines' => [
                ['product_id' => $productId, 'quantity' => 1, 'unit_price' => 1],
                ['product_id' => $productId, 'quantity' => 2],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.quantity', 3)
            ->assertJsonPath('lines.0.unit_price', 32000)
            ->assertJsonPath('subtotal', 96000)
            ->assertJsonPath('total', 96000);
    }

    public function test_b01_unavailable_product_is_rejected_when_pricing(): void
    {
        $cashier = $this->makeStaff('cashier');
        $productId = $this->makeProduct('Trà đào', 35000, false);

        $this->actingAs($cashier)->postJson('/pos/b01/price', [
            'channel' => 'takeaway',
            'lines' => [['product_id' => $productId, 'quantity' => 1]],
        ])->assertStatus(422);
    }

    public function test_b01_drafts_are_kept_per_employee(): void
    {
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');
        $productId = $this->makeProduct('Cà phê đen', 25000);

        $this->actingAs($cashier)->postJson('/pos/b01/drafts', [
            'cart_key' => 'takeaway',
            'request_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $productId, 'quantity' => 2, 'note' => 'ít đá']],
        ])->assertOk()->assertJsonPath('saved', true);

        $this->actingAs($cashier)->getJson('/pos/b01/drafts/takeaway')
            ->assertOk()
            ->assertJsonPath('draft.lines.0.product_id', $productId)
            ->assertJsonPath('draft.lines.0.quantity', 2);

        $this->actingAs($waiter)->getJson('/pos/b01/drafts/takeaway')
            ->assertOk()
            ->assertJsonPath('draft', null);
    }

    public function test_b01_send_takeaway_is_idempotent_and_audited(): void
    {
        $cashier = $this->makeStaff('cashier');
        $productId = $this->makeProduct('Cà phê muối', 39000);
        $payload = [
            'request_key' => (string) Str::uuid(),
            'channel' => 'takeaway',
            'lines' => [['product_id' => $productId, 'quantity' => 2]],
        ];

        $first = $this->actingAs($cashier)->postJson('/pos/b01/send', $payload)
            ->assertCreated()
            ->assertJsonPath('subtotal', 78000);
        $this->assertNotNull($first->json('pickup_number'));

        $this->actingAs($cashier)->postJson('/pos/b01/send', $payload)
            ->assertSuccessful()
            ->assertJsonPath('order_id', $first->json('order_id'));

        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('order_batches')->count());
        $this->assertSame(1, DB::table('order_items')->count());
        $this->assertDatabaseHas('order_batches', ['status' => 'confirmed', 'source' => 'pos']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pos.order_sent']);

        $this->actingAs($cashier)->postJson('/pos/b01/send', array_merge($payload, [
            'lines' => [['product_id' => $productId, 'quantity' => 5]],
        ]))->assertStatus(409);
    }

    public function test_b01_dine_in_requires_an_active_table(): void
    {
        $cashier = $this->makeStaff('cashier');
        $productId = $this->makeProduct('Sinh tố bơ', 45000);
        $closedTable = $this->makeTable('Bàn ngừng', false);
        $openTable = $this->makeTable('Bàn 02');
        $lines = [['product_id' => $productId, 'quantity' => 1]];

        $this->actingAs($cashier)->postJson('/pos/b01/send', [
            'request_key' => (string) Str::uuid(), 'channel' => 'dine_in', 'lines' => $lines,
        ])->assertStatus(422);

        $this->actingAs($cashier)->postJson('/pos/b01/send', [
            'request_key' => (string) Str::uuid(), 'channel' => 'dine_in', 'table_id' => $closedTable, 'lines' => $lines,
        ])->assertStatus(409);

        $this->actingAs($cashier)->postJson('/pos/b01/send', [
            'request_key' => (string) Str::uuid(), 'channel' => 'dine_in', 'table_id' => $openTable, 'lines' => $lines,
        ])->assertCreated();

        $this->assertDatabaseHas('orders', ['channel' => 'dine_in', 'status' => 'open']);
        $this->assertDatabaseHas('table_sessions', ['cafe_table_id' => $openTable]);
    }

    public function test_b01_roles_without_pos_access_get_403(): void
    {
        $productId = $this->makeProduct('Cacao', 30000);

        foreach (['barista', 'accountant'] as $role) {
            $staff = $this->makeStaff($role);
            $this->actingAs($staff)->get('/pos/b01')->assertForbidden();
            $this->actingAs($staff)->postJson('/pos/b01/send', [
                'request_key' => (string) Str::uuid(),
                'channel' => 'takeaway',
                'lines' => [['product_id' => $productId, 'quantity' => 1]],
            ])->assertForbidden();
        }

        $this->assertSame(0, DB::table('orders')->count());
    }
}
