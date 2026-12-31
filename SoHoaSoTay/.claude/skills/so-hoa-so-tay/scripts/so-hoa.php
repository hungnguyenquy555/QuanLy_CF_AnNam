<?php

/*
 * Công cụ của Skill "so-hoa-so-tay": đối chiếu trang sổ của một quán rồi xuất phiếu ảnh và Excel.
 *
 *   php so-hoa.php tao  <mã> "<Tên quán>"        tạo thư mục cho một quán mới
 *   php so-hoa.php kiem <mã> <ngày>              đối chiếu một ngày, liệt kê chỗ phải hỏi quán
 *   php so-hoa.php xuat <mã> <ngày> [đến ngày]   phiếu ảnh, Excel tháng, tin nhắn mẫu (thêm --tam nếu còn chỗ phải hỏi)
 *   php so-hoa.php loi  <mã> <ngày> <số> "<gì>"  ghi số chỗ quán báo sai sau khi nhận phiếu
 *   php so-hoa.php theo-doi <mã>                 số phút, số câu hỏi, số lỗi của từng ngày chạy thử
 *   php so-hoa.php xoa  <mã> "<Tên quán>"        xóa toàn bộ dữ liệu của quán
 */

date_default_timezone_set('Asia/Ho_Chi_Minh');
$goc = dirname(__DIR__, 4);
[$lenh, $ma] = [$argv[1] ?? '', $argv[2] ?? ''];
preg_match('/^[a-z0-9][a-z0-9-]{1,40}$/', $ma) || dung('mã quán chỉ gồm chữ thường không dấu, số và gạch ngang');
$thu = "$goc/khach/$ma";
match ($lenh) {
    'tao' => tao($argv[3] ?? ''),
    'kiem' => inKiem(kiem($argv[3] ?? '', true)),
    'xuat' => xuat($argv[3] ?? '', $argv[4] ?? '', in_array('--tam', $argv, true)),
    'loi' => loi($argv[3] ?? '', (int) ($argv[4] ?? 0), $argv[5] ?? ''),
    'theo-doi' => theoDoi(),
    'xoa' => xoa($argv[3] ?? ''),
    default => dung('lệnh không đúng. Dùng: tao, kiem, xuat, loi, theo-doi, xoa'),
};

function tao(string $ten): void
{
    global $thu;
    $ten !== '' || dung('thiếu tên quán');
    is_dir($thu) && dung('mã này đã có');
    foreach (['anh', 'ngay', 'xuat'] as $d) {
        mkdir("$thu/$d", 0777, true);
    }
    ghiJson("$thu/quan.json", ['ten' => $ten, 'thuc_don' => [['ten' => 'Cà phê đen', 'gia' => 0, 'viet_tat' => ['đen']]]]);
    echo "Đã tạo $thu. Điền thực đơn vào quan.json trước khi kiểm ngày đầu tiên.\n";
}

/** Đối chiếu một ngày: món với thực đơn, tiền từng lượt, tiền trong két, tiền ngân hàng. */
function kiem(string $ngay, bool $ghiGio = false): object
{
    global $thu;
    $quan = docJson("$thu/quan.json");
    $d = docJson("$thu/ngay/".ngayDung($ngay).'.json');
    preg_match('/(?<!\d)0\d{8,10}(?!\d)/', json_encode($d, JSON_UNESCAPED_UNICODE)) && dung('tệp có số giống số điện thoại. Dịch vụ này không giữ thông tin khách, hãy xóa số đó đi');
    $tra = ['tien_mat' => 0, 'chuyen_khoan' => 0, 'no' => 0, 'chua_ro' => 0];
    $k = (object) ['ngay' => $ngay, 'quan' => $quan->ten, 'hoi' => [], 'dong' => [], 'mon' => [], 'ly' => 0, 'tong' => 0, 'luot' => 0, 'theo_ngan_hang' => false];
    $chuaRo = [];
    $lechGia = array_fill_keys(array_keys($tra), 0);   // phần tiền sổ ghi khác thực đơn, đã có câu hỏi riêng
    $monLa = $chuaGia = false;
    foreach ($d->nhom ?? [] as $i => $n) {
        $so = $i + 1;
        $tien = 0;
        $la = [];
        foreach ($n->mon as $m) {
            $sl = (int) ($m->sl ?? 1);
            $sl > 0 && $sl < 100 || dung("ngày $ngay, lượt $so: số lượng sai");
            $td = timMon($quan->thuc_don, $m->ten);
            $td || $la[] = $m;
            $gia = (int) ($m->gia ?? $td->gia ?? 0);
            $ten = $td->ten ?? $m->ten;
            $k->dong[] = [$ngay, $so, $ten, $sl, $gia, $n->tra ?? null];
            $k->mon[$ten] = [($k->mon[$ten][0] ?? 0) + $sl, ($k->mon[$ten][1] ?? 0) + $sl * $gia];
            $tien += $sl * $gia;
            $k->ly += $sl;
        }
        foreach ($la as $m) {
            $con = isset($n->so_ghi) && count($la) === 1 ? ($n->so_ghi - $tien) / ($m->sl ?? 1) : 0;
            $k->hoi[] = "Lượt $so: \"{$m->ten}\" chưa có trong thực đơn. ".($con > 0 ? 'Theo sổ thì giá '.tien($con).', đúng không?' : 'Giá bao nhiêu?');
        }
        $cach = $n->tra ?? 'chua_ro';
        isset($tra[$cach]) || dung("ngày $ngay, lượt $so: cách trả phải là tien_mat, chuyen_khoan, no hoặc chua_ro");
        $lechGia[$cach] += (int) ($n->so_ghi ?? $tien) - $tien;
        $monLa = $monLa || $la;
        $chuaGia = $chuaGia || ($la && ! isset($n->so_ghi));
        if (! $la && isset($n->so_ghi) && (int) $n->so_ghi !== $tien) {
            $k->hoi[] = goiLuot($so, $n).': sổ ghi '.tien($n->so_ghi).', tính theo thực đơn là '.tien($tien).'. Quán thu bao nhiêu?';
        }
        $cach === 'chua_ro' && $chuaRo[$so] = goiLuot($so, $n).', '.tien($tien).': khách trả tiền mặt hay chuyển khoản?';
        $tra[$cach] += $tien;
        $k->tong += $tien;
        $k->luot++;
    }
    if (count($chuaRo) > 1 && count($chuaRo) === $k->luot) {   // quán không có thói quen ghi cách trả: dùng tổng ngân hàng, không hỏi từng lượt
        if (isset($d->chuyen_khoan)) {
            $ck = (int) $d->chuyen_khoan;
            $tra = ['tien_mat' => max(0, $k->tong - $ck), 'chuyen_khoan' => $ck, 'no' => 0, 'chua_ro' => 0];
            $k->theo_ngan_hang = true;
            $ck > $k->tong && $k->hoi[] = 'Ngân hàng nhận '.tien($ck).', nhiều hơn doanh thu trong sổ '.tien($k->tong).'. Sổ có thiếu lượt nào không?';
        } else {
            $k->hoi[] = 'Sổ không ghi khách trả bằng gì. Tổng tiền chuyển khoản trong ngày là bao nhiêu?';
        }
    } elseif (count($chuaRo) > 3) {
        $k->hoi[] = 'Lượt '.implode(', ', array_keys($chuaRo)).': khách trả tiền mặt hay chuyển khoản?';
    } else {
        array_push($k->hoi, ...array_values($chuaRo));
    }
    $k->tra = $tra;
    $k->chi = array_sum(array_map(fn ($c) => (int) $c->tien, $d->chi ?? []));
    $k->phai_co = isset($d->dau_ca) ? (int) $d->dau_ca + $tra['tien_mat'] - $k->chi : null;
    $k->dem_ket = isset($d->dem_ket) ? (int) $d->dem_ket : null;
    $k->lech_ket = isset($k->phai_co, $k->dem_ket) ? $k->dem_ket - $k->phai_co : null;
    $k->ngan_hang = isset($d->chuyen_khoan) ? (int) $d->chuyen_khoan : null;
    $k->lech_ck = isset($k->ngan_hang) && ! $k->theo_ngan_hang ? $k->ngan_hang - $tra['chuyen_khoan'] : null;
    $tongGhi = $k->tong + array_sum($lechGia);
    $thieuSo = isset($d->tong_so) ? (int) $d->tong_so - $tongGhi : 0;
    if ($thieuSo) {
        $k->hoi[] = 'Sổ cộng '.tien($d->tong_so).', nhưng cộng lại các lượt trong sổ là '.tien($tongGhi).', chênh '.tien(abs($thieuSo)).'. Có lượt nào thiếu hay ghi hai lần?';
    }
    foreach ($d->khong_doc_duoc ?? [] as $x) {
        $k->hoi[] = "Chữ khó đọc: $x";
    }
    $daRo = ! $k->hoi;
    // Hỏi tiền lệch cùng lúc với các câu khác, trừ khi chính các câu đó có thể giải thích chỗ lệch
    $ket = (int) $k->lech_ket - ($k->theo_ngan_hang ? array_sum($lechGia) : $lechGia['tien_mat']);
    $ck = (int) $k->lech_ck - $lechGia['chuyen_khoan'];
    if (! isset($d->giai_thich) && ! $tra['chua_ro'] && ! $chuaGia && ! ($d->khong_doc_duoc ?? [])) {
        $hoiKet = $k->lech_ket && ($daRo || ($ket && $ket !== $thieuSo));
        $hoiCk = $k->lech_ck && ($daRo || ($ck && $ck !== $thieuSo));
        foreach ($hoiKet || $hoiCk ? trungHomTruoc($d, $ngay) : [] as $so) {   // chỉ nghi chép trùng khi tiền không khớp, để khỏi hỏi thừa
            $k->hoi[] = goiLuot($so, $d->nhom[$so - 1]).' giống hệt một lượt của ngày hôm trước. Đây là lượt mới hay chép lại?';
        }
        $k->lech_ket && ! $monLa && $ket = $k->lech_ket;
        $k->lech_ck && ! $monLa && $ck = $k->lech_ck;
        if ($hoiKet && $hoiCk && $ket === -$ck) {
            $k->hoi[] = 'Két '.lech($ket).', còn chuyển khoản lại '.lech($ck).'. Có lượt nào ghi nhầm giữa tiền mặt và chuyển khoản không?';
        } else {
            $hoiKet && $k->hoi[] = 'Két đang '.lech($ket).'. '.($ket < 0 ? 'Trong ngày có lấy tiền két chi gì mà chưa ghi không?' : 'Có lượt nào chưa ghi vào sổ không?');
            $hoiCk && $k->hoi[] = 'Chuyển khoản đang '.lech($ck).'. '.($ck < 0 ? 'Có khoản nào khách chưa chuyển hay chuyển vào tài khoản khác không?' : 'Có lượt nào khách chuyển khoản mà chưa ghi không?');
        }
    }
    $k->ghi_chu = $d->giai_thich ?? '';
    if ($ghiGio) {
        nhatKy($ngay, fn ($n) => ['bat_dau' => $n['bat_dau'] ?? time(), 'dong' => $k->luot, 'hoi' => max($n['hoi'] ?? 0, count($k->hoi))] + $n);
    }

    return $k;
}

/** Gọi một lượt bằng số thứ tự và món, để quán dò được trên trang sổ. */
function goiLuot(int $so, object $n): string
{
    return "Lượt $so (".(count($n->mon) > 3 ? tenNhom(array_slice($n->mon, 0, 2)).' và '.(count($n->mon) - 2).' món nữa' : tenNhom($n->mon)).')';
}

function trungHomTruoc(object $d, string $ngay): array
{
    global $thu;
    $tep = "$thu/ngay/".date('Y-m-d', strtotime("$ngay -1 day")).'.json';
    if (! is_file($tep)) {
        return [];
    }
    $khoa = function ($n) {
        $m = array_map(fn ($x) => khongDau($x->ten).'x'.($x->sl ?? 1), $n->mon);
        sort($m);

        return implode('|', $m);
    };
    $cu = array_map($khoa, docJson($tep)->nhom ?? []);
    $ra = [];
    foreach ($d->nhom as $i => $n) {
        array_sum(array_map(fn ($m) => $m->sl ?? 1, $n->mon)) > 1 && in_array($khoa($n), $cu, true) && $ra[] = $i + 1;
    }

    return $ra;
}

function inKiem(object $k): void
{
    echo "== {$k->quan}, ngày ", ngayViet($k->ngay), "\n";
    echo "{$k->luot} lượt, {$k->ly} món, doanh thu ", tien($k->tong), ' | tiền mặt ', tien($k->tra['tien_mat']), ', chuyển khoản ', tien($k->tra['chuyen_khoan']), $k->tra['no'] ? ', ghi nợ '.tien($k->tra['no']) : '', $k->tra['chua_ro'] ? ', chưa rõ '.tien($k->tra['chua_ro']) : '', "\n";
    echo dongKet($k), "\n", dongCk($k), "\n";
    echo $k->hoi ? "\nPhải hỏi quán ".count($k->hoi)." chỗ:\n- ".implode("\n- ", $k->hoi)."\n" : "\nĐẠT: không còn chỗ nào phải hỏi.\n";
}

function dongKet(object $k): string
{
    return $k->lech_ket === null ? 'Két: quán chưa cho đủ tiền đầu ca và tiền đếm cuối ngày' : 'Két: phải có '.tien($k->phai_co).', đếm được '.tien($k->dem_ket).', '.lech($k->lech_ket);
}

function dongCk(object $k): string
{
    if ($k->theo_ngan_hang) {
        return 'Chuyển khoản: sổ không ghi, lấy theo ngân hàng là '.tien($k->ngan_hang);
    }

    return $k->lech_ck === null ? 'Chuyển khoản: quán chưa cho tổng tiền ngân hàng nhận' : 'Chuyển khoản: sổ '.tien($k->tra['chuyen_khoan']).', ngân hàng '.tien($k->ngan_hang).', '.lech($k->lech_ck);
}

// ---------------------------------------------------------------- Xuất kết quả

function xuat(string $tu, string $den, bool $tam): void
{
    global $thu, $argv;
    $den = str_starts_with($den, '--') || $den === '' ? $tu : $den;
    ngayDung($tu);
    ngayDung($den);
    $ngay = array_values(array_filter(cacNgay(), fn ($n) => $n >= $tu && $n <= $den));
    $ngay || dung('chưa có ngày nào trong khoảng này');
    $ds = array_map(fn ($n) => kiem($n), $ngay);
    $hoi = array_merge(...array_map(fn ($k) => array_map(fn ($h) => (count($ngay) > 1 ? ngayViet($k->ngay).': ' : '').$h, $k->hoi), $ds));
    ($hoi && ! $tam) && dung('còn '.count($hoi)." chỗ phải hỏi quán. Hỏi xong rồi xuất, hoặc thêm --tam để gửi bản tạm tính kèm câu hỏi:\n- ".implode("\n- ", $hoi));
    $ten = $tu === $den ? $tu : "$tu-den-$den";
    $html = "$thu/xuat/phieu-$ten.html";
    [$noiDung, $cao] = phieu($ds, $hoi);
    file_put_contents($html, $noiDung);
    $anh = chupAnh($html, "$thu/xuat/phieu-$ten.png", $cao);
    $excel = excel(substr($den, 0, 7));
    $tin = tinNhan($ds, $hoi);
    file_put_contents("$thu/xuat/tin-nhan-$ten.txt", $tin);
    $tu === $den && ! $hoi && nhatKy($tu, fn ($n) => ['xong' => $n['xong'] ?? time()] + $n);
    echo "Phiếu ảnh: $anh\nExcel: $excel\n\nTin nhắn gửi quán:\n$tin\n";
}

function gopMon(array $ds): array
{
    $mon = [];
    foreach ($ds as $k) {
        foreach ($k->mon as $t => [$sl, $tien]) {
            $mon[$t] = [($mon[$t][0] ?? 0) + $sl, ($mon[$t][1] ?? 0) + $tien];
        }
    }
    uasort($mon, fn ($a, $b) => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);

    return $mon;
}

function tinNhan(array $ds, array $hoi): string
{
    $tong = array_sum(array_column($ds, 'tong'));
    $top = array_slice(array_keys(gopMon($ds)), 0, 3);
    $khi = count($ds) > 1 ? 'Từ '.ngayViet($ds[0]->ngay).' đến '.ngayViet(end($ds)->ngay) : 'Ngày '.ngayViet($ds[0]->ngay);
    $tin = "$khi, {$ds[0]->quan} ".($hoi ? 'tạm tính ' : 'bán được ').tien($tong).', '.array_sum(array_column($ds, 'ly')).' món. Bán nhiều nhất: '.implode(', ', $top).'.';
    if (count($ds) === 1 && ! $hoi) {
        $tin .= "\n".dongKet($ds[0]).".\n".dongCk($ds[0]).'.';
    }

    return $tin.($hoi ? "\n\nEm cần hỏi ".count($hoi)." chỗ để chốt sổ:\n- ".implode("\n- ", $hoi) : '');
}

function phieu(array $ds, array $hoi): array
{
    $e = fn ($s) => htmlspecialchars((string) $s);
    $tong = array_sum(array_column($ds, 'tong'));
    $mat = array_sum(array_map(fn ($k) => $k->tra['tien_mat'], $ds));
    $ck = array_sum(array_map(fn ($k) => $k->tra['chuyen_khoan'], $ds));
    $them = '';
    foreach (['no' => 'ghi nợ', 'chua_ro' => 'chưa rõ'] as $cach => $chu) {
        $so = array_sum(array_map(fn ($k) => $k->tra[$cach], $ds));
        $so && $them .= ", $chu ".tien($so);
    }
    $nhieu = count($ds) > 1;
    $top = array_slice(gopMon($ds), 0, 5, true);
    $max = max(array_merge([1], array_column($top, 0)));
    $h = '';
    if ($nhieu) {
        $m = max(array_merge([1], array_column($ds, 'tong')));
        $thuNgay = ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'];
        $h .= '<h2>Doanh thu từng ngày</h2>';
        foreach ($ds as $k) {
            $h .= '<div class="h"><span>'.$thuNgay[(int) date('w', strtotime($k->ngay))].' '.date('d/m', strtotime($k->ngay)).'</span><i><b style="width:'.round($k->tong / $m * 100).'%"></b></i><em>'.tien($k->tong).'</em></div>';
        }
        $lech = array_filter($ds, fn ($k) => $k->lech_ket || $k->lech_ck);
        $doiChieu = $lech ? implode('', array_map(fn ($k) => '<p>'.ngayViet($k->ngay).': '.$e(implode('; ', array_filter([$k->lech_ket ? 'két '.lech($k->lech_ket) : '', $k->lech_ck ? 'chuyển khoản '.lech($k->lech_ck) : '']))).($k->ghi_chu ? '. '.$e($k->ghi_chu) : '').'</p>', $lech)) : '<p>Mọi ngày đều khớp tiền két và tiền ngân hàng.</p>';
        $cao = 1010 + 58 * count($ds) + 48 * count($lech);
    } else {
        $k = $ds[0];
        $doiChieu = '<p>'.$e(dongKet($k)).'</p><p>'.$e(dongCk($k)).'</p>'.($k->ghi_chu ? '<p>'.$e($k->ghi_chu).'</p>' : '');
        $cao = 1060 + ($k->ghi_chu ? 50 : 0);
        $lech = $k->lech_ket || $k->lech_ck;
    }
    $h .= '<h2>Bán nhiều nhất</h2>';
    foreach ($top as $t => [$sl, $tien]) {
        $h .= '<div class="h"><span>'.$e($t).'</span><i><b style="width:'.round($sl / $max * 100).'%"></b></i><em>'.$sl.' phần</em></div>';
    }
    $cauHoi = $hoi ? '<div class="hoi"><h2>Cần quán trả lời</h2>'.implode('', array_map(fn ($x) => '<p>'.$e($x).'</p>', $hoi)).'</div>' : '';
    $cao += 58 * (count($top) - 5) + ($hoi ? 130 + array_sum(array_map(fn ($x) => 8 + 44 * (int) ceil(mb_strlen($x) / 56), $hoi)) : 0);
    $luot = array_sum(array_column($ds, 'luot'));
    $ly = array_sum(array_column($ds, 'ly'));
    $khi = $nhieu ? ngayViet($ds[0]->ngay).' đến '.ngayViet(end($ds)->ngay) : 'Ngày '.ngayViet($ds[0]->ngay);

    return ['<!DOCTYPE html><html lang="vi"><meta charset="utf-8"><style>*{box-sizing:border-box}body{margin:0;width:1080px;font:30px/1.45 "Segoe UI",Arial,sans-serif;color:#14202f;background:#fff}header{background:#0f3d91;color:#fff;padding:44px 56px 40px}header p{margin:0;font-size:32px}header strong{display:block;font-size:92px;line-height:1.15;margin:10px 0 6px}main{padding:34px 56px 0}h2{font-size:32px;margin:26px 0 12px;color:#0f3d91}p{margin:8px 0}.h{display:grid;grid-template-columns:330px 1fr 190px;gap:18px;align-items:center;height:58px}.h span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.h i{background:#e3e9f4;height:26px}.h b{display:block;height:26px;background:#0f3d91}.h em{font-style:normal;text-align:right;font-weight:600}.dc{border-left:10px solid '.($lech ? '#c8231a' : '#0f3d91').';padding:6px 0 6px 26px;margin-top:26px}.hoi{background:#fdeceb;margin-top:30px;padding:6px 28px 18px}.hoi h2{color:#c8231a}footer{padding:30px 56px;color:#4a586b;font-size:25px}</style><header><p>'.$e($ds[0]->quan).'. '.$khi.($hoi ? '. Tạm tính' : '').'</p><strong>'.tien($tong).'</strong><p>'."$luot lượt, $ly món. Tiền mặt ".tien($mat).', chuyển khoản '.tien($ck).$them.'</p></header><main><div class="dc"><b>'.($hoi ? 'Chưa chốt được, còn chỗ phải hỏi' : ($lech ? 'Có chỗ lệch tiền' : 'Đối chiếu tiền')).'</b>'.$doiChieu.'</div>'.$h.$cauHoi.'</main><footer>Bảng này giúp quán ghi sổ. Không thay hóa đơn điện tử hay tờ khai thuế.</footer></html>', $cao];
}

function chupAnh(string $html, string $png, int $cao): string
{
    $tr = array_values(array_filter(['C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Google/Chrome/Application/chrome.exe'], 'is_file'));
    if (! $tr) {
        return "không có Edge hay Chrome để chụp, mở tệp này rồi chụp màn hình: $html";
    }
    $ho = sys_get_temp_dir().'/so-hoa-'.bin2hex(random_bytes(4));   // hồ sơ trình duyệt riêng, không đụng trình duyệt đang mở
    @unlink($png);
    $p = proc_open([$tr[0], '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run', "--user-data-dir=$ho", "--window-size=1080,$cao", "--screenshot=$png", 'file:///'.str_replace(['\\', ' '], ['/', '%20'], realpath($html))], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $ong);
    proc_close($p);
    for ($i = 0; $i < 40 && ! is_file($png); $i++) {
        usleep(250000);
    }
    xoaThuMuc($ho);

    return is_file($png) ? $png : "chưa chụp được, mở tệp này: $html";
}

/** Excel của cả tháng: tổng hợp, chi tiết, món bán, sổ doanh thu. Công thức sống, kèm sẵn kết quả cho máy không tính. */
function excel(string $thang): string
{
    global $thu;
    $ds = array_map(fn ($n) => kiem($n), array_values(array_filter(cacNgay(), fn ($n) => str_starts_with($n, $thang))));
    $quan = $ds[0]->quan;
    $s = fn ($v, $k = 0) => ['s', $v, $k];
    $n = fn ($v, $k = 2) => ['n', $v, $k];
    $f = fn ($ct, $v, $k = 2) => ['f', $ct, $v, $k];
    $dau = fn (array $c) => array_map(fn ($x) => $s($x, 1), $c);
    $tong = fn (string $cot, int $tu, int $den, $v) => $f("SUM($cot$tu:$cot$den)", $v, 4);
    $th = date('m/Y', strtotime("$thang-01"));

    $a = [[$s("$quan, tháng $th", 5)], [], $dau(['Ngày', 'Lượt', 'Số món', 'Doanh thu', 'Tiền mặt', 'Chuyển khoản', 'Ghi nợ', 'Chi từ két', 'Lệch két', 'Lệch chuyển khoản', 'Ghi chú'])];
    foreach ($ds as $k) {
        $a[] = [$n(ngayExcel($k->ngay), 3), $n($k->luot), $n($k->ly), $n($k->tong), $n($k->tra['tien_mat']), $n($k->tra['chuyen_khoan']), $n($k->tra['no']), $n($k->chi), $k->lech_ket === null ? $s('chưa đếm') : $n($k->lech_ket, 6), $k->lech_ck === null ? $s($k->theo_ngan_hang ? 'theo ngân hàng' : 'chưa có') : $n($k->lech_ck, 6), $s(($k->hoi ? 'Còn '.count($k->hoi).' chỗ phải hỏi. ' : '').$k->ghi_chu)];
    }
    $cuoi = count($a);
    $cot = fn ($g) => array_sum(array_map($g, $ds));
    $a[] = [$s('Cộng', 4), $tong('B', 4, $cuoi, $cot(fn ($k) => $k->luot)), $tong('C', 4, $cuoi, $cot(fn ($k) => $k->ly)), $tong('D', 4, $cuoi, $cot(fn ($k) => $k->tong)), $tong('E', 4, $cuoi, $cot(fn ($k) => $k->tra['tien_mat'])), $tong('F', 4, $cuoi, $cot(fn ($k) => $k->tra['chuyen_khoan'])), $tong('G', 4, $cuoi, $cot(fn ($k) => $k->tra['no'])), $tong('H', 4, $cuoi, $cot(fn ($k) => $k->chi)), $tong('I', 4, $cuoi, $cot(fn ($k) => (int) $k->lech_ket)), $tong('J', 4, $cuoi, $cot(fn ($k) => (int) $k->lech_ck))];

    $b = [$dau(['Ngày', 'Lượt thứ', 'Món', 'Số lượng', 'Đơn giá', 'Thành tiền', 'Khách trả'])];
    $cach = ['tien_mat' => 'Tiền mặt', 'chuyen_khoan' => 'Chuyển khoản', 'no' => 'Ghi nợ'];
    foreach ($ds as $k) {
        foreach ($k->dong as [$ng, $so, $ten, $sl, $gia, $tra]) {
            $r = count($b) + 1;
            $b[] = [$n(ngayExcel($ng), 3), $n($so), $s($ten), $n($sl), $n($gia), $f("D$r*E$r", $sl * $gia), $s($cach[$tra] ?? 'Sổ không ghi')];
        }
    }
    $r = count($b);
    $c = [$dau(['Món', 'Số lượng', 'Tiền bán'])];
    foreach (gopMon($ds) as $ten => [$sl, $tien]) {
        $i = count($c) + 1;
        $c[] = [$s($ten), $f("SUMIF('Chi tiết'!C2:C$r,A$i,'Chi tiết'!D2:D$r)", $sl), $f("SUMIF('Chi tiết'!C2:C$r,A$i,'Chi tiết'!F2:F$r)", $tien)];
    }
    $d = [[$s('Sổ doanh thu bán hàng hóa, dịch vụ', 5)], [$s('Hộ kinh doanh: '.$quan)], [$s('Địa chỉ:')], [$s('Mã số thuế:')], [$s('Địa điểm kinh doanh:')], [$s("Kỳ kê khai: tháng $th. Đơn vị tính: đồng")], $dau(['Ngày tháng (A)', 'Diễn giải (B)', 'Số tiền (1)'])];
    foreach ($ds as $i => $k) {
        $d[] = [$n(ngayExcel($k->ngay), 3), $s('Doanh thu bán đồ uống trong ngày'), $f("'Tổng hợp'!D".($i + 4), $k->tong)];
    }
    $d[] = [$s('Tổng cộng', 4), $s('', 4), $tong('C', 8, count($d), $cot(fn ($k) => $k->tong))];
    $tep = "$thu/xuat/$GLOBALS[ma]-$thang.xlsx";
    vietXlsx($tep, ['Tổng hợp' => [$a, [12, 8, 8, 14, 14, 15, 12, 13, 12, 19, 46], 3], 'Chi tiết' => [$b, [12, 14, 30, 10, 12, 14, 16], 1], 'Món bán' => [$c, [30, 10, 14], 1], 'Sổ doanh thu' => [$d, [16, 44, 18], 7]]);

    return $tep;
}

function vietXlsx(string $tep, array $trang): void
{
    $x = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES);
    $z = new ZipArchive;
    $z->open($tep, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || dung('không ghi được Excel, có thể tệp đang mở');
    $dau = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $r = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $i = 0;
    [$loai, $lk, $ten] = ['', '', ''];
    foreach ($trang as $t => [$dong, $rong, $dongBang]) {
        $i++;
        $o = '';
        foreach ($dong as $h => $cacO) {
            $o .= '<row r="'.($h + 1).'">';
            foreach ($cacO as $c => $v) {
                $vt = chr(65 + $c).($h + 1);
                $o .= match ($v[0]) {
                    's' => "<c r=\"$vt\" s=\"$v[2]\" t=\"inlineStr\"><is><t xml:space=\"preserve\">{$x($v[1])}</t></is></c>",
                    'n' => "<c r=\"$vt\" s=\"$v[2]\"><v>$v[1]</v></c>",
                    'f' => "<c r=\"$vt\" s=\"$v[3]\"><f>{$x($v[1])}</f><v>$v[2]</v></c>",
                };
            }
            $o .= '</row>';
        }
        $cot = '';
        foreach ($rong as $c => $w) {
            $cot .= '<col min="'.($c + 1).'" max="'.($c + 1)."\" width=\"$w\" customWidth=\"1\"/>";
        }
        $z->addFromString("xl/worksheets/sheet$i.xml", "$dau<worksheet $ns><sheetPr><pageSetUpPr fitToPage=\"1\"/></sheetPr><sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"$dongBang\" topLeftCell=\"A".($dongBang + 1)."\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews><cols>$cot</cols><sheetData>$o</sheetData><pageSetup paperSize=\"9\" orientation=\"".(count($rong) > 5 ? 'landscape' : 'portrait').'" fitToHeight="0"/></worksheet>');
        $loai .= "<Override PartName=\"/xl/worksheets/sheet$i.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        $lk .= "<Relationship Id=\"rId$i\" Type=\"$r/worksheet\" Target=\"worksheets/sheet$i.xml\"/>";
        $ten .= "<sheet name=\"{$x($t)}\" sheetId=\"$i\" r:id=\"rId$i\"/>";
    }
    $z->addFromString('[Content_Types].xml', "$dau<Types xmlns=\"http://schemas.openxmlformats.org/package/2006/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml\"/>$loai</Types>");
    $z->addFromString('_rels/.rels', "$dau<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"$r/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
    $z->addFromString('xl/_rels/workbook.xml.rels', "$dau<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">$lk<Relationship Id=\"rId99\" Type=\"$r/styles\" Target=\"styles.xml\"/></Relationships>");
    $z->addFromString('xl/workbook.xml', "$dau<workbook $ns xmlns:r=\"$r\"><sheets>$ten</sheets><calcPr fullCalcOnLoad=\"1\"/></workbook>");
    // 0 thường, 1 đầu cột, 2 tiền, 3 ngày, 4 dòng cộng, 5 tiêu đề, 6 tiền lệch
    $z->addFromString('xl/styles.xml', "$dau<styleSheet $ns><numFmts count=\"3\"><numFmt numFmtId=\"164\" formatCode=\"#,##0\"/><numFmt numFmtId=\"165\" formatCode=\"dd/mm/yyyy\"/><numFmt numFmtId=\"166\" formatCode=\"#,##0;[Red]\\-#,##0;0\"/></numFmts><fonts count=\"4\"><font><sz val=\"11\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"11\"/><color rgb=\"FFFFFFFF\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"11\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"15\"/><name val=\"Calibri\"/></font></fonts><fills count=\"4\"><fill><patternFill patternType=\"none\"/></fill><fill><patternFill patternType=\"gray125\"/></fill><fill><patternFill patternType=\"solid\"><fgColor rgb=\"FF0F3D91\"/></patternFill></fill><fill><patternFill patternType=\"solid\"><fgColor rgb=\"FFE3E9F4\"/></patternFill></fill></fills><borders count=\"1\"><border/></borders><cellStyleXfs count=\"1\"><xf/></cellStyleXfs><cellXfs count=\"7\"><xf applyAlignment=\"1\"><alignment vertical=\"top\" wrapText=\"1\"/></xf><xf fontId=\"1\" fillId=\"2\" applyFont=\"1\" applyFill=\"1\" applyAlignment=\"1\"><alignment vertical=\"center\" wrapText=\"1\"/></xf><xf numFmtId=\"164\" applyNumberFormat=\"1\" applyAlignment=\"1\"><alignment vertical=\"top\"/></xf><xf numFmtId=\"165\" applyNumberFormat=\"1\" applyAlignment=\"1\"><alignment horizontal=\"left\" vertical=\"top\"/></xf><xf numFmtId=\"164\" fontId=\"2\" fillId=\"3\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\"/><xf fontId=\"3\" applyFont=\"1\"/><xf numFmtId=\"166\" applyNumberFormat=\"1\" applyAlignment=\"1\"><alignment vertical=\"top\"/></xf></cellXfs></styleSheet>");
    $z->close() || dung('không ghi được Excel, có thể tệp đang mở');
}

// ---------------------------------------------------------------- Theo dõi chạy thử, xóa dữ liệu

function loi(string $ngay, int $so, string $gi): void
{
    nhatKy(ngayDung($ngay), fn ($n) => ['loi' => $so, 'loi_gi' => $gi] + $n);
    echo "Đã ghi ngày $ngay: quán báo $so chỗ sai. $gi\n";
}

function theoDoi(): void
{
    global $thu;
    $n = is_file("$thu/nhat-ky.json") ? json_decode(file_get_contents("$thu/nhat-ky.json"), true) : [];
    $n || dung('chưa có ngày nào');
    ksort($n);
    [$phut, $dong, $loi] = [0, 0, 0];
    foreach ($n as $ngay => $x) {
        $p = isset($x['xong']) ? max(1, (int) round(($x['xong'] - $x['bat_dau']) / 60)) : null;
        echo ngayViet($ngay), ": {$x['dong']} lượt, ", $p ? "$p phút" : 'chưa chốt', ", {$x['hoi']} câu hỏi, ", isset($x['loi']) ? "{$x['loi']} chỗ quán báo sai" : 'quán chưa phản hồi', isset($x['loi_gi']) && $x['loi_gi'] !== '' ? " ({$x['loi_gi']})" : '', "\n";
        [$phut, $dong, $loi] = [$phut + (int) $p, $dong + $x['dong'], $loi + ($x['loi'] ?? 0)];
    }
    echo 'Cộng ', count($n), " ngày: $dong lượt, $phut phút, $loi chỗ sai", $dong ? ' ('.str_replace('.', ',', (string) round($loi / $dong * 100, 1)).'% số lượt)' : '', "\n";
}

function xoa(string $ten): void
{
    global $thu;
    $that = docJson("$thu/quan.json")->ten;
    $ten === $that || dung("tên quán không khớp. Muốn xóa thì gõ đúng tên: $that");
    xoaThuMuc($thu);
    echo is_dir($thu) ? "CHƯA xóa hết $thu\n" : "Đã xóa toàn bộ dữ liệu của $that trong $thu. Nhớ xóa cả cuộc trò chuyện có ảnh sổ và tin nhắn đã gửi.\n";
}

function nhatKy(string $ngay, callable $sua): void
{
    global $thu;
    $n = is_file("$thu/nhat-ky.json") ? json_decode(file_get_contents("$thu/nhat-ky.json"), true) : [];
    $n[$ngay] = $sua($n[$ngay] ?? []);
    ghiJson("$thu/nhat-ky.json", $n);
}

// ---------------------------------------------------------------- Tiện ích

function timMon(array $td, string $ten): ?object
{
    $t = khongDau($ten);
    $co = mb_strtolower(trim($ten));
    foreach ([fn ($m) => mb_strtolower($m->ten) === $co || in_array($co, array_map('mb_strtolower', $m->viet_tat ?? []), true), fn ($m) => khongDau($m->ten) === $t || in_array($t, array_map('khongDau', $m->viet_tat ?? []), true)] as $dung) {
        $h = array_values(array_filter($td, $dung));
        if (count($h) === 1) {
            return $h[0];
        }
    }

    return null;
}

function cacNgay(): array
{
    global $thu;
    $n = array_map(fn ($t) => basename($t, '.json'), glob("$thu/ngay/*.json"));
    sort($n);

    return $n;
}

function khongDau(string $s): string
{
    $s = mb_strtolower(trim($s));
    foreach (['a' => 'àáảãạăằắẳẵặâầấẩẫậ', 'e' => 'èéẻẽẹêềếểễệ', 'i' => 'ìíỉĩị', 'o' => 'òóỏõọôồốổỗộơờớởỡợ', 'u' => 'ùúủũụưừứửữự', 'y' => 'ỳýỷỹỵ', 'd' => 'đ'] as $c => $bo) {
        $s = preg_replace("/[$bo]/u", $c, $s);
    }

    return preg_replace('/\s+/', ' ', $s);
}

function tenNhom(array $mon): string
{
    return implode(' + ', array_map(fn ($m) => (($m->sl ?? 1) > 1 ? "$m->sl " : '').$m->ten, $mon));
}

function tien(int|float|string $so): string
{
    return number_format((int) $so, 0, ',', '.').' ₫';
}

function lech(int $l): string
{
    return $l === 0 ? 'khớp' : ($l > 0 ? 'thừa ' : 'thiếu ').tien(abs($l));
}

function ngayDung(string $n): string
{
    (preg_match('/^\d{4}-\d\d-\d\d$/', $n) && date('Y-m-d', strtotime($n)) === $n) || dung('ngày phải có dạng 2026-12-28');

    return $n;
}

function ngayViet(string $n): string
{
    return date('d/m/Y', strtotime($n));
}

function ngayExcel(string $n): int
{
    return (int) round((strtotime("$n 00:00:00 UTC") - strtotime('1899-12-30 00:00:00 UTC')) / 86400);
}

function docJson(string $tep): object
{
    is_file($tep) || dung("không thấy $tep");

    return json_decode(file_get_contents($tep)) ?? dung(basename($tep).' sai dạng JSON: '.json_last_error_msg());
}

function ghiJson(string $tep, array $d): void
{
    file_put_contents($tep, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n");
}

function xoaThuMuc(string $d): void
{
    if (! is_dir($d)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($d);
}

function dung(string $viSao): never
{
    echo "DỪNG: $viSao\n";
    exit(1);
}
