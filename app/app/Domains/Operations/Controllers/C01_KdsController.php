<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C01_Kds\KdsBoardService;
use App\Domains\Operations\Services\C01_Kds\KdsReportService;
use App\Domains\Operations\Services\C01_Kds\KdsStationService;
use App\Domains\Operations\Services\C01_Kds\KdsWorkflowService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Module C01 — Quản lý pha chế KDS (SRS C01.01..C01.24).
 */
final class C01_KdsController extends DomainController
{
    private const MANAGER_ROLES = ['owner', 'manager'];

    public function __construct(
        private readonly KdsBoardService $board,
        private readonly KdsWorkflowService $workflow,
        private readonly KdsReportService $reports,
        private readonly KdsStationService $stations
    ) {}

    /**
     * C01.01..C01.10, C01.16, C01.17, C01.20 — Màn hình pha chế.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireBoardAccess();
        $data = $request->validate(['station' => 'nullable|string|max:30']);
        $board = $this->board->board($data['station'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['data' => $board]);
        }

        return view('ops.c01.index', $board + [
            'canOperate' => RbacService::allowed('kitchen.operate'),
            'canServe' => $this->canServe(),
            'canManage' => RbacService::hasAnyRole(self::MANAGER_ROLES),
            'ingredients' => DB::table('ingredients')->where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * C01.01, C01.03 — Trạng thái rút gọn để thăm dò và tải lại khi kết nối lại.
     */
    public function sync(Request $request): JsonResponse
    {
        $this->requireBoardAccess();
        $data = $request->validate(['since' => 'nullable|integer|min:0']);

        return response()->json($this->board->syncState(isset($data['since']) ? (int) $data['since'] : null));
    }

    /**
     * C01.11 — Bắt đầu pha một món (trừ kho đúng một lần).
     */
    public function start(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');

        return $this->respond($request, $this->workflow->start($itemId, $this->key($request)));
    }

    public function startBatch(Request $request, int $batchId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');

        return $this->respond($request, $this->workflow->startBatch($batchId, $this->key($request)));
    }

    /**
     * C01.12, C01.14 — Pha xong một món và báo phục vụ.
     */
    public function complete(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');

        return $this->respond($request, $this->workflow->complete($itemId, $this->key($request)));
    }

    /**
     * C01.13 — Pha xong toàn bộ món đang pha của một lượt.
     */
    public function completeBatch(Request $request, int $batchId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');

        return $this->respond($request, $this->workflow->completeBatch($batchId, $this->key($request)));
    }

    /**
     * C01.15 — Xác nhận đã giao món cho khách.
     */
    public function serve(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        abort_unless($this->canServe(), 403, 'Tài khoản không có quyền xác nhận giao món.');

        return $this->respond($request, $this->workflow->serve($itemId, $this->key($request)));
    }

    /**
     * C01.21 — Pha lại món, trừ kho bổ sung một lần cho mỗi yêu cầu.
     */
    public function remake(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->respond($request, $this->workflow->reprepare($itemId, trim($data['reason']), $this->key($request)));
    }

    /**
     * C01.18, C01.19 — Báo không thể làm món / hết nguyên liệu.
     */
    public function issue(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');
        $data = $request->validate([
            'type' => 'required|in:unable,out_of_stock',
            'reason' => 'required|string|max:200',
            'ingredient_id' => 'nullable|integer|exists:ingredients,id',
            'mark_sold_out' => 'nullable|boolean',
        ]);
        $payload = [
            'type' => $data['type'],
            'reason' => trim($data['reason']),
            'ingredient_id' => isset($data['ingredient_id']) ? (int) $data['ingredient_id'] : null,
            'mark_sold_out' => $request->boolean('mark_sold_out'),
        ];

        return $this->respond($request, $this->workflow->reportIssue($itemId, $payload, $this->key($request)));
    }

    /**
     * Quản lý đóng sự cố sau khi đã thay/hủy món.
     */
    public function resolve(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::MANAGER_ROLES);
        $data = $request->validate(['note' => 'required|string|max:200']);
        $this->workflow->resolveIssue($itemId, trim($data['note']));

        return $this->respond($request, ['resource_id' => $itemId, 'message' => 'Đã đóng sự cố của món.']);
    }

    /**
     * C01.10 — Quản lý đổi độ ưu tiên, bắt buộc lý do.
     */
    public function priority(Request $request, int $itemId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::MANAGER_ROLES);
        $data = $request->validate([
            'priority' => 'required|integer|min:0|max:9',
            'reason' => 'required|string|max:200',
        ]);
        $this->workflow->setPriority($itemId, (int) $data['priority'], trim($data['reason']));

        return $this->respond($request, ['resource_id' => $itemId, 'priority' => (int) $data['priority'], 'message' => 'Đã đổi độ ưu tiên.']);
    }

    /**
     * C01.16 — Pha chế xác nhận đã đọc thông báo thay đổi món.
     */
    public function acknowledge(Request $request, int $historyId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('kitchen.operate');
        $created = $this->workflow->acknowledgeChange($historyId);

        return $this->respond($request, ['resource_id' => $historyId, 'acknowledged' => true, 'created' => $created, 'message' => 'Đã xác nhận đọc thay đổi.']);
    }

    /**
     * C01.09 — Danh sách và cấu hình quầy pha chế.
     */
    public function stations(Request $request): View|JsonResponse
    {
        $this->requireRoles(self::MANAGER_ROLES);
        $list = $this->stations->all();

        if ($request->expectsJson()) {
            return response()->json(['data' => $list]);
        }

        return view('ops.c01.stations', ['stations' => $list]);
    }

    public function saveStation(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::MANAGER_ROLES);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => 'required|string|max:80',
            'sla_minutes' => 'required|integer|min:1|max:240',
            'active' => 'nullable|boolean',
        ]);
        $station = $this->stations->save([
            'code' => $data['code'],
            'name' => $data['name'],
            'sla_minutes' => (int) $data['sla_minutes'],
            'active' => $request->has('active') ? $request->boolean('active') : true,
        ]);

        return $this->respond($request, ['resource_id' => (int) $station->id, 'code' => $station->code, 'message' => 'Đã lưu quầy '.$station->name.'.'], route('c01.stations'));
    }

    /**
     * C01.22 — Lịch sử pha chế.
     */
    public function history(Request $request): View|JsonResponse
    {
        $this->requirePermission('kitchen.operate');
        $filters = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'q' => 'nullable|string|max:80',
            'event' => 'nullable|string|in:'.implode(',', array_keys(KdsReportService::EVENT_LABELS)),
            'actor_id' => 'nullable|integer',
        ]);
        $range = $this->reports->range($filters['from'] ?? null, $filters['to'] ?? null);
        $rows = $this->reports->history($range['from'], $range['to'], $filters);

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows]);
        }

        return view('ops.c01.history', [
            'rows' => $rows,
            'filters' => $filters,
            'range' => $range,
            'staff' => DB::table('users')->where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * C01.23, C01.24 — Thống kê thời gian và số lượng món.
     */
    public function stats(Request $request): View|JsonResponse
    {
        $this->requirePermission('reports.view');
        $filters = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        $range = $this->reports->range($filters['from'] ?? null, $filters['to'] ?? null);
        $stats = $this->reports->stats($range['from'], $range['to']);

        if ($request->expectsJson()) {
            return response()->json(['data' => $stats]);
        }

        return view('ops.c01.stats', ['stats' => $stats, 'range' => $range, 'canOpenBoard' => $this->canOpenBoard()]);
    }

    private function requireBoardAccess(): void
    {
        abort_unless($this->canOpenBoard(), 403, 'Tài khoản không có quyền xem màn hình pha chế.');
    }

    private function canOpenBoard(): bool
    {
        return RbacService::allowed('kitchen.operate') || RbacService::allowed('kitchen.serve');
    }

    /**
     * Service staff (kitchen.serve) and front-of-house managers/cashiers may hand a ready line to the guest.
     */
    private function canServe(): bool
    {
        return RbacService::allowed('kitchen.serve') || RbacService::hasAnyRole(['manager', 'cashier']);
    }

    private function key(Request $request): string
    {
        $data = $request->validate(['request_key' => 'required|string|max:100']);

        return $data['request_key'];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(Request $request, array $result, ?string $redirect = null): RedirectResponse|JsonResponse
    {
        $message = (string) ($result['message'] ?? 'Đã cập nhật.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result]);
        }

        return ($redirect ? redirect($redirect) : back())->with('success', $message);
    }
}
