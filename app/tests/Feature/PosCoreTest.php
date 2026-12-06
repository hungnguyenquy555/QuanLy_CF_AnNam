<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CashDrawer;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosCoreTest extends TestCase
{
    use RefreshDatabase;

    private function cashierAndOrder(): array
    {
        $user = User::factory()->create(['role' => 'cashier']);
        $product = DB::table('products')->insertGetId(['name' => 'Cà phê lõi POS', 'category' => 'Cà phê', 'price' => 35000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($user)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 2]]])->assertRedirect();

        return [$user, DB::table('orders')->first(), $product];
    }

    public function test_pos_drafts_are_saved_per_employee_and_cleared_after_submission(): void
    {
        [$user, $order, $product] = $this->cashierAndOrder();
        $key = (string) Str::uuid();
        $data = ['cart_key' => 'takeaway', 'request_key' => $key, 'lines' => [
            ['productId' => $product, 'quantity' => 1, 'sizeId' => null, 'toppingIds' => [], 'options' => [], 'note' => ''],
        ]];
        $this->postJson('/staff/pos/draft', $data)->assertOk();
        $this->get('/staff/pos')->assertRedirect('/staff');
        $this->get('/staff/takeaway/new')->assertOk()->assertSee($key);
        $this->actingAs(User::factory()->create(['role' => 'cashier']))->get('/staff/takeaway/new')->assertDontSee($key);
        $this->actingAs($user)->post('/staff/takeaway', ['request_key' => $key, 'items' => [['product_id' => $product, 'quantity' => 1]]])->assertRedirect();
        $this->get('/staff/takeaway/new')->assertOk()->assertDontSee($key);
        $this->assertDatabaseCount('pos_drafts', 0);
        $this->actingAs(User::factory()->create(['role' => 'barista']))->postJson('/staff/pos/draft', $data)->assertForbidden();
    }

    public function test_transfer_attempt_is_pending_until_verified_and_retries_do_not_double_charge(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        $key = (string) Str::uuid();
        $this->post('/staff/orders/'.$order->id.'/payment-attempts', ['amount' => 70000, 'request_key' => $key])->assertRedirect();
        $payment = DB::table('payments')->first();
        $this->assertSame('pending', $payment->status);
        $this->assertSame(70000, OrderLedger::summary($order)['outstanding']);
        $this->assertSame(0, CashDrawer::summary(CashDrawer::current())['transfer_sales']);
        $url = '/staff/orders/'.$order->id.'/payment-attempts/'.$payment->id;
        $this->post($url, ['status' => 'succeeded', 'reference' => 'BANK-001'])->assertSessionHasErrors('transfer_verified');
        $this->post($url, ['status' => 'succeeded', 'reference' => 'BANK-001', 'transfer_verified' => 1])->assertRedirect();
        $this->post($url, ['status' => 'succeeded', 'reference' => 'BANK-001', 'transfer_verified' => 1])->assertRedirect();
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(0, OrderLedger::summary($order)['outstanding']);
        $this->assertSame(70000, CashDrawer::summary(CashDrawer::current())['transfer_sales']);
        $this->assertSame(500000, CashDrawer::summary(CashDrawer::current())['expected']);
    }

    public function test_failed_transfers_do_not_collect_money_and_can_be_retried_with_a_new_key(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        $url = '/staff/orders/'.$order->id;
        $this->post($url.'/payment-attempts', ['amount' => 70000, 'request_key' => (string) Str::uuid()]);
        $payment = DB::table('payments')->first();
        $this->post($url.'/payment-attempts/'.$payment->id, ['status' => 'failed', 'reason' => 'Ngân hàng từ chối'])->assertRedirect();
        $this->assertSame(0, OrderLedger::summary($order)['paid']);
        $this->postJson($url.'/pay', ['method' => 'transfer', 'transfer_verified' => 1, 'amount' => 70000, 'request_key' => $payment->request_key])->assertStatus(409);
        $this->post($url.'/pay', ['method' => 'cash', 'amount' => 70000, 'tendered' => 100000, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->assertSame(30000, DB::table('payments')->where('status', 'succeeded')->value('change_given'));
        $this->assertSame(70000, OrderLedger::summary($order)['paid']);
        $this->get($url)->assertOk()->assertSee('Thất bại')->assertSee('Ngân hàng từ chối');
    }

    public function test_receipt_snapshot_and_issued_time_stay_fixed_when_printing_again(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        ShopSettings::save(['shop_name' => 'Quán trước khi đổi']);
        DB::table('order_items')->update(['status' => 'served']);
        $this->post('/staff/orders/'.$order->id.'/pay', ['method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->assertDatabaseCount('receipt_snapshots', 1);
        $first = $this->get('/staff/orders/'.$order->id.'/print')->assertOk()->assertSee('POS-00000001')->assertSee('QUÁN TRƯỚC KHI ĐỔI')->getContent();
        ShopSettings::save(['shop_name' => 'Tên quán mới']);
        $this->travel(1)->days();
        $second = $this->get('/staff/orders/'.$order->id.'/print')->assertOk()->getContent();
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('receipt_snapshots', 1);
    }

    public function test_shift_report_keeps_cash_and_transfer_separate_and_prints_after_close(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        $this->post('/staff/shift/movement', ['type' => 'out', 'amount' => 200000, 'reason' => 'Mua nguyên liệu'])->assertRedirect();
        $this->postJson('/staff/shift/close', ['counted_cash' => 280000])->assertStatus(422);
        $this->post('/staff/shift/close', ['counted_cash' => 280000, 'close_note' => 'Thiếu 20.000 đồng'])->assertRedirect();
        $shift = DB::table('cash_shifts')->first();
        $this->assertSame(-20000, $shift->difference);
        $this->assertNotNull($shift->close_snapshot);
        $this->get('/staff/shift/'.$shift->id.'/print')->assertOk()->assertSee('300.000')->assertSee('280.000')->assertSee('Thiếu 20.000 đồng');
        $this->postJson('/staff/shift/movement', ['type' => 'in', 'amount' => 10000, 'reason' => 'Không ghi vào ca đóng'])->assertStatus(409);
    }

    public function test_order_workflow_and_sources_are_separate_from_payment_state(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        $this->assertSame('Đã xác nhận', OrderLedger::workflow($order));
        DB::table('order_items')->update(['status' => 'preparing']);
        $this->assertSame('Đang phục vụ', OrderLedger::workflow($order));
        DB::table('order_items')->update(['status' => 'served']);
        $this->assertSame('Chờ thanh toán', OrderLedger::workflow($order));
        $this->get('/staff/orders?source=pos')->assertOk()->assertSee('Chờ thanh toán');
        $this->assertSame('pos', DB::table('order_batches')->value('source'));
        $this->actingAs(User::factory()->create(['role' => 'barista']))->get('/staff/pos')->assertForbidden();
    }

    public function test_cancel_order_requires_a_reason_and_cannot_discard_received_money(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        $this->post('/staff/orders/'.$order->id.'/cancel', [])->assertSessionHasErrors('reason');
        $this->post('/staff/orders/'.$order->id.'/pay', ['method' => 'cash', 'amount' => 10000, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->postJson('/staff/orders/'.$order->id.'/cancel', ['reason' => 'Khách đổi ý'])->assertStatus(409);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'open']);
        $this->assertSame(10000, OrderLedger::summary($order)['paid']);
    }

    public function test_unpaid_order_cancellation_is_idempotent_and_cancels_pending_transfers(): void
    {
        [$user, $order] = $this->cashierAndOrder();
        $this->post('/staff/orders/'.$order->id.'/payment-attempts', ['amount' => 70000, 'request_key' => (string) Str::uuid()]);
        foreach ([1, 2] as $attempt) {
            $this->post('/staff/orders/'.$order->id.'/cancel', ['reason' => 'Khách đổi ý'])->assertRedirect();
        }
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'status' => 'cancelled']);
        $this->assertSame(0, DB::table('order_items')->where('status', '!=', 'cancelled')->count());
    }

    public function test_owner_can_revoke_table_qr_without_deleting_table_history(): void
    {
        [$cashier, $order] = $this->cashierAndOrder();
        $table = DB::table('cafe_tables')->insertGetId(['name' => 'Bàn QR', 'live_name' => 'Bàn QR', 'active' => true, 'qr_token' => 'old-core-token', 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/admin/tables/'.$table.'/regenerate-qr')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'owner']))->post('/admin/tables/'.$table.'/regenerate-qr')->assertRedirect();
        $this->get('/qr/old-core-token')->assertNotFound();
        $this->get('/qr/'.DB::table('cafe_tables')->where('id', $table)->value('qr_token'))->assertOk();
        $this->assertDatabaseHas('cafe_tables', ['id' => $table, 'name' => 'Bàn QR']);
    }
}
