<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cloudflare Turnstile anti-bot check for public login, registration and password-reset forms.
 * Stays inactive until both CAPTCHA_SITE_KEY and CAPTCHA_SECRET_KEY are set.
 */
final class TurnstileCaptcha
{
    public static function enabled(): bool
    {
        return self::siteKey() !== '' && self::secretKey() !== '';
    }

    public static function siteKey(): string
    {
        return trim((string) config('cafe.captcha.site_key', ''));
    }

    private static function secretKey(): string
    {
        return trim((string) config('cafe.captcha.secret_key', ''));
    }

    public static function verify(Request $request): bool
    {
        if (! self::enabled()) {
            return true;
        }

        $token = trim((string) $request->input('cf-turnstile-response', ''));
        if ($token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post((string) config('cafe.captcha.verify_url', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'), [
                    'secret' => self::secretKey(),
                    'response' => $token,
                    'remoteip' => (string) $request->ip(),
                ]);

            return $response->successful() && $response->json('success') === true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function errorMessage(): string
    {
        return 'Vui lòng hoàn thành xác minh chống robot rồi thử lại.';
    }
}
