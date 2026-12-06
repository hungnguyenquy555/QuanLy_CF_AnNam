<?php

namespace Tests\Feature\B05;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoiceTest extends TestCase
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
     * Tạo đơn mang đi bằng luồng quầy đang chạy, giao món và thu đủ tiền để đơn hoàn tất.
     */
    private function completedOrder(User $cashier): object
    {
        $product = DB::table('products')->insertGetId(['name' => 'Cà phê phiếu', 'category' => 'Cà phê', 'price' => 35000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 2]]])->assertRedirect();
        $order = DB::table('orders')->first();
        DB::table('order_items')->update(['status' => 'served']);
        $this->post('/staff/orders/'.$order->id.'/pay', ['method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid()])->assertRedirect();

        return DB::table('orders')->find($order->id);
    }

    private function openOrder(User $cashier): object
    {
        $product = DB::table('products')->insertGetId(['name' => 'Trà chưa thu', 'category' => 'Trà', 'price' => 30000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 100000]);
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 1]]])->assertRedirect();

        return DB::table('orders')->first();
    }

    public function test_b05_issue_only_for_completed_order_and_reissue_returns_same_invoice(): void
    {
        $cashier = $this->makeStaff('cashier');
        $open = $this->openOrder($cashier);

        $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$open->id.'/issue')->assertStatus(422);
        $this->assertSame(0, DB::table('invoices')->count());
    }

    public function test_b05_issue_creates_single_invoice_from_snapshot_without_touching_payments(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->completedOrder($cashier);
        $this->assertSame('completed', $order->status);
        $paymentsBefore = DB::table('payments')->count();

        $first = $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')
            ->assertCreated()
            ->assertJsonPath('data.created', true);
        $invoiceId = $first->json('data.id');

        $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')
            ->assertOk()
            ->assertJsonPath('data.id', $invoiceId)
            ->assertJsonPath('data.created', false);

        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertSame($paymentsBefore, DB::table('payments')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.issued', 'subject_id' => $invoiceId]);

        $this->actingAs($cashier)->getJson('/pos/b05/'.$invoiceId)
            ->assertOk()
            ->assertJsonPath('data.payload.summary.payable', 70000);
        $this->actingAs($cashier)->get('/pos/b05/'.$invoiceId.'/receipt')->assertOk()->assertSee('70.000');
        $this->actingAs($cashier)->get('/pos/b05')->assertOk()->assertSee($first->json('data.invoice_code'));
    }

    public function test_b05_print_job_is_idempotent_and_reprint_increments_copy(): void
    {
        $cashier = $this->makeStaff('cashier');
        $order = $this->completedOrder($cashier);
        $invoiceId = $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')->json('data.id');
        $key = (string) Str::uuid();

        $this->actingAs($cashier)->postJson('/pos/b05/'.$invoiceId.'/print', ['request_key' => $key, 'paper_mm' => 80])->assertCreated();
        $this->actingAs($cashier)->postJson('/pos/b05/'.$invoiceId.'/print', ['request_key' => $key, 'paper_mm' => 80])->assertSuccessful();
        $this->assertSame(1, DB::table('print_jobs')->where('reference_type', 'invoice')->count());

        $this->actingAs($cashier)->postJson('/pos/b05/'.$invoiceId.'/print', ['request_key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.is_reprint', true)
            ->assertJsonPath('data.copy_no', 2);
    }

    public function test_b05_replace_keeps_original_and_links_new_invoice(): void
    {
        $cashier = $this->makeStaff('cashier');
        $manager = $this->makeStaff('manager');
        $order = $this->completedOrder($cashier);
        $originalId = $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')->json('data.id');
        $originalPayload = DB::table('invoices')->where('id', $originalId)->value('payload_snapshot');

        $this->actingAs($cashier)->postJson('/pos/b05/'.$originalId.'/replace', ['request_key' => (string) Str::uuid(), 'reason' => 'Sai tên'])->assertForbidden();

        $key = (string) Str::uuid();
        $newId = $this->actingAs($manager)->postJson('/pos/b05/'.$originalId.'/replace', ['request_key' => $key, 'reason' => 'Khách đổi thông tin'])
            ->assertCreated()
            ->json('data.invoice_id');
        $this->actingAs($manager)->postJson('/pos/b05/'.$originalId.'/replace', ['request_key' => $key, 'reason' => 'Khách đổi thông tin'])->assertSuccessful();

        $this->assertSame(2, DB::table('invoices')->count());
        $this->assertDatabaseHas('invoices', ['id' => $originalId, 'status' => 'replaced', 'payload_snapshot' => $originalPayload]);
        $this->assertDatabaseHas('invoices', ['id' => $newId, 'status' => 'issued', 'adjusted_from_id' => $originalId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.replaced', 'subject_id' => $newId]);

        $this->actingAs($manager)->postJson('/pos/b05/'.$originalId.'/replace', ['request_key' => (string) Str::uuid(), 'reason' => 'Lần hai'])->assertStatus(422);
        $this->actingAs($cashier)->postJson('/pos/b05/'.$originalId.'/print', ['request_key' => (string) Str::uuid()])->assertStatus(422);
    }

    public function test_b05_template_changes_do_not_alter_issued_invoices(): void
    {
        $cashier = $this->makeStaff('cashier');
        $manager = $this->makeStaff('manager');
        $order = $this->completedOrder($cashier);
        $invoiceId = $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')->json('data.id');
        $before = DB::table('invoices')->where('id', $invoiceId)->value('payload_snapshot');

        $this->actingAs($cashier)->postJson('/pos/b05/template', ['paper_mm' => 58])->assertForbidden();
        $this->actingAs($manager)->get('/pos/b05/template')->assertOk();
        $this->actingAs($manager)->postJson('/pos/b05/template', [
            'paper_mm' => 58,
            'footer' => 'Hẹn gặp lại quý khách',
            'tax_code' => '0101234567',
        ])->assertOk();

        $this->assertSame($before, DB::table('invoices')->where('id', $invoiceId)->value('payload_snapshot'));
        $this->actingAs($manager)->postJson('/pos/b05/template', ['paper_mm' => 58, 'qr_url' => 'http://khong-an-toan.vn'])->assertStatus(422);
    }

    public function test_b05_search_and_csv_export_for_finance_roles(): void
    {
        $cashier = $this->makeStaff('cashier');
        $accountant = $this->makeStaff('accountant');
        $order = $this->completedOrder($cashier);
        $code = $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')->json('data.invoice_code');

        $this->actingAs($accountant)->getJson('/pos/b05?q='.$code)->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($accountant)->getJson('/pos/b05?status=replaced')->assertOk()->assertJsonPath('total', 0);

        $csv = $this->actingAs($accountant)->get('/pos/b05/export')->assertOk()->streamedContent();
        $this->assertStringContainsString($code, $csv);
        $this->assertStringContainsString('70000', $csv);

        $this->actingAs($cashier)->get('/pos/b05/export')->assertForbidden();
    }

    public function test_b05_email_requires_confirmed_address_and_einvoice_is_deferred_without_provider(): void
    {
        Mail::fake();
        $cashier = $this->makeStaff('cashier');
        $accountant = $this->makeStaff('accountant');
        $order = $this->completedOrder($cashier);
        $invoiceId = $this->actingAs($cashier)->postJson('/pos/b05/orders/'.$order->id.'/issue')->json('data.id');

        $this->actingAs($cashier)->postJson('/pos/b05/'.$invoiceId.'/email', ['email' => 'khach@example.com'])->assertStatus(422);
        $this->actingAs($cashier)->postJson('/pos/b05/'.$invoiceId.'/email', ['email' => 'khach@example.com', 'confirm_address' => 1])
            ->assertOk()
            ->assertJsonPath('data.emailed_to', 'khach@example.com');
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'emailed_to' => 'khach@example.com']);

        $this->actingAs($accountant)->postJson('/pos/b05/'.$invoiceId.'/einvoice')->assertStatus(422);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'einvoice_status' => null]);
    }

    public function test_b05_roles_without_invoice_access_get_403(): void
    {
        foreach (['barista', 'waiter'] as $role) {
            $staff = $this->makeStaff($role);
            $this->actingAs($staff)->get('/pos/b05')->assertForbidden();
            $this->actingAs($staff)->postJson('/pos/b05/orders/1/issue')->assertForbidden();
        }

        $accountant = $this->makeStaff('accountant');
        $this->actingAs($accountant)->postJson('/pos/b05/orders/1/issue')->assertForbidden();
    }
}
