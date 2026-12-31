<?php

namespace Tests\Feature\E02;

use App\Models\User;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class E02PaidMemberCardTest extends TestCase
{
    use E02LoyaltyTestHelpers;
    use RefreshDatabase;

    private function openCashShift(User $user): int
    {
        return (int) DB::table('cash_shifts')->insertGetId([
            'opened_by' => $user->id,
            'opened_at' => now(),
            'opening_cash' => 500000,
            'status' => 'open',
            'open_marker' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function sellCard(User $cashier, string $phone, string $method = 'cash'): TestResponse
    {
        return $this->actingAs($cashier)->post('/crm/e02/paid-cards', [
            'phone' => $phone,
            'name' => 'Chị Lan',
            'method' => $method,
            'request_key' => (string) Str::uuid(),
        ]);
    }

    public function test_cashier_sells_card_in_cash_into_the_open_shift_and_creates_the_customer(): void
    {
        $cashier = $this->makeStaff('cashier');
        $shiftId = $this->openCashShift($cashier);

        $this->sellCard($cashier, '0912345678')->assertRedirect(route('e02.paid-cards'));

        $customer = DB::table('customers')->where('phone', '0912345678')->first();
        $this->assertNotNull($customer);
        $card = DB::table('member_cards')->where('customer_id', $customer->id)->first();
        $this->assertSame(150000, (int) $card->price);
        $this->assertSame(10000, (int) $card->daily_discount);
        $this->assertSame(now()->toDateString(), $card->starts_on);
        $this->assertSame(now()->addDays(364)->toDateString(), $card->expires_on);
        $this->assertDatabaseHas('cash_movements', ['cash_shift_id' => $shiftId, 'type' => 'in', 'amount' => 150000]);

        // A customer keeps a single active card.
        $this->sellCard($cashier, '0912345678')->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(1, DB::table('member_cards')->count());
    }

    public function test_cash_sale_needs_an_open_shift_and_transfer_sale_posts_an_income_voucher(): void
    {
        $cashier = $this->makeStaff('cashier');

        $this->sellCard($cashier, '0912345678')->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(0, DB::table('member_cards')->count());

        $this->sellCard($cashier, '0912345678', 'transfer')->assertRedirect();
        $this->assertDatabaseHas('finance_vouchers', ['direction' => 'in', 'category_code' => 'OTHER_INCOME', 'amount' => 150000]);
    }

    public function test_card_takes_ten_thousand_off_one_bill_per_day(): void
    {
        $cashier = $this->makeStaff('cashier');
        $this->openCashShift($cashier);
        $this->sellCard($cashier, '0912345678')->assertRedirect();
        $customerId = (int) DB::table('customers')->where('phone', '0912345678')->value('id');

        $first = $this->openOrder($customerId, 113000);
        $this->actingAs($cashier)->post("/crm/e02/orders/{$first}/paid-card", ['card' => '0912345678', 'request_key' => (string) Str::uuid()])
            ->assertRedirect();
        $summary = OrderLedger::summary(DB::table('orders')->find($first));
        $this->assertSame(10000, $summary['member_card_discount']);
        $this->assertSame(103000, $summary['payable']);

        // Second bill the same day: refused.
        $second = $this->openOrder($customerId, 50000);
        $this->actingAs($cashier)->post("/crm/e02/orders/{$second}/paid-card", ['card' => '0912345678', 'request_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasErrors();

        // Taking the card off the first bill gives the day's use back.
        $this->actingAs($cashier)->post("/crm/e02/orders/{$first}/paid-card/release")->assertRedirect();
        $this->assertSame(0, (int) DB::table('orders')->where('id', $first)->value('member_card_discount'));
        $code = (string) DB::table('member_cards')->value('code');
        $this->actingAs($cashier)->post("/crm/e02/orders/{$second}/paid-card", ['card' => $code, 'request_key' => (string) Str::uuid()])
            ->assertRedirect();
        $this->assertSame(10000, (int) DB::table('orders')->where('id', $second)->value('member_card_discount'));

        // Next day the card works again.
        $this->travel(1)->days();
        $third = $this->openOrder($customerId, 30000);
        $this->actingAs($cashier)->post("/crm/e02/orders/{$third}/paid-card", ['card' => $code, 'request_key' => (string) Str::uuid()])
            ->assertRedirect();
        $this->assertSame(10000, (int) DB::table('orders')->where('id', $third)->value('member_card_discount'));
    }

    public function test_discount_never_exceeds_the_amount_due_and_expired_cards_are_refused(): void
    {
        $cashier = $this->makeStaff('cashier');
        $this->sellCard($cashier, '0912345678', 'transfer')->assertRedirect();
        $customerId = (int) DB::table('customers')->where('phone', '0912345678')->value('id');

        $small = $this->openOrder($customerId, 8000);
        $this->actingAs($cashier)->post("/crm/e02/orders/{$small}/paid-card", ['card' => '0912345678', 'request_key' => (string) Str::uuid()])
            ->assertRedirect();
        $this->assertSame(8000, (int) DB::table('orders')->where('id', $small)->value('member_card_discount'));
        $this->assertSame(0, OrderLedger::summary(DB::table('orders')->find($small))['payable']);

        $this->travel(365)->days();
        $late = $this->openOrder($customerId, 30000);
        $this->actingAs($cashier)->post("/crm/e02/orders/{$late}/paid-card", ['card' => '0912345678', 'request_key' => (string) Str::uuid()])
            ->assertNotFound();
    }

    public function test_only_cashier_manager_or_owner_can_sell_or_apply_cards(): void
    {
        $barista = $this->makeStaff('barista');

        $this->sellCard($barista, '0912345678', 'transfer')->assertForbidden();
        $this->actingAs($barista)->get('/crm/e02/paid-cards')->assertForbidden();
    }

    public function test_paid_card_page_lists_sold_cards(): void
    {
        ShopSettings::save(['shop_name' => 'An Nam Café']);
        $cashier = $this->makeStaff('cashier');
        $this->sellCard($cashier, '0912345678', 'transfer')->assertRedirect();

        $this->actingAs($cashier)->get('/crm/e02/paid-cards')
            ->assertOk()
            ->assertSee('Thẻ thành viên An Nam')
            ->assertSee((string) DB::table('member_cards')->value('code'))
            ->assertSee('Còn hạn');
    }
}
