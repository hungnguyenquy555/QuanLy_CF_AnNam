<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E02.20 — Thống kê hiệu quả chương trình: điểm phát hành, đã dùng, hết hạn, thu hồi, khách quay lại.
 */
final class LoyaltyStatsService
{
    private const ISSUED_KINDS = ['earn', 'add', 'adjust', 'bonus_birthday', 'bonus_event'];

    /**
     * @return array<string, int|string|null>
     */
    public function summary(string $from, string $to): array
    {
        $start = $from.' 00:00:00';
        $end = $to.' 23:59:59';
        $base = fn () => DB::table('loyalty_transactions')->whereBetween('created_at', [$start, $end]);

        $issued = (int) $base()->whereIn('kind', self::ISSUED_KINDS)->where('points', '>', 0)->sum('points');
        $redeemed = -(int) $base()->where('kind', 'redeem')->sum('points') - (int) $base()->where('kind', 'release')->sum('points');
        $expired = -(int) $base()->where('kind', 'expire')->sum('points');
        $reversed = -(int) $base()->whereIn('kind', ['refund', 'reverse'])->sum('points')
            - (int) $base()->where('kind', 'adjust')->where('points', '<', 0)->sum('points');

        $buyers = DB::table('orders')->where('status', 'completed')->whereNotNull('customer_id')
            ->whereBetween('completed_at', [$start, $end])
            ->select('customer_id', DB::raw('COUNT(*) as orders'))->groupBy('customer_id')->get();
        $returning = $buyers->filter(fn (object $row): bool => (int) $row->orders >= 2)->count();

        return [
            'from' => $from,
            'to' => $to,
            'issued' => $issued,
            'redeemed' => max(0, $redeemed),
            'expired' => $expired,
            'reversed' => $reversed,
            'members' => (int) DB::table('customer_loyalty')->count(),
            'outstanding_points' => (int) DB::table('customer_loyalty')->sum('points'),
            'buying_members' => $buyers->count(),
            'returning_members' => $returning,
            'returning_rate_percent' => $buyers->count() > 0 ? intdiv($returning * 100, $buyers->count()) : null,
        ];
    }

    /**
     * @return Collection<int, object>
     */
    public function members(?string $search, int $limit = 100): Collection
    {
        return DB::table('customers as c')
            ->leftJoin('customer_loyalty as l', 'l.customer_id', '=', 'c.id')
            ->whereNull('c.merged_into_id')
            ->when($search !== null && $search !== '', function ($query) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $query->where(fn ($q) => $q->where('c.name', 'like', $like)->orWhere('c.phone', 'like', $like)->orWhere('c.code', 'like', $like));
            })
            ->orderByDesc('l.points')->orderBy('c.id')
            ->limit($limit)
            ->get(['c.id', 'c.name', 'c.code', 'c.phone', 'l.points', 'l.lifetime_points', 'l.tier']);
    }
}
