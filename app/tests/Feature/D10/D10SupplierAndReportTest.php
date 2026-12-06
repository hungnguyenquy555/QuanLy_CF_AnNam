<?php

namespace Tests\Feature\D10;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D10SupplierAndReportTest extends TestCase
{
    use D10DebtTestHelpers;
    use RefreshDatabase;

    /**
     * D10.02, D10.04, D10.05, D10.06: phải trả NCC hình thành từ phiếu nhập đã post, thanh toán từng phần qua luồng C06.
     */
    public function test_supplier_payables_come_from_posted_receipts_and_partial_payment_uses_c06_flow(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 10)->startOfDay());
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $supplierId = $this->supplier();
        $this->postedReceipt($supplierId, 500_000, $owner, '2026-12-05');

        $overview = $this->actingAs($accountant)->getJson('/mgmt/d10/suppliers')->assertOk()->json();
        $this->assertSame(500_000, $overview['total_payable']);
        $this->assertSame(500_000, $overview['overdue_amount']);
        $this->actingAs($accountant)->get('/mgmt/d10/suppliers')->assertOk()->assertSee('Cà Phê Cao Nguyên');

        $pay = fn (int $amount, string $key) => $this->actingAs($accountant)->postJson('/mgmt/d10/suppliers/'.$supplierId.'/payments', [
            'amount' => $amount,
            'method' => 'transfer',
            'reference' => 'UNC-001',
            'request_key' => $key,
        ]);

        $pay(500_001, (string) Str::uuid())->assertStatus(409);
        $pay(200_000, 'khong-phai-uuid')->assertStatus(422);

        $key = (string) Str::uuid();
        $paymentId = (int) $pay(200_000, $key)->assertCreated()->assertJsonPath('data.balance_after', 300_000)->json('data.payment_id');
        $pay(200_000, $key)->assertOk();
        $this->assertSame(1, DB::table('supplier_payments')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:c06:supplier_payment:'.$paymentId)->where('direction', 'out')->count());
        $this->assertDatabaseHas('finance_vouchers', ['source_key' => 'c06:supplier_payment:'.$paymentId, 'category_code' => 'supplier_debt']);
        $this->assertSame(0, DB::table('business_debts')->count());

        $pay(300_001, (string) Str::uuid())->assertStatus(409);

        $detail = $this->actingAs($accountant)->getJson('/mgmt/d10/suppliers/'.$supplierId)->assertOk()->json();
        $this->assertSame(300_000, $detail['balance']['balance']);
        $this->assertSame(300_000, $detail['schedules'][0]['remaining']);
        $this->assertCount(1, $detail['payments']);
        $this->actingAs($accountant)->get('/mgmt/d10/suppliers/'.$supplierId)->assertOk()->assertSee('UNC-001');

        // Cảnh báo quá hạn tổng hợp cả NCC (D10.09)
        $alerts = $this->actingAs($accountant)->getJson('/mgmt/d10')->json('alerts');
        $this->assertSame(300_000, $alerts['overdue_total']);
        $this->assertSame('supplier', $alerts['overdue'][0]['source']);
        $this->assertSame(5, $alerts['overdue'][0]['overdue_days']);
    }

    /**
     * D10.11: bảng đối chiếu theo đối tác và kỳ cho khoản phải thu và NCC.
     */
    public function test_reconciliation_by_party_and_period(): void
    {
        $owner = $this->makeStaff('owner');
        $supplierId = $this->supplier();

        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(9, 0));
        $debtId = (int) $this->createDebt($owner, ['party_name' => 'Công ty ABC', 'amount' => 1_000_000])->json('data.id');
        $this->postedReceipt($supplierId, 800_000, $owner);

        $this->travelTo(now()->setDate(2026, 11, 5)->setTime(9, 0));
        $this->payDebt($owner, $debtId, 400_000)->assertCreated();
        $this->createDebt($owner, ['party_name' => 'Công ty ABC', 'amount' => 250_000, 'note' => 'HĐ 0002'])->assertCreated();
        $this->postedReceipt($supplierId, 100_000, $owner, null, 'return');
        $this->actingAs($owner)->postJson('/mgmt/d10/suppliers/'.$supplierId.'/payments', [
            'amount' => 300_000, 'method' => 'transfer', 'reference' => 'UNC-9', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(9, 0));
        $result = $this->actingAs($owner)->getJson('/mgmt/d10/reconciliation?'.http_build_query([
            'party_type' => 'receivable', 'party' => 'Công ty ABC', 'from' => '2026-11-01', 'to' => '2026-11-30',
        ]))->assertOk()->json('data');
        $this->assertSame(1_000_000, $result['opening']);
        $this->assertSame(250_000, $result['increase']);
        $this->assertSame(400_000, $result['decrease']);
        $this->assertSame(850_000, $result['closing']);
        $this->assertCount(2, $result['lines']);

        $supplierResult = $this->actingAs($owner)->getJson('/mgmt/d10/reconciliation?'.http_build_query([
            'party_type' => 'supplier', 'party' => (string) $supplierId, 'from' => '2026-11-01', 'to' => '2026-11-30',
        ]))->assertOk()->json('data');
        $this->assertSame(800_000, $supplierResult['opening']);
        $this->assertSame(400_000, $supplierResult['decrease']);
        $this->assertSame(400_000, $supplierResult['closing']);

        $this->actingAs($owner)->getJson('/mgmt/d10/reconciliation?'.http_build_query([
            'party_type' => 'receivable', 'party' => 'Công ty ABC', 'from' => '2026-11-30', 'to' => '2026-11-01',
        ]))->assertStatus(422);

        $this->actingAs($owner)->get('/mgmt/d10/reconciliation?'.http_build_query([
            'party_type' => 'receivable', 'party' => 'Công ty ABC', 'from' => '2026-11-01', 'to' => '2026-11-30',
        ]))->assertOk()->assertSee('Số dư đầu kỳ')->assertSee('850.000');
    }

    /**
     * D10.12: xuất CSV số dư, tuổi nợ và khoản thanh toán.
     */
    public function test_export_balances_aging_and_payments_csv(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        $owner = $this->makeStaff('owner');
        $debtId = (int) $this->createDebt($owner, ['party_name' => '=Khách xấu', 'due_on' => '2026-10-01'])->json('data.id');
        $paymentId = (int) $this->payDebt($owner, $debtId, 100_000)->json('payment_id');
        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/payments/'.$paymentId.'/reverse', [
            'reason' => 'Nhầm', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $balances = $this->actingAs($owner)->get('/mgmt/d10/export?type=balances');
        $balances->assertOk();
        $this->assertStringContainsString('text/csv', (string) $balances->headers->get('Content-Type'));
        $csv = $balances->streamedContent();
        $this->assertStringContainsString('Nhóm tuổi nợ', $csv);
        $this->assertStringContainsString("'=Khách xấu", $csv);
        $this->assertStringContainsString('1000000', $csv);
        $this->assertStringContainsString('Quá hạn 61–90 ngày', $csv);

        $payments = $this->actingAs($owner)->get('/mgmt/d10/export?type=payments')->assertOk()->streamedContent();
        $this->assertStringContainsString('Đảo thanh toán', $payments);
        $this->assertStringContainsString(',-100000,', $payments);
        $this->assertStringContainsString(',100000,', $payments);

        $this->actingAs($owner)->get('/mgmt/d10/export?type=khac')->assertStatus(302);
    }

    /**
     * Quyền server-side: chỉ Chủ quán và Kế toán (debts.manage). Quản lý, thu ngân, thủ kho... nhận 403.
     */
    public function test_rbac_blocks_non_finance_roles_on_every_route(): void
    {
        $owner = $this->makeStaff('owner');
        $supplierId = $this->supplier();
        $debtId = (int) $this->createDebt($owner)->json('data.id');
        $paymentId = (int) $this->payDebt($owner, $debtId, 1_000)->json('payment_id');

        $routes = [
            ['GET', '/mgmt/d10'],
            ['GET', '/mgmt/d10/debts/'.$debtId],
            ['GET', '/mgmt/d10/suppliers'],
            ['GET', '/mgmt/d10/suppliers/'.$supplierId],
            ['GET', '/mgmt/d10/reconciliation'],
            ['GET', '/mgmt/d10/export'],
            ['POST', '/mgmt/d10/debts'],
            ['POST', '/mgmt/d10/debts/'.$debtId.'/approve'],
            ['POST', '/mgmt/d10/debts/'.$debtId.'/reject'],
            ['POST', '/mgmt/d10/debts/'.$debtId.'/cancel'],
            ['POST', '/mgmt/d10/debts/'.$debtId.'/due-date'],
            ['POST', '/mgmt/d10/debts/'.$debtId.'/payments'],
            ['POST', '/mgmt/d10/debts/'.$debtId.'/payments/'.$paymentId.'/reverse'],
            ['POST', '/mgmt/d10/suppliers/'.$supplierId.'/payments'],
        ];

        foreach (['manager', 'cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $user = $this->makeStaff($role);
            foreach ($routes as [$method, $uri]) {
                $this->actingAs($user)->json($method, $uri, [
                    'kind' => 'receivable', 'party_name' => 'X', 'amount' => 1, 'note' => 'x', 'method' => 'cash',
                    'reason' => 'x', 'reference' => 'x', 'request_key' => (string) Str::uuid(),
                ])->assertForbidden();
            }
        }

        $this->assertSame(1, DB::table('business_debts')->count());
        $this->assertSame(1, DB::table('debt_payments')->count());

        $accountant = $this->makeStaff('accountant');
        $this->actingAs($accountant)->get('/mgmt/d10')->assertOk();

        auth()->guard('web')->logout();
        $this->get('/mgmt/d10')->assertRedirect();
    }
}
