<?php

namespace App\Domains\Crm\Services\E04_Voucher;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E04.15–E04.17 — Danh sách voucher, chi tiết sử dụng, thống kê tỷ lệ sử dụng
 * (tính chính xác bằng basis points / số nguyên, tuyệt đối không float) và
 * danh sách voucher chưa sử dụng / sắp hết hạn để thu hồi nhanh.
 */
final class VoucherStatsService
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    /**
     * Danh sách voucher với số lượt đã dùng, đang giữ chỗ, còn lại và trạng thái.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function listVouchers(array $filters = []): Collection
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $type = (string) ($filters['type'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $assigned = (string) ($filters['assigned'] ?? '');

        $rows = DB::table('marketing_vouchers as v')
            ->leftJoin('customers as c', 'c.id', '=', 'v.assigned_customer_id')
            ->leftJoin('crm_segments as s', 's.id', '=', 'v.assigned_segment_id')
            ->when($q !== '', function ($query) use ($q): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
                $query->where(fn ($w) => $w->where('v.code', 'like', $like)->orWhere('v.name', 'like', $like));
            })
            ->when(in_array($type, ['percent', 'fixed'], true), fn ($query) => $query->where('v.type', $type))
            ->when($assigned === 'customer', fn ($query) => $query->whereNotNull('v.assigned_customer_id'))
            ->when($assigned === 'segment', fn ($query) => $query->whereNotNull('v.assigned_segment_id'))
            ->when($assigned === 'public', fn ($query) => $query->whereNull('v.assigned_customer_id')->whereNull('v.assigned_segment_id'))
            ->orderByDesc('v.id')
            ->limit(200)
            ->select('v.*', 'c.name as assigned_customer_name', 'c.code as assigned_customer_code', 's.name as assigned_segment_name')
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $ids = $rows->pluck('id')->all();
        $redemptionAgg = $this->redemptionAggregates($ids);
        $holdCounts = $this->holdCounts($ids);
        $now = CarbonImmutable::now(self::TZ);

        $mapped = $rows->map(function (object $row) use ($redemptionAgg, $holdCounts, $now): object {
            $agg = $redemptionAgg[(int) $row->id] ?? ['count' => 0, 'discount_sum' => 0];
            $held = $holdCounts[(int) $row->id] ?? 0;
            $redeemed = $agg['count'];
            $limit = $row->usage_limit !== null ? (int) $row->usage_limit : null;
            $remaining = $limit !== null ? max(0, $limit - $redeemed - $held) : null;

            $bps = ($limit !== null && $limit > 0) ? intdiv($redeemed * 10000, $limit) : null;
            $computedStatus = $this->resolveStatus($row, $redeemed, $held, $now);

            $row->redeemed_count = $redeemed;
            $row->held_count = $held;
            $row->remaining_count = $remaining;
            $row->total_discount_amount = $agg['discount_sum'];
            $row->usage_rate_bps = $bps;
            $row->usage_rate_label = self::formatBasisPoints($bps);
            $row->status_code = $computedStatus['code'];
            $row->status_label = $computedStatus['label'];
            $row->status_badge = $computedStatus['badge'];

            return $row;
        });

        if ($status !== '') {
            $mapped = $mapped->filter(fn (object $row): bool => $row->status_code === $status)->values();
        }

        return $mapped;
    }

    /**
     * Chi tiết 1 voucher: thông tin quy tắc, lượt giữ chỗ đang mở, lịch sử redemption và nhật ký audit.
     *
     * @return array<string, mixed>
     */
    public function findDetail(int $id): array
    {
        $voucher = DB::table('marketing_vouchers as v')
            ->leftJoin('customers as c', 'c.id', '=', 'v.assigned_customer_id')
            ->leftJoin('crm_segments as s', 's.id', '=', 'v.assigned_segment_id')
            ->leftJoin('users as u', 'u.id', '=', 'v.created_by')
            ->where('v.id', $id)
            ->select(
                'v.*',
                'c.name as assigned_customer_name',
                'c.code as assigned_customer_code',
                's.name as assigned_segment_name',
                'u.name as creator_name'
            )
            ->first();

        abort_unless($voucher !== null, 404, 'Không tìm thấy voucher.');

        $redemptions = $this->redemptionHistory(['voucher_id' => $id], 200);
        $activeHolds = DB::table('orders as o')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('o.status', 'open')
            ->where('o.voucher_id', $id)
            ->whereNotExists(function ($sub) use ($id): void {
                $sub->selectRaw('1')
                    ->from('voucher_redemptions as vr')
                    ->whereColumn('vr.order_id', 'o.id')
                    ->where('vr.voucher_id', $id);
            })
            ->orderByDesc('o.id')
            ->select('o.id as order_id', 'o.order_code', 'o.voucher_discount', 'o.created_at', 'c.id as customer_id', 'c.name as customer_name', 'c.code as customer_code')
            ->get();

        $redeemedCount = $redemptions->count();
        $heldCount = $activeHolds->count();
        $limit = $voucher->usage_limit !== null ? (int) $voucher->usage_limit : null;
        $remaining = $limit !== null ? max(0, $limit - $redeemedCount - $heldCount) : null;
        $bps = ($limit !== null && $limit > 0) ? intdiv($redeemedCount * 10000, $limit) : null;
        $status = $this->resolveStatus($voucher, $redeemedCount, $heldCount, CarbonImmutable::now(self::TZ));

        $voucher->redeemed_count = $redeemedCount;
        $voucher->held_count = $heldCount;
        $voucher->remaining_count = $remaining;
        $voucher->total_discount_amount = (int) $redemptions->sum('discount_amount');
        $voucher->usage_rate_bps = $bps;
        $voucher->usage_rate_label = self::formatBasisPoints($bps);
        $voucher->status_code = $status['code'];
        $voucher->status_label = $status['label'];
        $voucher->status_badge = $status['badge'];

        $audits = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.subject_type', 'marketing_voucher')
            ->where('a.subject_id', $id)
            ->orderByDesc('a.id')
            ->limit(30)
            ->select('a.*', 'u.name as actor_name')
            ->get();

        return [
            'voucher' => $voucher,
            'redemptions' => $redemptions,
            'active_holds' => $activeHolds,
            'audits' => $audits,
        ];
    }

    /**
     * E04.15 — Lịch sử sử dụng voucher (lọc theo mã, khách hàng, đơn hàng, khoảng thời gian).
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function redemptionHistory(array $filters = [], int $limit = 100): Collection
    {
        $code = strtoupper(trim((string) ($filters['code'] ?? '')));
        $voucherId = isset($filters['voucher_id']) && $filters['voucher_id'] !== '' ? (int) $filters['voucher_id'] : null;
        $customerId = isset($filters['customer_id']) && $filters['customer_id'] !== '' ? (int) $filters['customer_id'] : null;
        $customerQ = trim((string) ($filters['customer_q'] ?? ''));
        $orderId = isset($filters['order_id']) && $filters['order_id'] !== '' ? (int) $filters['order_id'] : null;
        $from = ! empty($filters['from']) ? $filters['from'].' 00:00:00' : null;
        $to = ! empty($filters['to']) ? $filters['to'].' 23:59:59' : null;

        $rows = DB::table('voucher_redemptions as r')
            ->join('marketing_vouchers as v', 'v.id', '=', 'r.voucher_id')
            ->join('orders as o', 'o.id', '=', 'r.order_id')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->when($code !== '', fn ($q) => $q->where('v.code', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $code).'%'))
            ->when($voucherId !== null, fn ($q) => $q->where('r.voucher_id', $voucherId))
            ->when($customerId !== null, fn ($q) => $q->where('r.customer_id', $customerId))
            ->when($customerQ !== '', function ($q) use ($customerQ): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $customerQ).'%';
                $q->where(fn ($w) => $w->where('c.name', 'like', $like)->orWhere('c.code', 'like', $like)->orWhere('c.phone', 'like', $like));
            })
            ->when($orderId !== null, fn ($q) => $q->where('r.order_id', $orderId))
            ->when($from !== null, fn ($q) => $q->where('r.created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('r.created_at', '<=', $to))
            ->orderByDesc('r.id')
            ->limit($limit)
            ->select(
                'r.*',
                'v.code as voucher_code',
                'v.name as voucher_name',
                'v.restore_on_cancel',
                'o.order_code',
                'o.status as order_status',
                'c.name as customer_name',
                'c.code as customer_code'
            )
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $orderIds = $rows->pluck('order_id')->unique()->all();
        $restoreLogs = DB::table('audit_logs')
            ->where('subject_type', 'order')
            ->whereIntegerInRaw('subject_id', $orderIds)
            ->whereIn('action', ['e04.voucher.restored', 'e04.voucher.cancel_not_restored'])
            ->pluck('action', 'subject_id');

        return $rows->map(function (object $row) use ($restoreLogs): object {
            $logAction = $restoreLogs[$row->order_id] ?? null;
            $row->restored = $logAction === 'e04.voucher.restored';
            $row->redemption_status_label = match (true) {
                $logAction === 'e04.voucher.restored' => 'Đã hoàn hủy (khôi phục lượt)',
                $logAction === 'e04.voucher.cancel_not_restored' => 'Đơn hủy/hoàn (không khôi phục)',
                $row->order_status === 'cancelled' => 'Đơn đã hủy',
                default => 'Đã sử dụng',
            };

            return $row;
        });
    }

    /**
     * E04.16 — Thống kê tỷ lệ sử dụng voucher (dùng basis points intdiv, không float).
     *
     * @return array<string, mixed>
     */
    public function summary(string $from, string $to): array
    {
        $start = $from.' 00:00:00';
        $end = $to.' 23:59:59';
        $nowStr = CarbonImmutable::now(self::TZ)->format('Y-m-d H:i:s');

        $totalVouchers = (int) DB::table('marketing_vouchers')->count();
        $revokedVouchers = (int) DB::table('marketing_vouchers')->where('active', false)->count();
        $expiredVouchers = (int) DB::table('marketing_vouchers')
            ->where('active', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $nowStr)
            ->count();
        $activeVouchers = (int) DB::table('marketing_vouchers')
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $nowStr))
            ->count();

        $periodAgg = DB::table('voucher_redemptions')
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(discount_amount), 0) as discount_sum')
            ->first();

        $allTimeRedeemed = (int) DB::table('voucher_redemptions')->count();
        $activeHeld = (int) DB::table('orders as o')
            ->where('o.status', 'open')
            ->whereNotNull('o.voucher_id')
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('voucher_redemptions as vr')
                    ->whereColumn('vr.order_id', 'o.id')
                    ->whereColumn('vr.voucher_id', 'o.voucher_id');
            })
            ->count();

        $limitedVouchers = DB::table('marketing_vouchers')
            ->whereNotNull('usage_limit')
            ->where('usage_limit', '>', 0)
            ->get(['id', 'usage_limit']);

        $limitedSlots = (int) $limitedVouchers->sum('usage_limit');
        $limitedIds = $limitedVouchers->pluck('id')->all();
        $limitedRedeemed = $limitedIds === []
            ? 0
            : (int) DB::table('voucher_redemptions')->whereIntegerInRaw('voucher_id', $limitedIds)->count();

        $overallRateBps = $limitedSlots > 0 ? intdiv($limitedRedeemed * 10000, $limitedSlots) : null;

        $breakdown = $this->listVouchers([])->sortByDesc('redeemed_count')->values();

        return [
            'from' => $from,
            'to' => $to,
            'total_vouchers' => $totalVouchers,
            'active_vouchers' => $activeVouchers,
            'revoked_vouchers' => $revokedVouchers,
            'expired_vouchers' => $expiredVouchers,
            'period_redeemed_count' => (int) ($periodAgg->cnt ?? 0),
            'period_discount_amount' => (int) ($periodAgg->discount_sum ?? 0),
            'all_time_redeemed_count' => $allTimeRedeemed,
            'active_held_count' => $activeHeld,
            'limited_vouchers_count' => $limitedVouchers->count(),
            'limited_issued_slots' => $limitedSlots,
            'limited_redeemed_count' => $limitedRedeemed,
            'usage_rate_bps' => $overallRateBps,
            'usage_rate_label' => self::formatBasisPoints($overallRateBps),
            'breakdown' => $breakdown,
        ];
    }

    /**
     * E04.17 — Danh sách voucher chưa sử dụng / sắp hết hạn để thu hồi nhanh.
     *
     * @return Collection<int, object>
     */
    public function unusedAndExpiring(int $expiringDays = 7, string $mode = 'all', ?string $q = null): Collection
    {
        $now = CarbonImmutable::now(self::TZ);
        $until = $now->addDays(max(1, $expiringDays));
        $nowStr = $now->format('Y-m-d H:i:s');
        $untilStr = $until->format('Y-m-d H:i:s');
        $search = trim((string) ($q ?? ''));

        $rows = DB::table('marketing_vouchers as v')
            ->leftJoin('customers as c', 'c.id', '=', 'v.assigned_customer_id')
            ->where('v.active', true)
            ->where(fn ($query) => $query->whereNull('v.expires_at')->orWhere('v.expires_at', '>=', $nowStr))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $query->where(fn ($w) => $w->where('v.code', 'like', $like)->orWhere('v.name', 'like', $like));
            })
            ->when($mode === 'expiring', fn ($query) => $query->whereNotNull('v.expires_at')->where('v.expires_at', '<=', $untilStr))
            ->when($mode === 'unused', fn ($query) => $query->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')->from('voucher_redemptions as vr')->whereColumn('vr.voucher_id', 'v.id');
            }))
            ->when($mode === 'all', fn ($query) => $query->where(function ($w) use ($untilStr): void {
                $w->whereNotExists(function ($sub): void {
                    $sub->selectRaw('1')->from('voucher_redemptions as vr')->whereColumn('vr.voucher_id', 'v.id');
                })->orWhere(fn ($e) => $e->whereNotNull('v.expires_at')->where('v.expires_at', '<=', $untilStr));
            }))
            ->orderByRaw('CASE WHEN v.expires_at IS NULL THEN 1 ELSE 0 END, v.expires_at ASC, v.id DESC')
            ->limit(200)
            ->select('v.*', 'c.name as assigned_customer_name')
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $ids = $rows->pluck('id')->all();
        $redemptions = $this->redemptionAggregates($ids);
        $holds = $this->holdCounts($ids);

        return $rows->map(function (object $row) use ($redemptions, $holds, $until): object {
            $redeemed = $redemptions[(int) $row->id]['count'] ?? 0;
            $held = $holds[(int) $row->id] ?? 0;
            $row->redeemed_count = $redeemed;
            $row->held_count = $held;
            $row->is_unused = $redeemed === 0 && $held === 0;
            $row->is_expiring_soon = $row->expires_at !== null && CarbonImmutable::parse((string) $row->expires_at, self::TZ)->lte($until);

            return $row;
        });
    }

    public static function formatBasisPoints(?int $bps): string
    {
        if ($bps === null) {
            return 'Chưa có dữ liệu';
        }

        return intdiv($bps, 100).'.'.str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT).'%';
    }

    /**
     * @param  list<int>  $voucherIds
     * @return array<int, array{count: int, discount_sum: int}>
     */
    private function redemptionAggregates(array $voucherIds): array
    {
        if ($voucherIds === []) {
            return [];
        }

        $rows = DB::table('voucher_redemptions')
            ->whereIntegerInRaw('voucher_id', $voucherIds)
            ->groupBy('voucher_id')
            ->selectRaw('voucher_id, COUNT(*) as cnt, COALESCE(SUM(discount_amount), 0) as discount_sum')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->voucher_id] = [
                'count' => (int) $row->cnt,
                'discount_sum' => (int) $row->discount_sum,
            ];
        }

        return $out;
    }

    /**
     * @param  list<int>  $voucherIds
     * @return array<int, int>
     */
    private function holdCounts(array $voucherIds): array
    {
        if ($voucherIds === []) {
            return [];
        }

        return DB::table('orders as o')
            ->where('o.status', 'open')
            ->whereIntegerInRaw('o.voucher_id', $voucherIds)
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('voucher_redemptions as vr')
                    ->whereColumn('vr.order_id', 'o.id')
                    ->whereColumn('vr.voucher_id', 'o.voucher_id');
            })
            ->groupBy('o.voucher_id')
            ->selectRaw('o.voucher_id, COUNT(*) as cnt')
            ->pluck('cnt', 'voucher_id')
            ->map(fn ($cnt): int => (int) $cnt)
            ->all();
    }

    /**
     * @return array{code: string, label: string, badge: string}
     */
    private function resolveStatus(object $voucher, int $redeemed, int $held, CarbonImmutable $now): array
    {
        if (! $voucher->active) {
            return ['code' => 'revoked', 'label' => 'Đã thu hồi', 'badge' => 'bg-secondary-subtle text-secondary-emphasis'];
        }
        if ($voucher->expires_at !== null && CarbonImmutable::parse((string) $voucher->expires_at, self::TZ)->lt($now)) {
            return ['code' => 'expired', 'label' => 'Hết hạn', 'badge' => 'bg-danger-subtle text-danger-emphasis'];
        }
        if ($voucher->starts_at !== null && CarbonImmutable::parse((string) $voucher->starts_at, self::TZ)->gt($now)) {
            return ['code' => 'scheduled', 'label' => 'Chưa bắt đầu', 'badge' => 'bg-info-subtle text-info-emphasis'];
        }
        if ($voucher->usage_limit !== null && ($redeemed + $held) >= (int) $voucher->usage_limit) {
            return ['code' => 'exhausted', 'label' => 'Hết lượt', 'badge' => 'bg-warning-subtle text-warning-emphasis'];
        }

        return ['code' => 'active', 'label' => 'Đang hiệu lực', 'badge' => 'bg-success-subtle text-success-emphasis'];
    }
}
