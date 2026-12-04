<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MenuPhotosTest extends TestCase
{
    use RefreshDatabase;

    public function test_dishes_without_photos_get_a_matching_sample_photo_and_categories_an_icon(): void
    {
        $now = ['created_at' => now(), 'updated_at' => now()];
        $tea = DB::table('categories')->insertGetId(['name' => 'Trà & trái cây', 'icon' => null, 'sort_order' => 1] + $now);
        $add = fn (string $name, ?string $image = null) => DB::table('products')->insertGetId(['name' => $name, 'category' => 'x', 'category_id' => $tea, 'price' => 30000, 'available' => true, 'image_path' => $image] + $now);
        $bacXiu = $add('Bạc xỉu');
        $peach = $add('Trà đào cam sả');
        $matcha = $add('Matcha latte');
        $kept = $add('Americano', 'storage/products/own.jpg');
        $unknown = $add('Bánh mì');

        $this->artisan('cafe:fill-menu-photos --dry-run')->assertSuccessful();
        $this->assertNull(DB::table('products')->where('id', $bacXiu)->value('image_path'));

        $this->artisan('cafe:fill-menu-photos')->assertSuccessful();
        $this->assertStringContainsString('ca-phe-bac-xiu', DB::table('products')->where('id', $bacXiu)->value('image_path'));
        $this->assertStringContainsString('peach-tea', DB::table('products')->where('id', $peach)->value('image_path'));
        $this->assertStringContainsString('matcha', DB::table('products')->where('id', $matcha)->value('image_path'));
        $this->assertNull(DB::table('products')->where('id', $unknown)->value('image_path'));
        $this->assertSame('🍹', DB::table('categories')->where('id', $tea)->value('icon'));
        foreach ([$bacXiu, $peach, $matcha] as $id) {
            $this->assertFileExists(public_path(DB::table('products')->where('id', $id)->value('image_path')));
        }
        $this->assertSame('storage/products/own.jpg', DB::table('products')->where('id', $kept)->value('image_path'));
    }
}
