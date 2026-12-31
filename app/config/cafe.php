<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Owner two-factor sign-in
    |--------------------------------------------------------------------------
    |
    | When enabled, an owner account must set up an authenticator app before it
    | can open staff or admin pages. On by default in production.
    |
    */

    'require_owner_2fa' => (bool) env('CAFE_REQUIRE_OWNER_2FA', env('APP_ENV') === 'production'),

    /*
    |--------------------------------------------------------------------------
    | Quick sign-in with test accounts
    |--------------------------------------------------------------------------
    |
    | Shows one-click buttons on the sign-in page for a test owner, cashier
    | and barista account, to try each role's screens. Anyone who can open
    | the sign-in page can use them, so keep it off once the shop is live.
    | It never works in production.
    |
    */

    'demo_login' => (bool) env('CAFE_DEMO_LOGIN', false),

    /*
    |--------------------------------------------------------------------------
    | Backups (F07)
    |--------------------------------------------------------------------------
    |
    | key: base64 of 32 random bytes (php artisan cafe:backup-key). Backups are
    | encrypted with it. disk: a filesystem disk outside this computer that
    | receives a copy, e.g. "offsite" (a synced cloud folder or USB drive set by
    | CAFE_BACKUP_OFFSITE_PATH) or "s3". "php artisan cafe:backup-setup <folder>"
    | fills in both. path: the backup folder on this computer. mysqldump: full
    | path of that program, only needed for MySQL when it is not found by itself.
    |
    */

    'backup' => [
        'key' => env('CAFE_BACKUP_KEY'),
        'disk' => env('CAFE_BACKUP_DISK'),
        'path' => env('CAFE_BACKUP_PATH', storage_path('app/private/backups')),
        'mysqldump' => env('MYSQLDUMP_BINARY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reading text from photos of documents (OCR)
    |--------------------------------------------------------------------------
    |
    | Full path of the Tesseract program, used on uploaded photos of invoices
    | and contracts. Only needed when it is not in its usual Windows folder;
    | without the program the photo is kept for reading by hand.
    |
    */

    'tesseract' => env('TESSERACT_BINARY'),

    /*
    |--------------------------------------------------------------------------
    | HTTPS & trusted reverse proxy (PR 2)
    |--------------------------------------------------------------------------
    |
    | Turn on CAFE_FORCE_HTTPS when the shop runs behind a public HTTPS domain.
    | TRUSTED_PROXIES lists the proxy IPs (or "*" when isolated behind a single
    | reverse proxy such as Caddy/Nginx/Cloudflare).
    |
    */

    'force_https' => (bool) env('CAFE_FORCE_HTTPS', false),

    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    |--------------------------------------------------------------------------
    | Cloudflare Turnstile CAPTCHA (PR 2)
    |--------------------------------------------------------------------------
    |
    | Enabled automatically when both site_key and secret_key are filled in.
    |
    */

    'captcha' => [
        'site_key' => (string) env('CAPTCHA_SITE_KEY', ''),
        'secret_key' => (string) env('CAPTCHA_SECRET_KEY', ''),
        'verify_url' => (string) env('CAPTCHA_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bank transfer reconciliation webhook (PR 2)
    |--------------------------------------------------------------------------
    |
    | Disabled until BANK_WEBHOOK_SECRET is configured. When account_number is
    | empty, the shop's VietQR bank account setting is used.
    |
    */

    'bank_webhook' => [
        'secret' => (string) env('BANK_WEBHOOK_SECRET', ''),
        'account_number' => (string) env('BANK_WEBHOOK_ACCOUNT', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | End-of-day assistant (PR 3 / F10)
    |--------------------------------------------------------------------------
    |
    | Works 100% offline using deterministic rules when gemini_api_key is empty.
    | When configured, aggregated operational figures (never customer PII) are
    | sent to Gemini to write commentary and restock recommendations.
    |
    */

    'ai' => [
        'gemini_api_key' => (string) env('GEMINI_API_KEY', ''),
        'gemini_model' => (string) env('GEMINI_MODEL', 'gemini-3.6-flash'),
        'gemini_endpoint' => (string) env('GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta/interactions'),
    ],

];
