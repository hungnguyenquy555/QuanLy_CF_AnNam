<?php

use App\Domains\Management\Services\D06_Attendance\AttendanceService;
use App\Domains\Management\Services\D07_Payroll\PayrollAutoService;
use App\Domains\Operations\Services\C03_Bom\RecipeService;
use App\Domains\Operations\Services\C04_Inventory\StocktakeScheduleService;
use App\Domains\System\Services\F03_Notification\NotificationScanner;
use App\Domains\System\Services\F10_Ai\EndOfDayBriefService;
use App\Models\User;
use App\Support\BackupVault;
use App\Support\ProductImage;
use App\Support\SchedulerHeartbeat;
use App\Support\ShopSettings;
use App\Support\StaffRoles;
use App\Support\TwoFactorEmail;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('cafe:create-owner', function () {
    if (User::where('role', 'owner')->exists()) {
        $this->error('Owner account already exists.');

        return 1;
    }
    $email = env('CAFE_OWNER_EMAIL');
    $password = env('CAFE_OWNER_PASSWORD');
    if (! $email || ! $password || strlen($password) < 12) {
        $this->error('Set CAFE_OWNER_EMAIL and CAFE_OWNER_PASSWORD (12+ characters) in process environment.');

        return 1;
    }
    $user = User::create(['name' => 'Chủ quán', 'email' => $email, 'password' => $password]);
    $user->role = 'owner';
    $user->save();
    $this->info('Owner account created.');

    return 0;
})->purpose('Create the first owner account using process environment variables');

Artisan::command('cafe:retire-demo-owner', function () {
    $user = User::where('email', StaffRoles::RETIRED_DEMO_OWNER)->first();
    if (! $user) {
        $this->info('Không còn tài khoản '.StaffRoles::RETIRED_DEMO_OWNER.'.');

        return 0;
    }
    if (! User::where('role', 'owner')->where('active', true)->where('id', '!=', $user->id)->exists()) {
        $this->error('Không xoá: đây là tài khoản chủ quán duy nhất đang hoạt động.');

        return 1;
    }
    DB::table('sessions')->where('user_id', $user->id)->delete();
    try {
        $user->delete();
        $this->info('Đã xoá tài khoản '.$user->email.'.');
    } catch (QueryException) {
        $user->forceFill(['active' => false])->save();
        $this->warn('Tài khoản '.$user->email.' đã có lịch sử thao tác nên được khoá vĩnh viễn thay vì xoá.');
    }

    return 0;
})->purpose('Remove the old one-click test owner account once the real owner account is used for quick sign-in');

Artisan::command('cafe:reset-owner-2fa {email? : needed only when there is more than one owner account}', function (?string $email = null) {
    $owners = User::where('role', 'owner')->whereNull('deleted_at')->orderBy('id')->pluck('email');
    if ($email === null && $owners->count() > 1) {
        $this->error('Có nhiều tài khoản chủ quán. Ghi rõ email cần mở lại: '.$owners->implode(', '));

        return 1;
    }
    $email ??= (string) $owners->first();
    $user = User::where('email', $email)->where('role', 'owner')->first();
    if (! $user) {
        $this->error('Không tìm thấy tài khoản chủ quán '.$email.'.');

        return 1;
    }
    $changes = ['two_factor' => $user->two_factor_confirmed_at !== null ? 'tắt' : 'vốn chưa bật'];
    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null, 'two_factor_email' => null, 'two_factor_email_verified_at' => null, 'active' => true, 'failed_login_count' => 0, 'locked_until' => null]);
    $this->line('Đặt mật khẩu mới cho '.$email.' (từ 12 ký tự). Bấm Enter để giữ mật khẩu cũ.');
    $password = (string) $this->secret('Mật khẩu mới');
    if ($password !== '') {
        if (mb_strlen($password) < 12 || $password !== (string) $this->secret('Nhập lại mật khẩu mới')) {
            $this->error('Mật khẩu chưa hợp lệ (ít nhất 12 ký tự và hai lần nhập phải giống nhau). Chưa thay đổi gì.');

            return 1;
        }
        $user->password = $password;
        $changes['password'] = 'đã đổi';
    }
    $user->save();
    DB::table('sessions')->where('user_id', $user->id)->delete();
    DB::table('audit_logs')->insert([
        'user_id' => null, 'action' => 'user.two_factor_reset_console', 'subject_type' => 'user', 'subject_id' => $user->id,
        'details' => json_encode($changes, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->info('Xong: '.$email.' đăng nhập lại bằng email + mật khẩu. Sau khi vào, hãy bật lại xác thực 2 lớp.');

    return 0;
})->purpose('Recover an owner account that lost its authenticator: turn off two-factor sign-in and optionally set a new password');

Artisan::command('cafe:otp-status', function () {
    $this->line('Email gửi mã: '.(TwoFactorEmail::configured() ? 'sẵn sàng, gửi từ '.config('mail.from.address') : 'chưa có hộp thư gửi (chạy cafe:otp-setup: Gmail + mật khẩu ứng dụng)'));
    foreach (User::where('role', 'owner')->where('active', true)->get() as $owner) {
        $ways = array_filter([
            $owner->two_factor_secret ? 'ứng dụng xác thực' : null,
            $owner->two_factor_email_verified_at ? 'email '.TwoFactorEmail::masked($owner->two_factor_email) : null,
        ]);
        $this->line($owner->email.': '.($ways ? 'nhận mã qua '.implode(', ', $ways) : 'chưa bật xác thực 2 lớp'));
    }

    return 0;
})->purpose('Show whether sign-in codes by email are ready, without printing any password');

Artisan::command('cafe:otp-setup', function () {
    $path = base_path('.env');
    if (! is_file($path) || ! is_writable($path)) {
        $this->error('Không ghi được file .env.');

        return 1;
    }
    $this->info('Cấu hình Gmail để gửi mã xác thực (miễn phí). Mật khẩu không hiện trên màn hình.');
    $gmail = trim((string) $this->ask('Địa chỉ Gmail dùng để gửi mã (ví dụ tenquan@gmail.com)'));
    $appPassword = str_replace(' ', '', (string) $this->secret('Mật khẩu ứng dụng 16 ký tự của Gmail (không phải mật khẩu Gmail)'));
    if (! filter_var($gmail, FILTER_VALIDATE_EMAIL) || $appPassword === '') {
        $this->warn('Chưa đủ thông tin, không thay đổi gì.');

        return 1;
    }
    $values = [
        'MAIL_MAILER' => 'smtp', 'MAIL_SCHEME' => 'smtp', 'MAIL_HOST' => 'smtp.gmail.com', 'MAIL_PORT' => '587',
        'MAIL_USERNAME' => $gmail, 'MAIL_PASSWORD' => $appPassword, 'MAIL_FROM_ADDRESS' => $gmail,
        'MAIL_FROM_NAME' => ShopSettings::get('shop_name'),
    ];
    $env = (string) file_get_contents($path);
    foreach ($values as $key => $value) {
        $line = $key.'='.match (true) {
            ! preg_match('/[\s#"\'{}$\\\\]/', $value) => $value,
            ! str_contains($value, "'") => "'".$value."'",
            default => '"'.addcslashes($value, '"\\$').'"',
        };
        $env = preg_match('/^'.$key.'=.*$/m', $env)
            ? preg_replace('/^'.$key.'=.*$/m', str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $env)
            : rtrim($env)."\n".$line."\n";
    }
    copy($path, $path.'.bak-'.date('YmdHis'));
    file_put_contents($path, $env);
    config([
        'mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.gmail.com', 'mail.mailers.smtp.port' => 587,
        'mail.mailers.smtp.username' => $gmail, 'mail.mailers.smtp.password' => $appPassword,
        'mail.from.address' => $gmail, 'mail.from.name' => $values['MAIL_FROM_NAME'],
    ]);
    $this->info('Đã lưu cấu hình Gmail vào .env (bản cũ có đuôi .bak-...).');
    $this->call('config:clear');
    $this->call('cafe:otp-status');

    return 0;
})->purpose('Enter the Gmail address and app password used to send sign-in codes; typed here, never sent in chat');

Artisan::command('cafe:otp-test {email}', function (string $email) {
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Email chưa đúng.');

        return 1;
    }
    if (! TwoFactorEmail::configured()) {
        $this->error('Chưa cấu hình hộp thư gửi mã. Chạy: php artisan cafe:otp-setup');

        return 1;
    }
    $code = (string) random_int(100000, 999999);
    if (! TwoFactorEmail::send($email, $code)) {
        $this->error('Gmail từ chối gửi. Kiểm tra lại mật khẩu ứng dụng; chi tiết trong file laravel mới nhất ở storage/logs.');

        return 1;
    }
    $this->info('Đã gửi mã thử '.$code.' đến '.TwoFactorEmail::masked($email).'. Mở hộp thư (cả mục Thư rác) để kiểm tra.');

    return 0;
})->purpose('Send one test sign-in code by email to check that the Gmail settings work');

Artisan::command('cafe:fill-menu-photos {--dry-run : Chỉ liệt kê, không lưu}', function () {
    // Thứ tự quan trọng: từ khoá cụ thể đứng trước từ khoá chung.
    $rules = [
        'bạc xỉu' => 'p07', 'kem muối' => 'p06', 'cốt dừa' => 'p09', 'americano' => 'p03', 'cappuccino' => 'p04', 'capuchino' => 'p04',
        'cà phê kem trứng' => 'p08', 'cacao kem trứng' => 'p18', 'sữa tươi' => 'p44', 'sữa đá' => 'p02', 'nâu' => 'p02',
        'đen' => 'p01', 'phin' => 'p01', 'espresso' => 'p03', 'cà phê' => 'p01', 'coffee' => 'p01',
        'matcha' => 'p11', 'ca cao' => 'p19', 'cacao' => 'p19', 'socola' => 'p16', 'chocolate' => 'p16',
        'chanh dây' => 'p47', 'đào' => 'p23', 'vải' => 'p22', 'gừng' => 'p20', 'hoa cúc' => 'p24', 'nhài' => 'p25', 'lài' => 'p25',
        'ô long' => 'p28', 'oolong' => 'p28', 'chanh' => 'p21', 'trà' => 'p21',
        'sinh tố bơ' => 'p31', 'mãng cầu' => 'p32', 'xoài' => 'p33', 'sinh tố' => 'p33', 'bơ' => 'p35',
        'sữa chua' => 'p38', 'yến mạch' => 'p45', 'sữa' => 'p40',
        'dưa hấu' => 'p48', 'lựu' => 'p51', 'ổi' => 'p55', 'táo' => 'p52', 'dứa' => 'p53', 'thơm' => 'p53', 'sấu' => 'p54',
        'dừa' => 'p50', 'cam' => 'p49', 'nước ép' => 'p49', 'kem' => 'p34',
    ];
    $photos = config('menu_photos.photos');
    $pathFor = function (string $key) use ($photos): ?string {
        $file = $photos[$key]['file'] ?? null;
        if (! $file) {
            return null;
        }
        $thumb = 'menu-images/thumbs/'.pathinfo($file, PATHINFO_FILENAME).'.jpg';

        return is_file(public_path($thumb)) ? $thumb : (is_file(public_path($file)) ? $file : null);
    };
    $rows = [];
    foreach (DB::table('products')->get(['id', 'name', 'image_path']) as $product) {
        if ($product->image_path && (! str_starts_with($product->image_path, 'menu-images/') || is_file(public_path($product->image_path)))) {
            continue;
        }
        $path = ProductImage::bundledFor($product->name);
        $path = $path && is_file(public_path($path)) ? $path : null;
        if (! $path) {
            $name = mb_strtolower($product->name);
            foreach ($rules as $word => $key) {
                if (str_contains($name, $word) && ($path = $pathFor($key))) {
                    break;
                }
            }
        }
        $rows[] = [$product->id, $product->name, $product->image_path ?: '(trống)', $path ?: 'không tìm được ảnh phù hợp'];
        if ($path && ! $this->option('dry-run')) {
            DB::table('products')->where('id', $product->id)->update(['image_path' => $path, 'updated_at' => now()]);
        }
    }
    $icons = ['trái cây' => '🍹', 'nước ép' => '🍹', 'sinh tố' => '🥤', 'trà' => '🍵', 'sữa' => '🥛', 'kem' => '🍨', 'matcha' => '🍵', 'cà phê' => '☕', 'bánh' => '🍰'];
    $categoryRows = [];
    foreach (DB::table('categories')->where(fn ($q) => $q->whereNull('icon')->orWhere('icon', ''))->get(['id', 'name']) as $category) {
        $icon = '🥤';
        foreach ($icons as $word => $emoji) {
            if (str_contains(mb_strtolower($category->name), $word)) {
                $icon = $emoji;
                break;
            }
        }
        $categoryRows[] = [$category->id, $category->name, $icon];
        if (! $this->option('dry-run')) {
            DB::table('categories')->where('id', $category->id)->update(['icon' => $icon, 'updated_at' => now()]);
        }
    }
    $this->table(['ID', 'Món', 'Ảnh cũ', 'Ảnh mới'], $rows);
    $this->table(['ID', 'Danh mục', 'Biểu tượng'], $categoryRows);
    if (! $this->option('dry-run')) {
        DB::table('audit_logs')->insert([
            'user_id' => null, 'action' => 'menu.photos_filled_console', 'subject_type' => 'product', 'subject_id' => 0,
            'details' => json_encode(['products' => count(array_filter($rows, fn ($row) => str_starts_with($row[3], 'menu-images'))), 'categories' => count($categoryRows)]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $this->info(($this->option('dry-run') ? 'Xem trước: ' : 'Đã gán ảnh cho ').count(array_filter($rows, fn ($row) => str_starts_with($row[3], 'menu-images'))).' món, biểu tượng cho '.count($categoryRows).' danh mục.');

    return 0;
})->purpose('Give every dish without a photo a matching bundled sample photo, and every category without an icon an emoji');

Artisan::command('cafe:backup-key', function () {
    $this->line('base64:'.base64_encode(random_bytes(32)));
    $this->warn('Dán chuỗi trên vào CAFE_BACKUP_KEY trong app/.env và lưu thêm một bản ở nơi khác (ví dụ trình quản lý mật khẩu). Mất khóa là không khôi phục được.');
})->purpose('Tạo khóa mã hóa bản sao lưu');

Artisan::command('cafe:backup-decrypt {file : Tệp sao lưu có đuôi .enc} {--out= : Tệp đầu ra}', function (string $file) {
    $key = BackupVault::key();
    if ($key === null || ! is_file($file)) {
        $this->error($key === null ? 'Chưa đặt CAFE_BACKUP_KEY.' : 'Không thấy tệp '.$file);

        return 1;
    }
    $isSqlDump = str_ends_with($file, '.sql.gz.enc');
    $out = $this->option('out') ?: ($isSqlDump ? preg_replace('/\.gz\.enc$/', '', $file).'.restored.sql' : preg_replace('/(\.zip)?\.enc$/', '', $file).'.da-giai-ma.zip');
    try {
        BackupVault::decryptFile($file, $out, $key);
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }
    $this->info('Đã giải mã: '.$out.($isSqlDump ? ' — nạp vào MySQL bằng: mysql -u <user> -p <database> < "'.$out.'"' : '. Tệp này chưa mã hóa, hãy xóa khi dùng xong.'));

    return 0;
})->purpose('Giải mã một bản sao lưu để khôi phục');

// Laravel 13.49 in "DONE" cả khi việc hẹn giờ thất bại, nên tự thêm một dòng LỖI vào hen-gio.log.
Event::listen(function (ScheduledTaskFailed $failed): void {
    echo PHP_EOL.'  LỖI  '.$failed->task->getSummaryForDisplay().': '.$failed->exception->getMessage().' Xem file laravel mới nhất trong storage/logs.'.PHP_EOL.'  ';
});

Schedule::command('cafe:backup --keep=30')
    ->dailyAt('02:30')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(60)
    ->description('Sao lưu cơ sở dữ liệu hằng ngày, giữ 30 bản gần nhất');

Schedule::command('cafe:backup --keep=30 --if-missing')
    ->hourlyAt(10)
    ->between('03:00', '23:59')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(60)
    ->description('Sao lưu bù khi máy quán tắt lúc 02:30 hoặc chưa gửi được bản ngoài máy');

Schedule::call(fn () => SchedulerHeartbeat::beat())
    ->everyMinute()
    ->description('Báo cho trang Hệ thống biết bộ hẹn giờ đang chạy');

Artisan::command('cafe:recipes-apply-due', function (): int {
    $result = app(RecipeService::class)->runDueVersions();
    $this->info('Đã áp dụng '.$result['applied'].' phiên bản công thức đến hạn, lỗi '.$result['failed'].'.');
    if ($result['failed'] > 0) {
        $this->error($result['failed'].' phiên bản đến hạn chưa áp dụng được. Xem file laravel mới nhất trong storage/logs.');

        return 1;
    }

    return 0;
})->purpose('Áp dụng các phiên bản công thức (C03) đã đến thời điểm hiệu lực');

Schedule::command('cafe:recipes-apply-due')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->description('Tự áp dụng phiên bản công thức hẹn giờ (C03.04)');

Artisan::command('cafe:stocktakes-open-due {--date= : Ngày cần mở phiên (YYYY-MM-DD), mặc định hôm nay}', function (): int {
    $date = $this->option('date') ? CarbonImmutable::parse((string) $this->option('date'))->startOfDay() : null;
    $result = app(StocktakeScheduleService::class)->runDue($date);
    $this->info('Đã mở '.$result['opened'].' phiên kiểm kê định kỳ theo lịch, lỗi '.$result['failed'].'.');
    if ($result['failed'] > 0) {
        $this->error($result['failed'].' lịch kiểm kê đến hạn chưa mở được. Xem file laravel mới nhất trong storage/logs.');

        return 1;
    }

    return 0;
})->purpose('Mở các phiên kiểm kê định kỳ (C04.10) đến hạn theo lịch');

Schedule::command('cafe:stocktakes-open-due')
    ->hourlyAt(5)
    ->between('05:00', '23:59')
    ->withoutOverlapping(60)
    ->description('Tự mở phiên kiểm kê định kỳ theo lịch (C04.10), mỗi giờ để không lỡ ngày máy tắt lúc sáng');

Artisan::command('cafe:attendance-auto-close', function (): int {
    $result = app(AttendanceService::class)->runAutoClose();
    $this->info('Đã tự đóng '.$result['closed'].' ca làm việc đã hết giờ.');
    if ($result['skipped'] > 0) {
        $this->warn('Bỏ qua '.$result['skipped'].' ca đã hết giờ của tài khoản bị khóa, đã xóa hoặc đã nghỉ việc: quản lý cần chốt giờ ra.');
    }
    if ($result['failed'] > 0) {
        $this->error($result['failed'].' ca không đóng được vì lỗi. Xem file laravel mới nhất trong storage/logs.');

        return 1;
    }

    return 0;
})->purpose('Tự đóng ca làm việc đã hết giờ mà nhân viên chưa ra ca (D06), chờ quản lý xác nhận');

Schedule::command('cafe:attendance-auto-close')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->description('Tự đóng ca làm việc đã hết giờ (D06, chấm công QR)');

Artisan::command('cafe:payroll-auto', function (): int {
    $result = app(PayrollAutoService::class)->refresh();
    $this->info('Bảng lương tự lập: mở mới '.$result['created'].', cập nhật '.$result['updated'].', vướng '.count($result['problems']).'.');
    foreach ($result['problems'] as $problem) {
        $this->warn($problem['message']);
    }

    return 0;
})->purpose('Lập và cập nhật bảng lương nháp của tháng từ giờ chấm công (D07.11) khi chủ quán đã bật');

// Trang Bảng lương tự tính lại mỗi khi mở; lịch này để bảng của tháng vẫn có khi không ai mở trang.
Schedule::command('cafe:payroll-auto')
    ->everyTenMinutes()
    ->withoutOverlapping(10)
    ->description('Lập và cập nhật bảng lương nháp của tháng (D07.11)');

Schedule::call(fn () => app(NotificationScanner::class)->scanIfDue())
    ->everyMinute()
    ->name('Tìm việc cần thông báo cho nhân viên, kể cả khi không ai mở web (F03)')
    ->withoutOverlapping(10);

Artisan::command('cafe:daily-brief {--date= : Ngày báo cáo (YYYY-MM-DD), mặc định hôm nay} {--notify : Gửi thông báo cho chủ quán}', function (): int {
    $rawDate = $this->option('date');
    if (is_string($rawDate) && $rawDate !== '') {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) !== 1) {
            $this->error('Ngày phải có dạng YYYY-MM-DD.');

            return 1;
        }
        $date = CarbonImmutable::parse($rawDate);
    } else {
        $date = CarbonImmutable::now();
    }

    $result = app(EndOfDayBriefService::class)->runScheduledBrief($date, (bool) $this->option('notify'));
    if ($result['skipped']) {
        $this->info('Bỏ qua báo cáo ngày '.$date->toDateString().' ('.$result['reason'].').');

        return 0;
    }

    $this->info('Đã tạo báo cáo cuối ngày '.$date->toDateString().' (#'.$result['insight_id'].', nguồn: '.$result['source'].', đã báo: '.$result['notified'].' chủ quán).');

    return 0;
})->purpose('Tổng hợp bản tin Trợ lý cuối ngày (F10) và tùy chọn gửi thông báo cho chủ quán');

Schedule::command('cafe:daily-brief --notify')
    ->dailyAt('22:00')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping(30)
    ->description('Tổng hợp báo cáo Trợ lý cuối ngày (F10)');
