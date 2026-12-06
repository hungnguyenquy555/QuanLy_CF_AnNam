<?php

namespace App\Domains\Pos\Controllers;

use App\Domains\Pos\Services\B02_TableArea\AreaFloorService;
use App\Domains\Pos\Services\B02_TableArea\TableManagementService;
use App\Domains\Pos\Services\B02_TableArea\TableSessionService;
use App\Domains\Shared\DomainController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Module B02 — Table & Area Management Controller (SRS B02.01..B02.23).
 */
final class B02_TableAreaController extends DomainController
{
    public function __construct(
        private readonly AreaFloorService $areaFloor,
        private readonly TableManagementService $tables,
        private readonly TableSessionService $sessions
    ) {
    }

    /**
     * B02.10, B02.16, B02.20 — Live floor plan grouped by area/floor with status filters.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $filters = $request->validate([
            'area_id' => 'nullable|integer',
            'floor' => 'nullable|string|max:40',
            'status' => 'nullable|string|in:free,serving,pending_payment,reserved,locked,joined,inactive',
            'q' => 'nullable|string|max:60',
        ]);

        $board = $this->tables->buildBoard($branchId, $filters);

        if ($request->expectsJson()) {
            return response()->json($board);
        }

        return view('pos.b02.index', $board);
    }

    /**
     * B02.01..B02.09, B02.17..B02.19 — Management screen for areas, floors, tables, capacity, coordinates & QR.
     */
    public function manage(Request $request): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);
        $board = $this->tables->buildBoard($branchId);

        if ($request->expectsJson()) {
            return response()->json($board);
        }

        return view('pos.b02.manage', $board);
    }

    /**
     * B02.01 — Create a new area.
     */
    public function storeArea(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'code' => 'nullable|string|max:30',
            'name' => 'required|string|max:80',
            'floor' => 'nullable|string|max:40',
            'description' => 'nullable|string|max:160',
            'sort_order' => 'nullable|integer|min:0|max:10000',
        ]);

        $area = $this->areaFloor->createArea($data, $branchId);

        return $this->respond($request, 'Đã tạo khu vực '.$area->name.'.', ['area' => $area], 201);
    }

    /**
     * B02.02 — Update an area.
     */
    public function updateArea(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'code' => 'nullable|string|max:30',
            'name' => 'required|string|max:80',
            'floor' => 'nullable|string|max:40',
            'description' => 'nullable|string|max:160',
            'sort_order' => 'nullable|integer|min:0|max:10000',
        ]);

        $area = $this->areaFloor->updateArea($id, $data, $branchId);

        return $this->respond($request, 'Đã cập nhật khu vực '.$area->name.'.', ['area' => $area]);
    }

    /**
     * B02.03 — Deactivate or reactivate an area.
     */
    public function toggleArea(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $area = $this->areaFloor->toggleAreaActive($id, $branchId);
        $message = $area->active ? 'Đã kích hoạt lại khu vực '.$area->name.'.' : 'Đã ngừng sử dụng khu vực '.$area->name.'.';

        return $this->respond($request, $message, ['area' => $area]);
    }

    /**
     * B02.04 — Update floor assignments and display order for areas.
     */
    public function updateFloors(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'assignments' => 'required|array|min:1',
            'assignments.*.area_id' => 'required|integer|exists:areas,id',
            'assignments.*.floor' => 'nullable|string|max:40',
            'assignments.*.sort_order' => 'required|integer|min:0|max:10000',
        ]);

        $this->areaFloor->updateFloorLayout($data['assignments'], $branchId);

        return $this->respond($request, 'Đã cập nhật sơ đồ tầng và thứ tự khu vực.', ['updated' => count($data['assignments'])]);
    }

    /**
     * B02.05, B02.08, B02.17 — Add a new table.
     */
    public function storeTable(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'code' => 'nullable|string|max:30',
            'name' => 'required|string|max:40',
            'area_id' => 'nullable|integer|exists:areas,id',
            'capacity' => 'nullable|integer|min:1|max:100',
            'pos_x' => 'nullable|integer|min:0|max:10000',
            'pos_y' => 'nullable|integer|min:0|max:10000',
        ]);

        $table = $this->tables->createTable($data, $branchId);

        return $this->respond($request, 'Đã thêm bàn '.$table->name.' và cấp mã QR.', ['table' => $table], 201);
    }

    /**
     * B02.06, B02.08 — Edit table information without losing active session.
     */
    public function updateTable(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'code' => 'nullable|string|max:30',
            'name' => 'required|string|max:40',
            'area_id' => 'nullable|integer|exists:areas,id',
            'capacity' => 'nullable|integer|min:1|max:100',
            'pos_x' => 'nullable|integer|min:0|max:10000',
            'pos_y' => 'nullable|integer|min:0|max:10000',
        ]);

        $table = $this->tables->updateTable($id, $data, $branchId);

        return $this->respond($request, 'Đã cập nhật thông tin bàn '.$table->name.'.', ['table' => $table]);
    }

    /**
     * B02.07 — Toggle table active state.
     */
    public function toggleTable(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $table = $this->tables->toggleTableActive($id, $branchId);
        $message = $table->active ? 'Đã bật phục vụ lại bàn '.$table->name.'.' : 'Đã ngừng sử dụng bàn '.$table->name.'.';

        return $this->respond($request, $message, ['table' => $table]);
    }

    /**
     * B02.07 — Soft-delete / archive table (never hard-deletes tables with historical sessions).
     */
    public function archiveTable(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $table = $this->tables->archiveTable($id, $branchId);

        return $this->respond($request, 'Đã ngừng sử dụng và lưu trữ bàn '.$table->name.'.', ['table' => $table], redirectRoute: 'b02.manage');
    }

    /**
     * B02.09 — Save floor map coordinates (pos_x, pos_y).
     */
    public function savePositions(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'positions' => 'required|array|min:1',
            'positions.*.table_id' => 'required|integer|exists:cafe_tables,id',
            'positions.*.pos_x' => 'required|integer|min:0|max:10000',
            'positions.*.pos_y' => 'required|integer|min:0|max:10000',
        ]);

        $count = $this->tables->saveFloorMapPositions($data['positions'], $branchId);

        return $this->respond($request, 'Đã lưu vị trí sơ đồ cho '.$count.' bàn.', ['updated' => $count]);
    }

    /**
     * B02.15 — Lock a table temporarily for maintenance.
     */
    public function lockTable(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'lock_reason' => 'required|string|max:255',
        ]);

        $table = $this->tables->lockTable($id, $data['lock_reason'], $branchId);

        return $this->respond($request, 'Đã khóa tạm thời bàn '.$table->name.'.', ['table' => $table]);
    }

    /**
     * B02.15 — Unlock a locked table.
     */
    public function unlockTable(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        $table = $this->tables->unlockTable($id, $branchId);

        return $this->respond($request, 'Đã mở khóa bàn '.$table->name.'.', ['table' => $table]);
    }

    /**
     * B02.17, B02.18 — Output / download crisp SVG QR card for a table.
     */
    public function qrSvg(Request $request, int $id): Response
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);
        $payload = $this->tables->getQrPayload($id, $branchId);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($payload['svg'], 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => $disposition.'; filename="'.$payload['fileName'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * B02.18 — Printable QR page with table name, code, area, and branch info.
     */
    public function qrPrint(Request $request, int $id): View
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        return view('pos.b02.qr-print', $this->tables->getQrPayload($id, $branchId));
    }

    /**
     * B02.19 — Revoke old QR token and issue a new one.
     */
    public function regenerateQr(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $branchId = $this->resolveBranchId($request);

        $table = $this->tables->regenerateQr($id, $branchId);

        return $this->respond($request, 'Đã thu hồi mã QR cũ và cấp mã QR mới cho '.$table->name.'.', [
            'table' => $table,
        ]);
    }

    /**
     * B02.10, B02.16, B02.21, B02.22 — Table detail with active session duration, current bill, and actions.
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $detail = $this->sessions->getTableDetail($id, $branchId);

        if ($request->expectsJson()) {
            return response()->json($detail);
        }

        return view('pos.b02.show', $detail);
    }

    /**
     * B02.22 — Serving session history for a table.
     */
    public function history(Request $request, int $id): View|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $history = $this->sessions->getTableHistory($id, $branchId);

        if ($request->expectsJson()) {
            return response()->json($history);
        }

        return view('pos.b02.history', $history);
    }

    /**
     * B02.11 — Open a single active session for a table.
     */
    public function openSession(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'guests_count' => 'nullable|integer|min:1|max:100',
            'allow_over_capacity' => 'nullable|boolean',
        ]);

        $result = $this->sessions->openSession($id, $data, $branchId, $this->idempotencyKey($request));

        return $this->respond(
            $request,
            'Đã mở phiên phục vụ cho bàn.',
            $result,
            redirectUrl: route('b02.tables.show', $id)
        );
    }

    /**
     * B02.12 — Transfer active session to a free table and revoke old session QR token.
     */
    public function transfer(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'target_table_id' => 'required|integer|exists:cafe_tables,id',
        ]);

        $result = $this->sessions->transferTable($id, (int) $data['target_table_id'], $branchId, $this->idempotencyKey($request));

        return $this->respond(
            $request,
            'Đã chuyển phiên từ '.$result['from_table_name'].' sang '.$result['to_table_name'].' và thu hồi QR phiên cũ.',
            $result,
            redirectUrl: route('b02.tables.show', $result['to_table_id'])
        );
    }

    /**
     * B02.13 (join) — Join free tables onto this table's session.
     */
    public function join(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'table_ids' => 'required|array|min:1|max:10',
            'table_ids.*' => 'integer|distinct|exists:cafe_tables,id',
        ]);

        $result = $this->sessions->joinTables($id, $data['table_ids'], $branchId, $this->idempotencyKey($request));

        return $this->respond(
            $request,
            'Đã ghép bàn vào chung phiên phục vụ.',
            $result,
            redirectUrl: route('b02.tables.show', $result['host_table_id'])
        );
    }

    /**
     * B02.13 (merge) — Merge another serving table into target serving table.
     */
    public function merge(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'target_table_id' => 'required|integer|exists:cafe_tables,id',
            'keep_joined' => 'nullable|boolean',
        ]);

        $result = $this->sessions->mergeTables(
            $id,
            (int) $data['target_table_id'],
            $branchId,
            (bool) ($data['keep_joined'] ?? false),
            $this->idempotencyKey($request)
        );

        return $this->respond(
            $request,
            'Đã gộp phiên và hóa đơn sang bàn đích.',
            $result,
            redirectUrl: route('b02.tables.show', $result['target_table_id'])
        );
    }

    /**
     * B02.14 (unjoin) — Detach a joined table back to free.
     */
    public function unjoin(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier', 'waiter']);
        $branchId = $this->resolveBranchId($request);

        $result = $this->sessions->unjoinTable($id, $branchId, $this->idempotencyKey($request));

        return $this->respond(
            $request,
            'Đã tách bàn ra khỏi nhóm ghép.',
            $result,
            redirectUrl: route('b02.tables.show', $result['host_table_id'] ?: $id)
        );
    }

    /**
     * B02.14 (split) — Split selected items/quantities to another free table without duplicating value.
     */
    public function split(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'target_table_id' => 'required|integer|exists:cafe_tables,id',
            'items' => 'required|array|min:1',
            'items.*.order_item_id' => 'required|integer|exists:order_items,id',
            'items.*.quantity' => 'nullable|integer|min:1|max:500',
        ]);

        $result = $this->sessions->splitTable(
            $id,
            (int) $data['target_table_id'],
            $data['items'],
            $branchId,
            $this->idempotencyKey($request)
        );

        return $this->respond(
            $request,
            'Đã tách món sang bàn mới thành công.',
            $result,
            redirectUrl: route('b02.tables.show', $result['target_table_id'])
        );
    }

    /**
     * B02.23 — Close session and release table.
     */
    public function closeSession(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'approved_exception' => 'nullable|boolean',
            'exception_reason' => 'nullable|string|max:255',
        ]);

        $result = $this->sessions->closeSession($id, $data, $branchId, $this->idempotencyKey($request));

        return $this->respond(
            $request,
            'Đã đóng phiên và giải phóng bàn.',
            $result,
            redirectRoute: 'b02.index'
        );
    }

    /**
     * B02.20 — Assign a reservation to a table.
     */
    public function assignReservation(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $branchId = $this->resolveBranchId($request);

        $data = $request->validate([
            'cafe_table_id' => 'required|integer|exists:cafe_tables,id',
        ]);

        $reservation = $this->tables->assignReservation($id, (int) $data['cafe_table_id'], $branchId);

        return $this->respond(
            $request,
            'Đã gán lịch đặt bàn '.$reservation->code.' vào bàn.',
            ['reservation' => $reservation]
        );
    }

    private function resolveBranchId(Request $request): int
    {
        $user = Auth::guard('web')->user();
        $requested = $request->integer('branch_id');
        $branchId = $requested > 0
            ? $requested
            : (int) ($user?->branch_id ?: $this->defaultBranchId());
        $this->requireBranch($branchId);

        return $branchId;
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = $request->header('X-Idempotency-Key')
            ?: ($request->input('idempotency_key') ?: $request->input('request_key'));

        return $key !== null ? (string) $key : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(
        Request $request,
        string $message,
        array $payload = [],
        int $status = 200,
        ?string $redirectRoute = null,
        ?string $redirectUrl = null
    ): RedirectResponse|JsonResponse {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message] + $payload, $status);
        }

        if ($redirectUrl !== null) {
            return redirect($redirectUrl)->with('success', $message);
        }

        if ($redirectRoute !== null) {
            return redirect()->route($redirectRoute)->with('success', $message);
        }

        return back()->with('success', $message);
    }
}
