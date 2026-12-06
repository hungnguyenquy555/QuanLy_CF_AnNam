<?php

namespace Tests\Feature\D11;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D11AccessControlTest extends TestCase
{
    use D11AssetTestHelpers;
    use RefreshDatabase;

    /**
     * Mặc định chỉ Chủ quán và Kế toán vào được D11; các vai trò khác (kể cả Quản lý) bị 403 ở mọi route.
     */
    public function test_rbac_blocks_roles_without_asset_permission_on_every_route(): void
    {
        $owner = $this->makeStaff('owner');
        $assetId = (int) $this->createAsset($owner)->json('data.id');
        $maintenanceId = (int) $this->scheduleMaintenance($owner, $assetId)->json('data.id');

        $routes = [
            ['get', '/mgmt/d11'],
            ['post', '/mgmt/d11/assets'],
            ['get', '/mgmt/d11/assets/'.$assetId],
            ['post', '/mgmt/d11/assets/'.$assetId],
            ['post', '/mgmt/d11/assets/'.$assetId.'/value'],
            ['post', '/mgmt/d11/assets/'.$assetId.'/purchase-payment'],
            ['post', '/mgmt/d11/assets/'.$assetId.'/status'],
            ['post', '/mgmt/d11/assets/'.$assetId.'/documents'],
            ['get', '/mgmt/d11/assets/'.$assetId.'/documents/1'],
            ['post', '/mgmt/d11/assets/'.$assetId.'/dispose'],
            ['post', '/mgmt/d11/assets/'.$assetId.'/maintenances'],
            ['post', '/mgmt/d11/maintenances/'.$maintenanceId.'/complete'],
            ['post', '/mgmt/d11/maintenances/'.$maintenanceId.'/cancel'],
            ['post', '/mgmt/d11/maintenances/'.$maintenanceId.'/cost'],
        ];

        foreach (['manager', 'cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $user = $this->makeStaff($role);
            foreach ($routes as [$method, $uri]) {
                $response = $method === 'get'
                    ? $this->actingAs($user)->getJson($uri)
                    : $this->actingAs($user)->postJson($uri, ['request_key' => (string) Str::uuid()]);
                $response->assertForbidden();
            }
        }

        $this->actingAs($this->makeStaff('accountant'))->getJson('/mgmt/d11')->assertOk();
        $this->assertSame(1, DB::table('business_assets')->count());
        $this->assertSame(1, DB::table('asset_maintenances')->count());
    }

    /**
     * Quy tắc cuối của chủ dự án: chỉ Kế toán và Chủ quán thấy giá trị. Quản lý được cấp `assets.manage` vẫn không thấy
     * và không thực hiện nghiệp vụ tiền (403 ở server, không chỉ ẩn nút).
     */
    public function test_granted_manager_operates_equipment_but_never_sees_or_writes_money(): void
    {
        $owner = $this->makeStaff('owner');
        $this->grantAssetsToManagers();
        $manager = $this->makeStaff('manager');
        $assetId = (int) $this->createAsset($owner, ['cost' => 25_000_000, 'residual_value' => 1_000_000])->json('data.id');

        $list = $this->actingAs($manager)->getJson('/mgmt/d11')->assertOk();
        $this->assertArrayNotHasKey('cost', $list->json('data.0'));
        $this->assertArrayNotHasKey('residual_value', $list->json('data.0'));
        $this->assertArrayNotHasKey('depreciation', $list->json('data.0'));
        $this->assertArrayNotHasKey('cost_total', $list->json('summary'));
        $show = $this->actingAs($manager)->getJson('/mgmt/d11/assets/'.$assetId)->assertOk();
        $this->assertArrayNotHasKey('cost', $show->json('data'));
        $this->assertSame([], $show->json('vouchers'));
        $this->assertSame([], $show->json('depreciation_schedule'));
        $this->actingAs($manager)->get('/mgmt/d11')->assertOk()->assertDontSee('25.000.000')->assertDontSee('Nguyên giá');
        $this->actingAs($manager)->get('/mgmt/d11/assets/'.$assetId)->assertOk()->assertDontSee('25.000.000')->assertSee('chỉ hiển thị cho Chủ quán và Kế toán');

        // Được thêm thiết bị không kèm giá trị, lập lịch, ghi sự cố, hoàn thành
        $this->createAsset($manager, ['cost' => null, 'residual_value' => null, 'payment' => null, 'name' => 'Bàn gỗ', 'category' => 'furniture', 'quantity' => 10])
            ->assertCreated();
        $this->createAsset($manager, ['cost' => 5_000_000, 'name' => 'Lén nhập giá'])->assertForbidden();
        $this->createAsset($manager, ['cost' => null, 'residual_value' => null, 'payment' => 'cash', 'name' => 'Lén ghi chi'])->assertForbidden();
        $repairId = (int) $this->scheduleMaintenance($manager, $assetId, ['kind' => 'repair', 'scheduled_on' => now()->toDateString(), 'note' => 'Bơm kêu to'])
            ->assertCreated()->json('data.id');
        $this->assertArrayNotHasKey('cost', $this->actingAs($manager)->postJson('/mgmt/d11/maintenances/'.$repairId.'/complete', ['completed_on' => now()->toDateString()])->assertOk()->json('data'));

        // Không được nghiệp vụ tiền
        $this->actingAs($manager)->postJson('/mgmt/d11/maintenances/'.$repairId.'/cost', ['cost' => 900_000, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($manager)->postJson('/mgmt/d11/assets/'.$assetId.'/value', ['cost' => 1, 'reason' => 'Sửa'])->assertForbidden();
        $this->actingAs($manager)->postJson('/mgmt/d11/assets/'.$assetId.'/purchase-payment', ['method' => 'cash', 'request_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($manager)->postJson('/mgmt/d11/assets/'.$assetId.'/dispose', [
            'disposed_on' => now()->toDateString(), 'proceeds' => 0, 'method' => 'cash', 'reason' => 'Bỏ', 'request_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $this->assertSame(0, DB::table('finance_vouchers')->count());
        $this->assertSame(25_000_000, (int) DB::table('business_assets')->where('id', $assetId)->value('cost'));
        $this->assertNotSame('disposed', DB::table('business_assets')->where('id', $assetId)->value('status'));
    }

    public function test_inactive_accountant_is_blocked(): void
    {
        $accountant = $this->makeStaff('accountant');
        DB::table('users')->where('id', $accountant->id)->update(['active' => false]);
        $accountant->refresh();

        // Middleware chung đăng xuất tài khoản bị khóa trước khi tới controller (controller cũng tự chặn 403).
        $this->actingAs($accountant)->getJson('/mgmt/d11')->assertRedirect();
    }
}
