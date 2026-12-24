<?php

/**
 * Cửa vào của bản thực hành (php -S localhost:8125 -t app/public docs/thuc-hanh/cong.php).
 * /thuc-hanh...  là trang hướng dẫn; mọi địa chỉ khác là web An Nam Café chạy trên dữ liệu thực hành.
 */
use App\Models\User;
use App\Support\StaffMenu;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

require __DIR__.'/chung.php';
$duong = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
$bai = duongDan('du-lieu/bai.sqlite');

if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Bản thực hành chỉ mở trên máy tính này.');
}

function traVe(array $duLieu, int $ma = 200): never
{
    http_response_code($ma);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($duLieu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Yêu cầu làm thay đổi bản thực hành phải do chính trang hướng dẫn gửi. */
function chiTrangHuongDan(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_THUC_HANH'] ?? '') !== '1') {
        traVe(['loi' => 'Mở trang hướng dẫn để dùng chức năng này.'], 403);
    }
}

$tepTrang = ['/thuc-hanh' => ['trang.html', 'text/html; charset=utf-8'], '/thuc-hanh/trang.css' => ['trang.css', 'text/css; charset=utf-8'],
    '/thuc-hanh/trang.js' => ['trang.js', 'text/javascript; charset=utf-8'], '/thuc-hanh/bai.js' => ['bai.js', 'text/javascript; charset=utf-8']];
if (isset($tepTrang[$duong])) {
    header('Content-Type: '.$tepTrang[$duong][1]);
    header('Cache-Control: no-store');
    readfile(__DIR__.'/'.$tepTrang[$duong][0]);
    exit;
}

// Bày lại dữ liệu cho một chương: dựng ở tiến trình riêng rồi thay tệp, nên luôn bắt đầu từ cùng một tình huống.
if (preg_match('#^/thuc-hanh/chuong/([1-7])$#', $duong, $khop)) {
    chiTrangHuongDan();
    $ongDan = [];
    $tienTrinh = proc_open([PHP_BINARY, __DIR__.'/dung.php', $khop[1]], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ongDan, __DIR__);
    $ra = stream_get_contents($ongDan[1]).stream_get_contents($ongDan[2]);
    if (proc_close($tienTrinh) !== 0 || ! str_contains($ra, 'da san sang')) {
        traVe(['loi' => 'Chưa bày được dữ liệu cho chương này.', 'chiTiet' => mb_substr($ra, 0, 1500)], 500);
    }
    foreach (['-wal', '-shm', '-journal'] as $duoi) {
        @unlink($bai.$duoi);
    }
    rename(duongDan('du-lieu/bai-moi.sqlite'), $bai) || traVe(['loi' => 'Chưa thay được dữ liệu, bấm lại lần nữa.'], 500);
    traVe(['xong' => true]);
}

if (! is_file($bai)) {
    http_response_code(503);
    exit('Chưa có dữ liệu thực hành. Mở http://localhost:'.THUC_HANH_CONG.'/thuc-hanh trước.');
}

// Ba dòng chảy của đơn đang làm và mã QR của bàn: đọc thẳng từ dữ liệu, chỉ để xem.
if ($duong === '/thuc-hanh/dong-chay' || $duong === '/thuc-hanh/dia-chi') {
    $d = new PDO("sqlite:$bai", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $hoi = function (string $cau, array $gt = []) use ($d): array {
        $c = $d->prepare($cau);
        $c->execute($gt);

        return $c->fetchAll();
    };
    if ($duong === '/thuc-hanh/dia-chi') {
        traVe([
            'ban' => array_column($hoi('select name, id from cafe_tables where deleted_at is null'), 'id', 'name'),
            'qr' => array_column($hoi('select name, qr_token from cafe_tables where deleted_at is null'), 'qr_token', 'name'),
        ]);
    }
    $tenBan = (string) ($_GET['ban'] ?? '');
    $kenh = (string) ($_GET['kenh'] ?? '');
    $don = $tenBan !== ''
        ? $hoi('select o.* from orders o join table_sessions s on s.id = o.table_session_id join cafe_tables t on t.id = s.cafe_table_id where t.name = ? order by o.id desc limit 1', [$tenBan])[0] ?? null
        : ($kenh !== '' ? $hoi('select * from orders where channel = ? order by id desc limit 1', [$kenh])[0] ?? null : null);
    $ketQua = ['mon' => [], 'tien' => null, 'ket' => null, 'kho' => []];
    if ($don) {
        $ketQua['mon'] = $hoi("select i.name_snapshot ten, i.quantity sl, case when b.status = 'pending' then 'choxn' when b.status = 'rejected' then 'tuchoi' else i.status end tt, i.line_total tien
            from order_items i join order_batches b on b.id = i.order_batch_id where b.order_id = ? order by i.id", [$don['id']]);
        $tongMon = array_sum(array_map(fn ($m) => in_array($m['tt'], ['cancelled', 'tuchoi', 'choxn'], true) ? 0 : (int) $m['tien'], $ketQua['mon']));
        $giam = min((int) $don['discount_amount'] + (int) $don['points_discount'] + (int) $don['member_card_discount'], $tongMon);
        $daThu = (int) $hoi("select coalesce(sum(amount), 0) t from payments where order_id = ? and status = 'succeeded'", [$don['id']])[0]['t']
            - (int) $hoi('select coalesce(sum(amount), 0) t from refunds where order_id = ?', [$don['id']])[0]['t'];
        $ketQua['tien'] = ['phaiThu' => $tongMon - $giam + (int) $don['delivery_fee'] + (int) $don['surcharge_amount'], 'daThu' => $daThu, 'xong' => $don['status'] === 'completed'];
    }
    if ($ca = $hoi('select * from cash_shifts where closed_at is null order by id desc limit 1')[0] ?? null) {
        $ketQua['ket'] = (int) $ca['opening_cash']
            + (int) $hoi("select coalesce(sum(amount), 0) t from payments where cash_shift_id = ? and method = 'cash' and status = 'succeeded'", [$ca['id']])[0]['t']
            - (int) $hoi("select coalesce(sum(amount), 0) t from refunds where cash_shift_id = ? and method = 'cash'", [$ca['id']])[0]['t']
            + (int) $hoi("select coalesce(sum(case when type = 'in' then amount else -amount end), 0) t from cash_movements where cash_shift_id = ?", [$ca['id']])[0]['t'];
    }
    $ketQua['kho'] = $hoi("select name ten, unit donVi, stock_milli ton, reserved_milli giu from ingredients where name in ('Cà phê Robusta rang xay','Cà phê Arabica rang xay') order by id");
    traVe($ketQua);
}
datMoiTruong($bai);
$congKhai = maNguon().'/public';
if (str_starts_with($duong, '/storage/')) {
    $goc = realpath(duongDan('du-lieu/kho/app/public'));
    $tep = realpath($goc.substr($duong, 8));
    if ($tep === false || ! str_starts_with($tep, $goc.DIRECTORY_SEPARATOR) || ! is_file($tep)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: '.(mime_content_type($tep) ?: 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    readfile($tep);
    exit;
}
if ($duong !== '/' && is_file($congKhai.$duong)) {
    return false;
}

define('LARAVEL_START', microtime(true));
require maNguon().'/vendor/autoload.php';
$_SERVER['SCRIPT_FILENAME'] = $congKhai.'/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$app = require maNguon().'/bootstrap/app.php';
$app->booted(function (): void {
    chanDuLieuThat();
    // Thay cho việc đưa điện thoại lên quét mã đang hiện ở quầy.
    Route::middleware('web')->get('/thuc-hanh/quet', fn () => redirect('/mgmt/d06/scan/'.app(App\Domains\Management\Services\D06_Attendance\AttendanceQrService::class)->current()['token']));
    // Đổi vai: đăng nhập tài khoản thực hành của vai đó, thay cho việc bước sang máy của người khác.
    Route::middleware('web')->post('/thuc-hanh/vai/{ma}', function (Request $request, string $ma) {
        $user = User::where('email', $ma.'@thuchanh.test')->where('active', true)->firstOrFail();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['ten' => $user->name, 'nha' => parse_url(StaffMenu::home($user), PHP_URL_PATH)]);
    })->withoutMiddleware([Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
});
if (str_starts_with($duong, '/thuc-hanh/vai/')) {
    chiTrangHuongDan();
}
$app->handleRequest(Request::capture());
