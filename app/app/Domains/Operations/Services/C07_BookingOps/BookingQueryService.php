<?php

declare(strict_types=1);

namespace App\Domains\Operations\Services\C07_BookingOps;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\RbacService;
use App\Support\TableGroup;
use App\Support\Website;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C07.01, C07.06, C07.12, C07.13: Truy vấn lịch đặt bàn, hàng chờ khách và thống kê tỷ lệ sử dụng bàn.
 */
final class BookingQueryService
{
    /** @var array<string, string> */
    public const STATUS_LABELS = [
        'pending' => 'Chờ xác nhận',
        'confirmed' => 'Đã xác nhận',
        'rejected' => 'Quán không nhận',
        'cancelled' => 'Đã hủy',
        'arrived' => 'Khách đã đến',
        'no_show' => 'Khách không đến',
    ];

    /** @var array<string, string> */
    public const WAITING_LABELS = [
        'waiting' => 'Đang chờ',
        'called' => 'Đã gọi khách',
        'seated' => 'Đã xếp bàn',
        'cancelled' => 'Đã hủy',
    ];

    public function __construct(
        private readonly BookingCapacityService $capacity,
        private readonly BookingDepositService $deposits,
        private readonly BookingWorkflowService $workflow,
    ) {}

    /**
     * C07.01 & C07.06: Lịch đặt bàn theo ngày/tuần, lọc theo khu vực, trạng thái, từ khóa.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function schedule(array $filters): array
    {
        $view = ($filters['view'] ?? 'day') === 'week' ? 'week' : 'day';
        $anchor = isset($filters['date']) && trim((string) $filters['date']) !== ''
            ? CarbonImmutable::parse((string) $filters['date'])
            : CarbonImmutable::now();

        $start = $view === 'week' ? $anchor->startOfWeek() : $anchor->startOfDay();
        $end = $view === 'week' ? $anchor->endOfWeek() : $anchor->endOfDay();

        $areaId = isset($filters['area_id']) && $filters['area_id'] !== '' ? (int) $filters['area_id'] : null;
        $status = isset($filters['status']) && trim((string) $filters['status']) !== '' ? trim((string) $filters['status']) : null;
        $q = isset($filters['q']) ? trim((string) $filters['q']) : '';

        $tables = DB::table('cafe_tables as t')
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->where('t.active', true)
            ->where('t.is_demo', false)
            ->whereNull('t.deleted_at')
            ->orderBy('t.name')
            ->get(['t.id', 't.name', 't.area_id', 't.capacity', 'a.name as area_name']);

        $tableNameMap = $tables->pluck('name', 'id')->all();

        $reservations = DB::table('reservations as r')
            ->leftJoin('areas as a', 'a.id', '=', 'r.area_id')
            ->whereBetween('r.reserved_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->when($areaId !== null, fn ($query) => $query->where('r.area_id', $areaId))
            ->when($status !== null, fn ($query) => $query->where('r.status', $status))
            ->when($q !== '', function ($query) use ($q): void {
                $query->where(function ($sub) use ($q): void {
                    $sub->where('r.code', 'like', '%'.$q.'%')
                        ->orWhere('r.name', 'like', '%'.$q.'%')
                        ->orWhere('r.phone', 'like', '%'.$q.'%');
                });
            })
            ->orderBy('r.reserved_at')
            ->orderBy('r.id')
            ->select('r.*', 'a.name as area_name')
            ->get()
            ->map(fn (object $row): object => $this->hydrateReservation($row, $tableNameMap));

        $pending = DB::table('reservations as r')
            ->leftJoin('areas as a', 'a.id', '=', 'r.area_id')
            ->where('r.status', 'pending')
            ->where('r.reserved_at', '>=', now()->startOfDay()->format('Y-m-d H:i:s'))
            ->when($areaId !== null, fn ($query) => $query->where('r.area_id', $areaId))
            ->orderBy('r.reserved_at')
            ->orderBy('r.id')
            ->select('r.*', 'a.name as area_name')
            ->get()
            ->map(fn (object $row): object => $this->hydrateReservation($row, $tableNameMap));

        $seatsTaken = $this->capacity->seatsTakenMap($pending->concat($reservations->where('status', 'pending'))->unique('id'));
        $shopCapacity = $this->capacity->totalCapacity(null);

        foreach ($pending as $booking) {
            $booking->seats_taken = $seatsTaken[(int) $booking->id] ?? 0;
            $areaCap = $booking->area_id !== null ? $this->capacity->totalCapacity((int) $booking->area_id) : $shopCapacity;
            $booking->area_capacity = $areaCap;
            $booking->fits = ($booking->seats_taken + (int) $booking->guests) <= $areaCap;
        }

        $weekDays = [];
        if ($view === 'week') {
            foreach (CarbonPeriod::create($start->startOfDay(), '1 day', $end->startOfDay()) as $day) {
                $key = $day->toDateString();
                $dayRows = $reservations->filter(
                    fn (object $r): bool => CarbonImmutable::parse((string) $r->reserved_at)->toDateString() === $key
                )->values();
                $weekDays[] = [
                    'date' => $key,
                    'label' => $day->format('d/m'),
                    'count' => $dayRows->count(),
                    'guests' => (int) $dayRows->whereNotIn('status', ['rejected', 'cancelled'])->sum('guests'),
                    'items' => $dayRows,
                ];
            }
        }

        $areas = DB::table('areas')
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'description']);

        return [
            'view' => $view,
            'date' => $anchor->toDateString(),
            'start' => $start,
            'end' => $end,
            'filters' => [
                'view' => $view,
                'date' => $anchor->toDateString(),
                'area_id' => $areaId !== null ? (string) $areaId : '',
                'status' => $status ?? '',
                'q' => $q,
            ],
            'reservations' => $reservations,
            'pending' => $pending,
            'weekDays' => $weekDays,
            'waitingGuests' => $this->waitingList(),
            'areas' => $areas,
            'tables' => $tables,
            'capacity' => $shopCapacity,
            'durationMinutes' => $this->capacity->durationMinutes(),
            'bufferMinutes' => $this->capacity->bufferMinutes(),
            'statuses' => self::STATUS_LABELS,
            'waitingLabels' => self::WAITING_LABELS,
            'seatsTaken' => $seatsTaken,
        ];
    }

    /**
     * Chi tiết một lịch đặt bàn kèm danh sách bàn, lịch sử cọc và lịch sử đổi giờ.
     *
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = DB::table('reservations as r')
            ->leftJoin('areas as a', 'a.id', '=', 'r.area_id')
            ->where('r.id', $id)
            ->select('r.*', 'a.name as area_name')
            ->first();
        abort_unless($row !== null, 404, 'Không tìm thấy lịch đặt bàn.');

        $tables = DB::table('cafe_tables as t')
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->where('t.active', true)
            ->where('t.is_demo', false)
            ->whereNull('t.deleted_at')
            ->orderBy('t.name')
            ->get(['t.id', 't.name', 't.area_id', 't.capacity', 'a.name as area_name']);

        $tableNameMap = $tables->pluck('name', 'id')->all();
        $reservation = $this->hydrateReservation($row, $tableNameMap);
        $at = CarbonImmutable::parse((string) $reservation->reserved_at);

        return [
            'reservation' => $reservation,
            'tables' => $tables,
            'areas' => DB::table('areas')->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'depositLedger' => $this->deposits->ledger($id),
            'rescheduleHistory' => $this->workflow->rescheduleHistory($id),
            'capacityOverview' => $this->capacity->capacityOverview($at, $reservation->area_id !== null ? (int) $reservation->area_id : null),
            'statuses' => self::STATUS_LABELS,
        ];
    }

    /**
     * C07.12: Danh sách khách đang chờ bàn.
     *
     * @return Collection<int, object>
     */
    public function waitingList(): Collection
    {
        return DB::table('waiting_guests')
            ->whereIn('status', ['waiting', 'called'])
            ->orderBy('id')
            ->get();
    }

    /**
     * C07.12: Thêm khách vào danh sách chờ.
     *
     * @param  array<string, mixed>  $data
     */
    public function addWaitingGuest(array $data, int $actorId): object
    {
        $id = (int) DB::table('waiting_guests')->insertGetId([
            'name' => trim((string) $data['name']),
            'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
            'guests' => (int) $data['guests'],
            'status' => 'waiting',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditService::record('waiting.created', 'waiting_guest', $id, [
            'name' => trim((string) $data['name']),
            'guests' => (int) $data['guests'],
        ], actorId: $actorId);

        return DB::table('waiting_guests')->find($id);
    }

    /**
     * C07.12: Cập nhật trạng thái khách chờ (gọi khách, xếp bàn hoặc hủy).
     *
     * @return array<string, mixed>
     */
    public function updateWaitingGuest(int $id, string $status, ?int $tableId, int $actorId): array
    {
        abort_unless(in_array($status, ['called', 'seated', 'cancelled'], true), 422, 'Trạng thái khách chờ không hợp lệ.');

        return DB::transaction(function () use ($id, $status, $tableId, $actorId): array {
            $guest = DB::table('waiting_guests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($guest !== null, 404, 'Không tìm thấy khách trong danh sách chờ.');
            abort_unless(
                in_array($guest->status, ['waiting', 'called'], true),
                409,
                'Khách chờ này đã được xử lý trước đó.'
            );

            $sessionId = null;
            $orderId = null;
            if ($status === 'seated' && $tableId !== null) {
                $table = DB::table('cafe_tables')->where('id', $tableId)->whereNull('deleted_at')->lockForUpdate()->first();
                abort_unless($table !== null && (bool) $table->active, 409, 'Bàn không khả dụng.');
                abort_if(($table->capacity ?? 0) < (int) $guest->guests, 409, 'Sức chứa bàn không đủ cho '.$guest->guests.' khách.');
                abort_if(TableGroup::openSessionFor($tableId, true) !== null, 409, TableGroup::label($table->name).' đang có khách.');

                $branchId = $table->branch_id !== null ? (int) $table->branch_id : RbacService::defaultBranchId();
                $sessionId = (int) DB::table('table_sessions')->insertGetId([
                    'cafe_table_id' => $tableId,
                    'opened_by' => $actorId,
                    'session_token' => Str::random(32),
                    'guests_count' => (int) $guest->guests,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $orderId = (int) DB::table('orders')->insertGetId([
                    'order_code' => DocumentSequenceService::next('ORD', $branchId),
                    'branch_id' => $branchId,
                    'table_session_id' => $sessionId,
                    'waiter_id' => $actorId,
                    'channel' => 'dine_in',
                    'source' => 'pos',
                    'status' => 'open',
                    'deposit_amount' => 0,
                    'contact_name' => $guest->name,
                    'contact_phone' => $guest->phone,
                    'is_demo' => (bool) $table->is_demo,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('waiting_guests')->where('id', $id)->update([
                'status' => $status,
                'updated_at' => now(),
            ]);

            AuditService::record('waiting.'.$status, 'waiting_guest', $id, [
                'table_id' => $tableId,
                'table_session_id' => $sessionId,
                'order_id' => $orderId,
            ], ['status' => $guest->status], ['status' => $status], actorId: $actorId);

            return [
                'waiting_guest' => DB::table('waiting_guests')->find($id),
                'table_session_id' => $sessionId,
                'order_id' => $orderId,
            ];
        }, 3);
    }

    /**
     * C07.13: Thống kê tỷ lệ sử dụng bàn thực tế từ table_sessions & cafe_tables theo khoảng ngày.
     * Trống dữ liệu trả về has_data = false và "Chưa có dữ liệu", tuyệt đối không tạo số giả.
     *
     * @return array<string, mixed>
     */
    public function utilizationStats(?string $from, ?string $to, ?int $areaId = null): array
    {
        $start = $from !== null && $from !== '' ? CarbonImmutable::parse($from)->startOfDay() : CarbonImmutable::now()->startOfDay();
        $end = $to !== null && $to !== '' ? CarbonImmutable::parse($to)->endOfDay() : $start->endOfDay();
        if ($end->lt($start)) {
            [$start, $end] = [$end->startOfDay(), $start->endOfDay()];
        }
        abort_if($start->diffInDays($end) > 366, 422, 'Khoảng thống kê tối đa 366 ngày.');

        $tables = DB::table('cafe_tables as t')
            ->leftJoin('areas as a', 'a.id', '=', 't.area_id')
            ->where('t.active', true)
            ->where('t.is_demo', false)
            ->whereNull('t.deleted_at')
            ->when($areaId !== null, fn ($q) => $q->where('t.area_id', $areaId))
            ->orderBy('t.name')
            ->get(['t.id', 't.name', 't.capacity', 't.area_id', 'a.name as area_name']);

        $regularHours = Website::regularHours($start);
        $openSecondsPerDay = $regularHours !== null
            ? max(0, (int) $regularHours[0]->diffInSeconds($regularHours[1]))
            : 0;

        $openDays = 0;
        foreach (CarbonPeriod::create($start->startOfDay(), '1 day', $end->startOfDay()) as $day) {
            if (! Website::isClosedOn(CarbonImmutable::instance($day))) {
                $openDays++;
            }
        }

        $tableIds = $tables->pluck('id')->all();
        $now = CarbonImmutable::now();
        $effectiveCapEnd = $end->lt($now) ? $end : $now;

        $sessions = $tableIds === [] ? collect() : DB::table('table_sessions')
            ->whereIn('cafe_table_id', $tableIds)
            ->where('created_at', '<=', $end->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($start): void {
                $q->whereNull('closed_at')->orWhere('closed_at', '>=', $start->format('Y-m-d H:i:s'));
            })
            ->get(['id', 'cafe_table_id', 'guests_count', 'status', 'created_at', 'closed_at']);

        $occupiedByTable = [];
        $sessionCountByTable = [];
        $totalOccupiedSeconds = 0;

        foreach ($sessions as $session) {
            $sStart = CarbonImmutable::parse((string) $session->created_at);
            $sEnd = $session->closed_at !== null ? CarbonImmutable::parse((string) $session->closed_at) : $effectiveCapEnd;
            $clampedStart = $sStart->gt($start) ? $sStart : $start;
            $clampedEnd = $sEnd->lt($end) ? $sEnd : $end;
            $seconds = $clampedEnd->gt($clampedStart) ? (int) $clampedStart->diffInSeconds($clampedEnd) : 0;

            $tid = (int) $session->cafe_table_id;
            $occupiedByTable[$tid] = ($occupiedByTable[$tid] ?? 0) + $seconds;
            $sessionCountByTable[$tid] = ($sessionCountByTable[$tid] ?? 0) + 1;
            $totalOccupiedSeconds += $seconds;
        }

        $perTableAvailableSeconds = $openDays * $openSecondsPerDay;
        $totalAvailableSeconds = $tables->count() * $perTableAvailableSeconds;

        $hasData = $tables->isNotEmpty() && $totalAvailableSeconds > 0 && $sessions->isNotEmpty();
        $overallBasisPoints = $hasData
            ? min(10000, intdiv($totalOccupiedSeconds * 10000, $totalAvailableSeconds))
            : null;

        $byTable = $tables->map(function (object $table) use (
            $occupiedByTable,
            $sessionCountByTable,
            $perTableAvailableSeconds,
            $sessions
        ): array {
            $tid = (int) $table->id;
            $occSeconds = $occupiedByTable[$tid] ?? 0;
            $count = $sessionCountByTable[$tid] ?? 0;
            $bp = ($perTableAvailableSeconds > 0 && $sessions->isNotEmpty())
                ? min(10000, intdiv($occSeconds * 10000, $perTableAvailableSeconds))
                : null;

            return [
                'table_id' => $tid,
                'table_name' => (string) $table->name,
                'area_name' => (string) ($table->area_name ?: 'Chưa xếp khu vực'),
                'capacity' => (int) ($table->capacity ?? 0),
                'sessions_count' => $count,
                'occupied_minutes' => intdiv($occSeconds, 60),
                'available_minutes' => intdiv($perTableAvailableSeconds, 60),
                'utilization_basis_points' => $bp,
                'utilization_display' => $bp !== null ? self::formatBasisPoints($bp) : 'Chưa có dữ liệu',
            ];
        })->values()->all();

        $bookingCounts = DB::table('reservations')
            ->whereBetween('reserved_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->when($areaId !== null, fn ($q) => $q->where('area_id', $areaId))
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totalBookings = (int) $bookingCounts->sum();

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'area_id' => $areaId,
            'has_data' => $hasData,
            'tables_count' => $tables->count(),
            'sessions_count' => $sessions->count(),
            'open_days' => $openDays,
            'occupied_minutes' => intdiv($totalOccupiedSeconds, 60),
            'available_minutes' => intdiv($totalAvailableSeconds, 60),
            'utilization_basis_points' => $overallBasisPoints,
            'utilization_display' => $overallBasisPoints !== null ? self::formatBasisPoints($overallBasisPoints) : 'Chưa có dữ liệu',
            'by_table' => $byTable,
            'bookings_summary' => [
                'total' => $totalBookings,
                'pending' => (int) ($bookingCounts['pending'] ?? 0),
                'confirmed' => (int) ($bookingCounts['confirmed'] ?? 0),
                'arrived' => (int) ($bookingCounts['arrived'] ?? 0),
                'no_show' => (int) ($bookingCounts['no_show'] ?? 0),
                'cancelled' => (int) ($bookingCounts['cancelled'] ?? 0),
                'rejected' => (int) ($bookingCounts['rejected'] ?? 0),
            ],
            'areas' => DB::table('areas')->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
        ];
    }

    public static function formatBasisPoints(int $bp): string
    {
        return intdiv($bp, 100).'.'.str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT).'%';
    }

    /**
     * @param  array<int, string>  $tableNameMap
     */
    private function hydrateReservation(object $row, array $tableNameMap): object
    {
        $tableIds = $this->capacity->bookingTableIds($row);
        $tableNames = [];
        foreach ($tableIds as $tid) {
            if (isset($tableNameMap[$tid])) {
                $tableNames[] = $tableNameMap[$tid];
            } else {
                $name = DB::table('cafe_tables')->where('id', $tid)->value('name');
                if ($name !== null) {
                    $tableNames[] = (string) $name;
                }
            }
        }

        $row->table_ids = $tableIds;
        $row->table_names = $tableNames;
        $row->status_label = self::STATUS_LABELS[$row->status] ?? $row->status;

        return $row;
    }
}
