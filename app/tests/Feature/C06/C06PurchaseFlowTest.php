<?php

namespace Tests\Feature\C06;

use App\Domains\Operations\Services\C06_Purchase\PurchaseSchema;
use App\Domains\Operations\Services\C06_Purchase\SupplierDebtPaymentService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class C06PurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function warehouseId(): int
    {
        $id = DB::table('warehouses')->orderBy('id')->value('id');
        if ($id) {
            return (int) $id;
        }

        return (int) DB::table('warehouses')->insertGetId([
            'code' => 'MAIN',
            'name' => 'Kho chính',
            'active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function supplier(string $code = 'NCC01', string $name = 'Cà Phê Cao Nguyên', bool $active = true): int
    {
        return (int) DB::table('suppliers')->insertGetId([
            'code' => $code,
            'name' => $name,
            'active' => $active,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ingredient(string $name, string $unit = 'kg', array $attributes = []): int
    {
        return (int) DB::table('ingredients')->insertGetId($attributes + [
            'name' => $name,
            'unit' => $unit,
            'stock_milli' => 0,
            'reserved_milli' => 0,
            'low_stock_milli' => 0,
            'avg_cost' => '0',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function openCashShift(User $user, int $openingCash = 2_000_000): int
    {
        return (int) DB::table('cash_shifts')->insertGetId([
            'opened_by' => $user->id,
            'opened_at' => now(),
            'opening_cash' => $openingCash,
            'status' => 'open',
            'open_marker' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Kịch bản nghiệm thu SRS C06:
     * Đặt 10 kg (PO nháp & đã duyệt KHÔNG tăng tồn), nhận 6 kg (PO partial), nhận 4 kg (PO completed),
     * chặn nhận vượt 409, thanh toán một phần 500.000 đ, trả 1 kg từ lô gốc -> kiểm tra tồn, lô, công nợ đúng từng đồng & từng gam.
     */
    public function test_c06_srs_acceptance_order_10kg_receive_6_and_4_partial_pay_and_return_1kg(): void
    {
        $owner = $this->staff('owner');
        $warehouse = $this->warehouseId();
        $supplierId = $this->supplier('NCC-CF', 'Nông trại Arabica');
        $coffeeId = $this->ingredient('Hạt Arabica', 'kg');

        // 1. Tạo PO nháp đặt 10 kg giá 1.000.000 VND (100.000 đ/kg)
        $poRes = $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'due_on' => now()->addDays(14)->toDateString(),
            'note' => 'Đặt 10 kg Arabica',
            'lines' => [
                ['ingredient_id' => $coffeeId, 'quantity' => '10', 'total_cost' => 1_000_000],
            ],
        ])->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('grand_total', 1_000_000);

        $poId = (int) $poRes->json('order_id');
        $poLineId = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->value('id');

        // BẤT BIẾN: Đơn mua nháp không làm tăng tồn và không tạo công nợ
        $this->assertSame(0, (int) DB::table('ingredients')->where('id', $coffeeId)->value('stock_milli'));
        $this->assertSame(0, SupplierDebtPaymentService::balance($supplierId));

        // 2. Phê duyệt PO -> vẫn TUYỆT ĐỐI KHÔNG tăng tồn kho & chưa tạo công nợ
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/approve')
            ->assertOk()
            ->assertJsonPath('status', 'approved');
        $this->assertSame(0, (int) DB::table('ingredients')->where('id', $coffeeId)->value('stock_milli'));
        $this->assertSame(0, SupplierDebtPaymentService::balance($supplierId));

        // 3. Nhận đợt 1: 6 kg (tạo nháp trước -> chưa tăng tồn; post -> tăng 6.000 milli, PO = partial, công nợ = 600.000)
        $r1 = $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => false,
            'lines' => [[
                'purchase_order_line_id' => $poLineId,
                'accepted_quantity' => '6',
                'lot_code' => 'LOT-A1',
                'expires_on' => now()->addMonths(6)->toDateString(),
            ]],
        ])->assertCreated()->assertJsonPath('status', 'draft');

        $receipt1Id = (int) $r1->json('document_id');
        $this->assertSame(0, (int) DB::table('ingredients')->where('id', $coffeeId)->value('stock_milli'));

        $this->actingAs($owner)->postJson('/ops/c06/receipts/'.$receipt1Id.'/post')
            ->assertOk()
            ->assertJsonPath('status', 'posted')
            ->assertJsonPath('po_status', 'partial')
            ->assertJsonPath('total_cost', 600_000);

        $this->assertSame(6000, (int) DB::table('ingredients')->where('id', $coffeeId)->value('stock_milli'));
        $this->assertSame(600_000, SupplierDebtPaymentService::balance($supplierId));

        // 4. Thử nhận vượt (nhận thêm 5 kg trong khi chỉ còn thiếu 4 kg) -> chặn 409
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [[
                'purchase_order_line_id' => $poLineId,
                'accepted_quantity' => '5',
                'lot_code' => 'LOT-OVER',
            ]],
        ])->assertStatus(409);

        // 5. Nhận đợt 2: 4 kg (post ngay) -> PO = completed, tồn = 10.000 milli, công nợ = 1.000.000
        $r2 = $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [[
                'purchase_order_line_id' => $poLineId,
                'accepted_quantity' => '4',
                'lot_code' => 'LOT-A2',
                'expires_on' => now()->addMonths(6)->toDateString(),
            ]],
        ])->assertCreated()
            ->assertJsonPath('status', 'posted')
            ->assertJsonPath('po_status', 'completed')
            ->assertJsonPath('total_cost', 400_000);

        $this->assertSame(10000, (int) DB::table('ingredients')->where('id', $coffeeId)->value('stock_milli'));
        $this->assertSame(1_000_000, SupplierDebtPaymentService::balance($supplierId));
        $this->assertSame('completed', DB::table('purchase_orders')->where('id', $poId)->value('status'));

        // 6. Thanh toán một phần 500.000 VND qua chuyển khoản -> công nợ còn 500.000, ghi đúng 1 finance_voucher
        $payRes = $this->actingAs($owner)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 500_000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'UNC-001',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('balance_after', 500_000);

        $this->assertSame(500_000, SupplierDebtPaymentService::balance($supplierId));
        $this->assertSame(1, DB::table('finance_vouchers')->where('category_code', 'supplier_debt')->where('amount', 500_000)->count());
        $this->assertSame(1, DB::table('finance_cash_book')->where('category_code', 'supplier_debt')->where('amount', 500_000)->count());
        $this->assertNotNull($payRes->json('finance_voucher_id'));

        // 7. Trả 1 kg từ lô LOT-A2 (4 kg) -> tồn còn 9.000 milli (9 kg), lô LOT-A2 còn 3.000 milli, công nợ còn 400.000 VND
        $lot2Id = (int) DB::table('stock_lots')->where('code', 'LOT-A2')->value('id');
        $this->actingAs($owner)->postJson('/ops/c06/returns', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'reason' => '1 kg hạt bị ẩm',
            'lines' => [
                ['stock_lot_id' => $lot2Id, 'quantity' => '1'],
            ],
        ])->assertCreated()
            ->assertJsonPath('status', 'posted')
            ->assertJsonPath('total_cost', 100_000);

        $this->assertSame(9000, (int) DB::table('ingredients')->where('id', $coffeeId)->value('stock_milli'));
        $this->assertSame(3000, (int) DB::table('stock_lots')->where('id', $lot2Id)->value('quantity_milli'));
        $this->assertSame(400_000, SupplierDebtPaymentService::balance($supplierId));

        // Kiểm tra giao diện chi tiết đơn mua hiển thị bình thường
        $this->actingAs($owner)->get('/ops/c06/orders/'.$poId)->assertOk()->assertSee('Hạt Arabica');
    }

    public function test_c06_01_and_02_purchase_request_lifecycle_and_reorder_suggestions_subtract_pending_po(): void
    {
        $warehouseStaff = $this->staff('warehouse');
        $manager = $this->staff('manager');
        $supplierId = $this->supplier('NCC-02', 'NCC Sữa');

        // Nguyên liệu tồn 3 kg, đang giữ 1 kg -> khả dụng 2 kg; ngưỡng thấp 5 kg, tối đa 15 kg
        $milkId = $this->ingredient('Sữa tươi', 'l', [
            'stock_milli' => 3000,
            'reserved_milli' => 1000,
            'low_stock_milli' => 5000,
            'max_stock_milli' => 15000,
        ]);

        // Chưa có PO -> đề xuất = 15 - 2 = 13 l (13.000 milli)
        $this->actingAs($warehouseStaff)->getJson('/ops/c06/suggestions')
            ->assertOk()
            ->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.available_milli', 2000)
            ->assertJsonPath('suggestions.0.pending_po_milli', 0)
            ->assertJsonPath('suggestions.0.suggested_milli', 13000);

        // Tạo PR (C06.01) & duyệt
        $prRes = $this->actingAs($warehouseStaff)->postJson('/ops/c06/requests', [
            'request_key' => (string) Str::uuid(),
            'reason' => 'Sữa sắp hết',
            'lines' => [['ingredient_id' => $milkId, 'quantity' => '10']],
        ])->assertCreated()->assertJsonPath('status', 'pending');

        $prId = (int) $prRes->json('request_id');
        $this->assertStringStartsWith('PR-', (string) $prRes->json('code'));

        // Thủ kho không có quyền duyệt PR -> 403
        $this->actingAs($warehouseStaff)->postJson('/ops/c06/requests/'.$prId.'/approve')->assertForbidden();

        // Quản lý duyệt PR
        $this->actingAs($manager)->postJson('/ops/c06/requests/'.$prId.'/approve')
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        // Tạo PO đặt 10 l và duyệt -> pending_po = 10.000, projected = 2 + 10 = 12 > low_stock (5) => KHÔNG còn trong danh sách sắp hết!
        $poId = (int) $this->actingAs($warehouseStaff)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'purchase_request_id' => $prId,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $milkId, 'quantity' => '10', 'total_cost' => 300_000]],
        ])->assertCreated()->json('order_id');

        // PO nháp chưa duyệt -> vẫn chưa tính vào pending_po
        $this->actingAs($warehouseStaff)->getJson('/ops/c06/suggestions')
            ->assertOk()
            ->assertJsonPath('suggestions.0.pending_po_milli', 0);

        // Duyệt PO -> pending_po = 10.000 -> projected = 12.000 > 5.000 -> hết cảnh báo
        $this->actingAs($manager)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertOk();
        $this->actingAs($warehouseStaff)->getJson('/ops/c06/suggestions')
            ->assertOk()
            ->assertJsonCount(0, 'suggestions');

        // Test từ chối PR khác
        $pr2Id = (int) $this->actingAs($warehouseStaff)->postJson('/ops/c06/requests', [
            'request_key' => (string) Str::uuid(),
            'reason' => 'Mua thừa',
            'lines' => [['ingredient_id' => $milkId, 'quantity' => '2']],
        ])->assertCreated()->json('request_id');

        $this->actingAs($manager)->postJson('/ops/c06/requests/'.$pr2Id.'/reject', ['reason' => 'Đã có đơn đặt hàng'])
            ->assertOk()
            ->assertJsonPath('status', 'rejected');
    }

    public function test_c06_04_manager_approval_limit_and_owner_override(): void
    {
        $owner = $this->staff('owner');
        $manager = $this->staff('manager');
        $supplierId = $this->supplier();
        $ingId = $this->ingredient('Cà phê đặc sản', 'kg');

        PurchaseSchema::setManagerApprovalLimit(5_000_000);

        $poId = (int) $this->actingAs($manager)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '50', 'total_cost' => 10_000_000]],
        ])->assertCreated()->json('order_id');

        // Quản lý vượt hạn mức 5 triệu -> 403
        $this->actingAs($manager)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertForbidden();

        // Chủ quán duyệt không giới hạn -> 200
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/approve')
            ->assertOk()
            ->assertJsonPath('status', 'approved');
    }

    public function test_c06_07_and_08_qc_rejected_quantity_excluded_from_stock_and_expiry_guards(): void
    {
        $owner = $this->staff('owner');
        $warehouse = $this->warehouseId();
        $supplierId = $this->supplier();
        $ingId = $this->ingredient('Sữa hạt', 'l', ['shelf_life_days' => 30]);

        $poId = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '10', 'total_cost' => 500_000]],
        ])->assertCreated()->json('order_id');
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertOk();
        $poLineId = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->value('id');

        // C06.08: Nguyên liệu có shelf_life_days bắt buộc nhập expires_on -> thiếu bị 422
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['purchase_order_line_id' => $poLineId, 'accepted_quantity' => '4']],
        ])->assertStatus(422);

        // C06.08: Lô đã hết hạn bị chặn 422
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [[
                'purchase_order_line_id' => $poLineId,
                'accepted_quantity' => '4',
                'expires_on' => now()->subDay()->toDateString(),
            ]],
        ])->assertStatus(422);

        // C06.07: Có số lượng không đạt mà thiếu qc_note -> 422
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [[
                'purchase_order_line_id' => $poLineId,
                'accepted_quantity' => '4',
                'rejected_quantity' => '1',
                'expires_on' => now()->addDays(20)->toDateString(),
            ]],
        ])->assertStatus(422);

        // C06.07: Giao 5 l, đạt 4 l, hỏng 1 l có qc_note -> chỉ 4 l nhập kho, PO vẫn còn thiếu 6 l
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [[
                'purchase_order_line_id' => $poLineId,
                'accepted_quantity' => '4',
                'rejected_quantity' => '1',
                'qc_note' => '1 hộp móp méo không đạt chuẩn',
                'lot_code' => 'SH-01',
                'expires_on' => now()->addDays(20)->toDateString(),
            ]],
        ])->assertCreated()
            ->assertJsonPath('po_status', 'partial')
            ->assertJsonPath('total_cost', 200_000);

        $this->assertSame(4000, (int) DB::table('ingredients')->where('id', $ingId)->value('stock_milli'));
        $detail = $this->actingAs($owner)->getJson('/ops/c06/orders/'.$poId)->assertOk();
        $detail->assertJsonPath('lines.0.received_milli', 4000);
        $detail->assertJsonPath('lines.0.remaining_milli', 6000);
    }

    public function test_c06_09_and_10_integer_discount_and_shipping_allocation_and_separate_shipping_voucher(): void
    {
        $owner = $this->staff('owner');
        $warehouse = $this->warehouseId();
        $supplierId = $this->supplier();
        $i1 = $this->ingredient('Matcha', 'g');
        $i2 = $this->ingredient('Cacao', 'g');
        $i3 = $this->ingredient('Đường', 'g');

        // 1. Chế độ phân bổ phí vận chuyển vào giá nhập: 3 dòng * 100.000 = 300.000, CK 10.000, Ship 5.000 => tổng 295.000
        $poId = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'discount_amount' => 10_000,
            'shipping_cost' => 5_000,
            'shipping_allocation' => 'allocate',
            'lines' => [
                ['ingredient_id' => $i1, 'quantity' => '1', 'total_cost' => 100_000],
                ['ingredient_id' => $i2, 'quantity' => '1', 'total_cost' => 100_000],
                ['ingredient_id' => $i3, 'quantity' => '1', 'total_cost' => 100_000],
            ],
        ])->assertCreated()
            ->assertJsonPath('subtotal', 300_000)
            ->assertJsonPath('discount_amount', 10_000)
            ->assertJsonPath('shipping_cost', 5_000)
            ->assertJsonPath('grand_total', 295_000)
            ->json('order_id');

        $lineSum = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->sum('total_cost');
        $this->assertSame(295_000, $lineSum);

        // 2. Chế độ ghi chi phí vận chuyển riêng: không cộng vào giá nhập kho, post 1 phiếu chi duy nhất
        $po2Id = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'discount_amount' => 0,
            'shipping_cost' => 50_000,
            'shipping_allocation' => 'separate',
            'lines' => [
                ['ingredient_id' => $i1, 'quantity' => '2', 'total_cost' => 200_000],
            ],
        ])->assertCreated()
            ->assertJsonPath('grand_total', 250_000)
            ->json('order_id');

        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$po2Id.'/approve')->assertOk();
        $po2LineId = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $po2Id)->value('id');

        // Nhận từng phần 2 đợt (1 + 1) -> phiếu chi ship chỉ được tạo ĐÚNG 1 LẦN
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$po2Id.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['purchase_order_line_id' => $po2LineId, 'accepted_quantity' => '1']],
        ])->assertCreated()->assertJsonPath('total_cost', 100_000);

        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$po2Id.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['purchase_order_line_id' => $po2LineId, 'accepted_quantity' => '1']],
        ])->assertCreated()->assertJsonPath('total_cost', 100_000);

        $this->assertSame(
            1,
            DB::table('finance_vouchers')->where('source_key', 'c06:po:'.$po2Id.':shipping')->count()
        );
        $this->assertSame(200_000, SupplierDebtPaymentService::balance($supplierId));
    }

    public function test_c06_11_12_14_cash_payment_requires_open_shift_overpay_blocked_and_supplier_refund(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $warehouse = $this->warehouseId();
        $supplierId = $this->supplier('NCC-PAY', 'NCC Thanh Toán');
        $ingId = $this->ingredient('Trà Oolong', 'kg');

        $poId = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '5', 'total_cost' => 500_000]],
        ])->assertCreated()->json('order_id');
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertOk();
        $poLineId = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->value('id');

        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['purchase_order_line_id' => $poLineId, 'accepted_quantity' => '5', 'lot_code' => 'TRA-1']],
        ])->assertCreated();

        // Thanh toán tiền mặt khi chưa mở ca -> 409
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 200_000,
            'method' => 'cash',
            'direction' => 'out',
            'reference' => 'PC-01',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Mở ca két có 100.000 -> trả 200.000 bị chặn 409 (két không đủ tiền)
        $shiftId = $this->openCashShift($owner, 100_000);
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 200_000,
            'method' => 'cash',
            'direction' => 'out',
            'reference' => 'PC-02',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Thanh toán 100.000 tiền mặt thành công -> tạo cash_movements (không tạo finance_voucher trùng)
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 100_000,
            'method' => 'cash',
            'direction' => 'out',
            'reference' => 'PC-03',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('balance_after', 400_000);
        $this->assertDatabaseHas('cash_movements', ['cash_shift_id' => $shiftId, 'type' => 'out', 'amount' => 100_000]);

        // Thử trả vượt dư nợ (450.000 > 400.000) -> 409
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 450_000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'UNC-OVER',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Thanh toán nốt 400.000 qua chuyển khoản -> dư nợ = 0
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 400_000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'UNC-FULL',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('balance_after', 0);

        // Trả lại 1 kg (100.000 đ) -> công nợ = -100.000 (NCC cần hoàn lại 100.000)
        $lotId = (int) DB::table('stock_lots')->where('code', 'TRA-1')->value('id');
        $this->actingAs($owner)->postJson('/ops/c06/returns', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Trả hàng sau khi đã thanh toán đủ',
            'lines' => [['stock_lot_id' => $lotId, 'quantity' => '1']],
        ])->assertCreated();
        $this->assertSame(-100_000, SupplierDebtPaymentService::balance($supplierId));

        // Thử nhận hoàn vượt 150.000 -> 409
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 150_000,
            'method' => 'transfer',
            'direction' => 'in',
            'reference' => 'HT-OVER',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // C06.14: Ghi nhận nhận hoàn 100.000 -> công nợ về 0
        $this->actingAs($accountant)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 100_000,
            'method' => 'transfer',
            'direction' => 'in',
            'reference' => 'HT-01',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('balance_after', 0);
    }

    public function test_c06_13_return_guards_wrong_supplier_reserved_stock_and_lot_overflow(): void
    {
        $owner = $this->staff('owner');
        $warehouse = $this->warehouseId();
        $supA = $this->supplier('NCC-A', 'NCC A');
        $supB = $this->supplier('NCC-B', 'NCC B');
        $ingId = $this->ingredient('Syrup Vani', 'l');

        $poId = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supA,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '3', 'total_cost' => 300_000]],
        ])->assertCreated()->json('order_id');
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertOk();
        $poLineId = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->value('id');

        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', [
            'warehouse_id' => $warehouse,
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['purchase_order_line_id' => $poLineId, 'accepted_quantity' => '3', 'lot_code' => 'SYR-A']],
        ])->assertCreated();
        $lotId = (int) DB::table('stock_lots')->where('code', 'SYR-A')->value('id');

        // Trả lô của NCC A cho NCC B -> 422
        $this->actingAs($owner)->postJson('/ops/c06/returns', [
            'supplier_id' => $supB,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Nhầm NCC',
            'lines' => [['stock_lot_id' => $lotId, 'quantity' => '1']],
        ])->assertStatus(422);

        // Giữ chỗ 2 l cho pha chế -> chỉ còn khả dụng 1 l; trả 2 l -> 409
        DB::table('ingredients')->where('id', $ingId)->update(['reserved_milli' => 2000]);
        $this->actingAs($owner)->postJson('/ops/c06/returns', [
            'supplier_id' => $supA,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Trả vượt khả dụng',
            'lines' => [['stock_lot_id' => $lotId, 'quantity' => '2']],
        ])->assertStatus(409);

        // Giải phóng giữ chỗ; trả vượt lô gốc (4 > 3) -> 409
        DB::table('ingredients')->where('id', $ingId)->update(['reserved_milli' => 0]);
        $this->actingAs($owner)->postJson('/ops/c06/returns', [
            'supplier_id' => $supA,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Trả vượt lô',
            'lines' => [['stock_lot_id' => $lotId, 'quantity' => '4']],
        ])->assertStatus(409);
    }

    public function test_c06_15_and_16_history_filters_and_csv_export_redacts_finance_for_warehouse_and_manager(): void
    {
        $owner = $this->staff('owner');
        $accountant = $this->staff('accountant');
        $warehouseStaff = $this->staff('warehouse');
        $manager = $this->staff('manager');

        $supA = $this->supplier('NCC-F1', 'NCC Lọc 1');
        $supB = $this->supplier('NCC-F2', 'NCC Lọc 2');
        $ingId = $this->ingredient('Bột Matcha', 'g');

        $poA = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supA,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '1000', 'total_cost' => 800_000]],
        ])->assertCreated()->json('order_id');
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poA.'/approve')->assertOk();

        $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supB,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '500', 'total_cost' => 400_000]],
        ])->assertCreated();

        // Lọc theo supplier_id và status
        $this->actingAs($accountant)->getJson('/ops/c06?supplier_id='.$supA.'&status=approved')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.grand_total', 800_000);

        // Warehouse & manager KHÔNG thấy thông tin tài chính trong JSON
        foreach ([$warehouseStaff, $manager] as $nonFinanceUser) {
            $json = $this->actingAs($nonFinanceUser)->getJson('/ops/c06')->assertOk()->json();
            $this->assertFalse($json['can_view_finance']);
            $this->assertArrayNotHasKey('grand_total', $json['orders'][0]);
            $this->assertArrayNotHasKey('received_value', $json['orders'][0]);

            // C06.16 CSV export: có UTF-8 BOM, KHÔNG có cột tài chính
            $csvRes = $this->actingAs($nonFinanceUser)->get('/ops/c06/export')->assertOk();
            $csv = $csvRes->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
            $this->assertStringContainsString('NCC Lọc 1', $csv);
            $this->assertStringNotContainsString('Tổng giá trị đặt (VND)', $csv);
            $this->assertStringNotContainsString('800000', $csv);
        }

        // Owner & accountant thấy đầy đủ cột tài chính trong CSV
        $ownerCsv = $this->actingAs($accountant)->get('/ops/c06/export')->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $ownerCsv);
        $this->assertStringContainsString('Tổng giá trị đặt (VND)', $ownerCsv);
        $this->assertStringContainsString('800000', $ownerCsv);
    }

    public function test_c06_rbac_403_matrix_for_all_roles(): void
    {
        $owner = $this->staff('owner');
        $supplierId = $this->supplier();
        $ingId = $this->ingredient('Cà phê Robusta', 'kg');

        $poId = (int) $this->actingAs($owner)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '5', 'total_cost' => 500_000]],
        ])->assertCreated()->json('order_id');

        // barista, waiter, cashier, marketing bị 403 toàn bộ module C06
        foreach (['barista', 'waiter', 'cashier', 'marketing'] as $role) {
            $u = $this->staff($role);
            $this->actingAs($u)->get('/ops/c06')->assertForbidden();
            $this->actingAs($u)->get('/ops/c06/requests')->assertForbidden();
            $this->actingAs($u)->get('/ops/c06/suggestions')->assertForbidden();
            $this->actingAs($u)->get('/ops/c06/orders/'.$poId)->assertForbidden();
            $this->actingAs($u)->get('/ops/c06/returns')->assertForbidden();
            $this->actingAs($u)->get('/ops/c06/debts')->assertForbidden();
            $this->actingAs($u)->get('/ops/c06/export')->assertForbidden();
            $this->actingAs($u)->postJson('/ops/c06/orders', [
                'supplier_id' => $supplierId,
                'request_key' => (string) Str::uuid(),
                'lines' => [['ingredient_id' => $ingId, 'quantity' => '1', 'total_cost' => 10_000]],
            ])->assertForbidden();
        }

        // warehouse: không duyệt PO, không xem công nợ/thanh toán
        $warehouseStaff = $this->staff('warehouse');
        $this->actingAs($warehouseStaff)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertForbidden();
        $this->actingAs($warehouseStaff)->get('/ops/c06/debts')->assertForbidden();
        $this->actingAs($warehouseStaff)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 10_000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'X',
            'request_key' => (string) Str::uuid(),
        ])->assertForbidden();

        // manager: không xem công nợ/thanh toán
        $manager = $this->staff('manager');
        $this->actingAs($manager)->get('/ops/c06/debts')->assertForbidden();
        $this->actingAs($manager)->postJson('/ops/c06/payments', [
            'supplier_id' => $supplierId,
            'amount' => 10_000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'X',
            'request_key' => (string) Str::uuid(),
        ])->assertForbidden();

        // accountant: xem được công nợ, KHÔNG tạo PO/PR/nhận hàng/trả hàng
        $accountant = $this->staff('accountant');
        $this->actingAs($accountant)->get('/ops/c06/debts')->assertOk();
        $this->actingAs($accountant)->postJson('/ops/c06/orders', [
            'supplier_id' => $supplierId,
            'request_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '1', 'total_cost' => 10_000]],
        ])->assertForbidden();
        $this->actingAs($accountant)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertForbidden();
    }

    public function test_c06_idempotency_replays_safely_and_conflicts_409_on_changed_payload(): void
    {
        $owner = $this->staff('owner');
        $warehouse = $this->warehouseId();
        $supplierId = $this->supplier();
        $ingId = $this->ingredient('Trà đen', 'kg');

        // 1. PO idempotency
        $poKey = (string) Str::uuid();
        $poPayload = [
            'supplier_id' => $supplierId,
            'request_key' => $poKey,
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '4', 'total_cost' => 400_000]],
        ];
        $firstPo = $this->actingAs($owner)->postJson('/ops/c06/orders', $poPayload)->assertCreated()->assertJsonPath('_replayed', false);
        $secondPo = $this->actingAs($owner)->postJson('/ops/c06/orders', $poPayload)->assertOk()->assertJsonPath('_replayed', true);
        $this->assertSame($firstPo->json('order_id'), $secondPo->json('order_id'));
        $this->assertSame(1, DB::table('purchase_orders')->where('request_key', $poKey)->count());

        // Cùng key nhưng khác payload -> 409
        $this->actingAs($owner)->postJson('/ops/c06/orders', array_merge($poPayload, [
            'lines' => [['ingredient_id' => $ingId, 'quantity' => '5', 'total_cost' => 500_000]],
        ]))->assertStatus(409);

        $poId = (int) $firstPo->json('order_id');
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/approve')->assertOk();
        $poLineId = (int) DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->value('id');

        // 2. Receipt idempotency
        $recKey = (string) Str::uuid();
        $recPayload = [
            'warehouse_id' => $warehouse,
            'request_key' => $recKey,
            'post_now' => true,
            'lines' => [['purchase_order_line_id' => $poLineId, 'accepted_quantity' => '2', 'lot_code' => 'TD-1']],
        ];
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', $recPayload)->assertCreated()->assertJsonPath('_replayed', false);
        $this->actingAs($owner)->postJson('/ops/c06/orders/'.$poId.'/receipts', $recPayload)->assertOk()->assertJsonPath('_replayed', true);
        $this->assertSame(2000, (int) DB::table('ingredients')->where('id', $ingId)->value('stock_milli'));

        // 3. Payment idempotency
        $payKey = (string) Str::uuid();
        $payPayload = [
            'supplier_id' => $supplierId,
            'amount' => 100_000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'UNC-IDEMP',
            'request_key' => $payKey,
        ];
        $this->actingAs($owner)->postJson('/ops/c06/payments', $payPayload)->assertCreated()->assertJsonPath('_replayed', false);
        $this->actingAs($owner)->postJson('/ops/c06/payments', $payPayload)->assertOk()->assertJsonPath('_replayed', true);
        $this->assertSame(100_000, SupplierDebtPaymentService::balance($supplierId));
        $this->assertSame(1, DB::table('supplier_payments')->where('request_key', $payKey)->count());
    }
}
