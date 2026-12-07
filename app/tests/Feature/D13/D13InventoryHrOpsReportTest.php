<?php

namespace Tests\Feature\D13;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D13InventoryHrOpsReportTest extends TestCase
{
    use D13ReportTestHelpers;
    use RefreshDatabase;

    public function test_inventory_stock_io_consumption_waste_stocktake_supplier_and_purchasing_reports(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId);
        $warehouseId = $this->createWarehouse();

        // Tồn hiện tại = 12.500 kg (12500 milli), reserved = 2.000 kg => available = 10.500 kg
        $ing = $this->createIngredient('NL-SUA', 'Sữa tươi', 'l', 12500, 2000, '30000.0000', 15000);

        // Diễn biến trong kỳ (2026-10-01 .. 2026-10-31):
        // +10.000 purchase, -4.000 consume, -1.000 waste, -500 stocktake_adjust => net change trong kỳ = +4.500
        // +500 sau kỳ (2026-11-02) => closing tại 31/10 = 12.500 - 500 = 12.000; opening tại 01/10 = 12.000 - 4.500 = 7.500
        DB::table('stock_movements')->insert([
            [
                'ingredient_id' => $ing, 'user_id' => $owner->id, 'type' => 'purchase', 'change_milli' => 10000,
                'unit_cost' => '30000.0000', 'reason' => 'Nhập NCC', 'warehouse_id' => $warehouseId,
                'created_at' => '2026-10-05 08:00:00', 'updated_at' => '2026-10-05 08:00:00',
            ],
            [
                'ingredient_id' => $ing, 'user_id' => $owner->id, 'type' => 'consume', 'change_milli' => -4000,
                'unit_cost' => '30000.0000', 'reason' => 'Pha chế', 'warehouse_id' => $warehouseId,
                'created_at' => '2026-10-10 10:00:00', 'updated_at' => '2026-10-10 10:00:00',
            ],
            [
                'ingredient_id' => $ing, 'user_id' => $owner->id, 'type' => 'waste', 'change_milli' => -1000,
                'unit_cost' => '30000.0000', 'reason' => 'Đổ hỏng', 'warehouse_id' => $warehouseId,
                'created_at' => '2026-10-15 11:00:00', 'updated_at' => '2026-10-15 11:00:00',
            ],
            [
                'ingredient_id' => $ing, 'user_id' => $owner->id, 'type' => 'stocktake_adjust', 'change_milli' => -500,
                'unit_cost' => '30000.0000', 'reason' => 'Kiểm kê thiếu', 'warehouse_id' => $warehouseId,
                'created_at' => '2026-10-20 18:00:00', 'updated_at' => '2026-10-20 18:00:00',
            ],
            [
                'ingredient_id' => $ing, 'user_id' => $owner->id, 'type' => 'purchase', 'change_milli' => 500,
                'unit_cost' => '30000.0000', 'reason' => 'Nhập tháng 11', 'warehouse_id' => $warehouseId,
                'created_at' => '2026-11-02 09:00:00', 'updated_at' => '2026-11-02 09:00:00',
            ],
        ]);

        // Gắn waste_classification trỏ tới movement waste (kiểm tra KHÔNG cộng trùng!)
        $wasteMvId = (int) DB::table('stock_movements')->where('type', 'waste')->value('id');
        DB::table('waste_classifications')->insert([
            'ingredient_id' => $ing, 'stock_movement_id' => $wasteMvId, 'kind' => 'cancelled_after_prep',
            'quantity_milli' => 1000, 'cost_amount' => 30000, 'reason' => 'Hủy sau pha',
            'source_key' => 'wc-nodup-1', 'recorded_by' => $owner->id,
            'created_at' => '2026-10-15 11:05:00', 'updated_at' => '2026-10-15 11:05:00',
        ]);

        // Kiểm kê (D13.23)
        $stId = (int) DB::table('stocktakes')->insertGetId([
            'code' => 'KK-001', 'warehouse_id' => $warehouseId, 'kind' => 'periodic', 'status' => 'posted',
            'reason' => 'Kiểm kê tháng 10', 'request_key' => (string) Str::uuid(), 'created_by' => $owner->id,
            'approved_by' => $owner->id, 'approved_at' => '2026-10-20 18:00:00',
            'created_at' => '2026-10-20 17:00:00', 'updated_at' => '2026-10-20 18:00:00',
        ]);
        DB::table('stocktake_lines')->insert([
            'stocktake_id' => $stId, 'ingredient_id' => $ing, 'system_milli' => 12500, 'counted_milli' => 12000,
            'delta_milli' => -500, 'value_delta' => -15000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Nhà cung cấp & Mua hàng (D13.24, D13.25)
        $supId = (int) DB::table('suppliers')->insertGetId([
            'code' => 'NCC-01', 'name' => 'Công ty Sữa Việt', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $poId = (int) DB::table('purchase_orders')->insertGetId([
            'supplier_id' => $supId, 'user_id' => $owner->id, 'status' => 'completed',
            'request_key' => (string) Str::uuid(),
            'due_on' => '2026-10-06', 'created_at' => '2026-10-04 09:00:00', 'updated_at' => '2026-10-05 08:00:00',
        ]);
        DB::table('purchase_order_lines')->insert([
            'purchase_order_id' => $poId, 'ingredient_id' => $ing, 'quantity_milli' => 10000, 'total_cost' => 300000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $docId = (int) DB::table('stock_documents')->insertGetId([
            'kind' => 'receipt', 'status' => 'posted', 'warehouse_id' => $warehouseId,
            'supplier_id' => $supId, 'purchase_order_id' => $poId, 'user_id' => $owner->id,
            'request_key' => (string) Str::uuid(), 'reason' => 'Nhập PO', 'posted_at' => '2026-10-05 08:00:00',
            'created_at' => '2026-10-05 08:00:00', 'updated_at' => '2026-10-05 08:00:00',
        ]);
        DB::table('stock_document_lines')->insert([
            'stock_document_id' => $docId, 'ingredient_id' => $ing, 'quantity_milli' => 10000, 'total_cost' => 300000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Kiểm tra D13.19 tồn kho
        $invRes = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/inventory');
        $invRes->assertOk();
        $invRow = $invRes->json('data.data.rows.0');
        $this->assertSame('12.500', $invRow['on_hand_decimal']);
        $this->assertSame('2.000', $invRow['reserved_decimal']);
        $this->assertSame('10.500', $invRow['available_decimal']);
        $this->assertTrue($invRow['is_low']);
        $this->assertSame(375000, $invRow['stock_value']);

        // Kiểm tra D13.20 Nhập-Xuất-Tồn
        $ioRes = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/stock_io?from=2026-10-01&to=2026-10-31');
        $ioRes->assertOk();
        $ioRow = $ioRes->json('data.data.rows.0');
        $this->assertSame('7.500', $ioRow['opening_decimal']);
        $this->assertSame('10.000', $ioRow['in_decimal']);
        $this->assertSame('5.000', $ioRow['out_decimal']);
        $this->assertSame('-0.500', $ioRow['adjust_decimal']);
        $this->assertSame('12.000', $ioRow['closing_decimal']);

        // Kiểm tra D13.22 Thất thoát (không cộng trùng waste_classification + stock_movements)
        $wasteRes = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/waste?from=2026-10-01&to=2026-10-31');
        $wasteRes->assertOk();
        $this->assertSame(1000, $wasteRes->json('data.data.summary.cancelled_after_prep_milli'));
        $this->assertSame(0, $wasteRes->json('data.data.summary.damaged_milli'));
        $this->assertSame(500, $wasteRes->json('data.data.summary.stocktake_shortage_milli'));
        $this->assertSame(45000, $wasteRes->json('data.data.summary.total_cost'));

        // Kiểm tra D13.23 Kiểm kê, D13.24 NCC, D13.25 Mua hàng
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/stocktakes?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.posted_value_delta', -15000);

        $supRes = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/suppliers?from=2026-10-01&to=2026-10-31');
        $supRes->assertOk();
        $this->assertSame(1, $supRes->json('data.data.rows.0.on_time_deliveries'));
        $this->assertSame(300000, $supRes->json('data.data.rows.0.purchased_value'));
        $this->assertSame(300000, $supRes->json('data.data.rows.0.debt_balance'));

        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/purchasing?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.totals.orders_count', 1)
            ->assertJsonPath('data.data.totals.ordered_value', 300000);
    }

    public function test_hr_payroll_customer_loyalty_promotions_vouchers_and_ops_reports(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId, 'Chủ quán');
        $barista = $this->makeStaffUser('barista', $branchId, 'Pha chế Lan');

        DB::table('employees')->insert([
            'user_id' => $barista->id,
            'code' => 'NV-01',
            'full_name' => 'Pha chế Lan',
            'branch_id' => $branchId,
            'department' => 'barista',
            'employment_type' => 'full_time',
            'status' => 'active',
            'hourly_rate' => 30000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Chấm công + điều chỉnh duyệt + nghỉ phép (D13.27)
        $attId = (int) DB::table('attendance_records')->insertGetId([
            'user_id' => $barista->id,
            'work_date' => '2026-10-05',
            'check_in_at' => '2026-10-05 08:00:00',
            'check_out_at' => '2026-10-05 16:00:00',
            'minutes' => 480,
            'status' => 'present',
            'note' => json_encode(['ot' => 60, 'ots' => 'confirmed']),
            'created_by' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('attendance_adjustments')->insert([
            'attendance_record_id' => $attId,
            'requested_by' => $barista->id,
            'proposed_minutes' => 540,
            'reason' => 'Quên checkout đúng giờ',
            'status' => 'approved',
            'approved_by' => $owner->id,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Tiền lương (D13.28)
        $runId = (int) DB::table('payroll_runs')->insertGetId([
            'period' => '2026-10', 'branch_id' => $branchId, 'status' => 'locked',
            'total_gross' => 5500000, 'total_net' => 5000000, 'total_paid' => 3000000,
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payroll_items')->insert([
            'payroll_run_id' => $runId, 'user_id' => $barista->id, 'worked_minutes' => 540, 'overtime_minutes' => 60,
            'base_amount' => 4500000, 'overtime_amount' => 500000, 'allowance_amount' => 300000, 'bonus_amount' => 200000,
            'tip_amount' => 0, 'deduction_amount' => 0, 'advance_amount' => 500000, 'net_amount' => 5000000, 'paid_amount' => 3000000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payroll_period_entries')->insert([
            'kind' => 'allowance', 'period' => '2026-10', 'branch_id' => $branchId, 'user_id' => $barista->id,
            'amount' => 300000, 'status' => 'active', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('salary_payments')->insert([
            'user_id' => $barista->id, 'period' => '2026-10', 'amount' => 3000000, 'method' => 'transfer',
            'paid_at' => '2026-10-31 17:00:00', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Khách mới & Khách quay lại (D13.29, D13.30) + Loyalty (D13.31) + Voucher (D13.33)
        $custNew = (int) DB::table('customers')->insertGetId([
            'name' => 'Khách Mới', 'phone' => '0901234567', 'email' => 'moi@test.vn',
            'password' => 'secret', 'created_at' => '2026-10-05 09:00:00', 'updated_at' => '2026-10-05 09:00:00',
        ]);
        $custRet = (int) DB::table('customers')->insertGetId([
            'name' => 'Khách Quen', 'phone' => '0909876543', 'email' => 'quen@test.vn',
            'password' => 'secret', 'created_at' => '2026-08-01 09:00:00', 'updated_at' => '2026-08-01 09:00:00',
        ]);

        $catId = $this->createCategory('Trà');
        $prodId = $this->createProduct('Trà ô long', 50000, $catId, 'Trà');

        // Khách quen có 1 đơn trước kỳ (tháng 9) và 1 đơn trong kỳ (tháng 10)
        $this->createCompletedOrder([['product_id' => $prodId, 'name' => 'Trà ô long', 'unit_price' => 50000, 'quantity' => 1]], [
            'customer_id' => $custRet, 'branch_id' => $branchId, 'completed_at' => '2026-09-10 10:00:00',
        ]);
        $this->createCompletedOrder([['product_id' => $prodId, 'name' => 'Trà ô long', 'unit_price' => 50000, 'quantity' => 2]], [
            'customer_id' => $custRet, 'branch_id' => $branchId, 'completed_at' => '2026-10-12 10:00:00',
        ]);

        // Voucher + đơn khách mới
        $voucherId = (int) DB::table('marketing_vouchers')->insertGetId([
            'code' => 'OCT10', 'name' => 'Giảm 10k tháng 10', 'type' => 'fixed', 'value' => 10000,
            'usage_limit' => 10, 'per_customer_limit' => 1, 'active' => true,
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $oNew = $this->createCompletedOrder([['product_id' => $prodId, 'name' => 'Trà ô long', 'unit_price' => 50000, 'quantity' => 1]], [
            'customer_id' => $custNew, 'branch_id' => $branchId, 'voucher_id' => $voucherId, 'voucher_discount' => 10000,
            'discount_amount' => 10000, 'completed_at' => '2026-10-15 10:00:00',
        ]);
        DB::table('voucher_redemptions')->insert([
            'voucher_id' => $voucherId, 'customer_id' => $custNew, 'order_id' => $oNew['order_id'],
            'discount_amount' => 10000, 'source_key' => 'vr-oct10-1',
            'created_at' => '2026-10-15 10:00:00', 'updated_at' => '2026-10-15 10:00:00',
        ]);

        DB::table('customer_loyalty')->insert([
            ['customer_id' => $custNew, 'points' => 40, 'lifetime_points' => 40, 'tier' => 'standard', 'created_at' => now(), 'updated_at' => now()],
            ['customer_id' => $custRet, 'points' => 100, 'lifetime_points' => 3500, 'tier' => 'silver', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('loyalty_transactions')->insert([
            ['customer_id' => $custNew, 'kind' => 'earn', 'points' => 40, 'note' => 'Tích điểm', 'source_key' => 'lt-1', 'created_at' => '2026-10-15 10:00:00', 'updated_at' => '2026-10-15 10:00:00'],
            ['customer_id' => $custRet, 'kind' => 'redeem', 'points' => -20, 'note' => 'Đổi điểm', 'source_key' => 'lt-2', 'created_at' => '2026-10-12 10:00:00', 'updated_at' => '2026-10-12 10:00:00'],
        ]);

        // KDS events (D13.38)
        DB::table('kitchen_events')->insert([
            ['order_item_id' => $oNew['item_ids'][0], 'event_type' => 'start', 'duration_seconds' => 45, 'actor_id' => $barista->id, 'created_at' => '2026-10-15 09:50:00', 'updated_at' => '2026-10-15 09:50:00'],
            ['order_item_id' => $oNew['item_ids'][0], 'event_type' => 'ready', 'duration_seconds' => 120, 'actor_id' => $barista->id, 'created_at' => '2026-10-15 09:52:00', 'updated_at' => '2026-10-15 09:52:00'],
        ]);

        // Ca bán hàng (D13.36)
        DB::table('cash_shifts')->insert([
            'branch_id' => $branchId, 'register_name' => 'Két chính', 'opened_by' => $owner->id, 'closed_by' => $owner->id,
            'opened_at' => '2026-10-15 07:00:00', 'closed_at' => '2026-10-15 22:00:00',
            'opening_cash' => 1000000, 'expected_cash' => 1040000, 'counted_cash' => 1035000, 'difference' => -5000,
            'status' => 'closed', 'close_note' => 'Thiếu 5k', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Kiểm tra Chấm công (D13.27)
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/attendance?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.totals.overtime_confirmed_minutes', 60)
            ->assertJsonPath('data.data.adjustments_by_status.approved', 1);

        // Kiểm tra Tiền lương (D13.28)
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/payroll?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.total_net', 5000000)
            ->assertJsonPath('data.data.total_paid', 3000000)
            ->assertJsonPath('data.data.total_remaining', 2000000);

        // Kiểm tra Khách mới / Quay lại (D13.29, D13.30)
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/customers?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.new_customers_count', 1)
            ->assertJsonPath('data.data.returning_customers_count', 1)
            ->assertJsonPath('data.data.new_customers_revenue', 40000)
            ->assertJsonPath('data.data.returning_customers_revenue', 100000);

        // Kiểm tra Thành viên (D13.31) & Voucher (D13.33)
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/loyalty?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.period_movements.earned_points', 40)
            ->assertJsonPath('data.data.period_movements.redeemed_points', 20);

        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/vouchers?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.redemptions_in_period', 1)
            ->assertJsonPath('data.data.discount_in_period', 10000);

        // Kiểm tra KDS (D13.38) & Ca bán (D13.36)
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/kitchen?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.wait_avg_seconds', 45)
            ->assertJsonPath('data.data.make_avg_seconds', 120);

        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/shifts?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.mismatched_shifts', 1)
            ->assertJsonPath('data.data.total_difference', -5000);

        // Kiểm tra Đánh giá khi trống -> "Chưa có dữ liệu" (D13.40)
        $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/reviews?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.data.empty_message', 'Chưa có dữ liệu')
            ->assertJsonPath('data.data.average_rating_label', 'Chưa có dữ liệu');
    }
}
