<?php

namespace Tests\Feature\D11;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class D11AssetRegisterTest extends TestCase
{
    use D11AssetTestHelpers;
    use RefreshDatabase;

    public function test_empty_states_show_no_data_message(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)->get('/mgmt/d11')->assertOk()->assertSee('Chưa có dữ liệu')->assertSee('Thêm tài sản');

        $assetId = (int) $this->createAsset($owner)->assertCreated()->json('data.id');
        $this->actingAs($owner)->get('/mgmt/d11/assets/'.$assetId)
            ->assertOk()
            ->assertSee('TS-'.str_pad((string) $assetId, 6, '0', STR_PAD_LEFT))
            ->assertSee('Chưa có lịch bảo trì hay sửa chữa nào.');
    }

    /**
     * D11.02, D11.08, D11.09 + BR-02, BR-06: thêm tài sản, ghi phiếu chi mua đúng 1 lần, không trùng khi gửi lại.
     */
    public function test_owner_adds_asset_and_purchase_voucher_is_posted_exactly_once(): void
    {
        $owner = $this->makeStaff('owner');
        $key = (string) Str::uuid();
        $payload = [
            'name' => 'Máy pha Faema E61',
            'acquired_on' => now()->subDays(10)->toDateString(),
            'cost' => 45_000_000,
            'residual_value' => 5_000_000,
            'payment' => 'bank',
            'request_key' => $key,
        ];

        $response = $this->createAsset($owner, $payload)
            ->assertCreated()
            ->assertJsonPath('data.category', 'espresso_machine')
            ->assertJsonPath('data.group', 'machine')
            ->assertJsonPath('data.cost', 45_000_000)
            ->assertJsonPath('data.residual_value', 5_000_000)
            ->assertJsonPath('data.status', 'in_use');
        $assetId = (int) $response->json('data.id');
        $this->assertSame('TS-'.str_pad((string) $assetId, 6, '0', STR_PAD_LEFT), $response->json('data.code'));
        $this->assertSame($payload['acquired_on'], $response->json('data.acquired_on'));

        // Gửi lại cùng khóa: phát lại, không tạo tài sản / phiếu chi thứ hai; khóa trùng khác dữ liệu -> 409
        $this->createAsset($owner, $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->createAsset($owner, ['cost' => 46_000_000] + $payload)->assertStatus(409);
        $this->assertSame(1, DB::table('business_assets')->count());

        $vouchers = DB::table('finance_vouchers')->where('source_key', 'd11:asset_purchase:'.$assetId)->get();
        $this->assertCount(1, $vouchers);
        $this->assertSame('out', $vouchers[0]->direction);
        $this->assertSame('asset', $vouchers[0]->category_code);
        $this->assertSame(45_000_000, (int) $vouchers[0]->amount);
        $this->assertSame('bank', $vouchers[0]->fund);
        $this->assertSame('Máy pha Faema E61', $vouchers[0]->equipment_name);
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:d11:asset_purchase:'.$assetId)->count());

        // Ghi phiếu chi mua lần nữa bị chặn
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/purchase-payment', ['method' => 'cash', 'request_key' => (string) Str::uuid()])
            ->assertStatus(409);
        $this->assertSame(1, DB::table('finance_vouchers')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.asset_created', 'subject_id' => $assetId]);
    }

    /**
     * D11.08: tài sản nhập chưa trả -> ghi phiếu chi sau, đúng 1 lần; giá trị khóa sau khi đã có phiếu chi.
     */
    public function test_purchase_payment_later_and_value_locked_after_voucher(): void
    {
        $accountant = $this->makeStaff('accountant');
        $assetId = (int) $this->createAsset($accountant, ['cost' => 8_000_000])->assertCreated()->json('data.id');

        $this->actingAs($accountant)->postJson('/mgmt/d11/assets/'.$assetId.'/value', ['cost' => 8_500_000, 'residual_value' => 500_000, 'reason' => 'Cộng phí lắp đặt'])
            ->assertOk()
            ->assertJsonPath('data.cost', 8_500_000)
            ->assertJsonPath('data.residual_value', 500_000);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.asset_value_changed', 'subject_id' => $assetId, 'reason' => 'Cộng phí lắp đặt']);

        $key = (string) Str::uuid();
        $this->actingAs($accountant)->postJson('/mgmt/d11/assets/'.$assetId.'/purchase-payment', ['method' => 'cash', 'request_key' => $key])->assertCreated();
        $this->actingAs($accountant)->postJson('/mgmt/d11/assets/'.$assetId.'/purchase-payment', ['method' => 'cash', 'request_key' => $key])
            ->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(8_500_000, (int) DB::table('finance_vouchers')->where('source_key', 'd11:asset_purchase:'.$assetId)->sum('amount'));
        $this->assertSame(1, DB::table('finance_cash_book')->count());

        $this->actingAs($accountant)->postJson('/mgmt/d11/assets/'.$assetId.'/value', ['cost' => 9_000_000, 'reason' => 'Sửa'])->assertStatus(409);
        $this->assertSame(8_500_000, (int) DB::table('business_assets')->where('id', $assetId)->value('cost'));
    }

    public function test_validation_rejects_float_money_and_bad_input(): void
    {
        $owner = $this->makeStaff('owner');

        $this->createAsset($owner, ['cost' => 1000.5])->assertStatus(422)->assertJsonValidationErrors(['cost']);
        $this->createAsset($owner, ['cost' => 1_000_000, 'residual_value' => 2_000_000])->assertStatus(422);
        $this->createAsset($owner, ['category' => 'xe_may'])->assertStatus(422)->assertJsonValidationErrors(['category']);
        $this->createAsset($owner, ['acquired_on' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['acquired_on']);
        $this->createAsset($owner, ['quantity' => 0])->assertStatus(422)->assertJsonValidationErrors(['quantity']);
        $this->createAsset($owner, ['status' => 'disposed'])->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->createAsset($owner, ['cost' => 0, 'payment' => 'cash'])->assertStatus(422);
        $this->assertSame(0, DB::table('business_assets')->count());
        $this->assertSame(0, DB::table('finance_vouchers')->count());
    }

    /**
     * D11.01, D11.03..D11.07: danh mục máy móc / nội thất / thiết bị, số lượng bàn ghế, dữ liệu cũ dùng chung bảng.
     */
    public function test_categories_groups_quantities_and_legacy_assets(): void
    {
        $owner = $this->makeStaff('owner');
        foreach (['espresso_machine', 'grinder', 'refrigerator', 'ice_maker', 'pos_device', 'tools'] as $category) {
            $this->createAsset($owner, ['category' => $category, 'name' => 'TB '.$category])->assertCreated();
        }
        $this->createAsset($owner, ['category' => 'furniture', 'name' => 'Ghế gỗ sân vườn', 'quantity' => 24, 'note' => 'Khu sân vườn'])->assertCreated();

        // Tài sản do màn cũ (BusinessManagementController::asset) tạo vẫn hiển thị — cùng bảng business_assets
        DB::table('business_assets')->insert([
            'name' => 'Quạt trần', 'category' => 'Điện máy', 'acquired_on' => now()->subYear()->toDateString(),
            'quantity' => 2, 'cost' => 3_000_000, 'residual_value' => 0, 'status' => 'in_use', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($owner)->getJson('/mgmt/d11?group=machine')->assertOk()->assertJsonCount(4, 'data');
        $this->actingAs($owner)->getJson('/mgmt/d11?group=equipment')->assertOk()->assertJsonCount(2, 'data');
        $furniture = $this->actingAs($owner)->getJson('/mgmt/d11?group=furniture')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(24, $furniture->json('data.0.quantity'));
        $this->assertSame('Khu sân vườn', $furniture->json('data.0.note'));
        $legacy = $this->actingAs($owner)->getJson('/mgmt/d11?group=other')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('Điện máy', $legacy->json('data.0.category_label'));

        $all = $this->actingAs($owner)->getJson('/mgmt/d11')->assertOk();
        $this->assertSame(8, $all->json('summary.total'));
        $this->assertSame(24, (int) $all->json('summary.by_group.furniture'));

        $this->actingAs($owner)->getJson('/mgmt/d11?q=TS-000002')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'grinder');
        $this->actingAs($owner)->get('/mgmt/d11')->assertOk()->assertSee('Ghế gỗ sân vườn')->assertSee('Quạt trần');
    }

    /**
     * D11.11 + BR-04: đổi tình trạng có lý do và audit; tài sản không xóa; thanh lý không đi qua đổi tình trạng.
     */
    public function test_status_changes_require_reason_and_are_audited(): void
    {
        $owner = $this->makeStaff('owner');
        $assetId = (int) $this->createAsset($owner, ['category' => 'ice_maker', 'name' => 'Máy làm đá Hoshizaki'])->json('data.id');

        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/status', ['status' => 'broken'])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/status', ['status' => 'disposed', 'reason' => 'Bỏ'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/status', ['status' => 'broken', 'reason' => 'Không ra đá'])
            ->assertOk()->assertJsonPath('data.status', 'broken')->assertJsonPath('data.status_label', 'Hỏng');
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/status', ['status' => 'broken', 'reason' => 'Lần nữa'])->assertStatus(409);

        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.asset_status_changed', 'subject_id' => $assetId, 'reason' => 'Không ra đá']);
        $history = $this->actingAs($owner)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk()->json('history');
        $this->assertContains('Đổi tình trạng: Đang dùng → Hỏng', array_column($history, 'label'));

        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId, [
            'name' => 'Máy làm đá Hoshizaki IM-65', 'category' => 'ice_maker', 'acquired_on' => now()->subMonth()->toDateString(), 'quantity' => 1, 'note' => 'Kho sau',
        ])->assertOk()->assertJsonPath('data.name', 'Máy làm đá Hoshizaki IM-65');
        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.asset_updated', 'subject_id' => $assetId]);

        // Không có route xóa tài sản
        $this->actingAs($owner)->deleteJson('/mgmt/d11/assets/'.$assetId)->assertStatus(405);
        $this->assertSame(1, DB::table('business_assets')->count());
    }

    /**
     * D11.08, D11.10: đính kèm hóa đơn mua (chỉ Chủ/Kế toán) và phiếu bảo hành (người được cấp quyền tài sản).
     */
    public function test_documents_attach_and_invoice_visibility(): void
    {
        Storage::fake('local');
        $owner = $this->makeStaff('owner');
        $this->grantAssetsToManagers();
        $manager = $this->makeStaff('manager');
        $assetId = (int) $this->createAsset($owner)->json('data.id');

        $this->actingAs($manager)->post('/mgmt/d11/assets/'.$assetId.'/documents', [
            'file' => UploadedFile::fake()->create('bao-hanh.pdf', 50, 'application/pdf'), 'doc_kind' => 'warranty', 'title' => 'Phiếu bảo hành 24 tháng',
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($manager)->post('/mgmt/d11/assets/'.$assetId.'/documents', [
            'file' => UploadedFile::fake()->create('hoa-don.pdf', 50, 'application/pdf'), 'doc_kind' => 'invoice',
        ], ['Accept' => 'application/json'])->assertForbidden();
        $invoiceId = (int) $this->actingAs($owner)->post('/mgmt/d11/assets/'.$assetId.'/documents', [
            'file' => UploadedFile::fake()->create('hoa-don.pdf', 50, 'application/pdf'), 'doc_kind' => 'invoice', 'title' => 'HĐ GTGT 0001234',
        ], ['Accept' => 'application/json'])->assertCreated()->json('document_id');
        $this->actingAs($owner)->post('/mgmt/d11/assets/'.$assetId.'/documents', [
            'file' => UploadedFile::fake()->create('virus.exe', 10), 'doc_kind' => 'other',
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(2, DB::table('document_records')->where('file_path', 'like', 'd11-attachments/assets/'.$assetId.'/%')->count());
        $this->actingAs($owner)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk()->assertJsonCount(2, 'documents');
        $this->actingAs($manager)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.kind', 'warranty');
        $this->actingAs($manager)->get('/mgmt/d11/assets/'.$assetId.'/documents/'.$invoiceId)->assertForbidden();
        $this->actingAs($owner)->get('/mgmt/d11/assets/'.$assetId.'/documents/'.$invoiceId)->assertOk();
    }
}
