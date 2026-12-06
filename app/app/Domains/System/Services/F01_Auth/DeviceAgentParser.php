<?php

namespace App\Domains\System\Services\F01_Auth;

/**
 * Pure helper for parsing User-Agent headers into readable Vietnamese device labels and masking PII.
 */
final class DeviceAgentParser
{
    /**
     * @return array{device_label: string, browser: string, os: string, device_type: string, raw_short: string}
     */
    public static function parse(?string $userAgent): array
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return [
                'device_label' => 'Thiết bị không xác định',
                'browser' => 'Không rõ trình duyệt',
                'os' => 'Không rõ hệ điều hành',
                'device_type' => 'unknown',
                'raw_short' => '',
            ];
        }

        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Microsoft Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Chrome/') && ! str_contains($ua, 'Chromium') => 'Google Chrome',
            str_contains($ua, 'Firefox/') => 'Mozilla Firefox',
            str_contains($ua, 'Safari/') && ! str_contains($ua, 'Chrome/') => 'Safari',
            str_contains($ua, 'PostmanRuntime') => 'Postman',
            str_contains($ua, 'curl/') => 'cURL / CLI',
            default => 'Trình duyệt khác',
        };

        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone (iOS)',
            str_contains($ua, 'iPad') => 'iPad (iPadOS)',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows NT 10.0'), str_contains($ua, 'Windows NT 11.0') => 'Windows 10/11',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X'), str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Hệ điều hành khác',
        };

        $deviceType = match (true) {
            str_contains($ua, 'iPhone') || (str_contains($ua, 'Android') && str_contains($ua, 'Mobile')) => 'mobile',
            str_contains($ua, 'iPad') || str_contains($ua, 'Tablet') => 'tablet',
            default => 'desktop',
        };

        return [
            'device_label' => "{$browser} trên {$os}",
            'browser' => $browser,
            'os' => $os,
            'device_type' => $deviceType,
            'raw_short' => mb_substr($ua, 0, 180),
        ];
    }

    public static function maskEmail(string $email): string
    {
        $normalized = mb_strtolower(trim($email));
        [$local, $domain] = array_pad(explode('@', $normalized, 2), 2, '');
        if ($domain === '') {
            return '***';
        }

        $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $prefix.'***@'.$domain;
    }
}
