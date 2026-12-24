<?php

namespace Database\Seeders;

use App\Support\ProductImage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DemoCafeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['name' => 'Bàn Mẫu 01', 'area' => 'Góc cửa sổ'],
            ['name' => 'Bàn Mẫu 02', 'area' => 'Sân trong'],
        ] as $sample) {
            if (! DB::table('cafe_tables')->where('name', $sample['name'])->whereNull('deleted_at')->exists()) {
                DB::table('cafe_tables')->insert($sample + [
                    'live_name' => $sample['name'], 'qr_token' => Str::random(40),
                    'active' => true, 'is_demo' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $menu = [
            'Cà phê' => [
                'Cà phê phin nóng/đá' => 25000,
                'Cà phê nâu/đen xay' => 25000,
                'Americano' => 30000,
                'Capuchino/latte' => 35000,
                'Frappe coffee (Cà phê Hy Lạp)' => 40000,
                'Cà phê kem muối' => 35000,
                'Cà phê bạc xỉu' => 35000,
                'Cà phê kem trứng' => 40000,
                'Cà phê cốt dừa' => 40000,
            ],
            'Matcha & Chocolate' => [
                'Bột sắn dây hạt chia' => 40000,
                'Matcha latte yến mạch' => 45000,
                'Matcha latte xoài/sữa dừa/đậu đỏ' => 45000,
                'Matcha latte Machiato' => 45000,
                'Matcha coconut' => 45000,
                'Matcha latte coffee' => 45000,
                'Chocolate' => 35000,
                'Bano Chocolate' => 45000,
                'Cacao kem trứng' => 45000,
                'Ca cao kem mặn' => 40000,
            ],
            'Trà' => [
                'Trà gừng mật ong táo đỏ' => 35000,
                'Trà chanh' => 30000,
                'Trà đào/vải hạt chia' => 40000,
                'Trà đào cam sả/cam quế' => 40000,
                'Trà hoa cúc táo đỏ' => 35000,
                'Trà nhài kem cheese/kem cốm' => 45000,
                'Trà nhài kem cheese hạt dẻ cười' => 45000,
                'Trà Ô long Sen vàng kem cheese' => 45000,
            ],
            'Sinh tố & Kem' => [
                'Đậu xanh cốt dừa' => 45000,
                'Sinh tố bơ' => 45000,
                'Sinh tố mãng cầu' => 45000,
                'Sinh tố xoài' => 40000,
                'Kem ly' => 40000,
                'Bơ già dừa non' => 45000,
            ],
            'Sữa' => [
                'Sữa chua lắc (hoa quả)' => 45000,
                'Sữa chua việt quất/dâu tằm/mận' => 45000,
                'Sữa chua đánh đá' => 35000,
                'Sữa chua dẻo' => 35000,
                'Sữa nóng (đá)' => 30000,
                'Sữa chua kiều mạch' => 45000,
                'Sữa chua cốm dẻo' => 45000,
                'Sữa chua kem muối' => 40000,
                'Sữa tươi TCĐĐ kem trứng' => 45000,
                'Sữa yến mạch Oat side (không đường)' => 45000,
            ],
            'Nước ép' => [
                'Nước ép chanh tươi' => 30000,
                'Nước ép chanh dây' => 40000,
                'Nước sấu' => 40000,
                'Nước dưa hấu' => 40000,
                'Nước ép cam (mix cà rốt)' => 40000,
                'Nước dừa (hạt chia)' => 40000,
                'Nước ép lựu đỏ' => 40000,
                'Nước ép ổi' => 40000,
                'Nước ép táo (mix cần tây)' => 45000,
                'Nước ép dứa (mix cà rốt)' => 40000,
            ],
        ];
        $hotOnly = ['Cà phê kem muối', 'Cà phê kem trứng', 'Trà hoa cúc táo đỏ', 'Sữa chua kiều mạch', 'Sữa chua cốm dẻo'];
        $names = collect($menu)->flatMap(fn (array $rows) => array_keys($rows))->all();
        DB::table('products')->where('is_demo', true)->whereNotIn('name', $names)->update(['available' => false, 'updated_at' => now()]);

        $position = 0;
        foreach ($menu as $category => $rows) {
            foreach ($rows as $name => $price) {
                $position++;
                $values = [
                    'category' => $category, 'price' => $price,
                    'description' => in_array($name, $hotOnly, true) ? 'Phục vụ nóng' : null,
                    'available' => true, 'sort_order' => $position, 'updated_at' => now(),
                ];
                $existing = DB::table('products')->where('name', $name)->orderBy('is_demo')->orderBy('id')->first();
                // Món quán đã nhận làm của mình (SampleShopSeeder bỏ nhãn is_demo) hoặc đã xóa khỏi thực đơn thì giữ nguyên, không thêm bản thứ hai.
                if ($existing && (! $existing->is_demo || $existing->discontinued_at !== null)) {
                    continue;
                }
                if ($existing) {
                    DB::table('products')->where('id', $existing->id)->update($values + ['image_path' => $existing->image_path ?? ProductImage::bundledFor($name)]);
                } else {
                    DB::table('products')->insert($values + [
                        'name' => $name, 'is_demo' => true, 'image_path' => ProductImage::bundledFor($name), 'created_at' => now(),
                    ]);
                }
            }
        }
    }
}
