<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Support\Loyalty;
use App\Support\OrderLedger;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * E02.07–E02.14, E02.18–E02.19 — Cộng, đổi, giữ, hoàn, thu hồi, hết hạn và thưởng điểm.
 *
 * Mọi thao tác ghi điểm đi qua LoyaltyLedgerService::post (khóa dòng số dư, source_key duy nhất) bên trong
 * DB::transaction; các thao tác do người dùng gửi lên còn được bọc IdempotencyService (BR-06).
 */
final class PointsService
{
    public function __construct(private readonly LoyaltyLedgerService $ledger) {}

    /**
     * E02.07 — Cộng điểm cho đơn đã hoàn tất: dùng lại App\Support\Loyalty (một dòng ledger duy nhất theo đơn).
     */
    public function awardForOrder(int $orderId): int
    {
        return Loyalty::awardForCompletedOrder($orderId);
    }

    /**
     * E02.13 — Cộng/trừ điểm thủ công, bắt buộc lý do; người thực hiện có quyền loyalty.adjust là người duyệt.
     *
     * @return array<string, mixed>
     */
    public function adjust(int $customerId, string $direction, int $points, string $reason, object $actor, string $key): array
    {
        $this->assertActiveCustomer($customerId);
        $payload = ['customer_id' => $customerId, 'direction' => $direction, 'points' => $points, 'reason' => $reason];

        return IdempotencyService::run('e02.adjust', $key, $payload, function () use ($customerId, $direction, $points, $reason, $actor, $key): array {
            $signed = $direction === 'subtract' ? -$points : $points;
            $result = $this->ledger->post(
                $customerId,
                'adjust',
                $signed,
                'Lý do: '.$reason.' · Người duyệt: '.$actor->name,
                'e02:adjust:'.substr(sha1($key), 0, 40),
                (int) $actor->id,
            );
            $tx = $result['transaction'];
            AuditService::record('loyalty.points.adjusted', 'customer', $customerId, [
                'transaction_id' => (int) $tx->id,
                'points' => $signed,
                'approved_by' => (int) $actor->id,
                'balance_after' => $result['balance_after'],
            ], reason: $reason, actorId: (int) $actor->id);

            return [
                'resource_type' => 'loyalty_transaction',
                'resource_id' => (int) $tx->id,
                'points' => $signed,
                'balance_after' => $result['balance_after'],
                'status_code' => 201,
            ];
        }, (int) $actor->id);
    }

    /**
     * E02.08 — Đổi điểm lấy ưu đãi: trừ điểm và phát hành voucher cá nhân dùng một lần (bảng E04 marketing_vouchers).
     *
     * @return array<string, mixed>
     */
    public function redeemForVoucher(int $customerId, int $points, object $actor, string $key): array
    {
        $this->assertActiveCustomer($customerId);
        abort_if($points < LoyaltyRules::MIN_REDEEM_POINTS, 422, 'Cần đổi tối thiểu '.LoyaltyRules::MIN_REDEEM_POINTS.' điểm.');

        return IdempotencyService::run('e02.redeem_voucher', $key, ['customer_id' => $customerId, 'points' => $points], function () use ($customerId, $points, $actor): array {
            $account = $this->ledger->lockAccount($customerId);
            abort_if((int) $account->points < $points, 422, 'Số dư điểm không đủ (hiện có '.(int) $account->points.' điểm).');

            $value = LoyaltyRules::pointsToVnd($points);
            do {
                $code = 'DIEM'.strtoupper(Str::random(8));
            } while (DB::table('marketing_vouchers')->where('code', $code)->exists());

            $voucherId = (int) DB::table('marketing_vouchers')->insertGetId([
                'code' => $code,
                'name' => 'Đổi '.$points.' điểm thành viên',
                'type' => 'fixed',
                'value' => $value,
                'min_order' => 0,
                'usage_limit' => 1,
                'per_customer_limit' => 1,
                'starts_at' => now(),
                'expires_at' => now()->addDays(LoyaltyRules::VOUCHER_VALID_DAYS),
                'active' => true,
                'assigned_customer_id' => $customerId,
                'created_by' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $result = $this->ledger->post($customerId, 'redeem', -$points, 'Đổi lấy voucher '.$code, 'e02:voucher:'.$voucherId, (int) $actor->id);
            AuditService::record('loyalty.points.redeemed_voucher', 'customer', $customerId, [
                'voucher_id' => $voucherId,
                'points' => $points,
                'value' => $value,
            ], actorId: (int) $actor->id);

            return [
                'resource_type' => 'marketing_voucher',
                'resource_id' => $voucherId,
                'voucher_code' => $code,
                'value' => $value,
                'balance_after' => $result['balance_after'],
                'status_code' => 201,
            ];
        }, (int) $actor->id);
    }

    /**
     * E02.10 — Dùng điểm giảm giá trên đơn đang mở: tính giá trị quy đổi, giới hạn theo % đơn và giữ (trừ) điểm.
     *
     * @return array<string, mixed>
     */
    public function applyToOrder(int $orderId, int $points, object $actor, string $key): array
    {
        abort_if($points < LoyaltyRules::MIN_REDEEM_POINTS, 422, 'Cần dùng tối thiểu '.LoyaltyRules::MIN_REDEEM_POINTS.' điểm.');

        return IdempotencyService::run('e02.order_points', $key, ['order_id' => $orderId, 'points' => $points], function () use ($orderId, $points, $actor): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'open', 409, 'Chỉ dùng điểm cho đơn đang mở.');
            abort_unless((int) $order->customer_id > 0, 422, 'Đơn chưa gắn khách hàng thành viên.');
            abort_if((int) ($order->points_discount ?? 0) > 0, 409, 'Đơn đã dùng điểm. Hãy hoàn điểm đã giữ trước khi dùng lại.');
            $this->assertActiveCustomer((int) $order->customer_id);

            $summary = OrderLedger::summary($order);
            $base = $summary['subtotal'] - min((int) $order->discount_amount, $summary['subtotal']);
            $cap = LoyaltyRules::maxOrderDiscount($base);
            $value = LoyaltyRules::pointsToVnd($points);
            abort_if($value > $cap, 422, 'Giảm giá bằng điểm tối đa '.LoyaltyRules::MAX_ORDER_PERCENT.'% giá trị đơn ('.number_format($cap, 0, ',', '.').'đ).');
            abort_if($value > $summary['outstanding'], 422, 'Giá trị điểm vượt số tiền đơn còn phải thu.');

            $sequence = $this->orderRedeemCount($orderId) + 1;
            $result = $this->ledger->post(
                (int) $order->customer_id,
                'redeem',
                -$points,
                'Giảm '.number_format($value, 0, ',', '.').'đ cho đơn #'.$orderId,
                'order:'.$orderId.':points-redeem:'.$sequence,
                (int) $actor->id,
            );
            DB::table('orders')->where('id', $orderId)->update(['points_discount' => $value, 'updated_at' => now()]);
            AuditService::record('loyalty.points.applied_to_order', 'order', $orderId, [
                'customer_id' => (int) $order->customer_id,
                'points' => $points,
                'discount' => $value,
            ], actorId: (int) $actor->id);

            return [
                'resource_type' => 'order',
                'resource_id' => $orderId,
                'points' => $points,
                'discount' => $value,
                'balance_after' => $result['balance_after'],
                'status_code' => 201,
            ];
        }, (int) $actor->id);
    }

    /**
     * E02.10 — Hoàn lại điểm đã giữ trên đơn chưa hoàn tất (đơn mở bỏ dùng điểm, hoặc đơn đã hủy).
     *
     * @return array<string, mixed>
     */
    public function releaseFromOrder(int $orderId, string $reason, ?int $actorId): array
    {
        return DB::transaction(function () use ($orderId, $reason, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_if($order->status === 'completed', 409, 'Đơn đã hoàn tất, điểm đã dùng không thể hoàn.');

            $pending = $this->pendingOrderRedeem($orderId);
            abort_if($pending === null, 409, 'Đơn không có điểm đang giữ.');

            $result = $this->ledger->post(
                (int) $pending['transaction']->customer_id,
                'release',
                abs((int) $pending['transaction']->points),
                'Hoàn điểm đã giữ của đơn #'.$orderId.' · '.$reason,
                'order:'.$orderId.':points-release:'.$pending['sequence'],
                $actorId,
            );
            if ($order->status === 'open') {
                DB::table('orders')->where('id', $orderId)->update(['points_discount' => 0, 'updated_at' => now()]);
            }
            AuditService::record('loyalty.points.released', 'order', $orderId, [
                'transaction_id' => (int) $result['transaction']->id,
                'points' => (int) $result['transaction']->points,
            ], reason: $reason, actorId: $actorId);

            return ['points' => (int) $result['transaction']->points, 'balance_after' => $result['balance_after']];
        }, 3);
    }

    /**
     * E02.14 — Thu hồi điểm của đơn đã hủy (phần chưa bị thu hồi qua hoàn tiền) và hoàn điểm đang giữ.
     * Khách không đủ điểm: thu hồi tối đa bằng số dư (LoyaltyRules::SHORTFALL_POLICY), phần thiếu ghi chú.
     *
     * @return array{reversed: int, shortfall: int, released: int}
     */
    public function reverseForCancelledOrder(int $orderId, ?int $actorId): array
    {
        $outcome = ['reversed' => 0, 'shortfall' => 0, 'released' => 0];
        $order = DB::table('orders')->find($orderId);
        abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
        abort_unless($order->status === 'cancelled', 409, 'Chỉ thu hồi điểm cho đơn đã hủy.');

        if ($this->pendingOrderRedeem($orderId) !== null) {
            $outcome['released'] = $this->releaseFromOrder($orderId, 'Đơn đã hủy', $actorId)['points'];
        }

        $customerId = (int) $order->customer_id;
        $cancelKey = 'order:'.$orderId.':loyalty-cancel';
        if ($customerId <= 0 || DB::table('loyalty_transactions')->where('source_key', $cancelKey)->exists()) {
            return $outcome;
        }

        DB::transaction(function () use ($orderId, $customerId, $cancelKey, $actorId, &$outcome): void {
            $account = $this->ledger->lockAccount($customerId);
            $earned = (int) DB::table('loyalty_transactions')->where('source_key', 'order:'.$orderId.':loyalty-award')->value('points');
            $refundKeys = DB::table('refunds')->where('order_id', $orderId)->pluck('id')
                ->map(fn ($id): string => 'refund:'.$id.':loyalty-reverse')->all();
            $alreadyReversed = $refundKeys === [] ? 0 : (int) DB::table('loyalty_transactions')->whereIn('source_key', $refundKeys)->sum('points');
            $remaining = max(0, $earned + $alreadyReversed);
            if ($remaining === 0) {
                return;
            }
            $take = min($remaining, (int) $account->points);
            $shortfall = $remaining - $take;
            $outcome['shortfall'] = $shortfall;
            if ($take > 0) {
                $note = 'Thu hồi điểm đơn #'.$orderId.' đã hủy'.($shortfall > 0 ? ' · thiếu '.$shortfall.' điểm (chính sách: thu hồi tối đa số dư)' : '');
                $this->ledger->post($customerId, 'reverse', -$take, $note, $cancelKey, $actorId);
                $outcome['reversed'] = $take;
            }
            AuditService::record('loyalty.points.reversed_cancel', 'order', $orderId, [
                'customer_id' => $customerId,
                'earned' => $earned,
                'reversed' => $take,
                'shortfall' => $shortfall,
                'policy' => LoyaltyRules::SHORTFALL_POLICY,
            ], actorId: $actorId);
        }, 3);

        return $outcome;
    }

    /**
     * Quét mọi đơn đã hủy có khách để thu hồi/hoàn điểm còn sót (an toàn khi chạy nhiều lần).
     *
     * @return array{orders: int, reversed: int, released: int, shortfall: int}
     */
    public function reconcileCancelledOrders(?int $actorId): array
    {
        $totals = ['orders' => 0, 'reversed' => 0, 'released' => 0, 'shortfall' => 0];
        $ids = DB::table('orders')->where('status', 'cancelled')->whereNotNull('customer_id')->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $result = $this->reverseForCancelledOrder((int) $id, $actorId);
            if ($result['reversed'] + $result['released'] + $result['shortfall'] > 0) {
                $totals['orders']++;
            }
            $totals['reversed'] += $result['reversed'];
            $totals['released'] += $result['released'];
            $totals['shortfall'] += $result['shortfall'];
        }

        return $totals;
    }

    /**
     * E02.12 — Hết hạn điểm theo lô (FIFO): mỗi dòng cộng điểm là một lô; các dòng trừ dùng lô cũ nhất trước.
     * Lô cũ hơn số tháng hiệu lực còn dư sẽ có một dòng expire riêng (source_key theo lô, không ghi lần hai).
     *
     * @return array{customers: int, transactions: int, points: int}
     */
    public function expire(int $validMonths, CarbonInterface $asOf, ?int $actorId): array
    {
        $cutoff = $asOf->copy()->subMonths($validMonths);
        $totals = ['customers' => 0, 'transactions' => 0, 'points' => 0];
        $customerIds = DB::table('customer_loyalty')->where('points', '>', 0)->orderBy('customer_id')->pluck('customer_id');

        foreach ($customerIds as $customerId) {
            $expired = DB::transaction(function () use ($customerId, $cutoff, $validMonths, $actorId): array {
                $account = $this->ledger->lockAccount((int) $customerId);
                $balance = (int) $account->points;
                $count = 0;
                $points = 0;
                foreach ($this->remainingLots((int) $customerId) as $lot) {
                    if ($balance <= 0 || $lot['remaining'] <= 0 || ! $lot['created_at']->lt($cutoff)) {
                        continue;
                    }
                    $amount = min($lot['remaining'], $balance);
                    $result = $this->ledger->post(
                        (int) $customerId,
                        'expire',
                        -$amount,
                        'Hết hạn lô điểm #'.$lot['id'].' ngày '.$lot['created_at']->format('d/m/Y').' (hiệu lực '.$validMonths.' tháng)',
                        'e02:expire:'.$lot['id'],
                        $actorId,
                    );
                    if (! $result['replayed']) {
                        $balance -= $amount;
                        $count++;
                        $points += $amount;
                    }
                }

                return ['count' => $count, 'points' => $points];
            }, 3);
            if ($expired['count'] > 0) {
                $totals['customers']++;
                $totals['transactions'] += $expired['count'];
                $totals['points'] += $expired['points'];
            }
        }
        if ($totals['transactions'] > 0) {
            AuditService::record('loyalty.points.expired', 'loyalty', 0, $totals + ['valid_months' => $validMonths, 'as_of' => $asOf->toDateString()], actorId: $actorId);
        }

        return $totals;
    }

    /**
     * Các lô điểm còn dư của khách theo FIFO.
     *
     * @return list<array{id: int, created_at: CarbonInterface, remaining: int}>
     */
    public function remainingLots(int $customerId): array
    {
        $lots = [];
        $rows = DB::table('loyalty_transactions')->where('customer_id', $customerId)->orderBy('created_at')->orderBy('id')->get();
        foreach ($rows as $row) {
            $points = (int) $row->points;
            if ($points > 0) {
                $lots[] = ['id' => (int) $row->id, 'created_at' => Carbon::parse($row->created_at), 'remaining' => $points];

                continue;
            }
            $toConsume = -$points;
            foreach ($lots as $index => $lot) {
                if ($toConsume === 0) {
                    break;
                }
                $used = min($lot['remaining'], $toConsume);
                $lots[$index]['remaining'] -= $used;
                $toConsume -= $used;
            }
        }

        return $lots;
    }

    /**
     * E02.18 — Tặng điểm sinh nhật theo ngày hoặc theo tháng; mỗi khách tối đa một lần mỗi năm.
     *
     * @return array{granted: int, skipped: int, points: int}
     */
    public function birthdayBonus(int $points, string $mode, CarbonInterface $date, ?int $actorId): array
    {
        $totals = ['granted' => 0, 'skipped' => 0, 'points' => 0];
        $customers = DB::table('customers')->whereNotNull('birthday')->whereNull('merged_into_id')->whereNull('deletion_requested_at')
            ->orderBy('id')->get(['id', 'birthday']);

        foreach ($customers as $customer) {
            $birthday = Carbon::parse($customer->birthday);
            $matches = $mode === 'month'
                ? $birthday->month === $date->month
                : $birthday->month === $date->month && $birthday->day === $date->day;
            if (! $matches) {
                continue;
            }
            $result = DB::transaction(fn (): array => $this->ledger->post(
                (int) $customer->id,
                'bonus_birthday',
                $points,
                'Thưởng sinh nhật năm '.$date->year,
                'e02:birthday:'.$customer->id.':'.$date->year,
                $actorId,
            ), 3);
            if ($result['replayed']) {
                $totals['skipped']++;
            } else {
                $totals['granted']++;
                $totals['points'] += $points;
            }
        }
        if ($totals['granted'] > 0) {
            AuditService::record('loyalty.bonus.birthday', 'loyalty', 0, $totals + ['mode' => $mode, 'date' => $date->toDateString()], actorId: $actorId);
        }

        return $totals;
    }

    /**
     * E02.19 — Thưởng điểm sự kiện: mỗi khách nhận tối đa một lần cho mỗi mã sự kiện, tổng số người nhận có giới hạn.
     *
     * @param  list<int>  $customerIds
     * @return array<string, mixed>
     */
    public function eventBonus(string $eventCode, string $eventName, int $points, array $customerIds, int $maxRecipients, object $actor, string $key): array
    {
        $eventCode = strtoupper($eventCode);
        $customerIds = array_values(array_unique(array_map('intval', $customerIds)));
        sort($customerIds);
        $payload = ['code' => $eventCode, 'name' => $eventName, 'points' => $points, 'customers' => $customerIds, 'max' => $maxRecipients];

        return IdempotencyService::run('e02.event_bonus', $key, $payload, function () use ($eventCode, $eventName, $points, $customerIds, $maxRecipients, $actor): array {
            $prefix = 'e02:event:'.$eventCode.':';
            $already = DB::table('loyalty_transactions')->where('kind', 'bonus_event')->where('source_key', 'like', $prefix.'%')
                ->pluck('source_key')->filter(fn (string $sourceKey): bool => str_starts_with($sourceKey, $prefix))->count();
            $result = ['granted' => 0, 'duplicate' => 0, 'over_limit' => 0, 'ineligible' => 0];
            $eligible = DB::table('customers')->whereIn('id', $customerIds)->whereNull('merged_into_id')->whereNull('deletion_requested_at')
                ->pluck('id')->map(fn ($id): int => (int) $id)->all();

            foreach ($customerIds as $customerId) {
                if (! in_array($customerId, $eligible, true)) {
                    $result['ineligible']++;

                    continue;
                }
                if (DB::table('loyalty_transactions')->where('source_key', $prefix.$customerId)->exists()) {
                    $result['duplicate']++;

                    continue;
                }
                if ($already + $result['granted'] >= $maxRecipients) {
                    $result['over_limit']++;

                    continue;
                }
                $this->ledger->post($customerId, 'bonus_event', $points, 'Thưởng sự kiện '.$eventCode.': '.$eventName, $prefix.$customerId, (int) $actor->id);
                $result['granted']++;
            }
            AuditService::record('loyalty.bonus.event', 'loyalty', 0, $result + ['event_code' => $eventCode, 'points' => $points, 'max_recipients' => $maxRecipients], actorId: (int) $actor->id);

            return $result + ['event_code' => $eventCode, 'status_code' => 201];
        }, (int) $actor->id);
    }

    private function assertActiveCustomer(int $customerId): void
    {
        $customer = DB::table('customers')->find($customerId);
        abort_unless($customer !== null, 404, 'Không tìm thấy khách hàng.');
        abort_if($customer->merged_into_id !== null, 409, 'Hồ sơ khách đã được gộp vào hồ sơ khác.');
        abort_if($customer->deletion_requested_at !== null, 409, 'Khách đã yêu cầu xóa tài khoản, không thể thao tác điểm.');
    }

    private function orderRedeemCount(int $orderId): int
    {
        return DB::table('loyalty_transactions')->where('kind', 'redeem')->where('source_key', 'like', 'order:'.$orderId.':points-redeem:%')->count();
    }

    /**
     * Lần dùng điểm gần nhất của đơn chưa được hoàn.
     *
     * @return array{transaction: object, sequence: int}|null
     */
    private function pendingOrderRedeem(int $orderId): ?array
    {
        $sequence = $this->orderRedeemCount($orderId);
        if ($sequence === 0) {
            return null;
        }
        if (DB::table('loyalty_transactions')->where('source_key', 'order:'.$orderId.':points-release:'.$sequence)->exists()) {
            return null;
        }
        $transaction = DB::table('loyalty_transactions')->where('source_key', 'order:'.$orderId.':points-redeem:'.$sequence)->first();

        return $transaction ? ['transaction' => $transaction, 'sequence' => $sequence] : null;
    }
}
