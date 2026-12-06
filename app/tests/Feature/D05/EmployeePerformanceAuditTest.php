<?php

namespace Tests\Feature\D05;

use App\Domains\Shared\AuditService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeePerformanceAuditTest extends TestCase
{
    use RefreshDatabase;

    private function createOwner(): User
    {
        return User::factory()->create([
            'role' => 'owner',
            'active' => true,
            'two_factor_confirmed_at' => now(),
        ]);
    }

    public function test_d05_17_to_19_shows_empty_placeholder_when_no_data_exists(): void
    {
        $owner = $this->createOwner();

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-EMPTY-01',
            'full_name' => 'Nhân viên mới',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->get("/mgmt/d05/employees/{$employeeId}")
            ->assertOk()
            ->assertSee('Chưa có dữ liệu bán hàng phát sinh cho nhân viên này.')
            ->assertSee('Chưa có dữ liệu pha chế KDS cho nhân viên này.')
            ->assertSee('Chưa có dữ liệu nhật ký hoạt động.');
    }

    public function test_d05_17_to_19_displays_real_audit_sales_and_barista_performance(): void
    {
        $owner = $this->createOwner();
        $branchId = DB::table('branches')->where('is_default', true)->value('id');

        $staff = User::factory()->create([
            'role' => 'barista',
            'branch_id' => $branchId,
            'active' => true,
        ]);

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-PERF-01',
            'user_id' => $staff->id,
            'branch_id' => $branchId,
            'full_name' => 'Đỗ Quang Hải',
            'department' => 'barista',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D05.17 Audit record
        AuditService::record(
            'd05.employee_updated',
            'employee',
            $employeeId,
            ['field' => 'position'],
            null,
            null,
            'Thăng chức pha chế trưởng',
            $branchId,
            $owner->id
        );

        // D05.18 & D05.19 Real order + KDS data
        $tableId = DB::table('cafe_tables')->insertGetId([
            'name' => 'Bàn P1', 'qr_token' => Str::random(32), 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sessionId = DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $tableId, 'status' => 'closed', 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'table_session_id' => $sessionId,
            'waiter_id' => $staff->id,
            'branch_id' => $branchId,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(32),
            'confirmed_by' => $staff->id,
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa đá',
            'category' => 'Cà phê',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Cà phê sữa đá',
            'unit_price' => 45000,
            'quantity' => 2,
            'line_total' => 90000,
            'discount_allocated' => 5000,
            'status' => 'served',
            'started_by' => $staff->id,
            'started_at' => now()->subMinutes(5),
            'ready_at' => now()->subMinutes(2),
            'reprepare_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => $staff->id,
            'method' => 'cash',
            'amount' => 85000,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('kitchen_events')->insert([
            'order_item_id' => $itemId,
            'actor_id' => $staff->id,
            'event_type' => 'ready',
            'duration_seconds' => 180,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get("/mgmt/d05/employees/{$employeeId}");
        $response->assertOk()
            ->assertSee('d05.employee_updated')
            ->assertSee('Thăng chức pha chế trưởng')
            ->assertSee('85.000 ₫')
            ->assertSee('180 giây');
    }
}
