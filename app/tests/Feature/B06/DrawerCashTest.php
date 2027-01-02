<?php

namespace Tests\Feature\B06;

use App\Domains\Management\Services\D07_Payroll\PayrollService;
use App\Domains\Management\Services\D08_ExpenseIncome\FinanceCategoryService;
use App\Domains\Management\Services\D08_ExpenseIncome\VoucherService;
use App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService;
use App\Domains\Management\Services\D09_Cashbook\FundTransferService;
use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Models\User;
use App\Support\CashDrawer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * BR-04: tiền mặt ghi ở Thu chi, Bảng lương, Sổ quỹ đều đi qua két của ca đang mở, và Sổ quỹ chỉ tính một lần.
 */
class DrawerCashTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->owner);
        $this->slip('in', 500_000, 'nguon', now()->subDays(3)->toDateString());
        $this->openDrawer(500_000);
    }

    public function test_e2e_35_cash_slip_bank_deposit_and_salary_all_leave_the_drawer_and_the_shift_closes_even(): void
    {
        $fund = $this->fund('cash');

        $this->slip('out', 100_000, 'phieu');
        $this->transfer('cash', 'bank', 200_000, 'nop');
        $this->paySalary(50_000, 'cash', 'luong');
        $this->paySalary(50_000, 'cash', 'luong');

        $this->assertSame(150_000, $this->drawer());
        $this->assertSame($fund - 350_000, $this->fund('cash'));
        $this->assertSame(3, DB::table('cash_movements')->count());
        $this->assertStringNotContainsString($this->owner->name, (string) DB::table('cash_movements')->orderByDesc('id')->value('reason'));

        $shift = CashDrawer::current();
        app(CashShiftService::class)->close((int) $shift->id, ['counted_cash' => 150_000, 'denominations' => [], 'difference_reason' => null, 'note' => null], (int) $this->owner->id, 'chot');
        $this->assertSame(0, (int) DB::table('cash_shifts')->where('id', $shift->id)->value('difference'));
    }

    public function test_money_paid_by_transfer_or_before_the_shift_opened_stays_out_of_the_drawer(): void
    {
        $this->paySalary(50_000, 'transfer', 'luong');
        $this->slip('out', 100_000, 'phieu-cu', now()->subDay()->toDateString());

        $this->assertSame(500_000, $this->drawer());
        $this->assertSame(0, DB::table('cash_movements')->count());
    }

    public function test_cash_slip_waiting_for_approval_moves_the_drawer_only_when_it_is_posted(): void
    {
        $slip = app(VoucherService::class)->createVoucher($this->slipData('out', 80_000, now()->toDateString(), 'submit'), null, $this->owner, 'cho-duyet');
        $this->assertSame(500_000, $this->drawer());

        app(VoucherService::class)->postVoucher((int) $slip->id, $this->owner, 'duyet');
        app(VoucherService::class)->postVoucher((int) $slip->id, $this->owner, 'duyet-lai');
        $this->assertSame(420_000, $this->drawer());
    }

    public function test_reversing_a_cash_slip_or_a_transfer_puts_the_drawer_and_the_fund_back(): void
    {
        $fund = $this->fund('cash');
        $slip = $this->slip('out', 100_000, 'phieu');
        $this->transfer('cash', 'bank', 200_000, 'nop');
        $this->assertSame(200_000, $this->drawer());

        app(VoucherService::class)->reverseVoucher((int) $slip->id, ['mode' => 'reverse', 'reason' => 'Ghi nhầm'], $this->owner, 'dao-phieu');
        app(FundTransferService::class)->reverse((int) DB::table('fund_transfers')->max('id'), 'Ghi nhầm', (int) $this->owner->id, 'dao-nop');

        $this->assertSame(500_000, $this->drawer());
        $this->assertSame($fund, $this->fund('cash'));
    }

    public function test_cash_taken_from_the_bank_enters_the_drawer_and_too_large_a_payment_is_refused(): void
    {
        $this->transfer('cash', 'bank', 300_000, 'nop');
        $this->transfer('bank', 'cash', 100_000, 'rut');
        $this->assertSame(300_000, $this->drawer());

        $slips = DB::table('finance_vouchers')->count();
        try {
            $this->slip('out', 400_000, 'qua-tay');
            $this->fail('Phải chặn khi két không đủ tiền.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertStringContainsString('Két đang có 300.000', $e->getMessage());
        }
        $this->assertSame($slips, DB::table('finance_vouchers')->count());
        $this->assertSame(300_000, $this->drawer());
    }

    private function slip(string $direction, int $amount, string $key, ?string $date = null): object
    {
        return app(VoucherService::class)->createVoucher($this->slipData($direction, $amount, $date ?? now()->toDateString(), 'post'), null, $this->owner, $key);
    }

    /** @return array<string, mixed> */
    private function slipData(string $direction, int $amount, string $date, string $action): array
    {
        app(FinanceCategoryService::class)->seedDefaults((int) $this->owner->id);
        $code = DB::table('finance_categories')->where('direction', $direction)->where('active', true)
            ->whereIn('nature', $direction === 'in' ? ['capital_in', 'owner_contribution', 'other_income'] : ['utilities', 'other_expense'])->value('code');

        return ['direction' => $direction, 'category_code' => $code, 'amount' => $amount, 'fund' => 'cash', 'description' => 'Khoản thử', 'action' => $action, 'occurred_at' => $date];
    }

    private function transfer(string $from, string $to, int $amount, string $key): void
    {
        foreach (['cash' => 'cash', 'bank' => 'bank'] as $code => $kind) {
            if (! DB::table('finance_accounts')->where('code', $code)->exists()) {
                DB::table('finance_accounts')->insert(['code' => $code, 'name' => $code === 'cash' ? 'Két' : 'Ngân hàng', 'kind' => $kind, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $ids = DB::table('finance_accounts')->pluck('id', 'code');
        app(FundTransferService::class)->transfer(['from_account_id' => $ids[$from], 'to_account_id' => $ids[$to], 'amount' => $amount], (int) $this->owner->id, $key);
    }

    private function paySalary(int $amount, string $method, string $key): void
    {
        $run = DB::table('payroll_runs')->value('id');
        if ($run === null) {
            $branch = (int) (DB::table('branches')->value('id') ?? DB::table('branches')->insertGetId(['name' => 'Chính', 'code' => 'MAIN', 'active' => true, 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]));
            $run = DB::table('payroll_runs')->insertGetId(['branch_id' => $branch, 'period' => now()->format('Y-m'), 'status' => 'approved', 'total_net' => 900_000, 'total_paid' => 0, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('payroll_items')->insert(['payroll_run_id' => $run, 'user_id' => $this->owner->id, 'net_amount' => 900_000, 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(PayrollService::class)->recordPayment((int) $run, (int) $this->owner->id, ['amount' => $amount, 'method' => $method], $key, (int) $this->owner->id);
    }

    private function openDrawer(int $opening): void
    {
        DB::table('cash_shifts')->insert(['opened_by' => $this->owner->id, 'opening_cash' => $opening, 'status' => 'open', 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function drawer(): int
    {
        return (int) CashDrawer::summary(CashDrawer::current())['expected'];
    }

    private function fund(string $code): int
    {
        return (int) (app(CashbookLedgerService::class)->balances()[$code] ?? 0);
    }
}
