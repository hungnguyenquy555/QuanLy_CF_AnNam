<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use App\Support\Loyalty;

/**
 * E02.06 — Quy tắc tích/đổi điểm đang áp dụng (chỉ đọc).
 *
 * Tỷ lệ tích điểm nằm trong App\Support\Loyalty (POS/website dùng chung). Các hằng số đổi điểm dưới đây là giá trị
 * tạm của V1 cho tới khi bảng cấu hình chương trình được thêm (docs/contract-requests/E02.md); không lưu vào settings.
 */
final class LoyaltyRules
{
    /**
     * Giá trị quy đổi của 1 điểm khi đổi lấy giảm giá / voucher (VND, số nguyên).
     */
    public const POINT_VALUE_VND = 100;

    /**
     * Số điểm tối thiểu cho một lần đổi.
     */
    public const MIN_REDEEM_POINTS = 10;

    /**
     * Phần trăm tối đa của (tạm tính − giảm giá khác) được trả bằng điểm trên một đơn; làm tròn xuống tới đồng.
     */
    public const MAX_ORDER_PERCENT = 50;

    /**
     * Số ngày hiệu lực của voucher sinh ra khi đổi điểm.
     */
    public const VOUCHER_VALID_DAYS = 30;

    /**
     * Thời hạn sống của mã QR thành viên (phút).
     */
    public const QR_TTL_MINUTES = 15;

    /**
     * Chính sách khi thu hồi điểm mà khách không còn đủ số dư: chỉ thu hồi phần đang có, phần thiếu ghi vào ghi chú.
     */
    public const SHORTFALL_POLICY = 'cap_at_balance';

    /**
     * Quy đổi điểm → tiền: phép nhân số nguyên, không làm tròn.
     */
    public static function pointsToVnd(int $points): int
    {
        return $points * self::POINT_VALUE_VND;
    }

    /**
     * Mức giảm tối đa bằng điểm trên một cơ sở tiền; quy tắc làm tròn: xuống (intdiv).
     */
    public static function maxOrderDiscount(int $base): int
    {
        return intdiv(max(0, $base) * self::MAX_ORDER_PERCENT, 100);
    }

    /**
     * @return array<string, int|string>
     */
    public static function summary(): array
    {
        return [
            'earn_vnd_per_point' => Loyalty::POINTS_PER_VND,
            'earn_base' => 'tính trên tiền khách thực trả, gồm cả tiền cọc đặt bàn đã trừ vào đơn, khi đơn hoàn tất',
            'earn_rounding' => 'Làm tròn xuống (phần lẻ dưới '.Loyalty::POINTS_PER_VND.'đ không tính điểm)',
            'excluded_items' => 'chưa có, mọi món đều được tính điểm',
            'point_value_vnd' => self::POINT_VALUE_VND,
            'min_redeem_points' => self::MIN_REDEEM_POINTS,
            'max_order_percent' => self::MAX_ORDER_PERCENT,
            'voucher_valid_days' => self::VOUCHER_VALID_DAYS,
            'qr_ttl_minutes' => self::QR_TTL_MINUTES,
            'shortfall_policy' => 'Thu hồi tối đa bằng số dư hiện có, không để số dư âm; phần thiếu ghi chú trên giao dịch',
        ];
    }
}
