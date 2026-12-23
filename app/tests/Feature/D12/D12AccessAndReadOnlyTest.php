<?php

namespace Tests\Feature\D12;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class D12AccessAndReadOnlyTest extends TestCase
{
    use D12DashboardTestHelpers;
    use RefreshDatabase;

    private const FINANCE_KEYS = ['cogs', 'expenses', 'profit', 'profit_series', 'top_profit_products', 'balances', 'debts'];

    public function test_server_side_403_for_roles_outside_srs_and_guest_redirect(): void
    {
        $this->get('/mgmt/d12')->assertRedirect();
        $this->getJson('/mgmt/d12')->assertUnauthorized();

        foreach (['cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user)->get('/mgmt/d12')->assertForbidden();
            $this->actingAs($user)->getJson('/mgmt/d12')->assertForbidden()
                ->assertJsonPath('message', 'Trang Tổng quan chỉ dành cho Chủ quán, Quản lý hoặc Kế toán.');
            $this->actingAs($user)->getJson('/mgmt/d12/live')->assertForbidden();
        }

        $inactive = $this->staff('manager');
        $inactive->forceFill(['active' => false])->save();
        $this->assertFalse($this->actingAs($inactive)->getJson('/mgmt/d12')->isSuccessful(), 'Tài khoản bị khóa không được xem dashboard.');

        // Quản lý bị thu hồi reports.view trong ma trận quyền → 403.
        DB::table('role_permissions')->insert(['role' => 'manager', 'permission' => 'reports.view', 'allowed' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->staff('manager'))->getJson('/mgmt/d12')->assertForbidden();
    }

    public function test_cost_profit_and_balances_are_hidden_on_the_server_for_managers(): void
    {
        $this->freeze();
        $manager = $this->staff('manager');
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $productId = $this->product('Cà phê sữa', 30000);
        $order = $this->order([[$productId, 2, 30000]], ['completed_at' => '2026-11-15 09:00:00']);
        $ingredientId = $this->ingredient('Cà phê hạt', ['low_stock_milli' => 500000, 'avg_cost' => '200.0000']);
        $this->consumption($ingredientId, $order['items'][0], 20000, '200.0000', 'consume', '2026-11-15 08:55:00');
        DB::table('stock_lots')->insert([
            'ingredient_id' => $ingredientId, 'warehouse_id' => (int) DB::table('warehouses')->value('id'), 'code' => 'LO-01',
            'expires_on' => '2026-11-17', 'quantity_milli' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ingredients')->where('id', $ingredientId)->update(['stock_milli' => 1000]);

        $managerData = $this->dashboard($manager);
        $this->assertFalse($managerData['can_view_cost']);
        $this->assertArrayNotHasKey('finance', $managerData);
        $this->assertSame(60000, $managerData['kpis']['net_revenue']);
        $this->assertArrayNotHasKey('value', $managerData['live']['stock_alerts']['expiring'][0]);
        $this->assertNotEmpty($managerData['live']['stock_alerts']['low']);

        $this->actingAs($manager)->get('/mgmt/d12')->assertOk()
            ->assertSee('Doanh thu thuần trong kỳ')
            ->assertDontSee('Giá vốn')
            ->assertDontSee('Lợi nhuận gộp')
            ->assertDontSee('Số dư quỹ')
            ->assertDontSee('Công nợ (D10)');

        foreach ([$owner, $accountant] as $user) {
            $data = $this->dashboard($user);
            $this->assertTrue($data['can_view_cost']);
            foreach (self::FINANCE_KEYS as $key) {
                $this->assertArrayHasKey($key, $data['finance']);
            }
            $this->assertSame(4000, $data['finance']['cogs']);
            $this->assertSame(200, $data['live']['stock_alerts']['expiring'][0]['value']);
            $this->actingAs($user)->get('/mgmt/d12')->assertOk()->assertSee('Giá vốn hàng bán')->assertSee('Lợi nhuận gộp')->assertSee('Số dư quỹ hiện tại');
        }

        // Quản lý được cấp thêm reports.profit vẫn không thấy giá vốn (chỉ Chủ quán / Kế toán).
        DB::table('role_permissions')->insert(['role' => 'manager', 'permission' => 'reports.profit', 'allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertArrayNotHasKey('finance', $this->dashboard($manager));
    }

    public function test_empty_state_session_security_headers_and_data_timestamp(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');

        $response = $this->actingAs($owner)->get('/mgmt/d12');
        $response->assertOk()->assertSee('Chưa có dữ liệu')->assertSee('Chưa đủ dữ liệu')
            ->assertSee('Cập nhật lúc')->assertSee('15/11/2026 15:00')->assertSee('Số liệu tạm tính');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $live = $this->actingAs($owner)->getJson('/mgmt/d12/live')->assertOk();
        $this->assertStringContainsString('no-store', (string) $live->headers->get('Cache-Control'));
        $live->assertJsonPath('generated_at', '2026-11-15 15:00:00')
            ->assertJsonStructure(['data' => ['tables' => ['total', 'counts'], 'orders' => ['total', 'by_status', 'kitchen'], 'staff' => ['count', 'people'], 'stock_alerts']]);

        $data = $this->dashboard($owner);
        $this->assertSame(0, $data['kpis']['net_revenue']);
        $this->assertNull($data['kpis']['average_order_value']);
        $this->assertNull($data['kpis']['guests']);
        $this->assertNull($data['finance']['profit']['gross_margin_bp']);
        $this->assertTrue($data['provisional']);
    }

    public function test_dashboard_is_read_only_business_tables_and_audit_log_unchanged(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $manager = $this->staff('manager');
        $accountant = $this->staff('accountant');
        $productId = $this->product('Bạc xỉu', 35000);
        $done = $this->order([[$productId, 2, 35000]], ['completed_at' => '2026-11-15 10:00:00']);
        $this->payment($done['id'], $owner->id, 'cash', 70000, '2026-11-15 10:00:00');
        $this->refund($done['id'], $owner->id, 35000, 35000, 'cash', '2026-11-15 11:00:00', $done['items'][0]);
        $open = $this->order([[$productId, 1, 35000, 'pending']], ['status' => 'open', 'completed_at' => null, 'created_at' => '2026-11-15 14:00:00']);
        $ingredientId = $this->ingredient('Sữa đặc', ['stock_milli' => 1000, 'low_stock_milli' => 5000]);
        $this->consumption($ingredientId, $done['items'][0], 1000, '100.0000');
        $this->voucher('out', 'rent', 500000, '2026-11-10');
        $this->cashBook('cash', 'in', 1000000, 'capital_in', '2026-11-01 08:00:00');
        DB::table('cash_shifts')->insert([
            'opened_by' => $owner->id, 'opened_at' => '2026-11-15 07:00:00', 'opening_cash' => 0, 'closed_by' => $owner->id,
            'closed_at' => '2026-11-15 12:00:00', 'expected_cash' => 70000, 'counted_cash' => 60000, 'difference' => -10000,
            'status' => 'closed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_debts')->insert([
            'kind' => 'receivable', 'party_name' => 'Công ty A', 'amount' => 200000, 'paid_amount' => 0, 'due_on' => '2026-11-01',
            'status' => 'open', 'note' => 'HĐ 01', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $tables = ['orders', 'order_batches', 'order_items', 'payments', 'refunds', 'finance_vouchers', 'finance_cash_book',
            'stock_movements', 'stock_lots', 'ingredients', 'cash_shifts', 'cash_movements', 'business_debts', 'debt_payments',
            'audit_logs', 'settings', 'document_records', 'idempotency_keys', 'system_notifications', 'branches', 'table_sessions'];
        $tables = array_values(array_filter($tables, fn (string $table): bool => Schema::hasTable($table)));
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }
        $orderStatus = DB::table('orders')->pluck('status', 'id')->all();
        $ingredientState = DB::table('ingredients')->get(['id', 'stock_milli', 'reserved_milli'])->toArray();

        foreach ([$owner, $manager, $accountant] as $user) {
            foreach (['/mgmt/d12', '/mgmt/d12?period=today', '/mgmt/d12?period=30d&product_sort=revenue', '/mgmt/d12?from=2025-12-01&to=2026-11-15', '/mgmt/d12?period=last_month&channel=dine_in'] as $uri) {
                $this->actingAs($user)->get($uri)->assertOk();
                $this->actingAs($user)->getJson($uri)->assertOk();
            }
            $this->actingAs($user)->getJson('/mgmt/d12/live')->assertOk();
        }

        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), 'Bảng '.$table.' bị thay đổi khi xem dashboard.');
        }
        $this->assertSame($orderStatus, DB::table('orders')->pluck('status', 'id')->all());
        $this->assertEquals($ingredientState, DB::table('ingredients')->get(['id', 'stock_milli', 'reserved_milli'])->toArray());
        $this->assertSame('open', DB::table('orders')->where('id', $open['id'])->value('status'));
    }

    public function test_no_write_routes_exist_for_d12(): void
    {
        $owner = $this->staff('owner');
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->actingAs($owner)->json($method, '/mgmt/d12')->assertStatus(405);
        }
    }
}
