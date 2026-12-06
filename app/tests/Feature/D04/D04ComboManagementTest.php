<?php

namespace Tests\Feature\D04;

use App\Domains\Management\Services\D04_Combo\ComboPricingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D04ComboManagementTest extends TestCase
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

    private function makeCategory(string $name = 'Đồ uống & Bánh'): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'code' => 'CAT-'.Str::upper(Str::random(4)),
            'slug' => 'cat-'.Str::lower(Str::random(6)),
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeProduct(
        string $name,
        int $price,
        ?int $categoryId = null,
        string $stationCode = 'HOT_BAR',
        bool $available = true,
        ?string $discontinuedAt = null
    ): int {
        $categoryId ??= $this->makeCategory();

        return (int) DB::table('products')->insertGetId([
            'sku' => 'SP-'.Str::upper(Str::random(6)),
            'name' => $name,
            'category_id' => $categoryId,
            'category' => 'Thực đơn',
            'price' => $price,
            'available' => $available,
            'station_code' => $stationCode,
            'discontinued_at' => $discontinuedAt,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSize(int $productId, string $name, int $price, bool $available = true): int
    {
        return (int) DB::table('product_sizes')->insertGetId([
            'product_id' => $productId,
            'name' => $name,
            'price' => $price,
            'available' => $available,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeIngredient(string $name, string $unit = 'g', int $stockMilli = 100000, int $reservedMilli = 0, int $avgCost = 1000, bool $active = true): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'name' => $name,
            'unit' => $unit,
            'stock_milli' => $stockMilli,
            'reserved_milli' => $reservedMilli,
            'avg_cost' => $avgCost,
            'active' => $active,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_empty_state_displays_chua_co_du_lieu_with_no_fake_numbers(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)
            ->get('/mgmt/d04')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu');

        $this->actingAs($owner)
            ->get('/mgmt/d04/stats')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu');
    }

    public function test_d04_01_create_combo_auto_code_integer_vnd_and_idempotency(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = $this->makeCategory();
        $coffeeId = $this->makeProduct('Cà phê sữa đá', 35000, $catId);
        $cakeId = $this->makeProduct('Bánh sừng bò', 45000, $catId, 'PASTRY');

        $requestKey = (string) Str::uuid();
        $payload = [
            'name' => 'Combo Sáng Tỉnh Táo',
            'price' => 65000,
            'description' => 'Cà phê kèm bánh tươi mỗi sáng',
            'active' => true,
            'channels' => ['pos', 'web'],
            'items' => [
                ['product_id' => $coffeeId, 'quantity' => 1],
                ['product_id' => $cakeId, 'quantity' => 1],
            ],
            'request_key' => $requestKey,
        ];

        $res = $this->actingAs($owner)
            ->postJson('/mgmt/d04', $payload)
            ->assertCreated()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.price', 65000);

        $comboId = (int) $res->json('data.id');
        $comboCode = (string) $res->json('data.code');
        $this->assertNotSame('', $comboCode);
        $this->assertStringStartsWith('CB-', $comboCode);

        // Lặp lại cùng request_key + cùng payload -> replay không tạo thêm combo mới
        $this->actingAs($owner)
            ->postJson('/mgmt/d04', $payload)
            ->assertCreated()
            ->assertJsonPath('data.id', $comboId);

        $this->assertSame(1, DB::table('combo_deals')->count());

        // Cùng request_key nhưng khác payload -> 409 Conflict
        $this->actingAs($owner)
            ->postJson('/mgmt/d04', array_merge($payload, ['price' => 69000]))
            ->assertStatus(409);

        // Từ chối giá số thập phân (BR-02)
        $this->actingAs($owner)
            ->postJson('/mgmt/d04', array_merge($payload, [
                'request_key' => (string) Str::uuid(),
                'price' => 65000.5,
            ]))
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd04.combo.created',
            'subject_type' => 'combo_deal',
            'subject_id' => $comboId,
        ]);
    }

    public function test_d04_02_update_increments_version_records_audit_and_blocks_hard_delete_when_active_or_used(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = $this->makeCategory();
        $p1 = $this->makeProduct('Americano', 35000, $catId);
        $p2 = $this->makeProduct('Bánh chuối', 30000, $catId, 'PASTRY');
        $p3 = $this->makeProduct('Trà đào', 40000, $catId, 'COLD_BAR');

        // 1. Combo nháp chưa từng kích hoạt/dùng -> cho phép xóa cứng
        $draftRes = $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-DRAFT',
                'name' => 'Combo Nháp',
                'price' => 50000,
                'active' => false,
                'items' => [['product_id' => $p1, 'quantity' => 1]],
            ])
            ->assertCreated();
        $draftId = (int) $draftRes->json('data.id');

        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$draftId.'/delete')
            ->assertOk();
        $this->assertDatabaseMissing('combo_deals', ['id' => $draftId]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd04.combo.deleted',
            'subject_type' => 'combo_deal',
            'subject_id' => $draftId,
        ]);

        // 2. Combo đang bật -> sửa tên giữ version, sửa giá hoặc thành phần tăng version + chặn xóa cứng (409)
        $activeRes = $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-V1',
                'name' => 'Combo Tiêu Chuẩn',
                'price' => 55000,
                'active' => true,
                'items' => [
                    ['product_id' => $p1, 'quantity' => 1],
                    ['product_id' => $p2, 'quantity' => 1],
                ],
            ])
            ->assertCreated();
        $comboId = (int) $activeRes->json('data.id');

        // Đổi mô tả (không đổi giá/thành phần) -> version vẫn là 1
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId, [
                'code' => 'CB-V1',
                'name' => 'Combo Tiêu Chuẩn Mới',
                'description' => 'Mô tả cập nhật',
                'price' => 55000,
                'active' => true,
                'items' => [
                    ['product_id' => $p1, 'quantity' => 1],
                    ['product_id' => $p2, 'quantity' => 1],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 1);

        // Đổi giá -> version tăng lên 2
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId, [
                'code' => 'CB-V1',
                'name' => 'Combo Tiêu Chuẩn Mới',
                'price' => 59000,
                'active' => true,
                'items' => [
                    ['product_id' => $p1, 'quantity' => 1],
                    ['product_id' => $p2, 'quantity' => 1],
                ],
                'reason' => 'Điều chỉnh giá bán',
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 2);

        // Đổi thành phần -> version tăng lên 3
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId, [
                'code' => 'CB-V1',
                'name' => 'Combo Tiêu Chuẩn Mới',
                'price' => 59000,
                'active' => true,
                'items' => [
                    ['product_id' => $p3, 'quantity' => 1],
                    ['product_id' => $p2, 'quantity' => 1],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 3);

        $auditUpdate = DB::table('audit_logs')
            ->where('action', 'd04.combo.updated')
            ->where('subject_id', $comboId)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($auditUpdate);
        $this->assertNotNull($auditUpdate->before_snapshot);
        $this->assertNotNull($auditUpdate->after_snapshot);

        // Chặn xóa cứng khi đang kích hoạt -> 409
        $this->actingAs($owner)
            ->deleteJson('/mgmt/d04/'.$comboId)
            ->assertStatus(409);

        // Tắt active -> vẫn chặn xóa cứng vì đã từng kích hoạt/audit (409)
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/toggle-active', ['active' => false])
            ->assertOk()
            ->assertJsonPath('data.active', false);

        $this->actingAs($owner)
            ->deleteJson('/mgmt/d04/'.$comboId)
            ->assertStatus(409);

        // Combo có đơn hàng phát sinh -> chặn xóa cứng (409)
        $draftUsedId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-USED',
                'name' => 'Combo Đã Bán',
                'price' => 50000,
                'active' => false,
                'items' => [['product_id' => $p1, 'quantity' => 1]],
            ])
            ->assertCreated()
            ->json('data.id');

        $orderId = (int) DB::table('orders')->insertGetId(['channel' => 'pos', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        $batchId = (int) DB::table('order_batches')->insertGetId(['order_id' => $orderId, 'request_key' => (string) Str::uuid(), 'receipt_token' => Str::random(24), 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert([
            'order_batch_id' => $batchId,
            'product_id' => $p1,
            'name_snapshot' => 'Americano',
            'unit_price' => 35000,
            'quantity' => 1,
            'line_total' => 35000,
            'note' => 'COMBO:CB-USED#v1',
            'status' => 'served',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$draftUsedId.'/delete')
            ->assertStatus(409);
    }

    public function test_d04_03_and_d04_04_fixed_items_support_valid_sizes_and_reject_discontinued_or_invalid_variants(): void
    {
        $manager = $this->makeStaff('manager');
        $catId = $this->makeCategory();
        $teaId = $this->makeProduct('Trà sữa Ô long', 35000, $catId, 'COLD_BAR');
        $sizeL = $this->makeSize($teaId, 'L', 45000, true);
        $sizeDisabled = $this->makeSize($teaId, 'XL', 55000, false);
        $otherProductId = $this->makeProduct('Bánh flan', 25000, $catId, 'PASTRY');
        $discontinuedId = $this->makeProduct('Món ngừng bán', 30000, $catId, 'PASTRY', false, now()->toDateTimeString());

        // Chặn món đã ngừng kinh doanh
        $this->actingAs($manager)
            ->postJson('/mgmt/d04', [
                'name' => 'Combo Lỗi',
                'price' => 50000,
                'items' => [['product_id' => $discontinuedId, 'quantity' => 1]],
            ])
            ->assertStatus(422);

        // Chặn size không thuộc sản phẩm hoặc đã tắt
        $this->actingAs($manager)
            ->postJson('/mgmt/d04', [
                'name' => 'Combo Lỗi Size',
                'price' => 50000,
                'items' => [['product_id' => $otherProductId, 'product_size_id' => $sizeL, 'quantity' => 1]],
            ])
            ->assertStatus(422);

        $this->actingAs($manager)
            ->postJson('/mgmt/d04', [
                'name' => 'Combo Lỗi Size Tắt',
                'price' => 50000,
                'items' => [['product_id' => $teaId, 'product_size_id' => $sizeDisabled, 'quantity' => 1]],
            ])
            ->assertStatus(422);

        // Tạo thành công với biến thể size L hợp lệ
        $this->actingAs($manager)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-SIZE-L',
                'name' => 'Combo Trà Sữa Size L',
                'price' => 60000,
                'items' => [
                    ['product_id' => $teaId, 'product_size_id' => $sizeL, 'quantity' => 1],
                    ['product_id' => $otherProductId, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.fixed_items.0.product_size_id', $sizeL)
            ->assertJsonPath('data.fixed_items.0.size_name', 'L')
            ->assertJsonPath('data.fixed_items.0.retail_unit_price', 45000)
            ->assertJsonPath('data.total_retail_price', 70000);
    }

    public function test_d04_05_and_d04_10_kds_ticket_splitting_exact_allocation_and_single_item_refund(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = $this->makeCategory();
        $coffeeId = $this->makeProduct('Cà phê sữa', 35000, $catId, 'HOT_BAR');
        $cakeId = $this->makeProduct('Croissant', 45000, $catId, 'PASTRY');

        $comboId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-SANG',
                'name' => 'Combo Sáng',
                'price' => 60000,
                'channels' => ['pos', 'dine_in'],
                'items' => [
                    ['product_id' => $coffeeId, 'quantity' => 1],
                    ['product_id' => $cakeId, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        $res = $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/validate-selection', [
                'channel' => 'pos',
                'quantity' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('combo_total', 60000)
            ->assertJsonPath('total_retail', 80000)
            ->assertJsonPath('total_discount', 20000)
            ->assertJsonPath('refund_policy.sum_allocated_equals_combo_total', true)
            ->assertJsonPath('refund_policy.sum_discount_equals_difference', true);

        $tickets = $res->json('kds_tickets');
        $this->assertCount(2, $tickets);
        $this->assertSame('HOT_BAR', $tickets[0]['station_code']);
        $this->assertSame('PASTRY', $tickets[1]['station_code']);
        $this->assertStringContainsString('COMBO:CB-SANG#v1', $tickets[0]['note']);

        // 35k/80k * 60k = 26250; 45k/80k * 60k = 33750
        $this->assertSame(26250, $tickets[0]['allocated_price']);
        $this->assertSame(8750, $tickets[0]['discount_allocated']);
        $this->assertSame(26250, $tickets[0]['refund_amount_per_unit']);

        $this->assertSame(33750, $tickets[1]['allocated_price']);
        $this->assertSame(11250, $tickets[1]['discount_allocated']);
        $this->assertSame(33750, $tickets[1]['refund_amount_per_unit']);

        // Kiểm tra chia dư lẻ VND bù vào món cuối cùng (59.000 chia đều 3 món 30k/30k/30k)
        $pricing = app(ComboPricingService::class);
        $oddAllocation = $pricing->allocateComponents(59000, [
            ['product_id' => 1, 'quantity' => 1, 'retail_unit_price' => 30000],
            ['product_id' => 2, 'quantity' => 1, 'retail_unit_price' => 30000],
            ['product_id' => 3, 'quantity' => 1, 'retail_unit_price' => 30000],
        ]);
        $this->assertSame(19666, $oddAllocation['lines'][0]['allocated_price']);
        $this->assertSame(19666, $oddAllocation['lines'][1]['allocated_price']);
        $this->assertSame(19668, $oddAllocation['lines'][2]['allocated_price']);
        $this->assertSame(59000, array_sum(array_column($oddAllocation['lines'], 'allocated_price')));
        $this->assertSame(31000, array_sum(array_column($oddAllocation['lines'], 'discount_allocated')));
    }

    public function test_d04_06_choice_groups_enforce_min_max_allowed_options_and_availability_on_server(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = $this->makeCategory();
        $cakeId = $this->makeProduct('Tiramisu', 45000, $catId, 'PASTRY');
        $tea1 = $this->makeProduct('Trà vải', 40000, $catId, 'COLD_BAR');
        $tea2 = $this->makeProduct('Matcha Latte', 50000, $catId, 'COLD_BAR');
        $soldOutTea = $this->makeProduct('Trà sen', 45000, $catId, 'COLD_BAR', false);
        $unlistedDrink = $this->makeProduct('Nước suối', 15000, $catId, 'COLD_BAR');

        $comboId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-CHOICE',
                'name' => 'Combo Tự Chọn Đồ Uống',
                'price' => 75000,
                'channels' => ['pos', 'web'],
                'items' => [
                    ['product_id' => $cakeId, 'quantity' => 1],
                ],
                'choice_groups' => [
                    [
                        'code' => 'DRINK',
                        'name' => 'Chọn nước uống',
                        'min_select' => 1,
                        'max_select' => 2,
                        'options' => [
                            ['product_id' => $tea1, 'product_size_id' => null, 'extra_price' => 0],
                            ['product_id' => $tea2, 'product_size_id' => null, 'extra_price' => 5000],
                            ['product_id' => $soldOutTea, 'product_size_id' => null, 'extra_price' => 0],
                        ],
                    ],
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        // Thiếu lựa chọn (< min_select = 1) -> 422
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/validate-selection', [
                'channel' => 'pos',
                'selections' => [],
            ])
            ->assertStatus(422);

        // Vượt quá max_select = 2 -> 422
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/validate-selection', [
                'channel' => 'pos',
                'selections' => [
                    'DRINK' => [$tea1, $tea2, $tea1],
                ],
            ])
            ->assertStatus(422);

        // Món không thuộc danh sách nhóm -> 422
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/validate-selection', [
                'channel' => 'pos',
                'selections' => [
                    'DRINK' => [$unlistedDrink],
                ],
            ])
            ->assertStatus(422);

        // Món thuộc nhóm nhưng đang hết hàng -> 422
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/validate-selection', [
                'channel' => 'pos',
                'selections' => [
                    'DRINK' => [$soldOutTea],
                ],
            ])
            ->assertStatus(422);

        // Chọn hợp lệ (Matcha Latte phụ thu 5000 -> tổng combo 80.000)
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$comboId.'/validate-selection', [
                'channel' => 'pos',
                'selections' => [
                    'DRINK' => [['product_id' => $tea2]],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('combo_total', 80000)
            ->assertJsonCount(2, 'kds_tickets')
            ->assertJsonPath('kds_tickets.1.station_code', 'COLD_BAR')
            ->assertJsonPath('kds_tickets.1.source', 'choice');
    }

    public function test_d04_07_to_d04_09_schedule_channels_bom_stock_and_website_pos_catalogs(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = $this->makeCategory();
        $espressoId = $this->makeProduct('Espresso', 30000, $catId, 'HOT_BAR');
        $croissantId = $this->makeProduct('Bánh mì bơ', 35000, $catId, 'PASTRY');

        $beanId = $this->makeIngredient('Cà phê hạt', 'g', 100000, 0, 1000); // 100g
        DB::table('product_recipes')->insert([
            'product_id' => $espressoId,
            'ingredient_id' => $beanId,
            'quantity_milli' => 18000, // 18g / ly
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Combo hợp lệ cả web & pos
        $validComboId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-LIVE',
                'name' => 'Combo Đang Mở',
                'price' => 55000,
                'active' => true,
                'starts_at' => now()->subHour()->toDateTimeString(),
                'ends_at' => now()->addHour()->toDateTimeString(),
                'channels' => ['web', 'pos'],
                'items' => [
                    ['product_id' => $espressoId, 'quantity' => 1],
                    ['product_id' => $croissantId, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        // 2. Combo chỉ bán POS (không lên Website)
        $posOnlyId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-POS-ONLY',
                'name' => 'Combo Chỉ Tại Quầy',
                'price' => 52000,
                'active' => true,
                'channels' => ['pos'],
                'items' => [['product_id' => $croissantId, 'quantity' => 2]],
            ])
            ->assertCreated()
            ->json('data.id');

        // 3. Combo đã hết hạn (ends_at quá khứ)
        $expiredId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-EXPIRED',
                'name' => 'Combo Hết Hạn',
                'price' => 45000,
                'active' => true,
                'starts_at' => now()->subDays(2)->toDateTimeString(),
                'ends_at' => now()->subMinute()->toDateTimeString(),
                'channels' => ['web', 'pos'],
                'items' => [['product_id' => $croissantId, 'quantity' => 1]],
            ])
            ->assertCreated()
            ->json('data.id');

        $webRes = $this->actingAs($owner)->getJson('/mgmt/d04/catalog/website')->assertOk();
        $webIds = array_column($webRes->json('data'), 'id');
        $this->assertContains($validComboId, $webIds);
        $this->assertNotContains($posOnlyId, $webIds);
        $this->assertNotContains($expiredId, $webIds);

        $posRes = $this->actingAs($owner)->getJson('/mgmt/d04/catalog/pos')->assertOk();
        $posIds = array_column($posRes->json('data'), 'id');
        $this->assertContains($validComboId, $posIds);
        $this->assertContains($posOnlyId, $posIds);
        $this->assertNotContains($expiredId, $posIds);

        // Hết hạn bị từ chối 422 khi validate bán
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$expiredId.'/validate-selection', ['channel' => 'pos'])
            ->assertStatus(422);

        // Kênh không hợp lệ (đặt CB-POS-ONLY trên web) -> 422
        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$posOnlyId.'/validate-selection', ['channel' => 'web'])
            ->assertStatus(422);

        // Giảm tồn kho khả dụng (stock_milli - reserved_milli = 10g < 18g cần) -> CB-LIVE biến mất khỏi cả Website & POS và bị 422
        DB::table('ingredients')->where('id', $beanId)->update([
            'stock_milli' => 30000,
            'reserved_milli' => 20000,
        ]);

        $webAfterShortage = $this->actingAs($owner)->getJson('/mgmt/d04/catalog/website')->assertOk();
        $this->assertNotContains($validComboId, array_column($webAfterShortage->json('data'), 'id'));

        $posAfterShortage = $this->actingAs($owner)->getJson('/mgmt/d04/catalog/pos')->assertOk();
        $this->assertNotContains($validComboId, array_column($posAfterShortage->json('data'), 'id'));

        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$validComboId.'/validate-selection', ['channel' => 'web'])
            ->assertStatus(422);

        // Khôi phục tồn kho đủ nhưng tắt cờ available của Croissant -> vẫn bị chặn 422 và ẩn khỏi catalog
        DB::table('ingredients')->where('id', $beanId)->update(['stock_milli' => 100000, 'reserved_milli' => 0]);
        DB::table('products')->where('id', $croissantId)->update(['available' => false]);

        $webAfterSoldOut = $this->actingAs($owner)->getJson('/mgmt/d04/catalog/website')->assertOk();
        $this->assertNotContains($validComboId, array_column($webAfterSoldOut->json('data'), 'id'));

        $this->actingAs($owner)
            ->postJson('/mgmt/d04/'.$validComboId.'/validate-selection', ['channel' => 'pos'])
            ->assertStatus(422);
    }

    public function test_d04_11_and_d04_12_combo_cost_stats_and_strict_rbac_403(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $manager = $this->makeStaff('manager');
        $warehouse = $this->makeStaff('warehouse');
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');
        $barista = $this->makeStaff('barista');
        $marketing = $this->makeStaff('marketing');

        $catId = $this->makeCategory();
        $coffeeId = $this->makeProduct('Latte', 45000, $catId, 'HOT_BAR');
        $cakeId = $this->makeProduct('Brownie', 40000, $catId, 'PASTRY');

        $milkId = $this->makeIngredient('Sữa tươi', 'ml', 500000, 0, 50); // 50đ/ml
        $flourId = $this->makeIngredient('Bột cacao', 'g', 500000, 0, 200); // 200đ/g

        // Latte: 200ml sữa -> 10.000đ; Brownie: 50g bột -> 10.000đ => Tổng giá vốn combo = 20.000đ
        DB::table('product_recipes')->insert([
            ['product_id' => $coffeeId, 'ingredient_id' => $milkId, 'quantity_milli' => 200000, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $cakeId, 'ingredient_id' => $flourId, 'quantity_milli' => 50000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $comboId = (int) $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'code' => 'CB-LATTE',
                'name' => 'Combo Latte Brownie',
                'price' => 65000,
                'active' => true,
                'channels' => ['pos', 'web'],
                'items' => [
                    ['product_id' => $coffeeId, 'quantity' => 1],
                    ['product_id' => $cakeId, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        // Ghi nhận 2 gói combo đã bán trong đơn hàng thực tế
        $orderId = (int) DB::table('orders')->insertGetId([
            'channel' => 'pos',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(32),
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            [
                'order_batch_id' => $batchId,
                'product_id' => $coffeeId,
                'name_snapshot' => 'Latte',
                'unit_price' => 45000,
                'quantity' => 2,
                'line_total' => 90000,
                'discount_allocated' => 21176,
                'cogs_amount' => 20000,
                'note' => 'COMBO:CB-LATTE#v1',
                'status' => 'served',
                'station_code' => 'HOT_BAR',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'order_batch_id' => $batchId,
                'product_id' => $cakeId,
                'name_snapshot' => 'Brownie',
                'unit_price' => 40000,
                'quantity' => 2,
                'line_total' => 80000,
                'discount_allocated' => 18824,
                'cogs_amount' => 20000,
                'note' => 'COMBO:CB-LATTE#v1',
                'status' => 'served',
                'station_code' => 'PASTRY',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 1. Owner & Accountant xem được /cost và giá vốn trong index/stats
        foreach ([$owner, $accountant] as $costUser) {
            $this->actingAs($costUser)
                ->getJson('/mgmt/d04/'.$comboId.'/cost')
                ->assertOk()
                ->assertJsonPath('estimated_cost', 20000)
                ->assertJsonPath('estimated_gross_profit', 45000);

            $this->actingAs($costUser)
                ->getJson('/mgmt/d04/stats')
                ->assertOk()
                ->assertJsonPath('rows.0.packages_sold', 2)
                ->assertJsonPath('rows.0.allocated_revenue', 130000)
                ->assertJsonPath('rows.0.cogs_total', 40000)
                ->assertJsonPath('rows.0.gross_profit', 90000);

            $this->actingAs($costUser)
                ->get('/mgmt/d04')
                ->assertOk()
                ->assertSee('Giá vốn ước tính');
        }

        // 2. Manager & Warehouse bị CHẶN 403 ở /cost và KHÔNG thấy giá vốn ở index/edit/stats
        foreach ([$manager, $warehouse, $cashier, $waiter, $barista, $marketing] as $nonCostUser) {
            $this->actingAs($nonCostUser)
                ->getJson('/mgmt/d04/'.$comboId.'/cost')
                ->assertForbidden();
        }

        foreach ([$manager, $warehouse] as $nonCostViewer) {
            $this->actingAs($nonCostViewer)
                ->get('/mgmt/d04')
                ->assertOk()
                ->assertDontSee('Giá vốn ước tính');

            $statsJson = $this->actingAs($nonCostViewer)
                ->getJson('/mgmt/d04/stats')
                ->assertOk()
                ->assertJsonPath('rows.0.packages_sold', 2)
                ->assertJsonPath('rows.0.allocated_revenue', 130000)
                ->json();

            $this->assertArrayNotHasKey('cogs_total', $statsJson['rows'][0]);
            $this->assertArrayNotHasKey('gross_profit', $statsJson['rows'][0]);
            $this->assertArrayNotHasKey('cogs_total', $statsJson['summary']);
        }

        // Manager sửa được combo nhưng KHÔNG thấy block Giá vốn & Lợi nhuận
        $this->actingAs($manager)
            ->get('/mgmt/d04/'.$comboId.'/edit')
            ->assertOk()
            ->assertDontSee('Giá vốn & Lợi nhuận Combo')
            ->assertDontSee('Giá vốn ước tính');

        // 3. Các vai trò không có quyền catalog.edit bị 403 trên mọi route ghi/validate
        foreach ([$accountant, $warehouse, $cashier, $waiter, $barista, $marketing] as $readOnlyOrBlocked) {
            $this->actingAs($readOnlyOrBlocked)->get('/mgmt/d04/create')->assertForbidden();
            $this->actingAs($readOnlyOrBlocked)->get('/mgmt/d04/'.$comboId.'/edit')->assertForbidden();
            $this->actingAs($readOnlyOrBlocked)->postJson('/mgmt/d04', [
                'name' => 'Hack',
                'price' => 10000,
                'items' => [['product_id' => $coffeeId, 'quantity' => 1]],
            ])->assertForbidden();
            $this->actingAs($readOnlyOrBlocked)->postJson('/mgmt/d04/'.$comboId, [
                'name' => 'Hack',
                'price' => 10000,
                'items' => [['product_id' => $coffeeId, 'quantity' => 1]],
            ])->assertForbidden();
            $this->actingAs($readOnlyOrBlocked)->postJson('/mgmt/d04/'.$comboId.'/toggle-active')->assertForbidden();
            $this->actingAs($readOnlyOrBlocked)->postJson('/mgmt/d04/'.$comboId.'/delete')->assertForbidden();
            $this->actingAs($readOnlyOrBlocked)->postJson('/mgmt/d04/'.$comboId.'/validate-selection')->assertForbidden();
        }

        // 4. Marketing không có quyền catalog.view -> 403 trên cả index, catalog, stats
        $this->actingAs($marketing)->get('/mgmt/d04')->assertForbidden();
        $this->actingAs($marketing)->get('/mgmt/d04/stats')->assertForbidden();
        $this->actingAs($marketing)->getJson('/mgmt/d04/catalog/website')->assertForbidden();
        $this->actingAs($marketing)->getJson('/mgmt/d04/catalog/pos')->assertForbidden();

        // 5. Cashier, Waiter, Barista có catalog.view -> xem được catalog/pos và catalog/website
        foreach ([$cashier, $waiter, $barista] as $opsRole) {
            $this->actingAs($opsRole)->getJson('/mgmt/d04/catalog/pos')->assertOk();
            $this->actingAs($opsRole)->getJson('/mgmt/d04/catalog/website')->assertOk();
        }
    }
}
