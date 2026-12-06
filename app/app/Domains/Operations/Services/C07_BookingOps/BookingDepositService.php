<?php

declare(strict_types=1);

namespace App\Domains\Operations\Services\C07_BookingOps;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Support\CashDrawer;
use App\Support\Finance;
use Illuminate\Support\Facades\DB;

/**
 * C07.07: Quản lý tiền đặt cọc (thu trước, áp dụng vào đơn khi check-in, hoàn cọc hoặc thu giữ theo chính sách).
 * Tiền cọc là khoản nhận trước, không ghi nhận doanh thu bán hàng 2 lần.
 */
final class BookingDepositService
{
    /** @var list<string> */
    public const ALLOWED_METHODS = ['cash', 'transfer', 'card', 'ewallet'];

    /**
     * Lịch sử giao dịch tiền cọc của một đặt bàn (lưu trong settings).
     *
     * @return list<array<string, mixed>>
     */
    public function ledger(int $reservationId): array
    {
        $raw = DB::table('settings')->where('key', 'c07.deposits.'.$reservationId)->value('value');
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * Thu tiền đặt cọc cho booking (chống trùng lặp theo request_key).
     *
     * @return array<string, mixed>
     */
    public function collect(
        int $reservationId,
        int $amount,
        string $method,
        ?string $reference,
        ?int $depositRequired,
        string $requestKey,
        int $actorId
    ): array {
        abort_unless(in_array($method, self::ALLOWED_METHODS, true), 422, 'Phương thức thu cọc không hợp lệ.');
        abort_if($amount <= 0, 422, 'Số tiền đặt cọc phải lớn hơn 0.');
        $cleanRef = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
        if ($method !== 'cash') {
            abort_if($cleanRef === null, 422, 'Vui lòng nhập mã tham chiếu giao dịch chuyển khoản / thẻ / ví.');
        }

        $payload = [
            'reservation_id' => $reservationId,
            'amount' => $amount,
            'method' => $method,
            'reference' => $cleanRef,
            'deposit_required' => $depositRequired,
        ];

        return IdempotencyService::run('c07.deposit.collect', $requestKey, $payload, function () use (
            $reservationId,
            $amount,
            $method,
            $cleanRef,
            $depositRequired,
            $requestKey,
            $actorId
        ): array {
            $reservation = DB::table('reservations')->where('id', $reservationId)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');
            abort_unless(
                in_array($reservation->status, ['pending', 'confirmed'], true),
                409,
                'Chỉ thu tiền cọc khi đặt bàn đang chờ xác nhận hoặc đã xác nhận.'
            );

            $movementId = null;
            $shiftId = null;
            if ($method === 'cash') {
                $shift = CashDrawer::requireOpen();
                $shiftId = (int) $shift->id;
                $movementId = (int) DB::table('cash_movements')->insertGetId([
                    'cash_shift_id' => $shiftId,
                    'user_id' => $actorId,
                    'type' => 'in',
                    'amount' => $amount,
                    'reason' => mb_substr('Thu cọc đặt bàn '.$reservation->code, 0, 200),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $newPaid = (int) $reservation->deposit_paid + $amount;
            $newRequired = $depositRequired !== null
                ? max(0, $depositRequired)
                : max((int) $reservation->deposit_required, $newPaid);

            DB::table('reservations')->where('id', $reservationId)->update([
                'deposit_required' => $newRequired,
                'deposit_paid' => $newPaid,
                'updated_at' => now(),
            ]);

            $this->appendLedger($reservationId, [
                'kind' => 'collect',
                'method' => $method,
                'amount' => $amount,
                'reference' => $cleanRef,
                'cash_shift_id' => $shiftId,
                'cash_movement_id' => $movementId,
                'request_key' => $requestKey,
                'actor_id' => $actorId,
                'created_at' => now()->format('Y-m-d H:i:s'),
            ]);

            AuditService::record(
                'reservation.deposit_collected',
                'reservation',
                $reservationId,
                [
                    'code' => $reservation->code,
                    'method' => $method,
                    'amount' => $amount,
                    'reference' => $cleanRef,
                    'cash_shift_id' => $shiftId,
                    'cash_movement_id' => $movementId,
                    'deposit_paid_after' => $newPaid,
                ],
                ['deposit_paid' => (int) $reservation->deposit_paid],
                ['deposit_paid' => $newPaid],
                branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
                actorId: $actorId
            );

            return [
                'resource_type' => 'reservation',
                'resource_id' => $reservationId,
                'status_code' => 201,
                'deposit_required' => $newRequired,
                'deposit_paid' => $newPaid,
                'method' => $method,
                'amount' => $amount,
                'cash_movement_id' => $movementId,
            ];
        }, actorId: $actorId);
    }

    /**
     * Hoàn tiền cọc đặt bàn (chỉ owner/manager, idempotent theo request_key).
     *
     * @return array<string, mixed>
     */
    public function refund(
        int $reservationId,
        int $amount,
        string $method,
        string $reason,
        string $requestKey,
        int $actorId
    ): array {
        abort_unless(in_array($method, self::ALLOWED_METHODS, true), 422, 'Phương thức hoàn cọc không hợp lệ.');
        abort_if($amount <= 0, 422, 'Số tiền hoàn cọc phải lớn hơn 0.');
        $cleanReason = trim($reason);
        abort_if($cleanReason === '', 422, 'Vui lòng nhập lý do hoàn tiền cọc.');

        $payload = [
            'reservation_id' => $reservationId,
            'amount' => $amount,
            'method' => $method,
            'reason' => $cleanReason,
        ];

        return IdempotencyService::run('c07.deposit.refund', $requestKey, $payload, function () use (
            $reservationId,
            $amount,
            $method,
            $cleanReason,
            $requestKey,
            $actorId
        ): array {
            $reservation = DB::table('reservations')->where('id', $reservationId)->lockForUpdate()->first();
            abort_unless($reservation !== null, 404, 'Không tìm thấy lịch đặt bàn.');

            return $this->refundLocked($reservation, $amount, $method, $cleanReason, $requestKey, $actorId);
        }, actorId: $actorId);
    }

    /**
     * Thực hiện hoàn cọc khi bản ghi reservation đã được lockForUpdate() trong transaction.
     *
     * @return array<string, mixed>
     */
    public function refundLocked(
        object $reservation,
        int $amount,
        string $method,
        string $reason,
        string $requestKey,
        int $actorId
    ): array {
        abort_if(
            $reservation->status === 'arrived',
            409,
            'Khách đã check-in và cọc đã chuyển sang đơn hàng; vui lòng hoàn tiền trên đơn hàng.'
        );
        $paid = (int) $reservation->deposit_paid;
        abort_if($paid <= 0, 409, 'Đặt bàn không còn tiền cọc để hoàn.');
        abort_if($amount <= 0 || $amount > $paid, 422, 'Số tiền hoàn vượt quá tiền cọc đang giữ ('.$paid.' ₫).');

        $movementId = null;
        $shiftId = null;
        if ($method === 'cash') {
            $shift = CashDrawer::requireOpen();
            $shiftId = (int) $shift->id;
            $expected = CashDrawer::summary($shift)['expected'];
            abort_if($amount > $expected, 409, 'Tiền mặt dự kiến trong két không đủ để hoàn cọc.');

            $movementId = (int) DB::table('cash_movements')->insertGetId([
                'cash_shift_id' => $shiftId,
                'user_id' => $actorId,
                'type' => 'out',
                'amount' => $amount,
                'reason' => mb_substr('Hoàn cọc đặt bàn '.$reservation->code.': '.$reason, 0, 200),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $remaining = $paid - $amount;
        DB::table('reservations')->where('id', $reservation->id)->update([
            'deposit_paid' => $remaining,
            'updated_at' => now(),
        ]);

        $this->appendLedger((int) $reservation->id, [
            'kind' => 'refund',
            'method' => $method,
            'amount' => $amount,
            'reason' => $reason,
            'cash_shift_id' => $shiftId,
            'cash_movement_id' => $movementId,
            'request_key' => $requestKey,
            'actor_id' => $actorId,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        AuditService::record(
            'reservation.deposit_refunded',
            'reservation',
            (int) $reservation->id,
            [
                'code' => $reservation->code,
                'method' => $method,
                'amount' => $amount,
                'cash_shift_id' => $shiftId,
                'cash_movement_id' => $movementId,
                'deposit_paid_after' => $remaining,
            ],
            ['deposit_paid' => $paid],
            ['deposit_paid' => $remaining],
            reason: $reason,
            branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
            actorId: $actorId
        );

        return [
            'resource_type' => 'reservation',
            'resource_id' => (int) $reservation->id,
            'status_code' => 200,
            'refunded_amount' => $amount,
            'deposit_paid' => $remaining,
            'method' => $method,
            'cash_movement_id' => $movementId,
        ];
    }

    /**
     * Ghi nhận xử lý thu giữ tiền cọc khi khách no-show hoặc hủy sai chính sách (thu nhập khác, không phải doanh thu bán hàng).
     */
    public function forfeitOnPolicy(object $reservation, string $reason, int $actorId): ?int
    {
        $amount = (int) $reservation->deposit_paid;
        if ($amount <= 0) {
            return null;
        }

        $ledger = $this->ledger((int) $reservation->id);
        foreach ($ledger as $entry) {
            if (($entry['kind'] ?? null) === 'forfeit') {
                return null;
            }
        }

        $lastCollect = collect($ledger)->where('kind', 'collect')->last();
        $fund = ($lastCollect['method'] ?? 'cash') === 'cash' ? 'cash' : 'bank';

        $voucherId = Finance::postVoucher(
            'in',
            'other_income',
            $amount,
            $fund,
            'Thu giữ cọc đặt bàn '.$reservation->code.': '.$reason,
            'c07:forfeit:'.$reservation->id,
            $actorId
        );

        $this->appendLedger((int) $reservation->id, [
            'kind' => 'forfeit',
            'amount' => $amount,
            'fund' => $fund,
            'voucher_id' => $voucherId,
            'reason' => $reason,
            'actor_id' => $actorId,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        AuditService::record(
            'reservation.deposit_forfeited',
            'reservation',
            (int) $reservation->id,
            ['code' => $reservation->code, 'amount' => $amount, 'voucher_id' => $voucherId],
            reason: $reason,
            branchId: $reservation->branch_id !== null ? (int) $reservation->branch_id : null,
            actorId: $actorId
        );

        return $voucherId;
    }

    /**
     * Đánh dấu cọc đã được chuyển sang đơn hàng tại bàn khi check-in.
     */
    public function markAppliedToOrder(int $reservationId, int $orderId, int $amount, int $actorId): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->appendLedger($reservationId, [
            'kind' => 'applied',
            'order_id' => $orderId,
            'amount' => $amount,
            'actor_id' => $actorId,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function appendLedger(int $reservationId, array $entry): void
    {
        $entries = $this->ledger($reservationId);
        $entries[] = $entry;
        DB::table('settings')->updateOrInsert(
            ['key' => 'c07.deposits.'.$reservationId],
            ['value' => json_encode($entries, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]
        );
    }
}
