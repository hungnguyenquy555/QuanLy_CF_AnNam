<?php

namespace App\Console\Commands;

use App\Support\ShopMailbox;
use Illuminate\Console\Command;

class ConfigureCafeMail extends Command
{
    protected $signature = 'cafe:configure-mail';

    protected $description = 'Cấu hình Gmail gửi mã xác thực, nhập mật khẩu ứng dụng ở chế độ ẩn';

    public function handle(): int
    {
        $email = trim((string) $this->ask('Email Gmail dùng để gửi mã'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with(strtolower($email), '@gmail.com')) {
            $this->error('Nhập địa chỉ Gmail hợp lệ.');

            return self::FAILURE;
        }
        $password = ShopMailbox::normalizeAppPassword((string) $this->secret('Mật khẩu ứng dụng Gmail (16 chữ cái, không phải mật khẩu đăng nhập Gmail)'));
        if (! preg_match('/^[a-zA-Z]{16}$/', $password)) {
            $this->error('Mật khẩu ứng dụng Gmail phải có 16 chữ cái.');

            return self::FAILURE;
        }
        $path = app()->environmentFilePath();
        if (! is_file($path) || ! is_writable($path)) {
            $this->error('Không thể ghi file cấu hình môi trường trên máy chủ.');

            return self::FAILURE;
        }
        $content = file_get_contents($path);
        $values = ['MAIL_MAILER' => 'smtp', 'MAIL_SCHEME' => 'smtps', 'MAIL_HOST' => 'smtp.gmail.com', 'MAIL_PORT' => '465', 'MAIL_USERNAME' => $email, 'MAIL_PASSWORD' => $password, 'MAIL_FROM_ADDRESS' => $email, 'MAIL_URL' => 'null'];
        foreach ($values as $key => $value) {
            $line = $key.'='.$value;
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
            $content = preg_match($pattern, $content)
                ? preg_replace_callback($pattern, fn () => $line, $content)
                : rtrim($content).PHP_EOL.$line.PHP_EOL;
        }
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            $this->error('Không lưu được cấu hình gửi thư.');

            return self::FAILURE;
        }
        $this->call('config:clear');
        $this->info('Đã lưu cấu hình Gmail. Nếu máy chủ chưa cập nhật, hãy khởi động lại rồi bấm Gửi mã xác nhận. Việc nhận thư sẽ được kiểm tra khi gửi mã.');

        return self::SUCCESS;
    }
}
