<?php

namespace Tests\Feature\D04;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D04ChoiceGroupsUiTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        return User::factory()->create([
            'role' => 'owner',
            'active' => true,
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function makeProduct(string $name, int $price): int
    {
        $categoryId = (int) DB::table('categories')->insertGetId([
            'name' => 'Danh mục '.$name,
            'code' => 'CAT-'.Str::upper(Str::random(5)),
            'slug' => 'cat-'.Str::lower(Str::random(6)),
            'sort_order' => 1,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('products')->insertGetId([
            'sku' => 'SP-'.Str::upper(Str::random(6)),
            'name' => $name,
            'category_id' => $categoryId,
            'category' => 'Thực đơn',
            'price' => $price,
            'available' => true,
            'station_code' => 'HOT_BAR',
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSize(int $productId, string $name, int $price): int
    {
        return (int) DB::table('product_sizes')->insertGetId([
            'product_id' => $productId,
            'name' => $name,
            'price' => $price,
            'available' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_create_and_edit_forms_render_visual_choice_groups_ui_without_raw_json_textarea(): void
    {
        $owner = $this->makeOwner();
        $coffee = $this->makeProduct('Cà phê đen', 25000);
        $tea = $this->makeProduct('Trà đào', 35000);
        $sizeL = $this->makeSize($tea, 'L', 45000);

        $this->actingAs($owner)
            ->get(route('d04.create'))
            ->assertOk()
            ->assertSee('id="d04-add-choice-group-btn"', false)
            ->assertSee('id="d04-choice-group-template"', false)
            ->assertDontSee('name="choice_groups_json"', false);

        // Create via web form with fixed item + structured choice group
        $this->actingAs($owner)
            ->post(route('d04.store'), [
                'form_submitted' => '1',
                'channels_present' => '1',
                'request_key' => (string) Str::uuid(),
                'name' => 'Combo Chọn Đồ Uống',
                'price' => 55000,
                'active' => '1',
                'channels' => ['pos', 'web'],
                'items' => [
                    ['product_id' => $coffee, 'product_size_id' => '', 'quantity' => 1],
                ],
                'choice_groups' => [
                    [
                        'name' => 'Chọn đồ uống',
                        'code' => 'DRINK',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_id' => $tea, 'product_size_id' => $sizeL, 'extra_price' => 5000],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $comboId = (int) DB::table('combo_deals')->where('name', 'Combo Chọn Đồ Uống')->value('id');
        $this->assertGreaterThan(0, $comboId);

        $this->actingAs($owner)
            ->get(route('d04.edit', $comboId))
            ->assertOk()
            ->assertSee('name="choice_groups[0][name]"', false)
            ->assertSee('value="Chọn đồ uống"', false)
            ->assertSee('name="choice_groups[0][options][0][extra_price]"', false)
            ->assertSee('value="5000"', false)
            ->assertDontSee('name="choice_groups_json"', false);
    }

    public function test_choice_groups_only_combo_ignores_blank_fixed_row_updates_version_and_clears_groups(): void
    {
        $owner = $this->makeOwner();
        $coffee = $this->makeProduct('Americano', 30000);
        $tea = $this->makeProduct('Trà vải', 35000);

        $this->actingAs($owner)
            ->post(route('d04.store'), [
                'form_submitted' => '1',
                'channels_present' => '1',
                'request_key' => (string) Str::uuid(),
                'name' => 'Combo Tự Chọn 100%',
                'price' => 50000,
                'active' => '1',
                'channels' => ['pos'],
                'items' => [
                    ['product_id' => '', 'product_size_id' => '', 'quantity' => 1],
                ],
                'choice_groups' => [
                    [
                        'name' => 'Chọn nước',
                        'code' => '',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_id' => $coffee, 'product_size_id' => '', 'extra_price' => 0],
                            ['product_id' => $tea, 'product_size_id' => '', 'extra_price' => 5000],
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $combo = DB::table('combo_deals')->where('name', 'Combo Tự Chọn 100%')->first();
        $this->assertNotNull($combo);
        $this->assertSame(1, (int) $combo->version);
        $this->assertNotNull($combo->choice_groups);

        // Update choice group extra_price -> version increments to 2
        $this->actingAs($owner)
            ->post(route('d04.update', $combo->id), [
                'form_submitted' => '1',
                'channels_present' => '1',
                'name' => 'Combo Tự Chọn 100%',
                'price' => 50000,
                'active' => '1',
                'channels' => ['pos'],
                'choice_groups' => [
                    [
                        'name' => 'Chọn nước',
                        'code' => 'GRP_1',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_id' => $coffee, 'product_size_id' => '', 'extra_price' => 0],
                            ['product_id' => $tea, 'product_size_id' => '', 'extra_price' => 7000],
                        ],
                    ],
                ],
            ])
            ->assertRedirect(route('d04.edit', $combo->id));
        $this->assertSame(2, (int) DB::table('combo_deals')->where('id', $combo->id)->value('version'));

        // Switch to fixed item and omit choice_groups -> clears all choice groups & increments version to 3
        $this->actingAs($owner)
            ->post(route('d04.update', $combo->id), [
                'form_submitted' => '1',
                'channels_present' => '1',
                'name' => 'Combo Tự Chọn 100%',
                'price' => 50000,
                'active' => '1',
                'channels' => ['pos'],
                'items' => [
                    ['product_id' => $coffee, 'product_size_id' => '', 'quantity' => 1],
                ],
            ])
            ->assertRedirect(route('d04.edit', $combo->id));

        $updated = DB::table('combo_deals')->where('id', $combo->id)->first();
        $this->assertSame(3, (int) $updated->version);
        $this->assertNull($updated->choice_groups);
    }

    public function test_float_extra_price_is_rejected_and_legacy_json_api_remains_supported(): void
    {
        $owner = $this->makeOwner();
        $coffee = $this->makeProduct('Latte', 40000);
        $tea = $this->makeProduct('Trà xanh', 30000);

        $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'name' => 'Combo Lỗi Tiền',
                'price' => 60000,
                'items' => [['product_id' => $coffee, 'quantity' => 1]],
                'choice_groups' => [
                    [
                        'name' => 'Thêm nước',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_id' => $tea, 'extra_price' => 1000.5],
                        ],
                    ],
                ],
            ])
            ->assertUnprocessable();

        $this->actingAs($owner)
            ->postJson('/mgmt/d04', [
                'name' => 'Combo JSON Cũ',
                'price' => 60000,
                'items' => [['product_id' => $coffee, 'quantity' => 1]],
                'choice_groups_json' => json_encode([
                    [
                        'code' => 'DRINK',
                        'name' => 'Đồ uống kèm',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_id' => $tea, 'product_size_id' => null, 'extra_price' => 2000],
                        ],
                    ],
                ], JSON_UNESCAPED_UNICODE),
            ])
            ->assertCreated()
            ->assertJsonPath('data.choice_groups_list.0.code', 'DRINK')
            ->assertJsonPath('data.choice_groups_list.0.options.0.extra_price', 2000);
    }
}
