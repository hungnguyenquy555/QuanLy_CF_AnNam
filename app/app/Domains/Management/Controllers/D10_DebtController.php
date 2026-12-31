<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D10_Debt\DebtReportService;
use App\Domains\Management\Services\D10_Debt\DebtService;
use App\Domains\Management\Services\D10_Debt\SupplierPayableService;
use App\Domains\Shared\DomainController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D10 — Quản lý công nợ (D10.01..D10.12). Chỉ Chủ quán và Kế toán (debts.manage).
 */
class D10_DebtController extends DomainController
{
    private const AMOUNT_RULES = ['required', 'integer', 'min:1', 'max:100000000000'];

    private const MESSAGES = [
        'kind.required' => 'Vui lòng chọn loại công nợ.',
        'kind.in' => 'Loại công nợ không hợp lệ.',
        'party_name.required' => 'Vui lòng nhập tên khách hàng / đối tác.',
        'party_name.max' => 'Tên đối tác tối đa 120 ký tự.',
        'amount.required' => 'Vui lòng nhập số tiền.',
        'amount.integer' => 'Số tiền phải là số nguyên VND.',
        'amount.min' => 'Số tiền phải lớn hơn 0.',
        'amount.max' => 'Số tiền vượt giới hạn cho phép.',
        'due_on.date_format' => 'Hạn thanh toán phải theo định dạng YYYY-MM-DD.',
        'term_days.integer' => 'Số ngày điều khoản phải là số nguyên.',
        'term_days.min' => 'Số ngày điều khoản không được âm.',
        'term_days.max' => 'Số ngày điều khoản tối đa 365.',
        'note.required' => 'Vui lòng nhập số chứng từ / căn cứ phát sinh.',
        'note.max' => 'Nội dung tối đa 255 ký tự.',
        'customer_id.exists' => 'Khách hàng không tồn tại.',
        'order_id.exists' => 'Đơn hàng không tồn tại.',
        'document_ref.max' => 'Số chứng từ tối đa 60 ký tự.',
        'method.required' => 'Vui lòng chọn phương thức thanh toán.',
        'method.in' => 'Phương thức thanh toán không hợp lệ.',
        'reason.required' => 'Vui lòng nhập lý do.',
        'reason.max' => 'Lý do tối đa 255 ký tự.',
        'reference.required' => 'Vui lòng nhập số hóa đơn / chứng từ thanh toán.',
        'reference.max' => 'Số chứng từ tối đa 100 ký tự.',
        'request_key.required' => 'Thiếu khóa chống trùng lặp.',
        'request_key.uuid' => 'Khóa chống trùng lặp phải là UUID.',
        'request_key.max' => 'Khóa chống trùng lặp không hợp lệ.',
        'warning_days.integer' => 'Số ngày cảnh báo phải là số nguyên.',
        'warning_days.min' => 'Số ngày cảnh báo tối thiểu 1.',
        'warning_days.max' => 'Số ngày cảnh báo tối đa 90.',
        'party_type.required' => 'Vui lòng chọn loại đối tác.',
        'party_type.in' => 'Loại đối tác không hợp lệ.',
        'party.required' => 'Vui lòng chọn đối tác cần đối chiếu.',
        'from.required' => 'Vui lòng chọn ngày bắt đầu kỳ.',
        'from.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
        'to.required' => 'Vui lòng chọn ngày kết thúc kỳ.',
        'to.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
        'to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        'type.in' => 'Loại báo cáo xuất không hợp lệ.',
    ];

    public function __construct(
        private readonly DebtService $debts,
        private readonly DebtReportService $reports,
        private readonly SupplierPayableService $suppliers,
    ) {}

    /**
     * D10.01, D10.08, D10.09: Tổng quan công nợ, danh sách phải thu/phải trả và cảnh báo.
     */
    public function index(Request $request): View|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $filters = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(DebtService::KINDS))],
            'status' => ['nullable', Rule::in(array_keys(DebtService::STATUSES))],
            'q' => ['nullable', 'string', 'max:120'],
            'warning_days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ], self::MESSAGES);

        $debts = $this->debts->list($filters);
        $openItems = $this->reports->openItems();
        $alerts = $this->reports->alerts(isset($filters['warning_days']) ? (int) $filters['warning_days'] : null, null, $openItems);
        $aging = $this->reports->agingSummary(null, $openItems);

        if ($request->expectsJson()) {
            return response()->json(['data' => $debts->values(), 'alerts' => $alerts, 'aging' => $aging]);
        }

        return view('admin.d10.index', [
            'debts' => $debts,
            'alerts' => $alerts,
            'aging' => $aging,
            'filters' => $filters,
            'kinds' => DebtService::KINDS,
            'statuses' => DebtService::STATUSES,
            'buckets' => DebtReportService::AGING_BUCKETS,
            'canApprove' => DebtService::canApprove($actor),
        ]);
    }

    /**
     * D10.01, D10.03, D10.07: Ghi nhận khoản phải thu / phải trả.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(DebtService::KINDS))],
            'party_name' => ['required', 'string', 'max:120'],
            'amount' => self::AMOUNT_RULES,
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'term_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'note' => ['required', 'string', 'max:255'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'document_ref' => ['nullable', 'string', 'max:60'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $debt = $this->debts->create($data, $actor, (string) $data['request_key']);
        $message = $debt->status === 'open'
            ? 'Đã ghi nhận công nợ #'.$debt->id.'.'
            : 'Đã ghi nhận công nợ #'.$debt->id.', đang chờ Chủ quán duyệt.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $debt], 201);
        }

        return redirect()->route('d10.debts.show', $debt->id)->with('success', $message);
    }

    /**
     * D10.10: Chi tiết và lịch sử công nợ.
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $debt = $this->debts->find($id);
        $history = $this->debts->history($id);

        if ($request->expectsJson()) {
            return response()->json(['data' => $debt, 'history' => $history]);
        }

        return view('admin.d10.show', [
            'debt' => $debt,
            'history' => $history,
            'methods' => DebtService::METHODS,
            'canApprove' => DebtService::canApprove($actor),
        ]);
    }

    public function approve(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $debt = $this->debts->approve($id, $actor);

        return $this->respond($request, 'Đã duyệt công nợ #'.$id.'.', $debt);
    }

    public function reject(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], self::MESSAGES);
        $debt = $this->debts->reject($id, (string) $data['reason'], $actor);

        return $this->respond($request, 'Đã từ chối công nợ #'.$id.'.', $debt);
    }

    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], self::MESSAGES);
        $debt = $this->debts->cancel($id, (string) $data['reason'], $actor);

        return $this->respond($request, 'Đã hủy công nợ #'.$id.'.', $debt);
    }

    /**
     * D10.07: Thiết lập / gia hạn thời hạn thanh toán.
     */
    public function dueDate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate([
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'term_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'reason' => ['required', 'string', 'max:255'],
        ], self::MESSAGES);
        $debt = $this->debts->setDueDate($id, $data, $actor);

        return $this->respond($request, 'Đã cập nhật hạn thanh toán công nợ #'.$id.'.', $debt);
    }

    /**
     * D10.05, D10.06: Ghi nhận thanh toán công nợ (toàn phần / từng phần).
     */
    public function pay(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate([
            'amount' => self::AMOUNT_RULES,
            'method' => ['required', Rule::in(array_keys(DebtService::METHODS))],
            'note' => ['nullable', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->debts->pay($id, $data, $actor, (string) $data['request_key']);
        $debt = $result['debt'];
        $message = 'Đã ghi nhận thanh toán '.DebtReportService::formatVnd((int) $data['amount'])
            .'. Dư nợ còn lại: '.$debt->remaining_formatted.'.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'data' => $debt,
                'payment_id' => $result['payment_id'],
                'replayed' => $result['replayed'],
            ], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('d10.debts.show', $id)->with('success', $message);
    }

    public function reversePayment(Request $request, int $id, int $paymentId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $debt = $this->debts->reversePayment($id, $paymentId, (string) $data['reason'], $actor, (string) $data['request_key']);

        return $this->respond($request, 'Đã đảo thanh toán #'.$paymentId.'.', $debt, 201);
    }

    /**
     * D10.02, D10.04: Khoản phải trả nhà cung cấp theo phiếu nhập đã post và hạn trả.
     */
    public function suppliers(Request $request): View|JsonResponse
    {
        $this->requireDebtAccess();
        $overview = $this->suppliers->overview();

        if ($request->expectsJson()) {
            return response()->json($overview);
        }

        return view('admin.d10.suppliers', ['overview' => $overview]);
    }

    /**
     * D10.10: Lịch sử công nợ một nhà cung cấp.
     */
    public function supplier(Request $request, int $supplierId): View|JsonResponse
    {
        $this->requireDebtAccess();
        $detail = $this->suppliers->detail($supplierId);

        if ($request->expectsJson()) {
            return response()->json($detail);
        }

        return view('admin.d10.supplier', ['detail' => $detail, 'methods' => DebtService::METHODS]);
    }

    /**
     * D10.05, D10.06: Thanh toán công nợ NCC qua luồng C06 (không vượt dư nợ).
     */
    public function paySupplier(Request $request, int $supplierId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireDebtAccess();
        $data = $request->validate([
            'amount' => self::AMOUNT_RULES,
            'method' => ['required', Rule::in(array_keys(DebtService::METHODS))],
            'reference' => ['required', 'string', 'max:100'],
            'request_key' => ['required', 'uuid'],
        ], self::MESSAGES);

        $result = $this->suppliers->pay($supplierId, $data, (int) $actor->id, (string) $data['request_key']);
        $message = $result['message'].' Dư nợ còn lại: '.DebtReportService::formatVnd((int) $result['balance_after']).'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['_replayed'] ? 200 : 201);
        }

        return redirect()->route('d10.suppliers.show', $supplierId)->with('success', $message);
    }

    /**
     * D10.11: Bảng đối chiếu công nợ theo đối tác / kỳ.
     */
    public function reconciliation(Request $request): View|JsonResponse
    {
        $this->requireDebtAccess();
        $result = null;
        if ($request->filled('party')) {
            $data = $request->validate([
                'party_type' => ['required', Rule::in(array_keys(DebtReportService::PARTY_TYPES))],
                'party' => ['required', 'string', 'max:120'],
                'from' => ['required', 'date_format:Y-m-d'],
                'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ], self::MESSAGES);
            $result = $this->reports->reconcile($data['party_type'], $data['party'], $data['from'], $data['to']);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $result]);
        }

        return view('admin.d10.reconciliation', [
            'result' => $result,
            'partyTypes' => DebtReportService::PARTY_TYPES,
            'partyOptions' => $this->reports->partyOptions(),
            'input' => [
                'party_type' => (string) $request->input('party_type', 'receivable'),
                'party' => (string) $request->input('party', ''),
                'from' => (string) $request->input('from', now()->startOfMonth()->toDateString()),
                'to' => (string) $request->input('to', now()->toDateString()),
            ],
        ]);
    }

    /**
     * D10.12: Xuất CSV số dư & tuổi nợ hoặc các khoản thanh toán.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->requireDebtAccess();
        $data = $request->validate(['type' => ['nullable', Rule::in(['balances', 'payments'])]], self::MESSAGES);
        $export = $this->reports->exportData((string) ($data['type'] ?? 'balances'));

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $export['headers'], ',', '"', '');
            foreach ($export['rows'] as $row) {
                fputcsv($out, array_map(fn (string $cell): string => DebtReportService::escapeCsvCell($cell), $row), ',', '"', '');
            }
            fclose($out);
        }, $export['filename'], ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function requireDebtAccess(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active) && DebtService::canManage($user),
            403,
            'Chức năng quản lý công nợ chỉ dành cho Chủ quán hoặc Kế toán.'
        );

        return $user;
    }

    private function respond(Request $request, string $message, object $debt, int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $debt], $status);
        }

        return redirect()->route('d10.debts.show', $debt->id)->with('success', $message);
    }
}
