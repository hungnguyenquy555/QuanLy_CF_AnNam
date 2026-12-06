<?php

namespace Tests\Feature\B02;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AreaAndTableSetupTest extends TestCase
{
    use RefreshDatabase;

    private function createBranchAndUser(string $role = 'owner'): array
    {
        $branchId = \App\Domains\Shared\RbacService::defaultBranchId();

        $user = User::factory()->create([
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);

        return [$branchId, $user];
    }

    public function test_b02_01_02_03_04_area_and_floor_lifecycle(): void
    {
        [$branchId, $owner] = $this->createBranchAndUser('owner');
        $this->actingAs($owner);

        // Empty state renders "Chưa có dữ liệu" cleanly
        $this->get('/pos/b02')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->get('/pos/b02/manage')->assertOk()->assertSee('Chưa có dữ liệu');

        // B02.01: Create area with unique code & floor
        $this->post('/pos/b02/areas', [
            'code' => 'KV-T1',
            'name' => 'Trong nhà T1',
            'floor' => 'Tầng 1',
            'description' => 'Khu vực máy lạnh',
            'sort_order' => 1,
        ])->assertRedirect();

        $area = DB::table('areas')->where('code', 'KV-T1')->first();
        $this->assertNotNull($area);
        $this->assertSame('Trong nhà T1', $area->name);
        $this->assertSame('Tầng 1', $area->floor);

        // Duplicate code within same branch rejected 422
        $this->postJson('/pos/b02/areas', [
            'code' => 'KV-T1',
            'name' => 'Khu khác',
        ])->assertStatus(422);

        // Create a table in this area
        $this->post('/pos/b02/tables', [
            'code' => 'B01',
            'name' => 'Bàn 01',
            'area_id' => $area->id,
            'capacity' => 4,
        ])->assertRedirect();

        $table = DB::table('cafe_tables')->where('code', 'B01')->first();
        $this->assertSame('Trong nhà T1', $table->area);

        $this->get('/pos/b02')->assertOk()->assertSee('Bàn 01')->assertSee('Trong nhà T1');
        $this->get('/pos/b02/manage')->assertOk()->assertSee('Bàn 01')->assertSee('KV-T1');

        // B02.02: Update area syncs cached cafe_tables.area
        $this->post('/pos/b02/areas/'.$area->id, [
            'code' => 'KV-T1',
            'name' => 'Phòng lạnh T1',
            'floor' => 'Tầng 1',
            'sort_order' => 2,
        ])->assertRedirect();

        $this->assertSame('Phòng lạnh T1', DB::table('cafe_tables')->where('id', $table->id)->value('area'));

        // B02.03: Cannot deactivate area while a table has an open session
        $this->post('/pos/b02/tables/'.$table->id.'/open', [
            'guests_count' => 2,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $this->postJson('/pos/b02/areas/'.$area->id.'/toggle')->assertStatus(409);

        // Close session then deactivate area succeeds
        $this->post('/pos/b02/tables/'.$table->id.'/close', [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $this->post('/pos/b02/areas/'.$area->id.'/toggle')->assertRedirect();
        $this->assertFalse((bool) DB::table('areas')->where('id', $area->id)->value('active'));

        // B02.04: Bulk floor & display order update
        $area2Id = DB::table('areas')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'KV-ST',
            'name' => 'Sân thượng',
            'floor' => 'Tầng 1',
            'sort_order' => 5,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/pos/b02/floors', [
            'assignments' => [
                ['area_id' => $area->id, 'floor' => 'Tầng trệt', 'sort_order' => 1],
                ['area_id' => $area2Id, 'floor' => 'Tầng 2', 'sort_order' => 2],
            ],
        ])->assertOk();

        $this->assertSame('Tầng trệt', DB::table('areas')->where('id', $area->id)->value('floor'));
        $this->assertSame('Tầng 2', DB::table('areas')->where('id', $area2Id)->value('floor'));
        $this->assertSame(2, (int) DB::table('areas')->where('id', $area2Id)->value('sort_order'));
    }

    public function test_b02_05_06_07_08_09_table_crud_capacity_positions_and_no_hard_delete_with_history(): void
    {
        [$branchId, $manager] = $this->createBranchAndUser('manager');
        $this->actingAs($manager);

        $areaId = DB::table('areas')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'KV-A',
            'name' => 'Khu A',
            'floor' => 'Tầng 1',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // B02.05 & B02.08: Create table with positive capacity & coordinates
        $res = $this->postJson('/pos/b02/tables', [
            'code' => 'A-01',
            'name' => 'Bàn A1',
            'area_id' => $areaId,
            'capacity' => 6,
            'pos_x' => 10,
            'pos_y' => 20,
        ])->assertStatus(201);

        $tableId = (int) $res->json('table.id');
        $this->assertSame(6, (int) DB::table('cafe_tables')->where('id', $tableId)->value('capacity'));

        // Open a session on the table
        $this->post('/pos/b02/tables/'.$tableId.'/open', [
            'guests_count' => 4,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $sessionBefore = DB::table('table_sessions')->where('cafe_table_id', $tableId)->whereNull('closed_at')->first();
        $this->assertNotNull($sessionBefore);

        // B02.06: Edit table info does NOT lose the open session
        $this->post('/pos/b02/tables/'.$tableId, [
            'code' => 'A-01',
            'name' => 'Bàn A1 VIP',
            'area_id' => $areaId,
            'capacity' => 8,
        ])->assertRedirect();

        $sessionAfter = DB::table('table_sessions')->where('id', $sessionBefore->id)->first();
        $this->assertNull($sessionAfter->closed_at);
        $this->assertSame('Bàn A1 VIP', DB::table('cafe_tables')->where('id', $tableId)->value('name'));
        $this->assertSame(8, (int) DB::table('cafe_tables')->where('id', $tableId)->value('capacity'));

        // B02.09: Save floor map positions
        $this->postJson('/pos/b02/tables/positions', [
            'positions' => [
                ['table_id' => $tableId, 'pos_x' => 120, 'pos_y' => 240],
            ],
        ])->assertOk();

        $movedTable = DB::table('cafe_tables')->find($tableId);
        $this->assertSame(120, (int) $movedTable->pos_x);
        $this->assertSame(240, (int) $movedTable->pos_y);

        // B02.07: Cannot deactivate or archive while open session exists
        $this->postJson('/pos/b02/tables/'.$tableId.'/toggle')->assertStatus(409);
        $this->postJson('/pos/b02/tables/'.$tableId.'/delete')->assertStatus(409);

        // Close session then archive table -> soft-deleted ONLY, row remains in DB because table_sessions history exists
        $this->post('/pos/b02/tables/'.$tableId.'/close', [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $oldQr = $movedTable->qr_token;
        $this->post('/pos/b02/tables/'.$tableId.'/delete')->assertRedirect(route('b02.manage'));

        $archived = DB::table('cafe_tables')->find($tableId);
        $this->assertNotNull($archived);
        $this->assertNotNull($archived->deleted_at);
        $this->assertFalse((bool) $archived->active);
        $this->assertNull($archived->live_name);
        $this->assertNotSame($oldQr, $archived->qr_token);
        $this->assertDatabaseHas('table_sessions', ['id' => $sessionBefore->id, 'cafe_table_id' => $tableId]);
    }

    public function test_b02_15_lock_and_unlock_table_with_reason(): void
    {
        [$branchId, $cashier] = $this->createBranchAndUser('cashier');
        $tableId = DB::table('cafe_tables')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'B-LOCK',
            'name' => 'Bàn Khóa',
            'live_name' => 'Bàn Khóa',
            'capacity' => 4,
            'qr_token' => Str::random(40),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($cashier);

        // B02.15: Lock requires reason
        $this->postJson('/pos/b02/tables/'.$tableId.'/lock', ['lock_reason' => ''])->assertStatus(422);

        $this->post('/pos/b02/tables/'.$tableId.'/lock', [
            'lock_reason' => 'Sửa chân bàn bị lung lay',
        ])->assertRedirect();

        $locked = DB::table('cafe_tables')->find($tableId);
        $this->assertNotNull($locked->locked_at);
        $this->assertSame('Sửa chân bàn bị lung lay', $locked->lock_reason);

        // Cannot open session while locked
        $this->postJson('/pos/b02/tables/'.$tableId.'/open', [
            'guests_count' => 2,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Unlock table -> can open session again
        $this->post('/pos/b02/tables/'.$tableId.'/unlock')->assertRedirect();
        $this->assertNull(DB::table('cafe_tables')->where('id', $tableId)->value('locked_at'));

        $this->post('/pos/b02/tables/'.$tableId.'/open', [
            'guests_count' => 2,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        // Cannot lock while open session exists
        $this->postJson('/pos/b02/tables/'.$tableId.'/lock', [
            'lock_reason' => 'Bảo trì',
        ])->assertStatus(409);
    }

    public function test_b02_17_18_19_qr_generation_print_download_and_regeneration_revokes_old_token(): void
    {
        [$branchId, $owner] = $this->createBranchAndUser('owner');
        $this->actingAs($owner);

        $res = $this->postJson('/pos/b02/tables', [
            'code' => 'QR-01',
            'name' => 'Bàn QR 01',
            'capacity' => 4,
        ])->assertStatus(201);

        $tableId = (int) $res->json('table.id');
        $oldToken = (string) $res->json('table.qr_token');
        $this->assertGreaterThanOrEqual(32, strlen($oldToken));

        // B02.18: Download SVG & Print view
        $svgRes = $this->get('/pos/b02/tables/'.$tableId.'/qr.svg?download=1')->assertOk();
        $this->assertStringContainsString('image/svg+xml', (string) $svgRes->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $svgRes->getContent());

        $branchName = (string) DB::table('branches')->where('id', $branchId)->value('name');
        $this->get('/pos/b02/tables/'.$tableId.'/qr-print')
            ->assertOk()
            ->assertSee('Bàn QR 01')
            ->assertSee($branchName);

        // B02.19: Regenerate QR revokes old token
        $this->post('/pos/b02/tables/'.$tableId.'/regenerate-qr')->assertRedirect();
        $newToken = (string) DB::table('cafe_tables')->where('id', $tableId)->value('qr_token');
        $this->assertNotSame($oldToken, $newToken);
        $this->assertDatabaseMissing('cafe_tables', ['qr_token' => $oldToken]);

        // Cannot regenerate QR while session is open
        $this->post('/pos/b02/tables/'.$tableId.'/open', [
            'guests_count' => 2,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $this->postJson('/pos/b02/tables/'.$tableId.'/regenerate-qr')->assertStatus(409);
    }

    public function test_b02_20_reservation_assignment_enforces_capacity_and_prevents_time_conflict(): void
    {
        [$branchId, $cashier] = $this->createBranchAndUser('cashier');
        $tableId = DB::table('cafe_tables')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'R-01',
            'name' => 'Bàn Đặt 01',
            'live_name' => 'Bàn Đặt 01',
            'capacity' => 4,
            'qr_token' => Str::random(40),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res1 = DB::table('reservations')->insertGetId([
            'code' => 'DB-1001',
            'branch_id' => $branchId,
            'name' => 'Nguyễn Văn A',
            'phone' => '0901234567',
            'reserved_at' => now()->addHours(2),
            'guests' => 4,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resOverlap = DB::table('reservations')->insertGetId([
            'code' => 'DB-1002',
            'branch_id' => $branchId,
            'name' => 'Trần Thị B',
            'phone' => '0907654321',
            'reserved_at' => now()->addHours(2)->addMinutes(30),
            'guests' => 2,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resTooMany = DB::table('reservations')->insertGetId([
            'code' => 'DB-1003',
            'branch_id' => $branchId,
            'name' => 'Đoàn đông',
            'phone' => '0909999999',
            'reserved_at' => now()->addHours(6),
            'guests' => 8,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($cashier);

        $this->post('/pos/b02/reservations/'.$res1.'/assign', ['cafe_table_id' => $tableId])->assertRedirect();
        $this->assertSame($tableId, (int) DB::table('reservations')->where('id', $res1)->value('cafe_table_id'));
        $this->assertSame('confirmed', DB::table('reservations')->where('id', $res1)->value('status'));

        // Overlapping window -> 409
        $this->postJson('/pos/b02/reservations/'.$resOverlap.'/assign', ['cafe_table_id' => $tableId])->assertStatus(409);

        // Exceeds table capacity -> 409
        $this->postJson('/pos/b02/reservations/'.$resTooMany.'/assign', ['cafe_table_id' => $tableId])->assertStatus(409);
    }

    public function test_b02_rbac_blocks_barista_and_unauthorized_roles_with_403(): void
    {
        [$branchId, $barista] = $this->createBranchAndUser('barista');
        $waiter = User::factory()->create(['role' => 'waiter', 'branch_id' => $branchId, 'active' => true]);

        $tableId = DB::table('cafe_tables')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'RB-01',
            'name' => 'Bàn RBAC',
            'live_name' => 'Bàn RBAC',
            'capacity' => 4,
            'qr_token' => Str::random(40),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $targetId = DB::table('cafe_tables')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'RB-02',
            'name' => 'Bàn RBAC 2',
            'live_name' => 'Bàn RBAC 2',
            'capacity' => 4,
            'qr_token' => Str::random(40),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Barista must get 403 across B02 read, admin, transfer, lock, QR, and close
        $this->actingAs($barista);
        $this->get('/pos/b02')->assertForbidden();
        $this->get('/pos/b02/manage')->assertForbidden();
        $this->postJson('/pos/b02/areas', ['name' => 'Khu B'])->assertForbidden();
        $this->postJson('/pos/b02/tables', ['name' => 'Bàn Mới'])->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/open', ['idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/transfer', ['target_table_id' => $targetId])->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/close')->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/lock', ['lock_reason' => 'Test'])->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/regenerate-qr')->assertForbidden();

        // Waiter can view floor and open/transfer, but must get 403 on admin setup, QR regeneration & closing session
        $this->actingAs($waiter);
        $this->get('/pos/b02')->assertOk();
        $this->get('/pos/b02/manage')->assertForbidden();
        $this->postJson('/pos/b02/areas', ['name' => 'Khu Waiter'])->assertForbidden();
        $this->postJson('/pos/b02/tables', ['name' => 'Bàn Waiter'])->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/regenerate-qr')->assertForbidden();
        $this->postJson('/pos/b02/tables/'.$tableId.'/close')->assertForbidden();
    }
}
