<?php

namespace Tests\Feature\C08;

use App\Domains\Shared\PaymentService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveryManagementTest extends TestCase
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

    private function seedCatalog(): void
    {
        if (DB::table('warehouses')->count() === 0) {
            DB::table('warehouses')->insert([
                'code' => 'MAIN',
                'name' => 'Kho chính',
                'is_default' => true,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->productId = (int) DB::table('products')->insertGetId([
            'name' => 'Cà phê sữa đá',
            'category' => 'Cà phê',
            'price' => 35000,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->ingredientId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt Arabica',
            'unit' => 'g',
            'stock_milli' => 1000000,
            'reserved_milli' => 0,
            'avg_cost' => '500.0000',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_recipes')->insert([
            'product_id' => $this->productId,
            'ingredient_id' => $this->ingredientId,
            'quantity_milli' => 20000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ensureOpenShift(User $cashier): void
    {
        if (! DB::table('cash_shifts')->whereNull('closed_at')->exists()) {
            $this->actingAs($cashier)
                ->post('/staff/shift/open', ['opening_cash' => 100000])
                ->assertRedirect();
        }
    }

    private function createZone(User $admin, array $overrides = []): int
    {
        $response = $this->actingAs($admin)->postJson('/ops/c08/zones', array_merge([
            'name' => 'Quận 1 Trung tâm',
            'description' => 'Phường Bến Nghé, Bến Thành',
            'fee' => 15000,
            'max_distance_km' => 5,
            'surcharge_amount' => 5000,
            'surcharge_label' => 'Phụ phí giờ cao điểm',
            'free_shipping_threshold' => 100000,
            'active' => true,
        ], $overrides))->assertCreated();

        return (int) $response->json('data.id');
    }

    public function test_c08_01_02_03_04_zones_fee_rules_address_verification_and_create_delivery_order(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $cashier = $this->makeStaff('cashier');

        $zoneId = $this->createZone($owner);

        // C08.03: Cập nhật & bật/tắt khu vực giao hàng.
        $this->actingAs($manager)->postJson('/ops/c08/zones/'.$zoneId, [
            'name' => 'Quận 1 Nội thành',
            'description' => 'Bán kính 5km quanh quán',
            'fee' => 18000,
            'max_distance_km' => 5,
        ])->assertOk()->assertJsonPath('data.fee', 18000);

        // C08.04: Lưu quy tắc phí giao hàng (số nguyên VND).
        $this->actingAs($manager)->postJson('/ops/c08/zones/'.$zoneId.'/fee-rules', [
            'fee' => 15000,
            'surcharge_amount' => 5000,
            'surcharge_label' => 'Mưa lớn',
            'free_shipping_threshold' => 100000,
        ])->assertOk()->assertJsonPath('data.surcharge_amount', 5000);

        // C08.02: Kiểm tra SĐT / địa chỉ / khoảng cách / vùng tắt.
        $this->actingAs($cashier)->postJson('/ops/c08/verify-address', [
            'delivery_zone_id' => $zoneId,
            'phone' => '123',
            'address' => '12 Nguyễn Huệ, Q1',
        ])->assertStatus(422)->assertJsonPath('data.serviceable', false);

        $this->actingAs($cashier)->postJson('/ops/c08/verify-address', [
            'delivery_zone_id' => $zoneId,
            'phone' => '0901234567',
            'address' => '12 Nguyễn Huệ, Q1',
            'distance_km' => 8.5,
        ])->assertStatus(422)->assertJsonPath('data.serviceable', false);

        $this->actingAs($cashier)->postJson('/ops/c08/verify-address', [
            'delivery_zone_id' => $zoneId,
            'phone' => '0901234567',
            'address' => '12 Nguyễn Huệ, Q1',
            'distance_km' => 3.2,
            'order_subtotal' => 70000,
            'apply_surcharge' => true,
        ])->assertOk()
            ->assertJsonPath('data.serviceable', true)
            ->assertJsonPath('data.fee_breakdown.total_fee', 20000);

        // Miễn phí khi đạt ngưỡng 100.000đ.
        $this->actingAs($cashier)->postJson('/ops/c08/verify-address', [
            'delivery_zone_id' => $zoneId,
            'phone' => '0901234567',
            'address' => '12 Nguyễn Huệ, Q1',
            'order_subtotal' => 105000,
            'apply_surcharge' => true,
        ])->assertOk()
            ->assertJsonPath('data.fee_breakdown.free_applied', true)
            ->assertJsonPath('data.fee_breakdown.total_fee', 0);

        // Tắt vùng -> verify báo không phục vụ.
        $this->actingAs($owner)->postJson('/ops/c08/zones/'.$zoneId.'/toggle')->assertOk()->assertJsonPath('data.active', false);
        $this->actingAs($cashier)->postJson('/ops/c08/verify-address', [
            'delivery_zone_id' => $zoneId,
            'phone' => '0901234567',
            'address' => '12 Nguyễn Huệ, Q1',
        ])->assertStatus(422);
        $this->actingAs($owner)->postJson('/ops/c08/zones/'.$zoneId.'/toggle')->assertOk()->assertJsonPath('data.active', true);

        // C08.01: Tạo đơn giao hàng mới + idempotency.
        $key = (string) Str::uuid();
        $payload = [
            'request_key' => $key,
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Nguyễn Văn An',
            'phone' => '0901234567',
            'address' => '12 Nguyễn Huệ, Phường Bến Nghé, Q1',
            'distance_km' => 2.5,
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ];

        $created = $this->actingAs($cashier)->postJson('/ops/c08/orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.delivery_fee', 15000);

        $deliveryId = (int) $created->json('data.delivery_id');

        // Replay cùng request_key + payload -> không tạo đơn thứ 2.
        $this->actingAs($cashier)->postJson('/ops/c08/orders', $payload)->assertOk()->assertJsonPath('data._replayed', true);
        $this->assertSame(1, DB::table('deliveries')->count());

        // Cùng request_key nhưng khác payload -> 409 Conflict.
        $this->actingAs($cashier)->postJson('/ops/c08/orders', array_merge($payload, ['recipient' => 'Người khác']))
            ->assertStatus(409);

        // Kiểm tra giữ chỗ kho & trạng thái tách biệt pha/giao/tiền.
        $this->assertSame(20000, (int) DB::table('ingredients')->where('id', $this->ingredientId)->value('reserved_milli'));

        $this->actingAs($cashier)->get('/ops/c08')
            ->assertOk()
            ->assertSee('Nguyễn Văn An')
            ->assertSee('Pha chế: Chờ pha chế')
            ->assertSee('Giao: Chờ lấy món')
            ->assertSee('Tiền: Chưa thanh toán');

        // C08.01: Tiếp nhận đơn channel = 'delivery' có sẵn chưa gắn deliveries.
        $existingOrderId = (int) DB::table('orders')->insertGetId([
            'order_code' => 'ORD-EXT-01',
            'channel' => 'delivery',
            'source' => 'web',
            'status' => 'open',
            'delivery_fee' => 0,
            'contact_name' => 'Trần Thị Bình',
            'contact_phone' => '0908887766',
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $extBatchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $existingOrderId,
            'source' => 'web',
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_batch_id' => $extBatchId,
            'product_id' => $this->productId,
            'name_snapshot' => 'Cà phê sữa đá',
            'unit_price' => 35000,
            'quantity' => 1,
            'line_total' => 35000,
            'status' => 'ready',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($cashier)->postJson('/ops/c08/orders/'.$existingOrderId.'/attach', [
            'delivery_zone_id' => $zoneId,
            'address' => '99 Đồng Khởi, Q1',
            'request_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertDatabaseHas('deliveries', ['order_id' => $existingOrderId, 'status' => 'waiting']);
        $this->assertSame(15000, (int) DB::table('orders')->where('id', $existingOrderId)->value('delivery_fee'));
        $this->assertGreaterThan(0, $deliveryId);
    }

    public function test_c08_01_the_new_order_page_takes_several_dishes_with_toppings_and_says_what_comes_next(): void
    {
        $this->seedCatalog();
        $cashier = $this->makeStaff('cashier');
        $this->ensureOpenShift($cashier);
        $toppingId = (int) DB::table('product_toppings')->insertGetId(['product_id' => $this->productId, 'name' => 'Kem muối', 'price' => 8000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($cashier)->get('/ops/c08/create')->assertOk()->assertSee('Chưa có khu vực giao hàng nào đang bật');
        $zoneId = $this->createZone($this->makeStaff('manager'));
        foreach (['owner', 'manager', 'cashier'] as $role) {
            $this->actingAs($this->makeStaff($role))->get('/ops/c08/create')->assertOk()
                ->assertSee('action="'.route('c08.orders.store').'"', false)
                ->assertSee('Quận 1 Trung tâm')->assertSee('miễn phí từ 100.000 ₫')->assertSee('Cộng phụ phí khu vực')
                ->assertSee('Khách trả')->assertDontSee('Chưa có khu vực giao hàng nào đang bật');
            $this->postJson('/staff/pos/draft', ['cart_key' => 'delivery', 'request_key' => (string) Str::uuid(), 'lines' => []])->assertOk();
        }

        $sent = $this->actingAs($cashier)->post('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(), 'delivery_zone_id' => $zoneId, 'recipient' => 'Chị Hoa', 'phone' => '0901234567',
            'address' => '12 Nguyễn Huệ, Quận 1', 'address_verified' => 1, 'assigned_to' => '', 'note' => 'Gọi trước khi tới',
            'items' => [
                ['product_id' => $this->productId, 'quantity' => 1],
                ['product_id' => $this->productId, 'quantity' => 1, 'topping_ids' => [$toppingId], 'note' => 'Ít đá'],
            ],
        ]);
        $delivery = DB::table('deliveries')->sole();
        $sent->assertRedirect('/ops/c08/'.$delivery->id);
        $this->assertSame([35000, 43000], DB::table('order_items')->orderBy('id')->pluck('line_total')->map(fn ($total): int => (int) $total)->all());
        $this->assertSame(15000, (int) DB::table('orders')->where('id', $delivery->order_id)->value('delivery_fee'));

        $page = '/ops/c08/'.$delivery->id;
        $this->get($page)->assertOk()->assertSee('Việc tiếp theo')->assertSee('Chờ pha chế làm xong món')->assertSee('Chờ pha')->assertDontSee('pending');
        DB::table('order_items')->update(['status' => 'ready']);
        $this->get($page)->assertSee('Chọn người giao rồi bấm Lưu phân công');
        $this->post($page.'/assign', ['assigned_to' => $cashier->id])->assertRedirect();
        $this->get($page)->assertSee('bấm Bắt đầu xuất giao');
        $this->post($page.'/status', ['status' => 'dispatched', 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->get($page)->assertSee('bấm Xác nhận đã giao');
        $this->post($page.'/status', ['status' => 'delivered', 'cod_received' => 93000, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->get($page)->assertSee('Nhận tiền vào ca đang mở');
        $this->post($page.'/reconcile', ['amount' => 93000, 'received' => 1, 'request_key' => (string) Str::uuid()])->assertRedirect();
        $this->get($page)->assertSee('Đơn giao này đã xong');
        $this->assertSame('completed', DB::table('orders')->where('id', $delivery->order_id)->value('status'));
    }

    public function test_c08_05_06_07_10_full_success_lifecycle_cod_and_idempotent_reconcile(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $shipper = $this->makeStaff('waiter');

        $zoneId = $this->createZone($owner);
        $this->ensureOpenShift($cashier);

        $created = $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Lê Minh',
            'phone' => '0912345678',
            'address' => '55 Pasteur, Q1',
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->assertCreated();

        $deliveryId = (int) $created->json('data.delivery_id');
        $orderId = (int) $created->json('data.order_id');
        $itemId = (int) DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)
            ->value('i.id');

        // C08.05: Phân công shipper nội bộ.
        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/assign', [
            'assigned_to' => $shipper->id,
        ])->assertOk();

        // C08.06: Món chưa pha xong -> xuất giao bị chặn 409.
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/status', [
            'status' => 'dispatched',
        ])->assertStatus(409);

        // KDS pha xong -> trừ kho 20g.
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/ready', ['request_key' => (string) Str::uuid()])->assertOk();

        // Shipper xuất giao thành công.
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/status', [
            'status' => 'dispatched',
        ])->assertOk()->assertJsonPath('data.status', 'dispatched');

        // C08.07: Sai số tiền COD (payable = 35.000 + 15.000 = 50.000) -> 422.
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/status', [
            'status' => 'delivered',
            'cod_received' => 40000,
        ])->assertStatus(422);

        // Giao thành công với đúng COD 50.000 -> đơn vẫn open chờ đối soát COD.
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/status', [
            'status' => 'delivered',
            'cod_received' => 50000,
        ])->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.cod_received', 50000)
            ->assertJsonPath('data.order_completed', false);

        $this->assertSame('open', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame(0, DB::table('payments')->where('order_id', $orderId)->count());

        // C08.10: Đối soát COD vào ca đang mở (chống trùng idempotency + chặn đối soát lần 2).
        $reconcileKey = (string) Str::uuid();
        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/reconcile', [
            'amount' => 50000,
            'received' => true,
            'request_key' => $reconcileKey,
        ])->assertOk()
            ->assertJsonPath('data.completed', true)
            ->assertJsonPath('data._replayed', false);

        // Replay cùng key + payload -> không thu lần 2.
        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/reconcile', [
            'amount' => 50000,
            'received' => true,
            'request_key' => $reconcileKey,
        ])->assertOk()->assertJsonPath('data._replayed', true);

        // Gửi key khác -> bị chặn 409 (đã đối soát trước đó).
        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/reconcile', [
            'amount' => 50000,
            'received' => true,
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        $this->assertSame(1, DB::table('payments')->where('order_id', $orderId)->count());
        $this->assertSame('completed', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertNotNull(DB::table('deliveries')->where('id', $deliveryId)->value('reconciled_at'));
    }

    public function test_c08_08_09_failed_delivery_redelivery_and_return_without_stock_restoration_plus_refund(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $shipper = $this->makeStaff('waiter');

        $zoneId = $this->createZone($owner);
        $this->ensureOpenShift($cashier);

        $created = $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Phạm Thu Hà',
            'phone' => '0987654321',
            'address' => '88 Hai Bà Trưng, Q1',
            'assigned_to' => $shipper->id,
            'items' => [
                ['product_id' => $this->productId, 'quantity' => 1],
            ],
        ])->assertCreated();

        $deliveryId = (int) $created->json('data.delivery_id');
        $orderId = (int) $created->json('data.order_id');
        $itemId = (int) DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)
            ->value('i.id');

        // Khách thanh toán trước qua chuyển khoản (35.000 + 15.000 = 50.000).
        PaymentService::recordPayment($orderId, [
            'method' => 'transfer',
            'amount' => 50000,
            'request_key' => (string) Str::uuid(),
            'reference' => 'VCB-PREPAID-01',
        ], $cashier->id);

        // Pha món & xuất giao.
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/ready', ['request_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/status', ['status' => 'dispatched'])->assertOk();

        // Stock hiện tại: 1.000.000 - 20.000 = 980.000.
        $this->assertSame(980000, (int) DB::table('ingredients')->where('id', $this->ingredientId)->value('stock_milli'));

        // C08.08: Báo giao thất bại (thiếu lý do -> 422; đủ lý do -> failed).
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/fail', ['failure_reason' => ''])->assertStatus(422);
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/fail', [
            'failure_reason' => 'Khách không nghe máy lần 1',
            'contact_action' => 'retry_contact',
            'contact_note' => 'Hẹn gọi lại sau 15 phút',
        ])->assertOk()->assertJsonPath('data.status', 'failed');

        // Cho phép giao lại failed -> dispatched, rồi lại fail lần 2.
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/status', ['status' => 'dispatched'])->assertOk();
        $this->actingAs($shipper)->postJson('/ops/c08/'.$deliveryId.'/fail', [
            'failure_reason' => 'Khách hủy nhận hàng',
            'contact_action' => 'return_to_shop',
        ])->assertOk();

        // Thêm 1 món pending trong lượt gọi bổ sung để kiểm chứng nhánh releaseForItem song song với nhánh đã pha!
        $pendingBatchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'source' => 'pos',
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'confirmed_by' => $cashier->id,
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pendingItemId = (int) DB::table('order_items')->insertGetId([
            'order_batch_id' => $pendingBatchId,
            'product_id' => $this->productId,
            'name_snapshot' => 'Cà phê sữa đá',
            'unit_price' => 35000,
            'quantity' => 1,
            'line_total' => 35000,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_reservations')->insert([
            'order_item_id' => $pendingItemId,
            'ingredient_id' => $this->ingredientId,
            'quantity_milli' => 20000,
            'status' => 'reserved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ingredients')->where('id', $this->ingredientId)->update(['reserved_milli' => 20000]);

        // C08.09: Cashier không có quyền hoàn đơn có hoàn tiền -> 403!
        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/return', [
            'failure_reason' => 'Khách từ chối nhận',
        ])->assertStatus(403);

        // Manager xử lý trả đơn + hoàn tiền transfer.
        $this->actingAs($manager)->postJson('/ops/c08/'.$deliveryId.'/return', [
            'failure_reason' => 'Khách từ chối nhận hàng',
            'refund_action' => 'refund_now',
            'refund_method' => 'transfer',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.released_count', 1)
            ->assertJsonPath('data.waste_recorded', 1);

        // Kho: món đã pha KHÔNG cộng lại tồn (vẫn 980.000), món chưa pha đã trả reserved_milli về 0!
        $ingredient = DB::table('ingredients')->find($this->ingredientId);
        $this->assertSame(980000, (int) $ingredient->stock_milli);
        $this->assertSame(0, (int) $ingredient->reserved_milli);

        // Ghi nhận hao hụt vào waste_classifications cho món đã pha, không ghi cho món chưa pha.
        $this->assertSame(1, DB::table('waste_classifications')->where('order_item_id', $itemId)->where('kind', 'cancelled_after_prep')->count());
        $this->assertSame(0, DB::table('waste_classifications')->where('order_item_id', $pendingItemId)->count());

        // Hoàn tiền đúng 50.000, đơn đóng cancelled, không nhân đôi doanh thu.
        $this->assertDatabaseHas('refunds', [
            'order_id' => $orderId,
            'amount' => 50000,
            'method' => 'transfer',
        ]);
        $this->assertSame('cancelled', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame('returned', DB::table('deliveries')->where('id', $deliveryId)->value('status'));
    }

    public function test_c08_05_shipper_privacy_isolation_between_two_shippers(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $shipperA = $this->makeStaff('waiter');
        $shipperB = $this->makeStaff('waiter');

        $zoneId = $this->createZone($owner);

        $d1 = (int) $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Khách A',
            'phone' => '0901111111',
            'address' => '111 Địa chỉ bí mật A',
            'assigned_to' => $shipperA->id,
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->json('data.delivery_id');

        $d2 = (int) $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Khách B',
            'phone' => '0902222222',
            'address' => '222 Địa chỉ riêng tư B',
            'assigned_to' => $shipperB->id,
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->json('data.delivery_id');

        // Shipper A chỉ thấy đơn của mình ở danh sách /ops/c08, tuyệt đối không thấy địa chỉ/SĐT của khách B.
        $this->actingAs($shipperA)->get('/ops/c08')
            ->assertOk()
            ->assertSee('111 Địa chỉ bí mật A')
            ->assertDontSee('222 Địa chỉ riêng tư B')
            ->assertDontSee('0902222222');

        $this->actingAs($shipperA)->getJson('/ops/c08')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $d1);

        // Shipper A xem chi tiết hoặc cập nhật đơn của Shipper B -> 403 Forbidden.
        $this->actingAs($shipperA)->get('/ops/c08/'.$d2)->assertStatus(403);
        $this->actingAs($shipperA)->getJson('/ops/c08/'.$d2)->assertStatus(403);
        $this->actingAs($shipperA)->postJson('/ops/c08/'.$d2.'/status', ['status' => 'dispatched'])->assertStatus(403);
        $this->actingAs($shipperA)->postJson('/ops/c08/'.$d2.'/fail', ['failure_reason' => 'Test'])->assertStatus(403);

        // Shipper A xem được chi tiết đơn của chính mình.
        $this->actingAs($shipperA)->get('/ops/c08/'.$d1)->assertOk()->assertSee('111 Địa chỉ bí mật A');
    }

    public function test_c08_11_provider_integration_secret_masking_mapping_and_outbox_retry(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $barista = $this->makeStaff('barista');
        $zoneId = $this->createZone($owner);

        $rawSecret = 'AHA_LIVE_SECRET_KEY_99887766';
        $saved = $this->actingAs($owner)->postJson('/ops/c08/integrations', [
            'name' => 'Ahamove HCM',
            'provider_code' => 'ahamove',
            'mode' => 'sandbox',
            'endpoint' => 'https://api.ahamove.test/orders',
            'api_key' => $rawSecret,
            'active' => true,
        ])->assertOk();

        $providerId = (int) $saved->json('data.id');

        // Không bao giờ trả secret thô ra JSON hoặc HTML view!
        $jsonResp = $this->actingAs($owner)->getJson('/ops/c08/integrations')->assertOk();
        $this->assertStringNotContainsString($rawSecret, $jsonResp->getContent());
        $this->assertSame('************7766', $jsonResp->json('data.0.secret_masked'));

        $htmlResp = $this->actingAs($owner)->get('/ops/c08/integrations')->assertOk();
        $htmlResp->assertDontSee($rawSecret);
        $htmlResp->assertSee('************7766');

        // Tạo đơn và tạo vận đơn giả lập lỗi -> đưa vào outbox_events để retry.
        $created = $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Võ Tấn Đạt',
            'phone' => '0933445566',
            'address' => '15 Lê Thánh Tôn, Q1',
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->assertCreated();
        $deliveryId = (int) $created->json('data.delivery_id');
        $orderId = (int) $created->json('data.order_id');
        $itemId = (int) DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)
            ->value('i.id');

        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/shipment', [
            'integration_id' => $providerId,
            'simulate_failure' => true,
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.sync_status', 'retry_pending');

        $outbox = DB::table('outbox_events')
            ->where('aggregate_type', 'delivery')
            ->where('aggregate_id', $deliveryId)
            ->where('event_type', 'delivery.provider_retry')
            ->first();
        $this->assertNotNull($outbox);
        $this->assertSame('pending', $outbox->status);

        // Retry thành công qua Outbox.
        $this->actingAs($owner)->postJson('/ops/c08/integrations/outbox/'.$outbox->id.'/retry')
            ->assertOk()
            ->assertJsonPath('data.ok', true);

        $this->assertSame('processed', DB::table('outbox_events')->where('id', $outbox->id)->value('status'));

        // Pha xong -> đồng bộ trạng thái IN_TRANSIT từ ĐVVC -> ánh xạ thành dispatched.
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/start', ['request_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($barista)->postJson('/ops/c01/items/'.$itemId.'/ready', ['request_key' => (string) Str::uuid()])->assertOk();

        $this->actingAs($cashier)->postJson('/ops/c08/'.$deliveryId.'/provider-sync', [
            'integration_id' => $providerId,
            'external_status' => 'IN_TRANSIT',
        ])->assertOk()
            ->assertJsonPath('data.mapped_status', 'dispatched')
            ->assertJsonPath('data.status', 'dispatched');
    }

    public function test_c08_12_delivery_stats_real_data_and_empty_state(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $shipper = $this->makeStaff('waiter');

        // Trống dữ liệu -> hiển thị "Chưa có dữ liệu".
        $this->actingAs($owner)->get('/ops/c08/stats')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->getJson('/ops/c08/stats')->assertOk()->assertJsonPath('data.has_data', false);

        $zoneId = $this->createZone($owner);
        $this->ensureOpenShift($cashier);

        // Đơn 1: Giao thành công (30 phút) & đối soát COD 50.000.
        $d1 = (int) $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Khách 1',
            'phone' => '0901000001',
            'address' => '10 Lê Lợi, Q1',
            'assigned_to' => $shipper->id,
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->json('data.delivery_id');

        DB::table('deliveries')->where('id', $d1)->update([
            'status' => 'delivered',
            'cod_received' => 50000,
            'dispatched_at' => now()->subMinutes(30),
            'delivered_at' => now(),
            'reconciled_at' => now(),
        ]);

        // Đơn 2: Trả hàng.
        $d2 = (int) $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Khách 2',
            'phone' => '0901000002',
            'address' => '20 Lê Lợi, Q1',
            'assigned_to' => $shipper->id,
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->json('data.delivery_id');
        DB::table('deliveries')->where('id', $d2)->update([
            'status' => 'returned',
            'failure_reason' => 'Không liên hệ được',
        ]);

        $stats = $this->actingAs($owner)->getJson('/ops/c08/stats')->assertOk();
        $stats->assertJsonPath('data.has_data', true)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.delivered', 1)
            ->assertJsonPath('data.returned', 1)
            ->assertJsonPath('data.success_rate', 50)
            ->assertJsonPath('data.avg_delivery_minutes', 30)
            ->assertJsonPath('data.total_delivery_fee', 15000)
            ->assertJsonPath('data.total_cod_reconciled', 50000);
    }

    public function test_c08_rbac_server_side_enforces_403_strictly(): void
    {
        $this->seedCatalog();
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');
        $barista = $this->makeStaff('barista');
        $warehouse = $this->makeStaff('warehouse');
        $marketing = $this->makeStaff('marketing');

        $zoneId = $this->createZone($owner);
        $d1 = (int) $this->actingAs($cashier)->postJson('/ops/c08/orders', [
            'request_key' => (string) Str::uuid(),
            'delivery_zone_id' => $zoneId,
            'recipient' => 'Khách RBAC',
            'phone' => '0909998887',
            'address' => '01 Trần Hưng Đạo, Q1',
            'assigned_to' => $waiter->id,
            'items' => [['product_id' => $this->productId, 'quantity' => 1]],
        ])->json('data.delivery_id');

        // Barista, Warehouse, Marketing -> 403 toàn bộ module C08.
        foreach ([$barista, $warehouse, $marketing] as $blockedUser) {
            $this->actingAs($blockedUser)->get('/ops/c08')->assertStatus(403);
            $this->actingAs($blockedUser)->get('/ops/c08/create')->assertStatus(403);
            $this->actingAs($blockedUser)->get('/ops/c08/zones')->assertStatus(403);
            $this->actingAs($blockedUser)->get('/ops/c08/integrations')->assertStatus(403);
            $this->actingAs($blockedUser)->get('/ops/c08/stats')->assertStatus(403);
            $this->actingAs($blockedUser)->get('/ops/c08/'.$d1)->assertStatus(403);
        }

        // Cashier bị 403 ở các cấu hình chỉ dành cho owner/manager (C08.03, C08.04, C08.11, hoàn tiền chờ).
        $this->actingAs($cashier)->get('/ops/c08/zones')->assertStatus(403);
        $this->actingAs($cashier)->postJson('/ops/c08/zones', ['name' => 'Test', 'description' => 'Desc', 'fee' => 10000])->assertStatus(403);
        $this->actingAs($cashier)->postJson('/ops/c08/zones/'.$zoneId.'/fee-rules', ['surcharge_amount' => 0, 'free_shipping_threshold' => 0])->assertStatus(403);
        $this->actingAs($cashier)->get('/ops/c08/integrations')->assertStatus(403);
        $this->actingAs($cashier)->postJson('/ops/c08/integrations', ['name' => 'X', 'provider_code' => 'custom'])->assertStatus(403);
        $this->actingAs($cashier)->postJson('/ops/c08/'.$d1.'/complete-refund', ['method' => 'cash', 'reason' => 'Test', 'request_key' => (string) Str::uuid()])->assertStatus(403);

        // Waiter bị 403 ở tạo đơn, phân công, đối soát, cấu hình, thống kê, trả đơn.
        $this->actingAs($waiter)->get('/ops/c08/create')->assertStatus(403);
        $this->actingAs($waiter)->get('/ops/c08/stats')->assertStatus(403);
        $this->actingAs($waiter)->get('/ops/c08/zones')->assertStatus(403);
        $this->actingAs($waiter)->get('/ops/c08/integrations')->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c08/'.$d1.'/assign', ['assigned_to' => $waiter->id])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c08/'.$d1.'/reconcile', ['amount' => 50000, 'received' => true])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c08/'.$d1.'/return', ['failure_reason' => 'Test'])->assertStatus(403);
    }
}
