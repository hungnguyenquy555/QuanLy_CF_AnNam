<?php

namespace App\Domains\Crm\Services\E02_Loyalty;

use App\Domains\Shared\AuditService;
use App\Support\OrderLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E02.02–E02.05 — Hạng thành viên (membership_tiers), điều kiện lên/duy trì hạng, quyền lợi và xét lại hạng.
 */
final class TierService
{
    /**
     * Loại giao dịch tính là "điểm tích lũy trong kỳ" khi xét hạng (điểm mua hàng trừ phần thu hồi).
     */
    private const QUALIFYING_KINDS = ['earn', 'refund', 'reverse'];

    /**
     * @return Collection<int, object>
     */
    public function all(): Collection
    {
        $counts = DB::table('customer_loyalty')->select('tier', DB::raw('COUNT(*) as members'))->groupBy('tier')->pluck('members', 'tier');

        return DB::table('membership_tiers')->orderBy('sort_order')->orderBy('id')->get()->map(function (object $tier) use ($counts): object {
            $tier->benefits_list = $this->decodeBenefits($tier->benefits);
            $tier->members = (int) ($counts[$tier->code] ?? 0);

            return $tier;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, object $actor): object
    {
        abort_if(DB::table('membership_tiers')->where('code', $data['code'])->exists(), 422, 'Mã hạng đã tồn tại.');
        $row = $this->row($data);
        $id = (int) DB::table('membership_tiers')->insertGetId($row + ['code' => $data['code'], 'created_at' => now(), 'updated_at' => now()]);
        AuditService::record('loyalty.tier.created', 'membership_tier', $id, [], null, $row + ['code' => $data['code']], actorId: (int) $actor->id);

        return DB::table('membership_tiers')->find($id);
    }

    /**
     * Mã hạng không đổi sau khi tạo vì customer_loyalty.tier tham chiếu theo mã.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, object $actor): object
    {
        $tier = DB::table('membership_tiers')->find($id);
        abort_unless($tier !== null, 404, 'Không tìm thấy hạng thành viên.');
        $row = $this->row($data);
        DB::table('membership_tiers')->where('id', $id)->update($row + ['updated_at' => now()]);
        AuditService::record('loyalty.tier.updated', 'membership_tier', $id, AuditService::diff($tier, $row), (array) $tier, $row, actorId: (int) $actor->id);

        return DB::table('membership_tiers')->find($id);
    }

    public function toggle(int $id, object $actor): object
    {
        $tier = DB::table('membership_tiers')->find($id);
        abort_unless($tier !== null, 404, 'Không tìm thấy hạng thành viên.');
        DB::table('membership_tiers')->where('id', $id)->update(['active' => ! $tier->active, 'updated_at' => now()]);
        AuditService::record($tier->active ? 'loyalty.tier.deactivated' : 'loyalty.tier.activated', 'membership_tier', $id, [], actorId: (int) $actor->id);

        return DB::table('membership_tiers')->find($id);
    }

    /**
     * E02.03 / E02.04 — Xét hạng theo điểm tích lũy và chi tiêu trong kỳ xét (N tháng gần nhất).
     * Hạng đạt được là hạng có thứ tự cao nhất mà khách đạt CẢ ngưỡng điểm và ngưỡng chi tiêu (ngưỡng 0 = không xét).
     * Khi $allowDowngrade = false chỉ nâng hạng (lên hạng); true thì hạ hạng khi không còn đạt (duy trì hạng).
     *
     * @return array{reviewed: int, upgraded: int, downgraded: int, unchanged: int}
     */
    public function review(int $periodMonths, bool $allowDowngrade, object $actor): array
    {
        $tiers = DB::table('membership_tiers')->where('active', true)->orderBy('sort_order')->orderBy('id')->get();
        abort_if($tiers->isEmpty(), 409, 'Chưa có hạng thành viên nào đang áp dụng.');
        $rank = $tiers->pluck('sort_order', 'code')->map(fn ($order): int => (int) $order);
        $from = now()->subMonths($periodMonths);
        $totals = ['reviewed' => 0, 'upgraded' => 0, 'downgraded' => 0, 'unchanged' => 0];

        foreach (DB::table('customer_loyalty')->orderBy('customer_id')->get() as $account) {
            $customerId = (int) $account->customer_id;
            $metrics = $this->periodMetrics($customerId, $from);
            $target = $this->qualifyingTier($tiers, $metrics['points'], $metrics['spend']);
            $currentRank = $rank[$account->tier] ?? null;
            $targetRank = (int) $target->sort_order;
            $totals['reviewed']++;

            $isUpgrade = $currentRank === null || $targetRank > $currentRank;
            $isDowngrade = $currentRank !== null && $targetRank < $currentRank;
            if ($account->tier === $target->code || ($isDowngrade && ! $allowDowngrade) || (! $isUpgrade && ! $isDowngrade)) {
                $totals['unchanged']++;

                continue;
            }

            DB::transaction(function () use ($customerId, $account, $target, $metrics, $periodMonths, $actor): void {
                DB::table('customer_loyalty')->where('customer_id', $customerId)->lockForUpdate()->first();
                DB::table('customer_loyalty')->where('customer_id', $customerId)->update(['tier' => $target->code, 'updated_at' => now()]);
                AuditService::record('loyalty.tier.changed', 'customer', $customerId, [
                    'period_months' => $periodMonths,
                    'period_points' => $metrics['points'],
                    'period_spend' => $metrics['spend'],
                ], ['tier' => $account->tier], ['tier' => $target->code], actorId: (int) $actor->id);
            }, 3);
            $totals[$isUpgrade ? 'upgraded' : 'downgraded']++;
        }

        return $totals;
    }

    /**
     * Điểm (mua hàng, đã trừ thu hồi) và chi tiêu thực trả của khách từ $from tới nay.
     *
     * @return array{points: int, spend: int}
     */
    public function periodMetrics(int $customerId, \DateTimeInterface $from): array
    {
        $points = (int) DB::table('loyalty_transactions')->where('customer_id', $customerId)
            ->whereIn('kind', self::QUALIFYING_KINDS)->where('created_at', '>=', $from)->sum('points');
        $spend = 0;
        $orders = DB::table('orders')->where('customer_id', $customerId)->where('status', 'completed')
            ->where('completed_at', '>=', $from)->get();
        foreach ($orders as $order) {
            $summary = OrderLedger::summary($order);
            $spend += max(0, $summary['net_paid'] + $summary['deposit']);
        }

        return ['points' => max(0, $points), 'spend' => $spend];
    }

    /**
     * @param  Collection<int, object>  $tiers  hạng đang áp dụng, sắp theo thứ tự tăng dần
     */
    public function qualifyingTier(Collection $tiers, int $points, int $spend): object
    {
        $result = $tiers->first();
        foreach ($tiers as $tier) {
            if ($points >= (int) $tier->min_points && $spend >= (int) $tier->min_spend) {
                $result = $tier;
            }
        }

        return $result;
    }

    public function tierName(?string $code): string
    {
        if ($code === null) {
            return 'Chưa xếp hạng';
        }

        return (string) (DB::table('membership_tiers')->where('code', $code)->value('name') ?? $code);
    }

    /**
     * @return list<array{title: string, condition: string, limit: int|null}>
     */
    public function decodeBenefits(?string $json): array
    {
        $decoded = $json ? json_decode($json, true) : [];

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function row(array $data): array
    {
        $benefits = [];
        foreach ($data['benefits'] ?? [] as $benefit) {
            if (trim((string) ($benefit['title'] ?? '')) === '') {
                continue;
            }
            $benefits[] = [
                'title' => trim((string) $benefit['title']),
                'condition' => trim((string) ($benefit['condition'] ?? '')),
                'limit' => isset($benefit['limit']) && $benefit['limit'] !== null && $benefit['limit'] !== '' ? (int) $benefit['limit'] : null,
            ];
        }

        return [
            'name' => $data['name'],
            'sort_order' => (int) $data['sort_order'],
            'min_points' => (int) ($data['min_points'] ?? 0),
            'min_spend' => (int) ($data['min_spend'] ?? 0),
            'discount_percent' => (int) ($data['discount_percent'] ?? 0),
            'benefits' => json_encode($benefits, JSON_UNESCAPED_UNICODE),
            'active' => (bool) ($data['active'] ?? true),
        ];
    }
}
