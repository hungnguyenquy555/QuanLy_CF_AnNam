<?php

/*
 * Công cụ của Skill "nhap-don-so-tay": đối chiếu trang sổ tay với đơn trên máy rồi nhập phần còn thiếu.
 *
 *   php so-tay.php doc  [2026-12-30]    đơn, tiền và ca két quanh ngày đó (chỉ đọc)
 *   php so-tay.php mon  [từ khóa ...]   món đang bán: tên, cỡ, giá, lựa chọn (chỉ đọc)
 *   php so-tay.php khop trang.json      nhóm nào đã có, nhóm nào phải hỏi, nhóm nào còn thiếu (chỉ đọc)
 *   php so-tay.php thu  trang.json      nhập thử trên bản sao dữ liệu, xong xóa bản sao
 *   php so-tay.php nhap trang.json      sao lưu, nhập thật, kiểm tra lại
 *
 * Đơn đi qua đúng mã của màn hình quầy, nên giá, kho, ca két, hóa đơn và nhật ký chạy như khi nhân viên bấm.
 * Cách viết trang.json: xem SKILL.md, bước 3.
 */

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Http\Controllers\CafeController;
use App\Http\Controllers\OrderController;
use App\Models\User;
use App\Support\CashDrawer;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

const SO_NGAY_TOI_DA = 7;     // sổ cũ hơn thì dừng: tháng đó có thể đã tính lương, đã báo cáo
const HAN_BAN_THU = 3600;     // nhập thật trong vòng một giờ sau khi thử
const BANG_GIU_NGUYEN = ['orders', 'order_batches', 'order_items', 'payments', 'refunds', 'cash_shifts', 'cash_movements',
    'cash_shift_adjustments', 'table_sessions', 'cafe_tables', 'products', 'product_sizes', 'customers'];

$goc = dirname(__DIR__, 4);
is_file("$goc/app/artisan") || dung("không thấy mã nguồn ở $goc/app");
$lenh = $argv[1] ?? '';

match ($lenh) {
    'doc' => lenhDoc($argv[2] ?? null),
    'mon' => lenhMon(implode(' ', array_slice($argv, 2))),
    'khop' => lenhKhop($argv[2] ?? ''),
    'thu' => lenhThu($argv[2] ?? ''),
    'nhap' => lenhNhap($argv[2] ?? ''),
    '_ghi' => ghi($argv[2], $argv[3], ($argv[4] ?? '') === 'that'),
    default => dung("lệnh không đúng. Dùng: doc, mon, khop, thu, nhap"),
};

// ---------------------------------------------------------------- Năm lệnh

function lenhDoc(?string $ngay): void
{
    moUngDung();
    $ngay = Carbon::parse($ngay ?? now()->toDateString())->toDateString();
    $mo = CashDrawer::current();
    echo 'Giờ máy ', now()->format('H:i d/m/Y'), ' | ', $mo ? "đang mở ca #{$mo->id}, đầu ca ".tien($mo->opening_cash) : 'chưa mở ca két', "\n";
    $don = donQuanhNgay($ngay);
    foreach (baNgay($ngay) as $d) {
        $cua = $don->where('ngay', $d);
        echo "\n== ", ngayViet($d), $d === $ngay ? ' (ngày cần nhập)' : '', ': ', $cua->count(), ' đơn, doanh thu ', tien(doanhThu($d)), ' | ', dongTien(tienThu($d)), "\n";
        foreach ($cua as $o) {
            echo "#{$o->id} {$o->gio}", $o->status === 'completed' ? '' : ' CHƯA XONG', ' ', tien($o->tong), ': ', tenMon($o->mon), ' | ', $o->thu ?: 'chưa thu', "\n";
        }
    }
    echo "\n== Ca két\n";
    foreach (DB::table('cash_shifts')->orderByDesc('id')->limit(3)->get() as $ca) {
        echo dongCa($ca), "\n";
    }
}

function lenhMon(string $tu): void
{
    moUngDung();
    $tu = array_filter(explode(' ', khongDau($tu)));
    $luaChon = [];
    foreach (thucDon() as $m) {
        if ($tu && ! collect($tu)->every(fn ($t) => str_contains(khongDau($m->name.' '.$m->category), $t))) {
            continue;
        }
        $co = $m->co->isEmpty() ? tien($m->price) : $m->co->map(fn ($c) => "$c->name ".tien($c->price))->implode(', ');
        $nhom = OrderItems::optionGroups([$m->id])->get($m->id, collect());
        $luaChon += $nhom->mapWithKeys(fn ($g) => [$g['name'] => $g['values']->pluck('name')->implode(' / ')])->all();
        echo "- {$m->name}: $co", $nhom->isEmpty() ? '' : ' | chọn '.$nhom->pluck('name')->implode(', '), $m->sold_out_reason ? ' | ĐANG HẾT' : '', "\n";
    }
    foreach ($luaChon as $ten => $giaTri) {
        echo "  $ten: $giaTri\n";
    }
}

function lenhKhop(string $tep): void
{
    moUngDung();
    $trang = xepNhom(docTrang($tep));
    inDoiChieu($trang);
    echo "\nKẾT LUẬN: ", ketLuan($trang), "\n";
}

function lenhThu(string $tep): void
{
    moUngDung();
    $trang = xepNhom(docTrang($tep));
    inDoiChieu($trang);
    phaiNhapDuoc($trang);
    $thuMuc = sys_get_temp_dir().DIRECTORY_SEPARATOR.'so-tay-'.bin2hex(random_bytes(6));
    mkdir($thuMuc);
    $banSao = $thuMuc.DIRECTORY_SEPARATOR.'ban-sao.sqlite';
    try {
        $nguon = new SQLite3(DB::connection()->getDatabaseName(), SQLITE3_OPEN_READONLY);
        $nguon->busyTimeout(5000);
        $dich = new SQLite3($banSao);
        $nguon->backup($dich) || dung('không chép được bản sao dữ liệu');
        $nguon->close();
        $dich->close();
        echo "\n== NHẬP THỬ trên bản sao, chưa ghi gì vào máy của quán\n";
        $xong = chayGhi($tep, $banSao, false);
    } finally {
        array_map('unlink', glob($thuMuc.DIRECTORY_SEPARATOR.'*'));
        rmdir($thuMuc);
    }
    $xong || dung('nhập thử chưa đạt, chưa được nhập thật');
    file_put_contents("$tep.da-thu", json_encode(['ma' => maTrang($tep), 'luc' => time()]));
    echo "ĐẠT. Trong một giờ tới có thể nhập thật bằng lệnh: nhap\n";
}

function lenhNhap(string $tep): void
{
    moUngDung();
    $trang = xepNhom(docTrang($tep));
    phaiNhapDuoc($trang);
    $thu = json_decode((string) @file_get_contents("$tep.da-thu"), true);
    ($thu['ma'] ?? '') === maTrang($tep) || dung('trang này chưa nhập thử, hoặc đã sửa sau khi thử. Chạy lệnh thu trước');
    time() - ($thu['luc'] ?? 0) <= HAN_BAN_THU || dung('lần nhập thử đã quá một giờ. Chạy lại lệnh thu');
    $csdl = DB::connection()->getDatabaseName();
    echo "== Sao lưu trước khi ghi\n";
    [$ra] = chay([PHP_BINARY, $GLOBALS['goc'].'/app/artisan', 'cafe:backup', '--keep=0', '--no-ansi']);
    echo trim($ra), "\n";
    str_contains($ra, 'Đã sao lưu và mở thử thành công') || dung('sao lưu không thành công nên không nhập');
    echo "\n== NHẬP THẬT\n";
    chayGhi($tep, $csdl, true) || dung('chưa nhập được đơn nào, dữ liệu giữ nguyên như trước');
    unlink("$tep.da-thu");
    $doc = new SQLite3($csdl, SQLITE3_OPEN_READONLY);
    echo 'Kiểm tra tệp dữ liệu: ', $doc->querySingle('pragma integrity_check'), ', lỗi liên kết: ', $doc->query('pragma foreign_key_check')->fetchArray() ? 'CÓ' : 'không', "\n";
}

// ---------------------------------------------------------------- Đọc trang sổ và đối chiếu

/** Đọc trang.json, tìm đúng món trên thực đơn và kiểm từng con số. */
function docTrang(string $tep): object
{
    is_file($tep) || dung("không thấy tệp $tep");
    $trang = json_decode(file_get_contents($tep)) ?? dung('tệp không đúng dạng JSON: '.json_last_error_msg());
    preg_match('/^\d{4}-\d\d-\d\d$/', $trang->ngay_ban ?? '') || dung('thiếu ngay_ban, dạng 2026-12-30');
    $cach = (int) Carbon::parse($trang->ngay_ban)->diffInDays(now()->startOfDay());
    ($cach >= 0 && $cach <= SO_NGAY_TOI_DA) || dung("ngày bán $trang->ngay_ban ở tương lai hoặc cũ hơn ".SO_NGAY_TOI_DA.' ngày. Việc này phải bàn riêng với chủ quán');
    ! empty($trang->nhom) || dung('trang chưa có nhóm món nào');
    $thucDon = thucDon();
    $sai = [];
    foreach ($trang->nhom as $k => $nhom) {
        $nhom->so = $k + 1;
        $nhom->ten ??= 'Nhóm '.$nhom->so;
        empty($nhom->mon) && $sai[] = "nhóm {$nhom->so}: chưa có món";
        foreach ($nhom->mon ?? [] as $m) {
            try {
                timMon($m, $thucDon);
            } catch (DomainException $loi) {
                $sai[] = "nhóm {$nhom->so}, món \"".($m->ten ?? '?').'": '.$loi->getMessage();
            }
        }
        $nhom->tong = collect($nhom->mon ?? [])->sum(fn ($m) => ($m->gia_may ?? 0) * $m->sl);
        $nhom->khac_don = array_map('intval', (array) ($nhom->khac_don ?? []));
    }
    $sai === [] || dung("trang sổ có chỗ phải sửa:\n- ".implode("\n- ", $sai)."\nXem tên và cỡ đúng bằng lệnh mon");

    return $trang;
}

function timMon(object $m, Collection $thucDon): void
{
    $sai = fn (string $viSao) => throw new DomainException($viSao);
    $m->sl = (int) ($m->sl ?? 1);
    ($m->sl >= 1 && $m->sl <= 20) || $sai('số lượng sai');
    $ten = mb_strtolower(trim($m->ten ?? '')) ?: $sai('thiếu tên món');
    $hop = $thucDon->filter(fn ($p) => mb_strtolower($p->name) === $ten);
    $hop = $hop->isNotEmpty() ? $hop : $thucDon->filter(fn ($p) => str_contains(mb_strtolower($p->name), $ten));
    $hop = $hop->isNotEmpty() ? $hop : $thucDon->filter(fn ($p) => str_contains(khongDau($p->name), khongDau($ten)));
    $hop->count() === 1 || $sai($hop->isEmpty() ? 'không có món nào đang bán tên như vậy' : 'trùng nhiều món: '.$hop->pluck('name')->implode(' / '));
    $mon = $hop->first();
    $co = $mon->co->when(isset($m->co), fn ($c) => $c->filter(fn ($x) => mb_strtolower($x->name) === mb_strtolower($m->co)));
    ($mon->co->isEmpty() || $co->count() === 1) || $sai('chọn cỡ trong '.$mon->co->map(fn ($c) => "$c->name ".tien($c->price))->implode(', '));
    ($mon->co->isNotEmpty() || ! isset($m->co)) || $sai('món này không có cỡ, bỏ "co" đi');
    $m->product_id = (int) $mon->id;
    $m->size_id = $co->isEmpty() ? null : (int) $co->first()->id;
    $m->ten_may = $mon->name;
    $m->co_may = $co->isEmpty() ? null : $co->first()->name;
    $m->gia_may = (int) ($co->isEmpty() ? $mon->price : $co->first()->price);
    $m->chon_id = [];
    foreach ((array) ($m->chon ?? []) as $chon) {
        $gia = OrderItems::optionGroups([$mon->id])->get($mon->id, collect())->flatMap(fn ($g) => $g['values'])->first(fn ($v) => khongDau($v['name']) === khongDau($chon));
        $m->chon_id[] = $gia['id'] ?? $sai("không có lựa chọn \"$chon\", hãy ghi vào ghi_chu");
    }
}

/** Mỗi đơn trên máy chỉ được khớp với một nhóm trong sổ, nên hai lượt mua giống nhau không bị coi là một. */
function xepNhom(object $trang): object
{
    $don = donQuanhNgay($trang->ngay_ban)->keyBy('id');
    $dung = [];
    foreach ($trang->nhom as $n) {
        $n->xep = null;
        if (isset($n->la_don)) {
            $la = array_map('intval', (array) $n->la_don);
            array_diff($la, $don->keys()->all()) === [] || dung("nhóm {$n->so}: không thấy đơn #".implode(', #', array_diff($la, $don->keys()->all())).' quanh ngày này');
            [$n->xep, $n->don] = ['co', array_map(fn ($id) => $don[$id], $la)];
            array_push($dung, ...$la);
        }
    }
    $ranh = function (object $n, bool $dungNgay) use ($don, $trang, &$dung) {   // &$dung: đơn vừa khớp xong thì nhóm sau không được khớp nữa
        return $don->filter(fn ($o) => ($o->ngay === $trang->ngay_ban) === $dungNgay && ! in_array($o->id, $dung) && ! in_array($o->id, $n->khac_don));
    };
    foreach ($trang->nhom as $n) {
        if (! $n->xep && $o = $ranh($n, true)->first(fn ($o) => giongHet($n, $o))) {
            [$n->xep, $n->don] = ['co', [$o]];
            $dung[] = $o->id;
        }
    }
    foreach ($trang->nhom as $n) {
        if ($n->xep) {
            continue;
        }
        $nghi = $ranh($n, false)->filter(fn ($o) => giongHet($n, $o))->values();
        $n->vi_sao = 'giống hệt đơn của ngày khác';
        if ($nghi->isEmpty()) {
            $conLai = $ranh($n, true);
            $manh = $conLai->filter(fn ($o) => monTrung($n, $o) === soMon($o));   // đơn nằm gọn trong nhóm: có thể nhân viên bấm tách
            $nghi = $conLai->filter(fn ($o) => ganGiong($n, $o))->merge($manh->sum(soMon(...)) * 2 >= soMon($n) ? $manh : [])->unique('id')->values();
            $n->vi_sao = 'có thể là cùng một lượt mua mà nhân viên bấm gộp, bấm tách hoặc bấm nhầm món';
        }
        [$n->xep, $n->don] = [$nghi->isEmpty() ? 'thieu' : 'hoi', $nghi->all()];
    }
    $trang->ca = caCuaNgay($trang);
    $trang->thua = $don->filter(fn ($o) => $o->ngay === $trang->ngay_ban && ! in_array($o->id, $dung))->values();

    return $trang;
}

function giongHet(object $n, object $o): bool
{
    $dem = fn ($mon, $khoa) => collect($mon)->groupBy($khoa)->map(fn ($x) => $x->sum('sl'))->sortKeys()->all();

    return $dem($n->mon, fn ($m) => $m->product_id.':'.$m->size_id) === $dem($o->mon, fn ($m) => $m->product_id.':'.$m->size_id)
        || $dem($n->mon, fn ($m) => khongDau($m->ten_may.'|'.$m->co_may)) === $dem($o->mon, fn ($m) => khongDau($m->ten_may.'|'.$m->co_may));
}

/** Thà hỏi thừa còn hơn nhập trùng: cùng số tiền, cả nhóm nằm trong đơn (bấm gộp), hoặc trùng từ nửa số món. */
function ganGiong(object $n, object $o): bool
{
    $trung = monTrung($n, $o);

    return $n->tong === $o->tong || ($trung > 0 && ($trung === soMon($n) || $trung * 2 >= max(soMon($n), soMon($o))));
}

/** Số món có trong cả hai, tính theo tên món. */
function monTrung(object $n, object $o): int
{
    $dem = fn (object $x) => collect($x->mon)->groupBy(fn ($m) => khongDau($m->ten_may))->map(fn ($y) => $y->sum('sl'));
    $don = $dem($o);

    return (int) $dem($n)->map(fn ($sl, $ten) => min($sl, $don[$ten] ?? 0))->sum();
}

function soMon(object $x): int
{
    return (int) collect($x->mon)->sum('sl');
}

function inDoiChieu(object $trang): void
{
    echo '== Trang sổ ngày ', ngayViet($trang->ngay_ban), "\n";
    foreach ($trang->nhom as $n) {
        $la = fn ($o) => "#{$o->id} (".ngayViet($o->ngay)." {$o->gio}, ".tien($o->tong).', '.tenMon($o->mon).')';
        echo "{$n->so}. ", ['co' => '[ĐÃ CÓ]', 'hoi' => '[PHẢI HỎI]', 'thieu' => '[CÒN THIẾU]'][$n->xep], " {$n->ten}: ", tenMon($n->mon), ' = ', tien($n->tong), "\n";
        if ($n->don) {
            echo '     ', $n->xep === 'co' ? 'là đơn ' : "{$n->vi_sao}: ", collect($n->don)->map($la)->implode('; '), "\n";
        }
        if (isset($n->so_ghi) && (int) $n->so_ghi !== $n->tong) {
            echo '     sổ ghi ', tien($n->so_ghi), ', giá trên máy ', tien($n->tong), ', lệch ', tien($n->so_ghi - $n->tong), "\n";
        }
        if ($n->xep === 'thieu' && ! isset($n->thu)) {
            echo "     chưa biết khách trả bằng gì\n";
        }
    }
    foreach ($trang->thua as $o) {
        echo "Máy có, sổ không có: #{$o->id} {$o->gio} ", tien($o->tong), ' ', tenMon($o->mon), ' | ', $o->thu ?: 'chưa thu', "\n";
    }
    $them = collect($trang->nhom)->where('xep', 'thieu');
    $thu = tienThu($trang->ngay_ban);
    $co = doanhThu($trang->ngay_ban);
    echo "\n== Tiền\n", 'Máy đang có ', tien($co), ' | sẽ nhập thêm ', $them->count(), ' đơn, ', tien($them->sum('tong')), ' | cả ngày thành ', tien($co + $them->sum('tong')), "\n";
    inLech($trang, $co + $them->sum('tong'));
    $cong = fn (string $c) => $thu[$c] + $them->sum(fn ($n) => (int) ($n->thu->$c ?? 0));
    echo 'Khách trả, tính cả phần sẽ nhập: ', dongTien(['tien_mat' => $cong('tien_mat'), 'chuyen_khoan' => $cong('chuyen_khoan')]), "\n";
    if (isset($trang->chuyen_khoan_ca_ngay)) {
        echo 'Ngân hàng nhận ', tien($trang->chuyen_khoan_ca_ngay), ': ', lech($trang->chuyen_khoan_ca_ngay - $cong('chuyen_khoan')), "\n";
    }
    if ($trang->ca) {
        $phaiCo = CashDrawer::summary($trang->ca)['expected'] + $them->sum(fn ($n) => (int) ($n->thu->tien_mat ?? 0));
        $dem = $trang->tien_dem_trong_ket ?? $trang->ca->counted_cash;
        echo "Ca #{$trang->ca->id} (", $trang->ca->status === 'open' ? 'đang mở' : 'ĐÃ CHỐT', '): sau khi nhập két phải có ', tien($phaiCo), isset($dem) ? ', đếm được '.tien($dem).', '.lech($dem - $phaiCo) : '', "\n";
    }
}

/** Sổ và máy lệch nhau thì phải nói được lệch vì đâu, từng khoản một. */
function inLech(object $trang, int $may): void
{
    $nhom = collect($trang->nhom);
    $ghi = fn ($n) => (int) ($n->so_ghi ?? $n->tong);
    $khacNgay = $nhom->filter(fn ($n) => $n->xep === 'co' && collect($n->don)->every(fn ($o) => $o->ngay !== $trang->ngay_ban));
    $khoan = [
        'nhóm '.$khacNgay->pluck('so')->implode(', ').' tính là đơn của ngày khác' => $khacNgay->sum($ghi),
        'nhóm '.$nhom->where('xep', 'hoi')->pluck('so')->implode(', ').' còn phải hỏi' => $nhom->where('xep', 'hoi')->sum($ghi),
        'giá trong sổ khác giá trên máy' => $nhom->reject(fn ($n) => $n->xep === 'hoi' || $khacNgay->contains($n))->sum(fn ($n) => $ghi($n) - $n->tong),
        'đơn máy có mà sổ không có' => -$trang->thua->sum('tong'),
    ];
    $so = $nhom->sum($ghi);
    $khoan['chưa rõ vì sao, phải xem lại'] = $so - $may - array_sum($khoan);
    echo 'Sổ cộng cả trang ', tien($so), ', so với máy: ', $so === $may ? 'khớp' : 'lệch '.tien($so - $may).', gồm '.collect($khoan)->filter()->map(fn ($t, $k) => "$k ".tien($t))->implode('; '), "\n";
}

function ketLuan(object $trang): string
{
    $so = fn ($n) => $n->pluck('so')->implode(', ');
    [$hoi, $them] = [collect($trang->nhom)->where('xep', 'hoi'), collect($trang->nhom)->where('xep', 'thieu')];
    $chuaTra = $them->reject(fn ($n) => isset($n->thu));

    return match (true) {
        $hoi->isEmpty() && $them->isEmpty() => 'mọi nhóm trong sổ đã có trên máy, không còn gì để nhập.',
        $hoi->isEmpty() && $chuaTra->isEmpty() => 'đã đủ thông tin, chạy tiếp lệnh thu.',
        default => 'cần hỏi chủ quán trước khi nhập.'.($hoi->isEmpty() ? '' : " Nhóm {$so($hoi)}: có phải lượt mua đã bấm trên máy không, bán ngày nào.").($chuaTra->isEmpty() ? '' : " Nhóm {$so($chuaTra)}: khách trả bằng gì."),
    };
}

/** Chỉ cho nhập khi mọi chỗ nghi ngờ đã được chủ quán trả lời. */
function phaiNhapDuoc(object $trang): void
{
    $nhom = collect($trang->nhom);
    $hoi = $nhom->where('xep', 'hoi');
    $hoi->isEmpty() || dung('nhóm '.$hoi->pluck('so')->implode(', ').' phải hỏi chủ quán. Cùng một lượt mua thì ghi "la_don": số đơn; lượt mua khác thì ghi "khac_don": [số đơn]');
    $them = $nhom->where('xep', 'thieu');
    if ($them->isEmpty()) {
        echo "\nXONG: ", ketLuan($trang), "\n";
        exit(0);
    }
    $trang->ca || dung('không xác định được ca két của ngày này. Ghi "ca": số ca, hoặc nhờ chủ quán mở ca trước');
    foreach ($them as $n) {
        $mat = (int) ($n->thu->tien_mat ?? 0);
        $ck = (int) ($n->thu->chuyen_khoan ?? 0);
        ($mat >= 0 && $ck >= 0 && $mat + $ck === $n->tong) || dung("nhóm {$n->so}: tiền khách trả ".tien($mat + $ck).' không bằng tiền món '.tien($n->tong));
    }
}

// ---------------------------------------------------------------- Ghi đơn (chạy trong tiến trình riêng)

function ghi(string $tep, string $csdl, bool $that): void
{
    moUngDung(false);
    $dang = DB::connection()->getDatabaseName();
    realpath($dang) === realpath($csdl) || dung("sai cơ sở dữ liệu: $dang");
    ($that || realpath($dang) !== realpath($GLOBALS['goc'].'/app/database/database.sqlite')) || dung('nhập thử không được chạy trên dữ liệu thật');
    // Đơn cũ thì không in phiếu, không bật két: thay bộ in bằng một bộ không làm gì.
    app()->instance(ReceiptPrinter::class, new class
    {
        public function __call(string $ten, array $doiSo): void {}
    });
    $chu = User::query()->where('role', 'owner')->where('active', true)->get();
    $chu->count() === 1 || dung('cần đúng một tài khoản chủ quán đang hoạt động, đang có '.$chu->count());
    Auth::guard('web')->setUser($chu->first());   // chỉ trong tiến trình này, không đăng nhập
    $luc = microtime(true);
    $lenhIn = DB::table('print_jobs')->count();
    try {
        $ketQua = DB::transaction(fn () => ghiCacDon($tep));
    } catch (Throwable $loi) {
        Carbon::setTestNow();
        dung($loi->getMessage().' ('.basename($loi->getFile()).':'.$loi->getLine().')');
    }
    foreach ($ketQua as $dong) {
        echo $dong, "\n";
    }
    if (DB::table('print_jobs')->count() !== $lenhIn) {   // phần in chạy sau khi lưu nên phải đếm lại ở đây
        $that ? print("CẢNH BÁO: đơn đã lưu đúng nhưng có lệnh in phát sinh, xem lại máy in.\n") : dung('có lệnh in phát sinh');
    }
    printf("Xong trong %.1f giây.\n", microtime(true) - $luc);
}

/** @return list<string> các dòng báo kết quả */
function ghiCacDon(string $tep): array
{
    $trang = xepNhom(docTrang($tep));   // đối chiếu lại ngay lúc ghi, phòng khi quán vừa bấm thêm đơn
    phaiNhapDuoc($trang);
    [$ngay, $ca, $chu, $gioThat] = [$trang->ngay_ban, $trang->ca, (int) Auth::id(), now()];
    $them = collect($trang->nhom)->where('xep', 'thieu')->values();
    $khoa = fn (object $n, string $gi) => Uuid::uuid5(Uuid::NAMESPACE_URL, "so-tay/$ngay/{$n->so}/{$n->ten}/".json_encode(collect($n->mon)->map(fn ($m) => [$m->product_id, $m->size_id, $m->sl]))."/$gi")->toString();
    DB::table('order_batches')->whereIn('request_key', $them->map(fn ($n) => $khoa($n, 'mon')))->exists() && dungLai('có nhóm từng được nhập trước đây mà đơn nay không còn, có thể đã bị hủy trên web. Phải hỏi chủ quán');

    $truoc = ['dong' => chupDong(), 'dt' => collect(baNgay($ngay))->mapWithKeys(fn ($d) => [$d => doanhThu($d)]), 'in' => DB::table('print_jobs')->count(),
        'am' => DB::table('ingredients')->where('stock_milli', '<', 0)->pluck('id')->all(), 'giu' => DB::table('stock_reservations')->where('status', 'reserved')->count(),
        'ban' => DB::table('table_sessions')->where('status', '!=', 'closed')->count()];
    $nhatKy = (int) DB::table('audit_logs')->max('id');
    // Tiền phải vào đúng ca của ngày bán. Đổi ca đang mở trong giao dịch này rồi trả lại y nguyên, bên ngoài không thấy.
    $trangThaiCa = DB::table('cash_shifts')->where('status', 'open')->orWhere('id', $ca->id)->pluck('status', 'id');
    DB::table('cash_shifts')->where('status', 'open')->update(['status' => 'closed']);
    DB::table('cash_shifts')->where('id', $ca->id)->update(['status' => 'open']);
    if ($ngay !== $gioThat->toDateString()) {
        Carbon::setTestNow(gioBan($ngay, $ca));
    }

    $ban = banTrong();
    $ra = [];
    $ids = [];
    foreach ($them as $k => $n) {
        $idBan = isset($n->ban) ? ($ban->search(fn ($t) => khongDau($t) === khongDau((string) $n->ban)) ?: dungLai("bàn {$n->ban} không có hoặc đang có khách")) : $ban->keys()[$k % $ban->count()];
        $mon = collect($n->mon)->map(fn ($m) => ['product_id' => $m->product_id, 'size_id' => $m->size_id, 'quantity' => $m->sl, 'note' => $m->ghi_chu ?? null] + ($m->chon_id ? ['option_value_ids' => $m->chon_id] : []))->all();
        app(CafeController::class)->submitCounterOrder(yeuCau(['request_key' => $khoa($n, 'mon'), 'items' => $mon]), $idBan);
        $luot = DB::table('order_batches')->where('request_key', $khoa($n, 'mon'))->first();
        $dong = DB::table('order_items')->where('order_batch_id', $luot->id)->get();
        (int) $dong->sum('line_total') === $n->tong || dungLai("nhóm {$n->so}: máy tính ".tien($dong->sum('line_total')).', khác '.tien($n->tong));
        $thieu = isset($n->ban) ? 'giờ gọi' : 'số bàn và giờ gọi';
        DB::table('orders')->where('id', $luot->order_id)->update(['note' => ($ngay === $gioThat->toDateString() ? 'Nhập từ sổ tay ngày '.ngayViet($ngay) : 'Nhập ngày '.$gioThat->format('d/m/Y').' từ sổ tay của ngày bán '.ngayViet($ngay)).". Sổ không ghi $thieu."]);
        foreach (['preparing', 'ready', 'served'] as $buoc) {
            foreach ($dong as $d) {
                app(CafeController::class)->itemStatus(yeuCau(['status' => $buoc]), (int) $d->id);
            }
        }
        foreach (['tien_mat' => 'cash', 'chuyen_khoan' => 'transfer'] as $c => $method) {
            if (($soTien = (int) ($n->thu->$c ?? 0)) > 0) {
                app(OrderController::class)->pay(yeuCau(['method' => $method, 'amount' => $soTien, 'request_key' => $khoa($n, $c), 'transfer_verified' => $method === 'transfer' ? '1' : null]), (int) $luot->order_id);
            }
        }
        $o = DB::table('orders')->find($luot->order_id);
        ($o->status === 'completed' && str_starts_with($o->completed_at, $ngay) && OrderLedger::summary($o)['outstanding'] === 0) || dungLai("nhóm {$n->so}: đơn chưa hoàn tất đúng ngày");
        $ids[] = (int) $o->id;
        $ra[] = "Đơn #{$o->id} {$n->ten}: ".tenMon($n->mon).' = '.tien($n->tong).' | '.khachTra($n->thu).' | bàn '.$ban[$idBan];
    }

    if (Carbon::hasTestNow()) {
        Carbon::setTestNow($GLOBALS['gioGia'] ?? null);
        DB::table('audit_logs')->where('id', '>', $nhatKy)->update(['created_at' => $gioThat, 'updated_at' => $gioThat]);   // nhật ký ghi giờ thật
    }
    foreach ($trangThaiCa as $id => $tt) {
        DB::table('cash_shifts')->where('id', $id)->update(['status' => $tt]);
    }
    foreach ($them as $k => $n) {
        DB::table('audit_logs')->insert(['user_id' => null, 'action' => 'order.entered_from_notebook', 'subject_type' => 'order', 'subject_id' => $ids[$k],
            'details' => json_encode(['ly_do' => 'Chủ quán gửi ảnh sổ tay và yêu cầu nhập; Claude nhập thay, đứng tên tài khoản chủ quán', 'ngay_ban' => $ngay, 'nhom_trong_so' => $n->ten, 'thu' => $n->thu, 'ca' => $ca->id], JSON_UNESCAPED_UNICODE),
            'created_at' => $gioThat, 'updated_at' => $gioThat]);
    }
    $tienMat = $them->sum(fn ($n) => (int) ($n->thu->tien_mat ?? 0));
    if ($ca->status === 'closed' && $tienMat > 0) {   // ca đã chốt không được sửa, chỉ thêm phiếu điều chỉnh
        $duyet = ($trang->duyet_dieu_chinh ?? false) === true;
        $phieu = app(CashShiftService::class)->requestAdjustment((int) $ca->id, -$tienMat, 'Nhập thêm đơn #'.implode(', #', $ids).' của ngày '.ngayViet($ngay).' từ sổ tay, '.tien($tienMat).' tiền mặt.', $chu, $khoa($them[0], 'dieu-chinh'));
        $duyet && app(CashShiftService::class)->decideAdjustment((int) $phieu['adjustment_id'], true, $chu, true);
        $ra[] = "Ca #{$ca->id} đã chốt: thêm phiếu điều chỉnh ".tien(-$tienMat).($duyet ? ', đã duyệt' : ', CHỜ CHỦ QUÁN DUYỆT trên web').'. Két lệch theo các phiếu đã duyệt: '.tien(app(CashShiftService::class)->adjustmentTotals($ca)['adjusted_difference']);
    }

    // Kiểm tra trước khi lưu. Sai một điều là hủy toàn bộ.
    foreach (chupDong() as $bang => $dong) {
        array_diff_assoc($truoc['dong'][$bang], $dong) === [] || dungLai("dữ liệu cũ trong bảng $bang bị đổi");
    }
    foreach ($truoc['dt'] as $d => $tien) {
        doanhThu($d) === $tien + ($d === $ngay ? $them->sum('tong') : 0) || dungLai('doanh thu ngày '.ngayViet($d).' không đúng');
    }
    DB::table('print_jobs')->count() === $truoc['in'] || dungLai('có lệnh in phát sinh');
    DB::table('ingredients')->where('stock_milli', '<', 0)->whereNotIn('id', $truoc['am'])->exists() && dungLai('có nguyên liệu bị âm kho');
    DB::table('stock_reservations')->where('status', 'reserved')->count() === $truoc['giu'] || dungLai('còn nguyên liệu bị giữ chỗ');
    DB::table('table_sessions')->where('status', '!=', 'closed')->count() === $truoc['ban'] || dungLai('có bàn chưa đóng');
    $ra[] = 'Doanh thu ngày '.ngayViet($ngay).': '.tien($truoc['dt'][$ngay]).' thành '.tien(doanhThu($ngay)).' | '.dongTien(tienThu($ngay));
    $ra[] = dongCa(DB::table('cash_shifts')->find($ca->id));
    $ra[] = 'Đơn cũ, khoản thu cũ và doanh thu các ngày khác không đổi.';

    return $ra;
}

// ---------------------------------------------------------------- Đọc dữ liệu

function moUngDung(bool $chiDoc = true): void
{
    if ($chiDoc) {
        datMoiTruong(['CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null']);
    }
    require $GLOBALS['goc'].'/app/vendor/autoload.php';
    (require $GLOBALS['goc'].'/app/bootstrap/app.php')->make(Kernel::class)->bootstrap();
    DB::connection()->getDriverName() === 'sqlite' || dung('công cụ này chỉ viết cho dữ liệu SQLite');
    if ($chiDoc) {
        DB::statement('PRAGMA query_only = 1');
    }
    // Chỉ để kiểm thử: giả giờ khi đọc và khi nhập thử, không có tác dụng khi nhập thật.
    if (($gia = getenv('SO_TAY_GIO')) && ($GLOBALS['argv'][4] ?? '') !== 'that' && $GLOBALS['argv'][1] !== 'nhap') {
        Carbon::setTestNow($GLOBALS['gioGia'] = Carbon::parse($gia));
    }
}

function thucDon(): Collection
{
    $co = DB::table('product_sizes')->where('available', true)->orderBy('sort_order')->orderBy('id')->get()->groupBy('product_id');

    return DB::table('products')->where('available', true)->whereNull('discontinued_at')->where('is_demo', false)->orderBy('category')->orderBy('name')->get()
        ->each(fn ($p) => $p->co = $co->get($p->id, collect()));
}

/** Đơn của ngày trước, ngày đó và ngày sau, bỏ đơn hủy. Không lấy tên và số điện thoại khách. */
function donQuanhNgay(string $ngay): Collection
{
    [$tu, , $den] = baNgay($ngay);
    $don = DB::table('orders')->where('status', '!=', 'cancelled')->where('is_demo', false)
        ->whereRaw('date(coalesce(completed_at, created_at)) between ? and ?', [$tu, $den])->orderBy('id')->get(['id', 'status', 'created_at', 'completed_at']);
    $mon = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')->whereIn('b.order_id', $don->pluck('id'))->where('i.status', '!=', 'cancelled')
        ->orderBy('i.id')->get(['b.order_id', 'i.product_id', 'i.product_size_id as size_id', 'i.name_snapshot as ten_may', 'i.size_name_snapshot as co_may', 'i.quantity as sl', 'i.line_total'])->groupBy('order_id');
    $thu = DB::table('payments')->whereIn('order_id', $don->pluck('id'))->where('status', 'succeeded')->get()->groupBy('order_id');

    return $don->each(function ($o) use ($mon, $thu) {
        $luc = $o->completed_at ?? $o->created_at;
        [$o->ngay, $o->gio] = [substr($luc, 0, 10), substr($luc, 11, 5)];
        $o->mon = $mon->get($o->id, collect())->all();
        $o->tong = (int) collect($o->mon)->sum('line_total');
        $o->thu = $thu->get($o->id, collect())->map(fn ($p) => ($p->method === 'cash' ? 'tiền mặt ' : 'chuyển khoản ').tien($p->amount))->implode(' + ');
    });
}

function doanhThu(string $ngay): int
{
    return DB::table('orders')->where('status', 'completed')->where('is_demo', false)->whereRaw('date(completed_at) = ?', [$ngay])->get()
        ->sum(fn ($o) => ($s = OrderLedger::summary($o))['payable'] - $s['revenue_refunds']);
}

/** @return array{tien_mat: int, chuyen_khoan: int} */
function tienThu(string $ngay): array
{
    $thu = DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')->where('p.status', 'succeeded')->where('o.status', 'completed')->where('o.is_demo', false)
        ->whereRaw('date(o.completed_at) = ?', [$ngay])->selectRaw("sum(case when p.method = 'cash' then p.amount else 0 end) as mat, sum(case when p.method <> 'cash' then p.amount else 0 end) as ck")->first();

    return ['tien_mat' => (int) $thu->mat, 'chuyen_khoan' => (int) $thu->ck];
}

/** Ca két của ngày bán: ca mở trong ngày đó, không có thì ca mở từ trước và còn kéo dài qua ngày đó. */
function caCuaNgay(object $trang): ?object
{
    $ca = DB::table('cash_shifts')->whereRaw('date(opened_at) <= ?', [$trang->ngay_ban])
        ->where(fn ($q) => $q->whereNull('closed_at')->orWhereRaw('date(closed_at) >= ?', [$trang->ngay_ban]))->orderByDesc('id')->get();
    if (isset($trang->ca)) {
        return $ca->firstWhere('id', $trang->ca) ?? dung("ca #{$trang->ca} không phải ca của ngày này");
    }
    $trongNgay = $ca->filter(fn ($c) => str_starts_with($c->opened_at, $trang->ngay_ban));
    $chon = $trongNgay->isNotEmpty() ? $trongNgay : $ca;

    return $chon->count() === 1 ? $chon->first() : null;
}

/** Giờ ghi cho đơn của ngày đã qua: một phút sau đơn cuối của ngày đó. */
function gioBan(string $ngay, object $ca): Carbon
{
    $cuoi = DB::table('orders')->where('status', 'completed')->whereRaw('date(completed_at) = ?', [$ngay])->max('completed_at');
    $moCa = str_starts_with($ca->opened_at, $ngay) ? $ca->opened_at : "$ngay 08:00:00";

    return Carbon::parse($cuoi ?? $moCa)->startOfMinute()->addMinute()->min(Carbon::parse("$ngay 23:59:00"));
}

function banTrong(): Collection
{
    $ban = DB::table('cafe_tables as t')->where('t.active', true)->whereNull('t.deleted_at')->where('t.is_demo', false)->whereNull('t.joined_session_id')->whereNull('t.locked_at')
        ->whereNotExists(fn ($q) => $q->from('table_sessions as s')->whereColumn('s.cafe_table_id', 't.id')->where('s.status', '!=', 'closed'))->orderByDesc('t.id')->pluck('t.name', 't.id');
    $ban->isNotEmpty() || dungLai('không còn bàn trống');

    return $ban;
}

/** Dấu vân tay từng dòng dữ liệu cũ, để chắc chắn không dòng nào bị đổi. */
function chupDong(): array
{
    return collect(BANG_GIU_NGUYEN)->mapWithKeys(fn ($b) => [$b => DB::table($b)->get()->mapWithKeys(fn ($r) => [$r->id => md5(json_encode($r))])->all()])->all();
}

// ---------------------------------------------------------------- Tiện ích

function yeuCau(array $duLieu): Request
{
    $r = Request::create('/', 'POST', $duLieu);
    $r->setUserResolver(fn () => Auth::guard('web')->user());
    app()->instance('request', $r);

    return $r;
}

function chayGhi(string $tep, string $csdl, bool $that): bool
{
    // Bản thử không gửi thư, không chạy việc nền, không dùng chung bộ nhớ đệm với web quán.
    $rieng = $that ? [] : ['DB_DATABASE' => $csdl, 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'];
    [$ra, $ma] = chay([PHP_BINARY, __FILE__, '_ghi', $tep, $csdl, $that ? 'that' : 'thu'], $rieng);
    echo $ra;

    return $ma === 0;
}

/** @return array{string, int} */
function chay(array $lenh, array $rieng = []): array
{
    $moiTruong = $rieng + array_diff_key(getenv(), $rieng ? [] : ['CACHE_STORE' => 1, 'LOG_CHANNEL' => 1]);
    $p = proc_open($lenh, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $ong, $GLOBALS['goc'].'/app', $moiTruong);
    $ra = stream_get_contents($ong[1]);

    return [$ra, proc_close($p)];
}

function datMoiTruong(array $bien): void
{
    foreach ($bien as $ten => $giaTri) {
        putenv("$ten=$giaTri");
        $_ENV[$ten] = $_SERVER[$ten] = $giaTri;
    }
}

function baNgay(string $ngay): array
{
    return [Carbon::parse($ngay)->subDay()->toDateString(), $ngay, Carbon::parse($ngay)->addDay()->toDateString()];
}

function dongCa(object $ca): string
{
    $s = CashDrawer::summary($ca);
    $dau = "Ca #{$ca->id} mở ".Carbon::parse($ca->opened_at)->format('H:i d/m').': đầu ca '.tien($ca->opening_cash).', tiền mặt bán '.tien($s['cash_sales']).', chuyển khoản '.tien($s['transfer_sales']).', két phải có '.tien($s['expected']);

    return $ca->status === 'open' ? "$dau (đang mở)" : "$dau, đếm được ".tien($ca->counted_cash).', '.lech($ca->counted_cash - $s['expected']).' (đã chốt)';
}

function tenMon(array $mon): string
{
    return collect($mon)->map(fn ($m) => ($m->sl > 1 ? "$m->sl " : '').$m->ten_may)->implode(' + ');
}

function dongTien(array $t): string
{
    return 'tiền mặt '.tien($t['tien_mat']).', chuyển khoản '.tien($t['chuyen_khoan']);
}

function khachTra(object $thu): string
{
    return collect(['tiền mặt' => $thu->tien_mat ?? 0, 'chuyển khoản' => $thu->chuyen_khoan ?? 0])->filter()->map(fn ($t, $k) => "$k ".tien($t))->implode(' + ');
}

function lech(int $so): string
{
    return $so === 0 ? 'khớp' : ($so > 0 ? 'thừa ' : 'thiếu ').tien(abs($so));
}

function tien(int|float|string|null $so): string
{
    return number_format((int) $so, 0, ',', '.').' ₫';
}

function ngayViet(string $ngay): string
{
    return Carbon::parse($ngay)->format('d/m/Y');
}

function khongDau(string $chu): string
{
    return Str::lower(Str::ascii(trim($chu)));
}

function maTrang(string $tep): string
{
    return hash_file('sha256', $tep);
}

function dungLai(string $viSao): never
{
    throw new RuntimeException($viSao);
}

function dung(string $viSao): never
{
    echo "DỪNG: $viSao.\n";
    exit(1);
}
