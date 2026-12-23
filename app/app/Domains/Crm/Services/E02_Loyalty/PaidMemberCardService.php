<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use App\Domains\Crm\Services\E01_Crm\CustomerContact;
use App\Domains\Crm\Services\E01_Crm\CustomerProfileService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use App\Support\CashDrawer;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Thẻ thành viên trả phí: khách mua thẻ tại quầy (mặc định 150.000 ₫, hiệu lực 365 ngày), mỗi ngày được giảm một khoản
 * cố định (mặc định 10.000 ₫) cho một hóa đơn. Giá, số ngày và số tiền giảm lấy từ cấu hình quán.
 *
 * Tiền bán thẻ: tiền mặt vào két của ca đang mở (cash_movements); chuyển khoản ghi phiếu thu Thu nhập khác.
 */
class PaidMemberCardService
{
    public const CODE_PREFIX = 'THE';

    public const FINANCE_CATEGORY = 'OTHER_INCOME';

    /**
     * Giá, số ngày hiệu lực và số tiền giảm mỗi ngày đang áp dụng.
     *
     * @return array{price: int, days: int, daily_discount: int}
     */
    public function terms(): array
    {
        return [
            'price' => max(0, ShopSettings::int('member_card_price')),
            'days' => max(1, ShopSettings::int('member_card_days')),
            'daily_discount' => max(0, ShopSettings::int('member_card_daily_discount')),
        ];
    }

    /**
     * Bán thẻ cho khách theo số điện thoại; tạo hồ sơ khách nếu chưa có. Một khách chỉ có một thẻ còn hạn.
     *
     * @param  array{phone: string, name: string, email?: string|null, method: string}  $data
     * @return array<string, mixed>
     */
    public function sell(array $data, int $actorId, string $requestKey): array
    {
        $phone = CustomerContact::normalizePhone($data['phone']);
        abort_if($phone === null, 422, 'Số điện thoại không hợp lệ (cần số di động Việt Nam 10 chữ số).');
        abort_unless(in_array($data['method'], ['cash', 'transfer'], true), 422, 'Hình thức thanh toán không hợp lệ.');
        $email = CustomerContact::normalizeEmail($data['email'] ?? null);
        $terms = $this->terms();
        abort_if($terms['price'] <= 0, 422, 'Chưa cấu hình giá thẻ thành viên.');
        $payload = ['phone' => $phone, 'name' => trim($data['name']), 'email' => $email, 'method' => $data['method']] + $terms;

        return IdempotencyService::run('e02.member_card.sell', $requestKey, $payload, function () use ($payload, $actorId, $requestKey): array {
            $customerId = $this->findOrCreateCustomer($payload['phone'], $payload['name'], $payload['email']);
            $today = now()->toDateString();
            $current = DB::table('member_cards')->where('customer_id', $customerId)->where('status', 'active')
                ->where('expires_on', '>=', $today)->lockForUpdate()->first();
            if ($current !== null) {
                abort(409, 'Khách đang có thẻ '.$current->code.' còn hạn đến '.date('d/m/Y', strtotime((string) $current->expires_on)).'.');
            }

            $shiftId = null;
            if ($payload['method'] === 'cash') {
                $shiftId = (int) CashDrawer::requireOpen()->id;
            }
            $code = DocumentSequenceService::next(self::CODE_PREFIX, null, 'global', 6);
            $cardId = (int) DB::table('member_cards')->insertGetId([
                'code' => $code,
                'customer_id' => $customerId,
                'price' => $payload['price'],
                'daily_discount' => $payload['daily_discount'],
                'starts_on' => $today,
                'expires_on' => now()->addDays($payload['days'] - 1)->toDateString(),
                'status' => 'active',
                'payment_method' => $payload['method'],
                'cash_shift_id' => $shiftId,
                'sold_by' => $actorId,
                'request_key' => $requestKey,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $description = 'Bán thẻ thành viên '.$code;
            if ($shiftId !== null) {
                DB::table('cash_movements')->insert([
                    'cash_shift_id' => $shiftId, 'user_id' => $actorId, 'type' => 'in', 'amount' => $payload['price'],
                    'reason' => $description, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                PaymentService::postFinanceVoucher('in', self::FINANCE_CATEGORY, $payload['price'], 'bank', $description, 'member_card:'.$cardId, $actorId);
            }

            AuditService::record('e02.member_card.sold', 'member_card', $cardId, [
                'code' => $code,
                'customer_id' => $customerId,
                'price' => $payload['price'],
                'method' => $payload['method'],
                'phone' => CustomerContact::maskPhone($payload['phone']),
            ], actorId: $actorId);

            return ['resource_type' => 'member_card', 'resource_id' => $cardId, 'code' => $code, 'customer_id' => $customerId, 'status_code' => 201];
        }, $actorId);
    }

    /**
     * Tìm thẻ còn hiệu lực hôm nay theo mã thẻ (THE-000001) hoặc số điện thoại khách.
     */
    public function findUsable(string $query): ?object
    {
        $query = trim($query);
        $today = now()->toDateString();
        $base = DB::table('member_cards as c')->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->where('c.status', 'active')->where('c.starts_on', '<=', $today)->where('c.expires_on', '>=', $today)
            ->select('c.*', 'cu.name as customer_name', 'cu.phone as customer_phone');
        $phone = CustomerContact::normalizePhone($query);
        if ($phone !== null) {
            return $base->where('cu.phone', $phone)->orderByDesc('c.expires_on')->first();
        }

        return $base->where('c.code', strtoupper($query))->first();
    }

    /**
     * Lần dùng còn hiệu lực của thẻ trong một ngày (đơn chưa bị hủy, chưa gỡ giảm giá).
     */
    public function useOn(int $cardId, string $date): ?object
    {
        return DB::table('member_card_uses as u')->join('orders as o', 'o.id', '=', 'u.order_id')
            ->where('u.member_card_id', $cardId)->where('u.used_on', $date)->whereNull('u.released_at')
            ->where('o.status', '!=', 'cancelled')->select('u.*')->first();
    }

    /**
     * Áp giảm giá thẻ cho đơn đang mở: tối đa một lần mỗi ngày cho mỗi thẻ, không vượt số tiền còn phải thu.
     *
     * @return array<string, mixed>
     */
    public function applyToOrder(int $orderId, string $query, int $actorId, string $requestKey): array
    {
        return IdempotencyService::run('e02.member_card.apply', $requestKey, ['order_id' => $orderId, 'query' => trim($query)], function () use ($orderId, $query, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'open', 409, 'Chỉ áp thẻ thành viên cho đơn đang mở.');
            abort_if((int) ($order->member_card_discount ?? 0) > 0, 409, 'Đơn này đã được giảm bằng thẻ thành viên.');

            $card = $this->findUsable($query);
            abort_if($card === null, 404, 'Không tìm thấy thẻ thành viên còn hạn với mã hoặc số điện thoại này.');
            DB::table('member_cards')->where('id', $card->id)->lockForUpdate()->first();
            $today = now()->toDateString();
            $used = $this->useOn((int) $card->id, $today);
            if ($used !== null) {
                abort(409, 'Thẻ '.$card->code.' đã dùng hôm nay cho đơn #'.$used->order_id.'. Mỗi ngày chỉ giảm một lần.');
            }

            $summary = OrderLedger::summary($order);
            $amount = min((int) $card->daily_discount, $summary['outstanding']);
            abort_if($amount <= 0, 422, 'Đơn không còn tiền cần thu để giảm.');

            $useId = (int) DB::table('member_card_uses')->insertGetId([
                'member_card_id' => $card->id, 'order_id' => $orderId, 'used_on' => $today, 'amount' => $amount,
                'used_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $update = ['member_card_discount' => $amount, 'updated_at' => now()];
            if (empty($order->customer_id)) {
                $update['customer_id'] = $card->customer_id;
            }
            DB::table('orders')->where('id', $orderId)->update($update);
            AuditService::record('e02.member_card.applied', 'order', $orderId, [
                'member_card_id' => (int) $card->id, 'code' => $card->code, 'amount' => $amount, 'use_id' => $useId,
            ], actorId: $actorId);

            return ['resource_type' => 'order', 'resource_id' => $orderId, 'code' => $card->code, 'amount' => $amount, 'status_code' => 201];
        }, $actorId);
    }

    /**
     * Gỡ giảm giá thẻ khỏi đơn còn mở; lượt dùng hôm nay được trả lại cho thẻ.
     */
    public function releaseFromOrder(int $orderId, string $reason, int $actorId): void
    {
        DB::transaction(function () use ($orderId, $reason, $actorId): void {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'open', 409, 'Chỉ gỡ thẻ thành viên trên đơn đang mở.');
            abort_unless((int) ($order->member_card_discount ?? 0) > 0, 409, 'Đơn chưa được giảm bằng thẻ thành viên.');
            DB::table('member_card_uses')->where('order_id', $orderId)->whereNull('released_at')
                ->update(['released_at' => now(), 'release_reason' => mb_substr($reason, 0, 200), 'updated_at' => now()]);
            DB::table('orders')->where('id', $orderId)->update(['member_card_discount' => 0, 'updated_at' => now()]);
            AuditService::record('e02.member_card.released', 'order', $orderId, [
                'amount' => (int) $order->member_card_discount,
            ], reason: $reason, actorId: $actorId);
        }, 3);
    }

    /**
     * Thẻ bán gần đây, kèm số lần đã dùng và tổng tiền đã giảm.
     *
     * @return Collection<int, object>
     */
    public function recent(int $limit = 50): Collection
    {
        return DB::table('member_cards as c')->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->leftJoin('member_card_uses as u', function ($join): void {
                $join->on('u.member_card_id', '=', 'c.id')->whereNull('u.released_at');
            })
            ->groupBy('c.id', 'c.code', 'c.status', 'c.starts_on', 'c.expires_on', 'c.price', 'c.payment_method', 'cu.name', 'cu.phone')
            ->orderByDesc('c.id')->limit($limit)
            ->get([
                'c.id', 'c.code', 'c.status', 'c.starts_on', 'c.expires_on', 'c.price', 'c.payment_method',
                'cu.name as customer_name', 'cu.phone as customer_phone',
                DB::raw('COUNT(u.id) as uses'), DB::raw('COALESCE(SUM(u.amount), 0) as saved'),
            ]);
    }

    private function findOrCreateCustomer(string $phone, string $name, ?string $email): int
    {
        $existing = DB::table('customers')->where('phone', $phone)->whereNull('merged_into_id')->orderBy('id')->first();
        if ($existing !== null) {
            return (int) $existing->id;
        }
        abort_if($name === '', 422, 'Vui lòng nhập tên khách cho hồ sơ mới.');
        if ($email !== null) {
            abort_if(DB::table('customers')->whereRaw('LOWER(email) = ?', [$email])->exists(), 422, 'Email này đã thuộc một hồ sơ khách hàng khác.');
        }
        $id = (int) DB::table('customers')->insertGetId([
            'name' => $name,
            // Khách mua thẻ tại quầy có thể chưa có email; địa chỉ .invalid không bao giờ nhận thư và khách đổi được sau.
            'email' => $email ?? 'sdt'.$phone.'@khach.annam.invalid',
            'phone' => $phone,
            'password' => Hash::make(Str::random(48)),
            'marketing_email' => false,
            'marketing_sms' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(CustomerProfileService::class)->assignCode($id);

        return $id;
    }
}
