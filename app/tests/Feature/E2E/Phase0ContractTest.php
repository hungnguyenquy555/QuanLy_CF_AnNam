<?php

namespace Tests\Feature\E2E;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\OutboxService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use App\Models\User;
use Database\Seeders\DemoCafeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Phase0ContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_is_idempotent_and_default_branch_exists(): void
    {
        $this->seed(DemoCafeSeeder::class);
        $countFirst = DB::table('products')->where('is_demo', true)->count();
        $this->seed(DemoCafeSeeder::class);
        $countSecond = DB::table('products')->where('is_demo', true)->count();

        $this->assertGreaterThan(0, $countFirst);
        $this->assertSame($countFirst, $countSecond);
        $this->assertGreaterThan(0, RbacService::defaultBranchId());
    }

    public function test_idempotency_replays_same_payload_and_rejects_different_payload_with_409(): void
    {
        $calls = 0;
        $key = (string) Str::uuid();

        $first = IdempotencyService::run('test.scope', $key, ['amount' => 35000, 'note' => 'Ly M'], function () use (&$calls): array {
            $calls++;

            return ['order_id' => 99, 'total' => 35000];
        });

        $second = IdempotencyService::run('test.scope', $key, ['note' => 'Ly M', 'amount' => 35000], function () use (&$calls): array {
            $calls++;

            return ['order_id' => 100, 'total' => 35000];
        });

        $this->assertSame(1, $calls);
        $this->assertFalse($first['_replayed']);
        $this->assertTrue($second['_replayed']);
        $this->assertSame(99, $second['order_id']);

        $this->expectException(HttpException::class);
        try {
            IdempotencyService::run('test.scope', $key, ['amount' => 40000, 'note' => 'Ly L'], fn () => ['order_id' => 101]);
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
            throw $e;
        }
    }

    public function test_money_discount_allocation_and_audit_masking_and_sequences(): void
    {
        $lines = [
            (object) ['id' => 1, 'line_total' => 60000],
            (object) ['id' => 2, 'line_total' => 40000],
        ];
        $shares = MoneyService::allocateDiscount($lines, 10000);
        $this->assertSame([1 => 6000, 2 => 4000], $shares);

        $auditId = AuditService::record('user.updated', 'user', 1, [
            'email' => 'staff@annam.test',
            'password' => 'super-secret-password',
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
        ]);
        $stored = DB::table('audit_logs')->find($auditId);
        $this->assertStringNotContainsString('super-secret-password', (string) $stored->details);
        $this->assertStringContainsString('[REDACTED]', (string) $stored->details);

        $code1 = DocumentSequenceService::next('ORD', 1, '20261206');
        $code2 = DocumentSequenceService::next('ORD', 1, '20261206');
        $this->assertSame('ORD-B1-20261206-00001', $code1);
        $this->assertSame('ORD-B1-20261206-00002', $code2);

        $eventUuid = OutboxService::publish('order.confirmed', 'order', 1, ['items' => 2], 1);
        $this->assertDatabaseHas('outbox_events', ['event_uuid' => $eventUuid, 'status' => 'pending']);
    }

    public function test_inventory_post_prep_cancel_classifies_waste_without_restoring_stock_and_payment_service_works(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner);

        $ingId = DB::table('ingredients')->insertGetId([
            'name' => 'Hạt cà phê Arabica',
            'unit' => 'g',
            'stock_milli' => 100000,
            'reserved_milli' => 0,
            'low_stock_milli' => 10000,
            'avg_cost' => '200.0000',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Americano Đá',
            'category' => 'Cà phê',
            'price' => 35000,
            'available' => true,
            'is_demo' => false,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 25000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('cash_shifts')->insert([
            'opened_by' => $owner->id,
            'opened_at' => now(),
            'opening_cash' => 500000,
            'status' => 'open',
            'open_marker' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = DB::table('orders')->insertGetId([
            'channel' => 'takeaway',
            'source' => 'pos',
            'status' => 'open',
            'is_demo' => false,
            'discount_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'source' => 'pos',
            'confirmed_by' => $owner->id,
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $item1 = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Americano Đá',
            'unit_price' => 35000,
            'quantity' => 1,
            'line_total' => 35000,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $item2 = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Americano Đá',
            'unit_price' => 35000,
            'quantity' => 1,
            'line_total' => 35000,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        InventoryService::reserveForBatch($batchId);
        $ingAfterReserve = DB::table('ingredients')->find($ingId);
        $this->assertSame(100000, (int) $ingAfterReserve->stock_milli);
        $this->assertSame(50000, (int) $ingAfterReserve->reserved_milli);

        InventoryService::consumeForItem($item1);
        DB::table('order_items')->where('id', $item1)->update(['status' => 'preparing']);
        InventoryService::classifyCancelledAfterPrep($item1, 'Khách đổi ý sau khi pha');
        DB::table('order_items')->where('id', $item1)->update(['status' => 'cancelled']);

        $ingAfterPostPrepCancel = DB::table('ingredients')->find($ingId);
        $this->assertSame(75000, (int) $ingAfterPostPrepCancel->stock_milli);
        $this->assertSame(25000, (int) $ingAfterPostPrepCancel->reserved_milli);
        $this->assertDatabaseHas('waste_classifications', [
            'order_item_id' => $item1,
            'kind' => 'cancelled_after_prep',
            'quantity_milli' => 25000,
            'cost_amount' => 5000,
        ]);

        InventoryService::consumeForItem($item2);
        DB::table('order_items')->where('id', $item2)->update(['status' => 'served']);

        $payResult = PaymentService::recordPayment($orderId, [
            'method' => 'cash',
            'amount' => 35000,
            'tendered' => 50000,
            'request_key' => (string) Str::uuid(),
        ]);
        $this->assertTrue($payResult['completed']);
        $this->assertSame(15000, $payResult['change']);
        $this->assertSame(0, $payResult['outstanding']);
    }
}
