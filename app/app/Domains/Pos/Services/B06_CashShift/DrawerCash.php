<?php

namespace App\Domains\Pos\Services\B06_CashShift;

use App\Domains\Shared\MoneyService;
use App\Support\CashDrawer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tiền mặt ghi ở trang khác (phiếu thu chi, trả lương, công nợ, chuyển quỹ) nhưng lấy ra hoặc bỏ vào két (BR-04).
 *
 * Mỗi khoản thêm một dòng ở két của ca đang mở, cuối lý do gắn mã chứng từ "(CT: mã)". Sổ quỹ (D09) thấy mã này nên chỉ
 * tính theo chứng từ. Gọi trong transaction của khoản tiền đó.
 */
class DrawerCash
{
    /**
     * Ghi tiền mặt của một phiếu đã ghi sổ, trả về mã ca; null nếu khoản này không qua két. Phiếu chưa có mã thì lưu mã đang
     * hiện trên màn hình.
     */
    public static function forVoucher(int $voucherId, string $type, int $amount, string $reason, int $actorId, ?string $at = null): ?int
    {
        $code = (string) (DB::table('finance_vouchers')->where('id', $voucherId)->value('voucher_code')
            ?: ($type === 'in' ? 'PT-' : 'PC-').str_pad((string) $voucherId, 5, '0', STR_PAD_LEFT));
        $shiftId = self::move($code, $type, $amount, $reason, $actorId, $at);
        if ($shiftId !== null) {
            DB::table('finance_vouchers')->where('id', $voucherId)->whereNull('voucher_code')->update(['voucher_code' => $code]);
        }

        return $shiftId;
    }

    /**
     * Ghi một khoản tiền mặt theo mã chứng từ vào két của ca đang mở. Chưa mở ca, hoặc tiền đã thu chi trước giờ mở ca, thì
     * không ghi: tiền đầu ca được đếm thật nên đã gồm khoản đó.
     */
    public static function move(string $code, string $type, int $amount, string $reason, int $actorId, ?string $at = null): ?int
    {
        $shift = CashDrawer::current(true);
        if ($shift === null || self::beforeShift($at, $shift)) {
            return null;
        }

        // Nhân viên đã chi ở két theo đúng mã này (B06.07) thì chỉ ghi phần còn lại.
        $amount -= (int) DB::table('cash_movements')->where('reason', 'like', '%(CT: '.$code.')')
            ->selectRaw('sum(case when type = ? then amount else -amount end) as net', [$type])->value('net');
        if ($amount <= 0) {
            return (int) $shift->id;
        }

        $expected = (int) CashDrawer::summary($shift)['expected'];
        abort_if($type === 'out' && $amount > $expected, 409, 'Két đang có '.MoneyService::formatVnd($expected).', không đủ chi '
            .MoneyService::formatVnd($amount).'. Hãy trả một phần, chọn Chuyển khoản, hoặc bỏ thêm tiền vào két trước.');

        DB::table('cash_movements')->insert([
            'cash_shift_id' => $shift->id,
            'type' => $type,
            'amount' => $amount,
            'reason' => DrawerExpenseSlip::withCode($reason, $code),
            'user_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) $shift->id;
    }

    /**
     * Chứng từ này đã lấy / bỏ tiền ở két của ca đang mở, nên khi đảo thì két cũng phải đổi lại. Khoản của ca đã chốt thì chỉ
     * Sổ quỹ đổi: tiền đầu ca sau đã được đếm thật.
     */
    public static function passed(?string $code): bool
    {
        return (string) $code !== '' && DB::table('cash_movements as m')->join('cash_shifts as s', 's.id', '=', 'm.cash_shift_id')
            ->where('s.status', 'open')->where('m.reason', 'like', '%(CT: '.$code.')')->exists();
    }

    /**
     * Ô nhập chỉ có ngày thì không biết giờ: cùng ngày mở ca vẫn tính là trong ca.
     */
    private static function beforeShift(?string $at, object $shift): bool
    {
        if ($at === null) {
            return false;
        }

        $time = CarbonImmutable::parse($at);
        $opened = CarbonImmutable::parse($shift->opened_at);

        return $time->format('H:i:s') === '00:00:00' ? $time->toDateString() < $opened->toDateString() : $time->lt($opened->startOfMinute());
    }
}
