<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\EnvFile;
use App\Support\ShopSettings;
use App\Support\VietQr;
use Dotenv\Dotenv;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Question\ChoiceQuestion;

/**
 * First set-up on the computer of a new shop. Every answer is checked before anything is written, and a computer that
 * already has accounts is left exactly as it is.
 */
#[Signature('cafe:install
    {--name= : Tên quán}
    {--address= : Địa chỉ quán}
    {--phone= : Điện thoại quán}
    {--bank= : Ngân hàng nhận chuyển khoản, ví dụ Vietcombank}
    {--account= : Số tài khoản nhận chuyển khoản}
    {--holder= : Tên chủ tài khoản}
    {--email= : Email đăng nhập của chủ quán}
    {--port=8001 : Cổng mở web trên máy này}')]
#[Description('Cài cho một quán mới: hỏi thông tin quán, tạo khóa, dữ liệu trống và tài khoản chủ quán')]
class CafeInstall extends Command
{
    private const NO_BANK = 'Để sau';

    private const PASSWORD_LENGTH = 12;

    public function handle(): int
    {
        if ($this->hasAccounts()) {
            $this->error('Máy này đã cài cho một quán rồi (đã có tài khoản). Không thay đổi gì.');
            $this->line('Muốn cài cho quán khác: giải nén bản giao vào một thư mục mới rồi chạy lệnh này ở đó.');

            return self::FAILURE;
        }

        $this->info('Cài phần mềm cho quán mới. Câu nào chưa biết thì bấm Enter, sửa sau trong trang Cài đặt.');
        try {
            $shop = [
                'shop_name' => $this->answer('name', 'Tên quán', ['required', 'string', 'max:80']),
                'shop_address' => $this->answer('address', 'Địa chỉ quán', ['nullable', 'string', 'max:200']),
                'shop_phone' => $this->answer('phone', 'Điện thoại quán', ['nullable', 'string', 'max:30']),
            ] + $this->bank();
            $email = $this->answer('email', 'Email đăng nhập của chủ quán', ['required', 'email', 'max:255']);
            $port = (int) $this->answer('port', 'Cổng mở web', ['required', 'integer', 'between:1024,65535']);
            $password = $this->password();
        } catch (RuntimeException $problem) {
            $this->error($problem->getMessage().' Chưa thay đổi gì.');

            return self::FAILURE;
        }

        $this->writeEnvironment($shop['shop_name'], $port);
        $this->prepareDatabase();
        DB::transaction(function () use ($shop, $email, $password): void {
            ShopSettings::save($shop);
            $owner = new User(['name' => 'Chủ quán', 'email' => $email, 'password' => $password]);
            $owner->forceFill(['role' => 'owner', 'active' => true])->save();
            DB::table('branches')->where('is_default', true)->update(['address' => $shop['shop_address'] ?: null, 'phone' => $shop['shop_phone'] ?: null, 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['user_id' => $owner->id, 'action' => 'system.installed', 'subject_type' => 'settings', 'subject_id' => 0,
                'details' => json_encode(['shop_name' => $shop['shop_name']], JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->nextSteps($shop['shop_name'], $email, $port);

        return self::SUCCESS;
    }

    private function hasAccounts(): bool
    {
        $file = $this->sqliteFile();

        return ($file === null || is_file($file)) && Schema::hasTable('users') && DB::table('users')->exists();
    }

    /**
     * The SQLite file this copy keeps its data in; null for MySQL and for a database held in memory.
     */
    private function sqliteFile(): ?string
    {
        $connection = config('database.connections.'.config('database.default'));

        return ($connection['driver'] ?? '') === 'sqlite' && $connection['database'] !== ':memory:' ? $connection['database'] : null;
    }

    /**
     * The value given on the command line, or else typed by the person, who gets three tries.
     *
     * @param  array<int, string>  $rules
     */
    private function answer(string $option, string $question, array $rules): string
    {
        $given = $this->option($option);
        for ($try = 1; ; $try++) {
            $value = trim((string) ($given ?? $this->typed($question)));
            $check = Validator::make(['answer' => $value === '' ? null : $value], ['answer' => $rules], [], ['answer' => mb_strtolower($question)]);
            if ($check->passes()) {
                return $value;
            }
            if ($given !== null || $try === 3) {
                throw new RuntimeException($check->errors()->first());
            }
            $this->warn($check->errors()->first());
        }
    }

    /**
     * The account that receives transfers, shown to guests as a payment QR code. It may be filled in later.
     *
     * @return array<string, string>
     */
    private function bank(): array
    {
        $given = $this->option('bank');
        $question = new ChoiceQuestion('Ngân hàng nhận chuyển khoản', [self::NO_BANK, ...array_values(VietQr::BANKS)], 0);
        // Completing the name while typing leaves stray digits on the line in a plain Windows console.
        $question->setAutocompleterValues(null);
        $name = $given ?? $this->output->askQuestion($question);
        if ($name === self::NO_BANK) {
            return [];
        }
        $bin = array_search(mb_strtolower(trim($name)), array_map(mb_strtolower(...), VietQr::BANKS), true);
        if ($bin === false) {
            throw new RuntimeException('Không có ngân hàng "'.$name.'" trong danh sách.');
        }

        return [
            'bank_bin' => (string) $bin,
            'bank_name' => VietQr::BANKS[$bin],
            'bank_account_number' => $this->answer('account', 'Số tài khoản', ['required', 'string', 'max:30', 'regex:/^[0-9 ]+$/']),
            'bank_account_name' => $this->answer('holder', 'Tên chủ tài khoản', ['required', 'string', 'max:80']),
        ];
    }

    /**
     * Only the owner knows it: it is typed twice, hidden, and never taken from the command line, where it would stay in the history.
     */
    private function password(): string
    {
        for ($try = 1; $try <= 3; $try++) {
            $password = $this->typed('Đặt mật khẩu đăng nhập, từ '.self::PASSWORD_LENGTH.' ký tự (máy giấu chữ bạn gõ)', secret: true);
            if (mb_strlen($password) < self::PASSWORD_LENGTH) {
                $this->warn('Mật khẩu cần ít nhất '.self::PASSWORD_LENGTH.' ký tự.');

                continue;
            }
            if ($password === $this->typed('Gõ lại mật khẩu', secret: true)) {
                return $password;
            }
            $this->warn('Hai lần gõ không giống nhau.');
        }

        throw new RuntimeException('Chưa đặt được mật khẩu.');
    }

    /**
     * What the person types. A Windows console hands PHP its text in an old code page that has no letters like "ộ" or "ử",
     * so there PowerShell reads the line, as Unicode, and passes it on.
     */
    private function typed(string $question, bool $secret = false): string
    {
        if (PHP_OS_FAMILY === 'Windows' && ! $this->laravel->runningUnitTests() && stream_isatty(STDIN)) {
            $this->line("\n <info>".OutputFormatter::escape($question).'</info>:');
            $this->output->write(' > ');
            $read = $secret
                ? '$line = [Runtime.InteropServices.Marshal]::PtrToStringUni([Runtime.InteropServices.Marshal]::SecureStringToGlobalAllocUnicode((Read-Host -AsSecureString)))'
                : '$line = Read-Host';
            $process = proc_open(['powershell', '-NoProfile', '-Command', $read.'; [Console]::Out.Write("<" + [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes([string]$line)) + ">")'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
            $sent = $process ? (string) stream_get_contents($pipes[1]) : '';
            if ($process && proc_close($process) === 0 && preg_match('/<([A-Za-z0-9+\/=]*)>$/', $sent, $line) === 1) {
                return (string) base64_decode($line[1]);
            }
        }

        return (string) ($secret ? $this->secret($question) : $this->ask($question));
    }

    /**
     * Fills in app/.env. Keys that are already there are kept: replacing them would lock existing data and backups.
     */
    private function writeEnvironment(string $shopName, int $port): void
    {
        $path = app()->environmentFilePath();
        if (! is_file($path) && ! copy(base_path('.env.example'), $path)) {
            throw new RuntimeException('Không tạo được tệp '.$path.'.');
        }
        $current = Dotenv::parse((string) file_get_contents($path));
        $values = ['APP_NAME' => $shopName, 'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://localhost:'.$port, 'CAFE_DEMO_LOGIN' => 'false'];
        foreach (['APP_KEY' => 'app.key', 'CAFE_BACKUP_KEY' => 'cafe.backup.key'] as $name => $setting) {
            if (($current[$name] ?? '') === '') {
                $values[$name] = 'base64:'.base64_encode(random_bytes(32));
                config([$setting => $values[$name]]);
            }
        }
        EnvFile::set($values);
    }

    private function prepareDatabase(): void
    {
        $file = $this->sqliteFile();
        if ($file !== null && ! is_file($file)) {
            File::ensureDirectoryExists(dirname($file));
            touch($file);
        }
        $this->line('Đang tạo dữ liệu trống...');
        if ($this->callSilently('migrate', ['--force' => true]) !== self::SUCCESS) {
            throw new RuntimeException('Chưa tạo được dữ liệu. Chạy "php artisan migrate" để xem lỗi, rồi chạy lại lệnh cài.');
        }
    }

    private function nextSteps(string $shopName, string $email, int $port): void
    {
        $this->newLine();
        $this->info('Đã cài xong cho '.$shopName.'. Việc làm tiếp:');
        $this->line('1. Mở web bằng chay-web.bat, vào http://localhost:'.$port.'/login, đăng nhập bằng '.$email.' và mật khẩu vừa đặt.');
        $this->line('2. Lần đầu vào, web yêu cầu bật mã xác thực hai lớp. Cài ứng dụng Google Authenticator trên điện thoại để quét mã.');
        $this->line('3. Chọn nơi cất bản sao lưu ngoài máy: php artisan cafe:backup-setup "thư mục trên USB hoặc Google Drive"');
        $this->line('4. Chép dòng CAFE_BACKUP_KEY trong tệp app/.env sang một nơi khác máy này. Mất khóa là không mở được bản sao lưu.');
        $this->line('5. Vào Cài đặt để đổi logo và màu, rồi thêm món, bàn và nhân viên.');
    }
}
