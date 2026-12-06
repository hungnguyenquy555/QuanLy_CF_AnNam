<?php

namespace Tests\Feature\D12;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class D12SalesKpiTest extends TestCase
{
    use D12DashboardTestHelpers;
    use RefreshDatabase;

    /** @var array<string, int> */
    private array $products = [];

    private User $owner;

    /**
     * Bộ dữ liệu chuẩn (đóng băng 15/11/2026 15:00):
     * - Đơn 1 hôm nay 09:00 mang đi: A×2 + B×1 = 110.000, giảm 10.000; hoàn món B 50.000 lúc 11:00 (giảm doanh thu).
     * - Đơn 2 hôm nay 10:30 tại bàn (3 khách): A×1 = 30.000 + dòng B đã hủy; cọc đặt bàn 50.000; hoàn trả thừa 5.000.
     * - Đơn 3 ngày 03/11 giao hàng: B×2 = 100.000, phí giao 15.000.
     * - Đơn demo, đơn hủy, đơn đang mở, đơn kỳ trước (20/10: A×2 = 60.000), góp vốn, chuyển quỹ.
     */
    private function seedSales(): void
    {
        $this->freeze();
        $this->owner = $this->staff('owner');
        $this->products = [
            'A' => $this->product('Cà phê sữa', 30000),
            'B' => $this->product('Trà đào', 50000),
            'C' => $this->product('Bánh mì', 20000),
            'D' => $this->product('Món ngưng bán', 25000, ['available' => false]),
            'E' => $this->product('Món đã khai tử', 25000, ['discontinued_at' => '2026-10-01 00:00:00']),
            'F' => $this->product('Món mới tháng sau', 25000, ['created_at' => '2026-11-20 00:00:00']),
            'X' => $this->product('Món demo', 10000, ['is_demo' => true]),
        ];
        $p = $this->products;

        $order1 = $this->order([[$p['A'], 2, 30000], [$p['B'], 1, 50000]], ['completed_at' => '2026-11-15 09:00:00', 'discount_amount' => 10000]);
        $this->payment($order1['id'], $this->owner->id, 'cash', 100000, '2026-11-15 09:00:00');
        $this->refund($order1['id'], $this->owner->id, 50000, 50000, 'cash', '2026-11-15 11:00:00', $order1['items'][1]);

        $tableId = $this->cafeTable('Bàn 1');
        $session = $this->tableSession($tableId, 3);
        $order2 = $this->order([[$p['A'], 1, 30000], [$p['B'], 1, 50000, 'cancelled']], [
            'channel' => 'dine_in', 'table_session_id' => $session, 'completed_at' => '2026-11-15 10:30:00', 'deposit_amount' => 50000,
        ]);
        $this->payment($order2['id'], $this->owner->id, 'transfer', 35000, '2026-11-15 10:30:00');
        $this->refund($order2['id'], $this->owner->id, 5000, 0, 'transfer', '2026-11-15 10:35:00');

        $order3 = $this->order([[$p['B'], 2, 50000]], ['channel' => 'delivery', 'completed_at' => '2026-11-03 14:00:00', 'delivery_fee' => 15000]);
        $this->payment($order3['id'], $this->owner->id, 'transfer', 100000, '2026-11-03 14:00:00');

        $demo = $this->order([[$p['A'], 5, 30000]], ['completed_at' => '2026-11-15 12:00:00', 'is_demo' => true]);
        $this->payment($demo['id'], $this->owner->id, 'cash', 150000, '2026-11-15 12:00:00');

        $this->order([[$p['A'], 1, 30000, 'cancelled']], ['status' => 'cancelled', 'completed_at' => null, 'created_at' => '2026-11-15 08:00:00', 'updated_at' => '2026-11-15 08:10:00']);
        $this->order([[$p['C'], 1, 20000, 'pending']], ['status' => 'open', 'completed_at' => null, 'created_at' => '2026-11-15 14:30:00']);
        $this->order([[$p['A'], 2, 30000]], ['completed_at' => '2026-10-20 10:00:00']);

        // Góp vốn và chuyển quỹ không phải doanh thu.
        $this->voucher('in', 'capital_in', 5000000, '2026-11-02');
        $this->cashBook('cash', 'in', 5000000, 'capital_in', '2026-11-02 09:00:00');
        $this->cashBook('cash', 'out', 1000000, 'internal_transfer', '2026-11-05 09:00:00');
        $this->cashBook('bank', 'in', 1000000, 'internal_transfer', '2026-11-05 09:00:00');
    }

    public function test_d12_01_02_03_04_05_06_revenue_orders_items_guests_and_average(): void
    {
        $this->seedSales();
        $data = $this->dashboard($this->staff('manager'));

        $this->assertSame(['net_revenue' => 80000, 'orders' => 2], $data['today']);
        $this->assertSame(['net_revenue' => 180000, 'orders' => 3], $data['month']);
        $this->assertSame('2026-11-01', $data['filters']['from']);
        $this->assertSame('2026-11-15', $data['filters']['to']);

        $k = $data['kpis'];
        $this->assertSame(240000, $k['gross']);
        $this->assertSame(10000, $k['discounts']);
        $this->assertSame(50000, $k['revenue_refunds']);
        $this->assertSame(180000, $k['net_revenue']);
        $this->assertSame(3, $k['completed_orders']);
        $this->assertSame(60000, $k['average_order_value']);
        $this->assertSame(5, $k['items_sold']);
        $this->assertSame(1, $k['items_returned']);
        $this->assertSame(3, $k['guests']);
        $this->assertSame(1, $k['guests_recorded_orders']);
        $this->assertSame(['completed' => 3, 'processing' => 1, 'cancelled' => 1], $data['orders_by_status']);

        $this->actingAs($this->owner)->get('/mgmt/d12')->assertOk()
            ->assertSee('180.000 ₫')->assertSee('Ghi nhận trên 1/3 đơn')->assertSee('Đã trừ 1 món hoàn');
    }

    public function test_d12_12_comparison_with_previous_period_and_zero_base(): void
    {
        $this->seedSales();
        $owner = $this->owner;

        $month = $this->dashboard($owner);
        $this->assertSame('2026-10-17', $month['comparison']['previous_from']);
        $this->assertSame('2026-10-31', $month['comparison']['previous_to']);
        $this->assertSame(60000, $month['comparison']['previous_net_revenue']);
        $this->assertSame(120000, $month['comparison']['difference']);
        $this->assertSame(20000, $month['comparison']['change_bp']);
        $this->actingAs($owner)->get('/mgmt/d12')->assertSee('+200,00 %');

        $today = $this->dashboard($owner, ['period' => 'today']);
        $this->assertSame(0, $today['comparison']['previous_net_revenue']);
        $this->assertNull($today['comparison']['change_bp']);
        $this->actingAs($owner)->get('/mgmt/d12?period=today')->assertSee('không có doanh thu để so sánh');
    }

    public function test_d12_13_revenue_series_fills_empty_buckets_by_hour_day_and_month(): void
    {
        $this->seedSales();

        $days = $this->dashboard($this->owner)['revenue_series'];
        $this->assertSame('day', $this->dashboard($this->owner)['filters']['granularity']);
        $this->assertCount(15, $days);
        $byKey = array_column($days, 'revenue', 'key');
        $this->assertSame(100000, $byKey['2026-11-03']);
        $this->assertSame(80000, $byKey['2026-11-15']);
        $this->assertSame(0, $byKey['2026-11-14']);
        $this->assertSame(180000, array_sum($byKey));

        $hours = $this->dashboard($this->owner, ['period' => 'today']);
        $this->assertSame('hour', $hours['filters']['granularity']);
        $this->assertCount(24, $hours['revenue_series']);
        $byHour = array_column($hours['revenue_series'], 'revenue', 'key');
        $this->assertSame(100000, $byHour['09']);
        $this->assertSame(30000, $byHour['10']);
        $this->assertSame(-50000, $byHour['11']);
        $this->assertSame(0, $byHour['03']);

        $months = $this->dashboard($this->owner, ['from' => '2026-01-01', 'to' => '2026-11-15']);
        $this->assertSame('month', $months['filters']['granularity']);
        $this->assertCount(11, $months['revenue_series']);
        $byMonth = array_column($months['revenue_series'], 'revenue', 'key');
        $this->assertSame(0, $byMonth['2026-01']);
        $this->assertSame(60000, $byMonth['2026-10']);
        $this->assertSame(180000, $byMonth['2026-11']);
    }

    public function test_d12_16_18_top_and_slow_products(): void
    {
        $this->seedSales();
        $p = $this->products;

        $byQuantity = $this->dashboard($this->owner)['top_products'];
        $this->assertSame([$p['A'], $p['B']], array_column($byQuantity, 'product_id'));
        $this->assertSame([3, 2], array_column($byQuantity, 'quantity'));
        // Giảm giá 10.000 của đơn 1 chia theo dòng (OrderLedger::allocateDiscount): A chịu 5.455, B chịu 4.545.
        $this->assertSame([84545, 145455], array_column($byQuantity, 'revenue'));

        $byRevenue = $this->dashboard($this->owner, ['product_sort' => 'revenue'])['top_products'];
        $this->assertSame([$p['B'], $p['A']], array_column($byRevenue, 'product_id'));

        $slow = $this->dashboard($this->owner)['slow_products'];
        $this->assertSame([$p['C'], $p['B'], $p['A']], array_column($slow, 'product_id'));
        $this->assertSame(0, $slow[0]['quantity']);
        foreach (['D', 'E', 'F', 'X'] as $hidden) {
            $this->assertNotContains($p[$hidden], array_column($slow, 'product_id'));
        }
    }

    public function test_d12_19_20_21_busy_hours_payment_methods_and_channels(): void
    {
        $this->seedSales();
        $data = $this->dashboard($this->owner);

        $hours = array_column($data['busy_hours'], null, 'hour');
        $this->assertSame(1, $hours[9]['orders']);
        $this->assertSame(1, $hours[10]['orders']);
        $this->assertSame(3, $hours[10]['guests']);
        $this->assertSame(1, $hours[14]['orders']);
        $this->assertSame(3, array_sum(array_column($data['busy_hours'], 'orders')));

        $methods = array_column($data['payment_methods'], null, 'method');
        $this->assertSame(['method' => 'cash', 'label' => 'Tiền mặt', 'collected' => 100000, 'refunded' => 50000, 'net' => 50000], $methods['cash']);
        $this->assertSame(['method' => 'transfer', 'label' => 'Chuyển khoản', 'collected' => 135000, 'refunded' => 5000, 'net' => 130000], $methods['transfer']);
        $this->assertArrayNotHasKey('card', $methods);

        $channels = array_column($data['channels'], null, 'channel');
        $this->assertSame(1, $channels['takeaway']['orders']);
        $this->assertSame(50000, $channels['takeaway']['revenue']);
        $this->assertSame(30000, $channels['dine_in']['revenue']);
        $this->assertSame(100000, $channels['delivery']['revenue']);
        $this->assertSame($data['kpis']['net_revenue'], array_sum(array_column($data['channels'], 'revenue')));
    }

    public function test_d12_27_filters_by_period_channel_branch_with_validation(): void
    {
        $this->seedSales();

        $delivery = $this->dashboard($this->owner, ['channel' => 'delivery']);
        $this->assertSame(100000, $delivery['kpis']['net_revenue']);
        $this->assertSame(1, $delivery['kpis']['completed_orders']);
        $this->assertSame(['completed' => 1, 'processing' => 0, 'cancelled' => 0], $delivery['orders_by_status']);

        $lastMonth = $this->dashboard($this->owner, ['period' => 'last_month']);
        $this->assertSame('2026-10-01', $lastMonth['filters']['from']);
        $this->assertSame('2026-10-31', $lastMonth['filters']['to']);
        $this->assertSame(60000, $lastMonth['kpis']['net_revenue']);
        $this->assertFalse($lastMonth['provisional']);

        $custom = $this->dashboard($this->owner, ['from' => '2026-11-03', 'to' => '2026-11-03']);
        $this->assertSame(100000, $custom['kpis']['net_revenue']);

        $this->actingAs($this->owner)->getJson('/mgmt/d12?from=2026-11-10&to=2026-11-01')->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.');
        $this->actingAs($this->owner)->getJson('/mgmt/d12?from=2024-01-01&to=2026-11-15')->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'Khoảng thời gian tối đa 366 ngày.');
        $this->actingAs($this->owner)->getJson('/mgmt/d12?channel=grab')->assertStatus(422)
            ->assertJsonPath('errors.channel.0', 'Kênh bán hàng không hợp lệ.');
        $this->actingAs($this->owner)->getJson('/mgmt/d12?branch_id=999')->assertStatus(422)
            ->assertJsonPath('errors.branch_id.0', 'Cơ sở không tồn tại.');
        $this->actingAs($this->owner)->getJson('/mgmt/d12?from=15-11-2026')->assertStatus(422)
            ->assertJsonPath('errors.from.0', 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.');

        // Cơ sở thứ hai: chủ quán lọc được (chưa có đơn), quản lý cơ sở chính bị chặn 403.
        $second = (int) DB::table('branches')->insertGetId([
            'name' => 'Cơ sở 2', 'code' => 'CS2', 'timezone' => 'Asia/Ho_Chi_Minh', 'active' => true, 'is_default' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(0, $this->dashboard($this->owner, ['branch_id' => $second])['kpis']['net_revenue']);
        $this->assertSame(180000, $this->dashboard($this->owner, ['branch_id' => $this->branchId()])['kpis']['net_revenue']);
        $manager = $this->staff('manager');
        $this->actingAs($manager)->getJson('/mgmt/d12?branch_id='.$second)->assertForbidden();
        $this->assertSame($this->branchId(), $this->dashboard($manager)['filters']['branch_id']);
        $this->actingAs($this->owner)->get('/mgmt/d12')->assertSee('Cơ sở 2');
    }
}
