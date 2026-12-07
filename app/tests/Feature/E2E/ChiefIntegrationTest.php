<?php

namespace Tests\Feature\E2E;

use App\Domains\Management\Services\D07_Payroll\PayrollRuleService;
use App\Domains\Operations\Services\C04_Inventory\StocktakeScheduleService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use App\Domains\Shared\XlsxReader;
use App\Models\User;
use App\Support\Loyalty;
use App\Support\OrderLedger;
use App\Support\Stock;
use App\Support\Voucher;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoCafeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Chief integration checks for contract requests B04 (public webhook route) and C03 (Stock option deltas,
 * takeaway-only packaging, VND rounding without float).
 */
class ChiefIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_b04_webhook_route_is_public_without_csrf_and_verifies_signature(): void
    {
        DB::table('system_integrations')->insert([
            'kind' => 'payment_provider', 'name' => 'vietqr', 'active' => true,
            'config' => json_encode(['webhook_secret' => 'test-secret']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $body = json_encode(['transaction_id' => 'TX-1', 'payment_id' => 999999, 'amount' => 35000, 'status' => 'success']);

        $this->call('POST', '/pos/b04/webhook/vietqr', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => 'bad',
        ], $body)->assertStatus(401);

        $this->call('POST', '/pos/b04/webhook/unknown', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertStatus(404);

        $this->call('POST', '/pos/b04/webhook/vietqr', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
        ], $body)->assertOk()->assertJson(['result' => 'unknown_payment', 'payment_id' => 999999]);
    }

    public function test_stock_requirements_apply_option_deltas_and_skip_takeaway_packaging_for_dine_in(): void
    {
        $this->seed(DemoCafeSeeder::class);
        $productId = (int) DB::table('products')->value('id');
        DB::table('product_recipes')->where('product_id', $productId)->delete();
        $milk = DB::table('ingredients')->insertGetId(['name' => 'Sữa test', 'unit' => 'ml', 'stock_milli' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $cup = DB::table('ingredients')->insertGetId(['name' => 'Ly giấy test', 'unit' => 'cái', 'stock_milli' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_recipes')->insert([
            ['product_id' => $productId, 'ingredient_id' => $milk, 'quantity_milli' => 30000, 'takeaway' => false, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $productId, 'ingredient_id' => $cup, 'quantity_milli' => 1000, 'takeaway' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $groupId = DB::table('option_groups')->insertGetId(['name' => 'Sữa test', 'created_at' => now(), 'updated_at' => now()]);
        $lessMilk = DB::table('option_values')->insertGetId([
            'option_group_id' => $groupId, 'name' => 'Ít sữa', 'ingredient_id' => $milk, 'quantity_milli' => -10000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $noMilk = DB::table('option_values')->insertGetId([
            'option_group_id' => $groupId, 'name' => 'Không sữa', 'ingredient_id' => $milk, 'quantity_milli' => -50000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $dineIn = Stock::requirementsForItem((object) [
            'product_id' => $productId, 'quantity' => 2, 'channel' => 'dine_in', 'option_value_ids' => json_encode([$lessMilk]),
        ]);
        $takeaway = Stock::requirementsForItem((object) [
            'product_id' => $productId, 'quantity' => 2, 'channel' => 'takeaway', 'option_value_ids' => json_encode([$noMilk]),
        ]);

        $this->assertSame([$milk => 40000], $dineIn);
        $this->assertSame([$cup => 2000], $takeaway);
        $this->assertSame($dineIn, InventoryService::requirementsForItem((object) [
            'product_id' => $productId, 'quantity' => 2, 'channel' => 'dine_in', 'option_value_ids' => json_encode([$lessMilk]),
        ]));
    }

    public function test_c07_booking_deposit_covers_outstanding_without_counting_as_payment(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'active' => true]);
        $product = DB::table('products')->insertGetId(['name' => 'Cà phê cọc', 'category' => 'Cà phê', 'price' => 50000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 2]]])->assertRedirect();
        DB::table('order_items')->update(['status' => 'served']);
        $orderId = (int) DB::table('orders')->value('id');
        DB::table('orders')->where('id', $orderId)->update(['deposit_amount' => 30000]);

        $summary = OrderLedger::summary(DB::table('orders')->find($orderId));
        $this->assertSame(100000, $summary['payable']);
        $this->assertSame(30000, $summary['deposit']);
        $this->assertSame(70000, $summary['outstanding']);
        $this->assertSame(0, $summary['net_paid']);
        $this->assertSame('partial', $summary['status']);

        $url = '/pos/b04/orders/'.$orderId;
        $this->postJson($url.'/collect', ['method' => 'cash', 'amount' => 80000, 'tendered' => 80000, 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->postJson($url.'/collect', ['method' => 'cash', 'amount' => 70000, 'tendered' => 70000, 'request_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.completed', true);

        $summary = OrderLedger::summary(DB::table('orders')->find($orderId));
        $this->assertEquals(['outstanding' => 0, 'net_paid' => 70000, 'credit' => 0, 'status' => 'paid'], array_intersect_key($summary, array_flip(['outstanding', 'net_paid', 'credit', 'status'])));
        $this->assertSame(70000, (int) DB::table('payments')->where('order_id', $orderId)->sum('amount'));

        DB::table('orders')->where('id', $orderId)->update(['deposit_amount' => 150000]);
        $covered = OrderLedger::summary(DB::table('orders')->find($orderId));
        $this->assertSame(30000, $covered['deposit']);
        $this->assertSame(120000, $covered['deposit_unused']);
        $this->assertSame(0, $covered['credit']);
    }

    public function test_c04_stocktake_schedule_opens_one_periodic_session_per_due_date(): void
    {
        $this->seed(DemoCafeSeeder::class);
        $manager = User::factory()->create(['role' => 'manager', 'active' => true]);
        $keeper = User::factory()->create(['role' => 'warehouse', 'active' => true]);
        $warehouseId = (int) DB::table('warehouses')->where('active', true)->value('id');
        DB::table('ingredients')->insert(['name' => 'Hạt kiểm kê test', 'unit' => 'g', 'stock_milli' => 1000000, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $payload = ['warehouse_id' => $warehouseId, 'frequency' => 'monthly', 'day_of_period' => 15];

        $this->actingAs($keeper)->postJson('/ops/c04/stocktake-schedules', $payload)->assertForbidden();
        $this->actingAs($manager)->postJson('/ops/c04/stocktake-schedules', ['frequency' => 'weekly', 'day_of_period' => 9] + $payload)->assertStatus(422);
        $scheduleId = $this->actingAs($manager)->postJson('/ops/c04/stocktake-schedules', $payload)->assertCreated()->json('schedule_id');

        $service = app(StocktakeScheduleService::class);
        $this->assertSame(0, $service->openDue(CarbonImmutable::parse('2026-12-14')));
        $this->assertSame(1, $service->openDue(CarbonImmutable::parse('2026-12-15')));
        $this->assertSame(0, $service->openDue(CarbonImmutable::parse('2026-12-15')));

        $stocktake = DB::table('stocktakes')->where('stocktake_schedule_id', $scheduleId)->first();
        $this->assertSame('periodic', $stocktake->kind);
        $this->assertSame('counting', $stocktake->status);
        $this->assertSame('2026-12-15', substr((string) $stocktake->scheduled_for, 0, 10));
        $this->assertSame((int) $manager->id, (int) $stocktake->created_by);
        $this->assertNotEmpty(json_decode((string) $stocktake->scope, true)['ingredient_ids']);
        $this->assertGreaterThan(0, DB::table('stocktake_lines')->where('stocktake_id', $stocktake->id)->count());

        $this->actingAs($manager)->get('/ops/c04/stocktakes')->assertOk()->assertSee('Lịch kiểm kê định kỳ')->assertSee('Hằng tháng');
        $this->actingAs($manager)->postJson('/ops/c04/stocktake-schedules/'.$scheduleId.'/deactivate')->assertOk();
        $this->assertSame(0, $service->openDue(CarbonImmutable::parse('2027-01-15')));
    }

    public function test_d07_payroll_rules_and_period_entries_live_in_dedicated_tables(): void
    {
        $branchId = RbacService::defaultBranchId();
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => $branchId, 'active' => true, 'two_factor_confirmed_at' => now()]);
        $barista = User::factory()->create(['role' => 'barista', 'branch_id' => $branchId, 'active' => true]);
        DB::table('employees')->insert(['user_id' => $barista->id, 'branch_id' => $branchId, 'code' => 'NV-CHIEF', 'full_name' => 'Pha chế Chief', 'department' => 'barista', 'employment_type' => 'full_time', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $auditBefore = DB::table('audit_logs')->count();

        $this->actingAs($owner)->postJson('/mgmt/d07/rules/rates', ['request_key' => (string) Str::uuid(), 'user_id' => $barista->id, 'pay_basis' => 'hourly', 'hourly_rate' => 30000, 'overtime_multiplier_pct' => 150, 'effective_date' => '2026-12-01'])->assertCreated();
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/rates', ['request_key' => (string) Str::uuid(), 'user_id' => $barista->id, 'pay_basis' => 'hourly', 'hourly_rate' => 50000, 'overtime_multiplier_pct' => 200, 'effective_date' => '2027-01-01'])->assertCreated();
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/bonuses', ['request_key' => (string) Str::uuid(), 'period' => '2026-12', 'branch_id' => $branchId, 'user_id' => $barista->id, 'amount' => 100000, 'reason' => 'Thưởng tháng 12'])->assertCreated();
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/advances', ['request_key' => (string) Str::uuid(), 'period' => '2026-12', 'branch_id' => $branchId, 'user_id' => $barista->id, 'amount' => 70000])->assertCreated();

        $this->assertSame(2, DB::table('payroll_employee_rules')->where('scope', 'employee')->where('user_id', $barista->id)->count());
        $this->assertDatabaseHas('payroll_period_entries', ['kind' => 'bonus', 'period' => '2026-12', 'user_id' => $barista->id, 'amount' => 100000, 'reason' => 'Thưởng tháng 12', 'status' => 'active']);
        $this->assertSame(4, DB::table('audit_logs')->count() - $auditBefore, 'Mỗi thao tác vẫn ghi đúng một dòng audit.');

        $rules = app(PayrollRuleService::class);
        $this->assertSame(30000, $rules->resolveEffectiveRateForUser($barista->id, $branchId, '2026-12-31')['hourly_rate']);
        $this->assertSame(50000, $rules->resolveEffectiveRateForUser($barista->id, $branchId, '2027-01-31')['hourly_rate']);
        $this->assertSame(70000, $rules->advanceBalanceForUser($barista->id, $branchId, '2026-12')['remaining_advance']);

        $bonusId = (int) DB::table('payroll_period_entries')->where('kind', 'bonus')->value('id');
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/entries/'.$bonusId.'/cancel', ['reason' => 'Nhập nhầm'])->assertOk();
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/entries/'.$bonusId.'/cancel', ['reason' => 'Lần hai'])->assertStatus(409);
        $this->assertDatabaseHas('payroll_period_entries', ['id' => $bonusId, 'status' => 'cancelled', 'cancelled_by' => $owner->id]);
        $this->assertCount(0, $rules->listPeriodEntries('2026-12', $branchId)['bonuses']);
    }

    public function test_d08_voucher_metadata_and_recurring_templates_use_real_columns(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => RbacService::defaultBranchId(), 'active' => true, 'two_factor_confirmed_at' => now()]);
        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $this->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out', 'category_code' => 'UTILITIES', 'amount' => 750000, 'fund' => 'bank',
            'description' => 'Tiền điện tháng 12', 'counterparty' => 'EVN', 'invoice_no' => 'HD-001', 'occurred_at' => '2026-12-05', 'action' => 'post',
        ])->assertSuccessful();
        $voucher = DB::table('finance_vouchers')->orderByDesc('id')->first();
        $this->assertSame('posted', $voucher->status);
        $this->assertStringStartsWith('PC', (string) $voucher->voucher_code);
        $this->assertSame(['EVN', 'HD-001', '2026-12-05'], [$voucher->counterparty, $voucher->invoice_no, substr((string) $voucher->occurred_at, 0, 10)]);
        $this->assertSame((int) $owner->id, (int) $voucher->approved_by);
        $this->assertSame(0, DB::table('document_records')->where('file_path', 'like', 'd08://%')->count());

        $this->postJson('/mgmt/d08/recurring', [
            'title' => 'Thuê mặt bằng', 'direction' => 'out', 'category_code' => 'RENT', 'amount' => 10000000, 'fund' => 'bank',
            'frequency' => 'monthly', 'next_due_date' => now()->toDateString(),
        ])->assertCreated();
        $templateId = (int) DB::table('finance_recurring_templates')->value('id');
        $this->postJson('/mgmt/d08/recurring/generate-due')->assertCreated();
        $draft = DB::table('finance_vouchers')->where('recurring_template_id', $templateId)->first();
        $this->assertSame('draft', $draft->status);
        $this->assertSame(1, (int) DB::table('finance_recurring_templates')->where('id', $templateId)->value('generated_count'));
        $this->assertSame(now()->addMonthNoOverflow()->toDateString(), substr((string) DB::table('finance_recurring_templates')->where('id', $templateId)->value('next_due_date'), 0, 10));
    }

    public function test_d10_debts_use_credit_limit_approver_and_payment_links_and_payments_cannot_vanish(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => RbacService::defaultBranchId(), 'active' => true, 'two_factor_confirmed_at' => now()]);
        $accountant = User::factory()->create(['role' => 'accountant', 'branch_id' => RbacService::defaultBranchId(), 'active' => true]);
        $customerId = (int) DB::table('customers')->insertGetId(['name' => 'Công ty Hoa Sen', 'email' => 'hoasen@example.test', 'password' => 'x', 'credit_limit' => 1000000, 'created_at' => now(), 'updated_at' => now()]);
        $noCredit = (int) DB::table('customers')->insertGetId(['name' => 'Khách lẻ', 'email' => 'le@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $debt = fn (User $actor, int $customer, int $amount) => $this->actingAs($actor)->postJson('/mgmt/d10/debts', [
            'kind' => 'receivable', 'party_name' => 'Công ty Hoa Sen', 'customer_id' => $customer, 'amount' => $amount,
            'note' => 'Tiệc công ty', 'document_ref' => 'HD-777', 'request_key' => (string) Str::uuid(),
        ]);

        $debt($owner, $noCredit, 1000)->assertStatus(409);
        $debtId = (int) $debt($owner, $customerId, 700000)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('business_debts', ['id' => $debtId, 'customer_id' => $customerId, 'document_ref' => 'HD-777', 'approved_by' => $owner->id, 'status' => 'open']);
        $debt($owner, $customerId, 400000)->assertStatus(409);

        $pendingId = (int) $debt($accountant, $customerId, 300000)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('business_debts', ['id' => $pendingId, 'status' => 'pending_approval', 'approved_by' => null]);
        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$pendingId.'/approve')->assertOk();
        $this->assertDatabaseHas('business_debts', ['id' => $pendingId, 'status' => 'open', 'approved_by' => $owner->id]);

        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/payments', ['amount' => 200000, 'method' => 'transfer', 'request_key' => (string) Str::uuid()])->assertSuccessful();
        $payment = DB::table('debt_payments')->where('business_debt_id', $debtId)->first();
        $this->assertSame((int) DB::table('finance_vouchers')->where('source_key', 'd10:debt_payment:'.$payment->id)->value('id'), (int) $payment->finance_voucher_id);
        $this->actingAs($owner)->postJson('/mgmt/d10/debts/'.$debtId.'/payments/'.$payment->id.'/reverse', ['reason' => 'Nhầm', 'request_key' => (string) Str::uuid()])->assertSuccessful();
        $this->assertDatabaseHas('debt_payments', ['business_debt_id' => $debtId, 'reversal_of_id' => $payment->id, 'method' => 'reversal']);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('business_debts')->where('id', $debtId)->delete();
    }

    public function test_d11_asset_code_maintenance_links_and_disposal_facts_use_real_columns(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => RbacService::defaultBranchId(), 'active' => true, 'two_factor_confirmed_at' => now()]);
        $assetId = (int) $this->actingAs($owner)->postJson('/mgmt/d11/assets', [
            'name' => 'Máy xay Mazzer', 'category' => 'espresso_machine', 'acquired_on' => now()->subMonths(3)->toDateString(),
            'quantity' => 1, 'cost' => 12000000, 'residual_value' => 0, 'status' => 'in_use', 'payment' => 'none', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->assertSame('TS-'.str_pad((string) $assetId, 6, '0', STR_PAD_LEFT), DB::table('business_assets')->where('id', $assetId)->value('code'));

        $schedule = fn () => (int) $this->postJson('/mgmt/d11/assets/'.$assetId.'/maintenances', [
            'kind' => 'repair', 'scheduled_on' => now()->toDateString(), 'note' => 'Lưỡi xay mòn', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $repairId = $schedule();
        $this->assertDatabaseHas('asset_maintenances', ['id' => $repairId, 'created_by' => $owner->id, 'issue' => 'Lưỡi xay mòn']);
        $this->postJson('/mgmt/d11/maintenances/'.$repairId.'/complete', ['completed_on' => now()->toDateString()])->assertOk();
        $this->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 800000, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertSuccessful();
        $voucherId = (int) DB::table('finance_vouchers')->where('source_key', 'd11:maintenance:'.$repairId)->value('id');
        $this->assertSame($voucherId, (int) DB::table('asset_maintenances')->where('id', $repairId)->value('finance_voucher_id'));

        $cancelId = $schedule();
        $this->postJson('/mgmt/d11/maintenances/'.$cancelId.'/cancel', ['reason' => 'Đổi nhà sửa'])->assertOk();
        $this->assertDatabaseHas('asset_maintenances', ['id' => $cancelId, 'status' => 'cancelled', 'cancel_reason' => 'Đổi nhà sửa']);

        $this->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', [
            'disposed_on' => now()->toDateString(), 'proceeds' => 3000000, 'method' => 'cash', 'reason' => 'Thay máy mới', 'request_key' => (string) Str::uuid(),
        ])->assertSuccessful();
        $asset = DB::table('business_assets')->find($assetId);
        $this->assertSame(['disposed', 3000000, 'Thay máy mới', (int) $owner->id], [$asset->status, (int) $asset->disposal_proceeds, $asset->disposal_reason, (int) $asset->disposed_by]);
        $this->assertNotNull($asset->disposal_book_value);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('business_assets')->where('id', $assetId)->delete();
    }

    public function test_round_vnd_rounds_half_away_from_zero_without_float(): void
    {
        $this->assertSame(12346, InventoryService::roundVnd('12345.5000'));
        $this->assertSame(12345, InventoryService::roundVnd('12345.4999'));
        $this->assertSame(-12346, InventoryService::roundVnd('-12345.5000'));
        $this->assertSame(9007199254740993, InventoryService::roundVnd('9007199254740992.5000'));
    }

    public function test_e01_e02_chief_loyalty_ledger_tier_merged_login_voucher_guard_and_shared_xlsx_reader(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => RbacService::defaultBranchId(), 'active' => true, 'two_factor_confirmed_at' => now()]);
        $primaryId = (int) DB::table('customers')->insertGetId([
            'name' => 'Khách Chính', 'email' => 'chinh@annam.test', 'phone' => '0901112223',
            'password' => bcrypt('SecretPass123!'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mergedId = (int) DB::table('customers')->insertGetId([
            'name' => 'Khách Phụ', 'email' => 'phu@annam.test', 'phone' => '0901112224',
            'password' => bcrypt('SecretPass123!'), 'merged_into_id' => $primaryId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // 1. Phone-only customer allowed (nullable email/password).
        $phoneOnlyId = (int) DB::table('customers')->insertGetId([
            'name' => 'Khách Quầy SĐT', 'phone' => '0908889990', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertDatabaseHas('customers', ['id' => $phoneOnlyId, 'email' => null, 'password' => null]);

        // 2. A08 blocks merged customer login.
        $this->post('/tai-khoan/dang-nhap', ['email' => 'phu@annam.test', 'password' => 'SecretPass123!'])
            ->assertRedirect();
        $this->assertGuest('customer');

        // 3. Loyalty reads loyalty_programs, respects loyalty_excluded, never overwrites tier, and keeps ledger == balance on shortfall.
        DB::table('loyalty_programs')->insert([
            'name' => 'Chương trình 2027', 'earn_vnd_per_point' => 10000, 'earn_base' => 'net_paid', 'earn_rounding' => 'down',
            'point_value_vnd' => 100, 'min_redeem_points' => 5, 'max_order_percent' => 50, 'points_valid_months' => 6,
            'active' => true, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $catId = (int) DB::table('categories')->insertGetId(['name' => 'Đồ uống', 'code' => 'DRINK', 'slug' => 'do-uong', 'created_at' => now(), 'updated_at' => now()]);
        $okProd = (int) DB::table('products')->insertGetId(['name' => 'Phin Sữa', 'category_id' => $catId, 'category' => 'Đồ uống', 'price' => 50000, 'available' => true, 'loyalty_excluded' => false, 'created_at' => now(), 'updated_at' => now()]);
        $exProd = (int) DB::table('products')->insertGetId(['name' => 'Nước đóng chai', 'category_id' => $catId, 'category' => 'Đồ uống', 'price' => 20000, 'available' => true, 'loyalty_excluded' => true, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('customer_loyalty')->insert([
            'customer_id' => $primaryId, 'points' => 0, 'lifetime_points' => 0, 'tier' => 'custom_vip',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $orderId = (int) DB::table('orders')->insertGetId(['channel' => 'takeaway', 'customer_id' => $primaryId, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        $batchId = (int) DB::table('order_batches')->insertGetId(['order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(32), 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert([
            ['order_batch_id' => $batchId, 'product_id' => $okProd, 'name_snapshot' => 'Phin Sữa', 'unit_price' => 50000, 'quantity' => 1, 'line_total' => 50000, 'status' => 'served', 'created_at' => now(), 'updated_at' => now()],
            ['order_batch_id' => $batchId, 'product_id' => $exProd, 'name_snapshot' => 'Nước đóng chai', 'unit_price' => 20000, 'quantity' => 1, 'line_total' => 20000, 'status' => 'served', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('payments')->insert(['order_id' => $orderId, 'user_id' => $owner->id, 'method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid(), 'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now()]);

        // Eligible = 70000 - 20000 = 50000 / 10000 = 5 points; tier custom_vip must stay intact.
        $awarded = Loyalty::awardForCompletedOrder($orderId);
        $this->assertSame(5, $awarded);
        $this->assertDatabaseHas('customer_loyalty', ['customer_id' => $primaryId, 'points' => 5, 'tier' => 'custom_vip']);

        // Spend 3 points (balance=2), then refund 50000 (wants 5 points) -> caps at 2, ledger == balance == 0.
        DB::table('customer_loyalty')->where('customer_id', $primaryId)->update(['points' => 2]);
        DB::table('loyalty_transactions')->insert(['customer_id' => $primaryId, 'kind' => 'redeem', 'points' => -3, 'note' => 'Dùng thử', 'source_key' => 'chief-test-spend', 'created_at' => now(), 'updated_at' => now()]);
        $refundId = (int) DB::table('refunds')->insertGetId(['order_id' => $orderId, 'user_id' => $owner->id, 'method' => 'cash', 'amount' => 50000, 'revenue_adjustment' => 50000, 'reason' => 'Hoàn tiền', 'request_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $reversed = Loyalty::reverseForRefund($refundId, $primaryId, 50000);
        $this->assertSame(2, $reversed);
        $this->assertSame(0, (int) DB::table('customer_loyalty')->where('customer_id', $primaryId)->value('points'));
        $this->assertSame(0, (int) DB::table('loyalty_transactions')->where('customer_id', $primaryId)->sum('points'));

        // 4. Voucher::validateCode checks assigned_customer_id and max_discount.
        DB::table('marketing_vouchers')->insert([
            'code' => 'VIPONLY50', 'name' => 'Ưu đãi riêng', 'type' => 'percent', 'value' => 50, 'max_discount' => 20000,
            'min_order' => 0, 'usage_limit' => 5, 'per_customer_limit' => 1, 'active' => true,
            'assigned_customer_id' => $primaryId, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse(Voucher::validateCode('VIPONLY50', 100000, null)['ok']);
        $this->assertFalse(Voucher::validateCode('VIPONLY50', 100000, $phoneOnlyId)['ok']);
        $okVoucher = Voucher::validateCode('VIPONLY50', 100000, $primaryId);
        $this->assertTrue($okVoucher['ok']);
        $this->assertSame(20000, $okVoucher['discount']);

        // 5. Shared XlsxReader reads pure PHP XLSX without extra packages.
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'chief_xlsx_');
        $zip = new \ZipArchive();
        $zip->open($tmpXlsx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>name</t></si><si><t>Khách XLSX</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row><row r="2"><c r="A2" t="s"><v>1</v></c></row></sheetData></worksheet>');
        $zip->close();
        $matrix = XlsxReader::readMatrix($tmpXlsx);
        @unlink($tmpXlsx);
        $this->assertSame([['name'], ['Khách XLSX']], $matrix);
    }
}
