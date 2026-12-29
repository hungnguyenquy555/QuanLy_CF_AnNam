<?php

namespace Tests\Feature\B04;

use App\Models\User;
use App\Support\OrderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A voucher typed at the counter or on the website lowers the bill by the right amount (B04.16, E04).
 */
class VoucherAtCounterTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->productId = (int) DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa', 'category' => 'Cà phê', 'price' => 50000, 'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->cashier = $this->staff('cashier');
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function voucher(string $code, array $values = []): int
    {
        return (int) DB::table('marketing_vouchers')->insertGetId($values + [
            'code' => $code, 'name' => 'Voucher '.$code, 'type' => 'percent', 'value' => 10, 'min_order' => 0,
            'usage_limit' => null, 'per_customer_limit' => 1, 'active' => true,
            'created_by' => User::factory()->create(['role' => 'owner'])->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function customer(string $phone): int
    {
        return (int) DB::table('customers')->insertGetId([
            'name' => 'Khách '.$phone, 'phone' => $phone, 'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function takeaway(int $quantity = 2): int
    {
        $this->actingAs($this->cashier)->post('/staff/takeaway', [
            'request_key' => (string) Str::uuid(), 'items' => [['product_id' => $this->productId, 'quantity' => $quantity]],
        ])->assertSessionHasNoErrors();

        return (int) DB::table('orders')->max('id');
    }

    private function order(int $id): object
    {
        return DB::table('orders')->find($id);
    }

    private function outstanding(int $id): int
    {
        return OrderLedger::summary($this->order($id))['outstanding'];
    }

    public function test_the_cashier_types_a_code_on_the_order_page_and_can_take_it_off_again(): void
    {
        $this->voucher('QUAN10');
        $orderId = $this->takeaway();
        $page = route('staff.orders.show', $orderId);
        $this->get($page)->assertOk()->assertSee('Dùng voucher');
        $this->get(route('b04.show', $orderId))->assertOk()->assertSee('Dùng voucher');

        $this->from($page)->post(route('b04.voucher', $orderId), ['code' => ' quan10 '])
            ->assertRedirect($page)->assertSessionHas('success', 'Đã áp voucher QUAN10, giảm 10.000 ₫.');
        $this->assertSame(90000, $this->outstanding($orderId));
        $this->get($page)->assertOk()->assertSee('Đang dùng mã')->assertSee('Gỡ mã')->assertDontSee('Áp dụng giảm giá');
        $this->get(route('b04.show', $orderId))->assertOk()->assertSee('Voucher QUAN10')->assertSee('Gỡ mã');

        // A manual discount would silently replace the voucher's money, so both discount forms refuse.
        $this->from($page)->post(route('staff.orders.discount', $orderId), ['type' => 'amount', 'value' => 0])->assertSessionHasErrors('action');
        $this->from($page)->post(route('b04.discount', $orderId), ['type' => 'percent', 'value' => 5, 'reason' => 'Khách quen'])->assertSessionHasErrors('action');
        $this->assertSame(90000, $this->outstanding($orderId));

        $this->from($page)->post(route('b04.voucher.remove', $orderId))->assertRedirect($page)->assertSessionHas('success', 'Đã gỡ voucher QUAN10.');
        $this->assertSame(100000, $this->outstanding($orderId));
        $this->assertNull($this->order($orderId)->voucher_id);
        $this->from($page)->post(route('b04.voucher.remove', $orderId))->assertSessionHasErrors('action');
    }

    public function test_a_code_that_cannot_be_used_says_why_and_changes_nothing(): void
    {
        $this->voucher('HETHAN', ['expires_at' => now()->subDay()]);
        $this->voucher('DONLON', ['min_order' => 200000]);
        $this->voucher('TAMDUNG', ['active' => false]);
        $orderId = $this->takeaway();

        foreach (['KHONGCO' => 'không tồn tại', 'HETHAN' => 'hết hạn', 'DONLON' => 'tối thiểu', 'TAMDUNG' => 'tạm dừng'] as $code => $reason) {
            $this->from('/staff')->post(route('b04.voucher', $orderId), ['code' => $code])->assertSessionHasErrors('action');
            $this->assertStringContainsString($reason, session('errors')->first('action'));
        }
        $this->post(route('b04.voucher', $orderId), ['code' => ''])->assertSessionHasErrors('code');
        $this->assertSame(100000, $this->outstanding($orderId));
        $this->assertNull($this->order($orderId)->voucher_id);
    }

    public function test_a_personal_voucher_needs_the_guests_phone_and_a_wrong_number_can_be_corrected(): void
    {
        $owner = $this->customer('0901111111');
        $this->customer('0902222222');
        $this->voucher('RIENG', ['assigned_customer_id' => $owner, 'type' => 'fixed', 'value' => 20000]);
        $this->voucher('CHUNG');
        $orderId = $this->takeaway();
        $url = route('b04.voucher', $orderId);

        $this->post($url, ['code' => 'RIENG'])->assertSessionHasErrors('action');
        $this->post($url, ['code' => 'RIENG', 'phone' => '0902222222'])->assertSessionHasErrors('action');
        $this->post($url, ['code' => 'RIENG', 'phone' => '0903333333'])->assertSessionHasErrors('action');
        $this->post($url, ['code' => 'RIENG', 'phone' => '123'])->assertSessionHasErrors('action');

        // The wrong guest was attached together with a public code: taking the code off lets go of the guest too.
        $this->post($url, ['code' => 'CHUNG', 'phone' => '0902222222'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->order($orderId)->customer_id);
        $this->post(route('b04.voucher.remove', $orderId))->assertSessionHasNoErrors();
        $this->assertNull($this->order($orderId)->customer_id);

        $this->post($url, ['code' => 'RIENG', 'phone' => '+84 901 111 111'])->assertSessionHasNoErrors();
        $this->assertSame($owner, (int) $this->order($orderId)->customer_id);
        $this->assertSame(80000, $this->outstanding($orderId));
    }

    public function test_the_discount_follows_the_dishes_until_money_is_collected(): void
    {
        $this->voucher('GIAM10', ['min_order' => 80000, 'max_discount' => 18000]);
        $table = (int) DB::table('cafe_tables')->insertGetId(['name' => 'Bàn 1', 'area' => 'Trong nhà', 'qr_token' => Str::random(40), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $order = fn (int $quantity) => $this->actingAs($this->cashier)->post('/staff/tables/'.$table.'/order', [
            'request_key' => (string) Str::uuid(), 'items' => [['product_id' => $this->productId, 'quantity' => $quantity]],
        ])->assertSessionHasNoErrors();
        $order(2);
        $orderId = (int) DB::table('orders')->value('id');
        $this->post(route('b04.voucher', $orderId), ['code' => 'GIAM10'])->assertSessionHasNoErrors();
        $this->assertSame(10000, (int) $this->order($orderId)->voucher_discount);

        $order(1);
        $this->assertSame(15000, (int) $this->order($orderId)->voucher_discount);
        $this->assertSame(135000, $this->outstanding($orderId));
        $order(1);
        $this->assertSame(18000, (int) $this->order($orderId)->voucher_discount, 'capped by max_discount');

        // Guest orders more by QR: counted only once the counter accepts it.
        $this->post('/qr/'.DB::table('cafe_tables')->value('qr_token').'/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $this->productId, 'quantity' => 1]]])->assertSessionHasNoErrors();
        $this->post('/staff/batches/'.DB::table('order_batches')->max('id').'/confirm')->assertSessionHasNoErrors();
        $this->assertSame(250000 - 18000, $this->outstanding($orderId));

        $lines = DB::table('order_items')->orderBy('id')->pluck('id')->all();
        foreach (array_slice($lines, 1) as $line) {
            $this->from('/staff')->post(route('staff.items.cancel', $line), ['reason' => 'Khách đổi ý'])->assertSessionHasNoErrors()->assertSessionMissing('warning');
        }
        $this->assertSame(10000, (int) $this->order($orderId)->voucher_discount);
        $order(1);
        $this->post(route('staff.items.cancel', $lines[0]), ['reason' => 'Khách đổi ý'])->assertSessionHas('warning');
        $this->assertNull($this->order($orderId)->voucher_id);
        $this->assertSame(50000, $this->outstanding($orderId));
        $this->assertSame(0, DB::table('voucher_redemptions')->count());
    }

    public function test_once_money_is_in_the_code_is_fixed_and_counted_exactly_once(): void
    {
        $voucherId = $this->voucher('MOTLAN', ['usage_limit' => 1]);
        $orderId = $this->takeaway();
        $second = $this->takeaway();
        $this->post('/staff/shift/open', ['opening_cash' => 0])->assertRedirect();
        $this->post(route('b04.voucher', $orderId), ['code' => 'MOTLAN'])->assertSessionHasNoErrors();
        // The only use is held by the first order.
        $this->post(route('b04.voucher', $second), ['code' => 'MOTLAN'])->assertSessionHasErrors('action');

        $this->post(route('staff.orders.pay', $orderId), ['method' => 'cash', 'amount' => 40000, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->post(route('b04.voucher.remove', $orderId))->assertSessionHasErrors('action');
        $this->post(route('staff.orders.pay', $second), ['method' => 'cash', 'amount' => 40000, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->post(route('b04.voucher', $second), ['code' => 'MOTLAN'])->assertSessionHasErrors('action');
        $this->get(route('staff.orders.show', $second))->assertOk()->assertSee('Lần sau hãy nhập mã trước khi thu tiền');

        DB::table('order_items')->update(['status' => 'served']);
        $this->post(route('staff.orders.pay', $orderId), ['method' => 'cash', 'amount' => 50000, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->order($orderId)->status);
        $this->assertSame([10000], DB::table('voucher_redemptions')->where('voucher_id', $voucherId)->pluck('discount_amount')->map(fn ($amount) => (int) $amount)->all());
    }

    public function test_only_people_who_collect_money_can_use_vouchers(): void
    {
        $this->voucher('QUAN10');
        $orderId = $this->takeaway();
        foreach (['barista', 'warehouse'] as $role) {
            $this->actingAs($this->staff($role))->post(route('b04.voucher', $orderId), ['code' => 'QUAN10'])->assertForbidden();
            $this->post(route('b04.voucher.remove', $orderId))->assertForbidden();
        }
        $this->actingAs($this->staff('manager'))->post(route('b04.voucher', $orderId), ['code' => 'QUAN10'])->assertSessionHasNoErrors();
        $this->assertSame(90000, $this->outstanding($orderId));
    }

    public function test_a_voucher_typed_on_the_website_lowers_the_bill_once_the_shop_accepts_the_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00'));
        $this->voucher('WEB10', ['min_order' => 80000, 'usage_limit' => 1]);
        $payload = fn (): array => [
            'request_key' => (string) Str::uuid(), 'items' => [['product_id' => $this->productId, 'quantity' => 2]],
            'name' => 'Khách thử', 'phone' => '0900000001', 'pickup_at' => '2026-12-29 11:00', 'pay_method' => 'cash',
            'expected_total' => 100000, 'voucher_code' => 'web10',
        ];

        $this->post('/dat-mon', $payload())->assertSessionHasNoErrors()->assertRedirect();
        $order = DB::table('orders')->first();
        $this->assertSame(10000, (int) $order->voucher_discount);
        $this->get(route('site.order', $order->tracking_token))->assertOk()->assertSee('Voucher WEB10')->assertSee('90.000 ₫');

        // The single use is taken, even though the shop has not accepted the first order yet.
        $this->post('/dat-mon', $payload())->assertSessionHasErrors('action');
        $this->assertSame(1, DB::table('orders')->count());

        $this->actingAs($this->cashier)->post('/staff/batches/'.DB::table('order_batches')->value('id').'/confirm')->assertRedirect();
        $this->assertSame(90000, $this->outstanding((int) $order->id));
    }
}
