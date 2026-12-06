<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D08_ExpenseIncome\FinanceCategoryService;
use App\Domains\Management\Services\D08_ExpenseIncome\FinanceReconciliationService;
use App\Domains\Management\Services\D08_ExpenseIncome\VoucherService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D08 — Quản lý thu chi (D08.01..D08.23).
 */
class D08_ExpenseIncomeController extends DomainController
{
    public function __construct(
        private readonly FinanceCategoryService $categories,
        private readonly VoucherService $vouchers,
        private readonly FinanceReconciliationService $reconciliation,
    ) {}

    /**
     * Màn hình tổng quan D08: Dòng tiền vs Kết quả kinh doanh (P&L) và phiếu cần xử lý.
     */
    public function index(Request $request): View|JsonResponse
    {
        $actor = $this->requireReadAccess();

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'fund' => ['nullable', Rule::in(['cash', 'bank'])],
        ], [
            'from_date.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
            'to_date.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
            'to_date.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
            'fund.in' => 'Quỹ tiền không hợp lệ.',
        ]);

        $summary = $this->reconciliation->summarize($filters);
        $recentVouchers = $this->vouchers->listVouchers([
            'from_date' => $summary['filters']['from_date'],
            'to_date' => $summary['filters']['to_date'],
            'fund' => $summary['filters']['fund'],
        ], 10);

        $categories = $this->categories->list(['status' => 'active'])['categories'];
        $dueRecurring = $this->vouchers->listRecurring()->where('is_due', true)->values();

        if ($request->expectsJson()) {
            return response()->json([
                'summary' => $summary,
                'recent_vouchers' => $recentVouchers->items(),
                'due_recurring_count' => $dueRecurring->count(),
            ]);
        }

        return view('admin.d08.index', [
            'summary' => $summary,
            'recentVouchers' => $recentVouchers,
            'categories' => $categories,
            'dueRecurring' => $dueRecurring,
            'funds' => VoucherService::FUNDS,
            'statuses' => VoucherService::STATUSES,
            'canFullManage' => $this->vouchers->canFullManage($actor),
            'managerLimit' => VoucherService::MANAGER_APPROVAL_LIMIT,
        ]);
    }

    /**
     * D08.01..D08.02: Danh mục khoản thu & khoản chi.
     */
    public function categories(Request $request): View|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $data = $this->categories->list($request->only(['q', 'direction', 'status']));

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $data['categories'],
                'stats' => $data['stats'],
                'in_natures' => FinanceCategoryService::IN_NATURES,
                'out_natures' => FinanceCategoryService::OUT_NATURES,
            ]);
        }

        return view('admin.d08.categories', [
            'categories' => $data['categories'],
            'stats' => $data['stats'],
            'filters' => $data['filters'],
            'directions' => FinanceCategoryService::DIRECTIONS,
            'inNatures' => FinanceCategoryService::IN_NATURES,
            'outNatures' => FinanceCategoryService::OUT_NATURES,
            'canFullManage' => $this->vouchers->canFullManage($actor),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();
        $idempotencyKey = $this->resolveIdempotencyKey($request);

        $isReplayCandidate = $idempotencyKey !== null && DB::table('idempotency_records')
            ->where('scope', 'd08.category.create')
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        $codeInput = strtoupper(trim((string) $request->input('code', '')));
        $request->merge(['code' => $codeInput]);

        $codeRules = ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]{2,40}$/'];
        if (! $isReplayCandidate) {
            $codeRules[] = Rule::unique('finance_categories', 'code');
        }

        $data = $request->validate([
            'code' => $codeRules,
            'name' => ['required', 'string', 'max:120'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'nature' => ['required', 'string', 'max:40'],
            'active' => ['nullable', 'boolean'],
        ], [
            'code.required' => 'Vui lòng nhập mã danh mục.',
            'code.regex' => 'Mã danh mục chỉ gồm chữ cái, số, dấu gạch ngang hoặc gạch dưới (2–40 ký tự).',
            'code.unique' => 'Mã danh mục thu chi đã tồn tại.',
            'name.required' => 'Vui lòng nhập tên danh mục.',
            'name.max' => 'Tên danh mục không được vượt quá 120 ký tự.',
            'direction.required' => 'Vui lòng chọn loại danh mục thu hoặc chi.',
            'direction.in' => 'Loại danh mục phải là thu (in) hoặc chi (out).',
            'nature.required' => 'Vui lòng chọn bản chất tài chính.',
        ]);

        $category = $this->categories->create($data, (int) $actor->id, $idempotencyKey);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã tạo danh mục '.$category->name.'.',
                'data' => $category,
            ], 201);
        }

        return redirect()->route('d08.categories.index')->with('success', 'Đã tạo danh mục '.$category->name.'.');
    }

    public function updateCategory(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'nature' => ['nullable', 'string', 'max:40'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Vui lòng nhập tên danh mục.',
            'direction.in' => 'Loại danh mục không hợp lệ.',
        ]);

        $category = $this->categories->update($id, $data, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật danh mục '.$category->name.'.',
                'data' => $category,
            ]);
        }

        return redirect()->route('d08.categories.index')->with('success', 'Đã cập nhật danh mục '.$category->name.'.');
    }

    public function toggleCategory(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();
        $active = $request->has('active') ? $request->boolean('active') : null;
        $category = $this->categories->toggleActive($id, (int) $actor->id, $active);

        $msg = $category->active ? 'Đã kích hoạt danh mục '.$category->name.'.' : 'Đã tạm ngừng danh mục '.$category->name.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $msg, 'data' => $category]);
        }

        return back()->with('success', $msg);
    }

    public function seedDefaultCategories(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();
        $count = $this->categories->seedDefaults((int) $actor->id);
        $msg = $count > 0
            ? 'Đã khởi tạo '.$count.' danh mục thu chi chuẩn.'
            : 'Các danh mục chuẩn đã tồn tại đầy đủ.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $msg, 'created_count' => $count]);
        }

        return back()->with('success', $msg);
    }

    /**
     * D08.03..D08.16, D08.21..D08.22: Danh sách, tạo mới & tra cứu phiếu thu/chi.
     */
    public function vouchers(Request $request): View|JsonResponse
    {
        $actor = $this->requireReadAccess();

        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'direction' => (string) $request->query('direction', ''),
            'category_code' => (string) $request->query('category_code', ''),
            'fund' => (string) $request->query('fund', ''),
            'status' => (string) $request->query('status', ''),
            'created_by' => $request->query('created_by'),
            'date_field' => (string) $request->query('date_field', 'occurred_at'),
            'from_date' => (string) $request->query('from_date', ''),
            'to_date' => (string) $request->query('to_date', ''),
        ];

        $vouchers = $this->vouchers->listVouchers($filters, 20);
        $categories = $this->categories->list(['status' => 'active'])['categories'];
        $allCategories = $this->categories->list()['categories'];
        $creators = DB::table('users')->orderBy('name')->get(['id', 'name', 'role']);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $vouchers->items(),
                'meta' => [
                    'total' => $vouchers->total(),
                    'current_page' => $vouchers->currentPage(),
                    'last_page' => $vouchers->lastPage(),
                ],
            ]);
        }

        return view('admin.d08.vouchers', [
            'vouchers' => $vouchers,
            'categories' => $categories,
            'allCategories' => $allCategories,
            'creators' => $creators,
            'filters' => $filters,
            'funds' => VoucherService::FUNDS,
            'statuses' => VoucherService::STATUSES,
            'shippingScopes' => VoucherService::SHIPPING_SCOPES,
            'docKinds' => VoucherService::DOC_KINDS,
            'canFullManage' => $this->vouchers->canFullManage($actor),
            'managerLimit' => VoucherService::MANAGER_APPROVAL_LIMIT,
            'editingVoucher' => $request->filled('edit')
                ? $this->vouchers->findVoucherOrFail((int) $request->query('edit'))
                : null,
        ]);
    }

    public function showVoucher(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $this->requireReadAccess();
        $voucher = $this->vouchers->findVoucherOrFail($id);

        if ($request->expectsJson()) {
            return response()->json(['data' => $voucher]);
        }

        return redirect()->route('d08.vouchers.index', ['q' => $voucher->voucher_code]);
    }

    public function storeVoucher(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();

        $data = $request->validate([
            'direction' => ['required', Rule::in(['in', 'out'])],
            'category_code' => ['required', 'string', 'max:40'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'fund' => ['required', Rule::in(array_keys(VoucherService::FUNDS))],
            'occurred_at' => ['nullable', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'counterparty' => ['nullable', 'string', 'max:120'],
            'expense_period' => ['nullable', 'string', 'max:30'],
            'invoice_no' => ['nullable', 'string', 'max:60'],
            'campaign_code' => ['nullable', 'string', 'max:60'],
            'equipment_name' => ['nullable', 'string', 'max:120'],
            'shipping_scope' => ['nullable', Rule::in(array_keys(VoucherService::SHIPPING_SCOPES))],
            'reason' => ['nullable', 'string', 'max:255'],
            'action' => ['nullable', Rule::in(['draft', 'submit', 'post', 'auto'])],
            'doc_kind' => ['nullable', Rule::in(array_keys(VoucherService::DOC_KINDS))],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'direction.required' => 'Vui lòng chọn loại phiếu thu hoặc chi.',
            'direction.in' => 'Loại phiếu không hợp lệ.',
            'category_code.required' => 'Vui lòng chọn danh mục thu chi.',
            'amount.required' => 'Vui lòng nhập số tiền.',
            'amount.integer' => 'Số tiền VND phải là số nguyên.',
            'amount.min' => 'Số tiền phải lớn hơn 0 ₫.',
            'fund.required' => 'Vui lòng chọn quỹ tiền.',
            'fund.in' => 'Quỹ tiền không hợp lệ.',
            'occurred_at.date' => 'Ngày phát sinh không hợp lệ.',
            'description.required' => 'Vui lòng nhập nội dung diễn giải.',
            'description.max' => 'Nội dung diễn giải tối đa 255 ký tự.',
            'attachment.mimes' => 'Chứng từ chỉ chấp nhận định dạng PDF, JPG, JPEG hoặc PNG.',
            'attachment.max' => 'Dung lượng chứng từ tối đa 5MB.',
        ]);

        $voucher = $this->vouchers->createVoucher(
            $data,
            $request->file('attachment'),
            $actor,
            $this->resolveIdempotencyKey($request),
        );

        $msg = match ($voucher->status) {
            'posted' => 'Đã tạo và ghi sổ phiếu '.$voucher->voucher_code.' ('.$voucher->amount_formatted.').',
            'pending_approval' => 'Đã lưu phiếu '.$voucher->voucher_code.' ở trạng thái chờ phê duyệt.',
            default => 'Đã lưu phiếu nháp '.$voucher->voucher_code.'.',
        };

        if ($request->expectsJson()) {
            return response()->json(['message' => $msg, 'data' => $voucher], 201);
        }

        return redirect()->route('d08.vouchers.index')->with('success', $msg);
    }

    public function updateVoucher(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();

        $data = $request->validate([
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'category_code' => ['nullable', 'string', 'max:40'],
            'amount' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
            'fund' => ['nullable', Rule::in(array_keys(VoucherService::FUNDS))],
            'occurred_at' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'counterparty' => ['nullable', 'string', 'max:120'],
            'expense_period' => ['nullable', 'string', 'max:30'],
            'invoice_no' => ['nullable', 'string', 'max:60'],
            'campaign_code' => ['nullable', 'string', 'max:60'],
            'equipment_name' => ['nullable', 'string', 'max:120'],
            'shipping_scope' => ['nullable', Rule::in(array_keys(VoucherService::SHIPPING_SCOPES))],
            'reason' => ['nullable', 'string', 'max:255'],
            'doc_kind' => ['nullable', Rule::in(array_keys(VoucherService::DOC_KINDS))],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'amount.integer' => 'Số tiền VND phải là số nguyên.',
            'amount.min' => 'Số tiền phải lớn hơn 0 ₫.',
            'attachment.mimes' => 'Chứng từ chỉ chấp nhận định dạng PDF, JPG, JPEG hoặc PNG.',
            'attachment.max' => 'Dung lượng chứng từ tối đa 5MB.',
        ]);

        $voucher = $this->vouchers->updateVoucher($id, $data, $request->file('attachment'), $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật phiếu '.$voucher->voucher_code.'.', 'data' => $voucher]);
        }

        return redirect()->route('d08.vouchers.index')->with('success', 'Đã cập nhật phiếu '.$voucher->voucher_code.'.');
    }

    public function destroyVoucher(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $this->vouchers->deleteVoucher($id, $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa phiếu nháp thành công.']);
        }

        return redirect()->route('d08.vouchers.index')->with('success', 'Đã xóa phiếu nháp.');
    }

    public function submitVoucher(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $voucher = $this->vouchers->submitVoucher($id, $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã gửi duyệt phiếu '.$voucher->voucher_code.'.', 'data' => $voucher]);
        }

        return back()->with('success', 'Đã chuyển phiếu '.$voucher->voucher_code.' sang trạng thái chờ duyệt.');
    }

    public function postVoucher(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $voucher = $this->vouchers->postVoucher($id, $actor, $this->resolveIdempotencyKey($request));

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ghi sổ phiếu '.$voucher->voucher_code.'.', 'data' => $voucher]);
        }

        return back()->with('success', 'Đã phê duyệt và ghi sổ phiếu '.$voucher->voucher_code.'.');
    }

    public function rejectVoucher(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'reason.required' => 'Vui lòng nhập lý do từ chối phiếu.',
        ]);

        $voucher = $this->vouchers->rejectVoucher($id, (string) $data['reason'], $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã từ chối phiếu '.$voucher->voucher_code.'.', 'data' => $voucher]);
        }

        return back()->with('success', 'Đã từ chối phiếu '.$voucher->voucher_code.'.');
    }

    public function reverseVoucher(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();

        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['reverse', 'adjust'])],
            'reason' => ['required', 'string', 'max:255'],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'amount' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
            'fund' => ['nullable', Rule::in(array_keys(VoucherService::FUNDS))],
            'occurred_at' => ['nullable', 'date'],
        ], [
            'reason.required' => 'Vui lòng nhập lý do đảo / điều chỉnh chứng từ.',
            'amount.integer' => 'Số tiền điều chỉnh phải là số nguyên VND.',
            'amount.min' => 'Số tiền điều chỉnh phải lớn hơn 0 ₫.',
        ]);

        $reversal = $this->vouchers->reverseVoucher($id, $data, $actor, $this->resolveIdempotencyKey($request));

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã lập chứng từ điều chỉnh '.$reversal->voucher_code.'.',
                'data' => $reversal,
            ], 201);
        }

        return back()->with('success', 'Đã lập chứng từ đảo/bù '.$reversal->voucher_code.' cho phiếu gốc.');
    }

    public function uploadAttachment(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();

        $data = $request->validate([
            'doc_kind' => ['nullable', Rule::in(array_keys(VoucherService::DOC_KINDS))],
            'title' => ['nullable', 'string', 'max:160'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'file.required' => 'Vui lòng chọn tệp chứng từ cần đính kèm.',
            'file.mimes' => 'Chứng từ chỉ hỗ trợ PDF, JPG, JPEG hoặc PNG.',
            'file.max' => 'Dung lượng tệp chứng từ không được vượt quá 5MB.',
        ]);

        $docId = $this->vouchers->attachDocument($id, $request->file('file'), $data, $actor);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã đính kèm chứng từ thành công.',
                'document_id' => $docId,
            ], 201);
        }

        return back()->with('success', 'Đã đính kèm hóa đơn/chứng từ vào phiếu.');
    }

    public function downloadDocument(int $id): BinaryFileResponse|StreamedResponse
    {
        $this->requireReadAccess();

        $doc = $this->vouchers->findAttachmentOrFail($id);
        abort_unless(Storage::disk('local')->exists((string) $doc->file_path), 404, 'Tệp chứng từ không tồn tại trên hệ thống.');

        $ext = pathinfo((string) $doc->file_path, PATHINFO_EXTENSION);
        $filename = str($doc->title)->slug().($ext ? '.'.$ext : '');

        return Storage::disk('local')->download((string) $doc->file_path, $filename);
    }

    /**
     * D08.17: Quản lý khoản thu chi định kỳ.
     */
    public function recurring(Request $request): View|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $items = $this->vouchers->listRecurring();
        $categories = $this->categories->list(['status' => 'active'])['categories'];

        if ($request->expectsJson()) {
            return response()->json(['data' => $items]);
        }

        return view('admin.d08.recurring', [
            'items' => $items,
            'categories' => $categories,
            'funds' => VoucherService::FUNDS,
            'frequencies' => VoucherService::FREQUENCIES,
            'canFullManage' => $this->vouchers->canFullManage($actor),
        ]);
    }

    public function storeRecurring(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();

        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'category_code' => ['required', 'string', 'max:40'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'fund' => ['required', Rule::in(array_keys(VoucherService::FUNDS))],
            'frequency' => ['required', Rule::in(array_keys(VoucherService::FREQUENCIES))],
            'next_due_date' => ['required', 'date'],
            'counterparty' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
        ], [
            'title.required' => 'Vui lòng nhập tên khoản định kỳ.',
            'direction.required' => 'Vui lòng chọn loại thu/chi.',
            'category_code.required' => 'Vui lòng chọn danh mục.',
            'amount.required' => 'Vui lòng nhập số tiền định kỳ.',
            'amount.integer' => 'Số tiền định kỳ phải là số nguyên VND.',
            'amount.min' => 'Số tiền định kỳ phải lớn hơn 0 ₫.',
            'frequency.required' => 'Vui lòng chọn chu kỳ lặp.',
            'next_due_date.required' => 'Vui lòng chọn ngày đến hạn tiếp theo.',
        ]);

        $item = $this->vouchers->createRecurring($data, $actor, $this->resolveIdempotencyKey($request));

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã lưu mẫu thu chi định kỳ.', 'data' => $item], 201);
        }

        return redirect()->route('d08.recurring.index')->with('success', 'Đã tạo khoản định kỳ '.$item->code.'.');
    }

    public function toggleRecurring(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFullFinance();
        $item = $this->vouchers->toggleRecurring($id, $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã cập nhật trạng thái khoản định kỳ.', 'data' => $item]);
        }

        return back()->with('success', $item->active ? 'Đã bật lại khoản định kỳ.' : 'Đã tạm ngưng khoản định kỳ.');
    }

    public function generateRecurringDraft(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $draft = $this->vouchers->generateRecurringDraft($id, $actor, $this->resolveIdempotencyKey($request));

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã sinh phiếu nháp '.$draft->voucher_code.' (chưa ghi sổ quỹ).',
                'data' => $draft,
            ], 201);
        }

        return back()->with('success', 'Đã sinh phiếu nháp '.$draft->voucher_code.' (trạng thái Nháp, chưa ghi sổ quỹ).');
    }

    public function generateDueRecurring(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireReadAccess();
        $drafts = $this->vouchers->generateDueRecurringDrafts($actor);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã sinh '.count($drafts).' phiếu nháp đến hạn.',
                'data' => $drafts,
            ], count($drafts) > 0 ? 201 : 200);
        }

        return back()->with('success', 'Đã sinh '.count($drafts).' phiếu nháp từ các khoản định kỳ đến hạn.');
    }

    /**
     * D08.05..D08.08, D08.23: Tổng hợp thu chi đối soát & báo cáo chi tiết.
     */
    public function summary(Request $request): View|JsonResponse
    {
        $actor = $this->requireReadAccess();

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'fund' => ['nullable', Rule::in(['cash', 'bank'])],
        ], [
            'from_date.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
            'to_date.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
            'to_date.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        ]);

        $summary = $this->reconciliation->summarize($filters);

        if ($request->expectsJson()) {
            return response()->json($summary);
        }

        return view('admin.d08.summary', [
            'summary' => $summary,
            'funds' => VoucherService::FUNDS,
            'canFullManage' => $this->vouchers->canFullManage($actor),
        ]);
    }

    /**
     * D08.23: Xuất CSV UTF-8 BOM chỉ gồm các chứng từ đã ghi sổ `posted`.
     */
    public function exportSummary(Request $request): StreamedResponse
    {
        $actor = $this->requireReadAccess();

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'fund' => ['nullable', Rule::in(['cash', 'bank'])],
        ]);

        $export = $this->reconciliation->exportCsvData($filters, $actor);

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $export['headers'], ',', '"', '');
            foreach ($export['rows'] as $row) {
                $safeRow = array_map(
                    fn (string $cell): string => FinanceReconciliationService::escapeCsvCell($cell),
                    $row
                );
                fputcsv($out, $safeRow, ',', '"', '');
            }
            fclose($out);
        }, $export['filename'], [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function requireActiveUser(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active),
            403,
            'Tài khoản không hợp lệ hoặc đã bị khóa.'
        );

        return $user;
    }

    private function requireReadAccess(): object
    {
        $user = $this->requireActiveUser();
        abort_unless(
            $this->vouchers->canFullManage($user) || RbacService::hasAnyRole(['manager'], $user),
            403,
            'Tài khoản không có quyền truy cập phân hệ quản lý thu chi.'
        );

        return $user;
    }

    private function requireFullFinance(): object
    {
        $user = $this->requireActiveUser();
        abort_unless(
            $this->vouchers->canFullManage($user),
            403,
            'Chức năng này chỉ dành cho Chủ quán hoặc Kế toán (finance.manage).'
        );

        return $user;
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        $raw = $request->input('request_key')
            ?? $request->input('idempotency_key')
            ?? $request->header('Idempotency-Key');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
