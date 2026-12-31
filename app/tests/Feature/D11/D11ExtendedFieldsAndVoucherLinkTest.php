<?php

namespace Tests\Feature\D11;

use App\Domains\Shared\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D11ExtendedFieldsAndVoucherLinkTest extends TestCase
{
    use D11AssetTestHelpers;
    use RefreshDatabase;

    private function makeSupplier(string $code = 'NCC-BH', string $name = 'Công ty Bảo Hành Thiết Bị'): int
    {
        return (int) DB::table('suppliers')->insertGetId([
            'code' => $code,
            'name' => $name,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_remaining_seven_asset_fields_are_saved_displayed_searched_and_validated(): void
    {
        $owner = $this->makeStaff('owner');
        $supplierId = $this->makeSupplier();

        $id = (int) $this->createAsset($owner, [
            'name' => 'Máy POS cảm ứng',
            'category' => 'pos_device',
            'cost' => 12_000_000,
            'related_cost' => 450_000,
            'device_code' => 'POS-QUAY-01',
            'pos_station' => 'Quầy thu ngân 1',
            'document_ref' => 'HD-GTGT-2026-88',
            'warranty_supplier_id' => $supplierId,
            'maintenance_interval_days' => 90,
            'specs' => "Màn hình 15 inch\nKèm két tiền tự động",
        ])->assertCreated()
            ->assertJsonPath('data.device_code', 'POS-QUAY-01')
            ->assertJsonPath('data.related_cost', 450_000)
            ->assertJsonPath('data.maintenance_interval_days', 90)
            ->assertJsonPath('data.specs.0', 'Màn hình 15 inch')
            ->json('data.id');

        // Show page displays all 7 fields
        $this->actingAs($owner)->get(route('d11.assets.show', $id))->assertOk()
            ->assertSee('POS-QUAY-01')
            ->assertSee('Quầy thu ngân 1')
            ->assertSee('HD-GTGT-2026-88')
            ->assertSee('Công ty Bảo Hành Thiết Bị')
            ->assertSee('Mỗi 90 ngày')
            ->assertSee('450.000')
            ->assertSee('Màn hình 15 inch')
            ->assertSee('Kèm két tiền tự động');

        // Search matches pos_station and document_ref
        $this->assertSame([$id], $this->actingAs($owner)->getJson('/mgmt/d11?q=Quầy thu ngân 1')->assertOk()->json('data.*.id'));
        $this->assertSame([$id], $this->actingAs($owner)->getJson('/mgmt/d11?q=HD-GTGT-2026-88')->assertOk()->json('data.*.id'));

        // Duplicate device_code rejected
        $this->createAsset($owner, ['name' => 'Máy POS 2', 'device_code' => 'POS-QUAY-01'])->assertUnprocessable();

        // Float related_cost rejected (BR-02)
        $this->createAsset($owner, ['name' => 'Máy POS 3', 'device_code' => 'POS-03', 'related_cost' => 1000.5])->assertUnprocessable();

        // Update with JSON specs object and cleared fields
        $this->actingAs($owner)->postJson(route('d11.assets.update', $id), [
            'name' => 'Máy POS cảm ứng',
            'category' => 'pos_device',
            'acquired_on' => now()->subMonths(2)->toDateString(),
            'quantity' => 1,
            'device_code' => 'POS-QUAY-01',
            'pos_station' => 'Quầy tầng 2',
            'document_ref' => '',
            'related_cost' => 600_000,
            'warranty_supplier_id' => $supplierId,
            'maintenance_interval_days' => 120,
            'specs' => '{"ram":"8GB","storage":"256GB"}',
        ])->assertOk()
            ->assertJsonPath('data.pos_station', 'Quầy tầng 2')
            ->assertJsonPath('data.document_ref', null)
            ->assertJsonPath('data.related_cost', 600_000)
            ->assertJsonPath('data.maintenance_interval_days', 120)
            ->assertJsonPath('data.specs.ram', '8GB');
    }

    public function test_manager_with_assets_permission_cannot_see_or_write_related_cost(): void
    {
        $owner = $this->makeStaff('owner');
        $supplierId = $this->makeSupplier('NCC-M', 'NCC Thiết bị');
        $id = (int) $this->createAsset($owner, [
            'related_cost' => 350_000,
            'device_code' => 'DEV-RBAC-1',
            'warranty_supplier_id' => $supplierId,
        ])->assertCreated()->json('data.id');

        $this->grantAssetsToManagers();
        $manager = $this->makeStaff('manager');

        // Hidden from JSON & HTML
        $show = $this->actingAs($manager)->getJson(route('d11.assets.show', $id))->assertOk();
        $this->assertArrayNotHasKey('related_cost', $show->json('data'));
        $this->actingAs($manager)->get(route('d11.assets.show', $id))->assertOk()
            ->assertDontSee('name="related_cost"', false)
            ->assertDontSee('350.000')
            ->assertSee('DEV-RBAC-1');

        // Cannot set related_cost on create or update
        $this->createAsset($manager, [
            'cost' => null, 'residual_value' => null, 'payment' => null,
            'related_cost' => 100_000,
        ])->assertForbidden();

        $basics = [
            'name' => 'Máy pha',
            'category' => 'espresso_machine',
            'acquired_on' => now()->subMonths(2)->toDateString(),
            'quantity' => 1,
        ];
        $this->actingAs($manager)->postJson(route('d11.assets.update', $id), $basics + ['related_cost' => 10_000])->assertForbidden();

        // Can update non-cost extended fields
        $this->actingAs($manager)->postJson(route('d11.assets.update', $id), $basics + [
            'pos_station' => 'Quầy 2',
            'document_ref' => 'HD-02',
            'maintenance_interval_days' => 60,
            'specs' => "Màu đen",
        ])->assertOk()
            ->assertJsonPath('data.pos_station', 'Quầy 2')
            ->assertJsonPath('data.document_ref', 'HD-02')
            ->assertJsonPath('data.maintenance_interval_days', 60)
            ->assertJsonMissingPath('data.related_cost');

        $this->assertSame(350_000, (int) DB::table('business_assets')->where('id', $id)->value('related_cost'));
    }

    public function test_maintenance_vendor_work_done_and_linking_existing_d08_voucher(): void
    {
        $owner = $this->makeStaff('owner');
        $assetId = (int) $this->createAsset($owner)->assertCreated()->json('data.id');

        // Schedule with vendor_name and complete with work_done
        $mId = (int) $this->scheduleMaintenance($owner, $assetId, [
            'kind' => 'repair',
            'scheduled_on' => now()->toDateString(),
            'vendor_name' => 'Trung tâm sửa máy A',
            'note' => 'Áp suất yếu',
        ])->assertCreated()
            ->assertJsonPath('data.vendor_name', 'Trung tâm sửa máy A')
            ->json('data.id');

        $this->actingAs($owner)->postJson(route('d11.maintenances.complete', $mId), [
            'completed_on' => now()->toDateString(),
            'work_done' => 'Thay gioăng đầu group và căn chỉnh áp suất 9 bar',
        ])->assertOk()
            ->assertJsonPath('data.work_done', 'Thay gioăng đầu group và căn chỉnh áp suất 9 bar')
            ->assertJsonPath('data.vendor_name', 'Trung tâm sửa máy A');

        // Existing posted D08 expense voucher
        $voucherId = PaymentService::postFinanceVoucher(
            'out', 'maintenance', 850_000, 'bank', 'Sửa máy pha tại D08', 'd08:manual:repair-1', $owner->id
        );
        // Income voucher and draft voucher cannot be linked
        $incomeVoucherId = PaymentService::postFinanceVoucher(
            'in', 'other_income', 500_000, 'cash', 'Thu khác', 'd08:manual:income-1', $owner->id
        );
        $draftVoucherId = (int) DB::table('finance_vouchers')->insertGetId([
            'voucher_code' => 'PC-DRAFT-1',
            'direction' => 'out',
            'category_code' => 'maintenance',
            'amount' => 300_000,
            'fund' => 'cash',
            'description' => 'Nháp',
            'source_key' => 'd08:manual:draft-1',
            'status' => 'draft',
            'user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Reject income / draft vouchers
        $this->actingAs($owner)->postJson(route('d11.maintenances.cost', $mId), [
            'method' => 'link_voucher', 'finance_voucher_id' => $incomeVoucherId, 'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable();
        $this->actingAs($owner)->postJson(route('d11.maintenances.cost', $mId), [
            'method' => 'link_voucher', 'finance_voucher_id' => $draftVoucherId, 'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable();

        // Reject manager
        $this->grantAssetsToManagers();
        $this->actingAs($this->makeStaff('manager'))->postJson(route('d11.maintenances.cost', $mId), [
            'method' => 'link_voucher', 'finance_voucher_id' => $voucherId, 'request_key' => (string) Str::uuid(),
        ])->assertForbidden();

        // Link valid posted D08 expense voucher — creates NO duplicate voucher!
        $voucherCountBefore = DB::table('finance_vouchers')->count();
        $this->actingAs($owner)->postJson(route('d11.maintenances.cost', $mId), [
            'method' => 'link_voucher',
            'finance_voucher_id' => $voucherId,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('voucher_id', $voucherId)
            ->assertJsonPath('data.cost', 850_000)
            ->assertJsonPath('data.finance_voucher_id', $voucherId);

        $this->assertSame($voucherCountBefore, DB::table('finance_vouchers')->count());

        // Linked voucher appears in asset show vouchers list & view
        $show = $this->actingAs($owner)->getJson(route('d11.assets.show', $assetId))->assertOk();
        $this->assertContains($voucherId, array_column($show->json('vouchers'), 'id'));
        $this->actingAs($owner)->get(route('d11.assets.show', $assetId))->assertOk()
            ->assertSee('Thay gioăng đầu group')
            ->assertSee('Trung tâm sửa máy A')
            ->assertSee('Phiếu chi #'.$voucherId);

        // Cannot link the same voucher to a second maintenance record (409)
        $m2Id = (int) $this->scheduleMaintenance($owner, $assetId, [
            'kind' => 'maintenance',
            'scheduled_on' => now()->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->actingAs($owner)->postJson(route('d11.maintenances.complete', $m2Id), [
            'completed_on' => now()->toDateString(),
        ])->assertOk();
        $this->actingAs($owner)->postJson(route('d11.maintenances.cost', $m2Id), [
            'method' => 'link_voucher',
            'finance_voucher_id' => $voucherId,
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Cannot record cost twice on the already-linked maintenance (409)
        $this->actingAs($owner)->postJson(route('d11.maintenances.cost', $mId), [
            'cost' => 100_000,
            'method' => 'cash',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);
    }
}
