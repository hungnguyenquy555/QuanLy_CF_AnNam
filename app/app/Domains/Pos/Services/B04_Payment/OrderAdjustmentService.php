<?php

namespace App\Domains\Pos\Services\B04_Payment;

use App\Domains\Crm\Services\E01_Crm\CustomerContact;
use App\Domains\Crm\Services\E04_Voucher\VoucherService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\RbacService;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\Voucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * B04 — Điều chỉnh trước thanh toán: giảm giá %, giảm giá số tiền, phụ thu, voucher và chia tiền (theo khách / theo món).
 * Mọi số tiền là int VND, tính tại server.
 */
final class OrderAdjustmentService
{
    /**
     * B04.13, B04.14 — Giảm giá theo % hoặc số tiền: giới hạn theo quyền, bắt buộc lý do, không làm tổng âm.
     *
     * @return array{discount: int, outstanding: int}
     */
    public function applyDiscount(int $orderId, string $type, int $value, ?string $reason, object $actor): array
    {
        abort_unless(in_array($type, ['percent', 'amount'], true), 422, 'Loại giảm giá không hợp lệ.');
        abort_if($value < 0, 422, 'Giá trị giảm giá không hợp lệ.');
        $reason = trim((string) $reason);
        abort_if($value > 0 && $reason === '', 422, 'Hãy nhập lý do giảm giá.');

        return DB::transaction(function () use ($orderId, $type, $value, $reason, $actor): array {
            $order = $this->lockOpenOrder($orderId);
            abort_if($order->voucher_id !== null, 409, 'Đơn đang dùng voucher '.$order->voucher_code.'. Hãy gỡ mã trước khi giảm giá tay.');
            $summary = OrderLedger::summary($order);
            abort_if($type === 'percent' && $value > 100, 422, 'Phần trăm giảm giá tối đa 100%.');
            $discount = $type === 'percent' ? intdiv($summary['subtotal'] * $value, 100) : $value;
            abort_if($discount > $summary['subtotal'], 422, 'Giảm giá không được lớn hơn tổng tiền món.');

            if (! in_array('owner', RbacService::rolesOf($actor), true)) {
                $limit = ShopSettings::int('cashier_discount_limit');
                abort_if(
                    $discount * 100 > $summary['subtotal'] * $limit,
                    403,
                    'Vượt mức giảm giá được phép ('.$limit.'%). Hãy nhờ chủ quán thực hiện.'
                );
            }

            $newPayable = $summary['payable'] - min($summary['discount'], $summary['subtotal']) + min($discount + $summary['points_discount'] + $summary['member_card_discount'], $summary['subtotal']);
            $newPayable = $summary['subtotal'] - min($discount + $summary['points_discount'] + $summary['member_card_discount'], $summary['subtotal'])
                + $summary['delivery_fee'] + $summary['surcharge'] + $summary['tax'];
            abort_if(
                $summary['net_paid'] > $newPayable - $summary['revenue_refunds'],
                409,
                'Khách đã trả nhiều hơn số tiền sau giảm giá. Hãy hoàn tiền phần chênh lệch thay vì giảm giá.'
            );

            DB::table('orders')->where('id', $orderId)->update([
                'discount_amount' => $discount,
                'discount_reason' => $discount > 0 ? mb_substr($reason, 0, 255) : null,
                'discount_by' => $discount > 0 ? $actor->id : null,
                'updated_at' => now(),
            ]);
            AuditService::record('order.discounted', 'order', $orderId, [
                'type' => $type,
                'value' => $value,
            ], ['discount_amount' => (int) $order->discount_amount], ['discount_amount' => $discount], $reason !== '' ? $reason : null, actorId: (int) $actor->id);
            OrderLedger::tryComplete($orderId);

            return ['discount' => $discount, 'outstanding' => $this->outstanding($orderId)];
        }, 3);
    }

    /**
     * B04.15 — Phụ thu (% trên tiền hàng sau giảm hoặc số tiền cố định), có lý do và hiển thị trước khi thu tiền.
     *
     * @return array{surcharge: int, outstanding: int}
     */
    public function applySurcharge(int $orderId, string $type, int $value, ?string $reason, int $actorId): array
    {
        abort_unless(in_array($type, ['percent', 'amount'], true), 422, 'Loại phụ thu không hợp lệ.');
        abort_if($value < 0, 422, 'Giá trị phụ thu không hợp lệ.');
        abort_if($type === 'percent' && $value > 100, 422, 'Phụ thu tối đa 100%.');
        $reason = trim((string) $reason);
        abort_if($value > 0 && $reason === '', 422, 'Hãy nhập lý do phụ thu.');

        return DB::transaction(function () use ($orderId, $type, $value, $reason, $actorId): array {
            $order = $this->lockOpenOrder($orderId);
            $summary = OrderLedger::summary($order);
            $base = $summary['subtotal'] - $summary['discount'];
            $surcharge = $type === 'percent' ? intdiv($base * $value, 100) : $value;
            abort_if($surcharge > 1000000000, 422, 'Phụ thu quá lớn.');
            $newOwed = $base + $summary['delivery_fee'] + $surcharge + $summary['tax'] - $summary['revenue_refunds'];
            abort_if($summary['net_paid'] > $newOwed, 409, 'Khách đã trả nhiều hơn tổng mới. Hãy hoàn tiền phần chênh lệch.');

            DB::table('orders')->where('id', $orderId)->update(['surcharge_amount' => $surcharge, 'updated_at' => now()]);
            AuditService::record('order.surcharged', 'order', $orderId, ['type' => $type, 'value' => $value],
                ['surcharge_amount' => (int) ($order->surcharge_amount ?? 0)], ['surcharge_amount' => $surcharge], $reason !== '' ? $reason : null, actorId: $actorId);
            OrderLedger::tryComplete($orderId);

            return ['surcharge' => $surcharge, 'outstanding' => $this->outstanding($orderId)];
        }, 3);
    }

    /**
     * B04.16 — Áp voucher: kiểm tra hợp lệ ngay; lượt dùng ghi nguyên tử khi đơn hoàn tất (Voucher::redeemForOrder).
     * Số điện thoại chỉ cần khi mã dành riêng cho một khách hoặc một nhóm khách.
     *
     * @return array{discount: int, outstanding: int, code: string}
     */
    public function applyVoucher(int $orderId, string $code, ?string $phone = null): array
    {
        $code = strtoupper(trim($code));
        abort_if($code === '', 422, 'Hãy nhập mã voucher.');
        $customerId = filled($phone) ? $this->customerByPhone((string) $phone) : null;

        return DB::transaction(function () use ($orderId, $code, $customerId): array {
            $this->lockOpenOrder($orderId);
            $discount = Voucher::applyToOrder($orderId, $code, customerId: $customerId);

            return ['discount' => $discount, 'outstanding' => $this->outstanding($orderId), 'code' => $code];
        }, 3);
    }

    /**
     * B04.16 — Gỡ voucher khỏi đơn khi chưa thu tiền: trả lại lượt dùng đang giữ.
     *
     * @return array{released: bool, outstanding: int, code: string}
     */
    public function removeVoucher(int $orderId, int $actorId): array
    {
        return DB::transaction(function () use ($orderId, $actorId): array {
            $order = $this->lockOpenOrder($orderId);
            abort_if($order->voucher_id === null, 409, 'Đơn này không dùng voucher nào.');
            abort_if(OrderLedger::summary($order)['net_paid'] > 0, 409, 'Đơn đã có khoản thu, không gỡ được voucher nữa.');
            app(VoucherService::class)->releaseHold($orderId, 'Gỡ mã ở quầy', $actorId);

            return ['released' => true, 'outstanding' => $this->outstanding($orderId), 'code' => (string) $order->voucher_code];
        }, 3);
    }

    private function customerByPhone(string $phone): int
    {
        $normalized = CustomerContact::normalizePhone($phone);
        abort_if($normalized === null, 422, 'Số điện thoại khách chưa đúng.');
        $customerId = DB::table('customers')->where('phone', $normalized)->whereNull('merged_into_id')->value('id');
        abort_if($customerId === null, 422, 'Chưa có khách hàng nào dùng số điện thoại này.');

        return (int) $customerId;
    }

    /**
     * B04.09 — Chia số còn phải thu theo số khách; phần dư làm tròn (đơn vị đồng) dồn cho các khách đầu tiên.
     *
     * @return array{outstanding: int, guests: int, shares: list<int>}
     */
    public function splitByGuests(int $orderId, int $guests): array
    {
        abort_if($guests < 2 || $guests > 50, 422, 'Số khách chia tiền phải từ 2 đến 50.');
        $order = $this->order($orderId);
        $outstanding = OrderLedger::summary($order)['outstanding'];
        $base = intdiv($outstanding, $guests);
        $remainder = $outstanding % $guests;
        $shares = [];
        for ($i = 0; $i < $guests; $i++) {
            $shares[] = $base + ($i < $remainder ? 1 : 0);
        }

        return ['outstanding' => $outstanding, 'guests' => $guests, 'shares' => $shares];
    }

    /**
     * B04.10 — Chia theo món: mỗi nhóm nhận tiền dòng món trừ phần giảm giá phân bổ, cộng phí/phụ thu/thuế phân bổ theo tỷ lệ.
     *
     * @param  list<list<int>>  $groups
     * @return array{payable: int, paid: int, groups: list<array{items: list<int>, amount: int}>, unassigned: int}
     */
    public function splitByItems(int $orderId, array $groups): array
    {
        abort_if($groups === [], 422, 'Hãy chọn món cho từng phần chia.');
        $order = $this->order($orderId);
        $summary = OrderLedger::summary($order);
        $lines = $this->activeLines($orderId);
        $discountShares = MoneyService::allocateDiscount($lines, $summary['discount']);
        $netLines = $lines->map(fn (object $line): object => (object) [
            'id' => (int) $line->id,
            'line_total' => (int) $line->line_total - ($discountShares[(int) $line->id] ?? 0),
        ]);
        $extra = $summary['delivery_fee'] + $summary['surcharge'] + $summary['tax'];
        $extraShares = $extra > 0 ? OrderLedger::allocateDiscount($netLines, $extra) : [];
        $lineAmounts = $netLines->mapWithKeys(fn (object $line): array => [$line->id => $line->line_total + ($extraShares[$line->id] ?? 0)]);

        $seen = [];
        $result = [];
        foreach ($groups as $group) {
            $ids = array_values(array_unique(array_map('intval', (array) $group)));
            abort_if($ids === [], 422, 'Mỗi phần chia phải có ít nhất một món.');
            foreach ($ids as $id) {
                abort_unless($lineAmounts->has($id), 422, 'Món #'.$id.' không thuộc đơn hoặc đã hủy.');
                abort_if(isset($seen[$id]), 422, 'Món #'.$id.' bị chọn ở nhiều phần chia.');
                $seen[$id] = true;
            }
            $result[] = ['items' => $ids, 'amount' => (int) $lineAmounts->only($ids)->sum()];
        }

        return [
            'payable' => $summary['payable'],
            'paid' => $summary['net_paid'],
            'groups' => $result,
            'unassigned' => (int) $lineAmounts->except(array_keys($seen))->sum(),
        ];
    }

    /**
     * Confirmed, non-cancelled lines of an order.
     *
     * @return Collection<int, object>
     */
    public function activeLines(int $orderId): Collection
    {
        return DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->where('b.order_id', $orderId)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')
            ->select('i.id', 'i.name_snapshot', 'i.quantity', 'i.unit_price', 'i.line_total', 'i.status')
            ->get();
    }

    private function order(int $orderId): object
    {
        $order = DB::table('orders')->find($orderId);
        abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

        return $order;
    }

    private function lockOpenOrder(int $orderId): object
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
        abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
        abort_unless($order->status === 'open', 409, 'Đơn hàng đã đóng, không thể điều chỉnh.');

        return $order;
    }

    private function outstanding(int $orderId): int
    {
        return OrderLedger::summary(DB::table('orders')->find($orderId))['outstanding'];
    }
}
