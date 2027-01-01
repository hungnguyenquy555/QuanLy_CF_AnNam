<?php

namespace Tests\Feature\B06;

use App\Domains\Management\Services\D08_ExpenseIncome\FinanceCategoryService;
use App\Domains\Management\Services\D08_ExpenseIncome\FinanceReconciliationService;
use App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService;
use App\Domains\Management\Services\D13_Report\FinanceReportService;
use App\Domains\Shared\PaymentService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Khoản chi ở két chỉ ghi một lần: két, Sổ quỹ và lãi lỗ cùng đổi đúng một lần.
 */
class DrawerExpenseSlipTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private int $shiftId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->staff('owner');
        $this->cashier = $this->staff('cashier');
        app(FinanceCategoryService::class)->seedDefaults($this->owner->id);
        $this->shiftId = (int) $this->actingAs($this->cashier)->postJson('/pos/b06/open', [
            'opening_cash' => 500000, 'confirm_count' => 1, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
    }

    private function codeOf(string $nature): string
    {
        return (string) DB::table('finance_categories')->where('direction', 'out')->where('nature', $nature)->value('code');
    }

    private function spend(int $amount, string $nature = 'other_expense', array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->cashier)->postJson('/pos/b06/'.$this->shiftId.'/movement', $extra + [
            'kind' => 'expense', 'amount' => $amount, 'reason' => 'Mua khăn giấy', 'category' => $this->codeOf($nature), 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function cancel(int $movementId, User $as, string $reason = 'Gõ nhầm số tiền'): TestResponse
    {
        return $this->actingAs($as)->postJson('/pos/b06/'.$this->shiftId.'/movement/'.$movementId.'/cancel', ['reason' => $reason, 'idempotency_key' => (string) Str::uuid()]);
    }

    /**
     * @return array{drawer: int, cashbook: int, cost: int, report_cost: int, report_income: int}
     */
    private function figures(): array
    {
        $today = CarbonImmutable::today();
        $report = app(FinanceReportService::class)->expenses($today, $today);

        return [
            'drawer' => (int) $this->actingAs($this->cashier)->getJson('/pos/b06')->assertOk()->json('summary.expected'),
            'cashbook' => app(CashbookLedgerService::class)->balance('cash'),
            'cost' => (int) app(FinanceReconciliationService::class)->summarize()['pnl']['operating_expenses_total'],
            'report_cost' => $report['operating_total'],
            'report_income' => $report['other_income'],
        ];
    }

    public function test_b06_drawer_expense_counts_once_in_drawer_cashbook_and_profit(): void
    {
        $key = (string) Str::uuid();
        $code = (string) $this->spend(60000, 'utilities', ['idempotency_key' => $key])->assertCreated()->json('data.slip_code');
        $this->spend(60000, 'utilities', ['idempotency_key' => $key])->assertOk();

        $this->assertStringStartsWith('PC-', $code);
        $this->assertDatabaseCount('finance_vouchers', 1);
        $this->assertDatabaseHas('finance_vouchers', ['voucher_code' => $code, 'status' => 'posted', 'fund' => 'cash', 'amount' => 60000, 'nature' => 'utilities', 'user_id' => $this->cashier->id]);
        $this->assertStringEndsWith('(CT: '.$code.')', (string) DB::table('cash_movements')->value('reason'));
        $this->assertSame(['drawer' => 440000, 'cashbook' => -60000, 'cost' => 60000, 'report_cost' => 60000, 'report_income' => 0], $this->figures());

        $this->actingAs($this->cashier)->get('/pos/b06')->assertOk()->assertSee('Chọn khoản chi')->assertSee($code)->assertSee('Xác nhận hủy');
        $this->actingAs($this->owner)->get('/mgmt/d08/vouchers')->assertOk()->assertSee($code)->assertSee('chi từ két, ca #'.$this->shiftId);
    }

    public function test_b06_ingredients_bought_from_the_drawer_stay_out_of_the_profit(): void
    {
        $this->spend(20000, 'inventory_purchase')->assertCreated();
        $this->assertSame(['drawer' => 480000, 'cashbook' => -20000, 'cost' => 0, 'report_cost' => 0, 'report_income' => 0], $this->figures());

        $this->spend(20000, 'payroll')->assertStatus(422)->assertJsonValidationErrors('category');
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_b06_cancelled_expense_puts_all_figures_back_and_keeps_both_lines(): void
    {
        $movementId = (int) $this->spend(90000, 'other_expense', ['reason' => str_repeat('a', 150)])->assertCreated()->json('data.movement_id');

        $this->cancel($movementId, $this->staff('cashier'))->assertForbidden();
        $this->actingAs($this->owner)->postJson('/mgmt/d08/vouchers/'.DB::table('finance_vouchers')->value('id').'/reverse', ['mode' => 'reverse', 'reason' => 'Sai'])->assertStatus(409);
        $this->cancel($movementId, $this->cashier, str_repeat('b', 100))->assertCreated();
        $this->cancel($movementId, $this->cashier)->assertStatus(409);

        $this->assertSame(['drawer' => 500000, 'cashbook' => 0, 'cost' => 0, 'report_cost' => 0, 'report_income' => 0], $this->figures());
        $this->assertSame(0, (int) $this->getJson('/pos/b06')->json('summary.expense'));
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertDatabaseCount('finance_vouchers', 2);
        $returned = (string) DB::table('cash_movements')->where('type', 'in')->value('reason');
        $this->assertStringEndsWith('(CT: '.DB::table('finance_vouchers')->where('direction', 'in')->value('voucher_code').')', $returned);
        $this->assertLessThanOrEqual(200, mb_strlen($returned));
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.expense_cancelled', 'subject_id' => $this->shiftId]);
        $this->get('/pos/b06')->assertOk()->assertSee('Đã hủy')->assertDontSee('Xác nhận hủy');

        $second = (int) $this->spend(10000)->assertCreated()->json('data.movement_id');
        $this->cancel($second, $this->staff('manager'))->assertCreated();
        $third = (int) $this->spend(10000)->assertCreated()->json('data.movement_id');
        $this->actingAs($this->cashier)->postJson('/pos/b06/'.$this->shiftId.'/close', ['counted_cash' => 490000, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->cancel($third, $this->cashier)->assertStatus(409);
        $this->actingAs($this->owner)->postJson('/mgmt/d08/vouchers/'.DB::table('finance_vouchers')->where('source_key', 'b06:expense:'.$third)->value('id').'/reverse', ['mode' => 'reverse', 'reason' => 'Sai'])->assertSuccessful();
    }

    public function test_b06_paying_an_existing_slip_from_the_drawer_makes_no_second_slip(): void
    {
        $salary = PaymentService::postFinanceVoucher('out', $this->codeOf('payroll'), 200000, 'cash', 'Lương', 'salary:1', $this->owner->id);
        $code = 'PC-'.str_pad((string) $salary, 5, '0', STR_PAD_LEFT);

        $this->spend(150000, 'other_expense', ['voucher_ref' => $code])->assertCreated()->assertJsonPath('data.slip_code', $code);
        $this->spend(60000, 'other_expense', ['voucher_ref' => $code])->assertStatus(422);
        $last = (int) $this->spend(50000, 'other_expense', ['voucher_ref' => $code])->assertCreated()->json('data.movement_id');

        $this->assertDatabaseCount('finance_vouchers', 1);
        $this->assertSame(['drawer' => 300000, 'cashbook' => -200000, 'cost' => 200000, 'report_cost' => 200000, 'report_income' => 0], $this->figures());

        // Hủy lần chi: tiền về két, phiếu lương vẫn nguyên.
        $this->cancel($last, $this->cashier)->assertCreated();
        $this->assertSame(['drawer' => 350000, 'cashbook' => -200000, 'cost' => 200000, 'report_cost' => 200000, 'report_income' => 0], $this->figures());

        $bank = PaymentService::postFinanceVoucher('out', $this->codeOf('rent'), 70000, 'bank', 'Tiền nhà', 'rent:1', $this->owner->id);
        $this->spend(70000, 'rent', ['voucher_ref' => 'PC-'.str_pad((string) $bank, 5, '0', STR_PAD_LEFT)])->assertStatus(422);
        $this->spend(30000, 'other_expense', ['voucher_ref' => 'HD 0123'])->assertCreated();
        $this->assertDatabaseHas('finance_vouchers', ['invoice_no' => 'HD 0123', 'amount' => 30000, 'status' => 'posted']);
    }

    public function test_b06_old_shift_screen_writes_the_same_slip(): void
    {
        $this->actingAs($this->cashier)->post('/staff/shift/movement', ['type' => 'out', 'amount' => 15000, 'reason' => 'Mua ống hút'])->assertRedirect();
        $this->post('/staff/shift/movement', ['type' => 'in', 'amount' => 5000, 'reason' => 'Đổi tiền lẻ'])->assertRedirect();

        $this->assertDatabaseCount('finance_vouchers', 1);
        $this->assertSame(['drawer' => 490000, 'cashbook' => -10000, 'cost' => 15000, 'report_cost' => 15000, 'report_income' => 0], $this->figures());
    }
}
