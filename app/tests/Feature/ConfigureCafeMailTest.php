<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ConfigureCafeMailTest extends TestCase
{
    public function test_configuration_preserves_other_settings_and_never_prints_password(): void
    {
        $directory = sys_get_temp_dir().'/annam-mail-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory);
        File::put($directory.'/.env', "APP_NAME=Cafe\nMAIL_MAILER=log\n");
        $originalPath = $this->app->environmentPath();
        $this->app->useEnvironmentPath($directory);
        try {
            $this->artisan('cafe:configure-mail')
                ->expectsQuestion('Email Gmail dùng để gửi mã', 'sender@gmail.com')
                ->expectsQuestion('Mật khẩu ứng dụng Gmail (16 chữ cái, không phải mật khẩu đăng nhập Gmail)', 'abcd efgh ijkl mnop')
                ->doesntExpectOutputToContain('abcdefghijklmnop')
                ->assertSuccessful();
            $content = File::get($directory.'/.env');
            $this->assertStringContainsString('APP_NAME=Cafe', $content);
            $this->assertStringContainsString('MAIL_MAILER=smtp', $content);
            $this->assertStringContainsString('MAIL_PASSWORD=abcdefghijklmnop', $content);
            $this->assertStringContainsString('MAIL_SCHEME=smtps', $content);
        } finally {
            $this->app->useEnvironmentPath($originalPath);
            File::delete($directory.'/.env');
            File::deleteDirectory($directory);
        }
    }
}
