<?php

namespace Tests\Feature\D01;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CategoryManagementTest extends TestCase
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

    public function test_d01_01_create_category_with_code_slug_sort_order_and_idempotency(): void
    {
        $owner = $this->makeStaff('owner');
        $requestKey = (string) Str::uuid();

        $payload = [
            'name' => 'Cà phê đặc sản',
            'code' => 'cf-special',
            'slug' => 'ca-phe-dac-san',
            'sort_order' => 5,
            'icon' => '☕',
            'description' => 'Các dòng cà phê rang xay thủ công',
            'request_key' => $requestKey,
        ];

        $this->actingAs($owner)
            ->postJson('/mgmt/d01', $payload)
            ->assertCreated()
            ->assertJsonPath('data.code', 'CF-SPECIAL')
            ->assertJsonPath('data.slug', 'ca-phe-dac-san')
            ->assertJsonPath('data.sort_order', 5);

        // Lặp lại cùng request_key + cùng payload -> không tạo bản ghi thứ 2.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01', $payload)
            ->assertCreated();

        $this->assertSame(1, DB::table('categories')->where('code', 'CF-SPECIAL')->count());

        // Cùng request_key nhưng khác payload -> 409 Conflict.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01', array_merge($payload, ['name' => 'Trà đặc sản']))
            ->assertStatus(409);

        // Trùng mã / slug / tên -> 422.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01', [
                'name' => 'Cà phê mới',
                'code' => 'CF-SPECIAL',
                'slug' => 'ca-phe-moi',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'category.created',
            'subject_type' => 'category',
        ]);
    }

    public function test_d01_02_update_category_syncs_product_label_and_preserves_product_fk(): void
    {
        $manager = $this->makeStaff('manager');

        $catId = DB::table('categories')->insertGetId([
            'name' => 'Trà trái cây',
            'code' => 'TEA-FRUIT',
            'slug' => 'tra-trai-cay',
            'sort_order' => 1,
            'active' => true,
            'is_featured' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('products')->insertGetId([
            'name' => 'Trà đào cam sả',
            'category_id' => $catId,
            'category' => 'Trà trái cây',
            'price' => 45000,
            'available' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager)
            ->postJson('/mgmt/d01/'.$catId, [
                'name' => 'Trà hoa quả tươi',
                'code' => 'TEA-FRESH',
                'slug' => 'tra-hoa-qua-tuoi',
                'description' => 'Trà ủ lạnh kết hợp trái cây tươi',
                'sort_order' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Trà hoa quả tươi');

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'category_id' => $catId,
            'category' => 'Trà hoa quả tươi',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'category.updated',
            'subject_type' => 'category',
            'subject_id' => $catId,
        ]);
    }

    public function test_d01_03_delete_category_blocks_referenced_products_or_children_and_deletes_unused(): void
    {
        $owner = $this->makeStaff('owner');

        $parentId = DB::table('categories')->insertGetId([
            'name' => 'Đồ uống nóng',
            'code' => 'HOT',
            'slug' => 'do-uong-nong',
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $childId = DB::table('categories')->insertGetId([
            'name' => 'Cà phê nóng',
            'code' => 'HOT-CF',
            'slug' => 'ca-phe-nong',
            'parent_id' => $parentId,
            'sort_order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('products')->insertGetId([
            'name' => 'Espresso Nóng',
            'category_id' => $childId,
            'category' => 'Cà phê nóng',
            'price' => 35000,
            'available' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Chặn xóa khi còn sản phẩm tham chiếu.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$childId.'/delete')
            ->assertStatus(409);

        // Chặn xóa khi còn danh mục con.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$parentId.'/delete')
            ->assertStatus(409);

        // Gỡ sản phẩm khỏi danh mục con -> xóa được danh mục con, sau đó xóa được danh mục cha.
        DB::table('products')->where('id', $productId)->delete();

        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$childId.'/delete')
            ->assertOk();
        $this->assertDatabaseMissing('categories', ['id' => $childId]);

        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$parentId.'/delete')
            ->assertOk();
        $this->assertDatabaseMissing('categories', ['id' => $parentId]);

        // Audit log không bị xóa.
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'category.deleted',
            'subject_type' => 'category',
            'subject_id' => $childId,
        ]);
    }

    public function test_d01_04_toggle_category_visibility(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = DB::table('categories')->insertGetId([
            'name' => 'Sinh tố',
            'code' => 'SMOOTHIE',
            'slug' => 'sinh-to',
            'active' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$catId.'/toggle-active')
            ->assertOk()
            ->assertJsonPath('data.active', false);

        $this->assertDatabaseHas('categories', ['id' => $catId, 'active' => false]);

        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$catId.'/toggle-active')
            ->assertOk()
            ->assertJsonPath('data.active', true);
    }

    public function test_d01_05_parent_child_hierarchy_blocks_self_and_circular_loops(): void
    {
        $owner = $this->makeStaff('owner');

        $aId = DB::table('categories')->insertGetId([
            'name' => 'Cấp A', 'code' => 'A', 'slug' => 'cap-a', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $bId = DB::table('categories')->insertGetId([
            'name' => 'Cấp B', 'code' => 'B', 'slug' => 'cap-b', 'parent_id' => $aId, 'sort_order' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $cId = DB::table('categories')->insertGetId([
            'name' => 'Cấp C', 'code' => 'C', 'slug' => 'cap-c', 'parent_id' => $bId, 'sort_order' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Chặn tự làm cha chính mình.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$aId.'/parent', ['parent_id' => $aId])
            ->assertStatus(422);

        // Chặn vòng lặp gián tiếp A -> B -> C -> A (gán C làm cha của A).
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$aId.'/parent', ['parent_id' => $cId])
            ->assertStatus(422);

        // Chặn vòng lặp qua endpoint update chính.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$aId, ['name' => 'Cấp A', 'parent_id' => $bId])
            ->assertStatus(422);

        // Gỡ cha hợp lệ.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$cId.'/parent', ['parent_id' => null])
            ->assertOk()
            ->assertJsonPath('data.parent_id', null);
    }

    public function test_d01_06_upload_replace_and_remove_category_image_with_alt_text(): void
    {
        Storage::fake('public');
        $owner = $this->makeStaff('owner');

        $firstImage = new UploadedFile(public_path('menu-images/thumbs/p21.jpg'), 'coffee.jpg', 'image/jpeg', null, true);
        $this->actingAs($owner)
            ->post('/mgmt/d01', [
                'name' => 'Cà phê Phin',
                'image' => $firstImage,
                'image_alt' => 'Ly cà phê phin truyền thống',
            ])
            ->assertRedirect('/mgmt/d01');

        $cat = DB::table('categories')->where('name', 'Cà phê Phin')->first();
        $this->assertNotNull($cat);
        $this->assertSame('Ly cà phê phin truyền thống', $cat->image_alt);
        $this->assertStringStartsWith('storage/categories/', (string) $cat->image_path);
        $firstRelative = substr((string) $cat->image_path, strlen('storage/'));
        Storage::disk('public')->assertExists($firstRelative);

        // Thay ảnh mới -> xóa ảnh cũ.
        $secondImage = new UploadedFile(public_path('menu-images/thumbs/p22.jpg'), 'coffee-2.jpg', 'image/jpeg', null, true);
        $this->actingAs($owner)
            ->post('/mgmt/d01/'.$cat->id, [
                'name' => 'Cà phê Phin',
                'image' => $secondImage,
                'image_alt' => 'Cà phê phin đá',
            ])
            ->assertRedirect('/mgmt/d01');

        $updated = DB::table('categories')->find($cat->id);
        Storage::disk('public')->assertMissing($firstRelative);
        Storage::disk('public')->assertExists(substr((string) $updated->image_path, strlen('storage/')));

        // Xóa ảnh.
        $this->actingAs($owner)
            ->post('/mgmt/d01/'.$cat->id, [
                'name' => 'Cà phê Phin',
                'remove_image' => '1',
            ])
            ->assertRedirect('/mgmt/d01');

        $cleared = DB::table('categories')->find($cat->id);
        $this->assertNull($cleared->image_path);
        Storage::disk('public')->assertMissing(substr((string) $updated->image_path, strlen('storage/')));
    }

    public function test_d01_07_reorder_categories_without_conflict_and_rejects_duplicate_orders(): void
    {
        $owner = $this->makeStaff('owner');

        $id1 = DB::table('categories')->insertGetId(['name' => 'Mục 1', 'code' => 'M1', 'slug' => 'muc-1', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $id2 = DB::table('categories')->insertGetId(['name' => 'Mục 2', 'code' => 'M2', 'slug' => 'muc-2', 'sort_order' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $id3 = DB::table('categories')->insertGetId(['name' => 'Mục 3', 'code' => 'M3', 'slug' => 'muc-3', 'sort_order' => 3, 'created_at' => now(), 'updated_at' => now()]);

        // Chặn trùng số thứ tự.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/reorder', [
                'orders' => [$id1 => 1, $id2 => 1, $id3 => 2],
            ])
            ->assertStatus(422);

        // Sắp xếp hợp lệ -> lưu thành dãy không xung đột 1, 2, 3.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/reorder', [
                'orders' => [$id3 => 10, $id1 => 20, $id2 => 30],
            ])
            ->assertOk();

        $this->assertSame(1, (int) DB::table('categories')->where('id', $id3)->value('sort_order'));
        $this->assertSame(2, (int) DB::table('categories')->where('id', $id1)->value('sort_order'));
        $this->assertSame(3, (int) DB::table('categories')->where('id', $id2)->value('sort_order'));
    }

    public function test_d01_07_create_and_update_shift_existing_sort_orders_without_collision(): void
    {
        $owner = $this->makeStaff('owner');

        $id1 = DB::table('categories')->insertGetId(['name' => 'Vị trí 1', 'code' => 'V1', 'slug' => 'vi-tri-1', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $id2 = DB::table('categories')->insertGetId(['name' => 'Vị trí 2', 'code' => 'V2', 'slug' => 'vi-tri-2', 'sort_order' => 2, 'created_at' => now(), 'updated_at' => now()]);

        // Tạo mới chèn vào vị trí 1 -> đẩy V1->2, V2->3.
        $this->actingAs($owner)
            ->post('/mgmt/d01', [
                'name' => 'Chèn đầu',
                'sort_order' => 1,
            ])
            ->assertRedirect('/mgmt/d01');

        $insertedId = (int) DB::table('categories')->where('name', 'Chèn đầu')->value('id');
        $this->assertSame(1, (int) DB::table('categories')->where('id', $insertedId)->value('sort_order'));
        $this->assertSame(2, (int) DB::table('categories')->where('id', $id1)->value('sort_order'));
        $this->assertSame(3, (int) DB::table('categories')->where('id', $id2)->value('sort_order'));

        // Cập nhật danh mục cuối ($id2) lên vị trí 2 -> đẩy $id1 thành 3, không trùng thứ tự.
        $this->actingAs($owner)
            ->post('/mgmt/d01/'.$id2, [
                'name' => 'Vị trí 2',
                'sort_order' => 2,
            ])
            ->assertRedirect('/mgmt/d01');

        $orders = DB::table('categories')->orderBy('sort_order')->pluck('sort_order', 'id')->all();
        $this->assertSame(1, (int) $orders[$insertedId]);
        $this->assertSame(2, (int) $orders[$id2]);
        $this->assertSame(3, (int) $orders[$id1]);
        $this->assertCount(count(array_unique(array_values($orders))), $orders);
    }

    public function test_d01_08_toggle_featured_category(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = DB::table('categories')->insertGetId([
            'name' => 'Bánh ngọt', 'code' => 'CAKE', 'slug' => 'banh-ngot', 'is_featured' => false, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$catId.'/toggle-featured')
            ->assertOk()
            ->assertJsonPath('data.is_featured', true);

        $this->assertDatabaseHas('categories', ['id' => $catId, 'is_featured' => true]);
    }

    public function test_d01_09_search_and_filter_categories(): void
    {
        $owner = $this->makeStaff('owner');

        // Trống dữ liệu -> hiển thị thông báo chưa có dữ liệu.
        $this->actingAs($owner)
            ->get('/mgmt/d01')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu danh mục');

        DB::table('categories')->insert([
            [
                'name' => 'Cà phê Máy',
                'code' => 'ESPRESSO',
                'slug' => 'ca-phe-may',
                'active' => true,
                'is_featured' => true,
                'channels' => json_encode(['pos', 'web']),
                'sort_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Trà Sữa',
                'code' => 'MILKTEA',
                'slug' => 'tra-sua',
                'active' => false,
                'is_featured' => false,
                'channels' => json_encode(['delivery']),
                'sort_order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->actingAs($owner)
            ->get('/mgmt/d01?q=ESPRESSO&status=active&featured=1&channel=web')
            ->assertOk()
            ->assertSee('Tìm thấy 1 / 2 danh mục')
            ->assertSee('Cà phê Máy');

        $this->actingAs($owner)
            ->getJson('/mgmt/d01?q=ESPRESSO&status=active&featured=1&channel=web')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'ESPRESSO');

        $this->actingAs($owner)
            ->getJson('/mgmt/d01?status=inactive&channel=delivery')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'MILKTEA');
    }

    public function test_d01_10_configure_category_sales_channels(): void
    {
        $manager = $this->makeStaff('manager');
        $catId = DB::table('categories')->insertGetId([
            'name' => 'Đồ ăn vặt', 'code' => 'SNACK', 'slug' => 'do-an-vat', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager)
            ->postJson('/mgmt/d01/'.$catId.'/channels', [
                'channels' => ['pos', 'dine_in', 'web'],
            ])
            ->assertOk()
            ->assertJsonPath('data.channels_list', ['pos', 'dine_in', 'web']);

        // Kênh không hợp lệ -> 422.
        $this->actingAs($manager)
            ->postJson('/mgmt/d01/'.$catId.'/channels', [
                'channels' => ['invalid_channel'],
            ])
            ->assertStatus(422);
    }

    public function test_d01_validation_messages_are_vietnamese(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)
            ->postJson('/mgmt/d01', [
                'name' => str_repeat('A', 81),
                'sort_order' => -1,
                'image_alt' => str_repeat('x', 161),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Tên danh mục không được vượt quá 80 ký tự.')
            ->assertJsonPath('errors.sort_order.0', 'Thứ tự hiển thị không được nhỏ hơn 0.')
            ->assertJsonPath('errors.image_alt.0', 'Mô tả ảnh (alt text) không được vượt quá 160 ký tự.');

        $this->assertSame(0, DB::table('categories')->count());
    }

    public function test_d01_03_delete_blocked_by_legacy_product_label_and_hide_keeps_products(): void
    {
        $owner = $this->makeStaff('owner');
        $catId = DB::table('categories')->insertGetId([
            'name' => 'Bánh mì', 'code' => 'BREAD', 'slug' => 'banh-mi', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Bánh mì que',
            'category' => 'Bánh mì',
            'price' => 15000,
            'available' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Sản phẩm cũ chỉ tham chiếu bằng nhãn tên vẫn chặn xóa.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$catId.'/delete')
            ->assertStatus(409);

        // Ẩn danh mục: không xóa danh mục hay sản phẩm, vẫn ghi audit.
        $this->actingAs($owner)
            ->postJson('/mgmt/d01/'.$catId.'/toggle-active', ['active' => false])
            ->assertOk()
            ->assertJsonPath('data.active', false);

        $this->assertDatabaseHas('categories', ['id' => $catId, 'active' => false]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'category' => 'Bánh mì']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'category.visibility_changed', 'subject_id' => $catId]);
    }

    public function test_d01_edit_page_renders_and_missing_category_returns_404(): void
    {
        $manager = $this->makeStaff('manager');
        $catId = DB::table('categories')->insertGetId([
            'name' => 'Trà nóng', 'code' => 'HOT-TEA', 'slug' => 'tra-nong', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager)
            ->get('/mgmt/d01/'.$catId.'/edit')
            ->assertOk()
            ->assertSee('Chỉnh sửa danh mục: Trà nóng')
            ->assertSee(route('d01.update', $catId), false);

        $this->actingAs($manager)->get('/mgmt/d01/999999/edit')->assertNotFound();
        $this->actingAs($manager)->postJson('/mgmt/d01/999999/toggle-active')->assertNotFound();
    }

    public function test_a_name_with_a_symbol_is_shown_as_typed_and_never_as_code(): void
    {
        $id = DB::table('categories')->insertGetId(['name' => 'Matcha & <b>Chocolate</b>', 'code' => 'MATCHA', 'slug' => 'matcha', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->makeStaff('owner'))->get('/mgmt/d01/'.$id.'/edit')->assertOk()
            ->assertSee('<h1 class="page-title">Chỉnh sửa danh mục: Matcha &amp; &lt;b&gt;Chocolate&lt;/b&gt;</h1>', false);
    }

    public function test_d01_rbac_server_side_allows_owner_and_manager_and_blocks_barista_waiter_accountant(): void
    {
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $barista = $this->makeStaff('barista');
        $waiter = $this->makeStaff('waiter');
        $accountant = $this->makeStaff('accountant');

        $catId = DB::table('categories')->insertGetId([
            'name' => 'Nước ép', 'code' => 'JUICE', 'slug' => 'nuoc-ep', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Owner & Manager được vào trang chỉnh sửa và tạo mới.
        $this->actingAs($owner)->get('/mgmt/d01')->assertOk();
        $this->actingAs($manager)->get('/mgmt/d01/'.$catId.'/edit')->assertOk();

        // Accountant không có quyền catalog.view -> 403 ngay từ trang index.
        $this->actingAs($accountant)->get('/mgmt/d01')->assertStatus(403);

        // Barista & Waiter chỉ có catalog.view (xem được danh sách), không có quyền sửa/tạo/xóa -> 403.
        foreach ([$barista, $waiter] as $staff) {
            $this->actingAs($staff)->get('/mgmt/d01')->assertOk();
            $this->actingAs($staff)->get('/mgmt/d01/'.$catId.'/edit')->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01', ['name' => 'Món lạ'])->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/'.$catId, ['name' => 'Đổi tên'])->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/'.$catId.'/delete')->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/'.$catId.'/toggle-active')->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/'.$catId.'/toggle-featured')->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/'.$catId.'/channels', ['channels' => ['pos']])->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/'.$catId.'/parent', ['parent_id' => null])->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d01/reorder', ['ordered_ids' => [$catId]])->assertStatus(403);
        }
    }
}
