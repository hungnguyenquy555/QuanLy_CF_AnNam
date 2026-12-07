<?php

namespace Tests\Feature\D13;

use App\Domains\Management\Services\D13_Report\ReportScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class D13SalesAndFinanceReportTest extends TestCase
{
    use D13ReportTestHelpers;
    use RefreshDatabase;

    public function test_sales_reports_reconcile_across_all_dimensions_and_exclude_demo_orders(): void
    {
        $branchId = $this->defaultBranchId();
        $secondBranchId = (int) DB::table('branches')->insertGetId([
            'name' => 'Chi nhánh Quận 3',
            'code' => 'Q3',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $owner = $this->makeStaffUser('owner', $branchId, 'Chủ quán');
        $waiterA = $this->makeStaffUser('waiter', $branchId, 'Phục vụ A');
        $cashierB = $this->makeStaffUser('cashier', $branchId, 'Thu ngân B');

        $catCoffee = $this->createCategory('Cà phê', 'CAPHE');
        $catTea = $this->createCategory('Trà', 'TRA');
        $prodCoffee = $this->createProduct('Cà phê sữa', 40000, $catCoffee, 'Cà phê');
        $prodTea = $this->createProduct('Trà đào', 50000, $catTea, 'Trà');

        $areaId = (int) DB::table('areas')->insertGetId([
            'name' => 'Sân vườn',
            'code' => 'GARDEN',
            'branch_id' => $branchId,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tableId = (int) DB::table('cafe_tables')->insertGetId([
            'code' => 'B01',
            'name' => 'Bàn 01',
            'area' => 'Sân vườn',
            'area_id' => $areaId,
            'branch_id' => $branchId,
            'qr_token' => 'qr-b01-test',
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sessionId = (int) DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $tableId,
            'status' => 'closed',
            'guests_count' => 2,
            'session_token' => 'sess-b01',
            'created_at' => '2026-10-05 09:00:00',
            'closed_at' => '2026-10-05 09:45:00',
            'updated_at' => '2026-10-05 09:45:00',
        ]);

        // Đơn 1 (tháng 10, tại bàn, QR, waiter A phụ trách, có giảm giá 10.000 đ)
        $o1 = $this->createCompletedOrder([
            ['product_id' => $prodCoffee, 'name' => 'Cà phê sữa', 'unit_price' => 40000, 'quantity' => 2], // 80.000
            ['product_id' => $prodTea, 'name' => 'Trà đào', 'unit_price' => 50000, 'quantity' => 1], // 50.000
        ], [
            'channel' => 'dine_in',
            'source' => 'qr',
            'branch_id' => $branchId,
            'waiter_id' => $waiterA->id,
            'confirmed_by' => $cashierB->id, // có cả confirmed_by nhưng chỉ tính cho waiter_id để không cộng trùng
            'table_session_id' => $sessionId,
            'discount_amount' => 10000,
            'completed_at' => '2026-10-05 09:30:00',
        ]);
        $this->addPayment($o1['order_id'], $cashierB->id, 'cash', 120000, '2026-10-05 09:30:00');

        // Đơn 2 (tháng 10, mang đi, không gắn bàn, POS, confirmed_by = cashier B, không waiter_id -> fallback confirmed_by)
        $o2 = $this->createCompletedOrder([
            ['product_id' => $prodTea, 'name' => 'Trà đào', 'unit_price' => 50000, 'quantity' => 2], // 100.000
        ], [
            'channel' => 'takeaway',
            'source' => 'pos',
            'branch_id' => $secondBranchId,
            'waiter_id' => null,
            'confirmed_by' => $cashierB->id,
            'completed_at' => '2026-10-12 14:15:00',
        ]);
        $this->addPayment($o2['order_id'], $cashierB->id, 'transfer', 100000, '2026-10-12 14:15:00');
        // Hoàn tiền 20.000 đ (giảm doanh thu 20.000 đ) vào ngày 12/10
        $this->addRefund($o2['order_id'], $owner->id, 'transfer', 20000, 20000, '2026-10-12 15:00:00');

        // Đơn 3 (tháng 9 liền trước: 60.000 đ để kiểm tra so sánh tháng)
        $oPrev = $this->createCompletedOrder([
            ['product_id' => $prodCoffee, 'name' => 'Cà phê sữa', 'unit_price' => 40000, 'quantity' => 1],
        ], [
            'channel' => 'dine_in',
            'source' => 'pos',
            'branch_id' => $branchId,
            'waiter_id' => $waiterA->id,
            'completed_at' => '2026-09-15 10:00:00',
        ]);
        $this->addPayment($oPrev['order_id'], $cashierB->id, 'cash', 40000, '2026-09-15 10:00:00');

        // Đơn DEMO: phải bị loại khỏi mọi báo cáo!
        $this->createCompletedOrder([
            ['product_id' => $prodCoffee, 'name' => 'Cà phê sữa', 'unit_price' => 40000, 'quantity' => 10],
        ], [
            'is_demo' => true,
            'branch_id' => $branchId,
            'completed_at' => '2026-10-05 11:00:00',
        ]);

        // Tổng kỳ 2026-10-01 .. 2026-10-31:
        // Gross = 130.000 + 100.000 = 230.000; Discount = 10.000; Refunds = 20.000 => Net = 200.000; 2 đơn
        $res = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/sales?from=2026-10-01&to=2026-10-31');
        $res->assertOk();
        $payload = $res->json('data');

        $this->assertFalse($payload['metadata']['provisional']);
        $this->assertSame('Asia/Ho_Chi_Minh', $payload['metadata']['timezone']);
        $this->assertSame(230000, $payload['data']['summary']['gross']);
        $this->assertSame(10000, $payload['data']['summary']['discounts']);
        $this->assertSame(20000, $payload['data']['summary']['revenue_refunds']);
        $this->assertSame(200000, $payload['data']['summary']['net_revenue']);
        $this->assertSame(2, $payload['data']['summary']['completed_orders']);

        // D13.07: nhân viên không cộng trùng (waiterA = 120.000, cashierB = 80.000, tổng = 200.000)
        $byStaff = collect($payload['data']['by_staff'])->keyBy('staff_id');
        $this->assertSame(120000, $byStaff[$waiterA->id]['net_revenue']);
        $this->assertSame(1, $byStaff[$waiterA->id]['orders']);
        $this->assertSame(80000, $byStaff[$cashierB->id]['net_revenue']);
        $this->assertSame(1, $byStaff[$cashierB->id]['orders']);
        $this->assertSame(200000, (int) collect($payload['data']['by_staff'])->sum('net_revenue'));

        // D13.10: kênh và nguồn tách riêng, không cộng trùng QR + tại bàn
        $channels = collect($payload['data']['by_channel'])->keyBy('channel');
        $this->assertSame(120000, $channels['dine_in']['net_revenue']);
        $this->assertSame(80000, $channels['takeaway']['net_revenue']);
        $sources = collect($payload['data']['by_source'])->keyBy('source');
        $this->assertSame(120000, $sources['qr']['net_revenue']);
        $this->assertSame(80000, $sources['pos']['net_revenue']);

        // D13.11: khu vực bàn gồm "Sân vườn" (120.000) và "Không gắn bàn" (80.000)
        $areas = collect($payload['data']['by_area'])->keyBy('area');
        $this->assertSame(120000, $areas['Sân vườn']['net_revenue']);
        $this->assertSame(80000, $areas['Không gắn bàn']['net_revenue']);

        // D13.12: chi nhánh
        $branches = collect($payload['data']['by_branch'])->keyBy('branch_id');
        $this->assertSame(120000, $branches[$branchId]['net_revenue']);
        $this->assertSame(80000, $branches[$secondBranchId]['net_revenue']);

        // D13.03: tháng 10 so sánh tháng 9 (200.000 vs 40.000 -> +160.000 = +400,00% = +40000 bp)
        $octRow = $payload['data']['by_month'][0];
        $this->assertSame('2026-10', $octRow['month']);
        $this->assertSame(40000, $octRow['prev_net_revenue']);
        $this->assertSame(160000, $octRow['diff']);
        $this->assertSame(40000, $octRow['change_bp']);

        // D13.05: năm có đủ 12 tháng
        $yearRes = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/yearly?from=2026-01-01&to=2026-12-31');
        $yearRes->assertOk();
        $this->assertCount(12, $yearRes->json('data.data.months_12'));
        $this->assertSame(240000, $yearRes->json('data.data.years.0.net_revenue'));

        // D13.06: khung giờ ghi rõ mốc thời gian
        $hourRes = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/sections/hourly?from=2026-10-01&to=2026-10-31');
        $hourRes->assertOk();
        $this->assertStringContainsString('completed_at', $hourRes->json('data.data.timestamp_basis'));
        $this->assertSame(120000, $hourRes->json('data.data.rows.9.net_revenue'));
    }

    public function test_finance_reports_reconcile_cogs_profit_expenses_cashflow_and_debts(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId);
        $accountant = $this->makeStaffUser('accountant', $branchId);

        $catId = $this->createCategory('Cà phê');
        $prodWithStock = $this->createProduct('Espresso', 50000, $catId, 'Cà phê');
        $prodEstimated = $this->createProduct('Americano', 40000, $catId, 'Cà phê');

        $ing = $this->createIngredient('CF-HAT', 'Cà phê hạt', 'g', 100000, 0, '200.0000');
        DB::table('product_recipes')->insert([
            'product_id' => $prodEstimated,
            'ingredient_id' => $ing,
            'quantity_milli' => 20000, // 20g * 200đ/g = 4.000đ ước tính
            'takeaway' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Đơn 1: 1 Espresso (50.000đ, COGS thực tế 15.000đ từ stock_movements) + 1 Americano (40.000đ, chưa có movement -> fallback ước tính 4.000đ)
        $o1 = $this->createCompletedOrder([
            ['product_id' => $prodWithStock, 'name' => 'Espresso', 'unit_price' => 50000, 'quantity' => 1],
            ['product_id' => $prodEstimated, 'name' => 'Americano', 'unit_price' => 40000, 'quantity' => 1],
        ], [
            'branch_id' => $branchId,
            'completed_at' => '2026-10-10 10:00:00',
        ]);
        $this->addPayment($o1['order_id'], $owner->id, 'cash', 90000, '2026-10-10 10:00:00');

        DB::table('stock_movements')->insert([
            'ingredient_id' => $ing,
            'user_id' => $owner->id,
            'type' => 'consume',
            'change_milli' => -50000, // 50g * 300đ/g = 15.000đ
            'unit_cost' => '300.0000',
            'reason' => 'Pha chế Espresso',
            'order_batch_id' => $o1['batch_id'],
            'order_item_id' => $o1['item_ids'][0],
            'created_at' => '2026-10-10 09:55:00',
            'updated_at' => '2026-10-10 09:55:00',
        ]);

        // Hao hụt: 3.000đ
        DB::table('waste_classifications')->insert([
            'ingredient_id' => $ing,
            'kind' => 'cancelled_after_prep',
            'quantity_milli' => 15000,
            'cost_amount' => 3000,
            'reason' => 'Hủy sau pha',
            'source_key' => 'test-waste-1',
            'recorded_by' => $owner->id,
            'created_at' => '2026-10-10 11:00:00',
            'updated_at' => '2026-10-10 11:00:00',
        ]);

        // Phiếu chi hoạt động (posted: 20.000đ tiền điện), phiếu góp vốn (500.000đ - KHÔNG vào P&L), phiếu nháp (50.000đ - KHÔNG vào P&L)
        DB::table('finance_vouchers')->insert([
            [
                'direction' => 'out', 'category_code' => 'utilities', 'nature' => 'utilities',
                'amount' => 20000, 'fund' => 'cash', 'status' => 'posted',
                'voucher_code' => 'PC-001', 'occurred_at' => '2026-10-10', 'paid_at' => '2026-10-10',
                'branch_id' => $branchId, 'description' => 'Tiền điện T10', 'source_key' => 'd08:PC-001',
                'user_id' => $owner->id, 'created_at' => '2026-10-10 12:00:00', 'updated_at' => '2026-10-10 12:00:00',
            ],
            [
                'direction' => 'in', 'category_code' => 'capital_in', 'nature' => 'capital_in',
                'amount' => 500000, 'fund' => 'bank', 'status' => 'posted',
                'voucher_code' => 'PT-001', 'occurred_at' => '2026-10-10', 'paid_at' => '2026-10-10',
                'branch_id' => $branchId, 'description' => 'Góp vốn', 'source_key' => 'd08:PT-001',
                'user_id' => $owner->id, 'created_at' => '2026-10-10 08:00:00', 'updated_at' => '2026-10-10 08:00:00',
            ],
            [
                'direction' => 'out', 'category_code' => 'rent', 'nature' => 'rent',
                'amount' => 50000, 'fund' => 'bank', 'status' => 'draft',
                'voucher_code' => 'PC-DRAFT', 'occurred_at' => '2026-10-10', 'paid_at' => null,
                'branch_id' => $branchId, 'description' => 'Thuê nhà nháp', 'source_key' => 'd08:PC-DRAFT',
                'user_id' => $owner->id, 'created_at' => '2026-10-10 12:30:00', 'updated_at' => '2026-10-10 12:30:00',
            ],
        ]);

        // Sổ quỹ: đầu kỳ 100.000 (01/10), chi tiền điện 20.000, góp vốn 500.000, chuyển nội bộ cash -> bank 30.000
        DB::table('finance_accounts')->insert([
            ['code' => 'cash', 'name' => 'Quỹ tiền mặt', 'kind' => 'cash', 'opening_balance' => 0, 'branch_id' => $branchId, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'bank', 'name' => 'Ngân hàng', 'kind' => 'bank', 'opening_balance' => 0, 'branch_id' => $branchId, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('finance_cash_book')->insert([
            ['occurred_at' => '2026-09-30 23:00:00', 'fund' => 'cash', 'direction' => 'in', 'amount' => 100000, 'category_code' => 'opening_balance', 'description' => 'Đầu kỳ', 'source_key' => 'd09:opening:1', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
            ['occurred_at' => '2026-10-10 12:00:00', 'fund' => 'cash', 'direction' => 'out', 'amount' => 20000, 'category_code' => 'utilities', 'description' => 'Tiền điện', 'source_key' => 'voucher:d08:PC-001', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
            ['occurred_at' => '2026-10-10 08:00:00', 'fund' => 'bank', 'direction' => 'in', 'amount' => 500000, 'category_code' => 'capital_in', 'description' => 'Góp vốn', 'source_key' => 'voucher:d08:PT-001', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
            ['occurred_at' => '2026-10-10 16:00:00', 'fund' => 'cash', 'direction' => 'out', 'amount' => 30000, 'category_code' => 'internal_transfer', 'description' => 'Nộp ngân hàng', 'source_key' => 'd09:transfer:1:out', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
            ['occurred_at' => '2026-10-10 16:00:00', 'fund' => 'bank', 'direction' => 'in', 'amount' => 30000, 'category_code' => 'internal_transfer', 'description' => 'Nhận từ két', 'source_key' => 'd09:transfer:1:in', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Công nợ & tuổi nợ: 1 quá hạn (40.000), 1 trong 0-7 ngày (60.000), 1 trong 8-30 ngày (100.000), 1 >30 ngày (200.000) + reversal
        $today = now()->timezone(ReportScope::TIMEZONE)->startOfDay();
        $debtOverdueId = (int) DB::table('business_debts')->insertGetId([
            'kind' => 'receivable', 'party_name' => 'Khách A', 'amount' => 50000, 'paid_amount' => 10000,
            'due_on' => $today->subDays(3)->toDateString(), 'status' => 'open', 'note' => 'CN-01',
            'branch_id' => $branchId, 'created_by' => $owner->id, 'created_at' => '2026-10-01 09:00:00', 'updated_at' => '2026-10-01 09:00:00',
        ]);
        DB::table('business_debts')->insert([
            [
                'kind' => 'receivable', 'party_name' => 'Khách B', 'amount' => 60000, 'paid_amount' => 0,
                'due_on' => $today->addDays(5)->toDateString(), 'status' => 'open', 'note' => 'CN-02',
                'branch_id' => $branchId, 'created_by' => $owner->id, 'created_at' => '2026-10-02 09:00:00', 'updated_at' => '2026-10-02 09:00:00',
            ],
            [
                'kind' => 'payable', 'party_name' => 'Đối tác C', 'amount' => 100000, 'paid_amount' => 0,
                'due_on' => $today->addDays(15)->toDateString(), 'status' => 'open', 'note' => 'CN-03',
                'branch_id' => $branchId, 'created_by' => $owner->id, 'created_at' => '2026-10-03 09:00:00', 'updated_at' => '2026-10-03 09:00:00',
            ],
            [
                'kind' => 'payable', 'party_name' => 'Đối tác D', 'amount' => 200000, 'paid_amount' => 0,
                'due_on' => $today->addDays(45)->toDateString(), 'status' => 'open', 'note' => 'CN-04',
                'branch_id' => $branchId, 'created_by' => $owner->id, 'created_at' => '2026-10-04 09:00:00', 'updated_at' => '2026-10-04 09:00:00',
            ],
        ]);
        $payId = (int) DB::table('debt_payments')->insertGetId([
            'business_debt_id' => $debtOverdueId, 'amount' => 20000, 'method' => 'cash', 'source_key' => 'd13-test-debt-pay-1',
            'paid_by' => $owner->id, 'created_at' => '2026-10-10 10:00:00', 'updated_at' => '2026-10-10 10:00:00',
        ]);
        DB::table('debt_payments')->insert([
            'business_debt_id' => $debtOverdueId, 'reversal_of_id' => $payId, 'amount' => 10000, 'method' => 'reversal', 'source_key' => 'd13-test-debt-rev-1',
            'paid_by' => $owner->id, 'created_at' => '2026-10-10 11:00:00', 'updated_at' => '2026-10-10 11:00:00',
        ]);

        // Kế toán truy cập D13 tài chính
        $res = $this->actingAs($accountant, 'web')->getJson('/mgmt/d13/sections/finance?from=2026-10-01&to=2026-10-31');
        $res->assertOk();
        $fin = $res->json('data.data');

        // COGS thực tế = 15.000, ước tính fallback = 4.000 (1 dòng)
        $this->assertSame(15000, $fin['cogs']['actual_total']);
        $this->assertSame(4000, $fin['cogs']['estimated_fallback_total']);
        $this->assertSame(1, $fin['cogs']['estimated_count']);

        // Store profit: Net 90.000 - COGS 15.000 = Gross 75.000; OpEx 20.000 (draft & capital_in loại trừ); Waste 3.000 => OpProfit = 52.000
        $this->assertSame(90000, $fin['store_profit']['net_revenue']);
        $this->assertSame(75000, $fin['store_profit']['gross_profit']);
        $this->assertSame(20000, $fin['store_profit']['operating_expenses']);
        $this->assertSame(3000, $fin['store_profit']['waste']);
        $this->assertSame(52000, $fin['store_profit']['operating_profit']);
        $this->assertTrue($res->json('data.metadata.provisional')); // vì có phiếu nháp PC-DRAFT

        // Dòng tiền: Đầu kỳ 100.000; Thu thực = POS 90.000 + Góp vốn 500.000 = 590.000; Chi thực = 20.000; Nội bộ = 30.000; Cuối kỳ = 670.000
        $this->assertSame(100000, $fin['cashflow']['totals']['opening']);
        $this->assertSame(590000, $fin['cashflow']['totals']['in']);
        $this->assertSame(20000, $fin['cashflow']['totals']['out']);
        $this->assertSame(30000, $fin['cashflow']['totals']['internal_in']);
        $this->assertSame(670000, $fin['cashflow']['totals']['closing']);

        // Công nợ & tuổi nợ
        $this->assertSame(100000, $fin['debts']['receivable_total']);
        $this->assertSame(300000, $fin['debts']['payable_total']);
        $this->assertSame(40000, $fin['debts']['aging']['receivable']['overdue']);
        $this->assertSame(60000, $fin['debts']['aging']['receivable']['0_7']);
        $this->assertSame(100000, $fin['debts']['aging']['payable']['8_30']);
        $this->assertSame(200000, $fin['debts']['aging']['payable']['over_30']);
        // Thanh toán công nợ ròng: 20.000 - đảo 10.000 = 10.000
        $this->assertSame(10000, $fin['debts']['payments_summary']['receivable_net']);
    }

    public function test_compare_two_periods_handles_zero_baseline_and_computes_basis_points(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId);
        $catId = $this->createCategory('Trà');
        $prodId = $this->createProduct('Trà sen', 50000, $catId, 'Trà');

        // Kỳ A (tháng 10): 100.000 đ; Kỳ B (tháng 9): 0 đ (gốc = 0)
        $this->createCompletedOrder([
            ['product_id' => $prodId, 'name' => 'Trà sen', 'unit_price' => 50000, 'quantity' => 2],
        ], [
            'branch_id' => $branchId,
            'completed_at' => '2026-10-05 10:00:00',
        ]);

        $resZero = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/compare?from=2026-10-01&to=2026-10-10&compare_from=2026-09-01&compare_to=2026-09-10');
        $resZero->assertOk();
        $netMetric = collect($resZero->json('data.metrics'))->firstWhere('key', 'net_revenue');
        $this->assertSame(100000, $netMetric['period_a']);
        $this->assertSame(0, $netMetric['period_b']);
        $this->assertSame(100000, $netMetric['diff']);
        $this->assertNull($netMetric['change_bp']);
        $this->assertSame('Không xác định (kỳ gốc = 0)', $netMetric['change_label']);

        // Tạo đơn kỳ B (tháng 9) = 80.000 đ -> (100.000 - 80.000) / 80.000 = +25% = +2500 bp
        $this->createCompletedOrder([
            ['product_id' => $prodId, 'name' => 'Trà sen', 'unit_price' => 40000, 'quantity' => 2],
        ], [
            'branch_id' => $branchId,
            'completed_at' => '2026-09-05 10:00:00',
        ]);

        $resNonZero = $this->actingAs($owner, 'web')->getJson('/mgmt/d13/compare?from=2026-10-01&to=2026-10-10&compare_from=2026-09-01&compare_to=2026-09-10');
        $resNonZero->assertOk();
        $netMetric2 = collect($resNonZero->json('data.metrics'))->firstWhere('key', 'net_revenue');
        $this->assertSame(20000, $netMetric2['diff']);
        $this->assertSame(2500, $netMetric2['change_bp']);
    }
}
