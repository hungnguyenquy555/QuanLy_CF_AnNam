<?php

namespace Tests\Feature\C01;

use App\Domains\System\Services\F03_Notification\NotificationScanner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class KdsTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    private int $ingredientId;

    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    /**
     * Một món có công thức 20 g cà phê, kho 1.000 g.
     */
    private function seedCatalog(): void
    {
        $this->productId = DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa đá', 'category' => 'Cà phê', 'price' => 35000, 'available' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->ingredientId = DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt', 'unit' => 'g', 'stock_milli' => 1000000, 'reserved_milli' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_recipes')->insert([
            'product_id' => $this->productId, 'ingredient_id' => $this->ingredientId, 'quantity_milli' => 20000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Đơn mang đi qua luồng quầy đang chạy: lượt được xác nhận và giữ nguyên liệu ngay.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function takeaway(User $cashier, array $items): object
    {
        if (! DB::table('cash_shifts')->whereNull('closed_at')->exists()) {
            $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 100000])->assertRedirect();
        }
        $this->actingAs($cashier)->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => $items])->assertRedirect();

        return DB::table('orders')->orderByDesc('id')->first();
    }

    private function firstItemId(object $order): int
    {
        return (int) DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $order->id)->orderBy('i.id')->value('i.id');
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    public function test_c01_board_shows_confirmed_ticket_with_place_note_and_add_on(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 2, 'note' => 'Ít ngọt nhiều đá']]);

        $this->actingAs($barista)->get('/ops/c01')
            ->assertOk()
            ->assertSee('Mang đi #'.$order->pickup_number)
            ->assertSee('Ít ngọt nhiều đá')
            ->assertSee('Chưa có dữ liệu');

        $addOnBatch = DB::table('order_batches')->insertGetId([
            'order_id' => $order->id, 'request_key' => $this->key(), 'receipt_token' => Str::random(48),
            'status' => 'confirmed', 'confirmed_at' => now()->addSecond(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $addOnBatch, 'product_id' => $this->productId, 'name_snapshot' => 'Cà phê sữa đá',
            'unit_price' => 35000, 'quantity' => 1, 'line_total' => 35000, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $board = $this->actingAs($barista)->getJson('/ops/c01')->assertOk();
        $this->assertCount(2, $board->json('data.queue'));
        $this->assertFalse($board->json('data.queue.0.is_add_on'));
        $this->assertTrue($board->json('data.queue.1.is_add_on'));
        $this->assertSame(2, $board->json('data.queue.0.items.0.remaining_quantity'));
        $this->assertSame(3, $board->json('data.counts.pending'));

        $firstBatch = (int) DB::table('order_batches')->where('order_id', $order->id)->min('id');
        $sync = $this->actingAs($barista)->getJson('/ops/c01/sync?since='.$firstBatch)->assertOk();
        $this->assertSame([$addOnBatch], $sync->json('missed_batch_ids'));
        $this->assertSame($addOnBatch, $sync->json('last_batch_id'));
        $alertBefore = $sync->json('alert');

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$this->firstItemId($order).'/start', ['request_key' => $this->key()])->assertOk();
        $after = $this->actingAs($barista)->getJson('/ops/c01/sync')->assertOk();
        $this->assertSame($alertBefore, $after->json('alert'), 'Bắt đầu pha không được phát âm thanh lần nữa.');
        $this->assertNotSame($sync->json('state'), $after->json('state'));
    }

    public function test_c01_start_consumes_stock_once_even_when_sent_twice(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 2]]);
        $itemId = $this->firstItemId($order);
        $this->assertSame(40000, (int) DB::table('ingredients')->where('id', $this->ingredientId)->value('reserved_milli'));

        $key = $this->key();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $key])
            ->assertOk()->assertJsonPath('data.status', 'preparing')->assertJsonPath('data._replayed', false);
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $key])
            ->assertOk()->assertJsonPath('data._replayed', true);
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $this->key()])->assertStatus(409);

        $this->assertSame(1, DB::table('stock_movements')->where('order_item_id', $itemId)->where('type', 'consume')->count());
        $ingredient = DB::table('ingredients')->find($this->ingredientId);
        $this->assertSame(960000, (int) $ingredient->stock_milli);
        $this->assertSame(0, (int) $ingredient->reserved_milli);
        $item = DB::table('order_items')->find($itemId);
        $this->assertSame('preparing', $item->status);
        $this->assertSame($barista->id, (int) $item->started_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'kds.item.started', 'subject_id' => $itemId]);
    }

    public function test_c01_ready_and_serve_record_staff_time_and_notify(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $waiter = $this->makeStaff('waiter');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $itemId = $this->firstItemId($order);

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/ready', ['request_key' => $this->key()])->assertStatus(409);
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/ready', ['request_key' => $this->key()])
            ->assertOk()->assertJsonPath('data.status', 'ready');

        $this->assertNotNull(DB::table('order_items')->where('id', $itemId)->value('ready_at'));
        $this->assertDatabaseHas('outbox_events', ['event_type' => 'kds.item_ready', 'aggregate_type' => 'order', 'aggregate_id' => $order->id]);
        $this->assertDatabaseHas('kitchen_events', ['order_item_id' => $itemId, 'event_type' => 'ready', 'actor_id' => $barista->id]);

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/serve', ['request_key' => $this->key()])->assertForbidden();
        $this->actingAs($waiter)->get('/ops/c01')->assertOk()->assertSee('Đã giao');
        $this->actingAs($waiter)->postJson('/ops/c01/items/'.$itemId.'/serve', ['request_key' => $this->key()])
            ->assertOk()->assertJsonPath('data.status', 'served');

        $item = DB::table('order_items')->find($itemId);
        $this->assertSame('served', $item->status);
        $this->assertSame($waiter->id, (int) $item->served_by);
        $this->assertNotNull($item->served_at);
    }

    public function test_c01_complete_batch_only_finishes_lines_still_preparing(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $order = $this->takeaway($cashier, [
            ['product_id' => $this->productId, 'quantity' => 1],
            ['product_id' => $this->productId, 'quantity' => 1, 'note' => 'Không đá'],
        ]);
        $batchId = (int) DB::table('order_batches')->where('order_id', $order->id)->value('id');
        [$first, $second] = DB::table('order_items')->where('order_batch_id', $batchId)->orderBy('id')->pluck('id')->all();

        $this->actingAs($barista)->postJson('/ops/c01/batches/'.$batchId.'/start', ['request_key' => $this->key()])
            ->assertOk()->assertJsonPath('data.count', 2);
        $this->assertSame(2, DB::table('stock_movements')->where('type', 'consume')->count());

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$first.'/ready', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/batches/'.$batchId.'/ready', ['request_key' => $this->key()])
            ->assertOk()->assertJsonPath('data.count', 1);
        $this->assertSame('ready', DB::table('order_items')->where('id', $second)->value('status'));
        $this->actingAs($barista)->postJson('/ops/c01/batches/'.$batchId.'/ready', ['request_key' => $this->key()])->assertStatus(409);
        $this->assertSame(2, DB::table('stock_movements')->where('type', 'consume')->count());
    }

    public function test_c01_remake_consumes_extra_stock_once_per_request(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $itemId = $this->firstItemId($order);
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $this->key()])->assertOk();

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/remake', ['request_key' => $this->key(), 'reason' => 'Đổ ly'])->assertStatus(409);
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/ready', ['request_key' => $this->key()])->assertOk();

        $key = $this->key();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/remake', ['request_key' => $key, 'reason' => 'Khách chê nhạt'])
            ->assertOk()->assertJsonPath('data.remake_no', 1);
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/remake', ['request_key' => $key, 'reason' => 'Khách chê nhạt'])
            ->assertOk()->assertJsonPath('data._replayed', true);

        $this->assertSame(1, DB::table('stock_movements')->where('order_item_id', $itemId)->where('type', 'reprepare')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('order_item_id', $itemId)->where('type', 'consume')->count());
        $this->assertSame(960000, (int) DB::table('ingredients')->where('id', $this->ingredientId)->value('stock_milli'));
        $item = DB::table('order_items')->find($itemId);
        $this->assertSame('preparing', $item->status);
        $this->assertSame(1, (int) $item->reprepare_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'kds.item.remake', 'subject_id' => $itemId]);
    }

    public function test_c01_out_of_stock_alerts_warehouse_and_manager_resolves(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $manager = $this->makeStaff('manager');
        $warehouse = $this->makeStaff('warehouse');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $itemId = $this->firstItemId($order);

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/issue', [
            'request_key' => $this->key(), 'type' => 'out_of_stock', 'reason' => 'Hết sữa đặc',
            'ingredient_id' => $this->ingredientId, 'mark_sold_out' => true,
        ])->assertOk()->assertJsonPath('data.product_sold_out', true);

        $this->assertFalse((bool) DB::table('products')->where('id', $this->productId)->value('available'));
        app(NotificationScanner::class)->scanLive();
        $this->assertDatabaseHas('system_notifications', ['user_id' => $warehouse->id, 'title' => 'Pha chế báo hết nguyên liệu']);
        $this->assertDatabaseHas('system_notifications', ['user_id' => $manager->id, 'title' => 'Pha chế báo hết nguyên liệu']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'kds.item.out_of_stock', 'subject_id' => $itemId]);
        $this->assertSame('pending', DB::table('order_items')->where('id', $itemId)->value('status'));
        $this->assertNotNull($this->actingAs($barista)->getJson('/ops/c01')->json('data.queue.0.items.0.open_issue'));

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/issue', [
            'request_key' => $this->key(), 'type' => 'unable', 'reason' => 'Máy xay hỏng',
        ])->assertOk();
        app(NotificationScanner::class)->scanLive();
        $this->assertDatabaseHas('system_notifications', ['user_id' => $manager->id, 'title' => 'Pha chế báo không thể làm món']);
        $this->assertDatabaseMissing('system_notifications', ['user_id' => $warehouse->id, 'title' => 'Pha chế báo không thể làm món']);

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/resolve', ['note' => 'Đổi món'])->assertForbidden();
        $this->actingAs($manager)->postJson('/ops/c01/items/'.$itemId.'/resolve', ['note' => 'Đã đổi sang trà'])->assertOk();
        $this->assertNull($this->actingAs($barista)->getJson('/ops/c01')->json('data.queue.0.items.0.open_issue'));
        $this->actingAs($manager)->postJson('/ops/c01/items/'.$itemId.'/resolve', ['note' => 'Lần hai'])->assertStatus(409);

        app(NotificationScanner::class)->scanLive();
        $this->assertSame([$warehouse->id], DB::table('system_notifications')->whereNull('read_at')->pluck('user_id')->all(), 'Kho vẫn cần mua, quản lý đã xử lý xong');
    }

    public function test_c01_manager_changes_priority_with_reason_and_queue_reorders(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $manager = $this->makeStaff('manager');
        $first = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $second = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $secondItem = $this->firstItemId($second);

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$secondItem.'/priority', ['priority' => 5, 'reason' => 'Khách VIP'])->assertForbidden();
        $this->actingAs($manager)->postJson('/ops/c01/items/'.$secondItem.'/priority', ['priority' => 5])->assertStatus(422);
        $this->actingAs($manager)->postJson('/ops/c01/items/'.$secondItem.'/priority', ['priority' => 5, 'reason' => 'Khách VIP'])->assertOk();

        $queue = $this->actingAs($barista)->getJson('/ops/c01')->json('data.queue');
        $this->assertSame((int) $second->id, $queue[0]['order_id']);
        $this->assertSame((int) $first->id, $queue[1]['order_id']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'kds.item.priority', 'subject_id' => $secondItem, 'reason' => 'Khách VIP']);
    }

    public function test_c01_cancelled_items_warn_and_after_prep_cancel_is_waste_without_stock_return(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $order = $this->takeaway($cashier, [
            ['product_id' => $this->productId, 'quantity' => 1],
            ['product_id' => $this->productId, 'quantity' => 1],
        ]);
        [$before, $after] = DB::table('order_items')->orderBy('id')->pluck('id')->all();

        $this->actingAs($barista)->postJson('/ops/c01/items/'.$after.'/start', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($cashier)->post('/staff/items/'.$before.'/cancel', ['reason' => 'Khách đổi ý'])->assertRedirect();
        $this->actingAs($cashier)->post('/staff/items/'.$after.'/cancel', ['reason' => 'Khách về sớm'])->assertRedirect();

        $ingredient = DB::table('ingredients')->find($this->ingredientId);
        $this->assertSame(980000, (int) $ingredient->stock_milli, 'Món hủy sau pha không được cộng lại kho.');
        $this->assertSame(0, (int) $ingredient->reserved_milli);
        $this->assertSame(1, DB::table('waste_classifications')->where('order_item_id', $after)->count());

        $this->actingAs($barista)->get('/ops/c01')->assertOk()
            ->assertSee('Món vừa bị hủy')
            ->assertSee('Khách đổi ý')
            ->assertSee('chưa pha: đã trả nguyên liệu giữ chỗ')
            ->assertSee('đã pha: ghi hao hụt, không hoàn kho');
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$before.'/start', ['request_key' => $this->key()])->assertStatus(409);
    }

    public function test_c01_change_notice_shows_delta_and_requires_acknowledgement(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $itemId = $this->firstItemId($order);
        $historyId = DB::table('order_status_histories')->insertGetId([
            'order_id' => $order->id, 'order_item_id' => $itemId, 'actor_id' => $cashier->id, 'action' => 'item.note_changed',
            'snapshot' => json_encode(['changes' => ['note' => ['from' => null, 'to' => 'Ít đá']]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $changes = $this->actingAs($barista)->getJson('/ops/c01')->json('data.changes');
        $this->assertCount(1, $changes);
        $this->assertStringContainsString('Ít đá', $changes[0]['delta']);

        $this->actingAs($barista)->postJson('/ops/c01/changes/'.$historyId.'/ack')->assertOk()->assertJsonPath('data.created', true);
        $this->actingAs($barista)->postJson('/ops/c01/changes/'.$historyId.'/ack')->assertOk()->assertJsonPath('data.created', false);
        $this->assertSame(1, DB::table('kitchen_events')->where('event_type', 'change_ack')->count());
        $this->assertCount(0, $this->actingAs($barista)->getJson('/ops/c01')->json('data.changes'));
    }

    public function test_c01_overdue_line_is_flagged_against_station_sla_without_cancelling(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $manager = $this->makeStaff('manager');
        $this->actingAs($manager)->postJson('/ops/c01/stations', ['code' => 'bar', 'name' => 'Quầy bar', 'sla_minutes' => 5])->assertOk();
        DB::table('products')->where('id', $this->productId)->update(['station_code' => 'bar']);
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        DB::table('order_batches')->where('order_id', $order->id)->update(['confirmed_at' => now()->subMinutes(12)]);

        $board = $this->actingAs($barista)->getJson('/ops/c01')->assertOk();
        $this->assertSame(300, $board->json('data.queue.0.items.0.sla_seconds'));
        $this->assertTrue($board->json('data.queue.0.items.0.is_overdue'));
        $this->assertSame(1, $board->json('data.counts.overdue'));
        $this->assertSame('pending', DB::table('order_items')->where('order_batch_id', DB::table('order_batches')->where('order_id', $order->id)->value('id'))->value('status'));
        $this->actingAs($barista)->get('/ops/c01')->assertOk()->assertSee('Quá giờ');
    }

    public function test_c01_station_filter_routes_lines_to_configured_station(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $manager = $this->makeStaff('manager');
        $this->actingAs($barista)->postJson('/ops/c01/stations', ['code' => 'bar', 'name' => 'Quầy bar', 'sla_minutes' => 5])->assertForbidden();
        $this->actingAs($manager)->postJson('/ops/c01/stations', ['code' => 'bar', 'name' => 'Quầy bar', 'sla_minutes' => 5])->assertOk();
        $this->actingAs($manager)->postJson('/ops/c01/stations', ['code' => 'tea', 'name' => 'Quầy trà', 'sla_minutes' => 8])->assertOk();
        $this->actingAs($manager)->postJson('/ops/c01/stations', ['code' => 'tea', 'name' => 'Quầy trà sữa', 'sla_minutes' => 9])->assertOk();
        $this->assertSame(2, DB::table('kitchen_stations')->count());
        $this->assertSame('Quầy trà sữa', DB::table('kitchen_stations')->where('code', 'tea')->value('name'));

        $tea = DB::table('products')->insertGetId([
            'name' => 'Trà đào', 'category' => 'Trà', 'price' => 30000, 'available' => true, 'station_code' => 'tea',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->where('id', $this->productId)->update(['station_code' => 'bar']);
        $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1], ['product_id' => $tea, 'quantity' => 1]]);

        $barQueue = $this->actingAs($barista)->getJson('/ops/c01?station=bar')->json('data.queue');
        $this->assertCount(1, $barQueue[0]['items']);
        $this->assertSame('Cà phê sữa đá', $barQueue[0]['items'][0]['name_snapshot']);
        $this->assertCount(2, $this->actingAs($barista)->getJson('/ops/c01')->json('data.queue.0.items'));
        $this->actingAs($manager)->get('/ops/c01/stations')->assertOk()->assertSee('Quầy trà sữa');
    }

    public function test_c01_history_and_stats_split_wait_make_served_cancelled_and_remake(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $manager = $this->makeStaff('manager');
        $this->actingAs($manager)->get('/ops/c01/stats')->assertOk()->assertSee('Chưa có dữ liệu');

        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 2], ['product_id' => $this->productId, 'quantity' => 1]]);
        [$made, $cancelled] = DB::table('order_items')->orderBy('id')->pluck('id')->all();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$made.'/start', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$made.'/ready', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$made.'/remake', ['request_key' => $this->key(), 'reason' => 'Đổ ly'])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$made.'/ready', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($cashier)->postJson('/ops/c01/items/'.$made.'/serve', ['request_key' => $this->key()])->assertOk();
        $this->actingAs($cashier)->post('/staff/items/'.$cancelled.'/cancel', ['reason' => 'Khách đổi ý'])->assertRedirect();

        $history = $this->actingAs($barista)->getJson('/ops/c01/history')->assertOk()->json('data');
        $this->assertSame(['served', 'ready', 'remake', 'ready', 'start'], array_column($history, 'event_type'));
        $this->assertSame($barista->name, $history[4]['actor_name']);
        $this->assertCount(1, $this->actingAs($barista)->getJson('/ops/c01/history?event=remake')->json('data'));
        $this->actingAs($barista)->get('/ops/c01/history')->assertOk()->assertSee('Pha lại')->assertSee('Đổ ly');

        $stats = $this->actingAs($manager)->getJson('/ops/c01/stats')->assertOk()->json('data');
        $this->assertSame(1, $stats['wait_samples']);
        $this->assertSame(2, $stats['make_samples']);
        $this->assertSame(2, $stats['served_quantity']);
        $this->assertSame(1, $stats['cancelled_quantity']);
        $this->assertSame(0, $stats['cancelled_after_prep']);
        $this->assertSame(1, $stats['remake_count']);
        $this->assertSame(2, $stats['by_product'][0]['served']);
        $this->actingAs($manager)->get('/ops/c01/stats')->assertOk()->assertSee('Cà phê sữa đá');
        $this->actingAs($barista)->getJson('/ops/c01/stats')->assertForbidden();
        $this->assertNotNull($order);
    }

    public function test_c01_roles_without_kitchen_rights_are_forbidden(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');
        $accountant = $this->makeStaff('accountant');
        $order = $this->takeaway($cashier, [['product_id' => $this->productId, 'quantity' => 1]]);
        $itemId = $this->firstItemId($order);
        $batchId = (int) DB::table('order_batches')->where('order_id', $order->id)->value('id');

        $this->actingAs($accountant)->get('/ops/c01')->assertForbidden();
        $this->actingAs($accountant)->getJson('/ops/c01/sync')->assertForbidden();
        $this->actingAs($waiter)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => $this->key()])->assertForbidden();
        $this->actingAs($waiter)->postJson('/ops/c01/batches/'.$batchId.'/start', ['request_key' => $this->key()])->assertForbidden();
        $this->actingAs($waiter)->postJson('/ops/c01/items/'.$itemId.'/remake', ['request_key' => $this->key(), 'reason' => 'x'])->assertForbidden();
        $this->actingAs($waiter)->getJson('/ops/c01/history')->assertForbidden();
        $this->assertSame(0, DB::table('stock_movements')->where('type', 'consume')->count());
        $this->assertSame('pending', DB::table('order_items')->where('id', $itemId)->value('status'));
    }
}
