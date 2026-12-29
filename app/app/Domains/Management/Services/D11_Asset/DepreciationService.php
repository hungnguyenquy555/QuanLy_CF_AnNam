<?php

namespace App\Domains\Management\Services\D11_Asset;

use Carbon\CarbonImmutable;

/**
 * D11.16: Khấu hao quản trị theo đường thẳng, theo chính sách thời gian đã duyệt cho từng nhóm tài sản.
 *
 * - Giá trị khấu hao = nguyên giá − giá trị thu hồi ước tính (số nguyên VND, BR-02).
 * - Chia bằng bcmath; phần dư (vài đồng) cộng 1 ₫ vào các tháng đầu để tổng khấu hao khớp đúng giá trị khấu hao.
 * - Bắt đầu từ tháng đưa vào sử dụng (`in_service_on`); chưa ghi thì tính từ ngày mua.
 * - Tài sản có số tháng khấu hao riêng (`useful_life_months`) thì dùng số đó thay cho chính sách của nhóm.
 */
final class DepreciationService
{
    public const METHOD = 'straight_line';

    public const METHOD_LABEL = 'Đường thẳng (chia đều theo tháng)';

    /**
     * Thời gian khấu hao (tháng) theo nhóm tài sản — chính sách mặc định V1 đã duyệt.
     *
     * @var array<string, int>
     */
    public const POLICY_MONTHS = [
        'machine' => 60,
        'furniture' => 36,
        'equipment' => 36,
        'other' => 36,
    ];

    public static function monthsFor(string $category): int
    {
        return self::POLICY_MONTHS[AssetService::groupOf($category)];
    }

    /**
     * Số tháng khấu hao của một tài sản: số riêng đã nhập, chưa nhập thì theo nhóm.
     */
    public static function monthsOf(object $asset): int
    {
        return (int) ($asset->useful_life_months ?? 0) ?: self::monthsFor((string) $asset->category);
    }

    /**
     * Ngày bắt đầu tính khấu hao: ngày đưa vào sử dụng, chưa ghi thì là ngày mua.
     */
    private static function startsOn(object $asset): CarbonImmutable
    {
        return CarbonImmutable::parse(substr((string) ($asset->in_service_on ?? $asset->acquired_on), 0, 10));
    }

    /**
     * Lịch khấu hao từng tháng.
     *
     * @return list<array{period: string, charge: int, accumulated: int, book_value: int}>
     */
    public function schedule(object $asset): array
    {
        $months = self::monthsOf($asset);
        $cost = (int) $asset->cost;
        $start = self::startsOn($asset)->startOfMonth();
        $rows = [];
        for ($i = 1; $i <= $months; $i++) {
            $accumulated = $this->accumulatedAfter($asset, $i);
            $rows[] = [
                'period' => $start->addMonths($i - 1)->format('Y-m'),
                'charge' => $accumulated - $this->accumulatedAfter($asset, $i - 1),
                'accumulated' => $accumulated,
                'book_value' => $cost - $accumulated,
            ];
        }

        return $rows;
    }

    /**
     * Tình hình khấu hao tại một ngày.
     *
     * @return array{method: string, method_label: string, months: int, depreciable: int, monthly: int, months_elapsed: int, accumulated: int, book_value: int, as_of: string, ends_on: string}
     */
    public function summary(object $asset, ?string $asOf = null): array
    {
        $months = self::monthsOf($asset);
        $asOfDate = CarbonImmutable::parse($asOf ?? CarbonImmutable::now()->toDateString());
        $elapsed = $this->monthsElapsed($asset, $asOfDate);
        $accumulated = $this->accumulatedAfter($asset, $elapsed);
        $depreciable = $this->depreciable($asset);
        $start = self::startsOn($asset)->startOfMonth();

        return [
            'method' => self::METHOD,
            'method_label' => self::METHOD_LABEL,
            'months' => $months,
            'depreciable' => $depreciable,
            'monthly' => (int) bcdiv((string) $depreciable, (string) $months, 0),
            'months_elapsed' => $elapsed,
            'accumulated' => $accumulated,
            'book_value' => (int) $asset->cost - $accumulated,
            'as_of' => $asOfDate->toDateString(),
            'ends_on' => $start->addMonths($months)->subDay()->toDateString(),
        ];
    }

    /**
     * Số tháng đã khấu hao tính đến hết tháng của $asOf (tính cả tháng đưa vào sử dụng), tối đa bằng thời gian khấu hao.
     */
    public function monthsElapsed(object $asset, CarbonImmutable $asOf): int
    {
        $start = self::startsOn($asset);
        if ($asOf->lt($start)) {
            return 0;
        }
        $elapsed = ($asOf->year - $start->year) * 12 + ($asOf->month - $start->month) + 1;

        return min($elapsed, self::monthsOf($asset));
    }

    /**
     * Khấu hao lũy kế sau $k tháng: k × phần nguyên + min(k, phần dư) — tổng của đủ số tháng bằng đúng giá trị khấu hao.
     */
    public function accumulatedAfter(object $asset, int $k): int
    {
        $months = self::monthsOf($asset);
        $k = max(0, min($k, $months));
        $depreciable = (string) $this->depreciable($asset);
        $base = bcdiv($depreciable, (string) $months, 0);
        $remainder = (int) bcsub($depreciable, bcmul($base, (string) $months, 0), 0);

        return (int) bcadd(bcmul($base, (string) $k, 0), (string) min($k, $remainder), 0);
    }

    private function depreciable(object $asset): int
    {
        return max(0, (int) $asset->cost - (int) $asset->residual_value);
    }
}
