<?php

namespace Tests\Feature\F09;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Pr2SecurityAndBankWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        return User::factory()->create([
            'role' => 'owner',
            'active' => true,
            'password' => 'MatKhauAnToan123',
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function makeOpenOrder(int $total = 55000): int
    {
        $productId = (int) DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa',
            'price' => $total,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderId = (int) DB::table('orders')->insertGetId([
            'channel' => 'takeaway',
            'source' => 'pos',
            'status' => 'open',
            'discount_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => (string) Str::uuid(),
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Cà phê sữa',
            'unit_price' => $total,
            'quantity' => 1,
            'line_total' => $total,
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

    public function test_https_enforcement_redirects_get_blocks_post_and_adds_hsts(): void
    {
        config(['cafe.force_https' => false]);
        $this->get('http://localhost/login')->assertOk();

        config(['cafe.force_https' => true]);
        $this->get('http://localhost/login')
            ->assertStatus(301)
            ->assertRedirect('https://localhost/login');

        $this->post('http://localhost/login', ['email' => 'a@example.com', 'password' => 'wrong'])
            ->assertForbidden();

        $this->get('https://localhost/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_turnstile_widget_and_verification_guard_staff_and_customer_forms(): void
    {
        config(['cafe.captcha.site_key' => '', 'cafe.captcha.secret_key' => '']);
        $this->get('/login')->assertOk()->assertDontSee('cf-turnstile', false);

        config([
            'cafe.captcha.site_key' => 'site-key-test',
            'cafe.captcha.secret_key' => 'secret-key-test',
            'cafe.captcha.verify_url' => 'https://turnstile.test/verify',
        ]);

        $owner = $this->makeOwner();
        $customer = Customer::create([
            'name' => 'Khách Thử',
            'email' => 'khach@example.com',
            'password' => 'MatKhauKhach123',
            'terms_accepted_at' => now(),
        ]);

        $this->get('/login')->assertOk()->assertSee('cf-turnstile', false)->assertSee('site-key-test', false);
        $this->get('/tai-khoan/dang-nhap')->assertOk()->assertSee('cf-turnstile', false);
        $this->get('/tai-khoan/dang-ky')->assertOk()->assertSee('cf-turnstile', false);
        $this->get('/tai-khoan/quen-mat-khau')->assertOk()->assertSee('cf-turnstile', false);

        // Missing token stops BEFORE checking password or incrementing failed_login_count
        $this->post('/login', ['email' => $owner->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('captcha');
        $this->assertSame(0, (int) DB::table('users')->where('id', $owner->id)->value('failed_login_count'));

        $this->post('/tai-khoan/dang-nhap', ['email' => $customer->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('captcha');
        $this->assertSame(0, (int) DB::table('customers')->where('id', $customer->id)->value('failed_login_count'));

        $this->post('/tai-khoan/dang-ky', [
            'name' => 'Bot', 'email' => 'bot@example.com', 'password' => 'Password123', 'password_confirmation' => 'Password123', 'terms' => '1',
        ])->assertSessionHasErrors('captcha');
        $this->assertDatabaseMissing('customers', ['email' => 'bot@example.com']);

        $this->post('/tai-khoan/quen-mat-khau', ['email' => $customer->email])
            ->assertSessionHasErrors('captcha');

        // Rejected token then valid token from Turnstile server
        Http::fake([
            'https://turnstile.test/verify' => Http::sequence()
                ->push(['success' => false], 200)
                ->push(['success' => true], 200),
        ]);
        $this->post('/login', ['email' => $owner->email, 'password' => 'MatKhauAnToan123', 'cf-turnstile-response' => 'bad-token'])
            ->assertSessionHasErrors('captcha');
        $this->assertGuest('web');

        // Valid token allows sign-in to proceed (owner with 2FA goes to challenge)
        $this->post('/login', ['email' => $owner->email, 'password' => 'MatKhauAnToan123', 'cf-turnstile-response' => 'good-token'])
            ->assertRedirect(route('two-factor.challenge'));
    }

    public function test_bank_transfer_webhook_auth_reconciliation_idempotency_and_guards(): void
    {
        $owner = $this->makeOwner();
        $orderId = $this->makeOpenOrder(55000);

        // Disabled when secret empty
        config(['cafe.bank_webhook.secret' => '']);
        $this->postJson(route('webhooks.bank-transfer'), [])->assertStatus(503);

        // Wrong secret rejected
        config([
            'cafe.bank_webhook.secret' => 'whsec-test-12345',
            'cafe.bank_webhook.account_number' => '0123456789',
        ]);
        $this->postJson(route('webhooks.bank-transfer'), [], ['X-Webhook-Secret' => 'wrong'])
            ->assertStatus(401);

        // Ignore outgoing transfer and mismatched account
        $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'out', 'transferAmount' => 55000, 'referenceCode' => 'FT-OUT-1', 'content' => 'DH'.$orderId,
        ], ['X-Webhook-Secret' => 'whsec-test-12345'])
            ->assertOk()->assertJsonPath('status', 'ignored')->assertJsonPath('reason', 'not_incoming');

        $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'in', 'accountNumber' => '9999999999', 'transferAmount' => 55000, 'referenceCode' => 'FT-ACC-1', 'content' => 'DH'.$orderId,
        ], ['X-Webhook-Secret' => 'whsec-test-12345'])
            ->assertOk()->assertJsonPath('status', 'ignored')->assertJsonPath('reason', 'account_mismatch');

        // Reject float amount (BR-02)
        $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'in', 'accountNumber' => '0123456789', 'transferAmount' => 55000.5, 'referenceCode' => 'FT-FLT-1', 'content' => 'DH'.$orderId,
        ], ['X-Webhook-Secret' => 'whsec-test-12345'])
            ->assertStatus(422);

        // Unmatched order note
        $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'in', 'accountNumber' => '0123456789', 'transferAmount' => 55000, 'referenceCode' => 'FT-NO-DH', 'content' => 'CHUYEN TIEN',
        ], ['Authorization' => 'Apikey whsec-test-12345'])
            ->assertOk()->assertJsonPath('status', 'unmatched');

        // Overpayment logs mismatch and does not record payment
        $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'in', 'accountNumber' => '0123456789', 'transferAmount' => 60000, 'referenceCode' => 'FT-OVER-1', 'content' => 'DH'.$orderId.' QUAN',
        ], ['Authorization' => 'Apikey whsec-test-12345'])
            ->assertOk()->assertJsonPath('status', 'mismatch')->assertJsonPath('reason', 'overpaid');
        $this->assertSame(0, DB::table('payments')->count());

        // Exact match reconciles and completes order
        $res = $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'in',
            'accountNumber' => '0123456789',
            'transferAmount' => 55000,
            'referenceCode' => 'FT-OK-001',
            'content' => 'DH'.$orderId.' QUAN MAU',
        ], ['Authorization' => 'Apikey whsec-test-12345'])
            ->assertOk()
            ->assertJsonPath('status', 'reconciled')
            ->assertJsonPath('order_id', $orderId)
            ->assertJsonPath('completed', true)
            ->assertJsonPath('outstanding', 0);

        $paymentId = (int) $res->json('payment_id');
        $this->assertSame('completed', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertDatabaseHas('payments', [
            'id' => $paymentId, 'order_id' => $orderId, 'amount' => 55000, 'bank_transaction_id' => 'FT-OK-001', 'status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.paid_webhook', 'subject_id' => $orderId]);

        // Replay with same bank_transaction_id returns duplicate without double-paying
        $this->postJson(route('webhooks.bank-transfer'), [
            'transferType' => 'in',
            'accountNumber' => '0123456789',
            'transferAmount' => 55000,
            'referenceCode' => 'FT-OK-001',
            'content' => 'DH'.$orderId.' QUAN MAU',
        ], ['X-Webhook-Secret' => 'whsec-test-12345'])
            ->assertOk()
            ->assertJsonPath('status', 'duplicate')
            ->assertJsonPath('payment_id', $paymentId);
        $this->assertSame(1, DB::table('payments')->count());

        // Matching pending transfer attempt is promoted instead of duplicated
        $order2 = $this->makeOpenOrder(40000);
        $pendingId = (int) DB::table('payments')->insertGetId([
            'order_id' => $order2,
            'user_id' => $owner->id,
            'method' => 'transfer',
            'amount' => 40000,
            'request_key' => (string) Str::uuid(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->postJson(route('webhooks.bank-transfer'), [
            'amount' => 40000,
            'reference' => 'FT-OK-002',
            'content' => 'Thanh toan DH'.$order2,
        ], ['X-Webhook-Secret' => 'whsec-test-12345'])
            ->assertOk()
            ->assertJsonPath('status', 'reconciled')
            ->assertJsonPath('payment_id', $pendingId)
            ->assertJsonPath('completed', true);
        $this->assertSame(1, DB::table('payments')->where('order_id', $order2)->count());
    }
}
