<?php

namespace Tests\Feature\D11;

use App\Domains\Management\Services\D11_Asset\DepreciationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D11DepreciationDisposalTest extends TestCase
{
    use D11AssetTestHelpers;
    use RefreshDatabase;

    /**
     * D11.16 + BR-02: khấu hao đường thẳng bằng số nguyên, phần dư phân bổ để tổng khớp đúng giá trị khấu hao.
     */
    public function test_straight_line_depreciation_allocates_remainder_exactly(): void
    {
        $service = new DepreciationService;
        $machine = (object) ['category' => 'espresso_machine', 'cost' => 10_000_000, 'residual_value' => 0, 'acquired_on' => '2026-01-15'];

        $schedule = $service->schedule($machine);
        $this->assertCount(60, $schedule);
        $this->assertSame(10_000_000, array_sum(array_column($schedule, 'charge')));
        $this->assertSame(166_667, $schedule[0]['charge']);
        $this->assertSame(166_666, $schedule[59]['charge']);
        $this->assertSame(0, $schedule[59]['book_value']);
        $this->assertSame('2026-01', $schedule[0]['period']);
        $this->assertSame('2030-12', $schedule[59]['period']);

        $summary = $service->summary($machine, '2026-12-31');
        $this->assertSame(12, $summary['months_elapsed']);
        $this->assertSame(166_666 * 12 + 12, $summary['accumulated']);
        $this->assertSame(10_000_000 - (166_666 * 12 + 12), $summary['book_value']);
        $this->assertSame('2030-12-31', $summary['ends_on']);

        $this->assertSame(0, $service->summary($machine, '2025-12-31')['accumulated']);
        $this->assertSame(10_000_000, $service->summary($machine, '2035-01-01')['accumulated']);

        $chairs = (object) ['category' => 'furniture', 'cost' => 1_000_001, 'residual_value' => 100_000, 'acquired_on' => '2026-03-01'];
        $rows = $service->schedule($chairs);
        $this->assertCount(36, $rows);
        $this->assertSame(900_001, array_sum(array_column($rows, 'charge')));
        $this->assertSame(100_000, $rows[35]['book_value']);
        foreach ($rows as $row) {
            $this->assertIsInt($row['charge']);
        }
    }

    public function test_depreciation_is_shown_to_cost_viewers(): void
    {
        $accountant = $this->makeStaff('accountant');
        $assetId = (int) $this->createAsset($accountant, ['cost' => 36_000_000, 'category' => 'pos_device', 'name' => 'Máy POS Sunmi', 'acquired_on' => now()->subMonthsNoOverflow(5)->toDateString()])
            ->json('data.id');

        $show = $this->actingAs($accountant)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk();
        $this->assertSame(36, $show->json('data.depreciation.months'));
        $this->assertSame(1_000_000, $show->json('data.depreciation.monthly'));
        $this->assertSame(6, $show->json('data.depreciation.months_elapsed'));
        $this->assertSame(30_000_000, $show->json('data.depreciation.book_value'));
        $this->assertCount(36, $show->json('depreciation_schedule'));
        $this->actingAs($accountant)->get('/mgmt/d11/assets/'.$assetId)->assertOk()->assertSee('Lịch khấu hao theo tháng')->assertSee('30.000.000');
    }

    /**
     * D11.17 + BR-04, BR-06: thanh lý ghi ngày, giá trị còn lại, tiền thu, lý do; phiếu thu đúng 1 lần; tài sản không bị xóa.
     */
    public function test_disposal_records_book_value_proceeds_once_and_keeps_asset(): void
    {
        $owner = $this->makeStaff('owner');
        $assetId = (int) $this->createAsset($owner, [
            'cost' => 12_000_000, 'category' => 'refrigerator', 'name' => 'Tủ mát cũ', 'acquired_on' => now()->subMonthsNoOverflow(30)->toDateString(),
        ])->json('data.id');
        $maintenanceId = (int) $this->scheduleMaintenance($owner, $assetId)->json('data.id');

        $payload = ['disposed_on' => now()->toDateString(), 'proceeds' => 2_500_000, 'method' => 'cash', 'reason' => 'Hư máy nén, thay tủ mới'];
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', $payload + ['request_key' => (string) Str::uuid()])->assertStatus(409);
        $this->actingAs($owner)->postJson('/mgmt/d11/maintenances/'.$maintenanceId.'/cancel', ['reason' => 'Thanh lý'])->assertOk();

        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', ['reason' => ''] + $payload + ['request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', ['proceeds' => 100.5] + $payload + ['request_key' => (string) Str::uuid()])->assertStatus(422);

        $asset = DB::table('business_assets')->find($assetId);
        $expectedBook = (int) (new DepreciationService)->summary($asset, now()->toDateString())['book_value'];
        $this->assertSame(12_000_000 - 200_000 * 31, $expectedBook);

        $key = (string) Str::uuid();
        $result = $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', $payload + ['request_key' => $key])
            ->assertCreated()
            ->assertJsonPath('data.book_value', $expectedBook)
            ->assertJsonPath('data.proceeds', 2_500_000)
            ->assertJsonPath('data.gain_loss', 2_500_000 - $expectedBook)
            ->assertJsonPath('data.disposed_on', now()->toDateString());
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', $payload + ['request_key' => $key])->assertOk()->assertJsonPath('data.replayed', true);
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', $payload + ['request_key' => (string) Str::uuid()])->assertStatus(409);

        $vouchers = DB::table('finance_vouchers')->where('source_key', 'd11:disposal:'.$assetId)->get();
        $this->assertCount(1, $vouchers);
        $this->assertSame((int) $result->json('data.voucher_id'), (int) $vouchers[0]->id);
        $this->assertSame('in', $vouchers[0]->direction);
        $this->assertSame('other_income', $vouchers[0]->category_code);
        $this->assertSame(2_500_000, (int) $vouchers[0]->amount);
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:d11:disposal:'.$assetId)->where('direction', 'in')->count());

        $this->assertDatabaseHas('business_assets', ['id' => $assetId, 'status' => 'disposed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd11.asset_disposed', 'subject_id' => $assetId, 'reason' => 'Hư máy nén, thay tủ mới']);

        // Sau thanh lý: không sửa, không đổi tình trạng, không lập lịch; lịch sử vẫn còn
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId.'/status', ['status' => 'in_use', 'reason' => 'Dùng lại'])->assertStatus(409);
        $this->scheduleMaintenance($owner, $assetId)->assertStatus(409);
        $this->actingAs($owner)->postJson('/mgmt/d11/assets/'.$assetId, [
            'name' => 'Đổi tên', 'category' => 'refrigerator', 'acquired_on' => now()->subMonthsNoOverflow(30)->toDateString(), 'quantity' => 1,
        ])->assertStatus(409);
        $show = $this->actingAs($owner)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk()->assertJsonPath('data.status', 'disposed');
        $this->assertContains('Thanh lý tài sản', array_column($show->json('history'), 'label'));
        $this->assertCount(1, $show->json('maintenances'));
        $this->actingAs($owner)->get('/mgmt/d11/assets/'.$assetId)->assertOk()->assertSee('Đã thanh lý')->assertDontSee('Thanh lý tài sản (D11.17)');
    }

    public function test_disposal_without_proceeds_posts_no_voucher(): void
    {
        $accountant = $this->makeStaff('accountant');
        $assetId = (int) $this->createAsset($accountant, ['category' => 'tools', 'name' => 'Ca đánh sữa', 'cost' => 300_000])->json('data.id');

        $this->actingAs($accountant)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', [
            'disposed_on' => now()->addDay()->toDateString(), 'proceeds' => 0, 'method' => 'cash', 'reason' => 'Móp', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);
        $this->actingAs($accountant)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', [
            'disposed_on' => now()->toDateString(), 'proceeds' => 0, 'method' => 'cash', 'reason' => 'Móp, bỏ', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.voucher_id', null);
        $this->assertSame(0, DB::table('finance_vouchers')->count());
        $this->assertSame('disposed', DB::table('business_assets')->where('id', $assetId)->value('status'));
    }
}
