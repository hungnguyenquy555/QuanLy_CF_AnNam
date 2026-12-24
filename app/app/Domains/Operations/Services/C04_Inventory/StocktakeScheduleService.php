<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\AuditService;
use App\Support\DailyWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * C04.10 — periodic stocktake schedules. The daily job opens at most one counting session per schedule and due date
 * (unique stocktake_schedule_id + scheduled_for), so a rerun never creates duplicates.
 */
final class StocktakeScheduleService
{
    /**
     * @var array<string, string>
     */
    public const FREQUENCIES = [
        'daily' => 'Hằng ngày',
        'weekly' => 'Hằng tuần',
        'monthly' => 'Hằng tháng',
    ];

    public function __construct(private readonly StocktakeService $stocktakes) {}

    /**
     * @return Collection<int, object>
     */
    public function list(): Collection
    {
        return DB::table('stocktake_schedules as s')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->select('s.*', 'w.name as warehouse_name', 'u.name as creator_name')
            ->orderByDesc('s.active')->orderBy('s.id')->get();
    }

    /**
     * @param  array{warehouse_id: int|string, frequency: string, day_of_period?: int|string|null, category?: string|null}  $data
     */
    public function create(array $data, int $actorId): int
    {
        abort_unless(isset(self::FREQUENCIES[$data['frequency']]), 422, 'Tần suất kiểm kê không hợp lệ.');
        $day = (int) ($data['day_of_period'] ?? 1);
        $max = match ($data['frequency']) {
            'weekly' => 7,
            'monthly' => 28,
            default => 1,
        };
        abort_if($day < 1 || $day > $max, 422, 'Ngày trong kỳ phải từ 1 đến '.$max.'.');
        $category = trim((string) ($data['category'] ?? ''));

        return DB::transaction(function () use ($data, $day, $category, $actorId): int {
            $id = DB::table('stocktake_schedules')->insertGetId([
                'warehouse_id' => (int) $data['warehouse_id'],
                'frequency' => $data['frequency'],
                'day_of_period' => $data['frequency'] === 'daily' ? 1 : $day,
                'category' => $category !== '' ? $category : null,
                'active' => true,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record('stocktake_schedule.created', 'stocktake_schedule', $id, [
                'warehouse_id' => (int) $data['warehouse_id'], 'frequency' => $data['frequency'], 'day_of_period' => $day, 'category' => $category ?: null,
            ], actorId: $actorId);

            return $id;
        });
    }

    public function deactivate(int $id, int $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $schedule = DB::table('stocktake_schedules')->where('id', $id)->lockForUpdate()->first();
            abort_unless($schedule, 404, 'Không tìm thấy lịch kiểm kê.');
            if (! $schedule->active) {
                return;
            }
            DB::table('stocktake_schedules')->where('id', $id)->update(['active' => false, 'updated_at' => now()]);
            AuditService::record('stocktake_schedule.deactivated', 'stocktake_schedule', $id, [], ['active' => true], ['active' => false], actorId: $actorId);
        });
    }

    public static function isDue(object $schedule, CarbonImmutable $date): bool
    {
        return match ($schedule->frequency) {
            'daily' => true,
            'weekly' => $date->dayOfWeekIso === (int) $schedule->day_of_period,
            'monthly' => $date->day === (int) $schedule->day_of_period,
            default => false,
        };
    }

    /**
     * Open the counting sessions due on the given date. Returns how many sessions were opened.
     */
    public function openDue(?CarbonImmutable $date = null): int
    {
        return $this->runDue($date)['opened'];
    }

    /**
     * Like openDue(), and also tells how many due schedules could not be opened. Each schedule is handled on its own:
     * one that fails only leaves a warning and never holds back the others.
     *
     * @return array{opened: int, failed: int}
     */
    public function runDue(?CarbonImmutable $date = null): array
    {
        $date ??= CarbonImmutable::today();
        $day = $date->toDateString();
        $result = ['opened' => 0, 'failed' => 0];
        foreach (DB::table('stocktake_schedules')->where('active', true)->orderBy('id')->get() as $schedule) {
            try {
                if (! self::isDue($schedule, $date)) {
                    continue;
                }
                $created = DB::transaction(function () use ($schedule, $day): bool {
                    DB::table('stocktake_schedules')->where('id', $schedule->id)->lockForUpdate()->first();
                    if (DB::table('stocktakes')->where('stocktake_schedule_id', $schedule->id)->where('scheduled_for', $day)->exists()) {
                        return false;
                    }
                    $this->stocktakes->openSession([
                        'kind' => 'periodic',
                        'warehouse_id' => (int) $schedule->warehouse_id,
                        'category' => $schedule->category,
                        'reason' => 'Lịch '.mb_strtolower(self::FREQUENCIES[$schedule->frequency]).' ngày '.CarbonImmutable::parse($day)->format('d/m/Y'),
                        'request_key' => (string) Str::uuid(),
                        'scheduled_for' => $day,
                        'stocktake_schedule_id' => (int) $schedule->id,
                    ], (int) $schedule->created_by);
                    DB::table('stocktake_schedules')->where('id', $schedule->id)->update(['last_opened_for' => $day, 'updated_at' => now()]);

                    return true;
                }, 3);
                $result['opened'] += $created ? 1 : 0;
            } catch (Throwable $exception) {
                $result['failed']++;
                DailyWarning::write('c04:open-due:'.$schedule->id, 'Không mở được phiên kiểm kê theo lịch #'.$schedule->id, $exception, [
                    'schedule_id' => (int) $schedule->id, 'warehouse_id' => (int) $schedule->warehouse_id, 'scheduled_for' => $day,
                ]);
            }
        }

        return $result;
    }
}
