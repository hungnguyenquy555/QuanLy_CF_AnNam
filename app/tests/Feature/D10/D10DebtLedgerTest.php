<?php

namespace Tests\Feature\D10;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D10DebtLedgerTest extends TestCase
{
    use D10DebtTestHelpers;
    use RefreshDatabase;

    public function test_empty_states_show_no_data_message(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)->get('/mgmt/d10')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/mgmt/d10/suppliers')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/mgmt/d10/reconciliation')->assertOk()->assertSee('Chưa có dữ liệu');
    }

    /**
     * Nghiệm thu SRS D10: tạo nợ 1tr, trả 400k rồi 600k, số dư về 0; thử trả vượt bị chặn.
     * D10.01, D10.05, D10.06 + BR-02, BR-06.
     */
    public function test_srs_acceptance_partial_payments_settle_to_zero_and_overpayment_is_blocked(): void
    {
        $owner = $this->makeStaff('owner');

        $debtId = (int) $this->createDebt($owner, ['due_on' => now()->addDays(30)->toDateString()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.remaining', 1_000_000)
            ->json('data.id');

        $this->payDebt($owner, $debtId, 1_000_001)->assertStatus(409);
        $this->assertSame(0, DB::table('debt_payments')->count());

        $key = (string) Str::uuid();
        $this->payDebt($owner, $debtId, 400_000, $key)
            ->assertCreated()
            ->assertJsonPath('data.remaining', 600_000)
            ->assertJsonPath('data.status', 'open');

        // BR-06: cùng khóa + cùng dữ liệu -> phát lại, không ghi trùng; cùng khóa khác dữ liệu -> 409
        $this->payDebt($owner, $debtId, 400_000, $key)->assertOk()->assertJsonPath('replayed', true);
        $this->payDebt($owner, $debtId, 300_000, $key)->assertStatus(409);
        $this->assertSame(1, DB::table('debt_payments')->count());

        $this->payDebt($owner, $debtId, 600_001)->assertStatus(409);
        $this->payDebt($owner, $debtId, 600_000)
            ->assertCreated()
            ->assertJsonPath('data.remaining', 0)
            ->assertJsonPath('data.status', 'closed');

        $this->payDebt($owner, $debtId, 1)->assertStatus(409);

        $debt = DB::table('business_debts')->find($debtId);
        $this->assertSame(1_000_000, (int) $debt->paid_amount);

        // Mỗi thanh toán ghi đúng 1 phiếu thu + 1 dòng sổ quỹ (D10.05)
        $paymentIds = DB::table('debt_payments')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $paymentIds);
        foreach ($paymentIds as $paymentId) {
            $this->assertSame(1, DB::table('finance_vouchers')->where('source_key', 'd10:debt_payment:'.$paymentId)->where('direction', 'in')->count());
            $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:d10:debt_payment:'.$paymentId)->count());
        }
        $this->assertSame(1_000_000, (int) DB::table('finance_cash_book')->where('direction', 'in')->where('fund', 'bank')->sum('amount'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'd10.debt_payment_recorded', 'subject_id' => $debtId]);
    }

    /**
     * D10.03: công nợ chỉ hình thành khi Chủ quán duyệt; Kế toán ghi nhận -> chờ duyệt.
     */
    public function test_accountant_debt_requires_owner_approval_before_payment(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');

        $debtId = (int) $this->createDebt($accountant, ['kind' => 'payable', 'party_name' => 'Thợ sửa máy', 'amount' => 500_000])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_approval')
            ->json('data.id');

        $this->payDebt($accountant, $debtId, 100_000)->assertStatus(409);
        $this->actingAs($accountant)->postJson('/mgmt/d10/debts/'.$debtId.'/approve')->assertForbidden();

        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        // Phải trả -> phiếu chi (out) tiền mặt
        $paymentId = (int) $this->payDebt($accountant, $debtId, 200_000, null, 'cash')->assertCreated()->json('payment_id');
        $this->assertDatabaseHas('finance_vouchers', ['source_key' => 'd10:debt_payment:'.$paymentId, 'direction' => 'out', 'fund' => 'cash', 'category_code' => 'other_debt']);

        $rejectedId = (int) $this->createDebt($accountant, ['party_name' => 'Khách lạ'])->json('data.id');
        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$rejectedId.'/reject', ['reason' => ''])->assertStatus(422);
        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$rejectedId.'/reject', ['reason' => 'Không có chứng từ'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->payDebt($owner, $rejectedId, 1_000)->assertStatus(409);
        $this->assertDatabaseHas('business_debts', ['id' => $rejectedId, 'status' => 'rejected']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd10.debt_approved', 'subject_id' => $debtId, 'user_id' => $owner->id]);
    }

    /**
     * BR-04 + D10.10: không sửa/xóa thanh toán; sửa sai bằng chứng từ đảo, xem đủ lịch sử.
     */
    public function test_payment_reversal_compensates_and_history_lists_everything(): void
    {
        $owner = $this->makeStaff('owner');
        $debtId = (int) $this->createDebt($owner, ['amount' => 300_000])->json('data.id');
        $paymentId = (int) $this->payDebt($owner, $debtId, 300_000)->assertJsonPath('data.status', 'closed')->json('payment_id');

        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/cancel', ['reason' => 'Ghi nhầm'])->assertStatus(409);

        $reverse = fn (string $key) => $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/payments/'.$paymentId.'/reverse', [
            'reason' => 'Khách hủy chuyển khoản',
            'request_key' => $key,
        ]);
        $reverse((string) Str::uuid())
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.remaining', 300_000);
        $reverse((string) Str::uuid())->assertStatus(409);

        // Dòng thanh toán gốc vẫn còn, thêm dòng đảo + phiếu chi đảo trong sổ quỹ
        $this->assertDatabaseHas('debt_payments', ['id' => $paymentId, 'amount' => 300_000, 'method' => 'transfer']);
        $this->assertDatabaseHas('debt_payments', ['source_key' => 'd10:reversal:'.$paymentId, 'method' => 'reversal']);
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:d10:debt_payment_reversal:'.$paymentId)->where('direction', 'out')->count());

        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/due-date', ['term_days' => 10, 'reason' => 'Gia hạn theo thỏa thuận'])
            ->assertOk();

        $history = $this->actingAs($owner)->getJson('/mgmt/d10/debts/'.$debtId)->assertOk()->json('history');
        $types = array_column($history, 'type');
        $this->assertSame(['created', 'payment', 'reversal', 'adjustment'], $types);
        $this->assertSame(-300_000, $history[2]['amount']);
        $this->assertFalse($history[1]['reversible']);

        $this->actingAs($owner)->get('/mgmt/d10/debts/'.$debtId)->assertOk()->assertSee('Lịch sử công nợ')->assertSee('Đảo thanh toán');

        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/cancel', ['reason' => 'Ghi nhầm'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('business_debts', ['id' => $debtId, 'status' => 'cancelled']);
    }

    /**
     * D10.07: thời hạn theo ngày hoặc số ngày điều khoản; D10.08/D10.09 cảnh báo đến hạn và quá hạn với tuổi nợ.
     */
    public function test_due_dates_and_due_soon_overdue_alerts_with_aging(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        $owner = $this->makeStaff('owner');

        $termDebt = $this->createDebt($owner, ['party_name' => 'Khách A', 'term_days' => 30])
            ->assertCreated()
            ->assertJsonPath('data.due_on', '2026-12-31')
            ->json('data.id');
        $this->createDebt($owner, ['party_name' => 'Khách B', 'due_on' => '2026-12-03', 'amount' => 200_000]);
        $this->createDebt($owner, ['party_name' => 'Khách C', 'due_on' => '2026-11-11', 'amount' => 150_000]);

        $alerts = $this->actingAs($owner)->getJson('/mgmt/d10?warning_days=3')->assertOk()->json('alerts');
        $this->assertSame(['Khách B'], array_column($alerts['due_soon'], 'party'));
        $this->assertSame(['Khách C'], array_column($alerts['overdue'], 'party'));
        $this->assertSame(20, $alerts['overdue'][0]['overdue_days']);
        $this->assertSame('1_30', $alerts['overdue'][0]['bucket']);
        $this->assertSame(150_000, $alerts['overdue_total']);

        // Cấu hình báo trước 30 ngày -> Khách A cũng vào danh sách sắp đến hạn
        $alerts = $this->actingAs($owner)->getJson('/mgmt/d10?warning_days=30')->json('alerts');
        $this->assertSame(['Khách B', 'Khách A'], array_column($alerts['due_soon'], 'party'));
        $this->actingAs($owner)->getJson('/mgmt/d10?warning_days=0')->assertStatus(422);

        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$termDebt.'/due-date', ['due_on' => '2027-01-15', 'reason' => ''])->assertStatus(422);
        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$termDebt.'/due-date', ['due_on' => '2027-01-15', 'reason' => 'Gia hạn'])
            ->assertOk()
            ->assertJsonPath('data.due_on', '2027-01-15');
        $this->assertDatabaseHas('audit_logs', ['action' => 'd10.debt_due_date_set', 'subject_id' => $termDebt]);

        $aging = $this->actingAs($owner)->getJson('/mgmt/d10')->json('aging');
        $this->assertSame(1_200_000, $aging['receivable']['current']);
        $this->assertSame(150_000, $aging['receivable']['1_30']);

        $this->actingAs($owner)->get('/mgmt/d10')->assertOk()->assertSee('Khách C')->assertSee('Quá hạn 20 ngày');
    }

    public function test_validation_rejects_float_amounts_and_missing_document(): void
    {
        $owner = $this->makeStaff('owner');

        $this->createDebt($owner, ['amount' => 1000.5])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->createDebt($owner, ['note' => ''])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->createDebt($owner, ['kind' => 'loan'])->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->assertSame(0, DB::table('business_debts')->count());

        $key = (string) Str::uuid();
        $this->createDebt($owner, ['request_key' => $key])->assertCreated();
        $this->createDebt($owner, ['request_key' => $key])->assertCreated();
        $this->createDebt($owner, ['request_key' => $key, 'amount' => 5])->assertStatus(409);
        $this->assertSame(1, DB::table('business_debts')->count());
    }
}
