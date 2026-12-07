<?php

namespace App\Domains\Crm\Services\E01_Crm;

use App\Domains\Shared\RbacService;

/**
 * E01.04, E01.05 — Chuẩn hóa và che bớt số điện thoại / email theo quyền.
 */
final class CustomerContact
{
    /**
     * Chuẩn hóa số điện thoại Việt Nam về dạng 0xxxxxxxxx (10 chữ số). Trả null nếu không hợp lệ.
     */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '84') && strlen($digits) === 11) {
            $digits = '0'.substr($digits, 2);
        }
        if (strlen($digits) === 9 && ! str_starts_with($digits, '0')) {
            $digits = '0'.$digits;
        }

        return preg_match('/^0[35789]\d{8}$/', $digits) === 1 ? $digits : null;
    }

    public static function normalizeEmail(?string $email): ?string
    {
        $clean = mb_strtolower(trim((string) $email));

        return $clean === '' ? null : $clean;
    }

    public static function maskPhone(?string $phone): string
    {
        $clean = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($clean === '') {
            return '—';
        }
        if (strlen($clean) <= 4) {
            return str_repeat('*', strlen($clean));
        }

        return substr($clean, 0, 3).str_repeat('*', max(0, strlen($clean) - 6)).substr($clean, -3);
    }

    public static function maskEmail(?string $email): string
    {
        $clean = trim((string) $email);
        if ($clean === '' || ! str_contains($clean, '@')) {
            return '—';
        }
        [$local, $domain] = explode('@', $clean, 2);

        return mb_substr($local, 0, 1).str_repeat('*', max(2, mb_strlen($local) - 1)).'@'.$domain;
    }

    /**
     * Người có quyền sửa hồ sơ (crm.edit) mới xem liên hệ đầy đủ; người khác chỉ thấy bản che.
     */
    public static function canSeeFullContact(?object $user = null): bool
    {
        return RbacService::allowed('crm.edit', $user);
    }
}
