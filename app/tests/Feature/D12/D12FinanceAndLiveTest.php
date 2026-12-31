<?php

namespace Tests\Feature\D12;

use App\Domains\Management\Services\D08_ExpenseIncome\FinanceReconciliationService;
use App\Domains\Management\Services\D12_Dashboard\DashboardFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D12FinanceAndLiveTest extends TestCase
{
    use D12DashboardTestHelpers;
    use RefreshDatabase;

    /**
     * D12.15: the chart reads its data once for all days, and every day still shows what that day gives on its own.
     */
    public function test_d12_15_profit_series_matches_each_day_without_querying_per_day(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $coffee = $this->ingredient('Cà phê hạt');
        $drink = $this->product('Cà phê sữa', 30000);
        $sold = $this->order([[$drink, 1, 30000]], ['completed_at' => '2026-11-05 09:00:00']);
        $this->consumption($coffee, $sold['items'][0], 20000, '200.0000', 'consume', '2026-11-05 23:59:59');
        $cancelled = $this->order([[$drink, 1, 30000, 'cancelled']], ['status' => 'open', 'completed_at' => null, 'created_at' => '2026-11-06 00:00:00']);
        $this->consumption($coffee, $cancelled['items'][0], 5000, '200.0000', 'consume', '2026-11-06 00:00:00');
        // Một phiếu được phân loại hao hụt ngay trong ngày, một phiếu mãi hôm sau mới phân loại, một khoản không gắn phiếu.
        foreach ([['2026-11-07 10:00:00', '2026-11-07 11:00:00'], ['2026-11-08 10:00:00', '2026-11-09 08:00:00']] as $number => [$movedAt, $classifiedAt]) {
            $movement = (int) DB::table('stock_movements')->insertGetId([
                'ingredient_id' => $coffee, 'type' => 'consume', 'change_milli' => -3000, 'unit_cost' => '200.0000', 'reason' => 'Pha thử', 'created_at' => $movedAt, 'updated_at' => $movedAt,
            ]);
            DB::table('waste_classifications')->insert([
                'ingredient_id' => $coffee, 'stock_movement_id' => $movement, 'kind' => 'spill', 'quantity_milli' => 3000, 'cost_amount' => 600, 'reason' => 'Đổ', 'source_key' => 'thu-'.$number, 'created_at' => $classifiedAt, 'updated_at' => $classifiedAt,
            ]);
        }
        DB::table('waste_classifications')->insert([
            'ingredient_id' => $coffee, 'kind' => 'spill', 'quantity_milli' => 1000, 'cost_amount' => 450, 'reason' => 'Hỏng', 'source_key' => 'thu-le', 'created_at' => '2026-11-09 09:00:00', 'updated_at' => '2026-11-09 09:00:00',
        ]);
        $this->voucher('out', 'rent', 30000, '2026-11-05');
        $this->voucher('out', 'salary', 20000, '2026-11-09');
        $this->voucher('out', 'capital_out', 99000, '2026-11-09');

        $series = $this->dashboard($owner)['finance']['profit_series']['series'];
        $costs = array_column($series, 'expenses', 'key');
        $this->assertSame([30000, 1000, 600, 0, 20450, 0], array_map(fn (int $day): int => $costs[sprintf('2026-11-%02d', $day)], [5, 6, 7, 8, 9, 10]));

        $service = app(DashboardFinanceService::class);
        $days = array_map(fn (array $day): array => ['from' => CarbonImmutable::parse($day['key']), 'to' => CarbonImmutable::parse($day['key'])], $series);
        foreach ($series as $index => $day) {
            $alone = $service->expenses($days[$index]['from'], $days[$index]['to']);
            $this->assertSame($alone['operating_total'] + $alone['waste'], $day['expenses'], $day['key']);
        }

        $queries = function (array $periods): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(FinanceReconciliationService::class)->costsByPeriod($periods);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->assertCount(15, $days);
        $this->assertSame($queries([$days[0]]), $queries($days));
    }

    public function test_d12_15_a_time_with_fractions_or_in_iso_form_counts_in_its_own_day(): void
    {
        $this->freeze();
        $coffee = $this->ingredient('Cà phê hạt');
        foreach (['2026-11-07 23:59:59.500000' => 1000, '2026-11-08T10:00:00.000000Z' => 2000, '2026-11-09 23:59:59.999999' => 4000] as $at => $milli) {
            DB::table('stock_movements')->insert([
                'ingredient_id' => $coffee, 'type' => 'waste', 'change_milli' => -$milli, 'unit_cost' => '500.0000', 'reason' => 'Đổ vỡ', 'created_at' => $at, 'updated_at' => $at,
            ]);
            DB::table('waste_classifications')->insert([
                'ingredient_id' => $coffee, 'kind' => 'spill', 'quantity_milli' => 1000, 'cost_amount' => 450, 'reason' => 'Hỏng', 'source_key' => 'thu-'.$milli, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $service = app(FinanceReconciliationService::class);
        $days = array_map(fn (string $day): array => ['from' => CarbonImmutable::parse($day), 'to' => CarbonImmutable::parse($day)], ['2026-11-06', '2026-11-07', '2026-11-08', '2026-11-09']);
        $waste = array_column($service->costsByPeriod($days), 'waste');

        $this->assertSame([0, 950, 1450, 2450], $waste);
        $this->assertSame($waste, array_map(fn (array $day): int => $service->summarize(['from_date' => $day['from']->toDateString(), 'to_date' => $day['to']->toDateString()])['pnl']['waste_cost'], $days));
    }

    public function test_d12_07_to_d12_11_cogs_expenses_waste_profit_and_margin(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $a = $this->product('Cà phê sữa', 30000);
        $b = $this->product('Trà đào', 50000);
        $c = $this->product('Nước suối', 5000);
        $coffee = $this->ingredient('Cà phê hạt');
        $tea = $this->ingredient('Trà');

        $order1 = $this->order([[$a, 2, 30000]], ['completed_at' => '2026-11-15 09:00:00']);
        $this->consumption($coffee, $order1['items'][0], 20000, '200.0000', 'consume', '2026-11-15 08:50:00');
        $this->consumption($coffee, $order1['items'][0], 5000, '200.0000', 'reprepare', '2026-11-15 08:55:00');
        $order2 = $this->order([[$b, 1, 50000]], ['completed_at' => '2026-11-03 10:00:00']);
        $this->consumption($tea, $order2['items'][0], 100000, '100.5000', 'consume', '2026-11-03 09:55:00');
        $this->order([[$c, 1, 5000]], ['completed_at' => '2026-11-14 10:00:00']);

        // Món hủy sau khi đã pha: tiêu hao là hao hụt, không phải giá vốn (BR-03). Thêm phiếu hao hụt kho.
        $cancelled = $this->order([[$a, 1, 30000, 'cancelled']], ['status' => 'open', 'completed_at' => null, 'created_at' => '2026-11-15 11:00:00']);
        $this->consumption($coffee, $cancelled['items'][0], 5000, '200.0000', 'consume', '2026-11-15 11:05:00');
        DB::table('stock_movements')->insert([
            'ingredient_id' => $tea, 'type' => 'waste', 'change_milli' => -2000, 'unit_cost' => '500.0000',
            'reason' => 'Đổ vỡ', 'created_at' => '2026-11-15 12:00:00', 'updated_at' => '2026-11-15 12:00:00',
        ]);

        $rent = $this->voucher('out', 'rent', 30000, '2026-11-10');
        $salary = $this->voucher('out', 'salary', 20000, '2026-11-12');
        $capitalOut = $this->voucher('out', 'capital_out', 100000, '2026-11-12');
        $this->voucher('out', 'rent', 99999, '2026-11-12', 'cash', 'draft');
        $this->voucher('out', 'supplier_debt', 40000, '2026-11-12');
        $this->voucher('in', 'other_income', 7000, '2026-11-12');
        $this->voucher('in', 'capital_in', 900000, '2026-11-12');

        $finance = $this->dashboard($owner)['finance'];
        $this->assertSame(15050, $finance['cogs']);
        $this->assertSame(1, $finance['cogs_lines_without_cost']);
        $this->assertSame(50000, $finance['expenses']['operating_total']);
        $this->assertSame([['nature' => 'rent', 'label' => 'Chi phí mặt bằng', 'amount' => 30000], ['nature' => 'payroll', 'label' => 'Chi phí nhân sự / Tiền lương', 'amount' => 20000]], $finance['expenses']['by_nature']);
        $this->assertSame(2000, $finance['expenses']['waste']);
        $this->assertSame(7000, $finance['expenses']['other_income']);
        $this->assertSame(900000, $finance['expenses']['capital_in']);
        $this->assertSame(100000, $finance['expenses']['capital_out']);
        $this->assertSame(67050, $finance['total_costs']);
        $this->assertSame(99950, $finance['profit']['gross_profit']);
        $this->assertSame(47950, $finance['profit']['operating_profit']);
        $this->assertSame(8691, $finance['profit']['gross_margin_bp']);
        $this->assertSame(4169, $finance['profit']['operating_margin_bp']);

        // D12.14 drill-down: chỉ chứng từ chi phí hoạt động đã ghi sổ.
        $voucherIds = array_column($finance['expenses']['vouchers'], 'id');
        $this->assertSame([$rent, $salary], $voucherIds);
        $this->assertNotContains($capitalOut, $voucherIds);

        // D12.15: lợi nhuận theo ngày.
        $this->assertSame('day', $finance['profit_series']['granularity']);
        $series = array_column($finance['profit_series']['series'], null, 'key');
        $this->assertCount(15, $series);
        $this->assertSame(['revenue' => 60000, 'cogs' => 5000, 'expenses' => 2000, 'gross_profit' => 55000, 'operating_profit' => 53000], array_intersect_key($series['2026-11-15'], array_flip(['revenue', 'cogs', 'expenses', 'gross_profit', 'operating_profit'])));
        $this->assertSame(-30000, $series['2026-11-10']['operating_profit']);
        $this->assertSame(0, $series['2026-11-01']['gross_profit']);

        // D12.17: xếp theo tổng lãi gộp (A 55.000 > B 39.950 > C 5.000) dù C có biên 100 %.
        $top = $finance['top_profit_products'];
        $this->assertSame([$a, $b, $c], array_column($top, 'product_id'));
        $this->assertSame([55000, 39950, 5000], array_column($top, 'gross_profit'));
        $this->assertSame([9166, 7990, 10000], array_column($top, 'margin_bp'));

        $html = $this->actingAs($owner)->get('/mgmt/d12')->assertOk();
        $html->assertSee('86,91 %')->assertSee('Ước tính: 1 dòng món chưa có dữ liệu tiêu hao kho')->assertSee('Chi phí mặt bằng');
        $html->assertSee(route('d08.vouchers.show', $rent), false);

        $this->actingAs($this->staff('accountant'))->getJson('/mgmt/d12')->assertOk()->assertJsonPath('data.finance.cogs', 15050);
    }

    public function test_cash_balances_and_debts_read_from_d09_and_d10(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $a = $this->product('Cà phê sữa', 30000);
        $order = $this->order([[$a, 2, 30000]], ['completed_at' => '2026-11-15 09:00:00', 'deposit_amount' => 20000]);
        $this->payment($order['id'], $owner->id, 'cash', 40000, '2026-11-15 09:00:00');
        $this->cashBook('cash', 'in', 1000000, 'capital_in', '2026-11-01 08:00:00');
        $this->cashBook('cash', 'out', 200000, 'internal_transfer', '2026-11-05 08:00:00');
        $this->cashBook('bank', 'in', 200000, 'internal_transfer', '2026-11-05 08:00:00');
        DB::table('business_debts')->insert([
            ['kind' => 'receivable', 'party_name' => 'Công ty A', 'amount' => 200000, 'paid_amount' => 0, 'due_on' => '2026-11-01', 'status' => 'open', 'note' => 'HĐ 01', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
            ['kind' => 'payable', 'party_name' => 'Thợ sửa máy', 'amount' => 100000, 'paid_amount' => 0, 'due_on' => '2026-12-30', 'status' => 'open', 'note' => 'HĐ 02', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $data = $this->dashboard($owner);
        $funds = array_column($data['finance']['balances']['funds'], 'balance', 'code');
        $this->assertSame(840000, $funds['cash']);
        $this->assertSame(200000, $funds['bank']);
        $this->assertSame(1040000, $data['finance']['balances']['total']);
        // Cọc đặt bàn và góp vốn / chuyển quỹ không làm sai doanh thu.
        $this->assertSame(60000, $data['kpis']['net_revenue']);

        $this->assertSame(['receivable_total' => 200000, 'payable_total' => 100000, 'overdue_total' => 200000, 'overdue_count' => 1], $data['finance']['debts']);
        $this->assertContains('overdue_debts', array_column($data['anomalies'], 'type'));
        $this->assertNotContains('overdue_debts', array_column($this->dashboard($this->staff('manager'))['anomalies'], 'type'));
    }

    public function test_d12_22_to_d12_25_tables_orders_staff_and_stock_alerts_now(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $manager = $this->staff('manager');
        $cashier = $this->staff('cashier');
        $barista = $this->staff('barista');
        $waiter = $this->staff('waiter');
        $a = $this->product('Cà phê sữa', 30000);

        $this->cafeTable('Bàn 1');
        $serving = $this->cafeTable('Bàn 2');
        $this->cafeTable('Bàn 3', ['locked_at' => now(), 'lock_reason' => 'Hỏng ghế']);
        $this->cafeTable('Bàn 4', ['active' => false]);
        $this->cafeTable('Bàn demo', ['is_demo' => true]);
        $session = $this->tableSession($serving, 2, true);
        $dineIn = $this->order([[$a, 1, 30000, 'preparing']], ['status' => 'open', 'channel' => 'dine_in', 'table_session_id' => $session, 'completed_at' => null, 'created_at' => '2026-11-15 14:00:00']);
        $takeaway = (int) DB::table('orders')->insertGetId([
            'channel' => 'takeaway', 'source' => 'pos', 'status' => 'open', 'is_demo' => false, 'discount_amount' => 0, 'pickup_number' => 7,
            'pickup_date' => '2026-11-15', 'created_at' => '2026-11-15 14:30:00', 'updated_at' => '2026-11-15 14:30:00',
        ]);
        DB::table('order_batches')->insert(['order_id' => $takeaway, 'request_key' => (string) Str::uuid(), 'receipt_token' => (string) Str::uuid(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->order([[$a, 3, 30000, 'pending']], ['status' => 'open', 'is_demo' => true, 'completed_at' => null]);

        DB::table('attendance_records')->insert([
            ['user_id' => $barista->id, 'work_date' => '2026-11-15', 'check_in_at' => '2026-11-15 07:00:00', 'check_out_at' => null, 'status' => 'open', 'created_by' => $barista->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $cashier->id, 'work_date' => '2026-11-15', 'check_in_at' => '2026-11-15 06:55:00', 'check_out_at' => null, 'status' => 'late', 'created_by' => $cashier->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $waiter->id, 'work_date' => '2026-11-15', 'check_in_at' => '2026-11-15 06:00:00', 'check_out_at' => '2026-11-15 12:00:00', 'status' => 'present', 'created_by' => $waiter->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('cash_shifts')->insert([
            'opened_by' => $cashier->id, 'opened_at' => '2026-11-15 07:00:00', 'opening_cash' => 500000, 'status' => 'open',
            'register_name' => 'Két chính', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $warehouse = (int) DB::table('warehouses')->value('id');
        $low = $this->ingredient('Sữa tươi', ['unit' => 'ml', 'stock_milli' => 1000000, 'low_stock_milli' => 5000000, 'avg_cost' => '30.0000']);
        $this->ingredient('Đường', ['stock_milli' => 9000000, 'low_stock_milli' => 1000000]);
        $lotIngredient = $this->ingredient('Kem tươi', ['unit' => 'ml', 'stock_milli' => 3000000, 'avg_cost' => '100.0000']);
        DB::table('stock_lots')->insert([
            ['ingredient_id' => $low, 'warehouse_id' => $warehouse, 'code' => 'SUA-01', 'expires_on' => null, 'quantity_milli' => 1000000, 'created_at' => now(), 'updated_at' => now()],
            ['ingredient_id' => $lotIngredient, 'warehouse_id' => $warehouse, 'code' => 'KEM-HET', 'expires_on' => '2026-11-10', 'quantity_milli' => 1000000, 'created_at' => now(), 'updated_at' => now()],
            ['ingredient_id' => $lotIngredient, 'warehouse_id' => $warehouse, 'code' => 'KEM-SAP', 'expires_on' => '2026-11-18', 'quantity_milli' => 2000000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $live = $this->actingAs($manager)->getJson('/mgmt/d12/live')->assertOk()->json('data');

        $this->assertSame(4, $live['tables']['total']);
        $this->assertSame(1, $live['tables']['counts']['free']);
        $this->assertSame(1, $live['tables']['counts']['serving']);
        $this->assertSame(1, $live['tables']['counts']['locked']);
        $this->assertSame(1, $live['tables']['counts']['inactive']);

        $this->assertSame(2, $live['orders']['total']);
        $this->assertSame(['Chờ xác nhận' => 1, 'Đang phục vụ' => 1], collect($live['orders']['by_status'])->sortKeys()->all());
        $this->assertSame(1, $live['orders']['kitchen']['preparing']);
        $this->assertSame(route('staff.orders.show', $takeaway), $live['orders']['recent'][0]['url']);
        $this->actingAs($manager)->get($live['orders']['recent'][0]['url'])->assertOk();
        $ownerLive = $this->actingAs($this->staff('owner'))->getJson('/mgmt/d12/live')->assertOk()->json('data');
        $this->assertSame(route('staff.orders.show', $takeaway), $ownerLive['orders']['recent'][0]['url']);
        $this->assertSame('Mang đi #7', $live['orders']['recent'][0]['label']);
        $this->assertContains($dineIn['id'], array_column($live['orders']['recent'], 'id'));

        $people = array_column($live['staff']['people'], 'sources', 'name');
        $this->assertSame(2, $live['staff']['count']);
        $this->assertSame(['Chấm công'], $people[$barista->name]);
        $this->assertSame(['Chấm công', 'Ca bán (Két chính)'], $people[$cashier->name]);
        $this->assertArrayNotHasKey($waiter->name, $people);

        $stock = $live['stock_alerts'];
        $this->assertSame(['Sữa tươi'], array_column($stock['low'], 'ingredient'));
        $this->assertSame('KEM-HET', $stock['expired'][0]['lot_code']);
        $this->assertSame('KEM-SAP', $stock['expiring'][0]['lot_code']);
        $this->assertArrayNotHasKey('value', $stock['expiring'][0]);

        $ownerStock = $this->actingAs($owner)->getJson('/mgmt/d12/live')->json('data.stock_alerts');
        $this->assertSame(200000, $ownerStock['expiring'][0]['value']);

        $this->actingAs($manager)->get('/mgmt/d12')->assertOk()
            ->assertSee('Mang đi #7')->assertSee('Ca bán (Két chính)')->assertSee('Dưới ngưỡng: Sữa tươi')->assertSee('KEM-HET');
    }

    public function test_d12_26_quantitative_anomaly_alerts(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $cashier = $this->staff('cashier');
        $a = $this->product('Cà phê sữa', 30000);

        DB::table('cash_shifts')->insert([
            ['opened_by' => $cashier->id, 'opened_at' => '2026-11-14 07:00:00', 'opening_cash' => 0, 'closed_by' => $cashier->id, 'closed_at' => '2026-11-14 22:00:00',
                'expected_cash' => 500000, 'counted_cash' => 490000, 'difference' => -10000, 'close_note' => 'Thối nhầm', 'status' => 'closed', 'register_name' => 'Két chính', 'created_at' => now(), 'updated_at' => now()],
            ['opened_by' => $cashier->id, 'opened_at' => '2026-11-13 07:00:00', 'opening_cash' => 0, 'closed_by' => $cashier->id, 'closed_at' => '2026-11-13 22:00:00',
                'expected_cash' => 500000, 'counted_cash' => 500000, 'difference' => 0, 'close_note' => null, 'status' => 'closed', 'register_name' => 'Két chính', 'created_at' => now(), 'updated_at' => now()],
            ['opened_by' => $cashier->id, 'opened_at' => '2026-11-14 19:00:00', 'opening_cash' => 0, 'closed_by' => null, 'closed_at' => null,
                'expected_cash' => null, 'counted_cash' => null, 'difference' => null, 'close_note' => null, 'status' => 'open', 'register_name' => 'Két 2', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $order = $this->order([[$a, 2, 30000], [$a, 3, 30000, 'cancelled']], ['completed_at' => '2026-11-15 09:00:00']);
        foreach ([1, 2, 3] as $i) {
            $this->refund($order['id'], $owner->id, 1000, 1000, 'cash', '2026-11-15 1'.$i.':00:00');
        }

        $types = array_column($this->dashboard($this->staff('manager'))['anomalies'], null, 'type');
        $this->assertSame('Ca #1 lệch két thiếu 10.000 ₫', $types['cash_mismatch']['title']);
        $this->assertSame(route('b06.show', 1), $types['cash_mismatch']['url']);
        $this->assertStringContainsString('Thối nhầm', $types['cash_mismatch']['detail']);
        $this->assertSame('Ca #3 đã mở 20 giờ chưa chốt', $types['shift_overdue']['title']);
        $this->assertSame('Hủy món nhiều: 3 món (60,00 %)', $types['cancellations']['title']);
        $this->assertSame('Hoàn tiền nhiều: 3 phiếu, 3.000 ₫', $types['refunds']['title']);
        $this->assertCount(1, array_filter($this->dashboard($owner)['anomalies'], fn (array $a): bool => $a['type'] === 'cash_mismatch'));

        // Ngoài kỳ lọc: không cảnh báo hủy/hoàn/lệch két.
        $past = array_column($this->dashboard($owner, ['period' => 'last_month'])['anomalies'], 'type');
        $this->assertNotContains('cash_mismatch', $past);
        $this->assertNotContains('cancellations', $past);
        $this->assertNotContains('refunds', $past);
    }

    public function test_d12_debts_query_count_is_constant_regardless_of_supplier_count(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $warehouse = (int) DB::table('warehouses')->value('id');
        $ingredient = $this->ingredient('Cà phê hạt');
        $supplierService = app(\App\Domains\Operations\Services\C05_Supplier\SupplierDebtService::class);
        $financeService = app(DashboardFinanceService::class);

        $seedSupplier = function (int $index) use ($owner, $warehouse, $ingredient): int {
            $sid = (int) DB::table('suppliers')->insertGetId([
                'code' => sprintf('NCC-Q%02d', $index),
                'name' => 'Nhà cung cấp '.$index,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $docId = (int) DB::table('stock_documents')->insertGetId([
                'warehouse_id' => $warehouse,
                'supplier_id' => $sid,
                'user_id' => $owner->id,
                'kind' => 'receipt',
                'status' => 'posted',
                'reason' => 'Nhập thử '.$index,
                'request_key' => (string) Str::uuid(),
                'posted_at' => now()->subDays(10)->toDateTimeString(),
                'created_at' => now()->subDays(10)->toDateTimeString(),
                'updated_at' => now()->subDays(10)->toDateTimeString(),
            ]);
            DB::table('stock_document_lines')->insert([
                'stock_document_id' => $docId,
                'ingredient_id' => $ingredient,
                'quantity_milli' => 1000,
                'total_cost' => 100000 + $index * 1000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('supplier_payments')->insert([
                'supplier_id' => $sid,
                'amount' => 20000,
                'method' => 'transfer',
                'direction' => 'out',
                'reference' => 'UNC-'.$index,
                'request_key' => (string) Str::uuid(),
                'user_id' => $owner->id,
                'created_at' => now()->subDays(5)->toDateTimeString(),
                'updated_at' => now()->subDays(5)->toDateTimeString(),
            ]);

            return $sid;
        };

        $measureQueries = function (callable $fn): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = $fn();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$count, $result];
        };

        $ids = [$seedSupplier(1)];
        // Warm up static settings cache so both measurements compare steady-state queries.
        $financeService->debts();
        [$dueCountOne, $dueOne] = $measureQueries(fn () => $supplierService->dueSchedule());
        [$debtCountOne, $debtOne] = $measureQueries(fn () => $financeService->debts());

        for ($i = 2; $i <= 12; $i++) {
            $ids[] = $seedSupplier($i);
        }

        [$dueCountMany, $dueMany] = $measureQueries(fn () => $supplierService->dueSchedule());
        [$debtCountMany, $debtMany] = $measureQueries(fn () => $financeService->debts());

        $this->assertSame($dueCountOne, $dueCountMany);
        $this->assertLessThanOrEqual(5, $dueCountMany);
        $this->assertSame($debtCountOne, $debtCountMany);
        $this->assertLessThanOrEqual(7, $debtCountMany);

        // Totals must match the sum of individual balance($sid) calls exactly.
        $expectedPayable = 0;
        foreach ($ids as $sid) {
            $expectedPayable += $supplierService->balance($sid)['balance'];
        }
        $this->assertSame(81000, $dueOne['total_payable']);
        $this->assertSame(81000, $debtOne['payable_total']);
        $this->assertSame($expectedPayable, $dueMany['total_payable']);
        $this->assertSame($expectedPayable, $debtMany['payable_total']);
        $this->assertSame(12, $debtMany['overdue_count']);
    }
}
