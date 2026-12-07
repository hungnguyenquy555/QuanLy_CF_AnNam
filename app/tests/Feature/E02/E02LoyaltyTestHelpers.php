<?php

namespace Tests\Feature\E02;

use App\Models\User;
use App\Support\OrderLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait E02LoyaltyTestHelpers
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
    private function customer(string $name = 'Nguyễn Văn Khách', array $overrides = []): int
    {
        return (int) DB::table('customers')->insertGetId($overrides + [
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@example.test',
            'phone' => '0901234567',
            'password' => bcrypt('password123'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Đơn mang đi đang mở với một món đã phục vụ.
     */
    private function openOrder(int $customerId, int $amount): int
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'table_session_id' => null,
            'channel' => 'takeaway',
            'customer_id' => $customerId,
            'is_demo' => false,
            'status' => 'open',
            'discount_amount' => 0,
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
            'name' => 'Cà phê sữa '.Str::random(4),
            'category' => 'Cà phê',
            'price' => $amount,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Cà phê sữa',
            'unit_price' => $amount,
            'quantity' => 1,
            'line_total' => $amount,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

    private function pay(int $orderId, int $amount): void
    {
        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => User::query()->value('id') ?? $this->makeStaff('cashier')->id,
            'method' => 'transfer',
            'amount' => $amount,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Đơn đã thanh toán đủ và hoàn tất qua luồng thật (OrderLedger::tryComplete → Loyalty cộng điểm).
     */
    private function completedOrder(int $customerId, int $amount): int
    {
        $orderId = $this->openOrder($customerId, $amount);
        $this->pay($orderId, $amount);
        $this->assertTrue(DB::transaction(fn (): bool => OrderLedger::tryComplete($orderId)));

        return $orderId;
    }

    private function balance(int $customerId): int
    {
        return (int) DB::table('customer_loyalty')->where('customer_id', $customerId)->value('points');
    }

    private function ledgerSum(int $customerId): int
    {
        return (int) DB::table('loyalty_transactions')->where('customer_id', $customerId)->sum('points');
    }

    private function assertBalanceMatchesLedger(int $customerId): void
    {
        $this->assertSame($this->ledgerSum($customerId), $this->balance($customerId), 'Số dư điểm phải bằng tổng sổ cái.');
    }
}
