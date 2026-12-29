<?php

namespace App\Domains\Crm\Services\E04_Voucher;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use App\Support\OrderLedger;
use App\Support\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * E04.01–E04.10, E04.12–E04.14 — Vòng đời voucher: tạo đơn lẻ, tạo hàng loạt,
 * sửa quy tắc, kiểm tra hợp lệ có giữ chỗ, giữ chỗ trên đơn, chốt dùng,
 * giải phóng giữ chỗ, thu hồi và xử lý hủy/hoàn đơn.
 */
final class VoucherService
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    public const BATCH_MAX_QUANTITY = 200;

    public const TYPES = [
        'percent' => 'Giảm theo phần trăm (%)',
        'fixed' => 'Giảm số tiền cố định (VND)',
    ];

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * E04.01, E04.03–E04.10 — Tạo 1 mã voucher duy nhất với khóa chống trùng lặp.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(array $data, int $actorId, string $requestKey): array
    {
        $rules = $this->normalizeRuleInput($data);
        $rawCode = isset($data['code']) ? $this->normalizeCode((string) $data['code']) : '';
        $payload = $rules + ['code' => $rawCode];

        return IdempotencyService::run('e04.voucher.create', $requestKey, $payload, function () use ($rules, $rawCode, $actorId): array {
            $this->assertValidTarget($rules['assigned_customer_id'], $rules['assigned_segment_id']);

            $code = $rawCode !== '' ? $rawCode : $this->generateUniqueCode('AN', 8);
            abort_if(
                DB::table('marketing_vouchers')->where('code', $code)->exists(),
                422,
                'Mã voucher '.$code.' đã tồn tại.'
            );

            $now = now();
            $id = (int) DB::table('marketing_vouchers')->insertGetId([
                'code' => $code,
                'name' => $rules['name'],
                'type' => $rules['type'],
                'value' => $rules['value'],
                'max_discount' => $rules['max_discount'],
                'min_order' => $rules['min_order'],
                'usage_limit' => $rules['usage_limit'],
                'per_customer_limit' => $rules['per_customer_limit'],
                'starts_at' => $rules['starts_at'],
                'expires_at' => $rules['expires_at'],
                'assigned_customer_id' => $rules['assigned_customer_id'],
                'assigned_segment_id' => $rules['assigned_segment_id'],
                'restore_on_cancel' => $rules['restore_on_cancel'],
                'active' => $rules['active'],
                'created_by' => $actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $voucher = DB::table('marketing_vouchers')->find($id);
            AuditService::record('e04.voucher.created', 'marketing_voucher', $id, [
                'code' => $code,
                'type' => $rules['type'],
                'value' => $rules['value'],
                'max_discount' => $rules['max_discount'],
                'min_order' => $rules['min_order'],
                'usage_limit' => $rules['usage_limit'],
                'per_customer_limit' => $rules['per_customer_limit'],
                'assigned_customer_id' => $rules['assigned_customer_id'],
                'assigned_segment_id' => $rules['assigned_segment_id'],
                'restore_on_cancel' => $rules['restore_on_cancel'],
            ], actorId: $actorId);

            return [
                'resource_type' => 'marketing_voucher',
                'resource_id' => $id,
                'code' => $code,
                'voucher' => (array) $voucher,
                'status_code' => 201,
            ];
        }, $actorId);
    }

    /**
     * E04.02 — Tạo hàng loạt mã voucher (1..200) trong một transaction với idempotency.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function batchCreate(array $data, int $actorId, string $requestKey): array
    {
        $prefix = $this->normalizeCode((string) ($data['prefix'] ?? ''));
        abort_if($prefix === '' || strlen($prefix) > 16, 422, 'Tiền tố mã không hợp lệ (tối đa 16 ký tự).');
        $quantity = (int) ($data['quantity'] ?? 0);
        abort_if($quantity < 1 || $quantity > self::BATCH_MAX_QUANTITY, 422, 'Số lượng phát hành hàng loạt phải từ 1 đến '.self::BATCH_MAX_QUANTITY.'.');
        $codeLength = isset($data['code_length']) ? (int) $data['code_length'] : 8;
        abort_if($codeLength < 6 || $codeLength > 12, 422, 'Độ dài phần ngẫu nhiên phải từ 6 đến 12 ký tự.');

        $rules = $this->normalizeRuleInput($data);
        $payload = $rules + ['prefix' => $prefix, 'quantity' => $quantity, 'code_length' => $codeLength];

        return IdempotencyService::run('e04.voucher.batch_create', $requestKey, $payload, function () use ($rules, $prefix, $quantity, $codeLength, $actorId): array {
            $this->assertValidTarget($rules['assigned_customer_id'], $rules['assigned_segment_id']);

            $codes = $this->generateUniqueBatchCodes($prefix, $quantity, $codeLength);
            $now = now();
            $ids = [];

            foreach ($codes as $idx => $code) {
                $ids[] = (int) DB::table('marketing_vouchers')->insertGetId([
                    'code' => $code,
                    'name' => $rules['name'].' #'.($idx + 1),
                    'type' => $rules['type'],
                    'value' => $rules['value'],
                    'max_discount' => $rules['max_discount'],
                    'min_order' => $rules['min_order'],
                    'usage_limit' => $rules['usage_limit'],
                    'per_customer_limit' => $rules['per_customer_limit'],
                    'starts_at' => $rules['starts_at'],
                    'expires_at' => $rules['expires_at'],
                    'assigned_customer_id' => $rules['assigned_customer_id'],
                    'assigned_segment_id' => $rules['assigned_segment_id'],
                    'restore_on_cancel' => $rules['restore_on_cancel'],
                    'active' => $rules['active'],
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            AuditService::record('e04.voucher.batch_created', 'marketing_voucher', $ids[0], [
                'prefix' => $prefix,
                'quantity' => $quantity,
                'first_id' => $ids[0],
                'last_id' => $ids[count($ids) - 1],
            ], actorId: $actorId);

            return [
                'resource_type' => 'marketing_voucher',
                'resource_id' => $ids[0],
                'prefix' => $prefix,
                'quantity' => count($ids),
                'codes' => $codes,
                'voucher_ids' => $ids,
                'status_code' => 201,
            ];
        }, $actorId);
    }

    /**
     * Cập nhật quy tắc voucher (khóa thay đổi giá trị nếu đã phát sinh lượt dùng/giữ chỗ).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, int $actorId): object
    {
        return DB::transaction(function () use ($id, $data, $actorId): object {
            $voucher = DB::table('marketing_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy voucher.');

            if (array_key_exists('code', $data) && $this->normalizeCode((string) $data['code']) !== (string) $voucher->code) {
                abort(422, 'Không được thay đổi mã voucher đã phát hành.');
            }

            $rules = $this->normalizeRuleInput($data, existing: $voucher);
            $this->assertValidTarget($rules['assigned_customer_id'], $rules['assigned_segment_id']);

            $redeemed = (int) DB::table('voucher_redemptions')->where('voucher_id', $id)->count();
            $held = $this->activeHoldCount($id);
            $inUse = $redeemed + $held;

            if ($inUse > 0) {
                $lockedChanged = $rules['type'] !== $voucher->type
                    || $rules['value'] !== (int) $voucher->value
                    || $rules['max_discount'] !== ($voucher->max_discount !== null ? (int) $voucher->max_discount : null)
                    || $rules['min_order'] !== (int) $voucher->min_order
                    || $rules['assigned_customer_id'] !== ($voucher->assigned_customer_id !== null ? (int) $voucher->assigned_customer_id : null)
                    || $rules['assigned_segment_id'] !== ($voucher->assigned_segment_id !== null ? (int) $voucher->assigned_segment_id : null);

                abort_if($lockedChanged, 409, 'Voucher đã phát sinh lượt giữ hoặc sử dụng, không thể thay đổi giá trị giảm hay đối tượng áp dụng.');
                abort_if(
                    $rules['usage_limit'] !== null && $rules['usage_limit'] < $inUse,
                    422,
                    'Tổng lượt sử dụng không được nhỏ hơn số lượt đã dùng và đang giữ ('.$inUse.').'
                );
            }

            $beforeFlat = $this->flattenVoucher($voucher);
            DB::table('marketing_vouchers')->where('id', $id)->update([
                'name' => $rules['name'],
                'type' => $rules['type'],
                'value' => $rules['value'],
                'max_discount' => $rules['max_discount'],
                'min_order' => $rules['min_order'],
                'usage_limit' => $rules['usage_limit'],
                'per_customer_limit' => $rules['per_customer_limit'],
                'starts_at' => $rules['starts_at'],
                'expires_at' => $rules['expires_at'],
                'assigned_customer_id' => $rules['assigned_customer_id'],
                'assigned_segment_id' => $rules['assigned_segment_id'],
                'restore_on_cancel' => $rules['restore_on_cancel'],
                'updated_at' => now(),
            ]);

            $fresh = DB::table('marketing_vouchers')->find($id);
            $afterFlat = $this->flattenVoucher($fresh);
            $diff = AuditService::diff($beforeFlat, $afterFlat);

            AuditService::record('e04.voucher.updated', 'marketing_voucher', $id, [
                'changed_fields' => array_keys($diff),
            ], $beforeFlat, $afterFlat, actorId: $actorId);

            return $fresh;
        }, 3);
    }

    /**
     * E04.13 — Thu hồi voucher: đặt active = false, vô hiệu lượt chưa dùng, giữ nguyên lịch sử đơn & redemption.
     */
    public function revoke(int $id, string $reason, int $actorId): object
    {
        $cleanReason = trim($reason);
        abort_if(mb_strlen($cleanReason) < 3, 422, 'Vui lòng nhập lý do thu hồi (tối thiểu 3 ký tự).');

        return DB::transaction(function () use ($id, $cleanReason, $actorId): object {
            $voucher = DB::table('marketing_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy voucher.');

            if (! $voucher->active) {
                return $voucher;
            }

            DB::table('marketing_vouchers')->where('id', $id)->update([
                'active' => false,
                'updated_at' => now(),
            ]);

            $fresh = DB::table('marketing_vouchers')->find($id);
            AuditService::record(
                'e04.voucher.revoked',
                'marketing_voucher',
                $id,
                ['code' => $voucher->code],
                ['active' => true],
                ['active' => false],
                reason: $cleanReason,
                actorId: $actorId
            );

            return $fresh;
        }, 3);
    }

    /**
     * E04.12 — Kiểm tra tính hợp lệ của voucher (tương thích 100% App\Support\Voucher::validateCode & kiểm tra hold + hồ sơ gộp).
     *
     * @return array{ok: bool, conflict: bool, message: string, voucher: ?object, discount: int, held_count: int, redeemed_count: int}
     */
    public function validateForOrder(string $code, int $subtotal, ?int $customerId = null, ?int $excludeOrderId = null): array
    {
        if ($customerId !== null) {
            $customer = DB::table('customers')->find($customerId);
            if (! $customer || $customer->merged_into_id !== null) {
                return [
                    'ok' => false,
                    'conflict' => false,
                    'message' => 'Hồ sơ khách hàng không hợp lệ hoặc đã được gộp.',
                    'voucher' => null,
                    'discount' => 0,
                    'held_count' => 0,
                    'redeemed_count' => 0,
                ];
            }
        }

        $base = Voucher::validateCode($code, $subtotal, $customerId);
        $voucher = $base['voucher'];

        if (! $base['ok']) {
            // Cho phép khách dùng lại nếu lượt trước đã được khôi phục hợp lệ (restore_on_cancel = true) trên voucher công cộng.
            if ($customerId !== null && $base['message'] === 'Khách đã dùng hết lượt cho phép của mã này.') {
                $voucherRow = DB::table('marketing_vouchers')->where('code', $this->normalizeCode($code))->where('active', true)->first();
                if ($voucherRow && $this->customerWithinLimitAfterRestore($voucherRow, $customerId, $excludeOrderId)) {
                    $voucher = $voucherRow;
                    $base = [
                        'ok' => true,
                        'voucher' => $voucherRow,
                        'discount' => Voucher::calculate($voucherRow, $subtotal),
                        'message' => '',
                    ];
                }
            }
        }

        if (! $base['ok'] || ! $voucher) {
            $isConflict = in_array((string) $base['message'], [
                'Mã ưu đãi đã hết lượt sử dụng.',
                'Khách đã dùng hết lượt cho phép của mã này.',
            ], true);

            return [
                'ok' => false,
                'conflict' => $isConflict,
                'message' => (string) $base['message'],
                'voucher' => $voucher,
                'discount' => 0,
                'held_count' => 0,
                'redeemed_count' => 0,
            ];
        }

        $redeemed = (int) DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->count();
        $held = $this->activeHoldCount((int) $voucher->id, $excludeOrderId);

        if ($voucher->usage_limit !== null && ($redeemed + $held) >= (int) $voucher->usage_limit) {
            return [
                'ok' => false,
                'conflict' => true,
                'message' => 'Mã ưu đãi đã hết lượt hoặc đang được giữ chỗ cho đơn khác.',
                'voucher' => $voucher,
                'discount' => 0,
                'held_count' => $held,
                'redeemed_count' => $redeemed,
            ];
        }

        if ($customerId !== null && ! $this->customerWithinLimitAfterRestore($voucher, $customerId, $excludeOrderId)) {
            return [
                'ok' => false,
                'conflict' => true,
                'message' => 'Khách đã dùng hoặc đang giữ hết lượt cho phép của mã này.',
                'voucher' => $voucher,
                'discount' => 0,
                'held_count' => $held,
                'redeemed_count' => $redeemed,
            ];
        }

        $discount = Voucher::calculate($voucher, $subtotal);

        return [
            'ok' => true,
            'conflict' => false,
            'message' => 'Mã ưu đãi hợp lệ.',
            'voucher' => $voucher,
            'discount' => $discount,
            'held_count' => $held,
            'redeemed_count' => $redeemed,
        ];
    }

    /**
     * Giữ chỗ voucher trên đơn đang mở (khóa marketing_vouchers + orders chống tranh chấp đồng thời).
     *
     * @param  int|null  $actorId  để trống khi khách tự nhập mã trên website
     * @param  int|null  $pendingSubtotal  tiền món khi lượt gọi còn chờ quán xác nhận (đơn website)
     * @return array<string, mixed>
     */
    public function holdOnOrder(int $orderId, string $code, ?int $customerId, ?int $actorId, ?string $requestKey = null, ?int $pendingSubtotal = null): array
    {
        $normalizedCode = $this->normalizeCode($code);
        abort_if($normalizedCode === '', 422, 'Vui lòng nhập mã voucher.');

        $callback = function () use ($orderId, $normalizedCode, $customerId, $actorId, $pendingSubtotal): array {
            $voucher = DB::table('marketing_vouchers')->where('code', $normalizedCode)->lockForUpdate()->first();
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();

            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'open', 409, 'Đơn hàng không còn mở để giữ chỗ voucher.');
            abort_unless($voucher !== null && $voucher->active, 422, 'Mã ưu đãi không tồn tại hoặc đã tạm dừng.');

            $orderCustomerId = $order->customer_id !== null ? (int) $order->customer_id : null;
            if ($customerId !== null && $orderCustomerId !== null && $orderCustomerId !== $customerId) {
                abort(422, 'Đơn này đang gắn với một khách khác. Hãy kiểm tra lại số điện thoại.');
            }
            $effectiveCustomerId = $customerId ?? $orderCustomerId;

            if ($order->voucher_id !== null) {
                if ((int) $order->voucher_id === (int) $voucher->id) {
                    return [
                        'resource_type' => 'order',
                        'resource_id' => $orderId,
                        'order_id' => $orderId,
                        'voucher_id' => (int) $voucher->id,
                        'voucher_code' => $voucher->code,
                        'discount' => (int) $order->voucher_discount,
                        'discount_formatted' => MoneyService::formatVnd((int) $order->voucher_discount),
                        'status_code' => 200,
                    ];
                }
                abort(409, 'Đơn đã dùng voucher '.$order->voucher_code.'. Hãy gỡ mã đó trước.');
            }

            abort_if((int) $order->discount_amount > 0, 409, 'Đơn đã có giảm giá thủ công. Hãy bỏ giảm giá trước khi dùng voucher.');

            $summary = OrderLedger::summary($order);
            abort_if($summary['net_paid'] > 0, 409, 'Đơn đã có khoản thu, không thể áp voucher sau khi thu tiền.');
            $subtotal = $pendingSubtotal ?? $summary['subtotal'];
            $validation = $this->validateForOrder($normalizedCode, $subtotal, $effectiveCustomerId, $orderId);
            if (! $validation['ok']) {
                abort($validation['conflict'] ? 409 : 422, $validation['message']);
            }

            $discount = (int) $validation['discount'];
            DB::table('orders')->where('id', $orderId)->update([
                'customer_id' => $effectiveCustomerId,
                'voucher_id' => $voucher->id,
                'voucher_code' => $voucher->code,
                'voucher_discount' => $discount,
                'discount_amount' => $discount,
                'discount_reason' => 'Voucher '.$voucher->code,
                'discount_by' => $actorId,
                'updated_at' => now(),
            ]);

            AuditService::record('e04.voucher.held', 'order', $orderId, [
                'voucher_id' => (int) $voucher->id,
                'voucher_code' => $voucher->code,
                'customer_id' => $effectiveCustomerId,
                'customer_attached' => $orderCustomerId === null && $effectiveCustomerId !== null,
                'discount' => $discount,
                'subtotal' => $subtotal,
            ], actorId: $actorId);

            return [
                'resource_type' => 'order',
                'resource_id' => $orderId,
                'order_id' => $orderId,
                'voucher_id' => (int) $voucher->id,
                'voucher_code' => $voucher->code,
                'discount' => $discount,
                'discount_formatted' => MoneyService::formatVnd($discount),
                'status_code' => 200,
            ];
        };

        if ($requestKey !== null && trim($requestKey) !== '') {
            return IdempotencyService::run(
                'e04.voucher.hold',
                $requestKey,
                ['order_id' => $orderId, 'code' => $normalizedCode, 'customer_id' => $customerId],
                $callback,
                $actorId
            );
        }

        return DB::transaction($callback, 3);
    }

    /**
     * Chốt sử dụng voucher khi thanh toán thành công (ghi voucher_redemptions tối đa 1 lần qua source_key).
     *
     * @return array<string, mixed>
     */
    public function commitRedemption(int $orderId, string $idempotencyKey, int $actorId): array
    {
        return IdempotencyService::run('e04.voucher.commit', $idempotencyKey, ['order_id' => $orderId], function () use ($orderId, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_if($order->status === 'cancelled', 409, 'Đơn hàng đã hủy, không thể chốt sử dụng voucher.');
            abort_unless($order->voucher_id !== null, 409, 'Đơn hàng chưa giữ chỗ voucher nào.');

            $voucher = DB::table('marketing_vouchers')->where('id', $order->voucher_id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy voucher gắn trên đơn.');

            $sourceKey = 'order:'.$orderId.':voucher-redemption';
            $existing = DB::table('voucher_redemptions')->where('source_key', $sourceKey)->first();

            if (! $existing) {
                $redeemed = (int) DB::table('voucher_redemptions')->where('voucher_id', $voucher->id)->count();
                abort_if(
                    $voucher->usage_limit !== null && $redeemed >= (int) $voucher->usage_limit,
                    409,
                    'Mã ưu đãi đã hết lượt sử dụng.'
                );

                Voucher::redeemForOrder($orderId);
                $existing = DB::table('voucher_redemptions')->where('source_key', $sourceKey)->first();
                abort_unless($existing !== null, 500, 'Không thể ghi nhận lượt sử dụng voucher.');

                AuditService::record('e04.voucher.redeemed', 'order', $orderId, [
                    'voucher_id' => (int) $voucher->id,
                    'voucher_code' => $voucher->code,
                    'redemption_id' => (int) $existing->id,
                    'discount_amount' => (int) $existing->discount_amount,
                    'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
                ], actorId: $actorId);
            }

            return [
                'resource_type' => 'voucher_redemption',
                'resource_id' => (int) $existing->id,
                'order_id' => $orderId,
                'voucher_id' => (int) $voucher->id,
                'voucher_code' => $voucher->code,
                'discount_amount' => (int) $existing->discount_amount,
                'status_code' => 200,
            ];
        }, $actorId);
    }

    /**
     * Giải phóng giữ chỗ voucher khi thanh toán thất bại hoặc gỡ voucher trước khi thu tiền.
     *
     * @return array<string, mixed>
     */
    public function releaseHold(int $orderId, string $reason, ?int $actorId): array
    {
        $cleanReason = trim($reason);
        abort_if(mb_strlen($cleanReason) < 3, 422, 'Vui lòng nhập lý do giải phóng voucher (tối thiểu 3 ký tự).');

        return DB::transaction(function () use ($orderId, $cleanReason, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            abort_unless($order->status === 'open', 409, 'Chỉ giải phóng giữ chỗ voucher trên đơn đang mở.');

            if ($order->voucher_id === null) {
                return [
                    'released' => false,
                    'order_id' => $orderId,
                    'voucher_id' => null,
                ];
            }

            $alreadyRedeemed = DB::table('voucher_redemptions')
                ->where('order_id', $orderId)
                ->where('voucher_id', $order->voucher_id)
                ->exists();
            abort_if($alreadyRedeemed, 409, 'Voucher trên đơn đã được chốt sử dụng, không thể giải phóng giữ chỗ.');

            $oldVoucherId = (int) $order->voucher_id;
            $oldCode = (string) $order->voucher_code;

            DB::table('orders')->where('id', $orderId)->update([
                'customer_id' => $this->customerCameWithVoucher($order) ? null : $order->customer_id,
                'voucher_id' => null,
                'voucher_code' => null,
                'voucher_discount' => 0,
                'discount_amount' => 0,
                'discount_reason' => null,
                'discount_by' => null,
                'updated_at' => now(),
            ]);

            AuditService::record('e04.voucher.hold_released', 'order', $orderId, [
                'voucher_id' => $oldVoucherId,
                'voucher_code' => $oldCode,
            ], reason: $cleanReason, actorId: $actorId);

            return [
                'released' => true,
                'order_id' => $orderId,
                'voucher_id' => $oldVoucherId,
                'voucher_code' => $oldCode,
            ];
        }, 3);
    }

    /**
     * Khách chỉ được gắn vào đơn vì số điện thoại nhập cùng mã, chưa dùng thẻ hay điểm: gỡ mã thì gỡ luôn khách,
     * để thu ngân nhập nhầm số còn nhập lại được.
     */
    private function customerCameWithVoucher(object $order): bool
    {
        if ($order->customer_id === null || (int) ($order->points_discount ?? 0) > 0 || (int) ($order->member_card_discount ?? 0) > 0) {
            return false;
        }
        $held = DB::table('audit_logs')->where('subject_type', 'order')->where('subject_id', $order->id)
            ->where('action', 'e04.voucher.held')->orderByDesc('id')->value('details');

        return (bool) (json_decode((string) $held, true)['customer_attached'] ?? false);
    }

    /**
     * E04.14 — Xử lý voucher khi hủy hoặc hoàn toàn phần đơn theo cờ restore_on_cancel.
     * Sổ voucher_redemptions luôn giữ bất biến; khôi phục lượt bằng cách tăng hạn mức bù hoặc giải phóng hold (chống lặp).
     *
     * @return array<string, mixed>
     */
    public function handleOrderCancelOrRefund(int $orderId, string $eventType, string $reason, int $actorId, string $requestKey): array
    {
        $cleanReason = trim($reason);
        abort_if(mb_strlen($cleanReason) < 3, 422, 'Vui lòng nhập lý do xử lý hủy/hoàn đơn (tối thiểu 3 ký tự).');

        $payload = ['order_id' => $orderId, 'event_type' => $eventType, 'reason' => $cleanReason];

        return IdempotencyService::run('e04.voucher.cancel_restore', $requestKey, $payload, function () use ($orderId, $eventType, $cleanReason, $actorId): array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');

            if ($order->voucher_id === null) {
                return [
                    'resource_type' => 'order',
                    'resource_id' => $orderId,
                    'restored' => false,
                    'action' => 'no_voucher',
                    'status_code' => 200,
                ];
            }

            $voucher = DB::table('marketing_vouchers')->where('id', $order->voucher_id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy voucher gắn trên đơn.');

            $handledLog = DB::table('audit_logs')
                ->where('subject_type', 'order')
                ->where('subject_id', $orderId)
                ->whereIn('action', ['e04.voucher.restored', 'e04.voucher.cancel_not_restored', 'e04.voucher.hold_released_on_cancel'])
                ->first();

            if ($handledLog !== null) {
                return [
                    'resource_type' => 'order',
                    'resource_id' => $orderId,
                    'restored' => in_array($handledLog->action, ['e04.voucher.restored', 'e04.voucher.hold_released_on_cancel'], true),
                    'action' => 'already_handled',
                    'voucher_id' => (int) $voucher->id,
                    'status_code' => 200,
                ];
            }

            $summary = OrderLedger::summary($order);
            $isCancelledOrFullRefund = $order->status === 'cancelled'
                || ($summary['refunded'] > 0 && $summary['net_paid'] <= 0);

            if (! $isCancelledOrFullRefund) {
                return [
                    'resource_type' => 'order',
                    'resource_id' => $orderId,
                    'restored' => false,
                    'action' => 'partial_refund_no_restore',
                    'voucher_id' => (int) $voucher->id,
                    'status_code' => 200,
                ];
            }

            $redemption = DB::table('voucher_redemptions')
                ->where('order_id', $orderId)
                ->where('voucher_id', $voucher->id)
                ->first();

            if ($redemption !== null) {
                if ((bool) $voucher->restore_on_cancel) {
                    $updates = ['updated_at' => now()];
                    $originalLimit = $voucher->usage_limit !== null ? (int) $voucher->usage_limit : null;
                    if ($originalLimit !== null) {
                        $updates['usage_limit'] = $originalLimit + 1;
                    }
                    if ($voucher->assigned_customer_id !== null || $originalLimit === 1) {
                        $updates['per_customer_limit'] = (int) $voucher->per_customer_limit + 1;
                    }
                    DB::table('marketing_vouchers')->where('id', $voucher->id)->update($updates);

                    AuditService::record('e04.voucher.restored', 'order', $orderId, [
                        'event_type' => $eventType,
                        'voucher_id' => (int) $voucher->id,
                        'voucher_code' => $voucher->code,
                        'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
                        'redemption_id' => (int) $redemption->id,
                    ], reason: $cleanReason, actorId: $actorId);

                    return [
                        'resource_type' => 'order',
                        'resource_id' => $orderId,
                        'restored' => true,
                        'action' => 'restored_usage_after_redeem',
                        'voucher_id' => (int) $voucher->id,
                        'status_code' => 200,
                    ];
                }

                AuditService::record('e04.voucher.cancel_not_restored', 'order', $orderId, [
                    'event_type' => $eventType,
                    'voucher_id' => (int) $voucher->id,
                    'voucher_code' => $voucher->code,
                    'redemption_id' => (int) $redemption->id,
                ], reason: $cleanReason, actorId: $actorId);

                return [
                    'resource_type' => 'order',
                    'resource_id' => $orderId,
                    'restored' => false,
                    'action' => 'kept_consumed_per_policy',
                    'voucher_id' => (int) $voucher->id,
                    'status_code' => 200,
                ];
            }

            if ((bool) $voucher->restore_on_cancel) {
                DB::table('orders')->where('id', $orderId)->update([
                    'voucher_id' => null,
                    'voucher_code' => null,
                    'voucher_discount' => 0,
                    'discount_amount' => 0,
                    'discount_reason' => null,
                    'discount_by' => null,
                    'updated_at' => now(),
                ]);

                AuditService::record('e04.voucher.hold_released_on_cancel', 'order', $orderId, [
                    'event_type' => $eventType,
                    'voucher_id' => (int) $voucher->id,
                    'voucher_code' => $voucher->code,
                ], reason: $cleanReason, actorId: $actorId);

                return [
                    'resource_type' => 'order',
                    'resource_id' => $orderId,
                    'restored' => true,
                    'action' => 'released_hold_on_cancel',
                    'voucher_id' => (int) $voucher->id,
                    'status_code' => 200,
                ];
            }

            AuditService::record('e04.voucher.cancel_not_restored', 'order', $orderId, [
                'event_type' => $eventType,
                'voucher_id' => (int) $voucher->id,
                'voucher_code' => $voucher->code,
            ], reason: $cleanReason, actorId: $actorId);

            return [
                'resource_type' => 'order',
                'resource_id' => $orderId,
                'restored' => false,
                'action' => 'hold_not_restored_per_policy',
                'voucher_id' => (int) $voucher->id,
                'status_code' => 200,
            ];
        }, $actorId);
    }

    public function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * Số lượt đang giữ chỗ trên các đơn mở chưa có dòng voucher_redemptions.
     */
    public function activeHoldCount(int $voucherId, ?int $excludeOrderId = null): int
    {
        return (int) DB::table('orders as o')
            ->where('o.status', 'open')
            ->where('o.voucher_id', $voucherId)
            ->when($excludeOrderId !== null, fn ($q) => $q->where('o.id', '!=', $excludeOrderId))
            ->whereNotExists(function ($sub) use ($voucherId): void {
                $sub->selectRaw('1')
                    ->from('voucher_redemptions as vr')
                    ->whereColumn('vr.order_id', 'o.id')
                    ->where('vr.voucher_id', $voucherId);
            })
            ->count();
    }

    public function activeHoldCountForCustomer(int $voucherId, int $customerId, ?int $excludeOrderId = null): int
    {
        return (int) DB::table('orders as o')
            ->where('o.status', 'open')
            ->where('o.voucher_id', $voucherId)
            ->where('o.customer_id', $customerId)
            ->when($excludeOrderId !== null, fn ($q) => $q->where('o.id', '!=', $excludeOrderId))
            ->whereNotExists(function ($sub) use ($voucherId): void {
                $sub->selectRaw('1')
                    ->from('voucher_redemptions as vr')
                    ->whereColumn('vr.order_id', 'o.id')
                    ->where('vr.voucher_id', $voucherId);
            })
            ->count();
    }

    private function customerWithinLimitAfterRestore(object $voucher, int $customerId, ?int $excludeOrderId): bool
    {
        $redeemed = (int) DB::table('voucher_redemptions')
            ->where('voucher_id', $voucher->id)
            ->where('customer_id', $customerId)
            ->count();
        $restored = $this->restoredCountForCustomer((int) $voucher->id, $customerId);
        $held = $this->activeHoldCountForCustomer((int) $voucher->id, $customerId, $excludeOrderId);

        return (max(0, $redeemed - $restored) + $held) < (int) $voucher->per_customer_limit;
    }

    private function restoredCountForCustomer(int $voucherId, int $customerId): int
    {
        $restoredOrderIds = DB::table('orders')
            ->where('customer_id', $customerId)
            ->where('voucher_id', $voucherId)
            ->pluck('id');

        if ($restoredOrderIds->isEmpty()) {
            return 0;
        }

        return (int) DB::table('audit_logs')
            ->where('action', 'e04.voucher.restored')
            ->where('subject_type', 'order')
            ->whereIntegerInRaw('subject_id', $restoredOrderIds->all())
            ->count();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeRuleInput(array $data, ?object $existing = null): array
    {
        $name = trim((string) ($data['name'] ?? ($existing->name ?? '')));
        abort_if($name === '', 422, 'Vui lòng nhập tên chương trình voucher.');

        $type = (string) ($data['type'] ?? ($existing->type ?? ''));
        abort_unless(array_key_exists($type, self::TYPES), 422, 'Loại voucher không hợp lệ (percent hoặc fixed).');

        $value = (int) ($data['value'] ?? ($existing->value ?? 0));
        if ($type === 'percent') {
            abort_if($value < 1 || $value > 100, 422, 'Giá trị giảm phần trăm phải từ 1 đến 100%.');
        } else {
            abort_if($value < 1, 422, 'Giá trị giảm cố định phải lớn hơn 0 VND.');
        }

        $rawMaxDiscount = array_key_exists('max_discount', $data)
            ? $data['max_discount']
            : ($existing?->max_discount);
        $maxDiscount = ($type === 'percent' && $rawMaxDiscount !== null && $rawMaxDiscount !== '')
            ? (int) $rawMaxDiscount
            : null;
        abort_if($maxDiscount !== null && $maxDiscount < 1, 422, 'Mức giảm tối đa phải lớn hơn 0 VND.');

        $minOrder = array_key_exists('min_order', $data)
            ? (int) ($data['min_order'] ?? 0)
            : (int) ($existing->min_order ?? 0);
        abort_if($minOrder < 0, 422, 'Giá trị đơn tối thiểu không được âm.');

        $rawUsageLimit = array_key_exists('usage_limit', $data)
            ? $data['usage_limit']
            : ($existing?->usage_limit);
        $usageLimit = ($rawUsageLimit !== null && $rawUsageLimit !== '') ? (int) $rawUsageLimit : null;
        abort_if($usageLimit !== null && $usageLimit < 1, 422, 'Tổng lượt sử dụng phải lớn hơn hoặc bằng 1.');

        $perCustomerLimit = array_key_exists('per_customer_limit', $data)
            ? (int) ($data['per_customer_limit'] ?? 1)
            : (int) ($existing->per_customer_limit ?? 1);
        abort_if($perCustomerLimit < 1, 422, 'Số lượt trên mỗi khách phải lớn hơn hoặc bằng 1.');

        $startsAt = array_key_exists('starts_at', $data)
            ? $this->parseDateTime($data['starts_at'] !== null ? (string) $data['starts_at'] : null, false)
            : ($existing && $existing->starts_at ? CarbonImmutable::parse($existing->starts_at, self::TZ) : null);

        $expiresAt = array_key_exists('expires_at', $data)
            ? $this->parseDateTime($data['expires_at'] !== null ? (string) $data['expires_at'] : null, true)
            : ($existing && $existing->expires_at ? CarbonImmutable::parse($existing->expires_at, self::TZ) : null);

        if ($startsAt !== null && $expiresAt !== null && $expiresAt->lt($startsAt)) {
            abort(422, 'Thời điểm hết hạn phải lớn hơn hoặc bằng thời điểm bắt đầu.');
        }

        $rawCustomerId = array_key_exists('assigned_customer_id', $data)
            ? $data['assigned_customer_id']
            : ($existing?->assigned_customer_id);
        $assignedCustomerId = ($rawCustomerId !== null && $rawCustomerId !== '') ? (int) $rawCustomerId : null;

        $rawSegmentId = array_key_exists('assigned_segment_id', $data)
            ? $data['assigned_segment_id']
            : ($existing?->assigned_segment_id);
        $assignedSegmentId = ($rawSegmentId !== null && $rawSegmentId !== '') ? (int) $rawSegmentId : null;

        $restoreOnCancel = array_key_exists('restore_on_cancel', $data)
            ? (bool) $data['restore_on_cancel']
            : (bool) ($existing->restore_on_cancel ?? false);

        $active = array_key_exists('active', $data)
            ? (bool) $data['active']
            : (bool) ($existing->active ?? true);

        return [
            'name' => $name,
            'type' => $type,
            'value' => $value,
            'max_discount' => $maxDiscount,
            'min_order' => $minOrder,
            'usage_limit' => $usageLimit,
            'per_customer_limit' => $perCustomerLimit,
            'starts_at' => $startsAt?->format('Y-m-d H:i:s'),
            'expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
            'assigned_customer_id' => $assignedCustomerId,
            'assigned_segment_id' => $assignedSegmentId,
            'restore_on_cancel' => $restoreOnCancel,
            'active' => $active,
        ];
    }

    private function parseDateTime(?string $input, bool $endOfDayIfDateOnly): ?CarbonImmutable
    {
        if ($input === null || trim($input) === '') {
            return null;
        }
        $trimmed = trim($input);
        $parsed = CarbonImmutable::parse($trimmed, self::TZ);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            $parsed = $endOfDayIfDateOnly ? $parsed->endOfDay() : $parsed->startOfDay();
        }

        return $parsed->timezone(config('app.timezone', self::TZ));
    }

    private function assertValidTarget(?int $customerId, ?int $segmentId): void
    {
        if ($customerId !== null) {
            $customer = DB::table('customers')->find($customerId);
            abort_unless($customer !== null, 422, 'Khách hàng được gán không tồn tại.');
            abort_if($customer->merged_into_id !== null, 422, 'Không thể gán voucher cho hồ sơ khách hàng đã được gộp.');
            abort_if($customer->deletion_requested_at !== null, 422, 'Khách hàng đang chờ xóa tài khoản.');
        }

        if ($segmentId !== null) {
            abort_unless(
                DB::table('crm_segments')->where('id', $segmentId)->exists(),
                422,
                'Nhóm khách hàng được gán không tồn tại.'
            );
        }
    }

    private function generateUniqueCode(string $prefix, int $randomLength): string
    {
        do {
            $code = ($prefix !== '' ? $prefix.'-' : '').$this->randomToken($randomLength);
        } while (DB::table('marketing_vouchers')->where('code', $code)->exists());

        return $code;
    }

    /**
     * @return list<string>
     */
    private function generateUniqueBatchCodes(string $prefix, int $quantity, int $randomLength): array
    {
        $pool = [];
        while (count($pool) < $quantity) {
            $need = ($quantity - count($pool)) + 5;
            $candidates = [];
            for ($i = 0; $i < $need; $i++) {
                $candidate = $prefix.'-'.$this->randomToken($randomLength);
                if (! isset($pool[$candidate])) {
                    $candidates[] = $candidate;
                }
            }
            if ($candidates === []) {
                continue;
            }
            $taken = DB::table('marketing_vouchers')->whereIn('code', $candidates)->pluck('code')->all();
            $takenLookup = array_flip($taken);
            foreach ($candidates as $candidate) {
                if (! isset($takenLookup[$candidate])) {
                    $pool[$candidate] = true;
                    if (count($pool) >= $quantity) {
                        break;
                    }
                }
            }
        }

        return array_keys($pool);
    }

    private function randomToken(int $length): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        $token = '';
        for ($i = 0; $i < $length; $i++) {
            $token .= self::CODE_ALPHABET[random_int(0, $max)];
        }

        return $token;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function flattenVoucher(object $voucher): array
    {
        return [
            'name' => (string) $voucher->name,
            'type' => (string) $voucher->type,
            'value' => (int) $voucher->value,
            'max_discount' => $voucher->max_discount !== null ? (int) $voucher->max_discount : null,
            'min_order' => (int) $voucher->min_order,
            'usage_limit' => $voucher->usage_limit !== null ? (int) $voucher->usage_limit : null,
            'per_customer_limit' => (int) $voucher->per_customer_limit,
            'starts_at' => $voucher->starts_at !== null ? (string) $voucher->starts_at : null,
            'expires_at' => $voucher->expires_at !== null ? (string) $voucher->expires_at : null,
            'assigned_customer_id' => $voucher->assigned_customer_id !== null ? (int) $voucher->assigned_customer_id : null,
            'assigned_segment_id' => $voucher->assigned_segment_id !== null ? (int) $voucher->assigned_segment_id : null,
            'restore_on_cancel' => (int) (bool) $voucher->restore_on_cancel,
            'active' => (int) (bool) $voucher->active,
        ];
    }
}
