<?php

namespace Tests\Feature\D10;

use App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService;
use App\Domains\Management\Services\D10_Debt\DebtService;
use App\Models\User;
use App\Support\CashDrawer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class D10DebtDrawerTest extends TestCase
{
    use D10DebtTestHelpers;
    use RefreshDatabase;

    public function test_cash_payment_of_a_payable_leaves_the_open_drawer_and_the_fund_once(): void
    {
        [$owner, $debt] = $this->debtWithDrawer('payable', 350_000, 500_000);
        $fund = $this->cashFund();

        $this->debts()->pay($debt, ['amount' => 200_000, 'method' => 'cash'], $owner, 'tra-1');
        $this->debts()->pay($debt, ['amount' => 200_000 - 50_000, 'method' => 'transfer'], $owner, 'tra-2');

        $this->assertSame(300_000, $this->drawer());
        $this->assertSame($fund - 200_000, $this->cashFund());
        $this->assertSame(1, DB::table('cash_movements')->count());
    }

    public function test_cash_collected_from_a_receivable_enters_the_open_drawer_and_the_fund_once(): void
    {
        [$owner, $debt] = $this->debtWithDrawer('receivable', 120_000, 500_000);
        $fund = $this->cashFund();

        $this->debts()->pay($debt, ['amount' => 120_000, 'method' => 'cash'], $owner, 'thu-1');
        $this->debts()->pay($debt, ['amount' => 120_000, 'method' => 'cash'], $owner, 'thu-1');

        $this->assertSame(620_000, $this->drawer());
        $this->assertSame($fund + 120_000, $this->cashFund());
    }

    public function test_reversing_a_cash_payment_puts_the_drawer_and_the_fund_back(): void
    {
        [$owner, $debt] = $this->debtWithDrawer('payable', 100_000, 500_000);
        $fund = $this->cashFund();

        $payment = $this->debts()->pay($debt, ['amount' => 100_000, 'method' => 'cash'], $owner, 'tra-1')['payment_id'];
        $this->debts()->reversePayment($debt, $payment, 'Ghi nhầm', $owner, 'dao-1');

        $this->assertSame(500_000, $this->drawer());
        $this->assertSame($fund, $this->cashFund());
    }

    public function test_payment_larger_than_the_drawer_is_refused_and_nothing_is_written(): void
    {
        [$owner, $debt] = $this->debtWithDrawer('payable', 800_000, 500_000);

        try {
            $this->debts()->pay($debt, ['amount' => 600_000, 'method' => 'cash'], $owner, 'tra-1');
            $this->fail('Phải chặn khi két không đủ tiền.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertStringContainsString('Két đang có 500.000', $e->getMessage());
        }

        $this->assertSame(500_000, $this->drawer());
        $this->assertSame(0, DB::table('debt_payments')->count());
        $this->assertSame(0, DB::table('finance_vouchers')->count());
    }

    public function test_without_an_open_shift_only_the_fund_changes_and_its_reversal_stays_out_of_a_later_drawer(): void
    {
        [$owner, $debt] = $this->debtWithDrawer('payable', 100_000, null);
        $fund = $this->cashFund();

        $payment = $this->debts()->pay($debt, ['amount' => 100_000, 'method' => 'cash'], $owner, 'tra-1')['payment_id'];
        $this->assertSame($fund - 100_000, $this->cashFund());
        $this->assertSame(0, DB::table('cash_movements')->count());

        $this->openDrawer($owner, 500_000);
        $this->debts()->reversePayment($debt, $payment, 'Ghi nhầm', $owner, 'dao-1');
        $this->assertSame(500_000, $this->drawer());
    }

    /** @return array{0: User, 1: int} */
    private function debtWithDrawer(string $kind, int $amount, ?int $opening): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        if ($opening !== null) {
            $this->openDrawer($owner, $opening);
        }
        $debt = $this->debts()->create(['kind' => $kind, 'party_name' => 'Quán kem', 'amount' => $amount, 'note' => 'Sổ tay'], $owner, 'no-1');

        return [$owner, (int) $debt->id];
    }

    private function openDrawer(User $owner, int $opening): void
    {
        DB::table('cash_shifts')->insert(['opened_by' => $owner->id, 'opening_cash' => $opening, 'status' => 'open', 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function debts(): DebtService
    {
        return app(DebtService::class);
    }

    private function drawer(): int
    {
        return (int) CashDrawer::summary(CashDrawer::current())['expected'];
    }

    private function cashFund(): int
    {
        return (int) (app(CashbookLedgerService::class)->balances()['cash'] ?? 0);
    }
}
