<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C04_Inventory\ProductionService;
use App\Domains\Operations\Services\C04_Inventory\StockDocumentService;
use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
use App\Domains\Operations\Services\C04_Inventory\StocktakeScheduleService;
use App\Domains\Operations\Services\C04_Inventory\StocktakeService;
use App\Domains\Operations\Services\C04_Inventory\WarehouseService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Module C04 — Quản lý kho: warehouses, balances, stock documents, stocktakes & adjustments, alerts, production, statistics, export.
 */
class C04_InventoryController extends DomainController
{
    public function __construct(
        private readonly WarehouseService $warehouses,
        private readonly StockQueryService $query,
        private readonly StockDocumentService $documents,
        private readonly StocktakeService $stocktakes,
        private readonly ProductionService $production,
        private readonly StocktakeScheduleService $schedules,
    ) {}

    /**
     * C04.02, C04.16..C04.19: balances and alerts.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $filters = $request->only(['warehouse_id', 'q']);
        $balances = $this->query->balances($filters);
        $alerts = $this->query->alerts();
        $canCost = $this->canViewCost();

        if ($request->expectsJson()) {
            return response()->json([
                'balances' => $balances['rows']->map(fn (object $row): array => $this->balanceJson($row, $canCost))->values(),
                'total_value' => $canCost ? $balances['totals']['value'] : null,
                'alerts' => [
                    'low' => $alerts['low']->values(),
                    'over' => $alerts['over']->values(),
                    'expiring' => $alerts['expiring']->map(fn (object $lot): array => $this->lotJson($lot, $canCost))->values(),
                    'expired' => $alerts['expired']->map(fn (object $lot): array => $this->lotJson($lot, $canCost))->values(),
                    'expiry_days' => $alerts['expiry_days'],
                ],
            ]);
        }

        return view('ops.c04.index', [
            'balances' => $balances,
            'alerts' => $alerts,
            'warehouses' => $this->query->activeWarehouses(),
            'filters' => $filters,
            'canCost' => $canCost,
            'canManage' => $this->canManage(),
            'canApprove' => $this->canApprove(),
        ]);
    }

    /**
     * C04.01: warehouse list.
     */
    public function warehouseIndex(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $list = $this->warehouses->list();
        if ($request->expectsJson()) {
            return response()->json(['warehouses' => $list->values()]);
        }

        return view('ops.c04.warehouses', [
            'warehouses' => $list,
            'branches' => $this->warehouses->branches(),
            'canApprove' => $this->canApprove(),
        ]);
    }

    public function warehouseStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate($this->warehouseRules());
        $data['is_default'] = $request->boolean('is_default');
        $created = $this->warehouses->create($data);

        return $this->respond($request, ['warehouse' => $created, 'message' => 'Đã tạo kho "'.$created->name.'".'], 201);
    }

    public function warehouseUpdate(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate($this->warehouseRules());
        $data['is_default'] = $request->boolean('is_default');
        $updated = $this->warehouses->update($id, $data);

        return $this->respond($request, ['warehouse' => $updated, 'message' => 'Đã cập nhật kho "'.$updated->name.'".']);
    }

    public function warehouseToggle(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:255']]);
        $warehouse = $this->warehouses->setActive($id, $request->boolean('active'), $data['reason'] ?? null);

        return $this->respond($request, [
            'warehouse' => $warehouse,
            'message' => ($warehouse->active ? 'Đã mở lại kho "' : 'Đã ngừng kho "').$warehouse->name.'".',
        ]);
    }

    /**
     * C04.03, C04.04, C04.09, C04.20..C04.22: documents list and create form.
     */
    public function documentIndex(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $filters = $request->only(['kind', 'status', 'warehouse_id']);
        $list = $this->documents->list($filters);
        if ($request->expectsJson()) {
            return response()->json(['documents' => $list->values()]);
        }

        return view('ops.c04.documents', [
            'documents' => $list,
            'filters' => $filters,
            'warehouses' => $this->query->activeWarehouses(),
            'ingredients' => DB::table('ingredients')->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit']),
            'suppliers' => DB::table('suppliers')->orderBy('name')->get(['id', 'name']),
            'canManage' => $this->canManage(),
            'canCost' => $this->canViewCost(),
            'presetKind' => (string) $request->query('kind', 'receipt'),
        ]);
    }

    public function documentShow(Request $request, int $id): View|JsonResponse
    {
        $this->authorizeView();
        $detail = $this->documents->find($id);
        $canCost = $this->canViewCost();
        if ($request->expectsJson()) {
            $lines = $detail['lines']->map(function (object $line) use ($canCost): array {
                $row = (array) $line;
                if (! $canCost) {
                    unset($row['total_cost']);
                }

                return $row;
            });

            return response()->json(['document' => $detail['document'], 'lines' => $lines->values()]);
        }

        return view('ops.c04.document', $detail + [
            'canCost' => $canCost,
            'canManage' => $this->canManage(),
            'canApprove' => $this->canApprove(),
        ]);
    }

    public function documentStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request, 'lines');
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(StockDocumentService::KINDS))],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'target_warehouse_id' => ['required_if:kind,transfer', 'nullable', 'integer', 'different:warehouse_id', 'exists:warehouses,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'reason' => ['required', 'string', 'max:150'],
            'purpose' => ['required_if:kind,internal', 'nullable', 'string', 'max:60'],
            'reference' => ['nullable', 'string', 'max:40'],
            'request_key' => ['required', 'uuid'],
            'post_now' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'lines.*.total_cost' => ['required_if:kind,receipt', 'nullable', 'integer', 'min:0', 'max:10000000000'],
            'lines.*.stock_lot_id' => ['nullable', 'integer', 'exists:stock_lots,id'],
            'lines.*.lot_code' => ['nullable', 'string', 'max:80'],
            'lines.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $data['post_now'] = $request->boolean('post_now');
        $result = $this->documents->create($data, (int) Auth::id(), $this->canApprove());

        return $this->respond($request, $result, $result['replayed'] ? 200 : 201, route('c04.documents.show', $result['document_id']));
    }

    public function documentPost(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        return $this->respond($request, $this->documents->post($id, $this->canApprove()));
    }

    public function documentCancel(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $this->documents->cancel($id, $data['reason']);

        return $this->respond($request, ['document_id' => $id, 'status' => 'cancelled', 'message' => 'Đã hủy phiếu nháp #'.$id.'.']);
    }

    public function documentReverse(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['reason' => ['required', 'string', 'max:150']]);

        return $this->respond($request, $this->documents->reverse($id, $data['reason']));
    }

    /**
     * C04.19: dispose an expired (or damaged) lot through a posted "hàng hỏng" document.
     */
    public function lotDispose(Request $request, int $lotId): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:150'],
            'request_key' => ['required', 'uuid'],
        ]);
        $lot = DB::table('stock_lots')->find($lotId);
        $alreadyRequested = DB::table('stock_documents')->where('request_key', $data['request_key'])->exists();
        abort_unless($lot && ($alreadyRequested || (int) $lot->quantity_milli > 0), 404, 'Lô không còn tồn.');
        $result = $this->documents->create([
            'kind' => 'damaged',
            'warehouse_id' => (int) $lot->warehouse_id,
            'reason' => 'Hủy lô '.$lot->code.': '.$data['reason'],
            'request_key' => $data['request_key'],
            'post_now' => true,
            'lines' => [[
                'ingredient_id' => (int) $lot->ingredient_id,
                'quantity' => bcdiv((string) $lot->quantity_milli, '1000', 3),
                'stock_lot_id' => $lotId,
            ]],
        ], (int) Auth::id(), $this->canApprove());

        return $this->respond($request, $result);
    }

    /**
     * C04.08, C04.10..C04.14: stocktake sessions and adjustment proposals.
     */
    public function stocktakeIndex(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $list = $this->stocktakes->list();
        $schedules = $this->schedules->list();
        if ($request->expectsJson()) {
            return response()->json(['stocktakes' => $list->values(), 'schedules' => $schedules->values()]);
        }

        return view('ops.c04.stocktakes', [
            'stocktakes' => $list,
            'schedules' => $schedules,
            'warehouses' => $this->query->activeWarehouses(),
            'categories' => DB::table('ingredients')->where('active', true)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            'ingredients' => DB::table('ingredients')->where('active', true)->orderBy('name')->get(['id', 'name', 'unit']),
            'canManage' => $this->canManage(),
            'canApprove' => $this->canApprove(),
            'canCost' => $this->canViewCost(),
        ]);
    }

    public function stocktakeShow(Request $request, int $id): View|JsonResponse
    {
        $this->authorizeView();
        $detail = $this->stocktakes->find($id);
        $canCost = $this->canViewCost();
        if ($request->expectsJson()) {
            return response()->json([
                'stocktake' => $detail['stocktake'],
                'lines' => $detail['lines']->map(function (object $line) use ($canCost): array {
                    $row = (array) $line;
                    if (! $canCost) {
                        unset($row['value_delta'], $row['avg_cost']);
                    }

                    return $row;
                })->values(),
            ]);
        }

        return view('ops.c04.stocktake', $detail + [
            'canManage' => $this->canManage(),
            'canApprove' => $this->canApprove(),
            'canCost' => $canCost,
        ]);
    }

    public function stocktakeStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'kind' => ['required', 'in:periodic,adhoc'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'category' => ['nullable', 'string', 'max:60'],
            'reason' => ['required_if:kind,adhoc', 'nullable', 'string', 'max:200'],
            'request_key' => ['required', 'uuid'],
        ]);
        $result = $this->stocktakes->open($data, (int) Auth::id());

        return $this->respond($request, $result + ['message' => 'Đã mở phiên kiểm kê.'], $result['replayed'] ? 200 : 201, route('c04.stocktakes.show', $result['stocktake_id']));
    }

    /**
     * C04.10: periodic stocktake schedule; the daily job cafe:stocktakes-open-due opens the sessions.
     */
    public function scheduleStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'frequency' => ['required', 'in:daily,weekly,monthly'],
            'day_of_period' => ['nullable', 'integer', 'min:1', 'max:28'],
            'category' => ['nullable', 'string', 'max:60'],
        ]);
        $id = $this->schedules->create($data, (int) Auth::id());

        return $this->respond($request, ['schedule_id' => $id, 'message' => 'Đã tạo lịch kiểm kê định kỳ.'], 201);
    }

    public function scheduleDeactivate(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $this->schedules->deactivate($id, (int) Auth::id());

        return $this->respond($request, ['schedule_id' => $id, 'active' => false, 'message' => 'Đã tắt lịch kiểm kê.']);
    }

    public function adjustmentStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request, 'lines');
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'reason' => ['required', 'string', 'max:200'],
            'request_key' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'lines.*.change' => ['required', 'numeric', 'not_in:0', 'min:-1000000', 'max:1000000', 'decimal:0,3'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);
        $result = $this->stocktakes->proposeAdjustment($data, (int) Auth::id());

        return $this->respond($request, $result + ['message' => 'Đã gửi đề nghị điều chỉnh tồn, chờ quản lý duyệt.'], $result['replayed'] ? 200 : 201, route('c04.stocktakes.show', $result['stocktake_id']));
    }

    public function stocktakeCount(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'counts' => ['required', 'array', 'min:1'],
            'counts.*.counted' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,3'],
            'counts.*.note' => ['nullable', 'string', 'max:255'],
        ]);
        $updated = $this->stocktakes->recordCounts($id, $data['counts']);

        return $this->respond($request, ['stocktake_id' => $id, 'updated' => $updated, 'message' => 'Đã lưu số đếm '.$updated.' dòng.']);
    }

    public function stocktakeSubmit(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->stocktakes->submit($id);

        return $this->respond($request, ['stocktake_id' => $id, 'status' => 'submitted', 'message' => 'Đã gửi đề nghị điều chỉnh chênh lệch.']);
    }

    public function stocktakeApprove(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $result = $this->stocktakes->approve($id, (int) Auth::id());

        return $this->respond($request, $result + [
            'status' => 'posted',
            'message' => $result['replayed'] ? 'Phiên đã được duyệt trước đó.' : 'Đã duyệt và ghi sổ '.$result['posted_lines'].' dòng chênh lệch.',
        ]);
    }

    public function stocktakeReject(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $this->stocktakes->reject($id, (int) Auth::id(), $data['reason']);

        return $this->respond($request, ['stocktake_id' => $id, 'status' => 'rejected', 'message' => 'Đã từ chối đề nghị.']);
    }

    /**
     * C04.15: movement history.
     */
    public function movements(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $filters = $request->validate([
            'ingredient_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $history = $this->query->history($filters);
        $canCost = $this->canViewCost();
        if ($request->expectsJson()) {
            return response()->json(['movements' => $history->map(function (object $row) use ($canCost): array {
                $data = (array) $row;
                if (! $canCost) {
                    unset($data['unit_cost'], $data['value']);
                }

                return $data;
            })->values()]);
        }

        return view('ops.c04.movements', [
            'movements' => $history,
            'filters' => $filters,
            'warehouses' => DB::table('warehouses')->orderBy('name')->get(),
            'ingredients' => DB::table('ingredients')->orderBy('name')->get(['id', 'name']),
            'canCost' => $canCost,
        ]);
    }

    /**
     * C04.05..C04.07, C04.23..C04.27: kitchen stock flow, consumption and valuation.
     */
    public function reports(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $range = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $canCost = $this->canViewCost();
        $consumption = $this->query->consumption($range['from'] ?? null, $range['to'] ?? null);
        $kitchen = $this->query->kitchenFlow();
        $valuation = $canCost ? $this->query->valuation() : null;

        if ($request->expectsJson()) {
            return response()->json([
                'consumption' => $canCost ? $consumption : $this->stripCost($consumption),
                'kitchen' => $kitchen,
                'valuation' => $valuation,
            ]);
        }

        return view('ops.c04.reports', [
            'consumption' => $consumption,
            'kitchen' => $kitchen,
            'valuation' => $valuation,
            'canCost' => $canCost,
            'canManage' => $this->canManage(),
            'producible' => $this->production->producible(),
            'warehouses' => $this->query->activeWarehouses(),
        ]);
    }

    /**
     * C04.25: produce a semi-finished ingredient.
     */
    public function produce(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'note' => ['nullable', 'string', 'max:100'],
            'request_key' => ['required', 'uuid'],
        ]);
        $result = $this->production->produce($data, $data['request_key'], (int) Auth::id());
        if (! $this->canViewCost()) {
            unset($result['total_cost']);
        }

        return $this->respond($request, $result, ($result['_replayed'] ?? false) ? 200 : 201);
    }

    /**
     * C04.18: configure expiry warning days.
     */
    public function expirySettings(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:365']]);
        $days = $this->query->setExpiryDays((int) $data['days']);

        return $this->respond($request, ['expiry_days' => $days, 'message' => 'Đã đặt cảnh báo trước hạn '.$days.' ngày.']);
    }

    /**
     * C04.28: CSV export (balances, lots, movements), cost columns only with inventory.cost_view.
     */
    public function export(Request $request, string $type): StreamedResponse
    {
        $this->authorizeView();
        $filters = $request->only(['warehouse_id', 'ingredient_id', 'type', 'from', 'to', 'q']);
        $export = $this->query->exportRows($type, $filters, $this->canViewCost());
        $this->auditAction('inventory.exported', 'inventory_report', 0, ['type' => $type, 'rows' => count($export['rows']), 'filters' => $filters]);

        return response()->streamDownload(function () use ($export): void {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $export['header']);
            foreach ($export['rows'] as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, $export['filename'], ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, array $payload, int $status = 200, ?string $redirectTo = null): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json($payload, $status);
        }
        $redirect = $redirectTo !== null ? redirect()->to($redirectTo) : back();

        return $redirect->with('success', (string) ($payload['message'] ?? 'Đã lưu.'));
    }

    /**
     * Remove form rows left empty (no ingredient chosen) before validation.
     */
    private function dropBlankLines(Request $request, string $key): void
    {
        $lines = $request->input($key);
        if (is_array($lines)) {
            $request->merge([$key => array_values(array_filter($lines, fn ($line): bool => is_array($line) && ! empty($line['ingredient_id'])))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function balanceJson(object $row, bool $canCost): array
    {
        $data = [
            'ingredient_id' => (int) $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'unit' => $row->unit,
            'on_hand_milli' => (int) $row->on_hand_milli,
            'reserved_milli' => $row->reserved_view_milli,
            'available_milli' => (int) $row->available_milli,
            'expired_milli' => (int) $row->expired_milli,
            'per_warehouse' => $row->per_warehouse,
        ];
        if ($canCost) {
            $data['avg_cost'] = (string) $row->avg_cost;
            $data['value'] = (int) $row->value;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function lotJson(object $lot, bool $canCost): array
    {
        $data = [
            'lot_id' => (int) $lot->id,
            'code' => $lot->code,
            'ingredient_id' => (int) $lot->ingredient_id,
            'ingredient_name' => $lot->ingredient_name,
            'warehouse_name' => $lot->warehouse_name,
            'expires_on' => $lot->expires_on,
            'quantity_milli' => (int) $lot->quantity_milli,
        ];
        if ($canCost) {
            $data['value'] = (int) $lot->value;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $consumption
     * @return array<string, mixed>
     */
    private function stripCost(array $consumption): array
    {
        $strip = function (array $line): array {
            foreach (array_keys(StockQueryService::CONSUMPTION_BUCKETS) as $bucket) {
                if (isset($line[$bucket]) && is_array($line[$bucket])) {
                    unset($line[$bucket]['cost']);
                }
            }

            return $line;
        };
        $consumption['rows'] = $consumption['rows']->map($strip)->values();
        $consumption['totals'] = $strip($consumption['totals']);

        return $consumption;
    }

    /**
     * @return array<string, list<string>>
     */
    private function warehouseRules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer'],
            'is_default' => ['nullable', 'boolean'],
        ];
    }

    private function canViewCost(): bool
    {
        return RbacService::allowed('inventory.cost_view');
    }

    private function canManage(): bool
    {
        return RbacService::hasAnyRole(['manager', 'warehouse']) && RbacService::allowed('inventory.manage');
    }

    private function canApprove(): bool
    {
        return RbacService::hasAnyRole(['manager']) && RbacService::allowed('inventory.manage');
    }

    private function authorizeView(): void
    {
        $this->requireRoles(['owner', 'manager', 'warehouse', 'accountant']);
        abort_unless(
            RbacService::allowed('inventory.view') || RbacService::allowed('inventory.cost_view'),
            403,
            'Tài khoản không có quyền xem kho.'
        );
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeManage(): void
    {
        $this->requireRoles(['owner', 'manager', 'warehouse']);
        $this->requirePermission('inventory.manage');
        $this->requireBranch($this->defaultBranchId());
    }

    /**
     * Approvals (loss posting, stocktake/adjustment approval, reversal, warehouse setup) are reserved for managers and the owner.
     */
    private function authorizeApprove(): void
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('inventory.manage');
        $this->requireBranch($this->defaultBranchId());
    }
}
