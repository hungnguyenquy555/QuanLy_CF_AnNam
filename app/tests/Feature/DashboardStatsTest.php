<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DashboardStats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\D12\D12DashboardTestHelpers;
use Tests\TestCase;

class DashboardStatsTest extends TestCase
{
    use D12DashboardTestHelpers, RefreshDatabase;

    private function sale(string $completedAt, int $amount, string $method, string $name = 'Bạc xỉu', int $discount = 0, bool $demo = false): void
    {
        $productId = DB::table('products')->where('name', $name)->value('id')
            ?? DB::table('products')->insertGetId(['name' => $name, 'category' => 'Cà phê', 'price' => $amount, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId(['status' => 'completed', 'channel' => 'takeaway', 'is_demo' => $demo, 'discount_amount' => $discount, 'completed_at' => $completedAt, 'created_at' => $completedAt, 'updated_at' => $completedAt]);
        $batchId = DB::table('order_batches')->insertGetId(['order_id' => $orderId, 'status' => 'confirmed', 'receipt_token' => str()->random(40), 'request_key' => (string) str()->uuid(), 'created_at' => $completedAt, 'updated_at' => $completedAt]);
        DB::table('order_items')->insert(['order_batch_id' => $batchId, 'product_id' => $productId, 'name_snapshot' => $name, 'unit_price' => $amount, 'quantity' => 1, 'line_total' => $amount, 'status' => 'served', 'created_at' => $completedAt, 'updated_at' => $completedAt]);
        DB::table('payments')->insert(['order_id' => $orderId, 'user_id' => User::query()->value('id') ?? User::factory()->create(['role' => 'cashier'])->id, 'method' => $method, 'amount' => $amount - $discount, 'request_key' => (string) str()->uuid(), 'status' => 'succeeded', 'created_at' => $completedAt, 'updated_at' => $completedAt]);
    }

    public function test_overview_figures_follow_the_report_rules_and_skip_sample_tables(): void
    {
        $now = CarbonImmutable::parse('2026-12-04 15:00:00');
        $this->sale('2026-12-04 09:10:00', 40000, 'cash', 'Bạc xỉu', 5000);
        $this->sale('2026-12-04 09:40:00', 30000, 'transfer', 'Trà đào');
        $this->sale('2026-12-03 19:05:00', 50000, 'cash', 'Bạc xỉu');
        $this->sale('2026-12-04 10:00:00', 99000, 'cash', 'Món mẫu', 0, true);
        $this->sale('2026-11-01 10:00:00', 70000, 'cash');

        $stats = DashboardStats::build($now);

        $this->assertSame(['revenue' => 65000, 'orders' => 2], array_intersect_key($stats['today'], ['revenue' => 1, 'orders' => 1]));
        $this->assertSame(50000, $stats['yesterday']['revenue']);
        $this->assertSame(32500, $stats['average']);
        $this->assertCount(14, $stats['trend']);
        $this->assertSame(115000, $stats['trendTotal']);
        $this->assertSame('Bạc xỉu', $stats['top'][0]['name']);
        $this->assertSame(2, $stats['top'][0]['quantity']);
        $this->assertSame(2, $stats['hours'][9]);
        $this->assertSame(['cash' => 85000, 'transfer' => 30000], $stats['payments']);
        $this->assertSame(30, DashboardStats::change(65000, 50000));
        $this->assertNull(DashboardStats::change(10, 0));
    }

    public function test_net_profit_is_the_figure_of_the_report_and_leaves_out_money_that_is_not_a_cost(): void
    {
        $this->freeze();
        $owner = $this->staff('owner');
        $coffee = $this->product('Cà phê sữa', 30000);
        $beans = $this->ingredient('Cà phê hạt');
        $today = $this->order([[$coffee, 2, 30000]], ['completed_at' => '2026-11-15 09:00:00']);
        $this->consumption($beans, $today['items'][0], 20000, '200.0000', 'consume', '2026-11-15 08:50:00');
        $yesterday = $this->order([[$coffee, 1, 30000]], ['completed_at' => '2026-11-14 09:00:00']);
        $this->consumption($beans, $yesterday['items'][0], 45000, '200.0000', 'consume', '2026-11-14 08:50:00');
        $this->order([[$this->product('Nước suối', 5000), 1, 5000]], ['completed_at' => '2026-11-15 10:00:00']);
        DB::table('stock_movements')->insert([
            'ingredient_id' => $beans, 'type' => 'waste', 'change_milli' => -5000, 'unit_cost' => '200.0000',
            'reason' => 'Đổ vỡ', 'created_at' => '2026-11-15 12:00:00', 'updated_at' => '2026-11-15 12:00:00',
        ]);
        $this->voucher('out', 'rent', 10000, '2026-11-15');
        $this->voucher('out', 'supplier_debt', 40000, '2026-11-15');
        $this->voucher('out', 'capital_out', 90000, '2026-11-15');
        $this->voucher('in', 'other_income', 7000, '2026-11-15');
        $this->voucher('in', 'capital_in', 500000, '2026-11-15');

        $stats = DashboardStats::build();

        $this->assertSame(65000, $stats['today']['revenue']);
        $this->assertSame([4000, 1, 10000, 1000, 7000], [$stats['ingredientCost'], $stats['linesWithoutCost'], $stats['operatingExpenses'], $stats['waste'], $stats['otherIncome']]);
        $this->assertSame(57000, $stats['netProfitToday']);
        $report = $this->actingAs($owner)->getJson('/mgmt/d13?section=store_profit&period=today')->assertOk()->json('data.data');
        $this->assertSame($report['net_profit'], $stats['netProfitToday']);
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('57.000 ₫')
            ->assertSee('Đã trừ nguyên liệu 4k, chi phí 10k, hao hụt 1k, cộng thu khác 7k · 1 món chưa có giá vốn');
    }

    public function test_owner_overview_shows_charts_and_an_empty_state_without_sales(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('Đang diễn ra')->assertSee('Chưa có đơn hoàn tất trong 14 ngày qua.');
        $this->sale(now()->subHour()->toDateTimeString(), 45000, 'cash', 'Cà phê sữa');
        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee('Doanh thu 14 ngày gần nhất')->assertSee('Biểu đồ cột doanh thu theo ngày')->assertSee('Cà phê sữa');
        $this->actingAs($owner)->get('/admin/reports?from='.now()->subDays(6)->toDateString().'&to='.now()->toDateString())->assertOk()->assertSee('Doanh thu theo ngày');
    }
}
