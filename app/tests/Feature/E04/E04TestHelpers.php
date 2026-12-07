<?php

namespace Tests\Feature\E04;

use App\Models\User;
use App\Support\OrderLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait E04TestHelpers
{
    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCustomer(string $name = 'Khách Voucher', array $overrides = []): int
    {
        return (int) DB::table('customers')->insertGetId($overrides + [
            'name' => $name,
            'code' => 'KH-'.strtoupper(Str::random(6)),
            'email' => Str::slug($name).'-'.Str::random(6).'@example.test',
            'phone' => '09'.random_int(10000000, 99999999),
            'password' => bcrypt('password123'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<int>  $customerIds
     */
    private function makeSegment(string $name = 'Nhóm VIP', array $customerIds = []): int
    {
        $segmentId = (int) DB::table('crm_segments')->insertGetId([
            'name' => $name,
            'kind' => 'manual',
            'rules' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($customerIds as $customerId) {
            DB::table('crm_segment_members')->insertOrIgnore([
                'segment_id' => $segmentId,
                'customer_id' => $customerId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $segmentId;
    }

    private function makeOpenOrder(?int $customerId, int $subtotal): int
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'order_code' => 'ORD-'.strtoupper(Str::random(8)),
            'table_session_id' => null,
            'channel' => 'takeaway',
            'customer_id' => $customerId,
            'is_demo' => false,
            'status' => 'open',
            'discount_amount' => 0,
            'voucher_discount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = (int) DB::table('products')->insertGetId([
            'name' => 'Trà sữa '.Str::random(4),
            'category' => 'Trà sữa',
            'price' => $subtotal,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_items')->insert([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Trà sữa',
            'unit_price' => $subtotal,
            'quantity' => 1,
            'line_total' => $subtotal,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

    private function makeCompletedOrder(int $customerId, int $subtotal, ?int $actorId = null): int
    {
        $orderId = $this->makeOpenOrder($customerId, $subtotal);
        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => $actorId ?? $this->makeStaff('cashier')->id,
            'method' => 'transfer',
            'amount' => $subtotal,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertTrue(DB::transaction(fn (): bool => OrderLedger::tryComplete($orderId)));

        return $orderId;
    }
}
