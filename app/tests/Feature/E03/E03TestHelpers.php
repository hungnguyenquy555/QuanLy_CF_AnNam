<?php

namespace Tests\Feature\E03;

use App\Models\User;
use App\Support\OrderLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait E03TestHelpers
{
    private function defaultBranchId(): int
    {
        $id = DB::table('branches')->where('is_default', true)->value('id')
            ?? DB::table('branches')->where('active', true)->orderBy('id')->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Cơ sở chính',
            'code' => 'MAIN',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeStaff(string $role, ?int $branchId = null): User
    {
        $branchId ??= $this->defaultBranchId();

        return User::factory()->create([
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function makeCategory(string $name = 'Đồ uống'): int
    {
        $existingId = DB::table('categories')->where('name', $name)->value('id');
        if ($existingId !== null) {
            return (int) $existingId;
        }

        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'code' => 'CAT-'.Str::upper(Str::random(5)),
            'slug' => 'cat-'.Str::lower(Str::random(6)),
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeProduct(string $name, int $price, ?int $categoryId = null, bool $available = true): int
    {
        $categoryId ??= $this->makeCategory();

        return (int) DB::table('products')->insertGetId([
            'sku' => 'SP-'.Str::upper(Str::random(6)),
            'name' => $name,
            'category_id' => $categoryId,
            'category' => 'Thực đơn',
            'price' => $price,
            'available' => $available,
            'station_code' => 'HOT_BAR',
            'sort_order' => 1,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeIngredientWithBom(int $productId, int $qtyMilli, int $stockMilli, int $avgCost = 1000, int $reservedMilli = 0): int
    {
        $ingId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'NL '.Str::random(5),
            'unit' => 'g',
            'stock_milli' => $stockMilli,
            'reserved_milli' => $reservedMilli,
            'avg_cost' => $avgCost,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => $qtyMilli,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $ingId;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCustomer(array $overrides = []): int
    {
        return (int) DB::table('customers')->insertGetId($overrides + [
            'name' => 'Khách Hàng '.Str::random(4),
            'email' => 'khach.'.Str::lower(Str::random(6)).'@example.test',
            'phone' => '090'.random_int(1000000, 9999999),
            'password' => Hash::make('password123'),
            'marketing_email' => false,
            'marketing_sms' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function setCustomerLoyalty(int $customerId, string $tier, int $points = 100): void
    {
        DB::table('customer_loyalty')->updateOrInsert(
            ['customer_id' => $customerId],
            [
                'points' => $points,
                'lifetime_points' => $points,
                'tier' => $tier,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    /**
     * @param  list<array{product_id: int, quantity?: int, unit_price?: int, note?: string|null, cogs_amount?: int}>  $lines
     * @param  array<string, mixed>  $orderOverrides
     */
    private function makeOpenOrder(array $lines, array $orderOverrides = []): int
    {
        $branchId = $orderOverrides['branch_id'] ?? $this->defaultBranchId();
        $now = now();

        $orderId = (int) DB::table('orders')->insertGetId($orderOverrides + [
            'branch_id' => $branchId,
            'table_session_id' => null,
            'channel' => 'takeaway',
            'source' => 'pos',
            'status' => 'open',
            'is_demo' => false,
            'discount_amount' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($lines as $line) {
            $product = DB::table('products')->find($line['product_id']);
            $qty = max(1, (int) ($line['quantity'] ?? 1));
            $unitPrice = (int) ($line['unit_price'] ?? $product->price);

            DB::table('order_items')->insert([
                'order_batch_id' => $batchId,
                'product_id' => $line['product_id'],
                'name_snapshot' => (string) $product->name,
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'line_total' => $unitPrice * $qty,
                'cogs_amount' => (int) ($line['cogs_amount'] ?? 0),
                'note' => $line['note'] ?? null,
                'status' => 'served',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $orderId;
    }

    private function completeOrder(int $orderId, ?User $cashier = null): void
    {
        $cashier ??= $this->makeStaff('cashier');

        // Bảo đảm mọi món (kể cả quà tặng vừa thêm) đều ở trạng thái served.
        DB::table('order_items')
            ->whereIn('order_batch_id', DB::table('order_batches')->where('order_id', $orderId)->pluck('id'))
            ->where('status', '!=', 'cancelled')
            ->update(['status' => 'served', 'updated_at' => now()]);

        $order = DB::table('orders')->find($orderId);
        $summary = OrderLedger::summary($order);

        if ($summary['outstanding'] > 0) {
            DB::table('payments')->insert([
                'order_id' => $orderId,
                'user_id' => $cashier->id,
                'method' => 'cash',
                'amount' => $summary['outstanding'],
                'request_key' => (string) Str::uuid(),
                'status' => 'succeeded',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $completed = DB::transaction(fn (): bool => OrderLedger::tryComplete($orderId));
        $this->assertTrue($completed, 'Đơn #' . $orderId . ' phải hoàn tất được qua OrderLedger::tryComplete.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createAndActivatePromo(User $actor, array $payload): int
    {
        $id = (int) $this->actingAs($actor)
            ->postJson('/crm/e03', $payload + ['request_key' => (string) Str::uuid()])
            ->assertCreated()
            ->json('data.resource_id');

        $this->actingAs($actor)
            ->postJson('/crm/e03/' . $id . '/activate')
            ->assertOk();

        return $id;
    }
}
