<?php

namespace Tests\Feature\C04;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class C04StockDocumentsTest extends TestCase
{
    use InteractsWithC04Stock;
    use RefreshDatabase;

    public function test_rbac_blocks_other_roles_and_hides_cost_without_cost_permission(): void
    {
        $ingredientId = $this->ingredient('Sữa tươi', 'ml', ['stock_milli' => 5000, 'avg_cost' => '30.0000']);

        foreach (['waiter', 'cashier', 'barista', 'marketing'] as $role) {
            $user = $this->c04User($role);
            $this->actingAs($user)->get('/ops/c04')->assertForbidden();
            $this->actingAs($user)->getJson('/ops/c04/movements')->assertForbidden();
            $this->actingAs($user)->postJson('/ops/c04/documents', [
                'kind' => 'issue',
                'warehouse_id' => $this->mainWarehouseId(),
                'reason' => 'x',
                'request_key' => (string) Str::uuid(),
                'lines' => [['ingredient_id' => $ingredientId, 'quantity' => '1']],
            ])->assertForbidden();
        }

        $accountant = $this->c04User('accountant');
        $this->actingAs($accountant)->getJson('/ops/c04')->assertOk()->assertJsonPath('balances.0.value', 150);
        $this->actingAs($accountant)->postJson('/ops/c04/documents', [
            'kind' => 'issue',
            'warehouse_id' => $this->mainWarehouseId(),
            'reason' => 'x',
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredientId, 'quantity' => '1']],
        ])->assertForbidden();

        $warehouseKeeper = $this->c04User('warehouse');
        $balance = $this->actingAs($warehouseKeeper)->getJson('/ops/c04')->assertOk()->json('balances.0');
        $this->assertArrayNotHasKey('value', $balance);
        $this->assertArrayNotHasKey('avg_cost', $balance);
        $this->actingAs($warehouseKeeper)->postJson('/ops/c04/warehouses', ['name' => 'Kho phụ'])->assertForbidden();
        $this->actingAs($warehouseKeeper)->postJson('/ops/c04/settings/expiry', ['days' => 3])->assertForbidden();

        $this->actingAs($this->c04User('owner'))->get('/ops/c04')->assertOk()->assertSee('Số lượng tồn kho')->assertSee('Sữa tươi');
    }

    public function test_c04_01_warehouse_crud_and_deactivation_rules(): void
    {
        $manager = $this->c04User('manager');
        $this->actingAs($manager);

        $warehouseId = $this->postJson('/ops/c04/warehouses', ['code' => 'bar', 'name' => 'Kho quầy bar', 'is_default' => false])
            ->assertCreated()
            ->assertJsonPath('warehouse.code', 'BAR')
            ->json('warehouse.id');
        $this->assertNotNull(DB::table('warehouses')->where('id', $warehouseId)->value('branch_id'));
        $this->postJson('/ops/c04/warehouses', ['name' => 'kho quầy BAR'])->assertStatus(422);

        $this->putJson('/ops/c04/warehouses/'.$warehouseId, ['code' => 'BAR', 'name' => 'Kho quầy pha chế'])
            ->assertOk()->assertJsonPath('warehouse.name', 'Kho quầy pha chế');

        $ingredientId = $this->ingredient('Đường', 'g');
        $this->receive($ingredientId, '1', 20000, (int) $warehouseId)->assertCreated();
        $this->postJson('/ops/c04/warehouses/'.$warehouseId.'/toggle', ['active' => false])->assertStatus(409);

        $emptyId = $this->postJson('/ops/c04/warehouses', ['name' => 'Kho dự phòng'])->assertCreated()->json('warehouse.id');
        $this->postJson('/ops/c04/warehouses/'.$emptyId.'/toggle', ['active' => false, 'reason' => 'Không dùng'])
            ->assertOk();
        $this->assertFalse((bool) DB::table('warehouses')->where('id', $emptyId)->value('active'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'warehouse.deactivated', 'subject_id' => $emptyId]);

        $this->get('/ops/c04/warehouses')->assertOk()->assertSee('Kho quầy pha chế')->assertSee('Kho dự phòng');
    }

    public function test_c04_03_receipt_is_idempotent_and_creates_lot_and_moving_average(): void
    {
        $this->actingAs($this->c04User('warehouse'));
        $ingredientId = $this->ingredient('Cà phê Robusta', 'g');
        $key = (string) Str::uuid();
        $expiry = now()->addDays(60)->toDateString();
        $payload = [
            'kind' => 'receipt',
            'warehouse_id' => $this->mainWarehouseId(),
            'reason' => 'Nhập hàng tuần',
            'reference' => 'HD-001',
            'request_key' => $key,
            'post_now' => true,
            'lines' => [['ingredient_id' => $ingredientId, 'quantity' => '2.5', 'total_cost' => 500000, 'lot_code' => 'LO-A1', 'expires_on' => $expiry]],
        ];

        $documentId = $this->postJson('/ops/c04/documents', $payload)->assertCreated()->assertJsonPath('status', 'posted')->json('document_id');
        $this->postJson('/ops/c04/documents', $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson('/ops/c04/documents/'.$documentId.'/post')->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame(2500, $this->stockOf($ingredientId));
        $this->assertSame(1, DB::table('stock_documents')->where('request_key', $key)->count());
        $this->assertSame(1, DB::table('stock_movements')->where('ingredient_id', $ingredientId)->count());
        $this->assertSame(200000, (int) round((float) DB::table('ingredients')->where('id', $ingredientId)->value('avg_cost')));
        $this->assertDatabaseHas('stock_lots', ['ingredient_id' => $ingredientId, 'code' => 'LO-A1', 'quantity_milli' => 2500, 'expires_on' => $expiry]);
        $this->assertStringContainsString('Chứng từ: HD-001', (string) DB::table('stock_documents')->where('id', $documentId)->value('reason'));

        $this->postJson('/ops/c04/documents', array_merge($payload, ['request_key' => (string) Str::uuid(), 'lines' => [['ingredient_id' => $ingredientId, 'quantity' => '1', 'total_cost' => 1000, 'expires_on' => now()->subDay()->toDateString()]]]))
            ->assertStatus(422);

        $this->get('/ops/c04/documents/'.$documentId)->assertOk()->assertSee('LO-A1');
        $this->get('/ops/c04/documents')->assertOk()->assertSee('Lập phiếu kho');
    }

    public function test_c04_04_issue_respects_available_stock_and_posted_documents_are_reversed_not_deleted(): void
    {
        $manager = $this->c04User('manager');
        $this->actingAs($manager);
        $ingredientId = $this->ingredient('Trà xanh', 'g');
        $this->receive($ingredientId, '10', 100000)->assertCreated();
        DB::table('ingredients')->where('id', $ingredientId)->update(['reserved_milli' => 8000]);

        $this->outbound('issue', $ingredientId, '5')->assertStatus(409);
        $this->assertSame(10000, $this->stockOf($ingredientId));

        $documentId = $this->outbound('issue', $ingredientId, '2')->assertCreated()->json('document_id');
        $this->assertSame(8000, $this->stockOf($ingredientId));
        $this->assertDatabaseHas('stock_document_lines', ['stock_document_id' => $documentId, 'total_cost' => 20000]);
        $this->assertDatabaseHas('stock_movements', ['stock_document_id' => $documentId, 'type' => 'issue', 'change_milli' => -2000]);

        $this->postJson('/ops/c04/documents/'.$documentId.'/cancel', ['reason' => 'Nhầm'])->assertStatus(409);
        $this->postJson('/ops/c04/documents/'.$documentId.'/reverse', ['reason' => 'Xuất nhầm'])->assertOk()->assertJsonPath('status', 'reversed');
        $this->postJson('/ops/c04/documents/'.$documentId.'/reverse', ['reason' => 'Xuất nhầm'])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(10000, $this->stockOf($ingredientId));
        $this->assertDatabaseHas('stock_documents', ['id' => $documentId, 'status' => 'reversed']);
        $this->assertSame(1, DB::table('stock_movements')->where('stock_document_id', $documentId)->where('type', 'reversal')->count());

        DB::table('ingredients')->where('id', $ingredientId)->update(['reserved_milli' => 0]);
        $receiptId = $this->receive($ingredientId, '1', 30000)->assertCreated()->json('document_id');
        $this->assertSame(11000, $this->stockOf($ingredientId));
        $this->postJson('/ops/c04/documents/'.$receiptId.'/reverse', ['reason' => 'Nhập trùng'])->assertOk();
        $this->assertSame(10000, $this->stockOf($ingredientId));
        $this->assertSame(10000, (int) round((float) DB::table('ingredients')->where('id', $ingredientId)->value('avg_cost')));

        $warehouseKeeper = $this->c04User('warehouse');
        $this->actingAs($warehouseKeeper)->postJson('/ops/c04/documents/'.$receiptId.'/reverse', ['reason' => 'x'])->assertForbidden();
    }

    public function test_c04_09_transfer_keeps_quantity_and_value_between_warehouses(): void
    {
        $this->actingAs($this->c04User('warehouse'));
        $ingredientId = $this->ingredient('Bột cacao', 'g');
        $barId = $this->secondWarehouseId();
        $this->receive($ingredientId, '5', 250000, null, ['lot_code' => 'CACAO-1', 'expires_on' => now()->addMonth()->toDateString()])->assertCreated();

        $this->postJson('/ops/c04/documents', [
            'kind' => 'transfer',
            'warehouse_id' => $this->mainWarehouseId(),
            'target_warehouse_id' => $this->mainWarehouseId(),
            'reason' => 'Chuyển quầy',
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredientId, 'quantity' => '1']],
        ])->assertStatus(422);

        $documentId = $this->postJson('/ops/c04/documents', [
            'kind' => 'transfer',
            'warehouse_id' => $this->mainWarehouseId(),
            'target_warehouse_id' => $barId,
            'reason' => 'Chuyển quầy',
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['ingredient_id' => $ingredientId, 'quantity' => '2']],
        ])->assertCreated()->json('document_id');

        $this->assertSame(5000, $this->stockOf($ingredientId));
        $this->assertSame(3000, (int) DB::table('stock_lots')->where('ingredient_id', $ingredientId)->where('warehouse_id', $this->mainWarehouseId())->sum('quantity_milli'));
        $this->assertDatabaseHas('stock_lots', ['ingredient_id' => $ingredientId, 'warehouse_id' => $barId, 'code' => 'CACAO-1', 'quantity_milli' => 2000]);
        $out = DB::table('stock_movements')->where('stock_document_id', $documentId)->where('type', 'transfer_out')->first();
        $in = DB::table('stock_movements')->where('stock_document_id', $documentId)->where('type', 'transfer_in')->first();
        $this->assertSame(-2000, (int) $out->change_milli);
        $this->assertSame(2000, (int) $in->change_milli);
        $this->assertSame((string) $out->unit_cost, (string) $in->unit_cost);
        $this->assertDatabaseHas('stock_document_lines', ['stock_document_id' => $documentId, 'total_cost' => 100000]);

        $this->getJson('/ops/c04?warehouse_id='.$barId)->assertOk()->assertJsonPath('balances.0.on_hand_milli', 2000);
    }

    public function test_c04_19_20_21_22_damaged_loss_internal_and_expired_lot_lock(): void
    {
        $warehouseKeeper = $this->c04User('warehouse');
        $this->actingAs($warehouseKeeper);
        $ingredientId = $this->ingredient('Kem tươi', 'ml', ['stock_milli' => 3000, 'avg_cost' => '100.0000']);
        $expiredLot = DB::table('stock_lots')->insertGetId([
            'ingredient_id' => $ingredientId, 'warehouse_id' => $this->mainWarehouseId(), 'code' => 'KEM-CU',
            'expires_on' => now()->subDay()->toDateString(), 'quantity_milli' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stock_lots')->insert([
            'ingredient_id' => $ingredientId, 'warehouse_id' => $this->mainWarehouseId(), 'code' => 'KEM-MOI',
            'expires_on' => null, 'quantity_milli' => 2000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson('/ops/c04')->assertOk()
            ->assertJsonPath('balances.0.available_milli', 2000)
            ->assertJsonPath('balances.0.expired_milli', 1000)
            ->assertJsonPath('alerts.expired.0.code', 'KEM-CU');
        $this->outbound('issue', $ingredientId, '2.5')->assertStatus(409);

        $disposeKey = (string) Str::uuid();
        $this->postJson('/ops/c04/lots/'.$expiredLot.'/dispose', ['reason' => 'Hết hạn', 'request_key' => $disposeKey])->assertOk()->assertJsonPath('replayed', false);
        $this->postJson('/ops/c04/lots/'.$expiredLot.'/dispose', ['reason' => 'Hết hạn', 'request_key' => $disposeKey])->assertOk()->assertJsonPath('replayed', true);
        $this->postJson('/ops/c04/lots/'.$expiredLot.'/dispose', ['reason' => 'Hết hạn', 'request_key' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame(2000, $this->stockOf($ingredientId));
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $ingredientId, 'type' => 'damaged', 'change_milli' => -1000]);
        $this->assertDatabaseHas('stock_lots', ['id' => $expiredLot, 'quantity_milli' => 0]);

        $this->outbound('internal', $ingredientId, '0.2')->assertStatus(422);
        $this->outbound('internal', $ingredientId, '0.2', ['purpose' => 'Thử món mới'])->assertCreated();
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $ingredientId, 'type' => 'internal', 'change_milli' => -200]);

        $lossId = $this->outbound('loss', $ingredientId, '0.3', ['post_now' => false, 'reason' => 'Đổ vỡ khi vận chuyển'])->assertCreated()->json('document_id');
        $this->postJson('/ops/c04/documents/'.$lossId.'/post')->assertForbidden();
        $this->assertSame(1800, $this->stockOf($ingredientId));

        $this->actingAs($this->c04User('manager'))->postJson('/ops/c04/documents/'.$lossId.'/post')->assertOk()->assertJsonPath('status', 'posted');
        $this->assertSame(1500, $this->stockOf($ingredientId));
        $this->assertDatabaseHas('stock_movements', ['stock_document_id' => $lossId, 'type' => 'loss', 'change_milli' => -300]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.document_posted', 'subject_id' => $lossId]);
    }
}
