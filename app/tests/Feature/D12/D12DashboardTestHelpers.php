<?php

namespace Tests\Feature\D12;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait D12DashboardTestHelpers
{
    private function branchId(): int
    {
        $existing = DB::table('branches')->where('is_default', true)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Chính', 'code' => 'MAIN', 'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true, 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function staff(string $role, ?int $branchId = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'branch_id' => $branchId ?? $this->branchId(),
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function product(string $name, int $price = 30000, array $extra = []): int
    {
        return (int) DB::table('products')->insertGetId($extra + [
            'name' => $name, 'price' => $price, 'available' => true, 'is_demo' => false,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    /**
     * Tạo đơn kèm dòng món đã xác nhận. Mỗi dòng: [product_id, quantity, unit_price, status?].
     *
     * @param  list<array{0: int, 1: int, 2: int, 3?: string}>  $lines
     * @param  array<string, mixed>  $attributes
     * @return array{id: int, items: list<int>}
     */
    private function order(array $lines, array $attributes = []): array
    {
        $at = $attributes['completed_at'] ?? $attributes['created_at'] ?? now();
        $orderId = (int) DB::table('orders')->insertGetId($attributes + [
            'channel' => 'takeaway', 'source' => 'pos', 'status' => 'completed', 'is_demo' => false,
            'discount_amount' => 0, 'completed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => (string) Str::uuid(),
            'status' => 'confirmed', 'created_at' => $at, 'updated_at' => $at,
        ]);
        $items = [];
        foreach ($lines as $line) {
            $items[] = (int) DB::table('order_items')->insertGetId([
                'order_batch_id' => $batchId, 'product_id' => $line[0],
                'name_snapshot' => (string) DB::table('products')->where('id', $line[0])->value('name'),
                'unit_price' => $line[2], 'quantity' => $line[1], 'line_total' => $line[1] * $line[2],
                'status' => $line[3] ?? 'served', 'created_at' => $at, 'updated_at' => $at,
                'cancelled_at' => ($line[3] ?? 'served') === 'cancelled' ? $at : null,
            ]);
        }

        return ['id' => $orderId, 'items' => $items];
    }

    private function payment(int $orderId, int $userId, string $method, int $amount, mixed $at = null): int
    {
        return (int) DB::table('payments')->insertGetId([
            'order_id' => $orderId, 'user_id' => $userId, 'method' => $method, 'amount' => $amount,
            'request_key' => (string) Str::uuid(), 'status' => 'succeeded', 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
        ]);
    }

    private function refund(int $orderId, int $userId, int $amount, int $revenueAdjustment, string $method = 'cash', mixed $at = null, ?int $itemId = null): int
    {
        return (int) DB::table('refunds')->insertGetId([
            'order_id' => $orderId, 'user_id' => $userId, 'method' => $method, 'amount' => $amount,
            'revenue_adjustment' => $revenueAdjustment, 'reason' => 'Khách trả món', 'request_key' => (string) Str::uuid(),
            'status' => 'succeeded', 'order_item_id' => $itemId, 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
        ]);
    }

    private function ingredient(string $name, array $extra = []): int
    {
        return (int) DB::table('ingredients')->insertGetId($extra + [
            'name' => $name, 'unit' => 'g', 'stock_milli' => 0, 'reserved_milli' => 0, 'low_stock_milli' => 0,
            'avg_cost' => '0', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function consumption(int $ingredientId, int $itemId, int $milli, string $unitCost, string $type = 'consume', mixed $at = null): void
    {
        DB::table('stock_movements')->insert([
            'ingredient_id' => $ingredientId, 'order_item_id' => $itemId, 'type' => $type, 'change_milli' => -$milli,
            'unit_cost' => $unitCost, 'reason' => 'Pha chế', 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
        ]);
    }

    private function voucher(string $direction, string $category, int $amount, string $date, string $fund = 'cash', string $status = 'posted'): int
    {
        return (int) DB::table('finance_vouchers')->insertGetId([
            'direction' => $direction, 'category_code' => $category, 'amount' => $amount, 'fund' => $fund,
            'description' => 'Phiếu '.$category, 'source_key' => 'test:'.Str::uuid(), 'status' => $status,
            'occurred_at' => $date, 'paid_at' => $status === 'posted' ? $date : null,
            'created_at' => $date.' 09:00:00', 'updated_at' => $date.' 09:00:00',
        ]);
    }

    private function cashBook(string $fund, string $direction, int $amount, string $category, string $at): void
    {
        DB::table('finance_cash_book')->insert([
            'occurred_at' => $at, 'fund' => $fund, 'direction' => $direction, 'amount' => $amount,
            'category_code' => $category, 'description' => 'Bút toán '.$category, 'source_key' => 'test:'.Str::uuid(),
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function cafeTable(string $name, array $extra = []): int
    {
        return (int) DB::table('cafe_tables')->insertGetId($extra + [
            'name' => $name, 'qr_token' => (string) Str::random(32), 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function tableSession(int $tableId, ?int $guests, bool $open = false): int
    {
        return (int) DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $tableId, 'status' => $open ? 'active' : 'closed', 'guests_count' => $guests,
            'closed_at' => $open ? null : now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboard(User $user, array $query = []): array
    {
        return $this->actingAs($user)->getJson('/mgmt/d12?'.http_build_query($query))->assertOk()->json('data');
    }

    private function freeze(string $at = '2026-11-15 15:00:00'): void
    {
        Carbon::setTestNow($at);
        \Carbon\CarbonImmutable::setTestNow($at);
    }
}
