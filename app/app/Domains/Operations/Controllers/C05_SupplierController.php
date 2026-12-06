<?php

namespace App\Domains\Operations\Controllers;

use App\Domains\Operations\Services\C05_Supplier\SupplierAccess;
use App\Domains\Operations\Services\C05_Supplier\SupplierDebtService;
use App\Domains\Operations\Services\C05_Supplier\SupplierQuoteService;
use App\Domains\Operations\Services\C05_Supplier\SupplierService;
use App\Domains\Shared\DomainController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Module C05 — Quản lý nhà cung cấp (C05.01..C05.13).
 *
 * Server-side RBAC enforced on every action:
 * - Basic supplier management: owner, manager, warehouse.
 * - Debts, bank/payment details, detailed purchase cost/value, payments: ONLY owner & accountant.
 */
class C05_SupplierController extends DomainController
{
    public function __construct(
        private readonly SupplierService $suppliers,
        private readonly SupplierQuoteService $quotes,
        private readonly SupplierDebtService $debts,
    ) {}

    /**
     * C05.01..C05.03: Danh sách nhà cung cấp & bộ lọc.
     */
    public function index(Request $request): View|JsonResponse
    {
        SupplierAccess::requireView();

        $access = SupplierAccess::matrix();
        $listing = $this->suppliers->list(
            $request->only(['q', 'status', 'ingredient_id']),
            includeFinance: $access['finance'],
        );

        if ($request->expectsJson()) {
            return response()->json([
                'access' => $access,
                'stats' => $listing['stats'],
                'data' => $listing['suppliers'],
            ]);
        }

        return view('ops.c05.index', [
            'access' => $access,
            'suppliers' => $listing['suppliers'],
            'stats' => $listing['stats'],
            'filters' => $listing['filters'],
            'ingredients' => DB::table('ingredients')->orderBy('name')->get(['id', 'code', 'name', 'unit', 'purchase_unit', 'purchase_factor']),
        ]);
    }

    /**
     * C05.01: Thêm nhà cung cấp mới (mã duy nhất).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $rawKey = $request->header('Idempotency-Key') ?: $request->input('request_key');
        $idempotencyKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;

        $isReplayCandidate = $idempotencyKey !== null && DB::table('idempotency_records')
            ->where('scope', 'c05.supplier.create')
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        $data = $this->validateSupplier($request, ignoreId: null, ignoreUnique: $isReplayCandidate);
        $supplier = $this->suppliers->create($data, $idempotencyKey);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã thêm nhà cung cấp '.$supplier->name.'.',
                'data' => $supplier,
            ], 201);
        }

        return redirect()
            ->route('c05.show', $supplier->id)
            ->with('success', 'Đã thêm nhà cung cấp '.$supplier->name.'.');
    }

    /**
     * C05.02..C05.11, C05.13: Chi tiết hồ sơ nhà cung cấp (ẩn trường tài chính/ngân hàng nếu không có quyền).
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        SupplierAccess::requireView();

        $access = SupplierAccess::matrix();
        $detail = $this->suppliers->detail($id, includeFinance: $access['finance']);

        if ($request->expectsJson()) {
            return response()->json([
                'access' => $access,
                'data' => $detail,
            ]);
        }

        return view('ops.c05.show', $detail + [
            'access' => $access,
            'allIngredients' => DB::table('ingredients')->orderBy('name')->get(['id', 'code', 'name', 'unit', 'purchase_unit', 'purchase_factor']),
            'documentKinds' => SupplierService::DOCUMENT_KINDS,
        ]);
    }

    /**
     * C05.02: Cập nhật thông tin cơ bản (địa chỉ, mã số thuế, ghi chú...).
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $this->validateSupplier($request, ignoreId: $id);
        $supplier = $this->suppliers->update($id, $data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật nhà cung cấp '.$supplier->name.'.',
                'data' => $supplier,
            ]);
        }

        return redirect()
            ->route('c05.show', $id)
            ->with('success', 'Đã cập nhật nhà cung cấp '.$supplier->name.'.');
    }

    /**
     * C05.03: Ngừng hợp tác với nhà cung cấp (vô hiệu mua mới, giữ nguyên lịch sử đơn & công nợ).
     */
    public function deactivate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $supplier = $this->suppliers->setActive($id, false, $data['reason'] ?? null);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã chuyển nhà cung cấp '.$supplier->name.' sang trạng thái ngừng hợp tác.',
                'data' => $supplier,
            ]);
        }

        return back()->with('success', 'Đã chuyển nhà cung cấp '.$supplier->name.' sang trạng thái ngừng hợp tác.');
    }

    /**
     * C05.03: Kích hoạt lại nhà cung cấp.
     */
    public function activate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $supplier = $this->suppliers->setActive($id, true);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã kích hoạt hợp tác lại với nhà cung cấp '.$supplier->name.'.',
                'data' => $supplier,
            ]);
        }

        return back()->with('success', 'Đã kích hoạt hợp tác lại với nhà cung cấp '.$supplier->name.'.');
    }

    /**
     * C05.03: Xóa cứng NCC chưa phát sinh chứng từ; trả 409 nếu đã có đơn mua/nhập/thanh toán/báo giá.
     */
    public function destroy(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $this->suppliers->delete($id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa nhà cung cấp thành công.']);
        }

        return redirect()->route('c05.index')->with('success', 'Đã xóa nhà cung cấp thành công.');
    }

    /**
     * C05.04: Thêm / cập nhật đầu mối liên hệ của NCC.
     */
    public function saveContact(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $request->validate([
            'contact_id' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'role' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:160'],
            'is_primary' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Vui lòng nhập họ tên đầu mối liên hệ.',
            'email.email' => 'Địa chỉ email không hợp lệ.',
        ]);

        $contact = $this->suppliers->saveContact($id, $data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã lưu đầu mối liên hệ.',
                'data' => $contact,
            ], 201);
        }

        return back()->with('success', 'Đã lưu đầu mối liên hệ.');
    }

    /**
     * C05.04: Xóa đầu mối liên hệ của NCC.
     */
    public function deleteContact(Request $request, int $id, string $contactId): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $this->suppliers->deleteContact($id, $contactId);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa đầu mối liên hệ.']);
        }

        return back()->with('success', 'Đã xóa đầu mối liên hệ.');
    }

    /**
     * C05.04: Cập nhật thông tin ngân hàng được bảo vệ — CHỈ owner / accountant.
     */
    public function updateBank(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requirePaymentWrite();

        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:120'],
            'account_number' => ['required', 'string', 'max:50'],
            'account_holder' => ['required', 'string', 'max:120'],
            'branch' => ['nullable', 'string', 'max:120'],
        ], [
            'bank_name.required' => 'Vui lòng nhập tên ngân hàng.',
            'account_number.required' => 'Vui lòng nhập số tài khoản ngân hàng.',
            'account_holder.required' => 'Vui lòng nhập tên chủ tài khoản.',
        ]);

        $bank = $this->suppliers->updateBankInfo($id, $data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật thông tin ngân hàng nhà cung cấp.',
                'data' => $bank,
            ]);
        }

        return back()->with('success', 'Đã cập nhật thông tin ngân hàng nhà cung cấp.');
    }

    /**
     * C05.13: Cập nhật điều khoản và thời hạn thanh toán — CHỈ owner / accountant.
     */
    public function updateTerms(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requirePaymentWrite();

        $data = $request->validate([
            'term_days' => ['required', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'due_warning_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'term_days.required' => 'Vui lòng nhập số ngày hạn thanh toán.',
            'term_days.integer' => 'Số ngày hạn thanh toán phải là số nguyên.',
            'credit_limit.integer' => 'Hạn mức công nợ phải là số nguyên VND.',
        ]);

        $terms = $this->debts->updatePaymentTerms($id, $data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật điều khoản thanh toán.',
                'data' => $terms,
            ]);
        }

        return back()->with('success', 'Đã cập nhật điều khoản thanh toán.');
    }

    /**
     * C05.05: Gắn nguyên liệu NCC cung cấp kèm mã hàng NCC (supplier_sku).
     */
    public function syncIngredient(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $request->validate([
            'ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'supplier_sku' => ['required', 'string', 'max:60'],
            'purchase_unit' => ['nullable', 'string', 'max:20', 'required_with:conversion_factor'],
            'conversion_factor' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3', 'required_with:purchase_unit'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'min_order_qty' => ['nullable', 'numeric', 'gt:0', 'max:100000', 'decimal:0,3'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'ingredient_id.required' => 'Vui lòng chọn nguyên liệu.',
            'supplier_sku.required' => 'Vui lòng nhập mã hàng của nhà cung cấp.',
        ]);

        $linked = $this->suppliers->syncIngredient($id, $data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã gắn nguyên liệu với nhà cung cấp.',
                'data' => $linked,
            ], 201);
        }

        return back()->with('success', 'Đã gắn nguyên liệu với nhà cung cấp.');
    }

    /**
     * C05.05: Gỡ liên kết nguyên liệu khỏi NCC.
     */
    public function removeIngredient(Request $request, int $id, int $ingredientId): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $this->suppliers->removeIngredient($id, $ingredientId);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã gỡ nguyên liệu khỏi danh mục cung cấp.']);
        }

        return back()->with('success', 'Đã gỡ nguyên liệu khỏi danh mục cung cấp.');
    }

    /**
     * C05.06 & C05.07: Thêm báo giá nhập hàng mới (giữ nguyên lịch sử giá cũ).
     */
    public function storeQuote(Request $request): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000', 'decimal:0,3'],
            'total_cost' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'purchase_unit' => ['nullable', 'string', 'max:20'],
            'conversion_factor' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'quantity.required' => 'Vui lòng nhập số lượng báo giá.',
            'quantity.decimal' => 'Số lượng tối đa 3 chữ số thập phân.',
            'total_cost.required' => 'Vui lòng nhập tổng tiền báo giá (VND).',
            'total_cost.integer' => 'Tổng tiền báo giá phải là số nguyên VND.',
        ]);

        $quote = $this->quotes->addQuote($data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã lưu báo giá mới và giữ nguyên lịch sử giá cũ.',
                'data' => $quote,
            ], 201);
        }

        return back()->with('success', 'Đã lưu báo giá mới và giữ nguyên lịch sử giá cũ.');
    }

    /**
     * C05.12: So sánh giá giữa các NCC cho cùng 1 nguyên liệu (quy về đơn vị cơ sở bằng bcmath).
     */
    public function compare(Request $request): View|JsonResponse
    {
        SupplierAccess::requireView();

        $access = SupplierAccess::matrix();
        $ingredients = DB::table('ingredients')->orderBy('name')->get(['id', 'code', 'name', 'unit']);
        $ingredientId = $request->filled('ingredient_id')
            ? $request->integer('ingredient_id')
            : ($ingredients->first() ? (int) $ingredients->first()->id : null);
        $asOf = $request->filled('as_of') ? trim((string) $request->input('as_of')) : now()->toDateString();

        $comparison = null;
        if ($ingredientId !== null) {
            $comparison = $this->quotes->compareByIngredient($ingredientId, $asOf);
            foreach ($comparison['rows'] as &$row) {
                $row['evaluation'] = $this->suppliers->evaluationSummary((int) $row['supplier_id']);
            }
            unset($row);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'access' => $access,
                'data' => $comparison,
            ]);
        }

        return view('ops.c05.compare', [
            'access' => $access,
            'ingredients' => $ingredients,
            'selectedIngredientId' => $ingredientId,
            'asOf' => $asOf,
            'comparison' => $comparison,
        ]);
    }

    /**
     * C05.09 & C05.13: Tổng hợp công nợ NCC & cảnh báo sắp đến hạn / quá hạn — CHỈ owner / accountant.
     */
    public function debts(Request $request): View|JsonResponse
    {
        SupplierAccess::requireFinanceView();

        $access = SupplierAccess::matrix();
        $today = $request->filled('today') ? trim((string) $request->input('today')) : now()->toDateString();
        $schedule = $this->debts->dueSchedule(null, $today);
        $payments = $this->debts->paymentHistory(null, 100);

        if ($request->expectsJson()) {
            return response()->json([
                'access' => $access,
                'data' => $schedule,
                'payments' => $payments,
            ]);
        }

        return view('ops.c05.debts', [
            'access' => $access,
            'schedule' => $schedule,
            'payments' => $payments,
            'suppliers' => DB::table('suppliers')->orderBy('name')->get(['id', 'code', 'name', 'active']),
        ]);
    }

    /**
     * C05.09: Ghi nhận thanh toán / nhận hoàn tiền NCC có chống trùng lặp — CHỈ owner / accountant.
     */
    public function storePayment(Request $request): RedirectResponse|JsonResponse
    {
        SupplierAccess::requirePaymentWrite();

        $input = $request->all();
        if (empty($input['request_key']) && $request->header('Idempotency-Key')) {
            $input['request_key'] = trim((string) $request->header('Idempotency-Key'));
        }

        $data = Validator::make($input, [
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'method' => ['required', Rule::in(['cash', 'transfer'])],
            'direction' => ['required', Rule::in(['out', 'in'])],
            'reference' => ['required', 'string', 'max:100'],
            'request_key' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'amount.required' => 'Vui lòng nhập số tiền thanh toán.',
            'amount.integer' => 'Số tiền phải là số nguyên VND.',
            'amount.min' => 'Số tiền phải lớn hơn 0.',
            'reference.required' => 'Vui lòng nhập mã giao dịch hoặc số biên nhận đối chiếu.',
            'request_key.required' => 'Thiếu khóa chống trùng lặp (request_key).',
        ])->validate();

        $result = $this->debts->recordPayment($data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã ghi nhận giao dịch thanh toán nhà cung cấp.',
                'data' => $result,
            ], 201);
        }

        return back()->with('success', 'Đã ghi nhận giao dịch thanh toán nhà cung cấp.');
    }

    /**
     * C05.10: Đính kèm chứng từ mua hàng (lưu riêng tư trên disk local).
     */
    public function storeDocument(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(SupplierService::DOCUMENT_KINDS))],
            'title' => ['required', 'string', 'max:160'],
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:10240'],
            'purchase_order_id' => ['nullable', 'integer'],
            'stock_document_id' => ['nullable', 'integer'],
            'document_number' => ['nullable', 'string', 'max:60'],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'title.required' => 'Vui lòng nhập tiêu đề chứng từ.',
            'file.required' => 'Vui lòng chọn tệp chứng từ cần tải lên.',
            'file.mimes' => 'Chứng từ chỉ hỗ trợ định dạng PDF, PNG, JPG hoặc WebP.',
            'file.max' => 'Kích thước tệp không được vượt quá 10MB.',
        ]);

        $doc = $this->suppliers->attachDocument($id, $data, $request->file('file'));

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã đính kèm chứng từ mua hàng.',
                'data' => $doc,
            ], 201);
        }

        return back()->with('success', 'Đã đính kèm chứng từ mua hàng.');
    }

    /**
     * C05.10: Tải xuống chứng từ mua hàng riêng tư (kiểm tra quyền server-side).
     */
    public function downloadDocument(int $docId): StreamedResponse
    {
        SupplierAccess::requireView();

        $doc = $this->suppliers->findDocumentForDownload($docId);

        return Storage::disk('local')->download(
            $doc['file_path'],
            $doc['download_name'],
            ['Content-Type' => $doc['mime_type']]
        );
    }

    /**
     * C05.11: Đánh giá chất lượng nhà cung cấp (điểm 1..5, giao trễ, lỗi hàng, nhận xét).
     */
    public function storeEvaluation(Request $request, int $id): RedirectResponse|JsonResponse
    {
        SupplierAccess::requireManage();

        $data = $request->validate([
            'score' => ['required', 'integer', 'min:1', 'max:5'],
            'late_deliveries' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'defect_count' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ], [
            'score.required' => 'Vui lòng chọn điểm đánh giá từ 1 đến 5.',
            'score.min' => 'Điểm đánh giá tối thiểu là 1.',
            'score.max' => 'Điểm đánh giá tối đa là 5.',
        ]);

        $evaluation = $this->suppliers->recordEvaluation($id, $data);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã lưu đánh giá chất lượng nhà cung cấp.',
                'data' => $evaluation,
            ], 201);
        }

        return back()->with('success', 'Đã lưu đánh giá chất lượng nhà cung cấp.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSupplier(Request $request, ?int $ignoreId = null, bool $ignoreUnique = false): array
    {
        $input = $request->all();
        if (isset($input['code'])) {
            $input['code'] = mb_strtoupper(trim((string) $input['code']));
        }
        if (isset($input['name'])) {
            $input['name'] = trim((string) $input['name']);
        }

        $codeRules = ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'];
        if (! $ignoreUnique) {
            $codeRules[] = Rule::unique('suppliers', 'code')->ignore($ignoreId);
        }

        return Validator::make($input, [
            'code' => $codeRules,
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:255'],
            'tax_code' => ['nullable', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:2000'],
            'active' => ['nullable', 'boolean'],
        ], [
            'code.required' => 'Vui lòng nhập mã nhà cung cấp.',
            'code.unique' => 'Mã nhà cung cấp đã tồn tại.',
            'code.regex' => 'Mã nhà cung cấp chỉ gồm chữ, số, dấu gạch ngang (-) hoặc gạch dưới (_).',
            'name.required' => 'Vui lòng nhập tên nhà cung cấp.',
            'email.email' => 'Email nhà cung cấp không hợp lệ.',
        ])->validate();
    }
}
