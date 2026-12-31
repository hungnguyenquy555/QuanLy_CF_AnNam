<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D04_Combo\ComboService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Controller quản lý Combo (D04.01..D04.12).
 */
class D04_ComboController extends DomainController
{
    public function __construct(
        private readonly ComboService $combos,
    ) {}

    /**
     * Danh sách & bộ lọc combo (D04.01..D04.08).
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireCatalogOrCostAccess();

        $canViewCost = RbacService::allowed('inventory.cost_view');
        $canEdit = RbacService::hasAnyRole(['owner', 'manager']) && RbacService::allowed('catalog.edit');

        $filters = $request->validate([
            'q' => 'nullable|string|max:120',
            'status' => 'nullable|in:active,inactive,sellable,unavailable,expired,scheduled',
            'channel' => ['nullable', 'string', Rule::in(array_keys(ComboService::AVAILABLE_CHANNELS))],
        ]);

        $data = $this->combos->listCombos($filters, withCost: $canViewCost);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $data['combos']->values(),
                'stats' => $data['stats'],
                'channels' => ComboService::AVAILABLE_CHANNELS,
                'can_view_cost' => $canViewCost,
            ]);
        }

        return view('admin.d04.index', [
            'combos' => $data['combos'],
            'stats' => $data['stats'],
            'filters' => $data['filters'],
            'availableChannels' => ComboService::AVAILABLE_CHANNELS,
            'canViewCost' => $canViewCost,
            'canEdit' => $canEdit,
        ]);
    }

    /**
     * Trang tạo combo mới (D04.01).
     */
    public function create(): View
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        return view('admin.d04.create', $this->formOptionsData());
    }

    /**
     * Lưu combo mới kèm idempotency (D04.01).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $rawKey = $request->header('Idempotency-Key') ?: ($request->input('request_key') ?: $request->input('idempotency_key'));
        $idempotencyKey = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;

        $isReplayCandidate = $idempotencyKey !== null && DB::table('idempotency_records')
            ->where('scope', 'd04.combo.create')
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        $validated = $this->validateComboRequest($request, ignoreUnique: $isReplayCandidate);

        $combo = $this->combos->createCombo(
            data: $validated,
            idempotencyKey: $idempotencyKey,
            actorId: Auth::guard('web')->id()
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã tạo combo “'.$combo->name.'” thành công.',
                'data' => $combo,
            ], 201);
        }

        return redirect()
            ->route('d04.edit', $combo->id)
            ->with('success', 'Đã tạo combo “'.$combo->name.'” (phiên bản v'.$combo->version.').');
    }

    /**
     * Trang chỉnh sửa combo (D04.02..D04.08).
     */
    public function edit(int $id): View
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $canViewCost = RbacService::allowed('inventory.cost_view');
        $combo = $this->combos->findComboOrFail($id, withCost: $canViewCost);

        return view('admin.d04.edit', array_merge($this->formOptionsData(), [
            'combo' => $combo,
            'canViewCost' => $canViewCost,
        ]));
    }

    /**
     * Cập nhật combo, tự động tăng version khi thay đổi giá hoặc thành phần (D04.02).
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $validated = $this->validateComboRequest($request, ignoreId: $id);

        $combo = $this->combos->updateCombo($id, $validated, Auth::guard('web')->id());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật combo “'.$combo->name.'” (v'.$combo->version.').',
                'data' => $combo,
            ]);
        }

        return redirect()
            ->route('d04.edit', $combo->id)
            ->with('success', 'Đã cập nhật combo “'.$combo->name.'” (phiên bản v'.$combo->version.').');
    }

    /**
     * Bật/tắt trạng thái bán combo (D04.02, D04.08).
     */
    public function toggleActive(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $active = $request->has('active') ? $request->boolean('active') : null;
        $combo = $this->combos->toggleActive($id, $active, Auth::guard('web')->id());

        $message = $combo->active
            ? 'Đã kích hoạt bán combo “'.$combo->name.'”.'
            : 'Đã tạm tắt combo “'.$combo->name.'”.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $combo]);
        }

        return back()->with('success', $message);
    }

    /**
     * Xóa combo nháp chưa từng dùng; chặn 409 nếu đang bật hoặc đã phát sinh đơn/audit (D04.02).
     */
    public function destroy(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $this->combos->deleteCombo($id, Auth::guard('web')->id());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa combo nháp thành công.']);
        }

        return redirect()->route('d04.index')->with('success', 'Đã xóa combo nháp thành công.');
    }

    /**
     * D04.09: API Catalog combo khả dụng cho Website.
     */
    public function catalogWebsite(Request $request): JsonResponse
    {
        $this->requireCatalogOrCostAccess();

        $channel = $request->query('channel');
        $catalog = $this->combos->catalogForWebsite(is_string($channel) ? $channel : null);

        return response()->json([
            'channel_group' => 'website',
            'count' => $catalog->count(),
            'data' => $catalog->values(),
        ]);
    }

    /**
     * D04.10: API Catalog combo khả dụng cho POS.
     */
    public function catalogPos(Request $request): JsonResponse
    {
        $this->requireCatalogOrCostAccess();

        $channel = $request->query('channel');
        $catalog = $this->combos->catalogForPos(is_string($channel) ? $channel : null);

        return response()->json([
            'channel_group' => 'pos',
            'count' => $catalog->count(),
            'data' => $catalog->values(),
        ]);
    }

    /**
     * D04.05, D04.06, D04.08, D04.10: Xác thực lựa chọn combo, kiểm tra tồn kho và tách ticket KDS + phân bổ tiền.
     */
    public function validateSelection(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $this->requirePermission('catalog.edit');

        $data = $request->validate([
            'channel' => ['nullable', 'string', Rule::in(array_keys(ComboService::AVAILABLE_CHANNELS))],
            'quantity' => 'nullable|integer|min:1|max:50',
            'selections' => 'nullable',
            'selected_options' => 'nullable',
            'fixed_size_overrides' => 'nullable|array',
        ]);

        $result = $this->combos->validateAndSplitSelection($id, $data);

        if ($request->expectsJson()) {
            return response()->json($result, 200);
        }

        return back()
            ->with('combo_validation_preview', $result)
            ->with('success', 'Lựa chọn combo hợp lệ: '.$result['formatted_combo_total'].' ('.$result['quantity'].' gói).');
    }

    /**
     * D04.11: Phân tích giá vốn & lợi nhuận gộp combo (CHỈ owner & accountant).
     */
    public function cost(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('inventory.cost_view');

        $input = $request->validate([
            'channel' => ['nullable', 'string', Rule::in(array_keys(ComboService::AVAILABLE_CHANNELS))],
            'quantity' => 'nullable|integer|min:1|max:50',
            'selections' => 'nullable',
        ]);

        return response()->json($this->combos->getCostAnalysis($id, $input));
    }

    /**
     * D04.12: Thống kê doanh thu combo (cột giá vốn & lợi nhuận chỉ hiển thị với inventory.cost_view).
     */
    public function stats(Request $request): View|JsonResponse
    {
        $this->requireCatalogOrCostAccess();

        $canViewCost = RbacService::allowed('inventory.cost_view');

        $filters = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'channel' => ['nullable', 'string', Rule::in(array_keys(ComboService::AVAILABLE_CHANNELS))],
        ]);

        $stats = $this->combos->getSalesStats($filters, withCost: $canViewCost);

        if ($request->expectsJson()) {
            return response()->json($stats + ['can_view_cost' => $canViewCost]);
        }

        return view('admin.d04.stats', [
            'stats' => $stats,
            'availableChannels' => ComboService::AVAILABLE_CHANNELS,
            'canViewCost' => $canViewCost,
        ]);
    }

    private function requireCatalogOrCostAccess(): void
    {
        $allowed = RbacService::allowed('catalog.view') || RbacService::allowed('inventory.cost_view');
        abort_unless($allowed, 403, 'Tài khoản không có quyền truy cập quản lý combo.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptionsData(): array
    {
        $products = DB::table('products')
            ->whereNull('discontinued_at')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'category', 'price', 'available', 'station_code']);

        $sizesByProduct = DB::table('product_sizes')
            ->where('available', true)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get(['id', 'product_id', 'name', 'price'])
            ->groupBy('product_id');

        return [
            'products' => $products,
            'sizesByProduct' => $sizesByProduct,
            'availableChannels' => ComboService::AVAILABLE_CHANNELS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateComboRequest(Request $request, ?int $ignoreId = null, bool $ignoreUnique = false): array
    {
        $input = $request->all();

        if (isset($input['name'])) {
            $input['name'] = trim((string) $input['name']);
        }
        if (array_key_exists('code', $input)) {
            $trimmed = trim((string) $input['code']);
            $input['code'] = $trimmed !== '' ? mb_strtoupper($trimmed) : null;
        }
        if ($request->boolean('channels_present') && ! $request->has('channels')) {
            $input['channels'] = [];
        }
        if ($request->boolean('form_submitted') && isset($input['items']) && is_array($input['items'])) {
            $nonEmptyItems = array_values(array_filter(
                $input['items'],
                fn (mixed $row): bool => is_array($row) && ! empty($row['product_id'])
            ));
            if ($nonEmptyItems === []) {
                unset($input['items']);
            } else {
                $input['items'] = $nonEmptyItems;
            }
        }

        $integerVndRule = function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            if (is_float($value) || is_bool($value) || (is_string($value) && str_contains($value, '.'))) {
                $fail('Số tiền VND phải là số nguyên, không được dùng số thập phân.');
            }
        };

        $codeRules = ['nullable', 'string', 'min:2', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'];
        if (! $ignoreUnique) {
            $codeRules[] = Rule::unique('combo_deals', 'code')->ignore($ignoreId);
        }

        $rules = [
            'code' => $codeRules,
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['required', $integerVndRule, 'integer', 'min:0', 'max:100000000'],
            'active' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['string', Rule::in(array_keys(ComboService::AVAILABLE_CHANNELS))],
            'items' => ['nullable', 'array'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.product_size_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1', 'max:99'],
            'items.*.weight' => ['nullable', 'integer', 'min:1'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'quantities' => ['nullable', 'array'],
            'product_size_ids' => ['nullable', 'array'],
            'choice_groups' => ['nullable', 'array'],
            'choice_groups.*.code' => ['nullable', 'string', 'max:40'],
            'choice_groups.*.name' => ['required_with:choice_groups', 'string', 'max:80'],
            'choice_groups.*.min_select' => ['nullable', 'integer', 'min:0', 'max:20'],
            'choice_groups.*.max_select' => ['nullable', 'integer', 'min:1', 'max:20'],
            'choice_groups.*.options' => ['required_with:choice_groups', 'array', 'min:1'],
            'choice_groups.*.options.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'choice_groups.*.options.*.product_size_id' => ['nullable', 'integer'],
            'choice_groups.*.options.*.extra_price' => ['nullable', $integerVndRule, 'integer', 'min:0', 'max:100000000'],
            'choice_groups_json' => ['nullable', 'string'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];

        $messages = [
            'name.required' => 'Vui lòng nhập tên combo.',
            'code.unique' => 'Mã combo đã tồn tại.',
            'code.regex' => 'Mã combo chỉ gồm chữ, số, dấu gạch ngang (-) hoặc gạch dưới (_).',
            'price.required' => 'Vui lòng nhập giá combo (VND).',
            'price.integer' => 'Giá combo phải là số nguyên VND.',
            'price.min' => 'Giá combo không được âm.',
            'ends_at.after_or_equal' => 'Thời gian kết thúc phải sau hoặc bằng thời gian bắt đầu.',
            'channels.*.in' => 'Kênh bán hàng không hợp lệ.',
            'choice_groups.*.name.required_with' => 'Vui lòng nhập tên nhóm lựa chọn.',
            'choice_groups.*.options.required_with' => 'Mỗi nhóm lựa chọn phải có ít nhất 1 món.',
            'choice_groups.*.options.min' => 'Mỗi nhóm lựa chọn phải có ít nhất 1 món.',
            'choice_groups.*.options.*.product_id.required' => 'Vui lòng chọn sản phẩm cho từng dòng trong nhóm.',
            'choice_groups.*.options.*.extra_price.integer' => 'Phụ thu món tự chọn phải là số nguyên VND.',
            'choice_groups.*.options.*.extra_price.min' => 'Phụ thu món tự chọn không được âm.',
        ];

        $validated = Validator::make($input, $rules, $messages)->validate();

        if ($request->boolean('form_submitted')) {
            $validated['active'] = $request->boolean('active');
        }

        return $validated;
    }
}
