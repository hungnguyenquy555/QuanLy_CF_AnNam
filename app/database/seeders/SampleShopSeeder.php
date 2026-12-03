<?php

namespace Database\Seeders;

use App\Support\Stock;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sample shop data for a ready-to-run café: seating areas and tables, category icons, menu descriptions,
 * sizes, toppings, drink options, ingredients with purchase prices and recipes.
 *
 * Safe to run more than once: existing records are kept and only missing data is added.
 * Run with: php artisan db:seed --class=SampleShopSeeder
 */
class SampleShopSeeder extends Seeder
{
    /**
     * Seating areas and their tables: [name, capacity].
     *
     * @var array<string, array{description: string, tables: array<int, array{0: string, 1: int}>}>
     */
    private const AREAS = [
        'Tầng 1' => ['description' => 'Gần quầy pha chế, view cửa kính', 'tables' => [
            ['Bàn 101', 2], ['Bàn 102', 2], ['Bàn 103', 4], ['Bàn 104', 4], ['Bàn 105', 4], ['Bàn 106', 6], ['Bàn 107', 2], ['Bàn 108', 4],
        ]],
        'Tầng 2 máy lạnh' => ['description' => 'Yên tĩnh, có ổ cắm, phù hợp làm việc', 'tables' => [
            ['Bàn 201', 2], ['Bàn 202', 2], ['Bàn 203', 4], ['Bàn 204', 4], ['Bàn 205', 6], ['Bàn 206', 8],
        ]],
        'Sân vườn' => ['description' => 'Ngoài trời, cây xanh, cho phép hút thuốc', 'tables' => [
            ['Sân 01', 4], ['Sân 02', 4], ['Sân 03', 4], ['Sân 04', 6], ['Sân 05', 2], ['Sân 06', 2],
        ]],
        'Ban công' => ['description' => 'Tầng 2 nhìn ra phố', 'tables' => [
            ['BC 01', 2], ['BC 02', 2], ['BC 03', 3], ['BC 04', 3],
        ]],
    ];

    /**
     * Old sample tables are renamed into the new layout so their printed QR codes keep working.
     *
     * @var array<string, string>
     */
    private const RENAMED_TABLES = ['Bàn Mẫu 01' => 'Bàn 101', 'Bàn Mẫu 02' => 'Sân 01'];

    /**
     * @var array<string, string>
     */
    private const CATEGORY_ICONS = [
        'Cà phê' => '☕', 'Matcha & Chocolate' => '🍵', 'Trà' => '🫖', 'Sinh tố & Kem' => '🥭', 'Sữa' => '🥛', 'Nước ép' => '🍊',
    ];

    /**
     * Ingredient => [base unit, purchase unit, base units per purchase unit, price per purchase unit, purchase units bought, low-stock alert in base units].
     *
     * @var array<string, array{0: string, 1: string, 2: int, 3: int, 4: int, 5: int}>
     */
    private const INGREDIENTS = [
        'Cà phê Robusta rang xay' => ['g', 'kg', 1000, 220000, 5, 1000],
        'Cà phê Arabica rang xay' => ['g', 'kg', 1000, 380000, 2, 500],
        'Sữa đặc' => ['g', 'lon 380g', 380, 28000, 24, 1140],
        'Sữa tươi không đường' => ['ml', 'hộp 1L', 1000, 36000, 24, 3000],
        'Sữa yến mạch' => ['ml', 'hộp 1L', 1000, 65000, 6, 1000],
        'Kem béo (whipping cream)' => ['ml', 'hộp 1L', 1000, 120000, 6, 1000],
        'Kem cheese' => ['g', 'hộp 1kg', 1000, 180000, 2, 300],
        'Kem vani' => ['g', 'hộp 1kg', 1000, 150000, 3, 300],
        'Đường cát trắng' => ['g', 'kg', 1000, 25000, 10, 2000],
        'Mật ong' => ['ml', 'chai 500ml', 500, 120000, 4, 300],
        'Nước cốt dừa' => ['ml', 'lon 400ml', 400, 25000, 12, 800],
        'Trứng gà' => ['quả', 'vỉ 10 quả', 10, 35000, 6, 10],
        'Đá viên' => ['g', 'bao 20kg', 20000, 30000, 5, 10000],
        'Bột matcha' => ['g', 'gói 100g', 100, 120000, 10, 200],
        'Bột cacao' => ['g', 'gói 500g', 500, 150000, 4, 300],
        'Bột sắn dây' => ['g', 'gói 500g', 500, 90000, 2, 200],
        'Hạt chia' => ['g', 'gói 500g', 500, 80000, 2, 100],
        'Trà đen' => ['g', 'gói 500g', 500, 90000, 4, 200],
        'Trà nhài' => ['g', 'gói 500g', 500, 110000, 4, 200],
        'Trà ô long' => ['g', 'gói 500g', 500, 160000, 3, 200],
        'Hoa cúc khô' => ['g', 'gói 100g', 100, 60000, 5, 50],
        'Táo đỏ khô' => ['g', 'gói 500g', 500, 90000, 2, 100],
        'Gừng tươi' => ['g', 'kg', 1000, 40000, 2, 200],
        'Đào ngâm' => ['g', 'lon 820g', 820, 65000, 12, 820],
        'Trân châu đen' => ['g', 'gói 1kg', 1000, 55000, 3, 500],
        'Thạch dừa' => ['g', 'gói 1kg', 1000, 45000, 2, 300],
        'Đậu xanh cà vỏ' => ['g', 'kg', 1000, 50000, 2, 300],
        'Sữa chua' => ['hũ', 'lốc 4 hũ', 4, 26000, 20, 12],
        'Mứt việt quất' => ['g', 'hũ 500g', 500, 120000, 2, 150],
        'Hạt kiều mạch' => ['g', 'gói 500g', 500, 90000, 2, 100],
        'Cốm xanh' => ['g', 'gói 500g', 500, 80000, 2, 100],
        'Chanh tươi' => ['quả', 'kg (~12 quả)', 12, 30000, 5, 20],
        'Chanh dây' => ['quả', 'kg (~15 quả)', 15, 45000, 4, 15],
        'Cam sành' => ['g', 'kg', 1000, 35000, 10, 2000],
        'Bơ sáp' => ['g', 'kg', 1000, 60000, 5, 1000],
        'Xoài cát' => ['g', 'kg', 1000, 55000, 5, 1000],
        'Mãng cầu xiêm' => ['g', 'kg', 1000, 70000, 3, 500],
        'Dưa hấu' => ['g', 'kg', 1000, 18000, 10, 2000],
        'Ổi' => ['g', 'kg', 1000, 25000, 5, 1000],
        'Táo' => ['g', 'kg', 1000, 60000, 4, 800],
        'Dứa' => ['g', 'kg', 1000, 25000, 5, 1000],
        'Lựu' => ['g', 'kg', 1000, 80000, 3, 600],
        'Cà rốt' => ['g', 'kg', 1000, 20000, 4, 500],
        'Cần tây' => ['g', 'kg', 1000, 40000, 2, 300],
        'Sấu ngâm' => ['g', 'hũ 1kg', 1000, 90000, 2, 300],
        'Dừa xiêm' => ['quả', 'chục 12 quả', 12, 180000, 2, 6],
    ];

    /**
     * Menu item => description, recipe per standard (M) serving in base units, and what it is sold with.
     * sizes: M/L; toppings: tea|coffee; options: t = hot/cold, s = sugar, i = ice.
     *
     * @var array<string, array{description: string, recipe: array<string, int|float>, sizes?: bool, toppings?: string, options?: string}>
     */
    private const MENU = [
        'Cà phê phin nóng/đá' => ['description' => 'Robusta pha phin truyền thống, đậm đà, thơm mùi rang mộc.', 'recipe' => ['Cà phê Robusta rang xay' => 20, 'Sữa đặc' => 30, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'coffee', 'options' => 'tsi'],
        'Cà phê nâu/đen xay' => ['description' => 'Cà phê xay pha máy, chọn nâu (sữa đặc) hoặc đen.', 'recipe' => ['Cà phê Robusta rang xay' => 18, 'Sữa đặc' => 25, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'coffee', 'options' => 'tsi'],
        'Americano' => ['description' => 'Espresso Arabica pha loãng, thanh nhẹ, hậu vị chua dịu.', 'recipe' => ['Cà phê Arabica rang xay' => 18, 'Đá viên' => 150], 'sizes' => true, 'options' => 'tsi'],
        'Capuchino/latte' => ['description' => 'Espresso cùng sữa tươi đánh bọt mịn, vẽ latte art.', 'recipe' => ['Cà phê Arabica rang xay' => 18, 'Sữa tươi không đường' => 150, 'Đường cát trắng' => 5], 'sizes' => true, 'toppings' => 'coffee', 'options' => 'ts'],
        'Frappe coffee (Cà phê Hy Lạp)' => ['description' => 'Cà phê lắc bọt mịn kiểu Hy Lạp, mát lạnh sảng khoái.', 'recipe' => ['Cà phê Arabica rang xay' => 15, 'Sữa tươi không đường' => 80, 'Đường cát trắng' => 15, 'Đá viên' => 200], 'sizes' => true, 'options' => 'si'],
        'Cà phê kem muối' => ['description' => 'Phục vụ nóng. Cà phê phin phủ lớp kem muối mằn mặn béo ngậy.', 'recipe' => ['Cà phê Robusta rang xay' => 18, 'Sữa đặc' => 20, 'Kem béo (whipping cream)' => 40], 'options' => 's'],
        'Cà phê bạc xỉu' => ['description' => 'Nhiều sữa, ít cà phê – ngọt dịu, dễ uống.', 'recipe' => ['Cà phê Robusta rang xay' => 10, 'Sữa đặc' => 35, 'Sữa tươi không đường' => 60, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'coffee', 'options' => 'tsi'],
        'Cà phê kem trứng' => ['description' => 'Phục vụ nóng. Kem trứng đánh bông mịn trên nền cà phê phin.', 'recipe' => ['Cà phê Robusta rang xay' => 18, 'Trứng gà' => 1, 'Sữa đặc' => 20, 'Đường cát trắng' => 10], 'options' => 's'],
        'Cà phê cốt dừa' => ['description' => 'Cà phê phin xay cùng cốt dừa đá mịn, béo thơm.', 'recipe' => ['Cà phê Robusta rang xay' => 18, 'Nước cốt dừa' => 60, 'Sữa đặc' => 25, 'Đá viên' => 200], 'sizes' => true, 'options' => 's'],
        'Bột sắn dây hạt chia' => ['description' => 'Thanh mát, giải nhiệt, thêm hạt chia giàu chất xơ.', 'recipe' => ['Bột sắn dây' => 25, 'Hạt chia' => 5, 'Đường cát trắng' => 20, 'Đá viên' => 150], 'sizes' => true, 'options' => 'si'],
        'Matcha latte yến mạch' => ['description' => 'Matcha Nhật cùng sữa yến mạch, thuần chay, ít béo.', 'recipe' => ['Bột matcha' => 4, 'Sữa yến mạch' => 180, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'tea', 'options' => 'tsi'],
        'Matcha latte xoài/sữa dừa/đậu đỏ' => ['description' => 'Matcha latte tầng lớp, chọn vị xoài, sữa dừa hoặc đậu đỏ.', 'recipe' => ['Bột matcha' => 4, 'Sữa tươi không đường' => 150, 'Xoài cát' => 50, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Matcha latte Machiato' => ['description' => 'Matcha latte phủ lớp kem machiato béo mặn.', 'recipe' => ['Bột matcha' => 4, 'Sữa tươi không đường' => 150, 'Kem béo (whipping cream)' => 30, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Matcha coconut' => ['description' => 'Matcha hòa quyện nước cốt dừa, thơm béo kiểu nhiệt đới.', 'recipe' => ['Bột matcha' => 4, 'Nước cốt dừa' => 80, 'Sữa tươi không đường' => 80, 'Đá viên' => 150], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Matcha latte coffee' => ['description' => 'Hai tầng matcha và espresso, đậm vị cho người mê cả hai.', 'recipe' => ['Bột matcha' => 3, 'Cà phê Arabica rang xay' => 10, 'Sữa tươi không đường' => 150, 'Đá viên' => 150], 'sizes' => true, 'options' => 'si'],
        'Chocolate' => ['description' => 'Cacao nguyên chất cùng sữa tươi, chọn nóng hoặc đá.', 'recipe' => ['Bột cacao' => 20, 'Sữa tươi không đường' => 180, 'Đường cát trắng' => 10], 'sizes' => true, 'toppings' => 'tea', 'options' => 'tsi'],
        'Bano Chocolate' => ['description' => 'Chocolate đá xay phủ kem tươi, ngọt ngào.', 'recipe' => ['Bột cacao' => 25, 'Sữa tươi không đường' => 150, 'Kem béo (whipping cream)' => 30, 'Đá viên' => 150], 'sizes' => true, 'options' => 's'],
        'Cacao kem trứng' => ['description' => 'Cacao nóng phủ kem trứng bông mịn.', 'recipe' => ['Bột cacao' => 20, 'Trứng gà' => 1, 'Sữa tươi không đường' => 120, 'Đường cát trắng' => 10], 'options' => 's'],
        'Ca cao kem mặn' => ['description' => 'Cacao đá cùng lớp kem mặn béo ngậy.', 'recipe' => ['Bột cacao' => 20, 'Sữa tươi không đường' => 150, 'Kem béo (whipping cream)' => 40, 'Đá viên' => 150], 'sizes' => true, 'options' => 'si'],
        'Trà gừng mật ong táo đỏ' => ['description' => 'Ấm nóng, gừng tươi, mật ong và táo đỏ – tốt cho ngày se lạnh.', 'recipe' => ['Gừng tươi' => 10, 'Táo đỏ khô' => 10, 'Mật ong' => 20], 'options' => 's'],
        'Trà chanh' => ['description' => 'Trà đen pha chanh tươi, chua ngọt giải khát.', 'recipe' => ['Trà đen' => 5, 'Chanh tươi' => 1, 'Đường cát trắng' => 25, 'Đá viên' => 200], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Trà đào/vải hạt chia' => ['description' => 'Trà trái cây miếng đào (hoặc vải) giòn, thêm hạt chia.', 'recipe' => ['Trà đen' => 5, 'Đào ngâm' => 60, 'Hạt chia' => 5, 'Đường cát trắng' => 15, 'Đá viên' => 200], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Trà đào cam sả/cam quế' => ['description' => 'Best seller: đào ngâm, cam tươi và sả thơm.', 'recipe' => ['Trà đen' => 5, 'Đào ngâm' => 60, 'Cam sành' => 60, 'Đường cát trắng' => 15, 'Đá viên' => 200], 'sizes' => true, 'toppings' => 'tea', 'options' => 'tsi'],
        'Trà hoa cúc táo đỏ' => ['description' => 'Phục vụ nóng. Hoa cúc thanh nhiệt cùng táo đỏ ngọt dịu.', 'recipe' => ['Hoa cúc khô' => 3, 'Táo đỏ khô' => 10, 'Mật ong' => 15], 'options' => 's'],
        'Trà nhài kem cheese/kem cốm' => ['description' => 'Trà nhài thơm phủ kem cheese hoặc kem cốm Hà Nội.', 'recipe' => ['Trà nhài' => 5, 'Kem cheese' => 30, 'Đường cát trắng' => 15, 'Đá viên' => 180], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Trà nhài kem cheese hạt dẻ cười' => ['description' => 'Kem cheese hạt dẻ cười bùi béo trên nền trà nhài.', 'recipe' => ['Trà nhài' => 5, 'Kem cheese' => 30, 'Đường cát trắng' => 15, 'Đá viên' => 180], 'sizes' => true, 'toppings' => 'tea', 'options' => 'si'],
        'Trà Ô long Sen vàng kem cheese' => ['description' => 'Ô long hương sen, lớp kem cheese mặn ngọt cân bằng.', 'recipe' => ['Trà ô long' => 5, 'Kem cheese' => 30, 'Đường cát trắng' => 15, 'Đá viên' => 180], 'sizes' => true, 'toppings' => 'tea', 'options' => 'tsi'],
        'Đậu xanh cốt dừa' => ['description' => 'Đậu xanh đánh mịn cùng cốt dừa, ngọt bùi mát lạnh.', 'recipe' => ['Đậu xanh cà vỏ' => 40, 'Nước cốt dừa' => 60, 'Sữa đặc' => 20, 'Đá viên' => 150], 'options' => 's'],
        'Sinh tố bơ' => ['description' => 'Bơ sáp chín cây xay cùng sữa, sánh mịn.', 'recipe' => ['Bơ sáp' => 150, 'Sữa đặc' => 30, 'Sữa tươi không đường' => 50, 'Đá viên' => 150], 'sizes' => true, 'options' => 'si'],
        'Sinh tố mãng cầu' => ['description' => 'Mãng cầu xiêm chua ngọt, thơm mát.', 'recipe' => ['Mãng cầu xiêm' => 150, 'Sữa đặc' => 30, 'Đá viên' => 150], 'sizes' => true, 'options' => 'si'],
        'Sinh tố xoài' => ['description' => 'Xoài cát chín vàng xay nhuyễn, ngọt tự nhiên.', 'recipe' => ['Xoài cát' => 150, 'Sữa đặc' => 25, 'Đá viên' => 150], 'sizes' => true, 'options' => 'si'],
        'Kem ly' => ['description' => 'Kem vani mát lạnh, rưới sốt trái cây.', 'recipe' => ['Kem vani' => 120]],
        'Bơ già dừa non' => ['description' => 'Bơ dằm, cơm dừa non và kem vani – món ăn vặt hot.', 'recipe' => ['Bơ sáp' => 150, 'Nước cốt dừa' => 40, 'Kem vani' => 50, 'Sữa đặc' => 20]],
        'Sữa chua lắc (hoa quả)' => ['description' => 'Sữa chua lắc đá cùng trái cây tươi theo mùa.', 'recipe' => ['Sữa chua' => 1, 'Xoài cát' => 50, 'Đường cát trắng' => 10, 'Đá viên' => 150], 'toppings' => 'tea', 'options' => 'si'],
        'Sữa chua việt quất/dâu tằm/mận' => ['description' => 'Sữa chua mứt việt quất, dâu tằm hoặc mận chua ngọt.', 'recipe' => ['Sữa chua' => 1, 'Mứt việt quất' => 30, 'Đá viên' => 150], 'toppings' => 'tea', 'options' => 'si'],
        'Sữa chua đánh đá' => ['description' => 'Sữa chua nhà làm đánh đá, chua dịu sảng khoái.', 'recipe' => ['Sữa chua' => 1, 'Sữa đặc' => 20, 'Đá viên' => 150], 'options' => 'si'],
        'Sữa chua dẻo' => ['description' => 'Sữa chua dẻo mịn, ăn bằng thìa.', 'recipe' => ['Sữa chua' => 1, 'Sữa đặc' => 10]],
        'Sữa nóng (đá)' => ['description' => 'Sữa tươi nóng hoặc đá, thêm chút đường.', 'recipe' => ['Sữa tươi không đường' => 220, 'Đường cát trắng' => 10], 'sizes' => true, 'options' => 'tsi'],
        'Sữa chua kiều mạch' => ['description' => 'Sữa chua cùng hạt kiều mạch giòn bùi, nhiều dinh dưỡng.', 'recipe' => ['Sữa chua' => 1, 'Hạt kiều mạch' => 20]],
        'Sữa chua cốm dẻo' => ['description' => 'Sữa chua mát lạnh cùng cốm xanh dẻo thơm.', 'recipe' => ['Sữa chua' => 1, 'Cốm xanh' => 20]],
        'Sữa chua kem muối' => ['description' => 'Sữa chua đá phủ kem muối béo mặn.', 'recipe' => ['Sữa chua' => 1, 'Kem béo (whipping cream)' => 30, 'Đá viên' => 150], 'options' => 'si'],
        'Sữa tươi TCĐĐ kem trứng' => ['description' => 'Sữa tươi trân châu đường đen phủ kem trứng.', 'recipe' => ['Sữa tươi không đường' => 180, 'Trân châu đen' => 40, 'Trứng gà' => 1, 'Đường cát trắng' => 15, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
        'Sữa yến mạch Oat side (không đường)' => ['description' => 'Sữa yến mạch nguyên chất không đường, thuần chay.', 'recipe' => ['Sữa yến mạch' => 220, 'Đá viên' => 100], 'sizes' => true, 'options' => 'ti'],
        'Nước ép chanh tươi' => ['description' => 'Chanh tươi vắt tại chỗ, giàu vitamin C.', 'recipe' => ['Chanh tươi' => 2, 'Đường cát trắng' => 25, 'Đá viên' => 200], 'sizes' => true, 'options' => 'si'],
        'Nước ép chanh dây' => ['description' => 'Chanh dây chua thơm, giải khát tức thì.', 'recipe' => ['Chanh dây' => 2, 'Đường cát trắng' => 25, 'Đá viên' => 200], 'sizes' => true, 'options' => 'si'],
        'Nước sấu' => ['description' => 'Sấu ngâm đường kiểu Hà Nội, chua ngọt mát lành.', 'recipe' => ['Sấu ngâm' => 60, 'Đá viên' => 200], 'sizes' => true, 'options' => 'si'],
        'Nước dưa hấu' => ['description' => 'Dưa hấu ép nguyên chất, ngọt mát.', 'recipe' => ['Dưa hấu' => 350, 'Đường cát trắng' => 10, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
        'Nước ép cam (mix cà rốt)' => ['description' => 'Cam sành ép, thêm cà rốt tùy chọn.', 'recipe' => ['Cam sành' => 350, 'Cà rốt' => 100, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
        'Nước dừa (hạt chia)' => ['description' => 'Nước dừa xiêm tươi thêm hạt chia.', 'recipe' => ['Dừa xiêm' => 1, 'Hạt chia' => 5, 'Đá viên' => 150], 'options' => 'i'],
        'Nước ép lựu đỏ' => ['description' => 'Lựu đỏ ép, giàu chất chống oxy hóa.', 'recipe' => ['Lựu' => 300, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
        'Nước ép ổi' => ['description' => 'Ổi ruột hồng ép, thơm và giàu vitamin.', 'recipe' => ['Ổi' => 300, 'Đường cát trắng' => 10, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
        'Nước ép táo (mix cần tây)' => ['description' => 'Táo ép cùng cần tây, thanh lọc nhẹ nhàng.', 'recipe' => ['Táo' => 250, 'Cần tây' => 80, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
        'Nước ép dứa (mix cà rốt)' => ['description' => 'Dứa chín ép cùng cà rốt, chua ngọt hài hòa.', 'recipe' => ['Dứa' => 300, 'Cà rốt' => 100, 'Đá viên' => 100], 'sizes' => true, 'options' => 'si'],
    ];

    /**
     * Topping sets: name => [price, recipe in base units].
     *
     * @var array<string, array<string, array{0: int, 1: array<string, int>}>>
     */
    private const TOPPINGS = [
        'tea' => ['Trân châu đen' => [8000, ['Trân châu đen' => 40]], 'Thạch dừa' => [6000, ['Thạch dừa' => 40]], 'Kem cheese' => [10000, ['Kem cheese' => 30]]],
        'coffee' => ['Thêm shot espresso' => [10000, ['Cà phê Arabica rang xay' => 9]], 'Kem muối' => [8000, ['Kem béo (whipping cream)' => 30]]],
    ];

    /**
     * Size L costs this much more and uses this much more of every ingredient.
     */
    private const LARGE_SURCHARGE = 10000;

    private const LARGE_FACTOR = 1.3;

    public function run(): void
    {
        DB::transaction(function (): void {
            $this->seedAreasAndTables();
            $this->seedCategories();
            $ingredientIds = $this->seedIngredients();
            $this->seedMenu($ingredientIds);
        });
    }

    private function seedAreasAndTables(): void
    {
        $position = 0;
        foreach (self::AREAS as $areaName => $area) {
            $position++;
            $areaId = DB::table('areas')->where('name', $areaName)->value('id')
                ?? DB::table('areas')->insertGetId(['name' => $areaName, 'description' => $area['description'], 'sort_order' => $position, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($area['tables'] as [$tableName, $capacity]) {
                $oldName = array_search($tableName, self::RENAMED_TABLES, true);
                $existing = DB::table('cafe_tables')->where('name', $tableName)->first()
                    ?? ($oldName ? DB::table('cafe_tables')->where('name', $oldName)->whereNull('deleted_at')->first() : null);
                $values = ['name' => $tableName, 'live_name' => $tableName, 'area_id' => $areaId, 'area' => $areaName, 'is_demo' => false, 'updated_at' => now()];
                if ($existing) {
                    DB::table('cafe_tables')->where('id', $existing->id)->update($values + ['capacity' => $existing->capacity ?: $capacity]);
                } else {
                    DB::table('cafe_tables')->insert($values + ['capacity' => $capacity, 'qr_token' => Str::random(40), 'active' => true, 'created_at' => now()]);
                }
            }
        }
        $usedAreaIds = DB::table('cafe_tables')->whereNotNull('area_id')->distinct()->pluck('area_id');
        DB::table('areas')->whereNotIn('name', array_keys(self::AREAS))->whereNotIn('id', $usedAreaIds)->delete();
    }

    /**
     * Make sure every menu category is a managed record with an icon and every product points at it.
     */
    private function seedCategories(): void
    {
        $names = collect(array_keys(self::CATEGORY_ICONS))
            ->merge(DB::table('products')->whereNull('category_id')->whereNotNull('category')->distinct()->pluck('category'))
            ->unique()->values();
        foreach ($names as $position => $name) {
            $categoryId = DB::table('categories')->where('name', $name)->value('id');
            if (! $categoryId) {
                $hasProducts = DB::table('products')->where('category', $name)->exists();
                if (! $hasProducts) {
                    continue;
                }
                $categoryId = DB::table('categories')->insertGetId(['name' => $name, 'sort_order' => $position + 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('categories')->where('id', $categoryId)->whereNull('icon')->update(['icon' => self::CATEGORY_ICONS[$name] ?? null, 'updated_at' => now()]);
            DB::table('products')->where('category', $name)->whereNull('category_id')->update(['category_id' => $categoryId]);
        }
    }

    /**
     * @return array<string, int>
     */
    private function seedIngredients(): array
    {
        $ids = [];
        foreach (self::INGREDIENTS as $name => [$unit, $purchaseUnit, $factor, $price, $packs, $lowStock]) {
            $ingredient = DB::table('ingredients')->where('name', $name)->first();
            if (! $ingredient) {
                $id = DB::table('ingredients')->insertGetId([
                    'name' => $name, 'unit' => $unit, 'purchase_unit' => $purchaseUnit, 'purchase_factor' => $factor,
                    'low_stock_milli' => $lowStock * 1000, 'created_at' => now(), 'updated_at' => now(),
                ]);
                Stock::purchase(DB::table('ingredients')->find($id), $factor * $packs * 1000, $price * $packs, 'Nhập kho ban đầu: '.$packs.' '.$purchaseUnit);
                $ingredient = DB::table('ingredients')->find($id);
            }
            $ids[$name] = $ingredient->id;
        }

        return $ids;
    }

    /**
     * @param  array<string, int>  $ingredientIds
     */
    private function seedMenu(array $ingredientIds): void
    {
        DB::table('products')->where('is_demo', true)->update(['is_demo' => false, 'updated_at' => now()]);
        $optionGroups = DB::table('option_groups')->pluck('id', 'name');
        $optionCodes = ['t' => $optionGroups['Nhiệt độ'] ?? null, 's' => $optionGroups['Đường'] ?? null, 'i' => $optionGroups['Đá'] ?? null];
        $timestamps = ['created_at' => now(), 'updated_at' => now()];

        foreach (self::MENU as $name => $item) {
            $product = DB::table('products')->where('name', $name)->first();
            if (! $product) {
                continue;
            }
            if (blank($product->description) || $product->description === 'Phục vụ nóng') {
                DB::table('products')->where('id', $product->id)->update(['description' => $item['description'], 'updated_at' => now()]);
            }

            $hasSizes = DB::table('product_sizes')->where('product_id', $product->id)->exists();
            if (! $hasSizes && ($item['sizes'] ?? false)) {
                DB::table('product_sizes')->insert([
                    ['product_id' => $product->id, 'name' => 'M', 'price' => $product->price, 'sort_order' => 1] + $timestamps,
                    ['product_id' => $product->id, 'name' => 'L', 'price' => $product->price + self::LARGE_SURCHARGE, 'sort_order' => 2] + $timestamps,
                ]);
            }

            if (! DB::table('product_recipes')->where('product_id', $product->id)->exists()) {
                $largeSizeId = DB::table('product_sizes')->where('product_id', $product->id)->where('name', 'L')->value('id');
                foreach ($item['recipe'] as $ingredient => $quantity) {
                    $line = ['product_id' => $product->id, 'ingredient_id' => $ingredientIds[$ingredient]] + $timestamps;
                    DB::table('product_recipes')->insert($line + ['product_size_id' => null, 'quantity_milli' => (int) round($quantity * 1000)]);
                    if ($largeSizeId) {
                        DB::table('product_recipes')->insert($line + ['product_size_id' => $largeSizeId, 'quantity_milli' => (int) round($quantity * self::LARGE_FACTOR * 1000)]);
                    }
                }
            }

            if (isset($item['toppings']) && ! DB::table('product_toppings')->where('product_id', $product->id)->exists()) {
                foreach (self::TOPPINGS[$item['toppings']] as $toppingName => [$price, $recipe]) {
                    $toppingId = DB::table('product_toppings')->insertGetId(['product_id' => $product->id, 'name' => $toppingName, 'price' => $price] + $timestamps);
                    foreach ($recipe as $ingredient => $quantity) {
                        DB::table('topping_recipes')->insert(['product_topping_id' => $toppingId, 'ingredient_id' => $ingredientIds[$ingredient], 'quantity_milli' => $quantity * 1000] + $timestamps);
                    }
                }
            }

            if (! DB::table('product_option_groups')->where('product_id', $product->id)->exists()) {
                foreach (str_split($item['options'] ?? '') as $code) {
                    if ($code !== '' && $optionCodes[$code]) {
                        DB::table('product_option_groups')->insert(['product_id' => $product->id, 'option_group_id' => $optionCodes[$code]]);
                    }
                }
            }
        }
    }
}
