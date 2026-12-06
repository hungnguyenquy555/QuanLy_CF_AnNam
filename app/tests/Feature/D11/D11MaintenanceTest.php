<?php

namespace Tests\Feature\D11;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D11MaintenanceTest extends TestCase
{
    use D11AssetTestHelpers;
    use RefreshDatabase;

    /**
     * D11.03, D11.05, D11.12, D11.13: lập lịch có người phụ trách, cảnh báo sắp đến hạn / quá hạn theo số ngày báo trước.
     */
    public function test_schedule_with_assignee_and_due_alerts(): void
    {
        $owner = $this->makeStaff('owner');
        $barista = $this->makeStaff('barista');
        $machineId = (int) $this->createAsset($owner)->json('data.id');
        $fridgeId = (int) $this->createAsset($owner, ['category' => 'refrigerator', 'name' => 'Tủ mát Sanaky'])->json('data.id');

        $this->scheduleMaintenance($owner, $machineId, ['performed_by' => $barista->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.assignee_name', $barista->name);
        $this->scheduleMaintenance($owner, $fridgeId, ['kind' => 'cleaning', 'scheduled_on' => now()->subDays(2)->toDateString(), 'note' => 'Vệ sinh dàn lạnh'])->assertCreated();
        $this->scheduleMaintenance($owner, $fridgeId, ['scheduled_on' => now()->addDays(30)->toDateString()])->assertCreated();

        $alerts = $this->actingAs($owner)->getJson('/mgmt/d11')->assertOk()->json('alerts');
        $this->assertSame(7, $alerts['warning_days']);
        $this->assertCount(1, $alerts['overdue']);
        $this->assertSame('cleaning', $alerts['overdue'][0]['kind']);
        $this->assertSame(-2, $alerts['overdue'][0]['days_to_due']);
        $this->assertCount(1, $alerts['due_soon']);
        $this->assertSame($machineId, $alerts['due_soon'][0]['asset_id']);
        $this->assertSame(3, $alerts['due_soon'][0]['days_to_due']);
        $this->assertSame($barista->name, $alerts['due_soon'][0]['assignee']);

        $this->actingAs($owner)->getJson('/mgmt/d11?warning_days=1')->assertOk()->assertJsonCount(0, 'alerts.due_soon')->assertJsonCount(1, 'alerts.overdue');
        $this->actingAs($owner)->getJson('/mgmt/d11?warning_days=30')->assertOk()->assertJsonCount(2, 'alerts.due_soon');
        $this->actingAs($owner)->getJson('/mgmt/d11?warning_days=0')->assertStatus(422);
        $this->actingAs($owner)->get('/mgmt/d11')->assertOk()->assertSee('Quá hạn 2 ngày')->assertSee('Còn 3 ngày');

        // Người phụ trách phải là nhân viên đang hoạt động
        $inactive = $this->makeStaff('waiter');
        DB::table('users')->where('id', $inactive->id)->update(['active' => false]);
        $this->scheduleMaintenance($owner, $machineId, ['performed_by' => $inactive->id])->assertStatus(422);
    }

    /**
     * Nghiệm thu SRS D11: thêm máy pha, đặt bảo trì, ghi sự cố + chi sửa (đúng 1 phiếu chi), giữ lịch sử.
     * D11.12, D11.14, D11.15 + BR-02, BR-06.
     */
    public function test_srs_acceptance_repair_cost_is_posted_once_and_history_kept(): void
    {
        $owner = $this->makeStaff('owner');
        $assetId = (int) $this->createAsset($owner)->json('data.id');
        $this->scheduleMaintenance($owner, $assetId)->assertCreated();

        $this->scheduleMaintenance($owner, $assetId, ['kind' => 'repair', 'note' => ''])->assertStatus(422);
        $repairId = (int) $this->scheduleMaintenance($owner, $assetId, [
            'kind' => 'repair', 'scheduled_on' => now()->toDateString(), 'note' => 'Rò nước ở group head bên trái',
        ])->assertCreated()->json('data.id');
        $this->assertSame('maintenance', DB::table('business_assets')->where('id', $assetId)->value('status'));

        // Chưa hoàn thành thì chưa ghi chi phí
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 1_500_000, 'method' => 'bank', 'request_key' => (string) Str::uuid()])->assertStatus(409);
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/complete', ['completed_on' => now()->addDay()->toDateString()])->assertStatus(422);
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/complete', ['completed_on' => now()->toDateString()])
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.completed_on', now()->toDateString());
        $this->assertSame('in_use', DB::table('business_assets')->where('id', $assetId)->value('status'));
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/complete', ['completed_on' => now()->toDateString()])->assertStatus(409);

        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 1500.5, 'method' => 'bank', 'request_key' => (string) Str::uuid()])->assertStatus(422);

        $key = (string) Str::uuid();
        $first = $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 1_500_000, 'method' => 'bank', 'request_key' => $key])
            ->assertCreated()->assertJsonPath('data.cost', 1_500_000);
        $voucherId = (int) $first->json('voucher_id');
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 1_500_000, 'method' => 'bank', 'request_key' => $key])
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('voucher_id', $voucherId);
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 1_500_000, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertStatus(409);

        $this->assertSame(1, DB::table('finance_vouchers')->where('source_key', 'd11:maintenance:'.$repairId)->count());
        $voucher = DB::table('finance_vouchers')->find($voucherId);
        $this->assertSame('maintenance', $voucher->category_code);
        $this->assertSame('out', $voucher->direction);
        $this->assertSame(1_500_000, (int) $voucher->amount);
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:d11:maintenance:'.$repairId)->count());
        $this->assertSame(1_500_000, (int) DB::table('finance_cash_book')->sum('amount'));

        $show = $this->actingAs($owner)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk();
        $this->assertCount(2, $show->json('maintenances'));
        $this->assertSame([$voucherId], array_column($show->json('vouchers'), 'id'));
        $labels = array_column($show->json('history'), 'label');
        $this->assertContains('Đổi tình trạng: Đang dùng → Đang bảo trì / sửa', $labels);
        $this->assertContains('Đổi tình trạng: Đang bảo trì / sửa → Đang dùng', $labels);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.maintenance_cost_recorded', 'subject_id' => $repairId]);
    }

    /**
     * D11.15: chi phí ghi nhận "chưa trả" chưa vào sổ quỹ; sau đó ghi phiếu chi một lần.
     */
    public function test_unpaid_cost_then_paid_later_posts_single_voucher(): void
    {
        $accountant = $this->makeStaff('accountant');
        $assetId = (int) $this->createAsset($accountant, ['category' => 'grinder', 'name' => 'Máy xay Mazzer'])->json('data.id');
        $id = (int) $this->scheduleMaintenance($accountant, $assetId, ['scheduled_on' => now()->subDay()->toDateString()])->json('data.id');
        $this->actingAs($accountant)->postJson('/mgmt/d11/maintenances/'.$id.'/complete', ['completed_on' => now()->toDateString()])->assertOk();

        $this->actingAs($accountant)->postJson('/mgmt/d11/maintenances/'.$id.'/cost', ['cost' => 350_000, 'method' => 'none', 'request_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('voucher_id', null);
        $this->assertSame(0, DB::table('finance_vouchers')->count());
        $this->assertSame(350_000, (int) DB::table('asset_maintenances')->where('id', $id)->value('cost'));

        $this->actingAs($accountant)->postJson('/mgmt/d11/maintenances/'.$id.'/cost', ['cost' => 400_000, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(400_000, (int) DB::table('finance_vouchers')->where('source_key', 'd11:maintenance:'.$id)->value('amount'));
        $this->assertSame(1, DB::table('finance_cash_book')->where('fund', 'cash')->count());
    }

    /**
     * D11.03, D11.05: hoàn thành bảo trì và hẹn lần kế tiếp; hủy lịch cần lý do; bản ghi đã hoàn thành không hủy được.
     */
    public function test_complete_with_next_schedule_and_cancel_rules(): void
    {
        $owner = $this->makeStaff('owner');
        $assetId = (int) $this->createAsset($owner, ['category' => 'ice_maker', 'name' => 'Máy làm đá'])->json('data.id');
        $id = (int) $this->scheduleMaintenance($owner, $assetId, ['kind' => 'cleaning', 'scheduled_on' => now()->toDateString()])->json('data.id');

        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$id.'/complete', ['completed_on' => now()->toDateString(), 'next_scheduled_on' => now()->toDateString()])->assertStatus(422);
        $nextId = (int) $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$id.'/complete', [
            'completed_on' => now()->toDateString(), 'next_scheduled_on' => now()->addDays(14)->toDateString(),
        ])->assertOk()->json('next_id');
        $this->assertDatabaseHas('asset_maintenances', ['id' => $nextId, 'kind' => 'cleaning', 'status' => 'scheduled', 'business_asset_id' => $assetId]);

        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$id.'/cancel', ['reason' => 'Nhầm'])->assertStatus(409);
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$nextId.'/cancel', [])->assertStatus(422);
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$nextId.'/cancel', ['reason' => 'Đổi nhà cung cấp dịch vụ'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.maintenance_cancelled', 'subject_id' => $nextId, 'reason' => 'Đổi nhà cung cấp dịch vụ']);
        $this->assertSame(2, DB::table('asset_maintenances')->count());
    }
}
