<?php

namespace Tests\Feature\B06;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashShiftTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function openShift(User $cashier, int $opening = 500000): int
    {
        return (int) $this->actingAs($cashier)->postJson('/pos/b06/open', [
            'opening_cash' => $opening,
            'confirm_count' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');
    }

    public function test_b06_open_requires_count_confirmation_and_is_idempotent(): void
    {
        $cashier = $this->makeStaff('cashier');

        $this->actingAs($cashier)->postJson('/pos/b06/open', [
            'opening_cash' => 300000, 'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $key = (string) Str::uuid();
        $payload = ['denominations' => [100000 => 2, 50000 => 2], 'confirm_count' => 1, 'idempotency_key' => $key];
        $this->actingAs($cashier)->postJson('/pos/b06/open', $payload)->assertCreated();
        $this->actingAs($cashier)->postJson('/pos/b06/open', $payload)->assertOk();

        $this->assertSame(1, DB::table('cash_shifts')->count());
        $this->assertSame(300000, (int) DB::table('cash_shifts')->value('opening_cash'));

        $this->actingAs($cashier)->postJson('/pos/b06/open', [
            'opening_cash' => 1000, 'confirm_count' => 1, 'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        $this->actingAs($cashier)->get('/pos/b06')->assertOk()->assertSee('Tiền mặt dự kiến trong két')->assertSee('300.000');
    }

    public function test_b06_sales_and_movements_feed_expected_cash(): void
    {
        $cashier = $this->makeStaff('cashier');
        $shiftId = $this->openShift($cashier);

        $product = DB::table('products')->insertGetId(['name' => 'Cà phê ca', 'category' => 'Cà phê', 'price' => 40000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 1]]])->assertRedirect();
        $order = DB::table('orders')->first();
        DB::table('order_items')->update(['status' => 'served']);
        $this->post('/staff/orders/'.$order->id.'/pay', ['method' => 'cash', 'amount' => 40000, 'request_key' => (string) Str::uuid()])->assertRedirect();

        $this->postJson('/pos/b06/'.$shiftId.'/movement', [
            'kind' => 'other_in', 'amount' => 20000, 'reason' => 'Bán ly giấy', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $key = (string) Str::uuid();
        $expense = ['kind' => 'expense', 'amount' => 60000, 'reason' => 'Mua đá', 'idempotency_key' => $key];
        $this->postJson('/pos/b06/'.$shiftId.'/movement', $expense)->assertCreated();
        $this->postJson('/pos/b06/'.$shiftId.'/movement', $expense)->assertOk();

        $this->getJson('/pos/b06')
            ->assertOk()
            ->assertJsonPath('summary.cash_sales', 40000)
            ->assertJsonPath('summary.other_in', 20000)
            ->assertJsonPath('summary.expense', 60000)
            ->assertJsonPath('summary.expected', 500000);
    }

    public function test_b06_large_expense_needs_manager_and_handover_needs_counterpart(): void
    {
        $cashier = $this->makeStaff('cashier');
        $shiftId = $this->openShift($cashier, 3000000);

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/movement', [
            'kind' => 'expense', 'amount' => 2000000, 'reason' => 'Sửa máy', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/movement', [
            'kind' => 'handover_out', 'amount' => 100000, 'reason' => 'Nộp quỹ', 'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/movement', [
            'kind' => 'expense', 'amount' => 5000000, 'reason' => 'Quá két', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $manager = $this->makeStaff('manager');
        $this->actingAs($manager)->postJson('/pos/b06/'.$shiftId.'/movement', [
            'kind' => 'expense', 'amount' => 2000000, 'reason' => 'Sửa máy', 'voucher_ref' => 'PC-001', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
    }

    public function test_b06_close_requires_reason_when_cash_differs_and_locks_shift(): void
    {
        $cashier = $this->makeStaff('cashier');
        $shiftId = $this->openShift($cashier, 200000);

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/close', [
            'counted_cash' => 190000, 'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/close', [
            'counted_cash' => 190000, 'close_note' => 'Thối nhầm', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.difference', -10000);

        $shift = DB::table('cash_shifts')->find($shiftId);
        $this->assertSame('closed', $shift->status);
        $this->assertNotNull($shift->close_snapshot);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.closed', 'subject_id' => $shiftId]);

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/movement', [
            'kind' => 'other_in', 'amount' => 1000, 'reason' => 'Sau chốt', 'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        $this->actingAs($cashier)->get('/pos/b06/'.$shiftId.'/print')->assertOk()->assertSee('190.000')->assertSee('Thối nhầm');
    }

    public function test_b06_review_and_adjustment_need_a_second_person(): void
    {
        $manager = $this->makeStaff('manager');
        $otherManager = $this->makeStaff('manager');
        $accountant = $this->makeStaff('accountant');
        $cashier = $this->makeStaff('cashier');
        $shiftId = $this->openShift($manager, 100000);
        $this->actingAs($manager)->postJson('/pos/b06/'.$shiftId.'/close', [
            'counted_cash' => 100000, 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/review', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($manager)->postJson('/pos/b06/'.$shiftId.'/review', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($otherManager)->postJson('/pos/b06/'.$shiftId.'/review', ['decision' => 'approve'])->assertOk();
        $this->assertNotNull(DB::table('cash_shifts')->where('id', $shiftId)->value('approved_at'));

        $adjustmentId = $this->actingAs($accountant)->postJson('/pos/b06/'.$shiftId.'/adjustments', [
            'amount_delta' => 5000, 'reason' => 'Tìm thấy tiền kẹt két', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.adjustment_id');
        $this->actingAs($cashier)->postJson('/pos/b06/'.$shiftId.'/adjustments', [
            'amount_delta' => 5000, 'reason' => 'Không có quyền', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $this->actingAs($manager)->postJson('/pos/b06/adjustments/'.$adjustmentId, ['decision' => 'approve'])->assertOk();
        $this->assertSame(0, (int) DB::table('cash_shifts')->where('id', $shiftId)->value('difference'));
        $this->actingAs($manager)->getJson('/pos/b06/'.$shiftId)->assertOk()->assertJsonPath('adjustment_totals.approved_delta', 5000);
    }

    public function test_b06_history_scopes_cashiers_to_own_shifts_and_alerts_overdue(): void
    {
        $first = $this->makeStaff('cashier');
        $second = $this->makeStaff('cashier');
        $manager = $this->makeStaff('manager');
        $firstShift = $this->openShift($first, 100000);
        $this->actingAs($first)->postJson('/pos/b06/'.$firstShift.'/close', ['counted_cash' => 100000, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $secondShift = $this->openShift($second, 100000);
        DB::table('cash_shifts')->where('id', $secondShift)->update(['opened_at' => now()->subHours(20)]);

        $this->actingAs($first)->getJson('/pos/b06/history')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($first)->getJson('/pos/b06/'.$secondShift)->assertForbidden();
        $this->actingAs($manager)->getJson('/pos/b06/history')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($manager)->getJson('/pos/b06/history?status=open')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($manager)->get('/pos/b06/history')->assertOk();

        $this->actingAs($manager)->getJson('/pos/b06/alerts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $secondShift);
        $this->actingAs($first)->getJson('/pos/b06/alerts')->assertForbidden();
        $this->actingAs($manager)->get('/pos/b06/'.$secondShift.'/print')->assertStatus(409);
    }

    public function test_b06_roles_without_cash_access_get_403(): void
    {
        foreach (['barista', 'waiter'] as $role) {
            $staff = $this->makeStaff($role);
            $this->actingAs($staff)->get('/pos/b06')->assertForbidden();
            $this->actingAs($staff)->postJson('/pos/b06/open', [
                'opening_cash' => 1000, 'confirm_count' => 1, 'idempotency_key' => (string) Str::uuid(),
            ])->assertForbidden();
        }

        $accountant = $this->makeStaff('accountant');
        $this->actingAs($accountant)->get('/pos/b06')->assertOk();
        $this->actingAs($accountant)->postJson('/pos/b06/open', [
            'opening_cash' => 1000, 'confirm_count' => 1, 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->assertSame(0, DB::table('cash_shifts')->count());
    }
}
