<?php

namespace Tests\Feature\B04;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentTest extends TestCase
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

    /**
     * Mở ca và tạo đơn mang đi 2 × 50.000 ₫ đã giao món, chưa thu tiền.
     */
    private function servedOrder(User $cashier): object
    {
        $product = DB::table('products')->insertGetId(['name' => 'Cà phê thanh toán', 'category' => 'Cà phê', 'price' => 50000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 2]]])->assertRedirect();
        DB::table('order_items')->update(['status' => 'served']);

        return DB::table('orders')->first();
    }

    public function test_b04_cash_partial_and_multi_method_payments_complete_order_once(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->servedOrder($cashier);
        $url = '/pos/b04/orders/'.$order->id;
        $key = (string) Str::uuid();

        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'cash', 'amount' => 30000, 'tendered' => 20000, 'request_key' => (string) Str::uuid()])->assertStatus(422);

        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'cash', 'amount' => 40000, 'tendered' => 50000, 'request_key' => $key])
            ->assertCreated()
            ->assertJsonPath('data.change', 10000)
            ->assertJsonPath('data.outstanding', 60000)
            ->assertJsonPath('data.completed', false);
        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'cash', 'amount' => 40000, 'tendered' => 50000, 'request_key' => $key])->assertCreated();
        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'cash', 'amount' => 45000, 'request_key' => $key])->assertStatus(409);
        $this->assertSame(1, DB::table('payments')->count());

        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'card', 'amount' => 60000, 'reference' => '4111111111111111', 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'card', 'amount' => 70000, 'reference' => 'APR123', 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'card', 'amount' => 60000, 'reference' => 'APR123', 'request_key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.completed', true);

        $this->assertSame('completed', DB::table('orders')->where('id', $order->id)->value('status'));
        $this->actingAs($cashier)->getJson($url)->assertOk()->assertJsonPath('summary.outstanding', 0)->assertJsonCount(2, 'payments');
        $this->actingAs($cashier)->get($url)->assertOk()->assertSee('Lịch sử thanh toán')->assertSee('APR123');
    }

    public function test_b04_transfer_stays_pending_until_matching_amount_is_confirmed(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->servedOrder($cashier);
        $url = '/pos/b04/orders/'.$order->id;
        $key = (string) Str::uuid();

        $paymentId = $this->actingAs($cashier)->postJson($url.'/attempts', ['method' => 'transfer', 'request_key' => $key])
            ->assertCreated()->assertJsonPath('data.amount', 100000)->json('data.payment_id');
        $this->actingAs($cashier)->postJson($url.'/attempts', ['method' => 'transfer', 'request_key' => $key])->assertOk();
        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'transfer', 'amount' => 100000, 'request_key' => (string) Str::uuid()])->assertStatus(422);

        $this->actingAs($cashier)->postJson($url.'/attempts/'.$paymentId.'/confirm', ['reference' => 'FT001', 'received_amount' => 90000])
            ->assertOk()->assertJsonPath('data.status', 'amount_mismatch');
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'pending', 'reconcile_status' => 'mismatch']);

        $manager = $this->makeStaff('manager');
        $this->actingAs($manager)->getJson('/pos/b04/reconcile?state=mismatch')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($cashier)->postJson($url.'/attempts/'.$paymentId.'/confirm', ['reference' => 'FT001', 'received_amount' => 100000])
            ->assertOk()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.completed', true);
        $this->actingAs($cashier)->postJson($url.'/attempts/'.$paymentId.'/confirm', ['reference' => 'FT001', 'received_amount' => 100000])->assertOk();
        $this->assertSame(1, DB::table('payments')->where('status', 'succeeded')->count());
        $this->actingAs($manager)->getJson('/pos/b04/reconcile?state=matched')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_b04_failed_attempt_keeps_reason_and_allows_new_attempt(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->servedOrder($cashier);
        $url = '/pos/b04/orders/'.$order->id;
        $paymentId = $this->actingAs($cashier)->postJson($url.'/attempts', ['method' => 'ewallet', 'request_key' => (string) Str::uuid()])->json('data.payment_id');

        $this->actingAs($cashier)->postJson($url.'/attempts/'.$paymentId.'/fail', ['status' => 'failed', 'error_code' => 'TIMEOUT', 'reason' => 'Ví không phản hồi'])->assertOk();
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'failed', 'failure_reason' => '[TIMEOUT] Ví không phản hồi']);
        $this->actingAs($cashier)->postJson($url.'/attempts/'.$paymentId.'/confirm', ['reference' => 'X1', 'received_amount' => 100000])->assertStatus(409);

        $this->actingAs($cashier)->postJson($url.'/attempts', ['method' => 'ewallet', 'request_key' => (string) Str::uuid()])->assertCreated();
    }

    public function test_b04_discount_surcharge_and_split_are_computed_on_server(): void
    {
        $cashier = $this->makeStaff('cashier');
        $owner = $this->makeStaff('owner');
        $order = $this->servedOrder($cashier);
        $url = '/pos/b04/orders/'.$order->id;

        $this->actingAs($cashier)->postJson($url.'/discount', ['type' => 'percent', 'value' => 10])->assertStatus(422);
        $this->actingAs($cashier)->postJson($url.'/discount', ['type' => 'percent', 'value' => 90, 'reason' => 'Khách quen'])->assertForbidden();
        $this->actingAs($owner)->postJson($url.'/discount', ['type' => 'amount', 'value' => 200000, 'reason' => 'Quá tiền'])->assertStatus(422);
        $this->actingAs($owner)->postJson($url.'/discount', ['type' => 'percent', 'value' => 10, 'reason' => 'Khách quen'])
            ->assertOk()->assertJsonPath('data.discount', 10000)->assertJsonPath('data.outstanding', 90000);

        $this->actingAs($cashier)->postJson($url.'/surcharge', ['type' => 'amount', 'value' => 5000, 'reason' => 'Phụ thu lễ'])
            ->assertOk()->assertJsonPath('data.outstanding', 95000);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.discounted', 'subject_id' => $order->id]);

        $this->actingAs($cashier)->postJson($url.'/split', ['mode' => 'guests', 'guests' => 3])
            ->assertOk()->assertJsonPath('data.shares', [31667, 31667, 31666]);
        $lineId = (int) DB::table('order_items')->value('id');
        $this->actingAs($cashier)->postJson($url.'/split', ['mode' => 'items', 'groups' => [[$lineId]]])
            ->assertOk()->assertJsonPath('data.groups.0.amount', 95000)->assertJsonPath('data.unassigned', 0);
    }

    public function test_b04_refund_needs_reason_and_cannot_exceed_paid_amount(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->servedOrder($cashier);
        $url = '/pos/b04/orders/'.$order->id;
        $this->actingAs($cashier)->postJson($url.'/collect', ['method' => 'cash', 'amount' => 100000, 'request_key' => (string) Str::uuid()])->assertCreated();

        $this->actingAs($cashier)->postJson($url.'/refund', ['method' => 'cash', 'amount' => 20000, 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($cashier)->postJson($url.'/refund', ['method' => 'cash', 'amount' => 200000, 'reason' => 'Quá số', 'request_key' => (string) Str::uuid()])->assertStatus(422);

        $key = (string) Str::uuid();
        $this->actingAs($cashier)->postJson($url.'/refund', ['method' => 'cash', 'amount' => 20000, 'reason' => 'Đổ ly', 'request_key' => $key])->assertCreated();
        $this->actingAs($cashier)->postJson($url.'/refund', ['method' => 'cash', 'amount' => 20000, 'reason' => 'Đổ ly', 'request_key' => $key])->assertCreated();
        $this->assertSame(1, DB::table('refunds')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.refunded', 'subject_id' => $order->id]);
    }

    public function test_b04_roles_without_payment_rights_get_403(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->servedOrder($cashier);
        $url = '/pos/b04/orders/'.$order->id;

        foreach (['barista', 'waiter', 'accountant'] as $role) {
            $staff = $this->makeStaff($role);
            $this->actingAs($staff)->postJson($url.'/collect', ['method' => 'cash', 'amount' => 100000, 'request_key' => (string) Str::uuid()])->assertForbidden();
            $this->actingAs($staff)->postJson($url.'/refund', ['method' => 'cash', 'amount' => 1000, 'reason' => 'x', 'request_key' => (string) Str::uuid()])->assertForbidden();
            $this->actingAs($staff)->postJson($url.'/discount', ['type' => 'amount', 'value' => 1000, 'reason' => 'x'])->assertForbidden();
        }
        $this->actingAs($this->makeStaff('accountant'))->getJson($url)->assertOk();
        $this->get($url)->assertOk()->assertSee('Mang đi #1')->assertSee('Đang xử lý')->assertSee('2 × Cà phê thanh toán')->assertDontSee($order->created_at);
        $this->actingAs($cashier)->getJson('/pos/b04/reconcile')->assertForbidden();
        $this->assertSame(0, DB::table('payments')->count());
    }
}
