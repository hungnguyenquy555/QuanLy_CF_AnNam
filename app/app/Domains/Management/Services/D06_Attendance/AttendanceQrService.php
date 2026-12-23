<?php

namespace App\Domains\Management\Services\D06_Attendance;

use App\Support\ShopNetwork;
use App\Support\ShopSettings;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Mã QR chấm công hiện trên màn hình quầy. Mã đổi sau mỗi khoảng thời gian (mặc định 60 giây) nên ảnh chụp lại
 * không dùng được lâu. Mã tính từ khóa bí mật của ứng dụng, không cần lưu trong cơ sở dữ liệu.
 *
 * Nếu chủ quán khai báo địa chỉ IP mạng quán, chỉ điện thoại đang dùng mạng đó mới báo danh được.
 */
class AttendanceQrService
{
    /** Số khoảng thời gian trước đó vẫn được chấp nhận, đủ cho nhân viên đăng nhập sau khi quét. */
    public const GRACE_WINDOWS = 2;

    public function seconds(): int
    {
        return max(15, ShopSettings::int('attendance_qr_seconds'));
    }

    public function window(?int $timestamp = null): int
    {
        return intdiv($timestamp ?? now()->getTimestamp(), $this->seconds());
    }

    public function tokenFor(int $window): string
    {
        return substr(hash_hmac('sha256', 'attendance-qr|'.$window, (string) config('app.key')), 0, 24);
    }

    /**
     * Mã đang hiệu lực, số giây còn lại trước khi đổi và đường dẫn điện thoại sẽ mở.
     *
     * @return array{token: string, expires_in: int, url: string, svg: string}
     */
    public function current(): array
    {
        $now = now()->getTimestamp();
        $token = $this->tokenFor($this->window($now));
        $url = ShopNetwork::url('mgmt/d06/scan/'.$token);
        $svg = (new SvgWriter)->write(new QrCode(data: $url, size: 360, margin: 12))->getString();

        return [
            'token' => $token,
            'expires_in' => $this->seconds() - ($now % $this->seconds()),
            'url' => $url,
            'svg' => $svg,
        ];
    }

    public function isValid(string $token): bool
    {
        $current = $this->window();
        for ($offset = 0; $offset <= self::GRACE_WINDOWS; $offset++) {
            if (hash_equals($this->tokenFor($current - $offset), $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Danh sách IP hoặc tiền tố IP (ví dụ "192.168.1.") của mạng quán; trống = không kiểm tra mạng.
     *
     * @return list<string>
     */
    public function allowedNetworks(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', ShopSettings::get('attendance_allowed_ips')))));
    }

    public function isAllowedNetwork(?string $ip): bool
    {
        $allowed = $this->allowedNetworks();
        if ($allowed === []) {
            return true;
        }
        if ($ip === null || $ip === '') {
            return false;
        }
        foreach ($allowed as $entry) {
            if ($ip === $entry || (str_ends_with($entry, '.') && str_starts_with($ip, $entry))) {
                return true;
            }
        }

        return false;
    }
}
