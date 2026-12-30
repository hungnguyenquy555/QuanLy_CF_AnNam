<?php

namespace Tests\Feature\D13;

use App\Domains\Management\Services\D13_Report\ReportService;
use App\Domains\Shared\MoneyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class D13ReportPagesTest extends TestCase
{
    use D13ReportTestHelpers;
    use RefreshDatabase;

    private const RANGE = ['from' => '2026-10-01', 'to' => '2026-10-31'];

    public function test_every_report_opens_as_a_page_and_the_product_report_ends_with_its_total(): void
    {
        $branchId = $this->sellTwoDishes();
        $owner = $this->makeStaffUser('owner', $branchId);

        foreach (array_diff(array_keys(ReportService::SECTIONS), ['overview']) as $section) {
            $this->actingAs($owner, 'web')->get(route('d13.section', ['section' => $section] + self::RANGE))->assertOk()->assertSee('Bảng số liệu');
        }

        $this->actingAs($owner, 'web')->get(route('d13.section', ['section' => 'products'] + self::RANGE))
            ->assertSeeInOrder(['Bảng số liệu', 'Cà phê đen', MoneyService::formatVnd(70000), 'Cà phê sữa', MoneyService::formatVnd(40000), 'Tổng cộng', MoneyService::formatVnd(110000)]);
    }

    public function test_a_chart_with_more_columns_than_names_still_opens(): void
    {
        $this->blade('<x-column-chart :points="$points" :legend="$legend" :money="false"/>', [
            'points' => [['label' => '9h', 'values' => [5, 3, 2]]],
            'legend' => ['Số đơn', 'Số khách'],
        ])->assertSee('aria-label="9h, Số đơn: 5, Số khách: 3, 2"', false);
    }

    public function test_pages_a_manager_can_open_never_show_cost_or_profit(): void
    {
        $manager = $this->makeStaffUser('manager', $this->sellTwoDishes());

        foreach (array_diff(array_keys(ReportService::SECTIONS), ['overview'], ReportService::SENSITIVE_SECTIONS) as $section) {
            $this->actingAs($manager, 'web')->get(route('d13.section', ['section' => $section] + self::RANGE))
                ->assertOk()->assertDontSee('Giá vốn')->assertDontSee('Lợi nhuận');
        }

        $this->actingAs($manager, 'web')->get(route('d13.index', self::RANGE))
            ->assertOk()->assertDontSee('Giá vốn')->assertDontSee('Lợi nhuận')->assertDontSee('Quỹ cuối kỳ')->assertDontSee('Lương trong kỳ');
    }

    private function sellTwoDishes(): int
    {
        $branchId = $this->defaultBranchId();
        $categoryId = $this->createCategory('Cà phê');

        foreach ([['Cà phê đen', 35000, 2], ['Cà phê sữa', 40000, 1]] as [$name, $price, $quantity]) {
            $this->createCompletedOrder([
                ['product_id' => $this->createProduct($name, $price, $categoryId, 'Cà phê'), 'name' => $name, 'unit_price' => $price, 'quantity' => $quantity, 'cogs_amount' => 12000],
            ], ['branch_id' => $branchId, 'completed_at' => '2026-10-10 10:00:00']);
        }

        return $branchId;
    }
}
