<?php

namespace App\Domains\Management\Services\D13_Report;

use App\Domains\Management\Services\D12_Dashboard\DashboardScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D13 — Phạm vi lọc, kỳ báo cáo, kiểm tra schema an toàn và hàm tính tỷ lệ không dùng float (BR-02).
 *
 * Lớp này CHỈ ĐỌC. Không gọi RbacService::defaultBranchId() vì hàm đó có thể tạo bản ghi khi chưa có.
 */
final class ReportScope
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public const MAX_RANGE_DAYS = 732;

    public const EMPTY_MESSAGE = 'Chưa có dữ liệu';

    /**
     * @var array<string, string>
     */
    public const PERIODS = [
        'today' => 'Hôm nay',
        'yesterday' => 'Hôm qua',
        '7d' => '7 ngày gần nhất',
        '30d' => '30 ngày gần nhất',
        'week' => 'Tuần này',
        'month' => 'Tháng này',
        'last_month' => 'Tháng trước',
        'quarter' => 'Quý này',
        'year' => 'Năm nay',
        'custom' => 'Tùy chọn',
    ];

    /**
     * @var array<string, string>
     */
    public const CHANNELS = DashboardScope::CHANNELS;

    /**
     * @var array<string, string>
     */
    public const SOURCES = [
        'pos' => 'Tại quầy (POS)',
        'qr' => 'Đặt món QR',
        'web' => 'Website',
        'staff' => 'Nhân viên gọi món',
    ];

    /**
     * @var array<string, bool>
     */
    private static array $tableCache = [];

    /**
     * @var array<string, bool>
     */
    private static array $columnCache = [];

    public static function hasTable(string $table): bool
    {
        return self::$tableCache[$table] ??= Schema::hasTable($table);
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $key = $table.'.'.$column;

        return self::$columnCache[$key] ??= (self::hasTable($table) && Schema::hasColumn($table, $column));
    }

    public static function defaultBranchId(): ?int
    {
        return DashboardScope::defaultBranchId();
    }

    /**
     * Áp điều kiện loại đơn demo, kênh bán, nguồn đơn và cơ sở lên bảng orders (bí danh $alias).
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     */
    public static function applyOrderScope(Builder $query, array $filters, string $alias = 'o'): Builder
    {
        $query->where($alias.'.is_demo', false);

        if (! empty($filters['channel'])) {
            $query->where($alias.'.channel', (string) $filters['channel']);
        }

        if (! empty($filters['source'])) {
            $source = (string) $filters['source'];
            $query->where(function (Builder $sub) use ($alias, $source): void {
                $sub->where($alias.'.source', $source)
                    ->orWhere(function (Builder $fallback) use ($alias, $source): void {
                        $fallback->whereNull($alias.'.source')
                            ->whereExists(function (Builder $batch) use ($alias, $source): void {
                                $batch->selectRaw('1')
                                    ->from('order_batches as ob_src')
                                    ->whereColumn('ob_src.order_id', $alias.'.id')
                                    ->where('ob_src.status', 'confirmed')
                                    ->where('ob_src.source', $source);
                            });
                    });
            });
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
     * Lọc bảng có cột branch_id (cho phép bản ghi null thuộc chi nhánh mặc định).
     */
    public static function applyBranchScope(Builder $query, ?int $branchId, string $column = 'branch_id'): Builder
    {
        if ($branchId === null) {
            return $query;
        }

        $isDefault = $branchId === self::defaultBranchId();

        return $query->where(function (Builder $sub) use ($column, $branchId, $isDefault): void {
            $sub->where($column, $branchId);
            if ($isDefault) {
                $sub->orWhereNull($column);
            }
        });
    }

    public static function days(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $from->startOfDay()->diffInDays($to->startOfDay()) + 1;
    }

    /**
     * Tỷ lệ numerator/denominator theo basis point (1 bp = 0,01 %), null khi mẫu số <= 0.
     */
    public static function basisPoints(int $numerator, int $denominator): ?int
    {
        return DashboardScope::basisPoints($numerator, $denominator);
    }

    /**
     * Tỷ lệ tăng trưởng (periodA - periodB) / abs(periodB) theo basis point.
     * Trả về null khi kỳ gốc = 0 (không xác định).
     */
    public static function growthBasisPoints(int $current, int $base): ?int
    {
        if ($base === 0) {
            return null;
        }

        $diff = $current - $base;

        return (int) bcdiv(bcmul((string) $diff, '10000', 0), (string) abs($base), 0);
    }

    public static function formatBp(?int $bp, bool $signed = false, string $nullLabel = 'Chưa xác định'): string
    {
        if ($bp === null) {
            return $nullLabel;
        }

        return DashboardScope::formatBp($bp, $signed);
    }

    /**
     * Metadata chuẩn mọi báo cáo D13.
     *
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @param  list<string>  $sources
     * @return array<string, mixed>
     */
    public static function metadata(array $filters, array $sources = [], bool $extraProvisional = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(self::TIMEZONE);
        $from = $filters['from'];
        $to = $filters['to'];

        $branchName = 'Tất cả cơ sở được phép';
        if (! empty($filters['branch_id'])) {
            $branchName = (string) (DB::table('branches')->where('id', (int) $filters['branch_id'])->value('name') ?? 'Cơ sở #'.$filters['branch_id']);
        }

        $openOrdersInRange = self::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'open')
            ->whereBetween('o.created_at', [$from, $to])
            ->exists();

        $provisional = $to->gte($now->startOfDay()) || $openOrdersInRange || $extraProvisional;

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'timezone' => config('app.timezone', self::TIMEZONE),
            'generated_at' => $now->toDateTimeString(),
            'provisional' => $provisional,
            'provisional_note' => $provisional ? 'Số liệu tạm tính (kỳ gồm ngày hiện tại hoặc còn đơn/chứng từ chưa chốt)' : 'Số liệu đã qua ngày kết thúc kỳ',
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'channel' => $filters['channel'] ?? null,
                'channel_label' => ! empty($filters['channel']) ? (self::CHANNELS[$filters['channel']] ?? (string) $filters['channel']) : 'Tất cả kênh',
                'source' => $filters['source'] ?? null,
                'source_label' => ! empty($filters['source']) ? (self::SOURCES[$filters['source']] ?? (string) $filters['source']) : 'Tất cả nguồn',
                'branch_id' => $filters['branch_id'] ?? null,
                'branch_name' => $branchName,
            ],
            'sources' => $sources,
            'empty_message' => self::EMPTY_MESSAGE,
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function resolvePeriodRange(?string $period, ?string $fromInput, ?string $toInput, ?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now(self::TIMEZONE))->startOfDay();

        return match ($period) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            '7d' => [$today->subDays(6), $today],
            '30d' => [$today->subDays(29), $today],
            'week' => [$today->startOfWeek(CarbonImmutable::MONDAY), $today->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay()->min($today)],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'quarter' => [$today->firstOfQuarter(), $today],
            'year' => [$today->startOfYear(), $today],
            default => [
                $fromInput ? CarbonImmutable::parse($fromInput, self::TIMEZONE)->startOfDay() : $today->startOfMonth(),
                $toInput ? CarbonImmutable::parse($toInput, self::TIMEZONE)->startOfDay() : ($fromInput ? CarbonImmutable::parse($fromInput, self::TIMEZONE)->startOfDay()->max($today) : $today),
            ],
        };
    }
}
