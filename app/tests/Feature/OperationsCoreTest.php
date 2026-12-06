<?php

namespace Tests\Feature;

use App\Http\Controllers\SupplierController;
use App\Models\User;
use App\Support\CashDrawer;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\Stock;
use App\Support\StockLots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationsCoreTest extends TestCase
{
    use RefreshDatabase;

    private function ownerAndIngredient(): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner);
        $ingredient = DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê nhập kho', 'unit' => 'kg', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$owner, $ingredient];
    }

    private function document(int $ingredient, string $kind, float $quantity, array $values = [], array $lineValues = []): int
    {
        $data = [
            'kind' => $kind, 'warehouse_id' => DB::table('warehouses')->value('id'),
            'request_key' => (string) Str::uuid(), 'reason' => 'Chứng từ kiểm thử',
            'lines' => [array_replace(['ingredient_id' => $ingredient, 'quantity' => $quantity, 'total_cost' => 100000], $lineValues)],
        ];
        $this->post('/admin/warehouse/documents', array_replace($data, $values))->assertRedirect()->assertSessionHasNoErrors();

        return (int) DB::table('stock_documents')->where('request_key', $data['request_key'])->value('id');
    }

    public function test_purchase_receive_six_then_four_pay_partial_and_return_one_preserves_stock_and_debt(): void
    {
        [$owner, $ingredient] = $this->ownerAndIngredient();
        $this->post('/admin/suppliers', ['code' => 'NCC01', 'name' => 'Nhà cung cấp cà phê', 'active' => 1])->assertRedirect();
        $supplier = DB::table('suppliers')->value('id');
        $this->post('/admin/purchasing', [
            'supplier_id' => $supplier, 'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredient, 'quantity' => 10, 'total_cost' => 100000]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $purchase = DB::table('purchase_orders')->first();
        $line = DB::table('purchase_order_lines')->first();
        $this->assertSame(0, DB::table('ingredients')->value('stock_milli'));
        $first = $this->document($ingredient, 'receipt', 6, ['purchase_order_id' => $purchase->id, 'supplier_id' => $supplier], ['purchase_order_line_id' => $line->id]);
        $this->postJson('/admin/warehouse/documents/'.$first.'/post')->assertStatus(409);
        $this->post('/admin/purchasing/'.$purchase->id.'/approve')->assertRedirect();
        $this->post('/admin/warehouse/documents/'.$first.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/warehouse/documents/'.$first.'/post')->assertRedirect();
        $this->assertSame(6000, DB::table('ingredients')->value('stock_milli'));
        $this->assertSame(60000, SupplierController::balance($supplier));
        $payment = ['supplier_id' => $supplier, 'amount' => 60000, 'direction' => 'out', 'method' => 'transfer', 'reference' => 'BANK-01', 'request_key' => (string) Str::uuid()];
        $this->post('/admin/suppliers/payments', $payment)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/suppliers/payments', $payment)->assertRedirect();
        $this->assertDatabaseCount('supplier_payments', 1);
        $second = $this->document($ingredient, 'receipt', 4, ['purchase_order_id' => $purchase->id, 'supplier_id' => $supplier], ['purchase_order_line_id' => $line->id]);
        $this->post('/admin/warehouse/documents/'.$second.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $purchase->id, 'status' => 'received']);
        $lot = DB::table('stock_lots')->where('stock_document_id', $second)->first();
        $return = $this->document($ingredient, 'return', 1, ['supplier_id' => $supplier], ['stock_lot_id' => $lot->id]);
        $this->post('/admin/warehouse/documents/'.$return.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(9000, DB::table('ingredients')->value('stock_milli'));
        $this->assertSame(30000, SupplierController::balance($supplier));
        $this->get('/admin/purchasing')->assertOk()->assertSee('Nhà cung cấp cà phê');
        $this->get('/admin/suppliers')->assertOk()->assertSee('30.000');
    }

    public function test_document_post_and_reverse_are_idempotent_and_movements_are_preserved(): void
    {
        [$owner, $ingredient] = $this->ownerAndIngredient();
        $document = $this->document($ingredient, 'receipt', 10);
        $this->assertSame(0, DB::table('ingredients')->value('stock_milli'));
        $this->post('/admin/warehouse/documents/'.$document.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/warehouse/documents/'.$document.'/post')->assertRedirect();
        $this->assertSame(10000, DB::table('ingredients')->value('stock_milli'));
        $this->post('/admin/warehouse/documents/'.$document.'/reverse', ['reason' => 'Sai chứng từ'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/warehouse/documents/'.$document.'/reverse', ['reason' => 'Sai chứng từ'])->assertRedirect();
        $this->assertSame(0, DB::table('ingredients')->value('stock_milli'));
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('stock_documents', ['id' => $document, 'status' => 'reversed']);
    }

    public function test_transfer_between_warehouses_preserves_global_stock_and_expiry(): void
    {
        [$owner, $ingredient] = $this->ownerAndIngredient();
        $receipt = $this->document($ingredient, 'receipt', 10, [], ['expires_on' => now()->addDays(10)->toDateString()]);
        $this->post('/admin/warehouse/documents/'.$receipt.'/post');
        $this->post('/admin/warehouse/locations', ['name' => 'Kho tầng 2'])->assertRedirect();
        $target = DB::table('warehouses')->where('name', 'Kho tầng 2')->value('id');
        $lot = DB::table('stock_lots')->first();
        $transfer = $this->document($ingredient, 'transfer', 4, ['target_warehouse_id' => $target], ['stock_lot_id' => $lot->id]);
        $this->post('/admin/warehouse/documents/'.$transfer.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(10000, DB::table('ingredients')->value('stock_milli'));
        $this->assertSame(6000, DB::table('stock_lots')->where('warehouse_id', $lot->warehouse_id)->sum('quantity_milli'));
        $this->assertDatabaseHas('stock_lots', ['warehouse_id' => $target, 'quantity_milli' => 4000, 'expires_on' => $lot->expires_on]);
        $this->get('/admin/warehouse')->assertOk()->assertSee('Kho tầng 2');
    }

    public function test_expired_lots_are_excluded_from_reservation_and_fefo_consumes_earliest_valid_lot(): void
    {
        [$owner, $ingredient] = $this->ownerAndIngredient();
        foreach ([1, 5] as $days) {
            $receipt = $this->document($ingredient, 'receipt', 1, [], ['expires_on' => now()->addDays($days)->toDateString()]);
            $this->post('/admin/warehouse/documents/'.$receipt.'/post')->assertRedirect()->assertSessionHasNoErrors();
        }
        $product = DB::table('products')->insertGetId(['name' => 'Món FEFO', 'category' => 'Cà phê', 'price' => 30000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_recipes')->insert(['product_id' => $product, 'ingredient_id' => $ingredient, 'quantity_milli' => 500, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 1]]])->assertRedirect()->assertSessionHasNoErrors();
        $item = DB::table('order_items')->first();
        DB::transaction(fn () => Stock::consumeForItem($item->id));
        $this->assertSame(500, DB::table('stock_lots')->orderBy('id')->value('quantity_milli'));
        $this->assertSame(1000, DB::table('stock_lots')->orderByDesc('id')->value('quantity_milli'));
        $this->travel(2)->days();
        $this->postJson('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 3]]])->assertStatus(409);
        $this->assertSame(1500, DB::table('ingredients')->value('stock_milli'));
    }

    public function test_booking_table_conflicts_checkin_session_and_waiting_list(): void
    {
        [$owner] = $this->ownerAndIngredient();
        $this->travelTo(now()->setTime(10, 0));
        ShopSettings::save(['booking_capacity' => '20']);
        $table = DB::table('cafe_tables')->insertGetId(['name' => 'Bàn tiếp khách', 'live_name' => 'Bàn tiếp khách', 'capacity' => 4, 'active' => true, 'qr_token' => Str::random(40), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Lan', 'Hoa'] as $name) {
            $this->post('/staff/reservations', ['name' => $name, 'phone' => '0901234567', 'reserved_at' => now()->format('Y-m-d\TH:i'), 'guests' => 2, 'staff_request_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        }
        $first = DB::table('reservations')->orderBy('id')->first();
        $second = DB::table('reservations')->orderByDesc('id')->first();
        $this->post('/staff/reservations/'.$first->id.'/seat', ['cafe_table_id' => $table, 'action' => 'assign'])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/staff/reservations/'.$second->id.'/seat', ['cafe_table_id' => $table, 'action' => 'assign'])->assertStatus(409);
        $this->post('/staff/reservations/'.$first->id.'/seat', ['cafe_table_id' => $table, 'action' => 'arrive'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/staff/reservations/'.$first->id.'/seat', ['cafe_table_id' => $table, 'action' => 'arrive'])->assertRedirect();
        $this->assertDatabaseCount('table_sessions', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->post('/staff/waiting-guests', ['name' => 'Khách chờ', 'guests' => 3])->assertRedirect();
        $waiting = DB::table('waiting_guests')->value('id');
        $this->post('/staff/waiting-guests/'.$waiting, ['status' => 'called'])->assertRedirect();
        $this->get('/staff/reservations')->assertOk()->assertSee('Đã gọi khách')->assertSee('Phiên phục vụ');
    }

    public function test_warehouse_supplier_and_purchasing_endpoints_are_owner_only(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cashier']));
        foreach (['/admin/warehouse', '/admin/suppliers', '/admin/purchasing'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/admin/suppliers', ['code' => 'BAD', 'name' => 'Không được tạo', 'active' => 1])->assertForbidden();
        $this->assertDatabaseCount('suppliers', 0);
    }

    private function deliveryOrder(User $owner, int $fee = 15000): array
    {
        $product = DB::table('products')->insertGetId(['name' => 'Cà phê giao hàng', 'category' => 'Cà phê', 'price' => 35000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($owner)->post('/staff/delivery-zones', ['name' => 'Nội thành', 'description' => 'Các tuyến phố đã xác minh tại Vinh', 'fee' => $fee])->assertRedirect()->assertSessionHasNoErrors();
        $zone = DB::table('delivery_zones')->value('id');
        $data = [
            'request_key' => (string) Str::uuid(), 'delivery_zone_id' => $zone, 'recipient' => 'Người nhận thử',
            'phone' => '0901234567', 'address' => 'Địa chỉ giao kiểm thử', 'address_verified' => 1,
            'items' => [['product_id' => $product, 'quantity' => 2]],
        ];
        $this->post('/staff/deliveries', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/staff/deliveries', $data)->assertRedirect();
        $this->assertDatabaseCount('deliveries', 1);

        return [DB::table('deliveries')->first(), DB::table('orders')->first()];
    }

    public function test_delivery_assignment_cod_and_reconciliation_do_not_duplicate_revenue(): void
    {
        [$owner] = $this->ownerAndIngredient();
        [$delivery,$order] = $this->deliveryOrder($owner);
        $driver = User::factory()->create(['role' => 'barista']);
        $other = User::factory()->create(['role' => 'barista']);
        $url = '/staff/deliveries/'.$delivery->id;
        $this->assertSame(85000, OrderLedger::summary($order)['outstanding']);
        $this->postJson($url, ['status' => 'dispatched', 'assigned_to' => $driver->id])->assertStatus(409);
        DB::table('order_items')->update(['status' => 'ready']);
        $this->post($url, ['status' => 'dispatched', 'assigned_to' => $driver->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($other)->get('/staff/deliveries')->assertOk()->assertDontSee('Địa chỉ giao kiểm thử');
        $this->postJson($url, ['status' => 'delivered', 'cod_received' => 85000])->assertForbidden();
        $this->actingAs($driver)->get('/staff/deliveries')->assertOk()->assertSee('Địa chỉ giao kiểm thử');
        $this->postJson($url, ['status' => 'delivered', 'cod_received' => 10000])->assertStatus(422);
        $this->post($url, ['status' => 'delivered', 'cod_received' => 85000])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, OrderLedger::summary($order)['paid']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'open']);
        $this->actingAs($owner)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();
        $this->post($url.'/reconcile', ['amount' => 85000, 'received' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/reconcile', ['amount' => 85000, 'received' => 1])->assertRedirect();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'completed']);
        $this->assertSame(585000, CashDrawer::summary(CashDrawer::current())['expected']);
        $this->get('/staff/orders/'.$order->id.'/print')->assertOk()->assertSee('Phí giao hàng')->assertSee('85.000');
    }

    public function test_failed_delivery_requires_reason_and_return_does_not_restock_prepared_drinks(): void
    {
        [$owner] = $this->ownerAndIngredient();
        [$delivery,$order] = $this->deliveryOrder($owner);
        $driver = User::factory()->create(['role' => 'cashier']);
        DB::table('order_items')->update(['status' => 'ready']);
        $url = '/staff/deliveries/'.$delivery->id;
        $this->post($url, ['status' => 'dispatched', 'assigned_to' => $driver->id])->assertRedirect();
        $this->post($url, ['status' => 'failed'])->assertSessionHasErrors('failure_reason');
        $this->post($url, ['status' => 'failed', 'failure_reason' => 'Không liên lạc được'])->assertRedirect()->assertSessionHasNoErrors();
        $before = DB::table('stock_movements')->count();
        $this->post($url, ['status' => 'returned', 'failure_reason' => 'Đồ uống đã pha, khách không nhận'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($before, DB::table('stock_movements')->count());
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled', 'delivery_fee' => 0]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_receive_over_order_quantity_rolls_back_document_and_stock(): void
    {
        [$owner,$ingredient] = $this->ownerAndIngredient();
        $supplier = DB::table('suppliers')->insertGetId(['code' => 'LIMIT', 'name' => 'Nhà cung cấp giới hạn', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/admin/purchasing', ['supplier_id' => $supplier, 'request_key' => (string) Str::uuid(), 'lines' => [['ingredient_id' => $ingredient, 'quantity' => 10, 'total_cost' => 100000]]])->assertRedirect();
        $purchase = DB::table('purchase_orders')->first();
        $line = DB::table('purchase_order_lines')->first();
        $this->post('/admin/purchasing/'.$purchase->id.'/approve');
        $doc = $this->document($ingredient, 'receipt', 11, ['purchase_order_id' => $purchase->id, 'supplier_id' => $supplier], ['purchase_order_line_id' => $line->id]);
        $this->postJson('/admin/warehouse/documents/'.$doc.'/post')->assertStatus(409);
        $this->assertSame(0, DB::table('ingredients')->value('stock_milli'));
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('stock_documents', ['id' => $doc, 'status' => 'draft']);
        $this->assertSame(0, SupplierController::balance($supplier));
    }

    public function test_reversing_waste_preserves_original_lot_expiry(): void
    {
        [$owner, $ingredient] = $this->ownerAndIngredient();
        $expiry = now()->addDay()->toDateString();
        $receipt = $this->document($ingredient, 'receipt', 10, [], ['expires_on' => $expiry]);
        $this->post('/admin/warehouse/documents/'.$receipt.'/post')->assertRedirect();
        $lot = DB::table('stock_lots')->first();
        $this->travel(2)->days();
        $waste = $this->document($ingredient, 'waste', 10, [], ['stock_lot_id' => $lot->id]);
        $this->post('/admin/warehouse/documents/'.$waste.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/warehouse/documents/'.$waste.'/reverse', ['reason' => 'Điều chỉnh phiếu xuất'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(10000, DB::table('ingredients')->value('stock_milli'));
        $this->assertSame(0, StockLots::usable(DB::table('ingredients')->first()));
        $this->assertSame($expiry, DB::table('stock_lots')->orderByDesc('id')->value('expires_on'));
    }
}
