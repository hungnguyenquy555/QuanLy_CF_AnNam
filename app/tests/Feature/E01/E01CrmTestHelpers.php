<?php

namespace Tests\Feature\E01;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait E01CrmTestHelpers
{
    private function makeStaff(string $role): User
    {
        $branchId = DB::table('branches')->where('is_default', true)->value('id') ?? DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Chính', 'code' => 'MAIN', 'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true, 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::factory()->create([
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    /**
     * Hồ sơ khách như tài khoản website (A08) tạo ra.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function customer(array $overrides = []): int
    {
        return (int) DB::table('customers')->insertGetId($overrides + [
            'name' => 'Nguyễn Văn An',
            'email' => 'khach'.Str::lower(Str::random(6)).'@example.com',
            'phone' => null,
            'password' => Hash::make('secret-password'),
            'marketing_email' => false,
            'marketing_sms' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function product(string $name = 'Cà phê sữa đá', int $price = 30000): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name, 'category' => 'Cà phê', 'price' => $price, 'available' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Đơn có 1 dòng món đã phục vụ; trả về id đơn.
     */
    private function order(int $customerId, int $productId, int $quantity, int $unitPrice, string $status = 'completed', ?string $completedAt = null, bool $demo = false): int
    {
        $completedAt ??= now()->toDateTimeString();
        $orderId = (int) DB::table('orders')->insertGetId([
            'table_session_id' => null,
            'channel' => 'takeaway',
            'source' => 'pos',
            'status' => $status,
            'is_demo' => $demo,
            'customer_id' => $customerId,
            'discount_amount' => 0,
            'completed_at' => $status === 'completed' ? $completedAt : null,
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(40),
            'status' => 'confirmed', 'created_at' => $completedAt, 'updated_at' => $completedAt,
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId, 'product_id' => $productId, 'name_snapshot' => (string) DB::table('products')->where('id', $productId)->value('name'),
            'unit_price' => $unitPrice, 'quantity' => $quantity, 'line_total' => $unitPrice * $quantity,
            'status' => 'served', 'created_at' => $completedAt, 'updated_at' => $completedAt,
        ]);

        return $orderId;
    }

    private function refund(int $orderId, int $amount, User $by): int
    {
        return (int) DB::table('refunds')->insertGetId([
            'order_id' => $orderId, 'user_id' => $by->id, 'method' => 'cash', 'amount' => $amount,
            'revenue_adjustment' => $amount, 'reason' => 'Khách trả món', 'request_key' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function loyalty(int $customerId, int $points, string $tier = 'standard'): void
    {
        DB::table('customer_loyalty')->insert([
            'customer_id' => $customerId, 'points' => $points, 'lifetime_points' => $points, 'tier' => $tier,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('loyalty_transactions')->insert([
            'customer_id' => $customerId, 'kind' => 'earn', 'points' => $points, 'note' => 'Điểm ban đầu',
            'source_key' => 'test:'.Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
