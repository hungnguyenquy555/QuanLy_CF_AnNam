<?php

namespace Tests\Feature\C05;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierManagementTest extends TestCase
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

    private function makeIngredient(string $name = 'Cà phê hạt Robusta', string $unit = 'g'): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'name' => $name,
            'unit' => $unit,
            'stock_milli' => 0,
            'reserved_milli' => 0,
            'low_stock_milli' => 1000,
            'avg_cost' => '0',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeWarehouse(): int
    {
        return (int) DB::table('warehouses')->insertGetId([
            'name' => 'Kho chính C05',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_c05_01_to_03_crud_unique_code_deactivate_preserves_history_and_blocks_hard_delete(): void
    {
        $warehouse = $this->makeStaff('warehouse');
        $requestKey = (string) Str::uuid();

        $payload = [
            'code' => 'ncc-arabica',
            'name' => 'Công ty Cà phê Cầu Đất',
            'phone' => '0909123456',
            'email' => 'sales@caudat.vn',
            'address' => 'Đà Lạt, Lâm Đồng',
            'tax_code' => '5800123456',
            'note' => 'Giao hàng thứ 2 và thứ 5',
            'active' => true,
            'request_key' => $requestKey,
        ];

        $createRes = $this->actingAs($warehouse)
            ->postJson('/ops/c05', $payload)
            ->assertCreated()
            ->assertJsonPath('data.code', 'NCC-ARABICA')
            ->assertJsonPath('data.name', 'Công ty Cà phê Cầu Đất');

        $supplierId = (int) $createRes->json('data.id');

        // Replay cùng request_key + cùng payload -> không tạo bản ghi thứ 2.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $supplierId);

        $this->assertSame(1, DB::table('suppliers')->where('code', 'NCC-ARABICA')->count());

        // Cùng request_key nhưng khác payload -> 409 Conflict.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05', array_merge($payload, ['name' => 'Tên khác']))
            ->assertStatus(409);

        // Trùng mã NCC với request_key mới -> 422.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05', [
                'code' => 'NCC-ARABICA',
                'name' => 'NCC trùng mã',
            ])
            ->assertStatus(422);

        // C05.02: Cập nhật địa chỉ, MST, ghi chú.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId, [
                'code' => 'NCC-ARABICA',
                'name' => 'Công ty TNHH Cà phê Cầu Đất',
                'phone' => '0909999888',
                'email' => 'order@caudat.vn',
                'address' => 'Xuân Trường, Đà Lạt',
                'tax_code' => '5800999999',
                'note' => 'Cập nhật điều kiện giao hàng',
            ])
            ->assertOk()
            ->assertJsonPath('data.tax_code', '5800999999')
            ->assertJsonPath('data.address', 'Xuân Trường, Đà Lạt');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'supplier.updated',
            'subject_type' => 'supplier',
            'subject_id' => $supplierId,
        ]);

        // Tạo NCC thứ 2 chưa có chứng từ -> cho phép xóa cứng.
        $tempId = (int) $this->actingAs($warehouse)
            ->postJson('/ops/c05', ['code' => 'NCC-TEMP', 'name' => 'NCC tạm'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$tempId.'/delete')
            ->assertOk();
        $this->assertDatabaseMissing('suppliers', ['id' => $tempId]);

        // Gắn đơn mua cho NCC chính -> cấm xóa cứng (409), chỉ được ngừng hợp tác (C05.03).
        $poId = DB::table('purchase_orders')->insertGetId([
            'supplier_id' => $supplierId,
            'user_id' => $warehouse->id,
            'status' => 'approved',
            'request_key' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/delete')
            ->assertStatus(409);

        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/deactivate', ['reason' => 'Tạm dừng nguồn cung'])
            ->assertOk()
            ->assertJsonPath('data.active', false);

        // Đơn mua cũ vẫn được giữ nguyên.
        $this->assertDatabaseHas('purchase_orders', ['id' => $poId, 'supplier_id' => $supplierId]);

        // NCC ngừng hợp tác không thể tạo báo giá mới (409).
        $ingId = $this->makeIngredient();
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/quotes', [
                'supplier_id' => $supplierId,
                'ingredient_id' => $ingId,
                'quantity' => '1',
                'total_cost' => 150000,
            ])
            ->assertStatus(409);

        // Kích hoạt lại hợp tác.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/activate')
            ->assertOk()
            ->assertJsonPath('data.active', true);
    }

    public function test_c05_04_contacts_and_protected_bank_info_hidden_from_warehouse_and_manager(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $warehouse = $this->makeStaff('warehouse');
        $manager = $this->makeStaff('manager');

        $supplierId = (int) $this->actingAs($warehouse)
            ->postJson('/ops/c05', ['code' => 'NCC-MILK', 'name' => 'NCC Sữa Tươi Đà Lạt'])
            ->assertCreated()
            ->json('data.id');

        // Warehouse quản lý đầu mối liên hệ thành công.
        $contactId = (string) $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/contacts', [
                'name' => 'Nguyễn Văn An',
                'role' => 'Quản lý kinh doanh',
                'phone' => '0912345678',
                'email' => 'an@milk.vn',
                'is_primary' => true,
            ])
            ->assertCreated()
            ->json('data.id');

        // Owner cập nhật thông tin ngân hàng được bảo vệ.
        $this->actingAs($owner)
            ->postJson('/ops/c05/'.$supplierId.'/bank', [
                'bank_name' => 'Vietcombank',
                'account_number' => '19001234567890',
                'account_holder' => 'CONG TY SUA TUOI DA LAT',
                'branch' => 'Chi nhánh Lâm Đồng',
            ])
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'Vietcombank');

        // Accountant xem JSON & HTML: THẤY thông tin ngân hàng và công nợ.
        $this->actingAs($accountant)
            ->getJson('/ops/c05/'.$supplierId)
            ->assertOk()
            ->assertJsonPath('access.finance', true)
            ->assertJsonPath('data.bank.account_number', '19001234567890')
            ->assertJsonPath('data.balance.balance', 0);

        $this->actingAs($accountant)
            ->get('/ops/c05/'.$supplierId)
            ->assertOk()
            ->assertSee('19001234567890')
            ->assertSee('Thông tin ngân hàng');

        // Warehouse & Manager xem JSON & HTML: KHÔNG ĐƯỢC THẤY ngân hàng, công nợ, thanh toán!
        foreach ([$warehouse, $manager] as $nonFinanceUser) {
            $this->actingAs($nonFinanceUser)
                ->getJson('/ops/c05/'.$supplierId)
                ->assertOk()
                ->assertJsonPath('access.finance', false)
                ->assertJsonPath('data.bank', null)
                ->assertJsonPath('data.balance', null)
                ->assertJsonPath('data.payments', null)
                ->assertJsonPath('data.payment_terms', null);

            $this->actingAs($nonFinanceUser)
                ->get('/ops/c05/'.$supplierId)
                ->assertOk()
                ->assertDontSee('19001234567890')
                ->assertDontSee('Thông tin ngân hàng')
                ->assertDontSee('Dư nợ hiện tại');

            // Chặn 403 khi cố sửa thông tin ngân hàng.
            $this->actingAs($nonFinanceUser)
                ->postJson('/ops/c05/'.$supplierId.'/bank', [
                    'bank_name' => 'ACB',
                    'account_number' => '999999999',
                    'account_holder' => 'TEST',
                ])
                ->assertForbidden();
        }

        // Xóa đầu mối liên hệ.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/contacts/'.$contactId.'/delete')
            ->assertOk();
    }

    public function test_c05_05_link_and_unlink_ingredients_with_supplier_sku_and_unit_guard(): void
    {
        $warehouse = $this->makeStaff('warehouse');
        $ingCoffee = $this->makeIngredient('Cà phê Arabica', 'g');
        $ingMilk = $this->makeIngredient('Sữa tươi không đường', 'ml');

        $supplierId = (int) $this->actingAs($warehouse)
            ->postJson('/ops/c05', ['code' => 'NCC-SKU', 'name' => 'NCC Tổng hợp'])
            ->assertCreated()
            ->json('data.id');

        // Gắn nguyên liệu kèm mã hàng NCC và quy đổi đơn vị hợp lệ (kg -> g).
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/ingredients', [
                'ingredient_id' => $ingCoffee,
                'supplier_sku' => 'ara-1kg',
                'purchase_unit' => 'kg',
                'conversion_factor' => '1000',
                'lead_time_days' => 2,
                'min_order_qty' => '5',
            ])
            ->assertCreated()
            ->assertJsonPath('data.supplier_sku', 'ARA-1KG');

        // Chặn quy đổi chéo khối lượng (g) <-> thể tích (lít).
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/ingredients', [
                'ingredient_id' => $ingCoffee,
                'supplier_sku' => 'BAD-UNIT',
                'purchase_unit' => 'lít',
                'conversion_factor' => '1000',
            ])
            ->assertStatus(422);

        // Lọc danh sách NCC theo nguyên liệu cung cấp.
        $this->actingAs($warehouse)
            ->getJson('/ops/c05?ingredient_id='.$ingCoffee)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $supplierId);

        $this->actingAs($warehouse)
            ->getJson('/ops/c05?ingredient_id='.$ingMilk)
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Gỡ liên kết nguyên liệu.
        $this->actingAs($warehouse)
            ->postJson('/ops/c05/'.$supplierId.'/ingredients/'.$ingCoffee.'/delete')
            ->assertOk();
    }

    public function test_c05_06_07_12_quotes_immutable_history_and_bcmath_price_comparison(): void
    {
        $manager = $this->makeStaff('manager');
        $ingId = $this->makeIngredient('Hạt cà phê rang mộc', 'g');

        $supA = (int) $this->actingAs($manager)
            ->postJson('/ops/c05', ['code' => 'NCC-A', 'name' => 'Nhà cung cấp A'])
            ->assertCreated()
            ->json('data.id');
        $supB = (int) $this->actingAs($manager)
            ->postJson('/ops/c05', ['code' => 'NCC-B', 'name' => 'Nhà cung cấp B'])
            ->assertCreated()
            ->json('data.id');

        // C05.06: Báo giá 1 của NCC A: 1 kg (= 1000 g) giá 200.000 ₫ => 200.00 ₫/g.
        $this->actingAs($manager)
            ->postJson('/ops/c05/quotes', [
                'supplier_id' => $supA,
                'ingredient_id' => $ingId,
                'quantity' => '1',
                'purchase_unit' => 'kg',
                'conversion_factor' => '1000',
                'total_cost' => 200000,
                'effective_from' => now()->subDays(5)->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.quantity_milli', 1000000)
            ->assertJsonPath('data.unit_price_base', '200.00');

        // C05.07: Báo giá 2 của NCC A: 2 kg (= 2000 g) giá 440.000 ₫ => 220.00 ₫/g (không ghi đè báo giá 1).
        $this->actingAs($manager)
            ->postJson('/ops/c05/quotes', [
                'supplier_id' => $supA,
                'ingredient_id' => $ingId,
                'quantity' => '2',
                'purchase_unit' => 'kg',
                'conversion_factor' => '1000',
                'total_cost' => 440000,
                'effective_from' => now()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.unit_price_base', '220.00');

        $this->assertSame(2, DB::table('supplier_quotes')->where('supplier_id', $supA)->count());

        // Kiểm tra lịch sử giá trên chi tiết NCC A ghi nhận biến động +20.00 (+10.00%).
        $detail = $this->actingAs($manager)
            ->getJson('/ops/c05/'.$supA)
            ->assertOk();
        $this->assertCount(2, $detail->json('data.quotes'));
        $this->assertSame('220.00', $detail->json('data.quotes.0.unit_price_base'));
        $this->assertSame('20.00', $detail->json('data.quotes.0.price_change_amount'));
        $this->assertSame('10.00', $detail->json('data.quotes.0.price_change_percent'));

        // NCC B báo giá theo đơn vị cơ sở: 500 g giá 95.000 ₫ => 190.00 ₫/g.
        $this->actingAs($manager)
            ->postJson('/ops/c05/quotes', [
                'supplier_id' => $supB,
                'ingredient_id' => $ingId,
                'quantity' => '500',
                'total_cost' => 95000,
                'effective_from' => now()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.unit_price_base', '190.00');

        // C05.12: So sánh giá quy về đơn vị cơ sở (g) bằng bcmath -> NCC B (#1: 190.00) rẻ hơn NCC A (#2: 220.00).
        $compare = $this->actingAs($manager)
            ->getJson('/ops/c05/compare?ingredient_id='.$ingId)
            ->assertOk();

        $compare->assertJsonPath('data.rows.0.supplier_id', $supB)
            ->assertJsonPath('data.rows.0.unit_price_base', '190.00')
            ->assertJsonPath('data.rows.0.is_lowest', true)
            ->assertJsonPath('data.rows.1.supplier_id', $supA)
            ->assertJsonPath('data.rows.1.unit_price_base', '220.00')
            ->assertJsonPath('data.rows.1.diff_from_lowest', '30.00');

        $this->assertNotEmpty($compare->json('data.rows.0.quoted_at'));

        // View HTML so sánh giá render 200 OK.
        $this->actingAs($manager)
            ->get('/ops/c05/compare?ingredient_id='.$ingId)
            ->assertOk()
            ->assertSee('Nhà cung cấp B')
            ->assertSee('Giá tốt nhất');
    }

    public function test_c05_08_09_13_purchase_history_debt_calculation_idempotent_payments_and_due_alerts(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $warehouse = $this->makeStaff('warehouse');

        $warehouseId = $this->makeWarehouse();
        $ingId = $this->makeIngredient('Đường cát trắng', 'g');

        $supplierId = (int) $this->actingAs($owner)
            ->postJson('/ops/c05', ['code' => 'NCC-SUGAR', 'name' => 'NCC Đường Biên Hòa'])
            ->assertCreated()
            ->json('data.id');

        // C05.13: Thiết lập điều khoản thanh toán (accountant).
        $this->actingAs($accountant)
            ->postJson('/ops/c05/'.$supplierId.'/terms', [
                'term_days' => 15,
                'credit_limit' => 5000000,
                'due_warning_days' => 5,
                'description' => 'Thanh toán trong 15 ngày kể từ ngày nhập kho',
            ])
            ->assertOk()
            ->assertJsonPath('data.term_days', 15);

        // Tạo đơn mua quá hạn 5 ngày và phiếu nhập đã posted (1.000.000 ₫) + phiếu trả hàng đã posted (200.000 ₫) => nợ ròng 800.000 ₫.
        $poId = DB::table('purchase_orders')->insertGetId([
            'supplier_id' => $supplierId,
            'user_id' => $owner->id,
            'status' => 'received',
            'request_key' => (string) Str::uuid(),
            'due_on' => now()->subDays(5)->toDateString(),
            'created_at' => now()->subDays(20),
            'updated_at' => now()->subDays(20),
        ]);

        $receiptId = DB::table('stock_documents')->insertGetId([
            'kind' => 'receipt',
            'status' => 'posted',
            'warehouse_id' => $warehouseId,
            'purchase_order_id' => $poId,
            'supplier_id' => $supplierId,
            'user_id' => $owner->id,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Nhập đường lô 1',
            'posted_at' => now()->subDays(20),
            'created_at' => now()->subDays(20),
            'updated_at' => now()->subDays(20),
        ]);
        DB::table('stock_document_lines')->insert([
            'stock_document_id' => $receiptId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 50000000,
            'total_cost' => 1000000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $returnId = DB::table('stock_documents')->insertGetId([
            'kind' => 'return',
            'status' => 'posted',
            'warehouse_id' => $warehouseId,
            'supplier_id' => $supplierId,
            'user_id' => $owner->id,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Trả hàng rách bao',
            'posted_at' => now()->subDays(18),
            'created_at' => now()->subDays(18),
            'updated_at' => now()->subDays(18),
        ]);
        DB::table('stock_document_lines')->insert([
            'stock_document_id' => $returnId,
            'ingredient_id' => $ingId,
            'quantity_milli' => 10000000,
            'total_cost' => 200000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // C05.08: Warehouse thấy danh sách đơn mua / phiếu nhập nhưng total_cost bị ẩn (null).
        $this->actingAs($warehouse)
            ->getJson('/ops/c05/'.$supplierId)
            ->assertOk()
            ->assertJsonCount(1, 'data.purchase_orders')
            ->assertJsonCount(2, 'data.stock_documents')
            ->assertJsonPath('data.stock_documents.0.total_cost', null)
            ->assertJsonPath('data.balance', null);

        // C05.09 & C05.13: Accountant thấy dư nợ chính xác 800.000 ₫ và cảnh báo quá hạn.
        $this->actingAs($accountant)
            ->getJson('/ops/c05/debts')
            ->assertOk()
            ->assertJsonPath('data.total_payable', 800000)
            ->assertJsonPath('data.overdue_amount', 800000)
            ->assertJsonPath('data.overdue_count', 1);

        // C05.09: Thanh toán 500.000 ₫ qua chuyển khoản (có idempotency).
        $payKey = (string) Str::uuid();
        $payPayload = [
            'supplier_id' => $supplierId,
            'amount' => 500000,
            'method' => 'transfer',
            'direction' => 'out',
            'reference' => 'VCB-FT-20261206-001',
            'request_key' => $payKey,
        ];

        $this->actingAs($accountant)
            ->postJson('/ops/c05/payments', $payPayload)
            ->assertCreated()
            ->assertJsonPath('data.new_balance', 300000)
            ->assertJsonPath('data._replayed', false);

        // Replay cùng request_key + cùng payload -> không ghi trùng thanh toán.
        $this->actingAs($accountant)
            ->postJson('/ops/c05/payments', $payPayload)
            ->assertCreated()
            ->assertJsonPath('data._replayed', true);

        $this->assertSame(1, DB::table('supplier_payments')->where('supplier_id', $supplierId)->count());

        // Cùng request_key nhưng khác số tiền -> 409 Conflict.
        $this->actingAs($accountant)
            ->postJson('/ops/c05/payments', array_merge($payPayload, ['amount' => 450000]))
            ->assertStatus(409);

        // Thanh toán vượt dư nợ còn lại (300.000 ₫) -> 409 Conflict.
        $this->actingAs($accountant)
            ->postJson('/ops/c05/payments', [
                'supplier_id' => $supplierId,
                'amount' => 350000,
                'method' => 'transfer',
                'direction' => 'out',
                'reference' => 'VCB-OVERPAY',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertStatus(409);

        // Mở ca két tiền mặt và thanh toán nốt 300.000 ₫ bằng tiền mặt -> dư nợ về 0 và ghi cash_movements.
        $shiftId = DB::table('cash_shifts')->insertGetId([
            'opened_by' => $owner->id,
            'opened_at' => now(),
            'opening_cash' => 2000000,
            'status' => 'open',
            'open_marker' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->postJson('/ops/c05/payments', [
                'supplier_id' => $supplierId,
                'amount' => 300000,
                'method' => 'cash',
                'direction' => 'out',
                'reference' => 'PC-TM-001',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.new_balance', 0);

        $this->assertDatabaseHas('cash_movements', [
            'cash_shift_id' => $shiftId,
            'type' => 'out',
            'amount' => 300000,
        ]);
    }

    public function test_c05_10_11_private_document_upload_download_and_quality_evaluations(): void
    {
        Storage::fake('local');

        $warehouse = $this->makeStaff('warehouse');
        $accountant = $this->makeStaff('accountant');
        $manager = $this->makeStaff('manager');
        $cashier = $this->makeStaff('cashier');

        $supplierId = (int) $this->actingAs($warehouse)
            ->postJson('/ops/c05', ['code' => 'NCC-DOC', 'name' => 'NCC Ly Nhựa An Nam'])
            ->assertCreated()
            ->json('data.id');

        // C05.10: Đính kèm hóa đơn PDF (không dùng UploadedFile::fake()->image() vì CLI không có GD).
        $pdf = UploadedFile::fake()->createWithContent('hoa-don-001.pdf', '%PDF-1.4 sample invoice content');
        $upload = $this->actingAs($warehouse)
            ->post('/ops/c05/'.$supplierId.'/documents', [
                'kind' => 'invoice',
                'title' => 'Hóa đơn GTGT tháng 12',
                'document_number' => 'HD-00123',
                'issued_on' => now()->toDateString(),
                'file' => $pdf,
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $docId = (int) $upload->json('data.id');
        $storedPath = DB::table('document_records')->where('id', $docId)->value('file_path');
        Storage::disk('local')->assertExists((string) $storedPath);

        // Accountant có quyền xem -> tải xuống thành công.
        $this->actingAs($accountant)
            ->get('/ops/c05/documents/'.$docId.'/download')
            ->assertOk();

        // Cashier không có quyền -> 403 Forbidden.
        $this->actingAs($cashier)
            ->get('/ops/c05/documents/'.$docId.'/download')
            ->assertForbidden();

        // C05.11: Đánh giá chất lượng NCC.
        $this->actingAs($manager)
            ->postJson('/ops/c05/'.$supplierId.'/evaluations', [
                'score' => 5,
                'late_deliveries' => 0,
                'defect_count' => 0,
                'comment' => 'Giao đúng hẹn, đóng gói sạch sẽ',
            ])
            ->assertCreated();

        $this->actingAs($manager)
            ->postJson('/ops/c05/'.$supplierId.'/evaluations', [
                'score' => 3,
                'late_deliveries' => 2,
                'defect_count' => 1,
                'comment' => 'Giao trễ 2 lần, 1 thùng bị móp',
            ])
            ->assertCreated();

        $this->actingAs($manager)
            ->getJson('/ops/c05/'.$supplierId)
            ->assertOk()
            ->assertJsonPath('data.evaluation_summary.count', 2)
            ->assertJsonPath('data.evaluation_summary.avg_score', '4.00')
            ->assertJsonPath('data.evaluation_summary.total_late_deliveries', 2)
            ->assertJsonPath('data.evaluation_summary.total_defects', 1);
    }

    public function test_c05_rbac_strict_403_across_roles(): void
    {
        $owner = $this->makeStaff('owner');
        $warehouse = $this->makeStaff('warehouse');
        $manager = $this->makeStaff('manager');
        $accountant = $this->makeStaff('accountant');
        $ingId = $this->makeIngredient();

        $supplierId = (int) $this->actingAs($owner)
            ->postJson('/ops/c05', ['code' => 'NCC-RBAC', 'name' => 'NCC Kiểm tra quyền'])
            ->assertCreated()
            ->json('data.id');

        // Cashier, waiter, barista, marketing -> 403 trên tất cả route C05.
        foreach (['cashier', 'waiter', 'barista', 'marketing'] as $role) {
            $user = $this->makeStaff($role);

            $this->actingAs($user)->get('/ops/c05')->assertForbidden();
            $this->actingAs($user)->get('/ops/c05/'.$supplierId)->assertForbidden();
            $this->actingAs($user)->get('/ops/c05/compare')->assertForbidden();
            $this->actingAs($user)->get('/ops/c05/debts')->assertForbidden();
            $this->actingAs($user)->postJson('/ops/c05', ['code' => 'X1', 'name' => 'X'])->assertForbidden();
            $this->actingAs($user)->postJson('/ops/c05/payments', [
                'supplier_id' => $supplierId,
                'amount' => 1000,
                'method' => 'transfer',
                'direction' => 'out',
                'reference' => 'REF',
                'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
        }

        // Warehouse & Manager -> 403 trên route công nợ / thanh toán / ngân hàng / điều khoản thanh toán.
        foreach ([$warehouse, $manager] as $opsUser) {
            $this->actingAs($opsUser)->get('/ops/c05/debts')->assertForbidden();
            $this->actingAs($opsUser)->getJson('/ops/c05/debts')->assertForbidden();
            $this->actingAs($opsUser)->postJson('/ops/c05/payments', [
                'supplier_id' => $supplierId,
                'amount' => 1000,
                'method' => 'transfer',
                'direction' => 'out',
                'reference' => 'REF',
                'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($opsUser)->postJson('/ops/c05/'.$supplierId.'/bank', [
                'bank_name' => 'VCB',
                'account_number' => '123456',
                'account_holder' => 'TEST',
            ])->assertForbidden();
            $this->actingAs($opsUser)->postJson('/ops/c05/'.$supplierId.'/terms', [
                'term_days' => 10,
            ])->assertForbidden();
        }

        // Accountant -> xem được công nợ, nhưng 403 trên thao tác quản lý hồ sơ vận hành NCC.
        $this->actingAs($accountant)->get('/ops/c05')->assertOk();
        $this->actingAs($accountant)->get('/ops/c05/debts')->assertOk();
        $this->actingAs($accountant)->postJson('/ops/c05', ['code' => 'NCC-ACC', 'name' => 'Test'])->assertForbidden();
        $this->actingAs($accountant)->postJson('/ops/c05/'.$supplierId.'/deactivate')->assertForbidden();
        $this->actingAs($accountant)->postJson('/ops/c05/'.$supplierId.'/ingredients', [
            'ingredient_id' => $ingId,
            'supplier_sku' => 'SKU-1',
        ])->assertForbidden();
        $this->actingAs($accountant)->postJson('/ops/c05/quotes', [
            'supplier_id' => $supplierId,
            'ingredient_id' => $ingId,
            'quantity' => '1',
            'total_cost' => 10000,
        ])->assertForbidden();
        $this->actingAs($accountant)->postJson('/ops/c05/'.$supplierId.'/evaluations', [
            'score' => 5,
        ])->assertForbidden();
    }
}
