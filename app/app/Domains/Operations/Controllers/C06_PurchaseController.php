<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C06_Purchase\PurchaseAccess;
use App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseReceiptService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseReportService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseRequestService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseReturnService;
use App\Domains\Operations\Services\C06_Purchase\SupplierDebtPaymentService;
use App\Domains\Shared\DomainController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Module C06 — Quản lý mua hàng và nhập hàng (C06.01..C06.16).
 */
class C06_PurchaseController extends DomainController
{
    public function __construct(
        private readonly PurchaseRequestService $requests,
        private readonly PurchaseOrderService $orders,
        private readonly PurchaseReceiptService $receipts,
        private readonly PurchaseReturnService $returns,
        private readonly SupplierDebtPaymentService $debts,
        private readonly PurchaseReportService $reports,
    ) {}

    /**
     * C06.03, C06.15: Danh sách & lịch sử đơn mua hàng, lọc theo NCC/ngày/trạng thái.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $filters = $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $canFinance = PurchaseAccess::canViewFinance();
        $history = $this->reports->history($filters, $canFinance);
        $suggestions = $this->requests->reorderSuggestions();

        if ($request->expectsJson()) {
            return response()->json([
                'orders' => $history['orders']->values(),
                'totals' => $history['totals'],
                'suggestions_count' => $suggestions->count(),
                'can_view_finance' => $canFinance,
            ]);
        }

        return view('ops.c06.index', [
            'orders' => $history['orders'],
            'totals' => $history['totals'],
            'filters' => $filters,
            'suggestionsCount' => $suggestions->count(),
            'suppliers' => DB::table('suppliers')->orderBy('name')->get(),
            'activeSuppliers' => DB::table('suppliers')->where('active', true)->orderBy('name')->get(),
            'ingredients' => DB::table('ingredients')->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit']),
            'approvedRequests' => $this->requests->list(['status' => 'approved']),
            'access' => PurchaseAccess::matrix(),
            'canViewFinance' => $canFinance,
        ]);
    }

    /**
     * C06.01 & C06.02: Danh sách yêu cầu mua hàng và đề xuất nhập nguyên liệu sắp hết.
     */
    public function requestsIndex(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $status = $request->query('status');
        $list = $this->requests->list(['status' => is_string($status) ? $status : null]);
        $suggestions = $this->requests->reorderSuggestions();

        if ($request->expectsJson()) {
            return response()->json([
                'requests' => $list->values(),
                'suggestions' => $suggestions->values(),
            ]);
        }

        return view('ops.c06.requests', [
            'requests' => $list,
            'suggestions' => $suggestions,
            'statusFilter' => is_string($status) ? $status : '',
            'ingredients' => DB::table('ingredients')->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit']),
            'access' => PurchaseAccess::matrix(),
            'canViewFinance' => PurchaseAccess::canViewFinance(),
        ]);
    }

    /**
     * C06.01: Tạo yêu cầu mua hàng mới (idempotent).
     */
    public function requestsStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request, 'lines');

        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:255'],
            'needed_on' => ['nullable', 'date_format:Y-m-d'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
        ]);

        $result = $this->requests->create($data, (int) Auth::id(), (string) $data['request_key']);

        return $this->respond($request, $result, $result['_replayed'] ? 200 : 201, route('c06.requests.index'));
    }

    /**
     * C06.01: Phê duyệt yêu cầu mua hàng.
     */
    public function requestsApprove(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $result = $this->requests->approve($id, (int) Auth::id(), $data['note'] ?? null);

        return $this->respond($request, $result, 200, route('c06.requests.index'));
    }

    /**
     * C06.01: Từ chối yêu cầu mua hàng.
     */
    public function requestsReject(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $result = $this->requests->reject($id, (int) Auth::id(), (string) $data['reason']);

        return $this->respond($request, $result, 200, route('c06.requests.index'));
    }

    /**
     * C06.02: Đề xuất nhập nguyên liệu sắp hết (JSON hoặc view).
     */
    public function suggestions(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $suggestions = $this->requests->reorderSuggestions();

        if ($request->expectsJson()) {
            return response()->json(['suggestions' => $suggestions->values()]);
        }

        return view('ops.c06.requests', [
            'requests' => $this->requests->list(),
            'suggestions' => $suggestions,
            'statusFilter' => '',
            'ingredients' => DB::table('ingredients')->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit']),
            'access' => PurchaseAccess::matrix(),
            'canViewFinance' => PurchaseAccess::canViewFinance(),
        ]);
    }

    /**
     * C06.03, C06.09, C06.10: Tạo đơn đặt hàng nhà cung cấp nháp (chưa tăng tồn kho).
     */
    public function ordersStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->dropBlankLines($request, 'lines');

        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'purchase_request_id' => ['nullable', 'integer', 'exists:purchase_requests,id'],
            'request_key' => ['required', 'uuid'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'expected_on' => ['nullable', 'date_format:Y-m-d'],
            'discount_amount' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'shipping_cost' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'shipping_allocation' => ['nullable', 'in:allocate,separate'],
            'note' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'lines.*.total_cost' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'lines.*.unit_price' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);

        $result = $this->orders->create($data, (int) Auth::id(), (string) $data['request_key']);
        $payload = $result;
        if (! PurchaseAccess::canViewFinance()) {
            unset($payload['subtotal'], $payload['discount_amount'], $payload['shipping_cost'], $payload['grand_total']);
        }

        return $this->respond($request, $payload, $result['_replayed'] ? 200 : 201, route('c06.orders.show', $result['order_id']));
    }

    /**
     * Chi tiết đơn mua hàng, các phiếu nhận & kiểm tra chất lượng (C06.03..C06.10).
     */
    public function ordersShow(Request $request, int $id): View|JsonResponse
    {
        $this->authorizeView();
        $detail = $this->orders->find($id);
        $canFinance = PurchaseAccess::canViewFinance();

        if ($request->expectsJson()) {
            $lines = $detail['lines']->map(function (object $line) use ($canFinance): array {
                $row = (array) $line;
                if (! $canFinance) {
                    unset($row['total_cost'], $row['gross_cost'], $row['discount_allocated'], $row['shipping_allocated'], $row['received_cost']);
                }

                return $row;
            });

            $receipts = $detail['receipts']->map(function (object $doc) use ($canFinance): array {
                $row = (array) $doc;
                $row['lines'] = $doc->lines->map(function (object $dl) use ($canFinance): array {
                    $l = (array) $dl;
                    if (! $canFinance) {
                        unset($l['total_cost']);
                    }

                    return $l;
                })->values();
                if (! $canFinance) {
                    unset($row['total_cost']);
                }

                return $row;
            });

            $summary = $detail['summary'];
            if (! $canFinance) {
                unset($summary['subtotal'], $summary['discount_amount'], $summary['shipping_cost'], $summary['grand_total'], $summary['received_value']);
            }

            $orderArr = (array) $detail['order'];
            if (! $canFinance) {
                unset($orderArr['discount_amount'], $orderArr['shipping_cost'], $orderArr['subtotal_amount'], $orderArr['total_amount']);
            }

            return response()->json([
                'order' => $orderArr,
                'lines' => $lines->values(),
                'receipts' => $receipts->values(),
                'summary' => $summary,
                'can_view_finance' => $canFinance,
            ]);
        }

        return view('ops.c06.show', $detail + [
            'warehouses' => DB::table('warehouses')->where('active', true)->orderBy('name')->get(),
            'access' => PurchaseAccess::matrix(),
            'canViewFinance' => $canFinance,
        ]);
    }

    /**
     * C06.04: Phê duyệt đơn mua hàng (owner/manager, kiểm tra hạn mức). Không làm tăng tồn kho.
     */
    public function ordersApprove(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $result = $this->orders->approve($id, (int) Auth::id(), PurchaseAccess::isOwner(), $data['note'] ?? null);

        return $this->respond($request, $result, 200, route('c06.orders.show', $id));
    }

    /**
     * Hủy đơn mua nháp / chưa nhận hàng (không xóa cứng, BR-04).
     */
    public function ordersCancel(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeApprove();
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $result = $this->orders->cancel($id, (int) Auth::id(), (string) $data['reason']);

        return $this->respond($request, $result, 200, route('c06.orders.show', $id));
    }

    /**
     * C06.05..C06.08: Tạo phiếu nhận hàng đối chiếu đơn mua (nhập từng phần, QC đạt/không đạt, lô & HSD).
     */
    public function receiptsStore(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'request_key' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:200'],
            'post_now' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.purchase_order_line_id' => ['required', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.accepted_quantity' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'lines.*.rejected_quantity' => ['nullable', 'numeric', 'min:0', 'max:1000000', 'decimal:0,3'],
            'lines.*.qc_note' => ['nullable', 'string', 'max:255'],
            'lines.*.lot_code' => ['nullable', 'string', 'max:80'],
            'lines.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $data['post_now'] = $request->boolean('post_now');

        $result = $this->receipts->create($id, $data, (int) Auth::id(), (string) $data['request_key']);
        $payload = $result;
        if (! PurchaseAccess::canViewFinance()) {
            unset($payload['total_cost']);
        }

        return $this->respond($request, $payload, $result['_replayed'] ? 200 : 201, route('c06.orders.show', $id));
    }

    /**
     * C06.05, C06.06, C06.08: Ghi sổ phiếu nhận hàng -> tăng tồn kho, cập nhật giá vốn BQ, tạo lô, cập nhật PO partial/completed.
     */
    public function receiptsPost(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $result = $this->receipts->post($id, (int) Auth::id());
        $payload = $result;
        if (! PurchaseAccess::canViewFinance()) {
            unset($payload['total_cost']);
        }

        $redirectTo = $result['purchase_order_id'] !== null
            ? route('c06.orders.show', $result['purchase_order_id'])
            : route('c06.index');

        return $this->respond($request, $payload, 200, $redirectTo);
    }

    /**
     * C06.13: Danh sách phiếu trả hàng NCC & danh sách lô có thể trả.
     */
    public function returnsIndex(Request $request): View|JsonResponse
    {
        $this->authorizeView();
        $canFinance = PurchaseAccess::canViewFinance();
        $list = $this->returns->list();
        $lots = $this->returns->returnableLots();

        if ($request->expectsJson()) {
            $docs = $list->map(function (object $doc) use ($canFinance): array {
                $row = (array) $doc;
                $row['lines'] = $doc->lines->map(function (object $dl) use ($canFinance): array {
                    $l = (array) $dl;
                    if (! $canFinance) {
                        unset($l['total_cost']);
                    }

                    return $l;
                })->values();
                if (! $canFinance) {
                    unset($row['total_cost']);
                }

                return $row;
            });

            return response()->json([
                'returns' => $docs->values(),
                'returnable_lots' => $lots->values(),
            ]);
        }

        return view('ops.c06.returns', [
            'returns' => $list,
            'returnableLots' => $lots,
            'suppliers' => DB::table('suppliers')->orderBy('name')->get(),
            'access' => PurchaseAccess::matrix(),
            'canViewFinance' => $canFinance,
        ]);
    }

    /**
     * C06.13: Lập & ghi sổ phiếu trả hàng NCC theo đúng stock_lot_id gốc.
     */
    public function returnsStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'request_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:200'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.stock_lot_id' => ['required', 'integer', 'exists:stock_lots,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
        ]);

        $result = $this->returns->createAndPost($data, (int) Auth::id(), (string) $data['request_key']);
        $payload = $result;
        if (! PurchaseAccess::canViewFinance()) {
            unset($payload['total_cost']);
        }

        return $this->respond($request, $payload, $result['_replayed'] ? 200 : 201, route('c06.returns.index'));
    }

    /**
     * C06.11, C06.12, C06.14: Công nợ NCC & lịch sử thanh toán / nhận hoàn tiền (chỉ owner & accountant).
     */
    public function debtsIndex(Request $request): View|JsonResponse
    {
        $this->authorizeFinance();
        $supplierId = $request->filled('supplier_id') ? (int) $request->query('supplier_id') : null;
        $overview = $this->debts->overview($supplierId);

        if ($request->expectsJson()) {
            return response()->json([
                'suppliers' => $overview['suppliers']->values(),
                'payments' => $overview['payments']->values(),
                'totals' => $overview['totals'],
            ]);
        }

        return view('ops.c06.debts', $overview + [
            'supplierFilter' => $supplierId,
            'allSuppliers' => DB::table('suppliers')->orderBy('name')->get(),
            'access' => PurchaseAccess::matrix(),
            'canViewFinance' => true,
        ]);
    }

    /**
     * C06.11 (direction=out) & C06.14 (direction=in): Ghi nhận thanh toán công nợ hoặc nhận hoàn tiền từ NCC (chỉ owner & accountant).
     */
    public function paymentsStore(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizePayments();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'method' => ['required', 'in:cash,transfer'],
            'direction' => ['required', 'in:out,in'],
            'reference' => ['required', 'string', 'max:100'],
            'request_key' => ['required', 'uuid'],
        ]);

        $result = $this->debts->recordPayment($data, (int) Auth::id(), (string) $data['request_key']);

        return $this->respond($request, $result, $result['_replayed'] ? 200 : 201, route('c06.debts.index'));
    }

    /**
     * C06.16: Xuất báo cáo mua hàng CSV (UTF-8 BOM, ẩn giá vốn/số tiền khi thiếu quyền tài chính).
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorizeView();
        $filters = $request->only(['supplier_id', 'status', 'from', 'to', 'q']);
        $canFinance = PurchaseAccess::canViewFinance();
        $export = $this->reports->exportCsvRows($filters, $canFinance);

        $this->auditAction('purchase.exported', 'purchase_report', 0, [
            'rows' => count($export['rows']),
            'with_finance' => $canFinance,
            'filters' => $filters,
        ]);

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

    private function dropBlankLines(Request $request, string $key): void
    {
        $lines = $request->input($key);
        if (is_array($lines)) {
            $request->merge([
                $key => array_values(array_filter(
                    $lines,
                    fn ($line): bool => is_array($line) && ! empty($line['ingredient_id'])
                )),
            ]);
        }
    }

    private function authorizeView(): void
    {
        abort_unless(PurchaseAccess::canView(), 403, 'Tài khoản không có quyền truy cập phân hệ mua hàng.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeManage(): void
    {
        abort_unless(PurchaseAccess::canManage(), 403, 'Tài khoản không có quyền lập đơn mua hoặc nhận/trả hàng.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeApprove(): void
    {
        abort_unless(PurchaseAccess::canApprove(), 403, 'Chỉ chủ quán hoặc quản lý mới có quyền phê duyệt.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizeFinance(): void
    {
        abort_unless(PurchaseAccess::canViewFinance(), 403, 'Chỉ chủ quán hoặc kế toán mới có quyền xem công nợ và tài chính mua hàng.');
        $this->requireBranch($this->defaultBranchId());
    }

    private function authorizePayments(): void
    {
        abort_unless(PurchaseAccess::canManagePayments(), 403, 'Chỉ chủ quán hoặc kế toán mới có quyền ghi nhận thanh toán hoặc hoàn tiền nhà cung cấp.');
        $this->requireBranch($this->defaultBranchId());
    }
}
