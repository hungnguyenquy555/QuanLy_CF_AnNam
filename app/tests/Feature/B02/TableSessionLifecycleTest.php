<?php

namespace Tests\Feature\B02;

use App\Domains\Shared\MoneyService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TableSessionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function seedEnvironment(): array
    {
        $branchId = \App\Domains\Shared\RbacService::defaultBranchId();

        $areaId = DB::table('areas')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'KV-01',
            'name' => 'Tầng 1',
            'floor' => 'Tầng 1',
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $makeTable = fn (string $code, string $name, int $capacity = 4): int => DB::table('cafe_tables')->insertGetId([
            'branch_id' => $branchId,
            'area_id' => $areaId,
            'area' => 'Tầng 1',
            'code' => $code,
            'name' => $name,
            'live_name' => $name,
            'capacity' => $capacity,
            'qr_token' => Str::random(40),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => $branchId, 'active' => true]);
        $manager = User::factory()->create(['role' => 'manager', 'branch_id' => $branchId, 'active' => true]);

        return [$branchId, $areaId, $makeTable, $cashier, $manager];
    }

    public function test_b02_10_11_16_open_session_tracks_status_duration_and_enforces_single_open_session(): void
    {
        [$branchId, $areaId, $makeTable, $cashier] = $this->seedEnvironment();
        $t1 = $makeTable('B01', 'Bàn 01', 4);
        $this->actingAs($cashier);

        // Exceeds capacity without override -> 422
        $this->postJson('/pos/b02/tables/'.$t1.'/open', [
            'guests_count' => 6,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        // Idempotent open session
        $key = (string) Str::uuid();
        $first = $this->postJson('/pos/b02/tables/'.$t1.'/open', [
            'guests_count' => 4,
            'idempotency_key' => $key,
        ])->assertOk();

        $replay = $this->postJson('/pos/b02/tables/'.$t1.'/open', [
            'guests_count' => 4,
            'idempotency_key' => $key,
        ])->assertOk();

        $this->assertTrue((bool) $replay->json('_replayed'));
        $this->assertSame($first->json('session_id'), $replay->json('session_id'));
        $this->assertSame(1, DB::table('table_sessions')->where('cafe_table_id', $t1)->whereNull('closed_at')->count());

        // Same key with different payload -> 409 conflict
        $this->postJson('/pos/b02/tables/'.$t1.'/open', [
            'guests_count' => 2,
            'idempotency_key' => $key,
        ])->assertStatus(409);

        // Different key on same already-open table -> 409 conflict (max 1 open session per table)
        $this->postJson('/pos/b02/tables/'.$t1.'/open', [
            'guests_count' => 2,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // B02.10 & B02.16: Check board status & elapsed duration after 45 minutes
        $this->travel(45)->minutes();

        $board = $this->getJson('/pos/b02')->assertOk();
        $tableData = collect($board->json('tables'))->firstWhere('id', $t1);
        $this->assertSame('serving', $tableData['board_status']);
        $this->assertGreaterThanOrEqual(45, (int) $tableData['using_minutes']);
    }

    public function test_b02_12_transfer_table_moves_session_revokes_old_session_qr_and_blocks_occupied_target(): void
    {
        [$branchId, $areaId, $makeTable, $cashier] = $this->seedEnvironment();
        $tableA = $makeTable('A01', 'Bàn A');
        $tableB = $makeTable('B01', 'Bàn B');
        $tableC = $makeTable('C01', 'Bàn C');
        $this->actingAs($cashier);

        // Open A and C
        $this->postJson('/pos/b02/tables/'.$tableA.'/open', ['guests_count' => 2, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->postJson('/pos/b02/tables/'.$tableC.'/open', ['guests_count' => 2, 'idempotency_key' => (string) Str::uuid()])->assertOk();

        $sessionA = DB::table('table_sessions')->where('cafe_table_id', $tableA)->whereNull('closed_at')->first();
        $oldSessionToken = $sessionA->session_token;

        DB::table('service_requests')->insert([
            'cafe_table_id' => $tableA,
            'table_session_id' => $sessionA->id,
            'type' => 'call_staff',
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Cannot transfer A to occupied C
        $this->postJson('/pos/b02/tables/'.$tableA.'/transfer', [
            'target_table_id' => $tableC,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Transfer A -> free B with idempotency
        $transferKey = (string) Str::uuid();
        $this->postJson('/pos/b02/tables/'.$tableA.'/transfer', [
            'target_table_id' => $tableB,
            'idempotency_key' => $transferKey,
        ])->assertOk();

        // Idempotent replay succeeds without error
        $this->postJson('/pos/b02/tables/'.$tableA.'/transfer', [
            'target_table_id' => $tableB,
            'idempotency_key' => $transferKey,
        ])->assertOk()->assertJsonPath('_replayed', true);

        $movedSession = DB::table('table_sessions')->find($sessionA->id);
        $this->assertSame($tableB, (int) $movedSession->cafe_table_id);
        $this->assertNotSame($oldSessionToken, $movedSession->session_token);
        $this->assertNull(DB::table('table_sessions')->where('cafe_table_id', $tableA)->whereNull('closed_at')->first());
        $this->assertSame($tableB, (int) DB::table('service_requests')->where('table_session_id', $sessionA->id)->value('cafe_table_id'));
    }

    public function test_b02_13_join_and_merge_tables_preserve_order_and_money(): void
    {
        [$branchId, $areaId, $makeTable, $cashier] = $this->seedEnvironment();
        $t1 = $makeTable('J01', 'Bàn Ghép 1');
        $t2 = $makeTable('J02', 'Bàn Ghép 2');
        $t3 = $makeTable('M03', 'Bàn Gộp 3');
        $this->actingAs($cashier);

        $productId = DB::table('products')->insertGetId([
            'name' => 'Trà đào',
            'category' => 'Trà',
            'price' => 40000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Open t1 and t3
        $open1 = $this->postJson('/pos/b02/tables/'.$t1.'/open', ['guests_count' => 2, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $open3 = $this->postJson('/pos/b02/tables/'.$t3.'/open', ['guests_count' => 3, 'idempotency_key' => (string) Str::uuid()])->assertOk();

        $batch1 = DB::table('order_batches')->insertGetId([
            'order_id' => $open1->json('order_id'),
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(40),
            'source' => 'pos',
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batch1,
            'product_id' => $productId,
            'name_snapshot' => 'Trà đào',
            'unit_price' => 40000,
            'quantity' => 2,
            'line_total' => 80000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $batch3 = DB::table('order_batches')->insertGetId([
            'order_id' => $open3->json('order_id'),
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(40),
            'source' => 'pos',
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batch3,
            'product_id' => $productId,
            'name_snapshot' => 'Trà đào',
            'unit_price' => 40000,
            'quantity' => 1,
            'line_total' => 40000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // B02.13 (join): Join free t2 onto serving t1
        $this->postJson('/pos/b02/tables/'.$t1.'/join', [
            'table_ids' => [$t2],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertSame((int) $open1->json('session_id'), (int) DB::table('cafe_tables')->where('id', $t2)->value('joined_session_id'));

        // B02.13 (merge): Merge serving t1 (plus its joined t2) into serving t3
        $this->postJson('/pos/b02/tables/'.$t1.'/merge', [
            'target_table_id' => $t3,
            'keep_joined' => false,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertSame('merged', DB::table('orders')->where('id', $open1->json('order_id'))->value('status'));
        $this->assertNotNull(DB::table('table_sessions')->where('id', $open1->json('session_id'))->value('closed_at'));
        $this->assertSame((int) $open3->json('session_id'), (int) DB::table('cafe_tables')->where('id', $t2)->value('joined_session_id'));
        $this->assertSame(120000, MoneyService::summarizeOrder((int) $open3->json('order_id'))['payable']);
    }

    public function test_b02_14_unjoin_and_split_items_preserve_exact_money_without_duplication(): void
    {
        [$branchId, $areaId, $makeTable, $cashier] = $this->seedEnvironment();
        $t1 = $makeTable('SP1', 'Bàn Tách 1');
        $t2 = $makeTable('SP2', 'Bàn Tách 2');
        $t3 = $makeTable('SP3', 'Bàn Tách 3');
        $this->actingAs($cashier);

        $productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa đá',
            'category' => 'Cà phê',
            'price' => 35000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $open = $this->postJson('/pos/b02/tables/'.$t1.'/open', ['guests_count' => 4, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->postJson('/pos/b02/tables/'.$t1.'/join', ['table_ids' => [$t2], 'idempotency_key' => (string) Str::uuid()])->assertOk();

        // B02.14 (unjoin)
        $this->postJson('/pos/b02/tables/'.$t2.'/unjoin', ['idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->assertNull(DB::table('cafe_tables')->where('id', $t2)->value('joined_session_id'));

        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $open->json('order_id'),
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(40),
            'source' => 'pos',
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Cà phê sữa đá',
            'unit_price' => 35000,
            'quantity' => 5,
            'line_total' => 175000,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ingredientId = DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt',
            'unit' => 'g',
            'stock_milli' => 500000,
            'reserved_milli' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_reservations')->insert([
            'order_item_id' => $itemId,
            'ingredient_id' => $ingredientId,
            'quantity_milli' => 100000,
            'status' => 'reserved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // B02.14 (split): Split 2 of 5 items to free t3 with idempotency
        $splitKey = (string) Str::uuid();
        $splitRes = $this->postJson('/pos/b02/tables/'.$t1.'/split', [
            'target_table_id' => $t3,
            'items' => [
                ['order_item_id' => $itemId, 'quantity' => 2],
            ],
            'idempotency_key' => $splitKey,
        ])->assertOk();

        // Replay must not duplicate split
        $this->postJson('/pos/b02/tables/'.$t1.'/split', [
            'target_table_id' => $t3,
            'items' => [
                ['order_item_id' => $itemId, 'quantity' => 2],
            ],
            'idempotency_key' => $splitKey,
        ])->assertOk()->assertJsonPath('_replayed', true);

        $origSummary = MoneyService::summarizeOrder((int) $open->json('order_id'));
        $newSummary = MoneyService::summarizeOrder((int) $splitRes->json('new_order_id'));

        $this->assertSame(105000, $origSummary['payable']);
        $this->assertSame(70000, $newSummary['payable']);
        $this->assertSame(175000, $origSummary['payable'] + $newSummary['payable']);
        $this->assertSame(100000, (int) DB::table('stock_reservations')->where('status', 'reserved')->sum('quantity_milli'));
    }

    public function test_b02_21_22_23_bill_summary_history_and_close_session_requires_zero_outstanding_unless_approved(): void
    {
        [$branchId, $areaId, $makeTable, $cashier, $manager] = $this->seedEnvironment();
        $t1 = $makeTable('CL1', 'Bàn Đóng 1');
        $t2 = $makeTable('CL2', 'Bàn Đóng 2');
        $this->actingAs($cashier);

        $productId = DB::table('products')->insertGetId([
            'name' => 'Bạc xỉu',
            'category' => 'Cà phê',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $open = $this->postJson('/pos/b02/tables/'.$t1.'/open', ['guests_count' => 2, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $orderId = (int) $open->json('order_id');
        $sessionId = (int) $open->json('session_id');
        $this->postJson('/pos/b02/tables/'.$t1.'/join', ['table_ids' => [$t2], 'idempotency_key' => (string) Str::uuid()])->assertOk();

        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(40),
            'source' => 'pos',
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Bạc xỉu',
            'unit_price' => 45000,
            'quantity' => 1,
            'line_total' => 45000,
            'status' => 'preparing',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // B02.21: View current bill
        $this->getJson('/pos/b02/tables/'.$t1)
            ->assertOk()
            ->assertJsonPath('summary.payable', 45000)
            ->assertJsonPath('summary.outstanding', 45000);

        $this->get('/pos/b02/tables/'.$t1)
            ->assertOk()
            ->assertSee('45.000');

        // B02.23: Cannot close while item is still preparing
        $this->postJson('/pos/b02/tables/'.$t1.'/close', [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Serve item -> still cannot close with outstanding > 0
        DB::table('order_items')->where('id', $itemId)->update(['status' => 'served', 'updated_at' => now()]);
        $this->postJson('/pos/b02/tables/'.$t1.'/close', [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Cashier cannot approve debt exception -> 403
        $this->postJson('/pos/b02/tables/'.$t1.'/close', [
            'approved_exception' => true,
            'exception_reason' => 'Khách quen nợ',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        // Record full payment -> outstanding becomes 0 -> close succeeds
        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => $cashier->id,
            'method' => 'cash',
            'amount' => 45000,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $closeKey = (string) Str::uuid();
        $this->postJson('/pos/b02/tables/'.$t1.'/close', ['idempotency_key' => $closeKey])->assertOk();
        $this->postJson('/pos/b02/tables/'.$t1.'/close', ['idempotency_key' => $closeKey])->assertOk()->assertJsonPath('_replayed', true);

        $closedSession = DB::table('table_sessions')->find($sessionId);
        $this->assertSame('closed', $closedSession->status);
        $this->assertSame($cashier->id, (int) $closedSession->closed_by);
        $this->assertNull($closedSession->session_token);
        $this->assertNull(DB::table('cafe_tables')->where('id', $t2)->value('joined_session_id'));
        $this->assertSame('completed', DB::table('orders')->where('id', $orderId)->value('status'));

        // B02.22: History displays closed session
        $this->get('/pos/b02/tables/'.$t1.'/history')
            ->assertOk()
            ->assertSee('45.000')
            ->assertSee($cashier->name);

        // Verify manager CAN close with approved debt exception when outstanding > 0
        $this->actingAs($manager);
        $open2 = $this->postJson('/pos/b02/tables/'.$t1.'/open', ['guests_count' => 1, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $batch2 = DB::table('order_batches')->insertGetId([
            'order_id' => $open2->json('order_id'),
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(40),
            'source' => 'pos',
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batch2,
            'product_id' => $productId,
            'name_snapshot' => 'Bạc xỉu',
            'unit_price' => 45000,
            'quantity' => 1,
            'line_total' => 45000,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/pos/b02/tables/'.$t1.'/close', [
            'approved_exception' => true,
            'exception_reason' => 'Khách quen ghi nợ cuối tuần',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $open2->json('order_id'),
            'action' => 'table.closed_with_debt_exception',
        ]);
    }
}
