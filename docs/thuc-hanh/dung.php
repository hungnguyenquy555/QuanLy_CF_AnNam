<?php

/**
 * Dựng dữ liệu cho bản thực hành.
 *   php dung.php mau        dựng lại từ đầu bộ dữ liệu gốc: thực đơn, bàn, kho, nhân viên
 *   php dung.php 1..7       chép bộ gốc rồi bày sẵn tình huống cho chương đó, ghi vào du-lieu/bai.sqlite
 */
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/chung.php';
$viec = $argv[1] ?? 'mau';
$chuong = (int) $viec;
$goc = duongDan('du-lieu/goc.sqlite');
$dich = duongDan($viec === 'mau' ? 'du-lieu/goc-moi.sqlite' : 'du-lieu/bai-moi.sqlite');
if (! is_dir(duongDan('du-lieu'))) {
    mkdir(duongDan('du-lieu'), 0777, true);
}
foreach (['', '-wal', '-shm', '-journal'] as $duoi) {
    @unlink($dich.$duoi);
}
if ($viec === 'mau') {
    touch($dich);
} else {
    copy($goc, $dich) || exit("Chua co bo du lieu goc\n");
}
datMoiTruong($dich);
require maNguon().'/vendor/autoload.php';
$app = require maNguon().'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
chanDuLieuThat();

const NHAN_VIEN = [
    ['owner', 'Chủ quán', 'chuquan'], ['cashier', 'Lan (thu ngân)', 'lan'], ['barista', 'Minh (pha chế)', 'minh'],
    ['manager', 'Hương (quản lý)', 'huong'], ['warehouse', 'Dũng (thủ kho)', 'dung'], ['waiter', 'Mai (phục vụ)', 'mai'],
];

if ($viec === 'mau') {
    Artisan::call('migrate', ['--force' => true]);
    foreach (NHAN_VIEN as [$vai, $ten, $ma]) {
        DB::table('users')->updateOrInsert(['email' => $ma.'@thuchanh.test'], [
            'name' => $ten, 'role' => $vai, 'active' => true, 'password' => Hash::make('thuchanh'),
            'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    foreach ([
        'shop_name' => 'An Nam Café · THỰC HÀNH', 'shop_address' => '102 Phố Cà Phê, Hà Nội', 'shop_phone' => '0900 000 000',
        'opening_hours' => '00:00 – 23:59', 'open_time' => '00:00', 'close_time' => '23:59', 'bank_bin' => '970422', 'bank_name' => 'MB Bank',
        'bank_account_number' => '0000000000', 'bank_account_name' => 'AN NAM CAFE',
    ] as $khoa => $giaTri) {
        DB::table('settings')->updateOrInsert(['key' => $khoa], ['value' => $giaTri, 'created_at' => now(), 'updated_at' => now()]);
    }
    foreach (['DemoCafeSeeder', 'SampleShopSeeder', 'SampleBusinessSeeder'] as $gieo) {
        Artisan::call('db:seed', ['--class' => $gieo, '--force' => true]);
    }
    $tomTat = 'Bo du lieu goc: '.DB::table('products')->count().' mon, '.DB::table('ingredients')->count().' nguyen lieu, '
        .DB::table('cafe_tables')->whereNull('deleted_at')->count().' ban, '.DB::table('users')->count()." nhan vien\n";
    DB::disconnect();
    // Mỗi lần dựng là một tệp mới tinh: chạy lại bộ gieo trên dữ liệu cũ sẽ nhân đôi thực đơn.
    rename($dich, $goc) || exit("Chua thay duoc bo du lieu goc\n");
    echo $tomTat;
    exit(0);
}

/* ---------- Bày tình huống bằng chính các thao tác của web ---------- */
$app->instance('middleware.disable', true);
$http = $app->make(HttpKernel::class);
$phien = $app['session']->driver();
$phien->start();
$nguoi = fn (string $ma): User => User::where('email', $ma.'@thuchanh.test')->firstOrFail();
$gui = function (?User $ai, string $duong, array $duLieu = [], string $cach = 'POST') use ($app, $http, $phien) {
    $phien->forget('errors');
    $yeuCau = Request::create($duong, $cach, $duLieu);
    $yeuCau->setLaravelSession($phien);
    $app['auth']->forgetGuards();
    if ($ai !== null) {
        Auth::guard('web')->setUser($ai);
        Auth::shouldUse('web');
    }
    $traLoi = $http->handle($yeuCau);
    $loi = $phien->get('errors');
    if ($traLoi->getStatusCode() >= 400 || $loi) {
        throw new RuntimeException($duong.' -> '.$traLoi->getStatusCode().' '.($loi ? json_encode($loi->all(), JSON_UNESCAPED_UNICODE) : Str::limit(strip_tags($traLoi->getContent()), 300)));
    }

    return $traLoi;
};
$lucNay = Carbon::now();
$dauNgay = $lucNay->copy()->startOfDay()->addMinute();
$luc = fn (int $phutTruoc): Carbon => tap($lucNay->copy()->subMinutes($phutTruoc)->max($dauNgay), fn (Carbon $t) => Carbon::setTestNow($t));
$mon = function (string $ten, int $sl = 1, array $them = []): array {
    $sp = DB::table('products')->where('name', $ten)->first() ?? throw new RuntimeException("Khong co mon $ten");
    $dong = ['product_id' => $sp->id, 'quantity' => $sl];
    if ($co = DB::table('product_sizes')->where('product_id', $sp->id)->orderBy('sort_order')->value('id')) {
        $dong['size_id'] = $co;
    }
    if (isset($them['topping'])) {
        $dong['topping_ids'] = [DB::table('product_toppings')->where('product_id', $sp->id)->where('name', $them['topping'])->value('id')];
    }
    if (isset($them['chon'])) {
        $dong['option_value_ids'] = DB::table('option_values')->whereIn('name', $them['chon'])->pluck('id')->all();
    }

    return $dong;
};
$ban = fn (string $ten): object => DB::table('cafe_tables')->where('name', $ten)->whereNull('deleted_at')->first() ?? throw new RuntimeException("Khong co $ten");
$lan = $nguoi('lan');
$minh = $nguoi('minh');
$khoa = fn (): string => (string) Str::uuid();
/** Gọi món tại quầy cho một bàn rồi đẩy tới bước: cho | pha | xong | giao; trả về mã lượt gọi. */
$goiMon = function (string $tenBan, array $dong, string $den, int $phutTruoc) use ($gui, $ban, $lan, $minh, $khoa, $luc): int {
    $luc($phutTruoc);
    $gui($lan, '/staff/tables/'.$ban($tenBan)->id.'/order', ['request_key' => $khoa(), 'items' => $dong]);
    $luot = (int) DB::table('order_batches')->max('id');
    $buoc = array_search($den, ['cho', 'pha', 'xong', 'giao'], true);
    if ($buoc >= 1) {
        $luc(max(0, $phutTruoc - 1));
        $gui($minh, "/staff/batches/$luot/advance", ['status' => 'preparing']);
    }
    if ($buoc >= 2) {
        $luc(max(0, $phutTruoc - 5));
        $gui($minh, "/staff/batches/$luot/advance", ['status' => 'ready']);
    }
    if ($buoc >= 3) {
        $luc(max(0, $phutTruoc - 6));
        foreach (DB::table('order_items')->where('order_batch_id', $luot)->pluck('id') as $monId) {
            $gui($lan, "/staff/items/$monId/status", ['status' => 'served']);
        }
    }

    return $luot;
};
$donCua = fn (int $luot): int => (int) DB::table('order_batches')->where('id', $luot)->value('order_id');
$thuTien = function (int $don, string $cach, int $tien, int $phutTruoc) use ($gui, $lan, $khoa, $luc): void {
    $luc($phutTruoc);
    $gui($lan, "/staff/orders/$don/pay", ['method' => $cach, 'amount' => $tien, 'request_key' => $khoa(), 'transfer_verified' => '1']);
};

// Lan mở ca buổi sáng với 500.000 đ tiền lẻ.
$luc(150);
$gui($lan, '/staff/shift/open', ['opening_cash' => 500000]);

// Hai bàn đang ngồi cho giống quán đang bán.
$goiMon('Bàn 203', [$mon('Trà đào cam sả/cam quế', 2)], 'giao', 50);
$goiMon('Sân 02', [$mon('Cà phê bạc xỉu'), $mon('Matcha latte Machiato')], 'giao', 40);

// Từ chương 3 trở đi: đơn bàn 102 của chương 2 đã xong, 113.000 đ tiền mặt đã nằm trong két.
if ($chuong >= 3) {
    $luot = $goiMon('Bàn 102', [
        $mon('Cà phê kem muối', 2, ['chon' => ['70%']]),
        $mon('Capuchino/latte', 1, ['topping' => 'Kem muối']),
    ], 'giao', 35);
    $thuTien($donCua($luot), 'cash', 113000, 12);
}
if (is_file(__DIR__."/canh-$chuong.php")) {
    require __DIR__."/canh-$chuong.php";
}
Carbon::setTestNow();
DB::table('sessions')->delete();
DB::disconnect();
echo "Chuong $chuong da san sang\n";
