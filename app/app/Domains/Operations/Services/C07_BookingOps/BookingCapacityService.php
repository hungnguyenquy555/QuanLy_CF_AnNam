<?php

declare(strict_types=1);

namespace App\Domains\Operations\Services\C07_BookingOps;

use App\Support\ShopSettings;
use App\Support\TableGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C07.03 & C07.05: Kiểm tra sức chứa theo khu vực/khung giờ (kèm thời gian đệm)
 * và kiểm tra/phân bổ một hoặc nhiều bàn không xung đột lịch.
 */
final class BookingCapacityService
{
    /** @var list<string> */
    public const HOLDING_FOR_REQUESTS = ['pending', 'confirmed', 'arrived'];

    /** @var list<string> */
    public const HOLDING_FOR_CONFIRMATION = ['confirmed', 'arrived'];

    public function durationMinutes(): int
    {
        return max(15, ShopSettings::int('booking_duration_minutes'));
    }

    public function bufferMinutes(): int
    {
        $raw = DB::table('settings')->where('key', 'c07.buffer_minutes')->value('value');

        return max(0, (int) ($raw ?? 0));
    }

    public function windowMinutes(): int
    {
        return $this->durationMinutes() + $this->bufferMinutes();
    }

    /**
     * Sức chứa theo khu vực (nếu chọn khu vực) hoặc toàn quán từ danh sách bàn thực tế,
     * fallback về cấu hình booking_capacity khi quán chưa khai báo capacity cho bàn.
     */
    public function totalCapacity(?int $areaId = null): int
    {
        if ($areaId !== null) {
            return (int) DB::table('cafe_tables')
                ->where('area_id', $areaId)
                ->where('active', true)
                ->where('is_demo', false)
                ->whereNull('deleted_at')
                ->sum(DB::raw('COALESCE(capacity, 0)'));
        }

        $tableSum = (int) DB::table('cafe_tables')
            ->where('active', true)
            ->where('is_demo', false)
            ->whereNull('deleted_at')
            ->sum(DB::raw('COALESCE(capacity, 0)'));

        return $tableSum > 0 ? $tableSum : max(0, ShopSettings::int('booking_capacity'));
    }

    /**
     * Số khách đã giữ chỗ trong cửa sổ reserved_at ± windowMinutes.
     *
     * @param  list<string>  $statuses
     */
    public function seatsTakenAt(
        CarbonImmutable $at,
        array $statuses,
        ?int $areaId = null,
        ?int $exceptId = null,
        bool $lock = false
    ): int {
        $window = $this->windowMinutes();
        $from = $at->subMinutes($window)->format('Y-m-d H:i:s');
        $to = $at->addMinutes($window)->format('Y-m-d H:i:s');

        $query = DB::table('reservations')
            ->whereIn('status', $statuses)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->when($areaId !== null, fn ($q) => $q->where('area_id', $areaId))
            ->where('reserved_at', '>', $from)
            ->where('reserved_at', '<', $to);

        if ($lock) {
            $query->lockForUpdate();
        }

        return (int) $query->sum('guests');
    }

    /**
     * Kiểm tra sức chứa trong transaction; trả 409 nếu không đủ chỗ.
     *
     * @param  list<string>  $statuses
     */
    public function ensureCapacity(
        CarbonImmutable $at,
        int $guests,
        array $statuses,
        ?int $areaId = null,
        ?int $exceptId = null
    ): void {
        if ($areaId !== null) {
            $areaTotal = $this->totalCapacity($areaId);
            $areaTaken = $this->seatsTakenAt($at, $statuses, $areaId, $exceptId, true);
            $areaLeft = $areaTotal - $areaTaken;
            abort_if(
                $guests > $areaLeft,
                409,
                $areaLeft > 0
                    ? 'Khu vực đã chọn chỉ còn '.$areaLeft.' chỗ trong khung giờ này.'
                    : 'Khu vực đã chọn đã hết chỗ trong khung giờ này.'
            );
        }

        $shopTotal = $this->totalCapacity(null);
        $shopTaken = $this->seatsTakenAt($at, $statuses, null, $exceptId, true);
        $shopLeft = $shopTotal - $shopTaken;
        abort_if(
            $guests > $shopLeft,
            409,
            $shopLeft > 0
                ? 'Khung giờ này toàn quán chỉ còn chỗ cho '.$shopLeft.' khách.'
                : 'Khung giờ này đã hết chỗ đặt trước.'
        );
    }

    /**
     * Danh sách ID bàn gắn với một booking (hỗ trợ ghép nhiều bàn qua settings).
     *
     * @return list<int>
     */
    public function bookingTableIds(object $reservation): array
    {
        $ids = [];
        $stored = DB::table('settings')->where('key', 'c07.booking_tables.'.$reservation->id)->value('value');
        if ($stored !== null && $stored !== '') {
            $decoded = json_decode((string) $stored, true);
            if (is_array($decoded)) {
                foreach ($decoded as $id) {
                    if ((int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
            }
        }

        if (! empty($reservation->cafe_table_id)) {
            $primary = (int) $reservation->cafe_table_id;
            if (! in_array($primary, $ids, true)) {
                array_unshift($ids, $primary);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Lưu danh sách bàn phân bổ cho booking.
     *
     * @param  list<int>  $tableIds
     */
    public function saveBookingTableIds(int $reservationId, array $tableIds): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $tableIds), fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            $this->clearBookingTableIds($reservationId);

            return;
        }

        DB::table('settings')->updateOrInsert(
            ['key' => 'c07.booking_tables.'.$reservationId],
            ['value' => json_encode($clean), 'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function clearBookingTableIds(int $reservationId): void
    {
        DB::table('settings')->where('key', 'c07.booking_tables.'.$reservationId)->delete();
    }

    /**
     * Khóa và xác minh toàn bộ danh sách bàn khả dụng cho booking tại thời điểm $at.
     * Chống đặt trùng bàn cùng khung giờ (409) và kiểm tra tổng sức chứa >= số khách.
     *
     * @param  list<int>  $tableIds
     * @return Collection<int, object>
     */
    public function ensureTablesAvailable(
        CarbonImmutable $at,
        array $tableIds,
        int $guests,
        ?int $areaId = null,
        ?int $exceptId = null,
        bool $checkLiveOccupancy = false
    ): Collection {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $tableIds), fn (int $id): bool => $id > 0)));
        abort_if($cleanIds === [], 422, 'Vui lòng chọn ít nhất một bàn phục vụ.');

        $sortedIds = $cleanIds;
        sort($sortedIds);
        $tables = DB::table('cafe_tables')
            ->whereIn('id', $sortedIds)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        abort_unless($tables->count() === count($cleanIds), 404, 'Có bàn không tồn tại hoặc đã bị xóa.');

        $totalSeats = 0;
        foreach ($tables as $table) {
            abort_unless((bool) $table->active, 409, TableGroup::label($table->name).' đang tạm ngừng phục vụ.');
            abort_if($areaId !== null && (int) $table->area_id !== $areaId, 409, TableGroup::label($table->name).' không thuộc khu vực đã đặt.');
            $totalSeats += (int) ($table->capacity ?? 0);

            if ($checkLiveOccupancy) {
                abort_if(
                    TableGroup::openSessionFor((int) $table->id, true) !== null,
                    409,
                    TableGroup::label($table->name).' đang có khách phục vụ.'
                );
            }
        }

        abort_if($totalSeats < $guests, 409, 'Tổng sức chứa các bàn đã chọn ('.$totalSeats.' chỗ) chưa đủ cho '.$guests.' khách.');

        $window = $this->windowMinutes();
        $from = $at->subMinutes($window)->format('Y-m-d H:i:s');
        $to = $at->addMinutes($window)->format('Y-m-d H:i:s');

        $overlapping = DB::table('reservations')
            ->whereIn('status', self::HOLDING_FOR_CONFIRMATION)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('reserved_at', '>', $from)
            ->where('reserved_at', '<', $to)
            ->lockForUpdate()
            ->get(['id', 'code', 'cafe_table_id']);

        $tablesById = $tables->keyBy('id');
        foreach ($overlapping as $other) {
            $otherIds = $this->bookingTableIds($other);
            $conflicts = array_values(array_intersect($cleanIds, $otherIds));
            if ($conflicts !== []) {
                $names = array_map(fn (int $tid): string => TableGroup::label((string) ($tablesById[$tid]->name ?? '#'.$tid)), $conflicts);
                abort(409, implode(', ', $names).' đã có lịch đặt trùng giờ (mã '.$other->code.').');
            }
        }

        // Trả về đúng thứ tự người dùng chọn (bàn đầu tiên là bàn chính).
        return collect($cleanIds)->map(fn (int $id): object => $tablesById[$id]);
    }

    /**
     * C07.03: Tổng quan sức chứa theo khu vực và toàn quán tại một thời điểm.
     *
     * @return array<string, mixed>
     */
    public function capacityOverview(CarbonImmutable $at, ?int $areaId = null): array
    {
        $window = $this->windowMinutes();
        $from = $at->subMinutes($window)->format('Y-m-d H:i:s');
        $to = $at->addMinutes($window)->format('Y-m-d H:i:s');

        $tables = DB::table('cafe_tables')
            ->where('active', true)
            ->where('is_demo', false)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'area_id', 'name', 'capacity']);

        $activeReservations = DB::table('reservations')
            ->whereIn('status', self::HOLDING_FOR_REQUESTS)
            ->where('reserved_at', '>', $from)
            ->where('reserved_at', '<', $to)
            ->get(['id', 'guests', 'area_id', 'cafe_table_id', 'status']);

        $busyTableIds = [];
        foreach ($activeReservations->whereIn('status', self::HOLDING_FOR_CONFIRMATION) as $res) {
            foreach ($this->bookingTableIds($res) as $tid) {
                $busyTableIds[$tid] = true;
            }
        }

        $areas = DB::table('areas')
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->when($areaId !== null, fn (Collection $col) => $col->where('id', $areaId))
            ->map(function (object $area) use ($tables, $activeReservations, $busyTableIds): array {
                $areaTables = $tables->where('area_id', $area->id)->values();
                $cap = (int) $areaTables->sum(fn (object $t): int => (int) ($t->capacity ?? 0));
                $used = (int) $activeReservations->where('area_id', $area->id)->sum('guests');
                $freeTables = $areaTables->reject(fn (object $t): bool => isset($busyTableIds[(int) $t->id]))->values();

                return [
                    'area_id' => (int) $area->id,
                    'area_name' => (string) $area->name,
                    'capacity' => $cap,
                    'used_seats' => $used,
                    'available_seats' => max(0, $cap - $used),
                    'free_tables_count' => $freeTables->count(),
                    'free_tables' => $freeTables->map(fn (object $t): array => [
                        'id' => (int) $t->id,
                        'name' => (string) $t->name,
                        'capacity' => (int) ($t->capacity ?? 0),
                    ])->all(),
                ];
            })->values()->all();

        $shopTotal = $this->totalCapacity(null);
        $shopUsed = (int) $activeReservations->sum('guests');

        return [
            'reserved_at' => $at->format('Y-m-d H:i:s'),
            'duration_minutes' => $this->durationMinutes(),
            'buffer_minutes' => $this->bufferMinutes(),
            'window_minutes' => $window,
            'total_capacity' => $shopTotal,
            'used_seats' => $shopUsed,
            'available_seats' => max(0, $shopTotal - $shopUsed),
            'areas' => $areas,
        ];
    }

    /**
     * Số khách đã xác nhận quanh giờ đặt của từng yêu cầu chờ.
     *
     * @param  Collection<int, object>  $bookings
     * @return array<int, int>
     */
    public function seatsTakenMap(Collection $bookings): array
    {
        if ($bookings->isEmpty()) {
            return [];
        }

        $window = $this->windowMinutes();
        $minAt = CarbonImmutable::parse((string) $bookings->min('reserved_at'))->subMinutes($window)->format('Y-m-d H:i:s');
        $maxAt = CarbonImmutable::parse((string) $bookings->max('reserved_at'))->addMinutes($window)->format('Y-m-d H:i:s');

        $held = DB::table('reservations')
            ->whereIn('status', self::HOLDING_FOR_CONFIRMATION)
            ->where('reserved_at', '>', $minAt)
            ->where('reserved_at', '<', $maxAt)
            ->get(['id', 'reserved_at', 'guests', 'area_id'])
            ->map(fn (object $r): array => [
                'id' => (int) $r->id,
                'ts' => CarbonImmutable::parse((string) $r->reserved_at)->getTimestamp(),
                'guests' => (int) $r->guests,
                'area_id' => $r->area_id !== null ? (int) $r->area_id : null,
            ]);

        $map = [];
        foreach ($bookings as $booking) {
            $ts = CarbonImmutable::parse((string) $booking->reserved_at)->getTimestamp();
            $areaId = $booking->area_id !== null ? (int) $booking->area_id : null;
            $map[(int) $booking->id] = (int) $held
                ->filter(function (array $other) use ($booking, $ts, $window, $areaId): bool {
                    if ($other['id'] === (int) $booking->id) {
                        return false;
                    }
                    if (abs($other['ts'] - $ts) >= $window * 60) {
                        return false;
                    }

                    return $areaId === null || $other['area_id'] === $areaId;
                })
                ->sum('guests');
        }

        return $map;
    }
}
