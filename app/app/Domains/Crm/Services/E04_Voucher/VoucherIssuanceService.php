<?php

namespace App\Domains\Crm\Services\E04_Voucher;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * E04.11 — Phát hành voucher tự động theo trigger hợp lệ (first_order, birthday, segment).
 * Mỗi voucher phát hành tự động là mã cá nhân (assigned_customer_id) có mã deterministic
 * nên tuyệt đối chống phát trùng 2 lần cho cùng khách hàng và cùng trigger/kỳ.
 */
final class VoucherIssuanceService
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    public const TRIGGERS = [
        'first_order' => 'Đơn hàng đầu tiên / Khách mới',
        'birthday' => 'Ưu đãi sinh nhật',
        'segment' => 'Phát cho nhóm khách hàng',
    ];

    /**
     * Phát hành voucher tự động theo trigger, chống trùng theo khách + trigger + kỳ.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function autoIssue(array $data, int $actorId, string $requestKey): array
    {
        $trigger = (string) ($data['trigger'] ?? '');
        abort_unless(array_key_exists($trigger, self::TRIGGERS), 422, 'Trigger phát hành tự động không hợp lệ.');

        $type = (string) ($data['type'] ?? 'fixed');
        abort_unless(array_key_exists($type, VoucherService::TYPES), 422, 'Loại giảm giá không hợp lệ.');
        $value = (int) ($data['value'] ?? 0);
        if ($type === 'percent') {
            abort_if($value < 1 || $value > 100, 422, 'Giá trị giảm phần trăm phải từ 1 đến 100%.');
        } else {
            abort_if($value < 1, 422, 'Giá trị giảm cố định phải lớn hơn 0 VND.');
        }

        $maxDiscount = ($type === 'percent' && isset($data['max_discount']) && $data['max_discount'] !== '')
            ? (int) $data['max_discount']
            : null;
        abort_if($maxDiscount !== null && $maxDiscount < 1, 422, 'Mức giảm tối đa phải lớn hơn 0 VND.');

        $minOrder = (int) ($data['min_order'] ?? 0);
        abort_if($minOrder < 0, 422, 'Giá trị đơn tối thiểu không được âm.');

        $validDays = isset($data['valid_days']) && $data['valid_days'] !== '' ? (int) $data['valid_days'] : 30;
        abort_if($validDays < 1 || $validDays > 365, 422, 'Số ngày hiệu lực phải từ 1 đến 365 ngày.');

        $targetCustomerId = isset($data['customer_id']) && $data['customer_id'] !== '' ? (int) $data['customer_id'] : null;
        $segmentId = isset($data['segment_id']) && $data['segment_id'] !== '' ? (int) $data['segment_id'] : null;
        if ($trigger === 'segment') {
            abort_unless($segmentId !== null, 422, 'Trigger theo nhóm khách hàng yêu cầu chọn nhóm.');
        }

        $mode = (string) ($data['mode'] ?? 'day');
        abort_unless(in_array($mode, ['day', 'month'], true), 422, 'Chế độ sinh nhật phải là day hoặc month.');

        $date = isset($data['date']) && trim((string) $data['date']) !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', trim((string) $data['date']), self::TZ)
            : CarbonImmutable::now(self::TZ);

        $campaignTag = $this->sanitizeTag((string) ($data['campaign_tag'] ?? ''));
        $restoreOnCancel = ! empty($data['restore_on_cancel']);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $name = self::TRIGGERS[$trigger];
        }

        $payload = [
            'trigger' => $trigger,
            'name' => $name,
            'type' => $type,
            'value' => $value,
            'max_discount' => $maxDiscount,
            'min_order' => $minOrder,
            'valid_days' => $validDays,
            'customer_id' => $targetCustomerId,
            'segment_id' => $segmentId,
            'mode' => $mode,
            'date' => $date->toDateString(),
            'campaign_tag' => $campaignTag,
            'restore_on_cancel' => $restoreOnCancel,
        ];

        return IdempotencyService::run('e04.voucher.auto_issue', $requestKey, $payload, function () use ($payload, $date, $actorId): array {
            $resolution = $this->resolveCandidates($payload, $date);
            $candidates = $resolution['candidates'];
            $ineligible = $resolution['ineligible'];

            $startsAt = CarbonImmutable::now(self::TZ)->timezone(config('app.timezone', self::TZ));
            $expiresAt = $startsAt->addDays($payload['valid_days'])->endOfDay();

            $issued = 0;
            $skippedDuplicate = 0;
            $vouchers = [];
            $firstId = null;

            foreach ($candidates as $customerId) {
                $code = $this->deterministicCode($payload['trigger'], $customerId, $payload['segment_id'], $date, $payload['campaign_tag']);

                if (DB::table('marketing_vouchers')->where('code', $code)->exists()) {
                    $skippedDuplicate++;

                    continue;
                }

                $now = now();
                $id = (int) DB::table('marketing_vouchers')->insertGetId([
                    'code' => $code,
                    'name' => $payload['name'],
                    'type' => $payload['type'],
                    'value' => $payload['value'],
                    'max_discount' => $payload['max_discount'],
                    'min_order' => $payload['min_order'],
                    'usage_limit' => 1,
                    'per_customer_limit' => 1,
                    'starts_at' => $startsAt->format('Y-m-d H:i:s'),
                    'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                    'assigned_customer_id' => $customerId,
                    'assigned_segment_id' => null,
                    'restore_on_cancel' => $payload['restore_on_cancel'],
                    'active' => true,
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $firstId ??= $id;
                $issued++;
                $vouchers[] = ['id' => $id, 'code' => $code, 'customer_id' => $customerId];
            }

            AuditService::record('e04.voucher.auto_issued', 'marketing_voucher', $firstId ?? 0, [
                'trigger' => $payload['trigger'],
                'issued' => $issued,
                'skipped_duplicate' => $skippedDuplicate,
                'ineligible' => $ineligible,
                'segment_id' => $payload['segment_id'],
            ], actorId: $actorId);

            return [
                'resource_type' => 'marketing_voucher',
                'resource_id' => $firstId ?? 0,
                'trigger' => $payload['trigger'],
                'issued' => $issued,
                'skipped_duplicate' => $skippedDuplicate,
                'ineligible' => $ineligible,
                'vouchers' => $vouchers,
                'status_code' => $issued > 0 ? 201 : 200,
            ];
        }, $actorId);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{candidates: list<int>, ineligible: int}
     */
    private function resolveCandidates(array $payload, CarbonImmutable $date): array
    {
        $trigger = $payload['trigger'];
        $targetCustomerId = $payload['customer_id'];

        if ($targetCustomerId !== null) {
            $customer = DB::table('customers')->find($targetCustomerId);
            abort_unless($customer !== null, 404, 'Không tìm thấy khách hàng.');
            if ($customer->merged_into_id !== null || $customer->deletion_requested_at !== null) {
                return ['candidates' => [], 'ineligible' => 1];
            }
        }

        if ($trigger === 'first_order') {
            $orderCounts = DB::table('orders')
                ->where('status', 'completed')
                ->where('is_demo', false)
                ->whereNotNull('customer_id')
                ->groupBy('customer_id')
                ->selectRaw('customer_id, COUNT(*) as cnt')
                ->pluck('cnt', 'customer_id');

            if ($targetCustomerId !== null) {
                $cnt = (int) ($orderCounts[$targetCustomerId] ?? 0);

                return $cnt <= 1
                    ? ['candidates' => [$targetCustomerId], 'ineligible' => 0]
                    : ['candidates' => [], 'ineligible' => 1];
            }

            $customers = DB::table('customers')
                ->whereNull('merged_into_id')
                ->whereNull('deletion_requested_at')
                ->orderBy('id')
                ->limit(200)
                ->pluck('id');

            $eligible = [];
            $ineligible = 0;
            foreach ($customers as $cid) {
                if ((int) ($orderCounts[$cid] ?? 0) <= 1) {
                    $eligible[] = (int) $cid;
                } else {
                    $ineligible++;
                }
            }

            return ['candidates' => $eligible, 'ineligible' => $ineligible];
        }

        if ($trigger === 'birthday') {
            $query = DB::table('customers')
                ->whereNotNull('birthday')
                ->whereNull('merged_into_id')
                ->whereNull('deletion_requested_at');
            if ($targetCustomerId !== null) {
                $query->where('id', $targetCustomerId);
            }
            $rows = $query->orderBy('id')->limit(200)->get(['id', 'birthday']);
            $eligible = [];
            $ineligible = 0;
            foreach ($rows as $row) {
                $bday = CarbonImmutable::parse((string) $row->birthday);
                $matches = $payload['mode'] === 'month'
                    ? $bday->month === $date->month
                    : ($bday->month === $date->month && $bday->day === $date->day);
                if ($matches) {
                    $eligible[] = (int) $row->id;
                } else {
                    $ineligible++;
                }
            }
            if ($targetCustomerId !== null && $rows->isEmpty()) {
                $ineligible = 1;
            }

            return ['candidates' => $eligible, 'ineligible' => $ineligible];
        }

        $segmentId = (int) $payload['segment_id'];
        abort_unless(DB::table('crm_segments')->where('id', $segmentId)->exists(), 404, 'Không tìm thấy nhóm khách hàng.');

        $memberQuery = DB::table('crm_segment_members as m')
            ->join('customers as c', 'c.id', '=', 'm.customer_id')
            ->where('m.segment_id', $segmentId)
            ->whereNull('c.merged_into_id')
            ->whereNull('c.deletion_requested_at');

        if ($targetCustomerId !== null) {
            $memberQuery->where('c.id', $targetCustomerId);
        }

        $eligible = $memberQuery->orderBy('c.id')->limit(200)->pluck('c.id')->map(fn ($id): int => (int) $id)->all();
        $ineligible = ($targetCustomerId !== null && $eligible === []) ? 1 : 0;

        return ['candidates' => $eligible, 'ineligible' => $ineligible];
    }

    private function deterministicCode(string $trigger, int $customerId, ?int $segmentId, CarbonImmutable $date, string $tag): string
    {
        return match ($trigger) {
            'first_order' => $tag !== '' ? 'AUTO-FO-'.$tag.'-C'.$customerId : 'AUTO-FO-C'.$customerId,
            'birthday' => 'AUTO-BD-'.$date->year.'-C'.$customerId,
            'segment' => 'AUTO-S'.$segmentId.'-'.($tag !== '' ? $tag : $date->format('Ym')).'-C'.$customerId,
        };
    }

    private function sanitizeTag(string $raw): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');

        return substr($clean, 0, 8);
    }
}
