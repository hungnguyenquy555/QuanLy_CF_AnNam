<?php

namespace App\Domains\Management\Services\D12_Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * D12 — Bộ lọc dùng chung của dashboard (D12.27): kỳ, cơ sở, kênh; chia khung thời gian (D12.13) và tỷ lệ
 * dạng basis point (1 bp = 0,01 %) tính bằng bcmath, không dùng float (BR-02).
 *
 * Lớp này CHỈ ĐỌC. Không gọi RbacService::defaultBranchId() vì hàm đó có thể tạo chi nhánh khi chưa có.
 */
final class DashboardScope
{
    public const MAX_RANGE_DAYS = 366;

    /**
     * Kênh bán chuẩn (orders.channel).
     *
     * @var array<string, string>
     */
    public const CHANNELS = [
        'dine_in' => 'Tại bàn',
        'takeaway' => 'Mang đi',
        'delivery' => 'Giao hàng',
    ];

    /**
     * Áp phạm vi đơn thật (loại đơn demo như D09/D13), kênh và cơ sở lên truy vấn có bảng orders bí danh $alias.
     * Đơn chưa gắn chi nhánh (dữ liệu V1 một cơ sở) thuộc chi nhánh mặc định.
     *
     * @param  array{channel?: string|null, branch_id?: int|null}  $filters
     */
    public static function applyOrderScope(Builder $query, array $filters, string $alias = 'o'): Builder
    {
        $query->where($alias.'.is_demo', false);

        if (! empty($filters['channel'])) {
            $query->where($alias.'.channel', (string) $filters['channel']);
        }

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            $isDefault = $branchId === self::defaultBranchId();
            $query->where(function (Builder $sub) use ($alias, $branchId, $isDefault): void {
                $sub->where($alias.'.branch_id', $branchId);
                if ($isDefault) {
                    $sub->orWhereNull($alias.'.branch_id');
                }
            });
        }

        return $query;
    }

    /**
     * Chi nhánh mặc định, chỉ đọc (null nếu chưa có chi nhánh nào).
     */
    public static function defaultBranchId(): ?int
    {
        $id = DB::table('branches')->where('is_default', true)->value('id')
            ?? DB::table('branches')->where('active', true)->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Độ chi tiết chuỗi thời gian: theo giờ khi lọc 1 ngày, theo ngày tới 62 ngày, còn lại theo tháng.
     */
    public static function granularity(CarbonImmutable $from, CarbonImmutable $to): string
    {
        if ($from->toDateString() === $to->toDateString()) {
            return 'hour';
        }

        return self::days($from, $to) <= 62 ? 'day' : 'month';
    }

    public static function days(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $from->startOfDay()->diffInDays($to->startOfDay()) + 1;
    }

    public static function bucketKey(CarbonImmutable $at, string $granularity): string
    {
        return match ($granularity) {
            'hour' => $at->format('H'),
            'month' => $at->format('Y-m'),
            default => $at->toDateString(),
        };
    }

    /**
     * Mọi khung trong kỳ (kể cả khung không bán) để biểu đồ điền 0 (D12.13).
     *
     * @return list<array{key: string, label: string, from: CarbonImmutable, to: CarbonImmutable}>
     */
    public static function buckets(CarbonImmutable $from, CarbonImmutable $to, string $granularity): array
    {
        $buckets = [];
        if ($granularity === 'hour') {
            $day = $from->startOfDay();
            for ($hour = 0; $hour < 24; $hour++) {
                $start = $day->setTime($hour, 0);
                $buckets[] = ['key' => $start->format('H'), 'label' => $start->format('H').'h', 'from' => $start, 'to' => $start->endOfHour()];
            }

            return $buckets;
        }

        if ($granularity === 'month') {
            for ($month = $from->startOfMonth(); $month->lte($to); $month = $month->addMonthNoOverflow()) {
                $start = $month->lt($from) ? $from->startOfDay() : $month;
                $end = $month->endOfMonth()->gt($to) ? $to->endOfDay() : $month->endOfMonth();
                $buckets[] = ['key' => $month->format('Y-m'), 'label' => $month->format('m/Y'), 'from' => $start, 'to' => $end];
            }

            return $buckets;
        }

        for ($day = $from->startOfDay(); $day->lte($to); $day = $day->addDay()) {
            $buckets[] = ['key' => $day->toDateString(), 'label' => $day->format('d/m'), 'from' => $day, 'to' => $day->endOfDay()];
        }

        return $buckets;
    }

    /**
     * Kỳ tương đương liền trước, cùng số ngày (D12.12).
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public static function previousPeriod(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = self::days($from, $to);

        return [
            'from' => $from->startOfDay()->subDays($days),
            'to' => $from->startOfDay()->subSecond(),
        ];
    }

    /**
     * Tỷ lệ numerator/denominator theo basis point (cắt phần lẻ), null khi mẫu số không dương.
     */
    public static function basisPoints(int $numerator, int $denominator): ?int
    {
        if ($denominator <= 0) {
            return null;
        }

        return (int) bcdiv(bcmul((string) $numerator, '10000', 0), (string) $denominator, 0);
    }

    /**
     * Hiển thị basis point thành phần trăm 2 chữ số thập phân, ví dụ 1234 → "12,34 %".
     */
    public static function formatBp(?int $bp, bool $signed = false): string
    {
        if ($bp === null) {
            return '—';
        }

        $sign = $bp < 0 ? '-' : ($signed && $bp > 0 ? '+' : '');
        $abs = abs($bp);

        return $sign.number_format(intdiv($abs, 100), 0, ',', '.').','.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT).' %';
    }
}
