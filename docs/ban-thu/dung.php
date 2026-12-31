<?php

/**
 * Dựng bản thử từ dữ liệu quán thật (chỉ đọc quán thật): bỏ hộp thư, phiên đăng nhập và xác thực 2 lớp, thêm tài khoản chủ quán thử.
 *   php dung.php      đã có du-lieu/thu.sqlite thì chỉ chạy các migration còn thiếu; muốn dựng lại từ đầu thì đổi tên tệp cũ trước
 */
require __DIR__.'/chung.php';
date_default_timezone_set('Asia/Ho_Chi_Minh');
$dich = choThu('du-lieu/thu.sqlite');
if (is_file($dich)) {
    // Nút đăng nhập nhanh tìm tài khoản theo địa chỉ mẫu mới (từ 31/12/2026): đổi trong bản thử đã dựng trước đó.
    $banCu = new PDO("sqlite:$dich", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (['admin@annam.local' => 'chuquan@quanmau.test'] + ['demo.thungan@annam.test' => 'thungan@quanmau.test', 'demo.phache@annam.test' => 'phache@quanmau.test', 'mau.quanly@annam.test' => 'quanly@quanmau.test', 'mau.thukho@annam.test' => 'thukho@quanmau.test', 'mau.phucvu@annam.test' => 'phucvu@quanmau.test',] as $cu => $moi) {
        foreach (['users', 'employees'] as $bang) {
            $banCu->prepare("update or ignore $bang set email = ? where email = ?")->execute([$moi, $cu]);
        }
    }
    $banCu = null;
    nangCapBanThu($dich);
    exit("Da co ban thu, giu nguyen du lieu.\n");
}
datMoiTruongThu($dich);
$chon = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
(new PDO('sqlite:'.maNguonThu().'/database/database.sqlite', null, null, $chon + [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]))->exec("vacuum into '$dich'");
$d = new PDO("sqlite:$dich", null, null, $chon);
$luc = date('Y-m-d H:i:s');
$d->exec("delete from settings where key in ('mail_gmail_address', 'mail_gmail_password', 'shop_name')");
foreach (['sessions', 'cache', 'password_reset_tokens', 'customer_password_reset_tokens'] as $bang) {
    $d->exec("delete from $bang");
}
$d->prepare('insert into settings (key, value, created_at, updated_at) values (?, ?, ?, ?)')->execute(['shop_name', 'An Nam Café · BẢN THỬ', $luc, $luc]);
$cot = array_filter(array_column($d->query('pragma table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name'), fn ($c) => str_starts_with($c, 'two_factor') || $c === 'remember_token');
$d->exec('update users set '.implode(', ', array_map(fn ($c) => "$c = null", $cot)));
$d->prepare("update users set email = 'chuquan@quanmau.test', name = 'Chủ quán (bản thử)', role = 'owner', active = 1, deleted_at = null, failed_login_count = 0, locked_until = null, email_verified_at = ?, password = ? where id = 1")
    ->execute([$luc, password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT)]);
$anh = maNguonThu().'/storage/app/public';
if (is_dir($anh)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($anh, FilesystemIterator::SKIP_DOTS)) as $tep) {
        $toi = choThu('du-lieu/kho/app/public').substr(str_replace('\\', '/', $tep->getPathname()), strlen($anh));
        is_dir(dirname($toi)) || mkdir(dirname($toi), 0777, true);
        copy($tep->getPathname(), $toi);
    }
}
nangCapBanThu($dich);
echo 'Da dung ban thu: '.$d->query('select count(*) from products where discontinued_at is null')->fetchColumn()." mon dang ban.\n";
