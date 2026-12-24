<?php

namespace Tests\Feature\F03;

use App\Domains\Operations\Services\C06_Purchase\PurchaseSchema;
use App\Domains\System\Services\F03_Notification\NotificationScanner;
use App\Domains\System\Services\F03_Notification\NotificationTypes;
use App\Domains\System\Services\F03_Notification\OfficeNotices;
use App\Domains\System\Services\F03_Notification\ServiceNotices;
use App\Domains\System\Services\F03_Notification\UpkeepNotices;
use App\Models\User;
use App\Support\ShopSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationScanTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $staff = [];

    private int $tableId;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['owner', 'manager', 'cashier', 'waiter', 'barista', 'warehouse', 'accountant'] as $role) {
            $this->staff[$role] = User::factory()->create([
                'role' => $role, 'name' => 'Người '.$role, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
            ]);
        }
        $this->tableId = $this->add('cafe_tables', ['name' => 'Vỉa hè 101', 'live_name' => 'Vỉa hè 101', 'qr_token' => 'test-token', 'active' => true]);
        $this->productId = $this->add('products', ['name' => 'Cà phê sữa đá', 'category' => 'Cà phê', 'price' => 35000, 'available' => true]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function add(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function scan(): void
    {
        app(NotificationScanner::class)->scanLive();
        app(NotificationScanner::class)->scanUpkeep();
    }

    /**
     * Who still has an unread notification of a kind, by role.
     *
     * @return list<string>
     */
    private function told(string $event): array
    {
        return DB::table('system_notifications as n')->join('users as u', 'u.id', '=', 'n.user_id')
            ->where('n.event', $event)->whereNull('n.read_at')->orderBy('u.id')->pluck('u.role')->all();
    }

    private function guestOrders(int $quantity = 1): void
    {
        $this->post('/qr/test-token/order', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $this->productId, 'quantity' => $quantity]]])->assertRedirect();
    }

    private function purchaseOrder(int $total): int
    {
        $supplier = DB::table('suppliers')->value('id') ?? $this->add('suppliers', ['code' => 'NCC1', 'name' => 'Cà phê Xanh']);
        $order = $this->add('purchase_orders', ['supplier_id' => $supplier, 'user_id' => $this->staff['warehouse']->id, 'request_key' => (string) Str::uuid(), 'status' => 'draft']);
        PurchaseSchema::putMeta('c06.po.'.$order, ['grand_total' => $total]);

        return $order;
    }

    public function test_a_guest_order_is_told_once_to_those_who_can_confirm_it_and_closes_when_confirmed(): void
    {
        $this->guestOrders(2);
        $this->scan();
        $this->scan();

        $this->assertSame(['owner', 'cashier'], $this->told('order.new'));
        $this->assertDatabaseHas('system_notifications', ['user_id' => $this->staff['cashier']->id, 'title' => 'Đơn mới: Vỉa hè 101', 'message' => '2 món · 70.000 ₫ · chờ xác nhận', 'link' => '/staff']);

        $this->actingAs($this->staff['cashier'])->post('/staff/batches/1/confirm')->assertRedirect();
        $this->scan();

        $this->assertSame([], $this->told('order.new'));
        $this->assertSame(0, DB::table('system_notifications')->where('event', 'order.new')->whereNull('resolved_at')->count());
    }

    public function test_a_source_that_cannot_be_read_neither_silences_the_others_nor_closes_what_it_told(): void
    {
        $booking = $this->add('reservations', ['code' => 'DB0001', 'name' => 'Chị Mai', 'phone' => '0900000001', 'reserved_at' => now()->addHours(3), 'guests' => 4, 'status' => 'pending']);
        $this->scan();
        $told = $this->told('booking.new');
        $this->assertNotSame([], $told);

        $this->guestOrders();
        Schema::rename('reservations', 'reservations_hong');
        Log::spy();
        $this->scan();
        $this->scan();

        $this->assertSame(['owner', 'cashier'], $this->told('order.new'));
        $this->assertSame($told, $this->told('booking.new'));
        $this->assertSame(0, DB::table('system_notifications')->where('event', 'booking.new')->whereNotNull('resolved_at')->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['source'] === 'đặt bàn')->once();

        Schema::rename('reservations_hong', 'reservations');
        DB::table('reservations')->where('id', $booking)->update(['status' => 'confirmed']);
        $this->scan();
        $this->assertSame([], $this->told('booking.new'));
    }

    public function test_every_kind_that_stays_open_belongs_to_exactly_one_source(): void
    {
        foreach ([ServiceNotices::class, OfficeNotices::class, UpkeepNotices::class] as $class) {
            $this->assertSame($class::OPEN_EVENTS, array_merge(...array_column(app($class)->open(), 0)));
        }
    }

    public function test_serving_staff_hear_when_drinks_are_ready_until_they_are_served(): void
    {
        $this->guestOrders();
        $this->actingAs($this->staff['cashier'])->post('/staff/batches/1/confirm')->assertRedirect();
        foreach (['start', 'ready'] as $step) {
            $this->actingAs($this->staff['barista'])->postJson('/ops/c01/items/1/'.$step, ['request_key' => (string) Str::uuid()])->assertOk();
        }
        $this->scan();

        $this->assertSame(['cashier', 'waiter'], $this->told('kitchen.ready'));
        $this->assertDatabaseHas('system_notifications', ['user_id' => $this->staff['waiter']->id, 'title' => 'Vỉa hè 101: 1 món đã pha xong', 'message' => '1 × Cà phê sữa đá']);

        $this->actingAs($this->staff['waiter'])->postJson('/ops/c01/items/1/serve', ['request_key' => (string) Str::uuid()])->assertOk();
        $this->scan();

        $this->assertSame([], $this->told('kitchen.ready'));
    }

    public function test_a_guest_call_is_told_once_and_the_next_call_is_told_again(): void
    {
        $this->post('/qr/test-token/request', ['type' => 'call_staff'])->assertRedirect();
        $this->post('/qr/test-token/request', ['type' => 'call_staff'])->assertRedirect();
        $this->scan();
        $this->assertSame(['owner', 'manager', 'cashier', 'waiter'], $this->told('guest.call'));

        $this->actingAs($this->staff['cashier'])->post('/staff/requests/1/done')->assertRedirect();
        $this->scan();
        $this->assertSame([], $this->told('guest.call'));

        $this->post('/qr/test-token/request', ['type' => 'call_staff'])->assertRedirect();
        $this->scan();
        $this->assertSame(['owner', 'manager', 'cashier', 'waiter'], $this->told('guest.call'));
    }

    public function test_low_stock_asks_for_attention_again_only_when_something_else_runs_low(): void
    {
        $coffee = $this->add('ingredients', ['name' => 'Cà phê hạt', 'unit' => 'g', 'stock_milli' => 500000, 'low_stock_milli' => 1000000]);
        $milk = $this->add('ingredients', ['name' => 'Sữa đặc', 'unit' => 'g', 'stock_milli' => 5000000, 'low_stock_milli' => 1000000]);
        $this->scan();
        $this->assertSame(['owner', 'manager', 'warehouse'], $this->told('stock.low'));
        DB::table('system_notifications')->update(['read_at' => now()]);

        DB::table('ingredients')->where('id', $coffee)->update(['stock_milli' => 400000]);
        $this->scan();
        $this->assertSame([], $this->told('stock.low'));
        $this->assertDatabaseHas('system_notifications', ['user_id' => $this->staff['warehouse']->id, 'message' => 'Cà phê hạt (còn 400 g)']);

        DB::table('ingredients')->where('id', $milk)->update(['stock_milli' => 0]);
        $this->scan();
        $this->assertSame(['owner', 'manager', 'warehouse'], $this->told('stock.low'));
        $this->assertSame(1, DB::table('system_notifications')->where('user_id', $this->staff['warehouse']->id)->where('event', 'stock.low')->count());

        DB::table('ingredients')->update(['stock_milli' => 9000000]);
        $this->scan();
        $this->assertSame([], $this->told('stock.low'));
    }

    public function test_an_ingredient_without_a_warning_level_is_told_when_it_stops_a_drink(): void
    {
        $water = $this->add('ingredients', ['name' => 'Nước lọc', 'unit' => 'ml', 'stock_milli' => 0, 'low_stock_milli' => 0]);
        $this->add('ingredients', ['name' => 'Không dùng nữa', 'unit' => 'ml', 'stock_milli' => 0, 'low_stock_milli' => 0]);
        $this->add('product_recipes', ['product_id' => $this->productId, 'ingredient_id' => $water, 'quantity_milli' => 10000]);
        $this->scan();

        $this->assertDatabaseHas('system_notifications', ['user_id' => $this->staff['owner']->id, 'event' => 'stock.low', 'message' => 'Nước lọc (đã hết)']);
    }

    public function test_a_leave_request_goes_to_the_approvers_and_the_answer_comes_back(): void
    {
        $tomorrow = now()->addDay()->toDateString();
        $leave = $this->add('leave_requests', ['user_id' => $this->staff['waiter']->id, 'kind' => 'leave', 'start_date' => $tomorrow, 'end_date' => $tomorrow, 'reason' => 'Về quê']);
        $this->scan();
        $this->assertSame(['owner', 'manager'], $this->told('approval.needed'));

        DB::table('leave_requests')->where('id', $leave)->update(['status' => 'approved', 'approved_by' => $this->staff['manager']->id, 'approved_at' => now()]);
        $this->scan();
        $this->assertSame([], $this->told('approval.needed'));
        $this->assertSame(['waiter'], $this->told('schedule.mine'));
    }

    public function test_a_purchase_order_above_the_managers_limit_goes_to_the_owner_alone(): void
    {
        $this->purchaseOrder(19000000);
        $tooLarge = $this->purchaseOrder(21000000);
        $this->scan();

        $this->assertSame(['owner', 'owner', 'manager'], $this->told('approval.needed'));
        $this->assertDatabaseMissing('system_notifications', ['user_id' => $this->staff['manager']->id, 'event_key' => 'approval.needed:purchase-order:'.$tooLarge]);
    }

    public function test_the_owner_decides_which_roles_hear_about_a_kind(): void
    {
        $this->guestOrders();
        $this->scan();
        $chosen = NotificationTypes::recipients();
        $chosen['order.new'] = ['owner'];
        $this->actingAs($this->staff['owner'])->post(route('f03.settings.save'), [
            'recipients' => $chosen, 'stock_expiry_days' => 5, 'debt_due_warning_days' => 10, 'asset_maintenance_warning_days' => 14,
        ])->assertSessionHasNoErrors()->assertRedirect(route('f03.settings'));
        $this->scan();

        $this->assertSame(['owner'], $this->told('order.new'));
        $this->assertSame(['owner', 'manager', 'cashier', 'waiter'], NotificationTypes::recipients()['guest.call']);
        $this->assertSame(10, ShopSettings::int('debt_due_warning_days'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'notification.recipients_changed', 'user_id' => $this->staff['owner']->id]);
    }

    public function test_staff_of_another_branch_are_not_told(): void
    {
        [$here, $elsewhere] = [$this->add('branches', ['code' => 'A', 'name' => 'Quán A']), $this->add('branches', ['code' => 'B', 'name' => 'Quán B'])];
        DB::table('cafe_tables')->update(['branch_id' => $here]);
        $this->staff['waiter']->forceFill(['branch_id' => $elsewhere])->save();
        $this->staff['cashier']->forceFill(['branch_id' => $here])->save();
        $this->post('/qr/test-token/request', ['type' => 'call_staff'])->assertRedirect();
        $this->scan();

        $this->assertSame(['owner', 'manager', 'cashier'], $this->told('guest.call'));
    }

    public function test_every_kind_is_told_and_opens_a_page_its_reader_may_see(): void
    {
        $this->somethingOfEverything();
        $this->scan();

        $kinds = DB::table('system_notifications')->distinct()->pluck('event')->sort()->values()->all();
        $expected = array_values(array_diff(array_keys(NotificationTypes::ALL), ['finance.alert', 'system.error']));
        sort($expected);
        $this->assertSame($expected, $kinds);
        $this->assertSame([], array_diff([...ServiceNotices::OPEN_EVENTS, ...OfficeNotices::OPEN_EVENTS, ...UpkeepNotices::OPEN_EVENTS], $kinds));

        $people = collect($this->staff)->keyBy('id');
        foreach (DB::table('system_notifications')->get() as $row) {
            $person = $people[$row->user_id];
            $this->assertSame(200, $this->actingAs($person)->followingRedirects()->get($row->link)->status(), $person->role.' mở '.$row->link.' từ "'.$row->title.'"');
        }
    }

    /**
     * One of each thing somebody can be told about.
     */
    private function somethingOfEverything(): void
    {
        ['owner' => $owner, 'manager' => $manager, 'cashier' => $cashier, 'waiter' => $waiter, 'barista' => $barista, 'warehouse' => $warehouse] = $this->staff;
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        // At the counter: a new round, a bill asked for, a drink ready, one that cannot be made, one cancelled, money in and out.
        $this->guestOrders();
        $this->actingAs($cashier)->post('/staff/batches/1/confirm')->assertRedirect();
        $this->guestOrders(4);
        $this->actingAs($cashier)->post('/staff/batches/2/confirm')->assertRedirect();
        $this->guestOrders();
        $orderId = (int) DB::table('orders')->value('id');
        DB::table('order_items')->where('id', 1)->update(['status' => 'ready', 'ready_at' => now()]);
        $this->add('kitchen_events', ['order_item_id' => 2, 'event_type' => 'out_of_stock', 'reason' => 'Hết sữa', 'actor_id' => $barista->id]);
        $this->add('order_items', ['order_batch_id' => 1, 'product_id' => $this->productId, 'name_snapshot' => 'Trà đào', 'unit_price' => 30000, 'quantity' => 1, 'line_total' => 30000,
            'status' => 'cancelled', 'cancel_reason' => 'Khách đổi ý', 'cancelled_by' => $cashier->id, 'cancelled_at' => now()]);
        $this->add('service_requests', ['cafe_table_id' => $this->tableId, 'type' => 'call_staff', 'status' => 'open']);
        $this->add('service_requests', ['cafe_table_id' => $this->tableId, 'table_session_id' => DB::table('orders')->value('table_session_id'), 'type' => 'request_bill', 'status' => 'open']);
        $payment = ['order_id' => $orderId, 'user_id' => $cashier->id, 'amount' => 20000, 'status' => 'succeeded'];
        $this->add('payments', $payment + ['method' => 'cash', 'request_key' => 'a']);
        $this->add('payments', $payment + ['method' => 'transfer', 'request_key' => 'b', 'reconcile_status' => 'mismatch', 'reconciled_by' => $this->staff['accountant']->id]);
        $this->add('refunds', ['order_id' => $orderId, 'user_id' => $cashier->id, 'method' => 'cash', 'amount' => 5000, 'reason' => 'Thu dư', 'request_key' => 'c']);
        $this->add('reservations', ['code' => 'DB0001', 'name' => 'Chị Mai', 'phone' => '0900000001', 'reserved_at' => now()->addHours(3), 'guests' => 4, 'status' => 'pending']);

        // For the people who run the shop: shifts, approvals, staff, customers.
        $shift = $this->add('cash_shifts', ['opened_by' => $cashier->id, 'opened_at' => now()->subHours(8), 'opening_cash' => 0, 'status' => 'closed', 'closed_by' => $cashier->id, 'closed_at' => now(), 'difference' => -20000]);
        $this->add('cash_shifts', ['opened_by' => $cashier->id, 'opened_at' => now()->subDays(3), 'opening_cash' => 0, 'status' => 'open', 'register_name' => 'Quầy 2']);
        $this->add('cash_shift_adjustments', ['cash_shift_id' => $shift, 'amount_delta' => 20000, 'reason' => 'Quên ghi', 'requested_by' => $cashier->id, 'status' => 'pending']);
        $this->add('finance_vouchers', ['direction' => 'out', 'category_code' => 'other', 'amount' => 300000, 'fund' => 'cash', 'description' => 'Sửa ống nước', 'source_key' => 'v1', 'status' => 'pending_approval', 'user_id' => $cashier->id]);
        $account = (int) (DB::table('finance_accounts')->value('id') ?? $this->add('finance_accounts', ['code' => 'CASH', 'name' => 'Tiền mặt', 'kind' => 'cash']));
        $this->add('finance_opening_requests', ['finance_account_id' => $account, 'amount' => 1000000, 'occurred_at' => now(), 'requested_by' => $cashier->id, 'status' => 'pending']);
        $debt = ['party_name' => 'Anh Bình', 'kind' => 'payable', 'amount' => 2000000, 'created_by' => $manager->id];
        $this->add('business_debts', $debt + ['status' => 'pending_approval']);
        $this->add('business_debts', $debt + ['status' => 'open', 'due_on' => $tomorrow]);
        $milk = $this->add('ingredients', ['name' => 'Sữa tươi', 'unit' => 'ml', 'stock_milli' => 1000, 'low_stock_milli' => 5000000]);
        $this->add('purchase_requests', ['code' => 'PR1', 'ingredient_id' => $milk, 'quantity_milli' => 1000000, 'requested_by' => $barista->id, 'status' => 'pending', 'reason' => 'Sắp hết sữa']);
        $this->purchaseOrder(500000);
        $store = (int) (DB::table('warehouses')->value('id') ?? $this->add('warehouses', ['name' => 'Kho chính']));
        $this->add('stocktakes', ['code' => 'KK1', 'warehouse_id' => $store, 'request_key' => 'kk1', 'created_by' => $warehouse->id, 'status' => 'submitted', 'kind' => 'periodic']);
        $this->add('stock_lots', ['ingredient_id' => $milk, 'warehouse_id' => $store, 'code' => 'LO1', 'quantity_milli' => 1000, 'expires_on' => $tomorrow]);
        $morning = $this->add('work_shifts', ['code' => 'SANG', 'name' => 'Ca sáng', 'start_time' => '07:00', 'end_time' => '12:00']);
        $this->add('work_schedules', ['user_id' => $waiter->id, 'work_shift_id' => $morning, 'work_date' => $tomorrow, 'status' => 'registered']);
        DB::table('work_schedules')->insert(['user_id' => $barista->id, 'work_shift_id' => $morning, 'work_date' => $tomorrow, 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()->subMinutes(2)]);
        $this->add('leave_requests', ['user_id' => $waiter->id, 'kind' => 'leave', 'start_date' => $tomorrow, 'end_date' => $tomorrow, 'status' => 'pending']);
        $this->add('leave_requests', ['user_id' => $cashier->id, 'kind' => 'leave', 'start_date' => $tomorrow, 'end_date' => $tomorrow, 'status' => 'rejected', 'approved_by' => $owner->id, 'approved_at' => now()]);
        $worked = $this->add('attendance_records', ['user_id' => $barista->id, 'work_date' => $today, 'created_by' => $barista->id]);
        $this->add('attendance_adjustments', ['attendance_record_id' => $worked, 'requested_by' => $barista->id, 'reason' => 'Quên quét ra ca', 'status' => 'pending']);
        $this->add('reviews', ['kind' => 'shop', 'rating' => 5, 'author_name' => 'Chị Lan', 'status' => 'pending']);
        $this->add('contact_messages', ['code' => 'LH1', 'kind' => 'question', 'name' => 'Anh Tú', 'message' => 'Quán có chỗ đậu xe không?', 'status' => 'new']);
        $machine = $this->add('business_assets', ['name' => 'Máy pha', 'category' => 'Máy móc', 'acquired_on' => $today, 'cost' => 10000000]);
        $this->add('asset_maintenances', ['business_asset_id' => $machine, 'kind' => 'maintenance', 'scheduled_on' => $tomorrow, 'status' => 'scheduled']);
    }
}
