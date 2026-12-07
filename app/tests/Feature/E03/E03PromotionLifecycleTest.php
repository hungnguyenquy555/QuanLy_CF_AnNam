<?php

namespace Tests\Feature\E03;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E03.01..E03.04 & RBAC — Tạo bản nháp, idempotency, kiểm tra điều kiện kích hoạt, versioning, tạm dừng, chặn xóa cứng & phân quyền 403.
 */
class E03PromotionLifecycleTest extends TestCase
{
    use E03TestHelpers;
    use RefreshDatabase;

    public function test_e03_01_create_draft_auto_code_integer_vnd_and_idempotency(): void
    {
        $marketing = $this->makeStaff('marketing');
        $key = (string) Str::uuid();
        $payload = [
            'name' => 'Giảm 15% khai trương',
            'kind' => 'percent',
            'value' => 15,
            'max_discount' => 30000,
            'min_order' => 50000,
            'budget_limit' => 500000,
            'usage_limit' => 50,
            'stackable' => false,
            'priority' => 10,
            'request_key' => $key,
        ];

        $res = $this->actingAs($marketing)->postJson('/crm/e03', $payload)->assertCreated();
        $promoId = (int) $res->json('data.resource_id');
        $code = (string) $res->json('data.code');

        $this->assertStringStartsWith('KM-', $code);
        $this->assertSame('draft', $res->json('data.status'));
        $this->assertSame(1, $res->json('data.version'));
        $this->assertDatabaseHas('promotions', [
            'id' => $promoId,
            'code' => $code,
            'status' => 'draft',
            'version' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'e03.promotion.created',
            'subject_type' => 'promotion',
            'subject_id' => $promoId,
        ]);

        // Replay cùng request_key + cùng payload -> trả kết quả cũ, không tạo dòng thứ 2
        $this->actingAs($marketing)
            ->postJson('/crm/e03', $payload)
            ->assertOk()
            ->assertJsonPath('data._replayed', true)
            ->assertJsonPath('data.resource_id', $promoId);
        $this->assertSame(1, DB::table('promotions')->count());

        // Cùng request_key nhưng khác payload -> 409 Conflict
        $this->actingAs($marketing)
            ->postJson('/crm/e03', array_merge($payload, ['value' => 20]))
            ->assertStatus(409);

        // Từ chối giá trị thập phân (BR-02)
        $this->actingAs($marketing)
            ->postJson('/crm/e03', array_merge($payload, [
                'request_key' => (string) Str::uuid(),
                'max_discount' => 10000.5,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_discount');
    }

    public function test_e03_02_to_e03_04_validation_activation_versioning_pause_and_block_hard_delete(): void
    {
        $owner = $this->makeStaff('owner');

        // 1. Tạo bản nháp có ngày sai (starts_at >= ends_at) và % sai (>100) -> kích hoạt bị 422
        $badPromoId = (int) $this->actingAs($owner)->postJson('/crm/e03', [
            'name' => 'KM lỗi ngày',
            'kind' => 'percent',
            'value' => 150,
            'starts_at' => now()->addDays(2)->toDateTimeString(),
            'ends_at' => now()->addDay()->toDateTimeString(),
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');

        $this->actingAs($owner)->postJson('/crm/e03/' . $badPromoId . '/activate')->assertStatus(422);

        // Sửa lại hợp lệ khi vẫn là draft chưa kích hoạt -> version giữ nguyên 1
        $this->actingAs($owner)->putJson('/crm/e03/' . $badPromoId, [
            'name' => 'KM hợp lệ',
            'kind' => 'percent',
            'value' => 10,
            'starts_at' => now()->subHour()->toDateTimeString(),
            'ends_at' => now()->addDays(5)->toDateTimeString(),
            'conditions' => [
                'happy_hour' => ['enabled' => true, 'start_hm' => '25:00', 'end_hm' => '17:00'],
            ],
        ])->assertOk()->assertJsonPath('data.version', 1);

        // Giờ Happy Hour 25:00 không hợp lệ -> kích hoạt 422
        $this->actingAs($owner)->postJson('/crm/e03/' . $badPromoId . '/activate')->assertStatus(422);

        // Sửa giờ hợp lệ và kích hoạt thành công
        $this->actingAs($owner)->putJson('/crm/e03/' . $badPromoId, [
            'name' => 'KM hợp lệ',
            'kind' => 'percent',
            'value' => 10,
            'starts_at' => now()->subHour()->toDateTimeString(),
            'ends_at' => now()->addDays(5)->toDateTimeString(),
            'conditions' => [
                'happy_hour' => ['enabled' => false],
            ],
        ])->assertOk();

        $this->actingAs($owner)
            ->postJson('/crm/e03/' . $badPromoId . '/activate')
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        // Đang chạy không được xóa cứng (409)
        $this->actingAs($owner)->deleteJson('/crm/e03/' . $badPromoId)->assertStatus(409);

        // Sửa chương trình đã kích hoạt -> tự động tăng version (1 -> 2) & lưu snapshot audit
        $this->actingAs($owner)->putJson('/crm/e03/' . $badPromoId, [
            'name' => 'KM hợp lệ v2',
            'kind' => 'percent',
            'value' => 20,
            'starts_at' => now()->subHour()->toDateTimeString(),
            'ends_at' => now()->addDays(5)->toDateTimeString(),
            'reason' => 'Tăng mức ưu đãi',
        ])->assertOk()->assertJsonPath('data.version', 2);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'e03.promotion.updated',
            'subject_type' => 'promotion',
            'subject_id' => $badPromoId,
        ]);

        // Tạm dừng chương trình -> status = paused, vẫn chặn xóa cứng (409)
        $this->actingAs($owner)
            ->postJson('/crm/e03/' . $badPromoId . '/pause', ['reason' => 'Kết thúc sớm'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');

        $this->actingAs($owner)->deleteJson('/crm/e03/' . $badPromoId)->assertStatus(409);

        // Bản nháp chưa kích hoạt và chưa có lượt dùng -> được phép xóa
        $draftId = (int) $this->actingAs($owner)->postJson('/crm/e03', [
            'name' => 'Bản nháp xóa được',
            'kind' => 'fixed_amount',
            'value' => 10000,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');

        $this->actingAs($owner)->deleteJson('/crm/e03/' . $draftId)->assertOk();
        $this->assertDatabaseMissing('promotions', ['id' => $draftId]);
    }

    public function test_rbac_403_across_all_roles_and_actions(): void
    {
        $owner = $this->makeStaff('owner');
        $marketing = $this->makeStaff('marketing');
        $manager = $this->makeStaff('manager');
        $accountant = $this->makeStaff('accountant');
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');
        $barista = $this->makeStaff('barista');
        $warehouse = $this->makeStaff('warehouse');

        $productId = $this->makeProduct('Cà phê đen', 30000);
        $promoId = $this->createAndActivatePromo($owner, [
            'name' => 'KM RBAC',
            'kind' => 'fixed_amount',
            'value' => 5000,
        ]);
        $orderId = $this->makeOpenOrder([['product_id' => $productId, 'quantity' => 1]]);

        // waiter, barista, warehouse -> 403 toàn bộ route E03
        foreach ([$waiter, $barista, $warehouse] as $blocked) {
            $this->actingAs($blocked)->get('/crm/e03')->assertForbidden();
            $this->actingAs($blocked)->get('/crm/e03/create')->assertForbidden();
            $this->actingAs($blocked)->postJson('/crm/e03', [
                'name' => 'X', 'kind' => 'percent', 'value' => 10, 'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($blocked)->get('/crm/e03/' . $promoId . '/edit')->assertForbidden();
            $this->actingAs($blocked)->putJson('/crm/e03/' . $promoId, [
                'name' => 'X', 'kind' => 'percent', 'value' => 10,
            ])->assertForbidden();
            $this->actingAs($blocked)->postJson('/crm/e03/' . $promoId . '/activate')->assertForbidden();
            $this->actingAs($blocked)->postJson('/crm/e03/' . $promoId . '/pause')->assertForbidden();
            $this->actingAs($blocked)->deleteJson('/crm/e03/' . $promoId)->assertForbidden();
            $this->actingAs($blocked)->postJson('/crm/e03/evaluate', ['order_id' => $orderId])->assertForbidden();
            $this->actingAs($blocked)->postJson('/crm/e03/orders/' . $orderId . '/apply', [
                'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($blocked)->get('/crm/e03/stats')->assertForbidden();
        }

        // manager & accountant: xem được danh sách & thống kê, nhưng bị 403 trên các route cấu hình
        foreach ([$manager, $accountant] as $viewerOnly) {
            $this->actingAs($viewerOnly)->get('/crm/e03')->assertOk();
            $this->actingAs($viewerOnly)->get('/crm/e03/stats')->assertOk();
            $this->actingAs($viewerOnly)->get('/crm/e03/create')->assertForbidden();
            $this->actingAs($viewerOnly)->postJson('/crm/e03', [
                'name' => 'X', 'kind' => 'percent', 'value' => 10, 'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($viewerOnly)->get('/crm/e03/' . $promoId . '/edit')->assertForbidden();
            $this->actingAs($viewerOnly)->putJson('/crm/e03/' . $promoId, [
                'name' => 'X', 'kind' => 'percent', 'value' => 10,
            ])->assertForbidden();
            $this->actingAs($viewerOnly)->postJson('/crm/e03/' . $promoId . '/activate')->assertForbidden();
            $this->actingAs($viewerOnly)->postJson('/crm/e03/' . $promoId . '/pause')->assertForbidden();
            $this->actingAs($viewerOnly)->deleteJson('/crm/e03/' . $promoId)->assertForbidden();
        }

        // cashier: 403 ở màn hình quản trị & thống kê, nhưng được evaluate & applyToOrder (có orders.discount)
        $this->actingAs($cashier)->get('/crm/e03')->assertForbidden();
        $this->actingAs($cashier)->get('/crm/e03/stats')->assertForbidden();
        $this->actingAs($cashier)->postJson('/crm/e03/evaluate', ['order_id' => $orderId])->assertOk();
        $this->actingAs($cashier)->postJson('/crm/e03/orders/' . $orderId . '/apply', [
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.total_discount', 5000);

        // Thu hồi orders.discount của cashier qua ma trận F02 -> cashier bị 403 khi applyToOrder
        DB::table('role_permissions')->updateOrInsert(
            ['role' => 'cashier', 'permission' => 'orders.discount'],
            ['allowed' => false, 'created_at' => now(), 'updated_at' => now()]
        );
        $this->actingAs($cashier)->postJson('/crm/e03/orders/' . $orderId . '/apply', [
            'request_key' => (string) Str::uuid(),
        ])->assertForbidden();

        // marketing: tạo/sửa/kích hoạt/tạm dừng được và xem được danh sách + thống kê
        $this->actingAs($marketing)->get('/crm/e03')->assertOk();
        $this->actingAs($marketing)->get('/crm/e03/create')->assertOk();
        $this->actingAs($marketing)->get('/crm/e03/' . $promoId . '/edit')->assertOk();
        $this->actingAs($marketing)->get('/crm/e03/stats')->assertOk();
    }
}
