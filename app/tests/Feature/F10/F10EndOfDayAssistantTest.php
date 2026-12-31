<?php

namespace Tests\Feature\F10;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class F10EndOfDayAssistantTest extends TestCase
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

    private function seedOperationalDay(User $owner, string $date = '2026-12-20'): void
    {
        CarbonImmutable::setTestNow($date.' 21:30:00');
        $customerId = (int) DB::table('customers')->insertGetId([
            'name' => 'Nguyen Bi Mat PII',
            'phone' => '0988777666',
            'email' => 'secret-pii@example.com',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = (int) DB::table('products')->insertGetId([
            'name' => 'Bạc xỉu đá',
            'price' => 35000,
            'available' => true,
            'is_demo' => false,
            'created_at' => $date.' 07:00:00',
            'updated_at' => $date.' 07:00:00',
        ]);

        $orderId = (int) DB::table('orders')->insertGetId([
            'customer_id' => $customerId,
            'channel' => 'takeaway',
            'source' => 'pos',
            'status' => 'completed',
            'is_demo' => false,
            'discount_amount' => 0,
            'completed_at' => $date.' 10:00:00',
            'created_at' => $date.' 09:50:00',
            'updated_at' => $date.' 10:00:00',
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => (string) Str::uuid(),
            'status' => 'confirmed',
            'created_at' => $date.' 09:50:00',
            'updated_at' => $date.' 09:50:00',
        ]);
        $itemId = (int) DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $productId,
            'name_snapshot' => 'Bạc xỉu đá',
            'unit_price' => 35000,
            'quantity' => 3,
            'line_total' => 105000,
            'status' => 'served',
            'created_at' => $date.' 09:50:00',
            'updated_at' => $date.' 10:00:00',
        ]);

        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => $owner->id,
            'method' => 'cash',
            'amount' => 105000,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => $date.' 10:00:00',
            'updated_at' => $date.' 10:00:00',
        ]);

        // Mismatched closed shift
        DB::table('cash_shifts')->insert([
            'opened_by' => $owner->id,
            'opened_at' => $date.' 07:00:00',
            'opening_cash' => 500000,
            'closed_by' => $owner->id,
            'closed_at' => $date.' 15:00:00',
            'expected_cash' => 605000,
            'counted_cash' => 595000,
            'difference' => -10000,
            'status' => 'closed',
            'register_name' => 'Két chính',
            'created_at' => $date.' 07:00:00',
            'updated_at' => $date.' 15:00:00',
        ]);

        // Open attendance record
        DB::table('attendance_records')->insert([
            'user_id' => $owner->id,
            'work_date' => $date,
            'check_in_at' => $date.' 07:00:00',
            'check_out_at' => null,
            'status' => 'open',
            'created_by' => $owner->id,
            'created_at' => $date.' 07:00:00',
            'updated_at' => $date.' 07:00:00',
        ]);

        // Low-stock ingredient with 7-day consumption
        $coffeeId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt Robusta',
            'unit' => 'g',
            'stock_milli' => 400000,
            'reserved_milli' => 50000,
            'low_stock_milli' => 500000,
            'avg_cost' => '200.0000',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_movements')->insert([
            'ingredient_id' => $coffeeId,
            'order_item_id' => $itemId,
            'type' => 'consume',
            'change_milli' => -700000,
            'unit_cost' => '200.0000',
            'reason' => 'Pha chế',
            'created_at' => $date.' 10:00:00',
            'updated_at' => $date.' 10:00:00',
        ]);
    }

    public function test_offline_brief_generates_exact_figures_restock_suggestions_and_audit(): void
    {
        config(['cafe.ai.gemini_api_key' => '']);
        Http::preventStrayRequests();

        $owner = $this->makeStaff('owner');
        $this->seedOperationalDay($owner, '2026-12-20');

        $page = $this->actingAs($owner)->get(route('f10.index', ['date' => '2026-12-20']))->assertOk();
        $page->assertSee('105.000')
            ->assertSee('Bạc xỉu đá')
            ->assertSee('Cà phê hạt Robusta')
            ->assertSee('Chế độ Offline');

        $res = $this->actingAs($owner)->postJson(route('f10.brief'), [
            'date' => '2026-12-20',
            'mode' => 'auto',
        ])->assertCreated()
            ->assertJsonPath('source', 'rules')
            ->assertJsonPath('facts.sales.net_revenue', 105000)
            ->assertJsonPath('facts.sales.completed_orders', 1)
            ->assertJsonPath('facts.sales.items_sold', 3)
            ->assertJsonPath('facts.shifts.mismatched.0.difference', -10000)
            ->assertJsonPath('facts.open_attendance_count', 1)
            ->assertJsonPath('facts.restock_suggestions.0.name', 'Cà phê hạt Robusta');

        $insightId = (int) $res->json('id');
        $this->assertDatabaseHas('ai_insights', ['id' => $insightId, 'kind' => 'daily_summary', 'source' => 'rules']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'f10.ai_brief_generated', 'subject_id' => $insightId]);
    }

    public function test_gemini_integration_uses_interactions_api_without_pii_and_falls_back_gracefully(): void
    {
        config([
            'cafe.ai.gemini_api_key' => 'test-gemini-key',
            'cafe.ai.gemini_model' => 'gemini-3.6-flash',
            'cafe.ai.gemini_endpoint' => 'https://gemini.test/v1beta/interactions',
        ]);

        $owner = $this->makeStaff('owner');
        $this->seedOperationalDay($owner, '2026-12-20');

        Http::fake([
            'https://gemini.test/v1beta/interactions' => Http::sequence()
                ->push(['output_text' => "- Doanh thu đạt 105.000 ₫.\n- Sáng mai cần nhập thêm Cà phê hạt Robusta."], 200)
                ->push(['error' => 'upstream down'], 500),
        ]);

        $this->actingAs($owner)->postJson(route('f10.brief'), [
            'date' => '2026-12-20',
            'mode' => 'auto',
            'question' => 'Sáng mai cần chú ý gì?',
        ])->assertCreated()
            ->assertJsonPath('source', 'gemini')
            ->assertJsonPath('output', "- Doanh thu đạt 105.000 ₫.\n- Sáng mai cần nhập thêm Cà phê hạt Robusta.");

        Http::assertSent(function (ClientRequest $request): bool {
            $body = $request->data();
            $raw = json_encode($body, JSON_UNESCAPED_UNICODE) ?: '';

            return $request->url() === 'https://gemini.test/v1beta/interactions'
                && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && ($body['model'] ?? null) === 'gemini-3.6-flash'
                && ! array_key_exists('temperature', $body)
                && ! array_key_exists('top_p', $body)
                && ! array_key_exists('top_k', $body)
                && ! str_contains($raw, 'Nguyen Bi Mat PII')
                && ! str_contains($raw, '0988777666')
                && ! str_contains($raw, 'secret-pii@example.com');
        });

        // Graceful fallback on HTTP 500
        $fallback = $this->actingAs($owner)->postJson(route('f10.brief'), [
            'date' => '2026-12-20',
            'mode' => 'auto',
        ])->assertCreated()
            ->assertJsonPath('source', 'rules_fallback');
        $this->assertStringContainsString('105.000', (string) $fallback->json('output'));
        $this->assertNotNull($fallback->json('warning'));
    }

    public function test_rbac_hides_cost_and_owner_insights_from_managers_and_blocks_other_roles(): void
    {
        config(['cafe.ai.gemini_api_key' => '']);
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $accountant = $this->makeStaff('accountant');
        $this->seedOperationalDay($owner, '2026-12-20');

        // Owner generates a finance-containing brief
        $this->actingAs($owner)->postJson(route('f10.brief'), ['date' => '2026-12-20'])
            ->assertCreated()
            ->assertJsonPath('facts.can_view_cost', true)
            ->assertJsonStructure(['facts' => ['finance' => ['cogs', 'gross_profit', 'operating_profit']]]);

        // Accountant can see finance block
        $this->actingAs($accountant)->getJson(route('f10.index', ['date' => '2026-12-20']))
            ->assertOk()
            ->assertJsonPath('can_view_cost', true)
            ->assertJsonStructure(['facts' => ['finance' => ['cogs', 'gross_profit']]]);

        // Manager gets 200 without finance block AND does not see owner's finance-bearing insight in history
        $mgr = $this->actingAs($manager)->getJson(route('f10.index', ['date' => '2026-12-20']))
            ->assertOk()
            ->assertJsonPath('can_view_cost', false)
            ->assertJsonMissingPath('facts.finance');
        $this->assertSame([], $mgr->json('history'));

        $this->actingAs($manager)->get(route('f10.index', ['date' => '2026-12-20']))
            ->assertOk()
            ->assertDontSee('Lãi gộp / Lãi hoạt động');

        foreach (['cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $user = $this->makeStaff($role);
            $this->actingAs($user)->getJson(route('f10.index'))->assertForbidden();
            $this->actingAs($user)->postJson(route('f10.brief'), ['date' => '2026-12-20'])->assertForbidden();
        }
    }

    public function test_scheduled_daily_brief_command_runs_once_per_day_and_notifies_owner(): void
    {
        config(['cafe.ai.gemini_api_key' => '']);
        $owner = $this->makeStaff('owner');
        $this->seedOperationalDay($owner, '2026-12-20');

        $this->assertSame(0, Artisan::call('cafe:daily-brief', ['--date' => '2026-12-20', '--notify' => true]));
        $this->assertSame(1, DB::table('ai_insights')->where('kind', 'daily_summary')->count());
        $this->assertDatabaseHas('system_notifications', [
            'user_id' => $owner->id,
            'title' => 'Báo cáo cuối ngày 20/12/2026',
            'link' => '/sys/f10?date=2026-12-20',
        ]);

        // Second run skips duplicate
        $this->assertSame(0, Artisan::call('cafe:daily-brief', ['--date' => '2026-12-20', '--notify' => true]));
        $this->assertSame(1, DB::table('ai_insights')->where('kind', 'daily_summary')->count());
        $this->assertSame(1, DB::table('system_notifications')->where('user_id', $owner->id)->count());
    }
}
