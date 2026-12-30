<?php

namespace Tests\Feature\D12;

use App\Domains\Shared\MoneyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\D13\D13ReportTestHelpers;
use Tests\TestCase;

class D12MatchesOrdersPageTest extends TestCase
{
    use D13ReportTestHelpers;
    use RefreshDatabase;

    public function test_an_order_opened_yesterday_and_finished_today_counts_today_on_both_pages(): void
    {
        $this->travelTo('2026-10-11 22:00:00');
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId);
        $coffee = $this->createProduct('Cà phê đen', 25000, $this->createCategory('Cà phê'), 'Cà phê');

        foreach ([['2026-10-10 20:26:00', '2026-10-11 17:13:00', 1], ['2026-10-11 19:52:00', '2026-10-11 21:05:00', 2]] as [$openedAt, $completedAt, $quantity]) {
            $order = $this->createCompletedOrder([
                ['product_id' => $coffee, 'name' => 'Cà phê đen', 'unit_price' => 25000, 'quantity' => $quantity, 'cogs_amount' => 5000],
            ], ['branch_id' => $branchId, 'created_at' => $openedAt, 'completed_at' => $completedAt]);
            $this->addPayment($order['order_id'], $owner->id, 'cash', 25000 * $quantity, $completedAt);
        }

        $this->actingAs($owner, 'web')->get('/staff/orders?date=2026-10-11')->assertOk()
            ->assertViewHas('totals', fn (array $totals): bool => $totals['count'] === 2 && $totals['collected'] === 75000 && (int) $totals['cups'] === 3)
            ->assertSee('Mở từ 10/10, xong 17:13')->assertSee('gồm 1 đơn mở từ hôm trước');
        $this->actingAs($owner, 'web')->get('/staff/orders?date=2026-10-10')->assertOk()
            ->assertViewHas('totals', fn (array $totals): bool => $totals['count'] === 0 && $totals['collected'] === 0);
        $this->actingAs($owner, 'web')->get('/mgmt/d12?period=today')->assertOk()
            ->assertSeeInOrder(['Doanh thu thuần trong kỳ', MoneyService::formatVnd(75000), 'Thực thu trong kỳ', 'Khớp với doanh thu thuần', MoneyService::formatVnd(75000)]);
    }
}
