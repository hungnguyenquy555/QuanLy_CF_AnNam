<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Support\Loyalty;
use App\Support\OrderLedger;
use App\Support\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CoreSrsHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_matrix_blocks_cashier_action(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        DB::table('role_permissions')->updateOrInsert(
            ['role' => 'cashier', 'permission' => 'orders.pay'],
            ['allowed' => false, 'created_at' => now(), 'updated_at' => now()],
        );
        $this->actingAs($cashier)
            ->post('/staff/orders/123/pay', [
                'method' => 'cash',
                'amount' => 1000,
                'request_key' => (string) Str::uuid(),
            ])
            ->assertForbidden();
    }

    public function test_voucher_is_applied_redeemed_and_loyalty_is_awarded_on_completion(): void
    {
        $customer = Customer::create([
            'name' => 'Khách lõi',
            'email' => 'khachloi@example.test',
            'password' => 'password123',
        ]);
        $voucherId = DB::table('marketing_vouchers')->insertGetId([
            'code' => 'CORE10',
            'name' => 'Giảm lõi',
            'type' => 'percent',
            'value' => 10,
            'min_order' => 0,
            'per_customer_limit' => 1,
            'active' => true,
            'created_by' => User::factory()->create(['role' => 'owner'])->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'table_session_id' => null,
            'channel' => 'takeaway',
            'customer_id' => $customer->id,
            'is_demo' => false,
            'status' => 'open',
            'discount_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê lõi',
            'category' => 'Cà phê',
            'price' => 100000,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Cà phê',
            'unit_price' => 100000,
            'quantity' => 1,
            'line_total' => 100000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertEquals(10000, Voucher::applyToOrder($orderId, 'CORE10'));
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'voucher_id' => $voucherId,
            'voucher_discount' => 10000,
        ]);

        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => User::factory()->create(['role' => 'cashier'])->id,
            'method' => 'cash',
            'amount' => 90000,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertTrue(OrderLedger::tryComplete($orderId));
        $this->assertDatabaseHas('voucher_redemptions', [
            'voucher_id' => $voucherId,
            'customer_id' => $customer->id,
            'order_id' => $orderId,
            'discount_amount' => 10000,
        ]);
        $this->assertDatabaseHas('customer_loyalty', [
            'customer_id' => $customer->id,
            'points' => 90,
        ]);

        Loyalty::reverseForRefund(123, $customer->id, 9000);
        $this->assertDatabaseHas('loyalty_transactions', [
            'customer_id' => $customer->id,
            'kind' => 'refund',
            'points' => -9,
        ]);
    }
}
