<?php

declare(strict_types=1);

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C07_BookingOps\BookingCapacityService;
use App\Domains\Operations\Services\C07_BookingOps\BookingDepositService;
use App\Domains\Operations\Services\C07_BookingOps\BookingQueryService;
use App\Domains\Operations\Services\C07_BookingOps\BookingWorkflowService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Module C07 — Quản lý đặt bàn và tiếp nhận khách (SRS C07.01..C07.13).
 */
final class C07_BookingOpsController extends DomainController
{
    /** @var list<string> */
    private const RECEPTION_ROLES = ['owner', 'manager', 'cashier', 'waiter'];

    /** @var list<string> */
    private const COUNTER_ROLES = ['owner', 'manager', 'cashier'];

    /** @var list<string> */
    private const MANAGER_ROLES = ['owner', 'manager'];

    public function __construct(
        private readonly BookingQueryService $queries,
        private readonly BookingCapacityService $capacity,
        private readonly BookingWorkflowService $workflow,
        private readonly BookingDepositService $deposits,
    ) {}

    /**
     * C07.01, C07.06, C07.12: Bảng điều phối đặt bàn, yêu cầu từ website và danh sách khách chờ.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);

        $filters = $request->validate([
            'view' => 'nullable|in:day,week',
            'date' => 'nullable|date_format:Y-m-d',
            'area_id' => 'nullable|integer|exists:areas,id',
            'status' => ['nullable', Rule::in(array_keys(BookingQueryService::STATUS_LABELS))],
            'q' => 'nullable|string|max:80',
        ]);

        $data = $this->queries->schedule($filters);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => [
                    'view' => $data['view'],
                    'date' => $data['date'],
                    'filters' => $data['filters'],
                    'reservations' => $data['reservations']->values(),
                    'pending' => $data['pending']->values(),
                    'week_days' => $data['weekDays'],
                    'waiting_guests' => $data['waitingGuests']->values(),
                    'capacity' => $data['capacity'],
                    'duration_minutes' => $data['durationMinutes'],
                    'buffer_minutes' => $data['bufferMinutes'],
                ],
            ]);
        }

        return view('ops.c07.index', $data + [
            'canDecide' => RbacService::hasAnyRole(self::COUNTER_ROLES),
            'canRefundDeposit' => RbacService::hasAnyRole(self::MANAGER_ROLES),
        ]);
    }

    /**
     * Chi tiết một lịch đặt bàn.
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);
        $data = $this->queries->detail($id);

        if ($request->expectsJson()) {
            return response()->json(['data' => $data]);
        }

        return view('ops.c07.show', $data + [
            'canDecide' => RbacService::hasAnyRole(self::COUNTER_ROLES),
            'canRefundDeposit' => RbacService::hasAnyRole(self::MANAGER_ROLES),
        ]);
    }

    /**
     * C07.03: Kiểm tra sức chứa của quán theo khu vực và khung giờ.
     */
    public function capacity(Request $request): JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);
        $data = $request->validate([
            'reserved_at' => 'nullable|date',
            'area_id' => 'nullable|integer|exists:areas,id',
        ]);

        $at = isset($data['reserved_at']) && $data['reserved_at'] !== ''
            ? CarbonImmutable::parse((string) $data['reserved_at'])
            : CarbonImmutable::now();
        $areaId = isset($data['area_id']) ? (int) $data['area_id'] : null;

        return response()->json(['data' => $this->capacity->capacityOverview($at, $areaId)]);
    }

    /**
     * C07.02: Tạo đặt bàn trực tiếp tại quầy (idempotent).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);

        $data = $request->validate([
            'name' => 'required|string|max:80',
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 .-]{8,20}$/'],
            'email' => 'nullable|email|max:160',
            'reserved_at' => 'required|date',
            'guests' => 'required|integer|min:1|max:100',
            'area_id' => 'nullable|integer|exists:areas,id',
            'cafe_table_id' => 'nullable|integer|exists:cafe_tables,id',
            'table_ids' => 'nullable|array',
            'table_ids.*' => 'integer|exists:cafe_tables,id',
            'deposit_required' => 'nullable|integer|min:0|max:1000000000',
            'note' => 'nullable|string|max:300',
            'staff_request_key' => 'nullable|string|max:100',
            'request_key' => 'nullable|string|max:100',
        ], [
            'name.required' => 'Vui lòng nhập tên khách.',
            'phone.required' => 'Vui lòng nhập số điện thoại.',
            'phone.regex' => 'Số điện thoại chưa đúng định dạng.',
            'reserved_at.required' => 'Vui lòng chọn thời gian đặt bàn.',
            'guests.required' => 'Vui lòng nhập số khách.',
        ]);

        $key = $this->resolveIdempotencyKey($request, 'staff_request_key');
        $result = $this->workflow->createAtCounter($data, $key, (int) Auth::id());
        $reservation = $result['reservation'];
        $replayed = (bool) ($result['_replayed'] ?? false);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $replayed ? 'Đã trả lại lịch đặt bàn đã tạo trước đó.' : 'Đã tạo lịch đặt bàn tại quầy.',
                'data' => $reservation,
                '_replayed' => $replayed,
            ], 201);
        }

        return redirect()->route('c07.show', (int) $reservation->id)
            ->with('success', 'Đã tạo lịch đặt bàn '.$reservation->code.'.');
    }

    /**
     * C07.04: Xác nhận đặt bàn nguyên tử, chống đặt trùng bàn cùng khung giờ.
     */
    public function confirm(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'cafe_table_id' => 'nullable|integer|exists:cafe_tables,id',
            'table_ids' => 'nullable|array',
            'table_ids.*' => 'integer|exists:cafe_tables,id',
            'staff_note' => 'nullable|string|max:255',
            'request_key' => 'nullable|string|max:100',
        ]);

        $tableIds = $this->extractTableIds($data);
        $key = $request->header('Idempotency-Key') ?: ($data['request_key'] ?? null);
        $result = $this->workflow->confirm(
            $id,
            $tableIds,
            $data['staff_note'] ?? null,
            is_string($key) ? $key : null,
            (int) Auth::id()
        );

        return $this->respond($request, $result, 'Đã xác nhận đặt bàn.', 200, $id);
    }

    /**
     * C07.04: Từ chối đặt bàn kèm lý do.
     */
    public function reject(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'staff_note' => 'required|string|max:255',
        ], [
            'staff_note.required' => 'Vui lòng nhập lý do từ chối đặt bàn.',
        ]);

        $reservation = $this->workflow->reject($id, $data['staff_note'], (int) Auth::id());

        return $this->respond($request, ['reservation' => $reservation], 'Đã từ chối yêu cầu đặt bàn.', 200, $id);
    }

    /**
     * C07.05: Phân bổ một hoặc nhiều bàn đủ sức chứa cho booking.
     */
    public function assignTables(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'cafe_table_id' => 'nullable|integer|exists:cafe_tables,id',
            'table_ids' => 'nullable|array|min:1',
            'table_ids.*' => 'integer|distinct|exists:cafe_tables,id',
        ]);

        $tableIds = $this->extractTableIds($data);
        $result = $this->workflow->assignTables($id, $tableIds, (int) Auth::id());

        return $this->respond($request, $result, 'Đã phân bổ bàn cho lịch đặt.', 200, $id);
    }

    /**
     * C07.08: Thay đổi thời gian/số khách/khu vực đặt bàn.
     */
    public function reschedule(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'reserved_at' => 'required|date',
            'guests' => 'nullable|integer|min:1|max:100',
            'area_id' => 'nullable|integer|exists:areas,id',
            'clear_tables' => 'nullable|boolean',
            'reason' => 'nullable|string|max:255',
        ]);

        $result = $this->workflow->reschedule(
            $id,
            CarbonImmutable::parse((string) $data['reserved_at']),
            isset($data['guests']) ? (int) $data['guests'] : null,
            isset($data['area_id']) ? (int) $data['area_id'] : null,
            $request->has('area_id'),
            $request->boolean('clear_tables'),
            $data['reason'] ?? null,
            (int) Auth::id()
        );

        return $this->respond($request, $result, 'Đã cập nhật thời gian đặt bàn.', 200, $id);
    }

    /**
     * C07.09: Hủy đặt bàn (giải phóng bàn, xử lý cọc theo quyền).
     */
    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'reason' => 'required|string|max:255',
            'deposit_action' => ['nullable', Rule::in(['keep', 'refund', 'forfeit'])],
            'refund_method' => ['nullable', Rule::in(BookingDepositService::ALLOWED_METHODS)],
            'request_key' => 'nullable|string|max:100',
        ], [
            'reason.required' => 'Vui lòng nhập lý do hủy đặt bàn.',
        ]);

        $result = $this->workflow->cancel(
            $id,
            $data['reason'],
            (string) ($data['deposit_action'] ?? 'keep'),
            $data['refund_method'] ?? null,
            $data['request_key'] ?? null,
            Auth::user(),
            false
        );

        return $this->respond($request, $result, 'Đã hủy đặt bàn và giải phóng bàn.', 200, $id);
    }

    /**
     * C07.09: Hủy / đóng cưỡng bức (chỉ owner/manager).
     */
    public function forceCancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::MANAGER_ROLES);

        $data = $request->validate([
            'reason' => 'required|string|max:255',
            'deposit_action' => ['nullable', Rule::in(['keep', 'refund', 'forfeit'])],
            'refund_method' => ['nullable', Rule::in(BookingDepositService::ALLOWED_METHODS)],
            'request_key' => 'nullable|string|max:100',
        ], [
            'reason.required' => 'Vui lòng nhập lý do đóng cưỡng bức.',
        ]);

        $result = $this->workflow->cancel(
            $id,
            $data['reason'],
            (string) ($data['deposit_action'] ?? 'keep'),
            $data['refund_method'] ?? null,
            $data['request_key'] ?? null,
            Auth::user(),
            true
        );

        return $this->respond($request, $result, 'Đã đóng cưỡng bức lịch đặt bàn.', 200, $id);
    }

    /**
     * C07.10: Ghi nhận khách đã đến (check-in), mở phiên bàn và tạo đơn hàng áp dụng tiền cọc.
     */
    public function checkIn(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);

        $data = $request->validate([
            'cafe_table_id' => 'nullable|integer|exists:cafe_tables,id',
            'table_ids' => 'nullable|array',
            'table_ids.*' => 'integer|distinct|exists:cafe_tables,id',
            'request_key' => 'nullable|string|max:100',
        ]);

        $key = $request->header('Idempotency-Key') ?: ($data['request_key'] ?? null);
        $result = $this->workflow->checkIn(
            $id,
            $this->extractTableIds($data),
            is_string($key) ? $key : null,
            (int) Auth::id()
        );

        return $this->respond($request, $result, 'Đã nhận khách, mở phiên phục vụ và tạo đơn tại bàn.', 200, $id);
    }

    /**
     * C07.11: Ghi nhận khách không đến (no_show), giải phóng bàn và xử lý cọc.
     */
    public function noShow(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'reason' => 'nullable|string|max:255',
            'deposit_action' => ['nullable', Rule::in(['forfeit', 'keep'])],
        ]);

        $result = $this->workflow->markNoShow(
            $id,
            $data['reason'] ?? null,
            (string) ($data['deposit_action'] ?? 'forfeit'),
            (int) Auth::id()
        );

        return $this->respond($request, $result, 'Đã ghi nhận khách không đến và giải phóng bàn.', 200, $id);
    }

    /**
     * C07.07: Thu tiền đặt cọc cho lịch đặt bàn.
     */
    public function collectDeposit(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::COUNTER_ROLES);

        $data = $request->validate([
            'amount' => 'required|integer|min:1|max:1000000000',
            'method' => ['required', Rule::in(BookingDepositService::ALLOWED_METHODS)],
            'reference' => 'nullable|string|max:80',
            'deposit_required' => 'nullable|integer|min:0|max:1000000000',
            'request_key' => 'nullable|string|max:100',
        ]);

        $key = $this->resolveIdempotencyKey($request, 'request_key');
        $result = $this->deposits->collect(
            $id,
            (int) $data['amount'],
            (string) $data['method'],
            $data['reference'] ?? null,
            isset($data['deposit_required']) ? (int) $data['deposit_required'] : null,
            $key,
            (int) Auth::id()
        );

        $statusCode = ($result['_replayed'] ?? false) ? 200 : 201;

        return $this->respond($request, $result, 'Đã ghi nhận tiền đặt cọc.', $statusCode, $id);
    }

    /**
     * C07.07: Hoàn tiền đặt cọc (chỉ owner và manager).
     */
    public function refundDeposit(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::MANAGER_ROLES);

        $data = $request->validate([
            'amount' => 'required|integer|min:1|max:1000000000',
            'method' => ['required', Rule::in(BookingDepositService::ALLOWED_METHODS)],
            'reason' => 'required|string|max:255',
            'request_key' => 'nullable|string|max:100',
        ], [
            'reason.required' => 'Vui lòng nhập lý do hoàn tiền cọc.',
        ]);

        $key = $this->resolveIdempotencyKey($request, 'request_key');
        $result = $this->deposits->refund(
            $id,
            (int) $data['amount'],
            (string) $data['method'],
            (string) $data['reason'],
            $key,
            (int) Auth::id()
        );

        return $this->respond($request, $result, 'Đã hoàn tiền đặt cọc.', 200, $id);
    }

    /**
     * C07.12: Thêm khách vào danh sách chờ.
     */
    public function waitingStore(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);

        $data = $request->validate([
            'name' => 'required|string|max:80',
            'phone' => 'nullable|string|max:25',
            'guests' => 'required|integer|min:1|max:100',
        ], [
            'name.required' => 'Vui lòng nhập tên khách chờ.',
            'guests.required' => 'Vui lòng nhập số khách.',
        ]);

        $guest = $this->queries->addWaitingGuest($data, (int) Auth::id());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã thêm khách vào danh sách chờ.', 'data' => $guest], 201);
        }

        return redirect()->route('c07.index')->with('success', 'Đã thêm '.$guest->name.' vào danh sách chờ.');
    }

    /**
     * C07.12: Cập nhật trạng thái khách chờ (gọi khách, xếp bàn, hủy).
     */
    public function waitingUpdate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);

        $data = $request->validate([
            'status' => ['required', Rule::in(['called', 'seated', 'cancelled'])],
            'cafe_table_id' => 'nullable|integer|exists:cafe_tables,id',
        ]);

        $result = $this->queries->updateWaitingGuest(
            $id,
            (string) $data['status'],
            isset($data['cafe_table_id']) ? (int) $data['cafe_table_id'] : null,
            (int) Auth::id()
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật danh sách khách chờ.', 'data' => $result]);
        }

        return redirect()->route('c07.index')->with('success', 'Đã cập nhật trạng thái khách chờ.');
    }

    /**
     * C07.13: Thống kê tỷ lệ sử dụng bàn thực tế theo khoảng ngày.
     */
    public function stats(Request $request): View|JsonResponse
    {
        $this->requireRoles(self::RECEPTION_ROLES);

        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'area_id' => 'nullable|integer|exists:areas,id',
        ]);

        $stats = $this->queries->utilizationStats(
            $data['from'] ?? null,
            $data['to'] ?? null,
            isset($data['area_id']) ? (int) $data['area_id'] : null
        );

        if ($request->expectsJson()) {
            return response()->json(['data' => $stats]);
        }

        return view('ops.c07.stats', $stats);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function extractTableIds(array $data): array
    {
        $ids = [];
        if (! empty($data['table_ids']) && is_array($data['table_ids'])) {
            foreach ($data['table_ids'] as $id) {
                if ((int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        if (! empty($data['cafe_table_id'])) {
            $single = (int) $data['cafe_table_id'];
            if ($single > 0 && ! in_array($single, $ids, true)) {
                $ids[] = $single;
            }
        }

        return array_values(array_unique($ids));
    }

    private function resolveIdempotencyKey(Request $request, string $field): string
    {
        $raw = $request->header('Idempotency-Key') ?: $request->input($field) ?: $request->input('request_key');
        $key = is_string($raw) ? trim($raw) : '';
        abort_if($key === '' || strlen($key) > 100, 422, 'Thiếu hoặc sai định dạng khóa chống trùng lặp (request_key).');

        return $key;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(
        Request $request,
        array $data,
        string $message,
        int $status,
        int $bookingId
    ): RedirectResponse|JsonResponse {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $data], $status);
        }

        return redirect()->route('c07.show', $bookingId)->with('success', $message);
    }
}
