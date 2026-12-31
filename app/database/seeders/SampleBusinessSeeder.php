<?php

namespace Database\Seeders;

use App\Support\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Dữ liệu mẫu cho các phân hệ quản trị còn trống: nhân sự & ca, nhà cung cấp & đơn mua, khách hàng & tích điểm,
 * khuyến mãi & voucher, đánh giá, tin tức & sự kiện, đặt bàn, khu giao hàng, quầy pha chế, combo, tài sản, công nợ.
 *
 * Chạy lại nhiều lần không tạo trùng (mỗi bản ghi có mã riêng). Không ghi vào sổ quỹ, kho hay đơn bán
 * để không làm lệch số liệu thật: các bảng đó chỉ thay đổi qua nghiệp vụ trong app.
 * Chạy: php artisan db:seed --class=SampleBusinessSeeder
 */
class SampleBusinessSeeder extends Seeder
{
    private CarbonImmutable $today;

    private int $ownerId;

    private ?int $branchId;

    public function run(): void
    {
        $this->today = CarbonImmutable::now()->startOfDay();
        $this->ownerId = (int) (DB::table('users')->where('role', 'owner')->where('active', true)->orderBy('id')->value('id')
            ?? DB::table('users')->orderBy('id')->value('id'));
        if ($this->ownerId === 0) {
            $this->command?->warn('Chưa có tài khoản nào. Hãy tạo chủ quán trước khi sinh dữ liệu mẫu.');

            return;
        }
        $this->branchId = DB::table('branches')->orderByDesc('is_default')->orderBy('id')->value('id');

        DB::transaction(function (): void {
            $this->seedKitchenStations();
            $this->seedStaff();
            $this->seedSuppliersAndPurchases();
            $this->seedCustomersAndLoyalty();
            $this->seedPromotionsAndVouchers();
            $this->seedCombos();
            $this->seedReviews();
            $this->seedSitePosts();
            $this->seedReservations();
            $this->seedDeliveryZones();
            $this->seedAssetsAndDebts();
        });

        $this->command?->info('Đã sinh dữ liệu mẫu cho nhân sự, nhà cung cấp, khách hàng, khuyến mãi, website, đặt bàn, tài sản và công nợ.');
    }

    /**
     * Thêm một dòng khi khóa chưa tồn tại; trả về id của dòng (mới hoặc cũ).
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    private function ensure(string $table, array $key, array $values = [], bool $timestamps = true): int
    {
        $existing = DB::table($table)->where($key)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        $stamps = $timestamps ? ['created_at' => now(), 'updated_at' => now()] : [];

        return (int) DB::table($table)->insertGetId($key + $values + $stamps);
    }

    private function seedKitchenStations(): void
    {
        foreach ([['BAR', 'Quầy pha chế', 5], ['BANH', 'Quầy bánh & đồ ăn nhẹ', 8]] as [$code, $name, $sla]) {
            $this->ensure('kitchen_stations', ['code' => $code], ['name' => $name, 'branch_id' => $this->branchId, 'sla_minutes' => $sla, 'active' => true]);
        }
    }

    private function seedStaff(): void
    {
        $shifts = [];
        foreach ([['SANG', 'Ca sáng', '06:30', '12:00'], ['CHIEU', 'Ca chiều', '12:00', '17:00'], ['TOI', 'Ca tối', '17:00', '22:00']] as [$code, $name, $start, $end]) {
            $shifts[$code] = $this->ensure('work_shifts', ['code' => $code], [
                'branch_id' => $this->branchId, 'name' => $name, 'start_time' => $start, 'end_time' => $end,
                'overnight' => false, 'break_minutes' => 0, 'active' => true,
            ]);
        }

        $departments = ['owner' => ['management', 'Chủ quán'], 'cashier' => ['cashier', 'Thu ngân'], 'barista' => ['barista', 'Pha chế']];
        $staff = DB::table('users')->where('active', true)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'email', 'role']);
        foreach ($staff as $user) {
            [$department, $position] = $departments[$user->role] ?? ['waiter', 'Phục vụ'];
            if (! DB::table('employees')->where('user_id', $user->id)->exists()) {
                DB::table('employees')->insert([
                    'code' => 'NV-'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT), 'user_id' => $user->id, 'branch_id' => $this->branchId,
                    'full_name' => $user->name, 'email' => $user->email, 'hire_date' => $this->today->subMonths(3)->toDateString(),
                    'position' => $position, 'department' => $department, 'employment_type' => $user->role === 'owner' ? 'full_time' : 'part_time',
                    'hourly_rate' => $user->role === 'owner' ? 0 : 25000, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        foreach ([['NV-MAU-01', 'Trần Minh Anh', 'waiter', 'Phục vụ'], ['NV-MAU-02', 'Lê Thu Hà', 'barista', 'Pha chế (thử việc)']] as [$code, $name, $department, $position]) {
            $this->ensure('employees', ['code' => $code], [
                'branch_id' => $this->branchId, 'full_name' => $name, 'phone' => null, 'hire_date' => $this->today->subWeeks(2)->toDateString(),
                'position' => $position, 'department' => $department, 'employment_type' => 'part_time', 'hourly_rate' => 22000,
                'status' => $code === 'NV-MAU-02' ? 'probation' : 'active', 'contract_note' => 'Nhân viên mẫu, chưa có tài khoản đăng nhập.',
            ]);
        }

        // Lịch 7 ngày tới: thu ngân ca sáng + chiều xen kẽ, pha chế ca tối. Không đụng lịch đã có.
        $workers = $staff->whereIn('role', ['cashier', 'barista'])->values();
        for ($day = 0; $day < 7; $day++) {
            $date = $this->today->addDays($day)->toDateString();
            foreach ($workers as $index => $user) {
                $shiftCode = $user->role === 'barista' ? 'TOI' : (($day + $index) % 2 === 0 ? 'SANG' : 'CHIEU');
                if (! DB::table('work_schedules')->where('user_id', $user->id)->where('work_date', $date)->exists()) {
                    DB::table('work_schedules')->insert([
                        'user_id' => $user->id, 'work_shift_id' => $shifts[$shiftCode], 'branch_id' => $this->branchId, 'work_date' => $date,
                        'status' => 'scheduled', 'note' => 'Lịch mẫu', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    private function seedSuppliersAndPurchases(): void
    {
        $suppliers = [
            ['NCC-MAU-01', 'Cà phê Đắk Lắk Xanh', 'Hạt Robusta, Arabica rang mộc', '0900 000 101'],
            ['NCC-MAU-02', 'Sữa Tươi Ba Vì', 'Sữa tươi, sữa đặc, kem béo', '0900 000 102'],
            ['NCC-MAU-03', 'Trái Cây Sạch Đà Lạt', 'Bơ, xoài, dâu, chanh leo', '0900 000 103'],
            ['NCC-MAU-04', 'Bao Bì Xanh', 'Ly giấy, ly nhựa, nắp, ống hút', '0900 000 104'],
        ];
        $supplierIds = [];
        foreach ($suppliers as [$code, $name, $note, $phone]) {
            $supplierIds[$code] = $this->ensure('suppliers', ['code' => $code], ['name' => $name, 'phone' => $phone, 'note' => $note.' (nhà cung cấp mẫu)', 'active' => true]);
        }

        $ingredients = DB::table('ingredients')->orderBy('id')->get(['id', 'name', 'avg_cost']);
        if ($ingredients->isEmpty()) {
            return;
        }
        $pick = fn (array $words) => $ingredients->first(fn ($ingredient) => collect($words)->contains(fn ($word) => mb_stripos($ingredient->name, $word) !== false));
        $plans = [
            ['PO-MAU-01', 'NCC-MAU-01', ['cà phê', 'robusta', 'arabica'], 5000, 'draft', 'Đơn nháp: chờ chốt giá tuần này.'],
            ['PO-MAU-02', 'NCC-MAU-02', ['sữa'], 10000, 'approved', 'Đã duyệt, giao sáng thứ Hai.'],
            ['PO-MAU-03', 'NCC-MAU-04', ['ly', 'ống hút', 'nắp'], 500, 'draft', 'Bổ sung bao bì mang đi.'],
        ];
        foreach ($plans as [$code, $supplier, $words, $quantity, $status, $note]) {
            if (DB::table('purchase_orders')->where('code', $code)->exists()) {
                continue;
            }
            $ingredient = $pick($words) ?? $ingredients->first();
            $unitCost = max(1, (int) round((float) $ingredient->avg_cost)) ?: 100;
            $orderId = DB::table('purchase_orders')->insertGetId([
                'code' => $code, 'supplier_id' => $supplierIds[$supplier], 'user_id' => $this->ownerId, 'status' => $status,
                'request_key' => 'sample-'.$code, 'due_on' => $this->today->addDays(3)->toDateString(), 'note' => $note,
                'approved_by' => $status === 'approved' ? $this->ownerId : null, 'approved_at' => $status === 'approved' ? now() : null,
                'branch_id' => $this->branchId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('purchase_order_lines')->insert([
                'purchase_order_id' => $orderId, 'ingredient_id' => $ingredient->id, 'quantity_milli' => $quantity * 1000,
                'total_cost' => $quantity * $unitCost, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function seedCustomersAndLoyalty(): void
    {
        foreach ([['standard', 'Thành viên', 0, 0, 0], ['silver', 'Bạc', 500, 500000, 3], ['gold', 'Vàng', 2000, 2000000, 5]] as $order => [$code, $name, $points, $spend, $discount]) {
            $this->ensure('membership_tiers', ['code' => $code], [
                'name' => $name, 'min_points' => $points, 'min_spend' => $spend, 'discount_percent' => $discount,
                'benefits' => json_encode(array_map(fn (string $title) => ['title' => $title, 'condition' => '', 'limit' => null], $discount > 0 ? ['Giảm '.$discount.'% mỗi hóa đơn', 'Quà sinh nhật'] : ['Tích điểm mỗi đơn']), JSON_UNESCAPED_UNICODE),
                'sort_order' => $order, 'active' => true,
            ]);
        }
        if (! DB::table('loyalty_programs')->where('active', true)->exists()) {
            DB::table('loyalty_programs')->insert([
                'name' => 'Tích điểm đổi quà', 'starts_on' => $this->today->startOfYear()->toDateString(), 'terms' => '1.000 ₫ = 1 điểm. 1 điểm = 10 ₫ khi đổi.',
                'earn_vnd_per_point' => 1000, 'point_value_vnd' => 10, 'min_redeem_points' => 100, 'max_order_percent' => 50,
                'points_valid_months' => 12, 'active' => true, 'created_by' => $this->ownerId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $customers = [
            ['Nguyễn Thị Mai', 'gold', 2350, 'Khách quen buổi sáng, thích bạc xỉu ít đá.'],
            ['Trần Văn Bình', 'silver', 820, 'Hay đặt bàn nhóm cuối tuần.'],
            ['Phạm Ngọc Lan', 'silver', 640, null],
            ['Lê Hoàng Nam', 'standard', 180, null],
            ['Vũ Thu Trang', 'standard', 95, 'Dị ứng sữa bò, đổi sang sữa yến mạch.'],
            ['Đỗ Minh Quân', 'standard', 40, null],
            ['Hoàng Gia Huy', 'gold', 2100, 'Khách văn phòng, thanh toán chuyển khoản.'],
            ['Bùi Khánh Linh', 'standard', 0, 'Mới đăng ký qua website.'],
        ];
        foreach ($customers as $index => [$name, $tier, $points, $note]) {
            $number = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
            $customerId = $this->ensure('customers', ['code' => 'KH-MAU-'.$number], [
                'name' => $name, 'phone' => '0900 000 2'.$number, 'email' => 'khachmau'.$number.'@example.com', 'notes' => $note,
                'tags' => $tier === 'gold' ? json_encode(['vip']) : null, 'birthday' => $this->today->subYears(22 + $index * 3)->addDays($index * 17)->toDateString(),
                'terms_accepted_at' => now(), 'marketing_email' => $index % 2 === 0,
            ]);
            if (! DB::table('customer_loyalty')->where('customer_id', $customerId)->exists()) {
                DB::table('customer_loyalty')->insert(['customer_id' => $customerId, 'points' => $points, 'lifetime_points' => $points, 'tier' => $tier, 'created_at' => now(), 'updated_at' => now()]);
                if ($points > 0) {
                    DB::table('loyalty_transactions')->insert([
                        'customer_id' => $customerId, 'kind' => 'adjust', 'points' => $points, 'note' => 'Điểm mẫu ban đầu',
                        'source_key' => 'sample-opening-'.$customerId, 'created_by' => $this->ownerId, 'approved_by' => $this->ownerId,
                        'expires_at' => $this->today->addYear(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    private function seedPromotionsAndVouchers(): void
    {
        $this->ensure('promotions', ['code' => 'KM-SANG-SOM'], [
            'name' => 'Giờ vàng buổi sáng giảm 10%', 'kind' => 'percent', 'value' => 10, 'max_discount' => 20000, 'min_order' => 50000,
            'stackable' => false, 'priority' => 10, 'status' => 'active', 'version' => 1, 'created_by' => $this->ownerId,
            'starts_at' => $this->today->subDays(3), 'ends_at' => $this->today->addMonth(),
            'conditions' => json_encode(['note' => 'Áp dụng 7:00–9:00 các ngày trong tuần'], JSON_UNESCAPED_UNICODE),
        ]);
        $this->ensure('promotions', ['code' => 'KM-NHOM-4'], [
            'name' => 'Nhóm 4 người giảm 30.000 ₫', 'kind' => 'fixed_amount', 'value' => 30000, 'min_order' => 200000,
            'stackable' => false, 'priority' => 5, 'status' => 'draft', 'version' => 1, 'created_by' => $this->ownerId,
            'starts_at' => $this->today->addDays(7), 'ends_at' => $this->today->addMonths(2),
        ]);
        foreach ([
            ['CHAOBAN10', 'Chào bạn mới giảm 10%', 'percent', 10, 0, 15000, 200],
            ['SINHNHAT20K', 'Quà sinh nhật 20.000 ₫', 'fixed', 20000, 40000, null, 100],
            ['CUOITUAN15', 'Cuối tuần giảm 15%', 'percent', 15, 80000, 25000, 50],
        ] as [$code, $name, $type, $value, $minOrder, $maxDiscount, $limit]) {
            $this->ensure('marketing_vouchers', ['code' => $code], [
                'name' => $name, 'type' => $type, 'value' => $value, 'min_order' => $minOrder, 'max_discount' => $maxDiscount,
                'usage_limit' => $limit, 'per_customer_limit' => 1, 'starts_at' => $this->today, 'expires_at' => $this->today->addMonths(2),
                'active' => true, 'created_by' => $this->ownerId,
            ]);
        }
    }

    private function seedCombos(): void
    {
        $inCategory = fn (string $category, int $take) => DB::table('products')->whereNull('discontinued_at')->where('available', true)
            ->where('category', 'like', '%'.$category.'%')->orderBy('is_demo')->orderBy('sort_order')->limit($take)->pluck('id')->all();
        $coffee = $inCategory('Cà phê', 2);
        $tea = $inCategory('Trà', 1) ?: $inCategory('Sinh tố', 1);
        foreach ([
            ['CB-MAU-01', 'Combo sáng: 2 ly cà phê', 45000, $coffee],
            ['CB-MAU-02', 'Combo đôi: Cà phê + Trà', 60000, [$coffee[0] ?? null, $tea[0] ?? null]],
        ] as [$code, $name, $price, $productIds]) {
            if (DB::table('combo_deals')->where('code', $code)->exists()) {
                continue;
            }
            $productIds = array_values(array_unique(array_filter($productIds)));
            if (count($productIds) < 2) {
                continue;
            }
            $comboId = DB::table('combo_deals')->insertGetId([
                'code' => $code, 'name' => $name, 'price' => $price, 'description' => 'Combo mẫu', 'active' => true, 'version' => 1,
                'starts_at' => $this->today, 'ends_at' => $this->today->addMonths(3), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($productIds as $productId) {
                DB::table('combo_items')->insert(['combo_id' => $comboId, 'product_id' => $productId, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function seedReviews(): void
    {
        if (DB::table('reviews')->where('author_name', 'like', '% (mẫu)')->exists()) {
            return;
        }
        $products = DB::table('products')->where('is_demo', false)->whereNull('discontinued_at')->where('available', true)->orderBy('sort_order')->limit(4)->pluck('id');
        $reviews = [
            ['service', null, 5, 'Không gian yên tĩnh, nhân viên thân thiện. Sẽ quay lại!', 'Minh Thư (mẫu)', 'approved'],
            ['product', $products[0] ?? null, 5, 'Cà phê đậm, thơm, đúng vị phin truyền thống.', 'Hoàng Long (mẫu)', 'approved'],
            ['product', $products[1] ?? null, 4, 'Ngon nhưng hơi ngọt với mình, lần sau sẽ dặn ít đường.', 'Thu Hằng (mẫu)', 'approved'],
            ['service', null, 4, 'Gọi món bằng QR rất tiện, ra món nhanh.', 'Quốc Bảo (mẫu)', 'approved'],
            ['product', $products[2] ?? null, 3, 'Đá hơi nhiều, mong quán điều chỉnh.', 'Ngọc Ánh (mẫu)', 'pending'],
        ];
        foreach ($reviews as $index => [$kind, $productId, $rating, $comment, $author, $status]) {
            DB::table('reviews')->insert([
                'kind' => $productId ? $kind : 'service', 'product_id' => $productId, 'rating' => $rating, 'comment' => $comment,
                'author_name' => $author, 'verified' => false, 'status' => $status,
                'moderated_by' => $status === 'approved' ? $this->ownerId : null,
                'created_at' => now()->subDays(6 - $index), 'updated_at' => now()->subDays(6 - $index),
            ]);
        }
    }

    private function seedSitePosts(): void
    {
        $posts = [
            ['event', 'Đêm nhạc acoustic cuối tuần', 'dem-nhac-acoustic-cuoi-tuan', 'Nhạc sống 19:30–21:30 thứ Bảy, miễn phí vào cửa.', $this->today->next(CarbonImmutable::SATURDAY)->setTime(19, 30), 'Sân trong'],
            ['event', 'Workshop pha phin tại nhà', 'workshop-pha-phin-tai-nha', 'Học pha cà phê phin chuẩn vị cùng barista của quán, 12 chỗ.', $this->today->addDays(10)->setTime(9, 0), 'Tầng 2'],
            ['news', 'Ra mắt dòng Matcha mùa đông', 'ra-mat-dong-matcha-mua-dong', 'Ba món matcha mới dùng sữa yến mạch, có ở quầy từ tuần này.', null, null],
            ['promo', 'Giờ vàng buổi sáng giảm 10%', 'gio-vang-buoi-sang', 'Từ 7:00 đến 9:00 các ngày trong tuần, hóa đơn từ 50.000 ₫ giảm 10%.', null, null],
            ['faq', 'Quán có chỗ đậu xe máy không?', 'quan-co-cho-dau-xe-may-khong', 'Có, quán có bãi giữ xe miễn phí ngay trước cửa.', null, null],
        ];
        foreach ($posts as $index => [$type, $title, $slug, $excerpt, $eventAt, $location]) {
            $this->ensure('site_posts', ['slug' => $slug], [
                'type' => $type, 'title' => $title, 'category' => null, 'excerpt' => $excerpt, 'body' => $excerpt,
                'author_name' => ShopSettings::get('shop_name'), 'event_starts_at' => $eventAt, 'event_location' => $location,
                'published_at' => now()->subDays($index), 'sort_order' => $index, 'robots_index' => true,
            ]);
        }
    }

    private function seedReservations(): void
    {
        $areaId = DB::table('areas')->orderBy('id')->value('id');
        $plans = [
            ['DB-MAU001', 'Trần Văn Bình', 1, 19, 6, 'Sinh nhật bạn, cần bàn gần cửa sổ.', 'confirmed'],
            ['DB-MAU002', 'Nguyễn Thị Mai', 0, 15, 2, null, 'pending'],
            ['DB-MAU003', 'Công ty Hòa Phát (họp nhóm)', 2, 9, 8, 'Cần ổ điện và bảng trắng.', 'pending'],
            ['DB-MAU004', 'Lê Hoàng Nam', -1, 18, 4, null, 'no_show'],
        ];
        foreach ($plans as $index => [$code, $name, $dayOffset, $hour, $guests, $note, $status]) {
            $this->ensure('reservations', ['code' => $code], [
                'name' => $name, 'phone' => '0900 000 3'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'reserved_at' => $this->today->addDays($dayOffset)->setTime($hour, 0), 'guests' => $guests, 'area_id' => $areaId,
                'note' => $note, 'status' => $status, 'branch_id' => $this->branchId,
                'handled_by' => $status === 'pending' ? null : $this->ownerId, 'handled_at' => $status === 'pending' ? null : now(),
                'no_show_at' => $status === 'no_show' ? $this->today->addDays($dayOffset)->setTime($hour, 30) : null,
            ]);
        }
    }

    private function seedDeliveryZones(): void
    {
        foreach ([['Dưới 2 km', 'Các phường lân cận', 10000], ['2–5 km', 'Nội quận', 20000], ['5–8 km', 'Quận lân cận', 30000]] as [$name, $description, $fee]) {
            $this->ensure('delivery_zones', ['name' => $name], ['description' => $description, 'fee' => $fee, 'active' => true]);
        }
    }

    private function seedAssetsAndDebts(): void
    {
        $assets = [
            ['TS-MAU-01', 'Máy pha espresso 2 group', 'espresso_machine', 85000000, 18, 'Quầy bar'],
            ['TS-MAU-02', 'Máy xay cà phê', 'grinder', 12000000, 18, 'Quầy bar'],
            ['TS-MAU-03', 'Tủ mát 2 cánh', 'refrigerator', 15000000, 12, 'Kho sau'],
            ['TS-MAU-04', 'Máy làm đá 60 kg', 'ice_maker', 22000000, 10, 'Kho sau'],
            ['TS-MAU-05', 'Bộ bàn ghế gỗ (10 bộ)', 'furniture', 30000000, 18, 'Sảnh & sân trong'],
        ];
        foreach ($assets as [$code, $name, $category, $cost, $monthsAgo, $location]) {
            $this->ensure('business_assets', ['code' => $code], [
                'name' => $name, 'category' => $category, 'acquired_on' => $this->today->subMonths($monthsAgo)->toDateString(),
                'in_service_on' => $this->today->subMonths($monthsAgo)->toDateString(), 'quantity' => 1, 'cost' => $cost,
                'residual_value' => (int) round($cost * 0.1), 'status' => 'in_use', 'location' => $location, 'branch_id' => $this->branchId,
                'useful_life_months' => 60, 'maintenance_interval_days' => in_array($category, ['espresso_machine', 'grinder', 'ice_maker'], true) ? 90 : null,
                'note' => 'Tài sản mẫu',
            ]);
        }

        foreach ([
            ['CN-MAU-01', 'Cà phê Đắk Lắk Xanh', 'payable', 4500000, 1500000, 7, 'Còn nợ lô hạt tháng trước.'],
            ['CN-MAU-02', 'Công ty Hòa Phát (tiệc tất niên)', 'receivable', 3200000, 0, 14, 'Khách công ty thanh toán sau sự kiện.'],
        ] as [$ref, $party, $kind, $amount, $paid, $dueInDays, $note]) {
            $this->ensure('business_debts', ['document_ref' => $ref], [
                'party_name' => $party, 'kind' => $kind, 'amount' => $amount, 'paid_amount' => $paid,
                'due_on' => $this->today->addDays($dueInDays)->toDateString(), 'status' => 'open', 'note' => $note.' (công nợ mẫu)',
                'created_by' => $this->ownerId, 'approved_by' => $this->ownerId, 'approved_at' => now(), 'branch_id' => $this->branchId,
            ]);
        }
    }
}
