<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Free sign-in codes by email, sent through the shop's own mailbox (for example Gmail SMTP with an app password).
 */
class TwoFactorEmail
{
    public static function configured(): bool
    {
        $mailer = (string) config('mail.default');

        return ! in_array($mailer, ['', 'log', 'array'], true)
            && filled(config('mail.from.address'))
            && ($mailer !== 'smtp' || (filled(config('mail.mailers.smtp.username')) && filled(config('mail.mailers.smtp.password'))));
    }

    public static function send(string $email, string $code): bool
    {
        if (! self::configured()) {
            return false;
        }
        $shop = ShopSettings::get('shop_name') ?: 'An Nam Café';
        try {
            Mail::raw(
                "Mã xác thực đăng nhập {$shop} của bạn là: {$code}\n\nMã hết hạn sau 5 phút. Không chia sẻ mã này cho bất kỳ ai.\nNếu bạn không vừa đăng nhập, hãy đổi mật khẩu ngay.",
                fn ($message) => $message->to($email)->subject("{$code} là mã xác thực {$shop}")
            );

            return true;
        } catch (\Throwable $e) {
            Log::warning('Email OTP failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public static function masked(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2).'•••@'.$domain;
    }
}
