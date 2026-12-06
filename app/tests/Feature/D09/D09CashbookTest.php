<?php

namespace Tests\Feature\D09;

use App\Domains\Shared\PaymentService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D09CashbookTest extends TestCase
{
    use RefreshDatabase;

    private function branchId(): int
    {
        $existing = DB::table('branches')->where('is_default', true)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Chính', 'code' => 'MAIN', 'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true, 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'branch_id' => $this->branchId(),
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function account(User $actor, string $code, string $kind, array $extra = []): int
    {
        $this->actingAs($actor)->postJson('/mgmt/d09/accounts', $extra + [
            'code' => $code,
            'name' => $kind === 'cash' ? 'Két '.$code : 'Ngân hàng '.$code,
            'kind' => $kind,
            'bank_name' => $kind === 'bank' ? 'Vietcombank' : null,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        return (int) DB::table('finance_accounts')->where('code', $code)->value('id');
    }

    /**
     * Số dư đầu kỳ đã duyệt: kế toán đề nghị, chủ quán duyệt.
     */
    private function opening(User $requester, User $approver, int $accountId, int $amount, string $at = '2026-11-01 08:00:00'): void
    {
        $this->actingAs($requester)->postJson('/mgmt/d09/accounts/'.$accountId.'/opening', [
            'amount' => $amount, 'occurred_at' => $at, 'request_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->actingAs($approver)->postJson('/mgmt/d09/accounts/'.$accountId.'/opening/decide', [
            'decision' => 'approve', 'request_key' => (string) Str::uuid(),
        ])->assertOk();
    }

    private function order(bool $demo = false): int
    {
        return (int) DB::table('orders')->insertGetId([
            'channel' => 'takeaway', 'source' => 'pos', 'status' => 'completed', 'is_demo' => $demo,
            'discount_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payment(int $orderId, int $userId, string $method, int $amount, ?string $bankRef = null, ?Carbon $at = null): int
    {
        return (int) DB::table('payments')->insertGetId([
            'order_id' => $orderId, 'user_id' => $userId, 'method' => $method, 'amount' => $amount,
            'bank_transaction_id' => $bankRef, 'request_key' => (string) Str::uuid(), 'status' => 'succeeded',
            'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
        ]);
    }

    private function balances(User $actor): array
    {
        $json = $this->actingAs($actor)->getJson('/mgmt/d09')->assertOk()->json();

        return collect($json['accounts'])->pluck('balance', 'code')->map(fn ($v) => (int) $v)->all() + ['_total' => (int) $json['total']];
    }

    public function test_d09_rbac_server_side_403_and_empty_state(): void
    {
        $owner = $this->staff('owner');
        $this->actingAs($owner)->get('/mgmt/d09')->assertOk()->assertSee('Chưa có dữ liệu');
        foreach (['/mgmt/d09/entries', '/mgmt/d09/transfers', '/mgmt/d09/discrepancies', '/mgmt/d09/flow/daily', '/mgmt/d09/flow/monthly', '/mgmt/d09/bank-reconcile', '/mgmt/d09/cash-count'] as $uri) {
            $this->actingAs($owner)->get($uri)->assertOk()->assertSee('Chưa có dữ liệu');
        }

        $accountant = $this->staff('accountant');
        $this->actingAs($accountant)->get('/mgmt/d09')->assertOk();
        $cashId = $this->account($accountant, 'cash', 'cash');

        foreach (['manager', 'cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $user = $this->staff($role);
            foreach (['/mgmt/d09', '/mgmt/d09/entries', '/mgmt/d09/transfers', '/mgmt/d09/discrepancies', '/mgmt/d09/flow/daily', '/mgmt/d09/flow/monthly', '/mgmt/d09/bank-reconcile', '/mgmt/d09/export'] as $uri) {
                $this->actingAs($user)->get($uri)->assertForbidden();
            }
            $this->actingAs($user)->postJson('/mgmt/d09/accounts', ['code' => 'x'.$role, 'name' => 'X', 'kind' => 'cash', 'request_key' => (string) Str::uuid()])->assertForbidden();
            $this->actingAs($user)->postJson('/mgmt/d09/transfers', ['from_account_id' => $cashId, 'to_account_id' => $cashId, 'amount' => 1, 'request_key' => (string) Str::uuid()])->assertForbidden();
            $this->actingAs($user)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening', ['amount' => 1, 'occurred_at' => '2026-11-01', 'request_key' => (string) Str::uuid()])->assertForbidden();
            $this->actingAs($user)->postJson('/mgmt/d09/discrepancies/1/resolve', ['resolution' => 'explained', 'note' => 'abc', 'request_key' => (string) Str::uuid()])->assertForbidden();
            $this->actingAs($user)->postJson('/mgmt/d09/alerts/notify')->assertForbidden();
            if ($role !== 'cashier') {
                $this->actingAs($user)->get('/mgmt/d09/cash-count')->assertForbidden();
                $this->actingAs($user)->postJson('/mgmt/d09/cash-count', ['account_id' => $cashId, 'counted' => 0, 'request_key' => (string) Str::uuid()])->assertForbidden();
            }
        }

        // Thu ngân giới hạn: chỉ vào được màn kiểm đếm, không thấy số dư sổ.
        $cashier = $this->staff('cashier');
        $this->actingAs($cashier)->get('/mgmt/d09/cash-count')->assertOk()->assertSee('kiểm đếm mù')->assertDontSee('sổ: ');
        $this->assertSame(0, DB::table('finance_cash_book')->count());
    }

    public function test_d09_01_02_cash_funds_and_bank_accounts_with_masking_custodian_and_idempotency(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $cashier = $this->staff('cashier');

        $key = (string) Str::uuid();
        $payload = [
            'code' => 'KET2', 'name' => 'Két quầy 2', 'kind' => 'cash', 'custodian_id' => $cashier->id,
            'low_balance_threshold' => 500000, 'request_key' => $key,
        ];
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts', $payload)->assertCreated();
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts', $payload)->assertOk()->assertJsonPath('data._replayed', true);
        $this->assertSame(1, DB::table('finance_accounts')->where('code', 'ket2')->count());
        $ketId = (int) DB::table('finance_accounts')->where('code', 'ket2')->value('id');
        $this->assertSame($this->branchId(), (int) DB::table('finance_accounts')->where('id', $ketId)->value('branch_id'));

        // Ngân hàng: thiếu tên ngân hàng -> 422; số tài khoản chỉ lưu dạng che.
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts', ['code' => 'vcb', 'name' => 'VCB', 'kind' => 'bank', 'request_key' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonValidationErrors('bank_name');
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts', [
            'code' => 'vcb', 'name' => 'VCB chính', 'kind' => 'bank', 'bank_name' => 'Vietcombank',
            'account_number' => '0123456789', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertDatabaseHas('finance_accounts', ['code' => 'vcb', 'account_number_masked' => '******6789']);
        $this->assertDatabaseMissing('finance_accounts', ['account_number_masked' => '0123456789']);
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts', ['code' => 'vcb', 'name' => 'Trùng', 'kind' => 'cash', 'request_key' => (string) Str::uuid()])->assertStatus(422);

        $this->actingAs($owner)->get('/mgmt/d09')->assertOk()->assertSee('******6789')->assertDontSee('0123456789')->assertSee($cashier->name);

        // Cập nhật người phụ trách & ngưỡng có audit; mã quỹ không đổi.
        $this->actingAs($owner)->postJson('/mgmt/d09/accounts/'.$ketId, ['name' => 'Két quầy 2 (mới)', 'custodian_id' => $accountant->id, 'low_balance_threshold' => 100000, 'code' => 'hack'])->assertOk();
        $this->assertDatabaseHas('finance_accounts', ['id' => $ketId, 'code' => 'ket2', 'name' => 'Két quầy 2 (mới)', 'low_balance_threshold' => 100000]);
        $this->assertDatabaseHas('finance_accounts', ['id' => $ketId, 'custodian_user_id' => $accountant->id]);
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'd09_%')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'd09.account.updated', 'subject_id' => $ketId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd09.account.created', 'subject_id' => $ketId]);

        // Khởi tạo quỹ mặc định khớp mã POS/D08.
        $this->actingAs($owner)->postJson('/mgmt/d09/accounts/defaults', ['request_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(2, DB::table('finance_accounts')->whereIn('code', ['cash', 'bank'])->count());
    }

    public function test_d09_03_opening_balance_requires_approval_and_posts_exactly_once(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $accountant2 = $this->staff('accountant');
        $cashId = $this->account($owner, 'cash', 'cash');
        $bankId = $this->account($owner, 'bank', 'bank');

        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening', ['amount' => 1.5, 'occurred_at' => '2026-11-01 08:00', 'request_key' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening', ['amount' => 3000000, 'occurred_at' => '2026-11-01 08:00', 'request_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.status', 'pending_approval');
        // Chưa duyệt thì chưa vào sổ.
        $this->assertSame(0, DB::table('finance_cash_book')->count());
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening', ['amount' => 1, 'occurred_at' => '2026-11-01 08:00', 'request_key' => (string) Str::uuid()])->assertStatus(409);

        // Người đề nghị không tự duyệt.
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening/decide', ['decision' => 'approve', 'request_key' => (string) Str::uuid()])->assertForbidden();
        $decideKey = (string) Str::uuid();
        $this->actingAs($accountant2)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening/decide', ['decision' => 'approve', 'request_key' => $decideKey])->assertOk()->assertJsonPath('data.status', 'posted');
        $this->actingAs($accountant2)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening/decide', ['decision' => 'approve', 'request_key' => $decideKey])->assertOk();

        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'd09:opening:'.$cashId)->count());
        $this->assertDatabaseHas('finance_cash_book', ['fund' => 'cash', 'category_code' => 'opening_balance', 'amount' => 3000000, 'user_id' => $accountant2->id]);
        $this->assertStringStartsWith('2026-11-01 08:00', (string) DB::table('finance_cash_book')->where('source_key', 'd09:opening:'.$cashId)->value('occurred_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'd09.opening.approved', 'subject_id' => $cashId, 'user_id' => $accountant2->id]);
        $this->assertSame(3000000, $this->balances($owner)['cash']);

        // Đã ghi sổ thì không đề nghị lại.
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts/'.$cashId.'/opening', ['amount' => 5, 'occurred_at' => '2026-11-01 08:00', 'request_key' => (string) Str::uuid()])->assertStatus(409);

        // Từ chối: không ghi sổ.
        $this->actingAs($accountant)->postJson('/mgmt/d09/accounts/'.$bankId.'/opening', ['amount' => 900000, 'occurred_at' => '2026-11-01 08:00', 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->actingAs($owner)->postJson('/mgmt/d09/accounts/'.$bankId.'/opening/decide', ['decision' => 'reject', 'note' => 'Sai số', 'request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(0, DB::table('finance_cash_book')->where('fund', 'bank')->count());

        // Đề nghị lưu ở bảng riêng, không xóa khi quyết định.
        $this->assertDatabaseHas('finance_opening_requests', ['finance_account_id' => $cashId, 'amount' => 3000000, 'status' => 'approved', 'requested_by' => $accountant->id, 'decided_by' => $accountant2->id]);
        $this->assertDatabaseHas('finance_opening_requests', ['finance_account_id' => $bankId, 'amount' => 900000, 'status' => 'rejected', 'decided_by' => $owner->id, 'decision_note' => 'Sai số']);
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'd09_%')->count());
    }

    public function test_d09_04_05_inflows_outflows_without_double_counting_and_cash_refund_reduces_drawer(): void
    {
        $owner = $this->staff('owner');
        $cashier = $this->staff('cashier');
        $this->account($owner, 'cash', 'cash');
        $this->account($owner, 'bank', 'bank');

        $orderId = $this->order();
        $this->payment($orderId, $cashier->id, 'cash', 100000);
        $this->payment($orderId, $cashier->id, 'transfer', 200000, 'FT-001');
        $this->payment($this->order(true), $cashier->id, 'cash', 999000); // đơn demo không tính
        DB::table('refunds')->insert(['order_id' => $orderId, 'user_id' => $cashier->id, 'method' => 'cash', 'amount' => 30000, 'reason' => 'Khách trả món', 'request_key' => (string) Str::uuid(), 'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now()]);

        $shiftId = (int) DB::table('cash_shifts')->insertGetId(['opened_by' => $cashier->id, 'opened_at' => now(), 'opening_cash' => 500000, 'status' => 'open', 'open_marker' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $movement = fn (string $type, int $amount, string $reason) => DB::table('cash_movements')->insert(['cash_shift_id' => $shiftId, 'user_id' => $cashier->id, 'type' => $type, 'amount' => $amount, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now()]);
        $movement('in', 70000, 'Thu cọc đặt bàn R-0001');
        $movement('out', 50000, '[Chi/van_hanh] Mua đá (CT: PC-0001)');
        $movement('out', 20000, '[Chi/van_hanh] Mua chanh');
        $movement('out', 40000, '[Bàn giao ra] cho B: giữa ca');
        $movement('in', 40000, '[Bàn giao vào] từ A: giữa ca');

        // Phiếu chi D08 đã ghi sổ quỹ tiền mặt cho cùng khoản "Mua đá" -> chỉ tính một lần.
        DB::table('finance_vouchers')->insert(['voucher_code' => 'PC-0001', 'direction' => 'out', 'category_code' => 'other_expense', 'amount' => 50000, 'fund' => 'cash', 'description' => 'Mua đá', 'source_key' => 'd08:pc-0001', 'status' => 'posted', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_cash_book')->insert(['occurred_at' => now(), 'fund' => 'cash', 'direction' => 'out', 'amount' => 50000, 'category_code' => 'other_expense', 'description' => 'Mua đá', 'source_key' => 'voucher:d08:pc-0001', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        PaymentService::postFinanceVoucher('out', 'salary', 150000, 'bank', 'Lương', 'salary:1', $owner->id);

        $in = $this->actingAs($owner)->getJson('/mgmt/d09/entries?direction=in')->assertOk();
        $this->assertSame(370000, $in->json('total'));
        $this->assertCount(3, $in->json('data'));
        $out = $this->actingAs($owner)->getJson('/mgmt/d09/entries?direction=out')->assertOk();
        $this->assertSame(250000, $out->json('total')); // hoàn 30k + chi đá 50k (1 lần) + chanh 20k + lương 150k
        $this->assertSame(1, collect($out->json('data'))->where('amount', 50000)->count());

        // Két: 100k + 70k cọc − 30k hoàn − 50k − 20k = 70k; ngân hàng: 200k − 150k = 50k.
        $balances = $this->balances($owner);
        $this->assertSame(70000, $balances['cash']);
        $this->assertSame(50000, $balances['bank']);

        // Hoàn tiền mặt thêm 10k làm két giảm đúng 10k.
        DB::table('refunds')->insert(['order_id' => $orderId, 'user_id' => $cashier->id, 'method' => 'cash', 'amount' => 10000, 'reason' => 'Hoàn thêm', 'request_key' => (string) Str::uuid(), 'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(60000, $this->balances($owner)['cash']);

        $this->actingAs($owner)->get('/mgmt/d09/entries?direction=out')->assertOk()->assertSee('Hoàn tiền khách')->assertSee('Mua chanh');
        $this->actingAs($owner)->getJson('/mgmt/d09/entries?direction=sideways')->assertStatus(422);
    }

    public function test_d09_06_transfer_keeps_total_constant_fee_separate_idempotent_and_reversible(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $cashId = $this->account($owner, 'cash', 'cash');
        $bankId = $this->account($owner, 'bank', 'bank');
        $this->opening($accountant, $owner, $cashId, 3000000);
        $before = $this->balances($owner);

        $key = (string) Str::uuid();
        $payload = ['from_account_id' => $cashId, 'to_account_id' => $bankId, 'amount' => 1000000, 'note' => 'Nộp ngân hàng', 'request_key' => $key];
        $transferId = (int) $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', $payload)->assertCreated()->json('data.transfer_id');
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', $payload)->assertOk()->assertJsonPath('data._replayed', true);
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', ['amount' => 2000000] + $payload)->assertStatus(409);

        $after = $this->balances($owner);
        $this->assertSame(2000000, $after['cash']);
        $this->assertSame(1000000, $after['bank']);
        $this->assertSame($before['_total'], $after['_total']);
        $this->assertSame(1, DB::table('fund_transfers')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'd09:transfer:'.$transferId.':out')->where('fund', 'cash')->where('direction', 'out')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'd09:transfer:'.$transferId.':in')->where('fund', 'bank')->where('direction', 'in')->count());

        // Chuyển nội bộ không tính vào thu/chi toàn quán.
        $daily = $this->actingAs($owner)->getJson('/mgmt/d09/flow/daily?from_date='.now()->toDateString().'&to_date='.now()->toDateString())->assertOk();
        $this->assertSame(0, $daily->json('totals.in'));
        $this->assertSame(0, $daily->json('totals.out'));
        $this->assertSame(1000000, $daily->json('totals.internal_in'));
        $this->assertSame(1000000, $daily->json('totals.internal_out'));
        $inflows = $this->actingAs($owner)->getJson('/mgmt/d09/entries?direction=in')->assertOk();
        $this->assertSame(0, $inflows->json('total'));
        $this->assertSame(1000000, $inflows->json('internal_total'));

        // Thiếu số dư, cùng quỹ, số thực -> chặn.
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', ['from_account_id' => $bankId, 'to_account_id' => $cashId, 'amount' => 5000000, 'request_key' => (string) Str::uuid()])->assertStatus(409);
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', ['from_account_id' => $bankId, 'to_account_id' => $bankId, 'amount' => 1, 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', ['from_account_id' => $cashId, 'to_account_id' => $bankId, 'amount' => 10.5, 'request_key' => (string) Str::uuid()])->assertStatus(422);

        // Phí chuyển xử lý riêng: là khoản chi thật (phiếu D08 đã ghi sổ), tổng quỹ giảm đúng bằng phí.
        $feeTransfer = $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', ['from_account_id' => $bankId, 'to_account_id' => $cashId, 'amount' => 200000, 'fee' => 5500, 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->assertDatabaseHas('finance_vouchers', ['id' => $feeTransfer->json('data.fee_voucher_id'), 'amount' => 5500, 'fund' => 'bank', 'status' => 'posted', 'direction' => 'out']);
        $withFee = $this->balances($owner);
        $this->assertSame($before['_total'] - 5500, $withFee['_total']);
        $this->assertSame(1000000 - 200000 - 5500, $withFee['bank']);
        $this->assertSame(5500, $this->actingAs($owner)->getJson('/mgmt/d09/entries?direction=out')->json('total'));

        // Đảo lệnh: cặp bút toán ngược, bút toán gốc không bị xóa; đảo lần hai -> 409.
        // Lệnh 1.000.000 không đảo được vì quỹ đích (ngân hàng) chỉ còn 794.500.
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers/'.$transferId.'/reverse', ['reason' => 'Ghi nhầm', 'request_key' => (string) Str::uuid()])->assertStatus(409);
        $feeTransferId = (int) $feeTransfer->json('data.transfer_id');
        $rowsBefore = DB::table('finance_cash_book')->count();
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers/'.$feeTransferId.'/reverse', ['reason' => 'Ghi nhầm', 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers/'.$feeTransferId.'/reverse', ['reason' => 'Ghi nhầm', 'request_key' => (string) Str::uuid()])->assertStatus(409);
        $this->assertSame($rowsBefore + 2, DB::table('finance_cash_book')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'd09:transfer:'.$feeTransferId.':out')->count());
        $reversed = $this->balances($owner);
        $this->assertSame($withFee['_total'], $reversed['_total']);
        $this->assertSame($withFee['cash'] - 200000, $reversed['cash']);
        $this->assertSame($withFee['bank'] + 200000, $reversed['bank']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd09.transfer.reversed', 'subject_id' => $feeTransferId]);

        $this->actingAs($owner)->get('/mgmt/d09/transfers')->assertOk()->assertSee('Đã đảo')->assertSee('Nộp ngân hàng');
    }

    public function test_d09_07_09_cash_count_never_changes_money_and_discrepancy_needs_second_person(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $accountant2 = $this->staff('accountant');
        $cashier = $this->staff('cashier');
        $cashId = $this->account($owner, 'cash', 'cash');
        $this->opening($accountant, $owner, $cashId, 1000000);
        $bookRows = DB::table('finance_cash_book')->count();

        // Khớp sổ.
        $this->actingAs($accountant)->postJson('/mgmt/d09/cash-count', ['account_id' => $cashId, 'counted' => 1000000, 'request_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.status', 'matched')->assertJsonPath('data.difference', 0);

        // Thu ngân đếm mù, thiếu 50k -> hồ sơ chờ xử lý, không đổi số dư, gửi thông báo.
        $key = (string) Str::uuid();
        $count = $this->actingAs($cashier)->postJson('/mgmt/d09/cash-count', ['account_id' => $cashId, 'counted' => 950000, 'note' => 'Cuối ngày', 'request_key' => $key])->assertCreated();
        $this->assertArrayNotHasKey('difference', $count->json('data'));
        $this->assertArrayNotHasKey('book_balance', $count->json('data'));
        $caseId = (int) $count->json('data.case_id');
        $this->actingAs($cashier)->postJson('/mgmt/d09/cash-count', ['account_id' => $cashId, 'counted' => 950000, 'note' => 'Cuối ngày', 'request_key' => $key])->assertOk();
        $this->assertSame(2, DB::table('finance_reconciliations')->where('type', 'cash')->count());
        $this->assertDatabaseHas('finance_reconciliations', ['id' => $caseId, 'finance_account_id' => $cashId, 'book_balance' => 1000000, 'counted_or_statement' => 950000, 'difference' => -50000, 'status' => 'open', 'created_by' => $cashier->id]);
        $this->assertSame($bookRows, DB::table('finance_cash_book')->count());
        $this->assertSame(1000000, $this->balances($owner)['cash']);
        $this->assertTrue(DB::table('system_notifications')->where('user_id', $accountant->id)->where('title', 'like', 'Chênh lệch quỹ tiền mặt%')->exists());

        $open = $this->actingAs($owner)->getJson('/mgmt/d09/discrepancies')->assertOk();
        $this->assertSame([$caseId], collect($open->json('data'))->pluck('id')->all());
        $this->assertSame(-50000, $open->json('data.0.difference'));
        $this->actingAs($owner)->get('/mgmt/d09/discrepancies')->assertOk()->assertSee('#'.$caseId);

        // Chênh lệch tự lập không tự xử lý (trừ chủ quán) — đây là kế toán tự lập hồ sơ.
        $selfCase = (int) $this->actingAs($accountant)->postJson('/mgmt/d09/cash-count', ['account_id' => $cashId, 'counted' => 990000, 'request_key' => (string) Str::uuid()])->json('data.case_id');
        $this->actingAs($accountant)->postJson('/mgmt/d09/discrepancies/'.$selfCase.'/resolve', ['resolution' => 'explained', 'note' => 'Tự xử', 'request_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($accountant2)->postJson('/mgmt/d09/discrepancies/'.$selfCase.'/resolve', ['resolution' => 'explained', 'note' => 'Đếm nhầm, đếm lại khớp', 'request_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame(1000000, $this->balances($owner)['cash']);

        // Ghi điều chỉnh thiếu tiền: một phiếu chi đã ghi sổ, số dư khớp thực tế; xử lý lại -> 409.
        $resolveKey = (string) Str::uuid();
        $resolved = $this->actingAs($accountant)->postJson('/mgmt/d09/discrepancies/'.$caseId.'/resolve', ['resolution' => 'adjust', 'note' => 'Thu ngân làm rơi tiền', 'request_key' => $resolveKey])->assertOk();
        $this->actingAs($accountant)->postJson('/mgmt/d09/discrepancies/'.$caseId.'/resolve', ['resolution' => 'adjust', 'note' => 'Thu ngân làm rơi tiền', 'request_key' => $resolveKey])->assertOk();
        $this->actingAs($accountant2)->postJson('/mgmt/d09/discrepancies/'.$caseId.'/resolve', ['resolution' => 'explained', 'note' => 'Lần hai', 'request_key' => (string) Str::uuid()])->assertStatus(409);
        $this->assertSame(1, DB::table('finance_vouchers')->where('source_key', 'd09:reconcile-adjust:'.$caseId)->where('amount', 50000)->where('direction', 'out')->count());
        $this->assertSame(950000, $this->balances($owner)['cash']);
        $this->assertNotNull($resolved->json('data.voucher_id'));
        $this->assertDatabaseHas('finance_reconciliations', ['id' => $caseId, 'status' => 'resolved', 'resolution' => 'adjust', 'resolved_by' => $accountant->id, 'adjust_voucher_id' => $resolved->json('data.voucher_id')]);
        $this->assertSame([], $this->actingAs($owner)->getJson('/mgmt/d09/discrepancies')->json('data'));
        $this->assertCount(2, $this->actingAs($owner)->getJson('/mgmt/d09/discrepancies?status=resolved')->json('data'));

        // Không kiểm đếm tài khoản ngân hàng, không nhập số âm.
        $bankId = $this->account($owner, 'bank', 'bank');
        $this->actingAs($accountant)->postJson('/mgmt/d09/cash-count', ['account_id' => $bankId, 'counted' => 0, 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($accountant)->postJson('/mgmt/d09/cash-count', ['account_id' => $cashId, 'counted' => -1, 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($owner)->get('/mgmt/d09/cash-count')->assertOk()->assertSee('Đã xử lý');
    }

    public function test_d09_08_bank_reconciliation_matches_by_reference_then_amount_and_lists_unmatched(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $cashier = $this->staff('cashier');
        $bankId = $this->account($owner, 'bank', 'bank');
        $day = Carbon::parse('2026-12-02 10:00:00');
        $orderId = $this->order();
        $p1 = $this->payment($orderId, $cashier->id, 'transfer', 200000, 'FT-777', $day);
        $p2 = $this->payment($orderId, $cashier->id, 'card', 80000, null, $day->copy()->addDay());
        DB::table('finance_cash_book')->insert(['occurred_at' => '2026-12-03', 'fund' => 'bank', 'direction' => 'out', 'amount' => 150000, 'category_code' => 'other_expense', 'description' => 'Tiền mạng', 'source_key' => 'voucher:d08:internet', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);

        $statement = "2026-12-02;200.000;FT-777\n2026-12-04;-150000;CK INTERNET\n2026-12-05;99000;FT-LA\n";
        $key = (string) Str::uuid();
        $payload = ['account_id' => $bankId, 'from_date' => '2026-12-01', 'to_date' => '2026-12-06', 'statement' => $statement, 'request_key' => $key];
        $result = $this->actingAs($accountant)->postJson('/mgmt/d09/bank-reconcile', $payload)->assertCreated();
        $this->assertSame(2, $result->json('data.matched_count'));
        $this->assertSame('open', $result->json('data.status'));
        $this->assertSame(['FT-LA'], collect($result->json('data.statement_only'))->pluck('reference')->all());
        $this->assertSame(['payment:'.$p2], collect($result->json('data.book_only'))->pluck('key')->all());
        $this->assertSame(99000 - 80000, $result->json('data.difference'));
        $this->assertDatabaseHas('payments', ['id' => $p1, 'reconcile_status' => 'matched', 'reconciled_by' => $accountant->id]);
        $this->assertDatabaseHas('payments', ['id' => $p2, 'reconcile_status' => null]);

        // Không sửa tiền, chạy lại cùng khóa không tạo hồ sơ mới.
        $this->actingAs($accountant)->postJson('/mgmt/d09/bank-reconcile', $payload)->assertOk();
        $this->assertSame(1, DB::table('finance_reconciliations')->where('type', 'bank')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->count());

        // Hồ sơ chưa khớp hiện ở D09.09; ngân hàng không cho "điều chỉnh" tự động.
        $caseId = (int) $result->json('data.case_id');
        $this->assertContains($caseId, collect($this->actingAs($owner)->getJson('/mgmt/d09/discrepancies')->json('data'))->pluck('id')->all());
        $this->actingAs($owner)->postJson('/mgmt/d09/discrepancies/'.$caseId.'/resolve', ['resolution' => 'adjust', 'note' => 'Thử', 'request_key' => (string) Str::uuid()])->assertStatus(422);

        // Sao kê sai định dạng / tài khoản tiền mặt -> 422.
        $this->actingAs($accountant)->postJson('/mgmt/d09/bank-reconcile', ['statement' => "02/12/2026;1000;X"] + $payload + ['request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($accountant)->postJson('/mgmt/d09/bank-reconcile', ['statement' => "2026-12-02;10.5x;X", 'request_key' => (string) Str::uuid()] + $payload)->assertStatus(422);
        $cashId = $this->account($owner, 'cash', 'cash');
        $this->actingAs($accountant)->postJson('/mgmt/d09/bank-reconcile', ['account_id' => $cashId, 'request_key' => (string) Str::uuid()] + $payload)->assertStatus(422);

        $this->actingAs($owner)->get('/mgmt/d09/bank-reconcile')->assertOk()->assertSee('#'.$caseId);
    }

    public function test_d09_10_11_daily_and_monthly_cash_flow_with_opening_closing_and_internal_excluded(): void
    {
        $owner = $this->staff('owner');
        $cashier = $this->staff('cashier');
        $this->account($owner, 'cash', 'cash');
        $this->account($owner, 'bank', 'bank');
        $book = fn (string $at, string $fund, string $dir, int $amount, string $cat, string $key) => DB::table('finance_cash_book')->insert(['occurred_at' => $at, 'fund' => $fund, 'direction' => $dir, 'amount' => $amount, 'category_code' => $cat, 'description' => $key, 'source_key' => $key, 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $book('2026-10-31 09:00:00', 'cash', 'in', 500000, 'opening_balance', 'd09:opening:1');
        $book('2026-11-30 09:00:00', 'cash', 'out', 100000, 'other_expense', 'voucher:a');
        $book('2026-12-01 09:00:00', 'cash', 'out', 300000, 'internal_transfer', 'd09:transfer:9:out');
        $book('2026-12-01 09:00:00', 'bank', 'in', 300000, 'internal_transfer', 'd09:transfer:9:in');
        $book('2026-12-02 15:00:00', 'bank', 'out', 40000, 'salary', 'voucher:b');
        $this->payment($this->order(), $cashier->id, 'cash', 120000, null, Carbon::parse('2026-12-02 08:00:00'));

        $daily = $this->actingAs($owner)->getJson('/mgmt/d09/flow/daily?from_date=2026-12-01&to_date=2026-12-02')->assertOk();
        $this->assertSame(400000, $daily->json('totals.opening'));
        $this->assertSame(['date' => '2026-12-01', 'opening' => 400000, 'in' => 0, 'out' => 0, 'internal_in' => 300000, 'internal_out' => 300000, 'opening_entries' => 0, 'net' => 0, 'closing' => 400000], $daily->json('days.0'));
        $this->assertSame(120000, $daily->json('days.1.in'));
        $this->assertSame(40000, $daily->json('days.1.out'));
        $this->assertSame(480000, $daily->json('days.1.closing'));
        $cashOnly = $this->actingAs($owner)->getJson('/mgmt/d09/flow/daily?from_date=2026-12-01&to_date=2026-12-02&fund=cash')->assertOk();
        $this->assertSame(100000, $cashOnly->json('days.0.closing'));
        $this->actingAs($owner)->get('/mgmt/d09/flow/daily?from_date=2026-12-01&to_date=2026-12-02')->assertOk()->assertSee('Tổng kỳ');
        $this->actingAs($owner)->getJson('/mgmt/d09/flow/daily?from_date=2026-12-05&to_date=2026-12-01')->assertStatus(422);

        $monthly = $this->actingAs($owner)->getJson('/mgmt/d09/flow/monthly?from_date=2026-10-01&to_date=2026-12-31')->assertOk();
        $months = collect($monthly->json('months'))->keyBy('month');
        $this->assertSame(0, $months['2026-10']['in']);
        $this->assertSame(500000, $months['2026-10']['opening_entries']);
        $this->assertSame(100000, $months['2026-11']['out']);
        $this->assertSame(120000, $months['2026-12']['in']);
        $this->assertSame(40000, $months['2026-12']['out']);
        $this->assertSame(300000, $months['2026-12']['internal_in']);
        $this->assertSame(['in' => 120000, 'out' => 100000], $monthly->json('by_fund.cash'));
        $this->assertSame(['in' => 0, 'out' => 40000], $monthly->json('by_fund.bank'));
        $this->assertSame(['in' => 0, 'out' => 40000], $monthly->json('by_category.salary'));
        $this->assertArrayNotHasKey('internal_transfer', $monthly->json('by_category'));
        $this->actingAs($owner)->get('/mgmt/d09/flow/monthly?from_date=2026-10-01&to_date=2026-12-31')->assertOk()->assertSee('Chi lương');
    }

    public function test_d09_12_low_balance_alert_compares_available_balance_with_threshold(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $cashId = $this->account($owner, 'cash', 'cash', ['low_balance_threshold' => 1000000]);
        $bankId = $this->account($owner, 'bank', 'bank', ['low_balance_threshold' => 100000]);
        $this->opening($accountant, $owner, $cashId, 500000);
        $this->opening($accountant, $owner, $bankId, 2000000);

        $this->actingAs($owner)->getJson('/mgmt/d09')->assertOk()->assertJsonPath('low_balance', ['cash']);
        $this->actingAs($owner)->get('/mgmt/d09')->assertOk()->assertSee('Cảnh báo số dư thấp');

        $this->actingAs($accountant)->postJson('/mgmt/d09/alerts/notify')->assertOk()->assertJsonPath('data.notifications', 2);
        $this->actingAs($accountant)->postJson('/mgmt/d09/alerts/notify')->assertOk()->assertJsonPath('data.notifications', 0);
        $this->assertSame(2, DB::table('system_notifications')->where('title', 'like', 'Cảnh báo số dư thấp%')->count());

        // Nạp thêm qua chuyển quỹ -> hết cảnh báo.
        $this->actingAs($accountant)->postJson('/mgmt/d09/transfers', ['from_account_id' => $bankId, 'to_account_id' => $cashId, 'amount' => 600000, 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->actingAs($owner)->getJson('/mgmt/d09')->assertOk()->assertJsonPath('low_balance', []);
    }

    public function test_d09_13_export_cashbook_with_running_balance_and_source_reference(): void
    {
        $owner = $this->staff('owner');
        $cashier = $this->staff('cashier');
        $this->account($owner, 'cash', 'cash');
        DB::table('finance_cash_book')->insert(['occurred_at' => '2026-11-30 09:00:00', 'fund' => 'cash', 'direction' => 'in', 'amount' => 300000, 'category_code' => 'opening_balance', 'description' => 'Đầu kỳ', 'source_key' => 'd09:opening:1', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_cash_book')->insert(['occurred_at' => '2026-12-01 10:00:00', 'fund' => 'cash', 'direction' => 'out', 'amount' => 45000, 'category_code' => 'other_expense', 'description' => '=HYPERLINK("x")', 'source_key' => 'voucher:d08:x', 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->payment($this->order(), $cashier->id, 'cash', 60000, null, Carbon::parse('2026-12-01 11:00:00'));

        $response = $this->actingAs($owner)->get('/mgmt/d09/export?from_date=2026-12-01&to_date=2026-12-02&fund=cash')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Số dư chạy', $csv);
        $this->assertStringContainsString('300000', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('voucher:d08:x', $csv);
        $this->assertStringContainsString('255000', $csv);
        $this->assertStringContainsString('315000', $csv);
        $this->assertStringContainsString('Thanh toán POS', $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd09.cashbook.exported', 'user_id' => $owner->id]);
    }
}
