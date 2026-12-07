<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * E02.16 / E02.17 — Thẻ thành viên điện tử và mã QR định danh có hạn dùng.
 *
 * Mã QR chỉ chứa token mã hóa (APP_KEY) gồm mã khách + thời điểm hết hạn; không có tên, email hay số điện thoại.
 */
final class MemberCardService
{
    public const STATUSES = [
        'active' => 'Đang hoạt động',
        'merged' => 'Đã gộp vào hồ sơ khác',
        'deletion_requested' => 'Đang chờ xóa tài khoản',
    ];

    public function __construct(private readonly TierService $tiers) {}

    /**
     * @return array{customer_id: int, member_code: string, name: string, tier: string, tier_name: string, points: int, lifetime_points: int, status: string, status_label: string}
     */
    public function card(int $customerId): array
    {
        $customer = DB::table('customers')->find($customerId);
        abort_unless($customer !== null, 404, 'Không tìm thấy khách hàng.');
        $account = DB::table('customer_loyalty')->where('customer_id', $customerId)->first();
        $status = match (true) {
            $customer->merged_into_id !== null => 'merged',
            $customer->deletion_requested_at !== null => 'deletion_requested',
            default => 'active',
        };
        $tier = $account->tier ?? null;

        return [
            'customer_id' => (int) $customer->id,
            'member_code' => self::memberCode($customer),
            'name' => (string) $customer->name,
            'tier' => (string) ($tier ?? ''),
            'tier_name' => $this->tiers->tierName($tier),
            'points' => (int) ($account->points ?? 0),
            'lifetime_points' => (int) ($account->lifetime_points ?? 0),
            'status' => $status,
            'status_label' => self::STATUSES[$status],
        ];
    }

    public static function memberCode(object $customer): string
    {
        return $customer->code ?: 'TV'.str_pad((string) $customer->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return array{token: string, expires_at: string, svg_data_uri: string}
     */
    public function issueQr(int $customerId): array
    {
        $card = $this->card($customerId);
        abort_unless($card['status'] === 'active', 409, 'Tài khoản thành viên không hoạt động, không thể tạo mã QR.');
        $expiresAt = now()->addMinutes(LoyaltyRules::QR_TTL_MINUTES);
        $token = Crypt::encryptString(json_encode(['c' => $customerId, 'e' => $expiresAt->getTimestamp()]));
        $svg = (new SvgWriter)->write(new QrCode(data: $token, errorCorrectionLevel: ErrorCorrectionLevel::Medium, margin: 4))->getDataUri();

        return ['token' => $token, 'expires_at' => $expiresAt->toIso8601String(), 'svg_data_uri' => $svg];
    }

    /**
     * Giải mã token QR; token hỏng hoặc hết hạn trả lỗi 422. Kết quả chỉ gồm thông tin thẻ, không có liên hệ cá nhân.
     *
     * @return array<string, int|string>
     */
    public function resolveQr(string $token): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            abort(422, 'Mã QR thành viên không hợp lệ.');
        }
        abort_unless(is_array($payload) && isset($payload['c'], $payload['e']), 422, 'Mã QR thành viên không hợp lệ.');
        abort_if((int) $payload['e'] < now()->getTimestamp(), 422, 'Mã QR thành viên đã hết hạn, vui lòng tạo mã mới.');
        $card = $this->card((int) $payload['c']);
        abort_unless($card['status'] === 'active', 409, 'Tài khoản thành viên không hoạt động.');

        return $card;
    }
}
