<?php

/**
 * Sinh dữ liệu mẫu cho bản thử, điền tiếp từ lần sinh trước đến lúc này.
 * Mọi đơn, tiền, kho, ca, công đều đi qua đúng các thao tác của web (đồng hồ được chỉnh về đúng ngày giờ), nên số liệu luôn khớp nhau.
 * Làm trên một bản chép rồi mới thay vào, nên lỡ hỏng giữa chừng thì bản thử vẫn nguyên.
 */
use App\Models\User;
use App\Support\OrderLedger;
use App\Support\Website;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/chung.php';
const NGAY_DAU = '2026-12-05';
const NHAN_VIEN_MAU = [
    'demo.thungan@annam.test' => ['Lan (thu ngân)', 'cashier', 'Thu ngân', 'SANG', 27000],
    'demo.phache@annam.test' => ['Minh (pha chế)', 'barista', 'Pha chế', 'SANG', 26000],
    'mau.quanly@annam.test' => ['Hương (quản lý)', 'manager', 'Quản lý', 'CHIEU', 35000],
    'mau.thukho@annam.test' => ['Dũng (thủ kho)', 'warehouse', 'Thủ kho', 'SANG', 26000],
    'mau.phucvu@annam.test' => ['Mai (phục vụ)', 'waiter', 'Phục vụ', 'TOI', 24000],
];
const BAN_CHAY = ['Cà phê nâu/đen xay', 'Cà phê nâu/đen xay', 'Cà phê phin nóng/đá', 'Cà phê bạc xỉu', 'Cà phê bạc xỉu', 'Cà phê kem muối', 'Cà phê kem muối',
    'Trà đào cam sả/cam quế', 'Trà đào cam sả/cam quế', 'Trà chanh', 'Matcha latte Machiato', 'Capuchino/latte'];
const GIO_KHACH = [7, 7, 8, 8, 8, 9, 9, 10, 11, 13, 14, 14, 15, 16, 17, 19, 19, 20, 20, 20];
const CHI_KET = [['Mua đá viên', 60000], ['Mua chanh, gừng tươi', 85000], ['Gửi xe giao hàng', 30000], ['Mua khăn giấy', 75000]];

$batDau = microtime(true);
$that = choThu('du-lieu/thu.sqlite');
$dich = choThu('du-lieu/thu-moi.sqlite');
foreach (['', '-wal', '-shm', '-journal'] as $duoi) {
    @unlink($dich.$duoi);
}
(new PDO("sqlite:$that", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec("vacuum into '$dich'");
datMoiTruongThu($dich);
require maNguonThu().'/vendor/autoload.php';
$app = require maNguonThu().'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
chanNgoaiBanThu();
DB::statement('PRAGMA synchronous = OFF');
DB::statement('PRAGMA journal_mode = MEMORY');

/* ---------- Công cụ chung ---------- */
$app->instance('middleware.disable', true);
$http = $app->make(HttpKernel::class);
$phien = $app['session']->driver();
$phien->start();
$gui = function (?User $ai, string $duong, array $duLieu = []) use ($app, $http, $phien) {
    $phien->forget('errors');
    $yeuCau = Request::create($duong, 'POST', $duLieu + ['idempotency_key' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()]);
    $yeuCau->setLaravelSession($phien);
    $app['auth']->forgetGuards();
    if ($ai !== null) {
        Auth::guard('web')->setUser($ai);
        Auth::shouldUse('web');
    }
    $traLoi = $http->handle($yeuCau);
    $loi = $phien->get('errors');
    if ($traLoi->getStatusCode() >= 400 || $loi) {
        throw new RuntimeException($duong.' -> '.$traLoi->getStatusCode().' '.($loi ? json_encode($loi->all(), JSON_UNESCAPED_UNICODE) : ($traLoi->exception?->getMessage() ?? '')));
    }

    return $traLoi;
};
$loiGap = [];
$thu = function (string $viec, callable $lam) use (&$loiGap) {
    try {
        return $lam();
    } catch (Throwable $e) {
        $dong = $viec.': '.Str::limit($e->getMessage(), 220);
        $loiGap[$dong] = ($loiGap[$dong] ?? 0) + 1;

        return null;
    }
};
$luc = fn (Carbon $t) => Carbon::setTestNow($t->copy());
$doc = fn (string $khoa): ?string => DB::table('settings')->where('key', $khoa)->value('value');
$ghi = fn (string $khoa, string $giaTri) => DB::table('settings')->updateOrInsert(['key' => $khoa], ['value' => $giaTri, 'created_at' => now(), 'updated_at' => now()]);
$tyLe = fn (int $phanTram): bool => mt_rand(1, 100) <= $phanTram;

// Tham số thứ hai (giờ giả định) chỉ dùng khi chạy thử với "xem".
$thucTe = ($argv[1] ?? '') === 'xem' && isset($argv[2]) ? Carbon::parse($argv[2]) : Carbon::now();
$moc = Carbon::parse($doc('ban_thu_den_luc') ?? NGAY_DAU.' 00:00:00');
mt_srand(crc32($moc->toDateTimeString()));

/* ---------- Nhân viên mẫu ---------- */
foreach (NHAN_VIEN_MAU as $email => [$ten, $vai, $viTri, , $luong]) {
    if (! DB::table('users')->where('email', $email)->exists()) {
        User::query()->forceCreate(['name' => $ten, 'email' => $email, 'password' => Hash::make(Str::random(48)), 'role' => $vai, 'active' => true]);
    }
    $id = (int) DB::table('users')->where('email', $email)->value('id');
    DB::table('users')->where('id', $id)->update(['name' => $ten]);
    if (! DB::table('employees')->where('user_id', $id)->exists()) {
        DB::table('employees')->insert(['code' => sprintf('NV-%04d', $id), 'user_id' => $id, 'branch_id' => DB::table('branches')->value('id'), 'full_name' => $ten, 'hire_date' => '2026-11-01',
            'position' => $viTri, 'department' => $vai, 'employment_type' => 'part_time', 'hourly_rate' => $luong, 'shift_rate' => 0, 'monthly_salary' => 0, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }
}
$nguoi = fn (string $email): User => User::where('email', $email)->firstOrFail();
$chu = User::findOrFail(1);
$lan = $nguoi('demo.thungan@annam.test');
$minh = $nguoi('demo.phache@annam.test');
$mai = $nguoi('mau.phucvu@annam.test');

/* ---------- Món, bàn, ca, kho ---------- */
$mon = DB::table('products')->where('available', true)->whereNull('discontinued_at')->orderBy('id')->get()->values();
$monTheoTen = $mon->keyBy('name');
$coTheoMon = DB::table('product_sizes')->where('available', true)->orderBy('sort_order')->get()->groupBy('product_id');
$chonMon = function () use ($mon, $monTheoTen, $coTheoMon, $tyLe): array {
    $dong = [];
    for ($i = mt_rand(1, 3); $i > 0; $i--) {
        $sp = ($tyLe(65) ? $monTheoTen->get(BAN_CHAY[mt_rand(0, count(BAN_CHAY) - 1)]) : null) ?? $mon[mt_rand(0, $mon->count() - 1)];
        $co = $coTheoMon->get($sp->id);
        $dong[$sp->id] ??= ['product_id' => $sp->id, 'quantity' => $tyLe(72) ? 1 : 2] + ($co ? ['size_id' => $co[mt_rand(0, $co->count() - 1)]->id] : []);
    }

    return array_values($dong);
};
$banTrong = fn (): array => DB::table('cafe_tables as t')->whereNull('t.deleted_at')
    ->whereNotExists(fn ($q) => $q->from('table_sessions as s')->whereColumn('s.cafe_table_id', 't.id')->whereNull('s.closed_at'))->orderBy('t.id')->pluck('t.id')->all();
$caMo = fn (): ?object => DB::table('cash_shifts')->whereNull('closed_at')->orderByDesc('id')->first();
$tienDuKien = fn (object $ca): int => (int) $ca->opening_cash
    + (int) DB::table('payments')->where(['cash_shift_id' => $ca->id, 'method' => 'cash', 'status' => 'succeeded'])->sum('amount')
    - (int) DB::table('refunds')->where(['cash_shift_id' => $ca->id, 'method' => 'cash'])->sum('amount')
    + (int) DB::table('cash_movements')->where('cash_shift_id', $ca->id)->selectRaw("coalesce(sum(case when type = 'in' then amount else -amount end), 0) t")->value('t');
$chotCa = function (int $lech = 0) use ($caMo, $tienDuKien, $gui, $lan, $chu, $luc): void {
    if ($ca = $caMo()) {
        $luc(Carbon::parse($ca->opened_at)->setTime(22, 5)->max(Carbon::parse($ca->opened_at)->addMinute()));
        $gui($lan, "/pos/b06/$ca->id/close", ['counted_cash' => $tienDuKien($ca) + $lech, 'close_note' => $lech ? 'Trả nhầm tiền lẻ cho khách' : 'Đủ tiền']);
        $gui($chu, "/pos/b06/$ca->id/review", ['decision' => 'approve', 'note' => $lech ? 'Đã nhắc nhở' : 'Đã kiểm tra']);
    }
};
$nhapHang = function (Carbon $ngay, bool $dinhKy) use ($gui, $chu, $luc): void {
    $can = [];
    foreach (DB::table('ingredients')->orderBy('id')->get() as $nl) {
        $gia = (float) $nl->avg_cost > 0 ? (float) $nl->avg_cost : 1.0;
        $nguong = max((int) $nl->low_stock_milli, (float) $nl->avg_cost > 0 ? 1000 : 3_000_000) / 1000;
        $ton = ((int) $nl->stock_milli - (int) $nl->reserved_milli) / 1000;
        if ($ton < $nguong * ($dinhKy ? 7 : 1.5)) {
            $dongGoi = max(1, (int) $nl->purchase_factor);
            $soLuong = (int) ceil(($nguong * 7 - $ton) / $dongGoi) * $dongGoi;
            $can[] = ['ingredient_id' => $nl->id, 'quantity' => $soLuong, 'total_cost' => (int) round($soLuong * $gia)];
        }
    }
    $nhaCungCap = DB::table('suppliers')->orderBy('id')->pluck('id')->all();
    foreach (array_chunk($can, 12) as $n => $dong) {
        $luc($ngay->copy()->setTime(6, 5 + $n));
        $gui($chu, '/ops/c06/orders', ['supplier_id' => $nhaCungCap[$n % count($nhaCungCap)], 'due_on' => $ngay->copy()->addDays(14)->toDateString(), 'expected_on' => $ngay->toDateString(), 'note' => 'Nhập hàng tuần', 'lines' => $dong]);
        $don = (int) DB::table('purchase_orders')->max('id');
        $gui($chu, "/ops/c06/orders/$don/approve");
        $luc($ngay->copy()->setTime(6, 25 + $n));
        $gui($chu, "/ops/c06/orders/$don/receipts", ['warehouse_id' => DB::table('warehouses')->value('id'), 'post_now' => '1',
            'lines' => DB::table('purchase_order_lines')->where('purchase_order_id', $don)->get()->map(fn ($d) => ['purchase_order_line_id' => $d->id, 'accepted_quantity' => $d->quantity_milli / 1000,
                'lot_code' => 'LO-'.$ngay->format('dm').'-'.$d->ingredient_id, 'expires_on' => $ngay->copy()->addDays(60)->toDateString()])->all()]);
    }
};

/* ---------- Một đơn, đi tới đâu thì dừng ở đó: 0 chờ pha, 1 đang pha, 2 pha xong, 3 đã mang ra, 4 đã thu tiền ---------- */
$phaToi = function (int $don, Carbon $goc, int $buoc) use ($gui, $lan, $minh, $luc): void {
    foreach (DB::table('order_batches')->where('order_id', $don)->whereNotIn('status', ['rejected', 'cancelled'])->orderBy('id')->get() as $luot) {
        if ($luot->status === 'pending') {
            $luc($goc);
            $gui($lan, "/staff/batches/$luot->id/confirm");
        }
        $tt = fn (string $la): bool => DB::table('order_items')->where('order_batch_id', $luot->id)->where('status', $la)->exists();
        if ($buoc >= 1 && $tt('pending')) {
            $luc($goc->copy()->addMinutes(mt_rand(1, 3)));
            $gui($minh, "/staff/batches/$luot->id/advance", ['status' => 'preparing']);
        }
        if ($buoc >= 2 && $tt('preparing')) {
            $luc($goc->copy()->addMinutes(mt_rand(5, 9)));
            $gui($minh, "/staff/batches/$luot->id/advance", ['status' => 'ready']);
        }
        if ($buoc >= 3) {
            $luc($goc->copy()->addMinutes(10));
            foreach (DB::table('order_items')->where('order_batch_id', $luot->id)->where('status', 'ready')->pluck('id') as $monId) {
                $gui($lan, "/staff/items/$monId/status", ['status' => 'served']);
            }
        }
    }
};
$thuTien = function (int $don, Carbon $t) use ($gui, $lan, $luc, $tyLe): void {
    $luc($t);
    if ($tyLe(7)) {
        $gui($lan, "/staff/orders/$don/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Khách quen']);
    }
    $con = OrderLedger::summary(DB::table('orders')->find($don))['outstanding'];
    if ($con > 0) {
        $gui($lan, "/staff/orders/$don/pay", ['method' => $tyLe(55) ? 'cash' : 'transfer', 'amount' => $con, 'transfer_verified' => '1']);
    }
};
$taoDon = function (Carbon $t, ?int $ban, int $buoc) use ($gui, $lan, $luc, $chonMon, $phaToi, $thuTien): int {
    $luc($t);
    $gui($lan, $ban ? "/staff/tables/$ban/order" : '/staff/takeaway', ['items' => $chonMon()]);
    $don = (int) DB::table('order_batches')->orderByDesc('id')->value('order_id');
    $phaToi($don, $t, $buoc);
    if ($buoc >= 4) {
        $thuTien($don, $t->copy()->addMinutes($ban ? mt_rand(25, 70) : 12));
    }

    return $don;
};
$giaoHang = function (int $don, Carbon $t, string $den) use ($gui, $lan, $mai, $luc, $phaToi): void {
    $phieu = DB::table('deliveries')->where('order_id', $don)->first();
    $phaToi($don, $t, 2);
    if ($phieu->status === 'waiting' && $den !== 'cho') {
        $luc($t->copy()->addMinutes(12));
        $gui($lan, "/ops/c08/$phieu->id/assign", ['assigned_to' => $mai->id]);
        $gui($lan, "/ops/c08/$phieu->id/status", ['status' => 'dispatched', 'assigned_to' => $mai->id]);
    }
    if ($den === 'xong') {
        $luc($t->copy()->addMinutes(34));
        $phaiThu = OrderLedger::summary(DB::table('orders')->find($don))['outstanding'];
        $gui($lan, "/ops/c08/$phieu->id/status", ['status' => 'delivered', 'cod_received' => $phaiThu]);
        $luc($t->copy()->addMinutes(48));
        if (DB::table('orders')->where('id', $don)->value('status') === 'open') {
            $gui($lan, "/ops/c08/$phieu->id/reconcile", ['amount' => $phaiThu, 'received' => '1']);
        }
    }
};

/* ---------- Dọn những đơn lần trước để dở ---------- */
$coDoiNgay = $moc->diffInMinutes($thucTe) >= 90;
$dangDo = json_decode($doc('ban_thu_don_do') ?? '[]', true);
if ($coDoiNgay) {
    foreach ($dangDo as $don) {
        $thu("don do #$don", function () use ($don, $phaToi, $thuTien, $giaoHang) {
            $o = DB::table('orders')->find($don);
            if (! $o || $o->status !== 'open') {
                return;
            }
            $t = Carbon::parse($o->created_at);
            if (DB::table('deliveries')->where('order_id', $don)->exists()) {
                $giaoHang($don, $t, 'xong');
            } else {
                $phaToi($don, $t, 3);
                $thuTien($don, $t->copy()->addMinutes(40));
            }
        });
    }
    $dangDo = [];
}

/* ---------- Từng ngày: nhập hàng, mở ca, bán, chi lặt vặt, chốt ca ---------- */
for ($ngay = $moc->copy()->startOfDay(); $coDoiNgay && $ngay->toDateString() <= $thucTe->toDateString(); $ngay->addDay()) {
    $laHomNay = $ngay->isSameDay($thucTe);
    $tu = $ngay->copy()->setTime(6, 0)->max($moc);
    $den = $laHomNay ? $thucTe->copy()->subMinutes(75)->min($ngay->copy()->setTime(21, 0)) : $ngay->copy()->setTime(21, 0);
    if (($ca = $caMo()) && ! Carbon::parse($ca->opened_at)->isSameDay($ngay)) {
        $chotCa(Carbon::parse($ca->opened_at)->dayOfWeek === 2 ? -10000 : 0);
    }
    if ($laHomNay && $thucTe->hour < 7) {
        break;
    }
    if ($tu->hour < 7) {
        $thu('nhap hang '.$ngay->format('d/m'), fn () => $nhapHang($ngay, in_array($ngay->dayOfWeek, [1, 5], true)));
    }
    if (! $caMo()) {
        $luc($tu->copy()->max($ngay->copy()->setTime(6, 45)));
        $gui($lan, '/pos/b06/open', ['opening_cash' => 500000, 'confirm_count' => '1']);
    }
    $cacLuc = [];
    for ($i = (int) round(mt_rand(11, 15) * ($ngay->isWeekend() ? 1.35 : 1)); $i > 0; $i--) {
        $t = $ngay->copy()->setTime(GIO_KHACH[mt_rand(0, count(GIO_KHACH) - 1)], mt_rand(0, 59));
        if ($t->gt($tu) && $t->lte($den)) {
            $cacLuc[] = $t;
        }
    }
    sort($cacLuc);
    $ban = $banTrong();
    foreach ($cacLuc as $t) {
        $cho = $tyLe(78) && $ban ? array_splice($ban, mt_rand(0, count($ban) - 1), 1)[0] : null;
        $thu('don', fn () => $taoDon($t, $cho, 4));
    }
    $gioChi = $ngay->copy()->setTime(15, 20);
    if ($ngay->day % 2 === 0 && $gioChi->gt($tu) && $gioChi->lte($den)) {
        [$lyDo, $tien] = CHI_KET[intdiv($ngay->day, 2) % count(CHI_KET)];
        $luc($gioChi);
        $thu('chi ket', fn () => $gui($lan, '/pos/b06/'.$caMo()->id.'/movement', ['kind' => 'expense', 'amount' => $tien, 'reason' => $lyDo, 'category' => 'Chi lặt vặt']));
    }
}

/* ---------- Việc đang diễn ra lúc này: chỉ có trong giờ mở cửa ---------- */
$trongGio = $thucTe->hour >= 8 && $thucTe->hour < 21;
if ($coDoiNgay && $trongGio) {
    foreach ([[14, 0], [9, 1], [6, 2], [35, 3]] as [$phut, $buoc]) {
        $ban = $banTrong();
        $dangDo[] = $thu('don dang lam', fn () => $taoDon($thucTe->copy()->subMinutes($phut), $ban[mt_rand(0, count($ban) - 1)], $buoc));
    }
}
if ($trongGio && ! DB::table('deliveries')->whereIn('status', ['waiting', 'dispatched'])->exists()) {
    foreach ([['Anh Tuấn', '0900000002', '25 Phố Hoa Sữa', 26, 'duong'], ['Chị Hoa', '0900000004', '8 Ngõ Hoa Mai', 12, 'cho']] as [$ten, $sdt, $noi, $phut, $den]) {
        $dangDo[] = $thu('giao hang', function () use ($gui, $lan, $luc, $thucTe, $chonMon, $giaoHang, $ten, $sdt, $noi, $phut, $den) {
            $luc($thucTe->copy()->subMinutes($phut));
            $gui($lan, '/ops/c08/orders', ['items' => $chonMon(), 'recipient' => $ten, 'phone' => $sdt, 'address' => $noi, 'address_verified' => '1', 'delivery_zone_id' => DB::table('delivery_zones')->where('active', true)->orderBy('fee')->value('id')]);
            $don = (int) DB::table('deliveries')->orderByDesc('id')->value('order_id');
            $giaoHang($don, $thucTe->copy()->subMinutes($phut), $den);

            return $don;
        });
    }
}
if ($trongGio && ! DB::table('orders')->where('source', 'web')->where('status', 'open')->exists()) {
    $dangDo[] = $thu('don website', function () use ($gui, $luc, $thucTe, $monTheoTen, $coTheoMon) {
        $luc($thucTe->copy()->subMinutes(2));
        $sp = $monTheoTen->get('Cà phê bạc xỉu') ?? $monTheoTen->first();
        $co = $coTheoMon->get($sp->id)?->first();
        $gio = Website::pickupSlots(CarbonImmutable::now())[1] ?? null;
        $gui(null, '/dat-mon', ['items' => [['product_id' => $sp->id, 'quantity' => 2] + ($co ? ['size_id' => $co->id] : [])], 'name' => 'Chị Thảo', 'phone' => '0900000001',
            'pickup_at' => $gio?->format('Y-m-d H:i'), 'pay_method' => 'cash', 'expected_total' => 2 * (int) ($co->price ?? $sp->price)]);

        return (int) DB::table('orders')->where('source', 'web')->max('id');
    });
}

/* ---------- Đặt bàn tối nay và ngày mai ---------- */
foreach ([['Anh Quân', '0900000005', 0, 19, 4, 'Ngồi trong nhà'], ['Chị Ngân', '0900000006', 1, 18, 6, 'Sinh nhật, xin bàn gần cửa sổ']] as [$ten, $sdt, $themNgay, $gio, $khach, $ghiChu]) {
    $den = $thucTe->copy()->addDays($themNgay)->setTime($gio, 0);
    if ($den->gt($thucTe->copy()->addHour()) && ! DB::table('reservations')->where('phone', $sdt)->where('reserved_at', '>', $thucTe)->exists()) {
        $luc($thucTe->copy()->subMinutes(20));
        $thu('dat ban', fn () => $gui($lan, '/ops/c07/bookings', ['name' => $ten, 'phone' => $sdt, 'reserved_at' => $den->format('Y-m-d H:i'), 'guests' => $khach, 'note' => $ghiChu]));
    }
}

/* ---------- Lịch làm và chấm công của nhân viên mẫu ---------- */
$caLam = DB::table('work_shifts')->get()->keyBy('code');
foreach (array_keys(NHAN_VIEN_MAU) as $thuTu => $email) {
    $ai = $nguoi($email);
    $ca = $caLam->get(NHAN_VIEN_MAU[$email][3]);
    if (! $ca) {
        continue;
    }
    if ($mo = DB::table('attendance_records')->where('user_id', $ai->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->first()) {
        $ra = Carbon::parse($mo->work_date.' '.$ca->end_time)->addMinutes(mt_rand(1, 9));
        if ($ra->lte($thucTe)) {
            $luc($ra);
            $thu('ra ca', fn () => $gui($ai, '/mgmt/d06/attendance/check-out'));
        }
    }
    $daCo = DB::table('attendance_records')->where('user_id', $ai->id)->max('work_date');
    for ($ngay = Carbon::parse($daCo ?? '2026-11-30')->startOfDay()->addDay(); $ngay->toDateString() <= $thucTe->toDateString(); $ngay->addDay()) {
        if (($ngay->dayOfYear + $thuTu) % 7 === 0) {
            continue;
        }
        if (! DB::table('work_schedules')->where('user_id', $ai->id)->where('work_date', $ngay->toDateString())->exists()) {
            $luc($ngay->copy()->subDay()->setTime(18, 0));
            $thu('xep lich', fn () => $gui($chu, '/mgmt/d06/schedules', ['user_id' => $ai->id, 'work_shift_id' => $ca->id, 'work_date' => $ngay->toDateString(), 'status' => 'scheduled']));
        }
        $vao = Carbon::parse($ngay->toDateString().' '.$ca->start_time)->addMinutes($tyLe(8) ? mt_rand(12, 19) : mt_rand(-9, 3));
        if ($vao->gt($thucTe)) {
            continue;
        }
        $luc($vao);
        $thu('vao ca', fn () => $gui($ai, '/mgmt/d06/attendance/check-in'));
        $ra = Carbon::parse($ngay->toDateString().' '.$ca->end_time)->addMinutes(mt_rand(1, 9));
        if ($ra->lte($thucTe)) {
            $luc($ra);
            $thu('ra ca', fn () => $gui($ai, '/mgmt/d06/attendance/check-out'));
        }
    }
}

/* ---------- Bảng lương tháng này: đơn giá theo giờ, để ở dạng nháp cho chủ quán xem và duyệt ---------- */
$luc($thucTe);
foreach (NHAN_VIEN_MAU as $email => [, , , , $luong]) {
    $id = $nguoi($email)->id;
    if (! DB::table('payroll_employee_rules')->where('user_id', $id)->exists()) {
        $thu('don gia luong', fn () => $gui($chu, '/mgmt/d07/rules/rates', ['user_id' => $id, 'pay_basis' => 'hourly', 'hourly_rate' => $luong, 'effective_date' => '2026-11-01']));
    }
}
$bangLuong = DB::table('payroll_runs')->where('period', $thucTe->format('Y-m'))->first();
if (! $bangLuong) {
    $thu('bang luong', fn () => $gui($chu, '/mgmt/d07/runs', ['period' => $thucTe->format('Y-m'), 'note' => 'Bảng lương mẫu']));
} elseif ($bangLuong->status === 'draft') {
    $thu('tinh lai luong', fn () => $gui($chu, "/mgmt/d07/runs/$bangLuong->id/recalculate"));
}

/* ---------- Thư khách gửi quán ---------- */
if (! DB::table('contact_messages')->exists()) {
    foreach ([['feedback', 'Chị Hà', '0900000007', 'Quán pha cà phê kem muối rất ngon, mong quán mở cửa sớm hơn vào cuối tuần.'], ['contact', 'Anh Phúc', '0900000008', 'Mình muốn đặt nước cho buổi họp 20 người sáng thứ Hai, quán báo giá giúp nhé.']] as [$loai, $ten, $sdt, $noiDung]) {
        $thu('thu khach', fn () => $gui(null, '/lien-he', ['kind' => $loai, 'name' => $ten, 'phone' => $sdt, 'message' => $noiDung]));
    }
}

/* ---------- Ghi mốc rồi thay vào bản thử ---------- */
Carbon::setTestNow();
$ghi('ban_thu_don_do', json_encode(array_values(array_filter(array_map('intval', $dangDo)))));
if ($coDoiNgay) {
    $ghi('ban_thu_den_luc', $thucTe->toDateTimeString());
}
$hong = DB::select('PRAGMA foreign_key_check');
$am = DB::table('ingredients')->where('stock_milli', '<', 0)->orWhere('reserved_milli', '<', 0)->count();
DB::disconnect();
echo 'Mat '.round(microtime(true) - $batDau, 1)." giay\n".($loiGap ? 'Chua lam duoc: '.json_encode($loiGap, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n" : '');
if ($hong || $am) {
    exit("Du lieu khong khop, giu nguyen ban thu cu.\n");
}
if (($argv[1] ?? '') === 'xem') {
    exit("Chi thu, chua thay vao ban thu.\n");
}
foreach (['-wal', '-shm', '-journal'] as $duoi) {
    @unlink($that.$duoi);
}
rename($dich, $that) || exit("Chua thay duoc tep, giu nguyen ban thu cu.\n");
echo "Ban thu da co du lieu mau den hom nay.\n";
