<?php

namespace App\Domains\Crm\Controllers;

use App\Domains\Crm\Services\E03_Promotion\PromotionRuleEngine;
use App\Domains\Crm\Services\E03_Promotion\PromotionService;
use App\Domains\Crm\Services\E03_Promotion\PromotionStatsService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * E03 — Quản lý khuyến mãi (E03.01..E03.25).
 *
 * Phân quyền (BR-05):
 * - Xem danh sách & thống kê (`index`, `stats`): `owner`, `marketing`, `manager`, `accountant`
 *   (có `promotions.manage`, `crm.view` hoặc `reports.view`).
 * - Xem trước / tính thử (`evaluate`): thêm `cashier` (`orders.discount`).
 * - Cấu hình (`create`, `store`, `edit`, `update`, `activate`, `pause`, `destroy`): `owner` hoặc quyền `promotions.manage`.
 * - Áp dụng lên đơn (`applyToOrder`): `owner`, `promotions.manage`, hoặc `cashier`/`manager` có `orders.discount`.
 * - Giá vốn & lãi gộp trong `stats` (E03.25): CHỈ `owner` và `accountant` (`reports.profit` / `inventory.cost_view`).
 */
class E03_PromotionController extends DomainController
{
    private const MESSAGES = [
        'name.required' => 'Vui lòng nhập tên chương trình khuyến mãi.',
        'name.max' => 'Tên chương trình tối đa 120 ký tự.',
        'code.max' => 'Mã khuyến mãi tối đa 40 ký tự.',
        'code.alpha_dash' => 'Mã khuyến mãi chỉ gồm chữ, số, gạch ngang và gạch dưới.',
        'kind.required' => 'Vui lòng chọn loại khuyến mãi.',
        'kind.in' => 'Loại khuyến mãi không hợp lệ.',
        'value.required' => 'Vui lòng nhập giá trị khuyến mãi.',
        'value.integer' => 'Giá trị khuyến mãi phải là số nguyên.',
        'value.min' => 'Giá trị khuyến mãi không được âm.',
        'value.max' => 'Giá trị khuyến mãi vượt giới hạn cho phép.',
        'max_discount.integer' => 'Mức giảm tối đa phải là số nguyên VND.',
        'max_discount.min' => 'Mức giảm tối đa không được âm.',
        'min_order.integer' => 'Đơn tối thiểu phải là số nguyên VND.',
        'min_order.min' => 'Đơn tối thiểu không được âm.',
        'budget_limit.integer' => 'Ngân sách khuyến mãi phải là số nguyên VND.',
        'budget_limit.min' => 'Ngân sách khuyến mãi phải lớn hơn 0.',
        'usage_limit.integer' => 'Giới hạn lượt dùng phải là số nguyên.',
        'usage_limit.min' => 'Giới hạn lượt dùng tối thiểu là 1.',
        'priority.integer' => 'Độ ưu tiên phải là số nguyên.',
        'starts_at.date' => 'Thời gian bắt đầu không hợp lệ.',
        'ends_at.date' => 'Thời gian kết thúc không hợp lệ.',
        'request_key.required' => 'Thiếu khóa chống trùng lặp (request_key).',
        'request_key.max' => 'Khóa chống trùng lặp tối đa 100 ký tự.',
        'from.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
        'to.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
        'to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
    ];

    public function __construct(
        private readonly PromotionService $promotions,
        private readonly PromotionRuleEngine $ruleEngine,
        private readonly PromotionStatsService $statsService,
    ) {}

    /**
     * E03.01..E03.04 — Danh sách chương trình khuyến mãi.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireViewAccess();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(array_keys(PromotionService::STATUSES))],
            'kind' => ['nullable', Rule::in(array_keys(PromotionRuleEngine::KINDS))],
        ], self::MESSAGES);

        $data = $this->promotions->list($filters);
        $canManage = RbacService::allowed('promotions.manage');

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $data['promotions']->values(),
                'stats' => $data['stats'],
                'filters' => $data['filters'],
                'can_manage' => $canManage,
            ]);
        }

        return view('crm.e03.index', [
            'promotions' => $data['promotions'],
            'stats' => $data['stats'],
            'filters' => $data['filters'],
            'kinds' => PromotionRuleEngine::KINDS,
            'statuses' => PromotionService::STATUSES,
            'canManage' => $canManage,
        ]);
    }

    /**
     * E03.01 — Màn hình tạo chương trình khuyến mãi (bản nháp).
     */
    public function create(): View
    {
        $this->requirePermission('promotions.manage');

        return view('crm.e03.create', $this->formOptions());
    }

    /**
     * E03.01 — Lưu chương trình khuyến mãi ở trạng thái `draft` (idempotent).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('promotions.manage');
        $this->mergeIdempotencyKey($request);

        $validated = $this->validatePromotionPayload($request, requireKey: true);
        $result = $this->promotions->createDraft(
            $validated,
            (string) $validated['request_key'],
            Auth::guard('web')->user()
        );

        if ($request->expectsJson()) {
            $statusCode = ! empty($result['_replayed']) ? 200 : 201;

            return response()->json([
                'message' => 'Đã tạo bản nháp khuyến mãi thành công.',
                'data' => $result,
            ], $statusCode);
        }

        return redirect()
            ->route('e03.edit', $result['resource_id'])
            ->with('success', 'Đã tạo chương trình khuyến mãi ở trạng thái bản nháp ('.$result['code'].').');
    }

    /**
     * E03.02 — Màn hình chi tiết & chỉnh sửa chương trình khuyến mãi.
     */
    public function edit(int $id): View
    {
        $this->requirePermission('promotions.manage');
        $promotion = $this->promotions->findOrFail($id);

        return view('crm.e03.edit', $this->formOptions($id) + [
            'promotion' => $promotion,
        ]);
    }

    /**
     * E03.02 — Cập nhật chương trình khuyến mãi (tăng version nếu đã dùng/đã kích hoạt).
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('promotions.manage');

        $validated = $this->validatePromotionPayload($request, requireKey: false);
        $updated = $this->promotions->update($id, $validated, Auth::guard('web')->user());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã cập nhật chương trình khuyến mãi.',
                'data' => $updated,
            ]);
        }

        return redirect()
            ->route('e03.edit', $id)
            ->with('success', 'Đã cập nhật khuyến mãi (v'.$updated->version.').');
    }

    /**
     * E03.03 — Validate toàn bộ điều kiện và kích hoạt chương trình.
     */
    public function activate(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('promotions.manage');

        $activated = $this->promotions->activate($id, Auth::guard('web')->user());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã kích hoạt chương trình khuyến mãi.',
                'data' => $activated,
            ]);
        }

        return redirect()
            ->route('e03.edit', $id)
            ->with('success', 'Đã kích hoạt chương trình khuyến mãi "'.$activated->name.'".');
    }

    /**
     * E03.04 — Tạm dừng chương trình (giữ nguyên đơn cũ và lịch sử).
     */
    public function pause(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('promotions.manage');

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ], self::MESSAGES);

        $paused = $this->promotions->pause($id, Auth::guard('web')->user(), $data['reason'] ?? null);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã tạm dừng chương trình khuyến mãi.',
                'data' => $paused,
            ]);
        }

        return redirect()
            ->route('e03.edit', $id)
            ->with('success', 'Đã tạm dừng chương trình khuyến mãi "'.$paused->name.'".');
    }

    /**
     * E03.04 — Chặn xóa cứng CT đang chạy/đã dùng (409); chỉ xóa bản nháp chưa sử dụng.
     */
    public function destroy(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('promotions.manage');

        $this->promotions->delete($id, Auth::guard('web')->user());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã xóa bản nháp khuyến mãi.']);
        }

        return redirect()
            ->route('e03.index')
            ->with('success', 'Đã xóa bản nháp khuyến mãi chưa sử dụng.');
    }

    /**
     * E03.23, E03.24 — Đánh giá & xem trước khuyến mãi hợp lệ cho đơn hàng / giỏ hàng (chỉ đọc).
     */
    public function evaluate(Request $request): JsonResponse
    {
        $this->requireEvaluateAccess();

        $data = $request->validate([
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'channel' => ['nullable', Rule::in(array_keys(PromotionRuleEngine::CHANNELS))],
            'items' => ['required_without:order_id', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.product_size_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1', 'max:100'],
            'items.*.note' => ['nullable', 'string', 'max:300'],
            'items.*.combo_id' => ['nullable', 'integer'],
        ], self::MESSAGES);

        $result = $this->ruleEngine->evaluatePreview($data);

        return response()->json(['data' => $result]);
    }

    /**
     * E03.24 — Áp dụng nguyên tử khuyến mãi hợp lệ lên đơn hàng đang mở.
     */
    public function applyToOrder(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requireApplyAccess();
        $this->mergeIdempotencyKey($request);

        $data = $request->validate([
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $orderBranch = DB::table('orders')->where('id', $orderId)->value('branch_id');
        if ($orderBranch !== null) {
            $this->requireBranch((int) $orderBranch);
        }

        $result = $this->promotions->applyToOrder(
            $orderId,
            (string) $data['request_key'],
            Auth::guard('web')->user()
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['applied'] !== []
                    ? 'Đã áp dụng khuyến mãi lên đơn hàng.'
                    : 'Không có khuyến mãi nào đủ điều kiện áp dụng.',
                'data' => $result,
            ]);
        }

        return redirect()
            ->back()
            ->with('success', $result['applied'] !== []
                ? 'Đã áp dụng khuyến mãi cho đơn #'.$orderId.'.'
                : 'Không có khuyến mãi nào đủ điều kiện áp dụng cho đơn #'.$orderId.'.');
    }

    /**
     * E03.25 — Thống kê hiệu quả khuyến mãi (giá vốn & lãi gộp chỉ trả về cho Owner/Accountant).
     */
    public function stats(Request $request): View|JsonResponse
    {
        $this->requireViewAccess();

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'channel' => ['nullable', Rule::in(array_keys(PromotionRuleEngine::CHANNELS))],
            'promotion_id' => ['nullable', 'integer', 'exists:promotions,id'],
            'include_profit' => ['nullable', 'boolean'],
        ], self::MESSAGES);

        $canViewProfit = PromotionStatsService::canViewProfit(Auth::guard('web')->user());
        if ($request->boolean('include_profit') && ! $canViewProfit) {
            abort(403, 'Chỉ Chủ quán và Kế toán mới có quyền xem số liệu giá vốn và lãi gộp.');
        }

        $data = $this->statsService->summarize($filters, $canViewProfit);

        if ($request->expectsJson()) {
            return response()->json(['data' => $data]);
        }

        return view('crm.e03.stats', [
            'stats' => $data,
            'canViewProfit' => $canViewProfit,
            'channels' => PromotionRuleEngine::CHANNELS,
            'branches' => DB::table('branches')->where('active', true)->orderBy('id')->get(['id', 'name']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePromotionPayload(Request $request, bool $requireKey): array
    {
        $rules = [
            'code' => ['nullable', 'string', 'max:40', 'alpha_dash'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(array_keys(PromotionRuleEngine::KINDS))],
            'value' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'max_discount' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'min_order' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'budget_limit' => ['nullable', 'integer', 'min:1', 'max:10000000000'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'stackable' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:-10000', 'max:100000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'conditions' => ['nullable', 'array'],
            'conditions.happy_hour' => ['nullable', 'array'],
            'conditions.happy_hour.enabled' => ['nullable', 'boolean'],
            'conditions.happy_hour.start_hm' => ['nullable', 'string', 'max:5'],
            'conditions.happy_hour.end_hm' => ['nullable', 'string', 'max:5'],
            'conditions.days_of_week' => ['nullable', 'array'],
            'conditions.days_of_week.*' => ['integer', 'min:1', 'max:7'],
            'conditions.holiday' => ['nullable', 'array'],
            'conditions.holiday.enabled' => ['nullable', 'boolean'],
            'conditions.holiday.dates' => ['nullable'],
            'conditions.holiday.name' => ['nullable', 'string', 'max:80'],
            'conditions.birthday' => ['nullable', 'array'],
            'conditions.birthday.enabled' => ['nullable', 'boolean'],
            'conditions.birthday.window_days' => ['nullable', 'integer', 'min:0', 'max:31'],
            'conditions.birthday.limit_per_year' => ['nullable', 'integer', 'min:1', 'max:10'],
            'conditions.new_customer' => ['nullable', 'boolean'],
            'conditions.tiers' => ['nullable', 'array'],
            'conditions.tiers.*' => ['string', 'max:40'],
            'conditions.product_ids' => ['nullable', 'array'],
            'conditions.product_ids.*' => ['integer'],
            'conditions.category_ids' => ['nullable', 'array'],
            'conditions.category_ids.*' => ['integer'],
            'conditions.combo_ids' => ['nullable', 'array'],
            'conditions.combo_ids.*' => ['integer'],
            'conditions.combo_discount_mode' => ['nullable', Rule::in(['fixed_amount', 'percent'])],
            'conditions.buy_x_get_y' => ['nullable', 'array'],
            'conditions.buy_x_get_y.buy_qty' => ['nullable', 'integer', 'min:1', 'max:100'],
            'conditions.buy_x_get_y.get_qty' => ['nullable', 'integer', 'min:1', 'max:100'],
            'conditions.buy_x_get_y.target_product_ids' => ['nullable', 'array'],
            'conditions.buy_x_get_y.target_product_ids.*' => ['integer'],
            'conditions.buy_x_get_y.gift_product_id' => ['nullable', 'integer'],
            'conditions.min_order_basis' => ['nullable', Rule::in(['before_discount', 'after_discount'])],
            'conditions.branch_ids' => ['nullable', 'array'],
            'conditions.branch_ids.*' => ['integer'],
            'conditions.channels' => ['nullable', 'array'],
            'conditions.channels.*' => [Rule::in(array_keys(PromotionRuleEngine::CHANNELS))],
            'conditions.per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'conditions.per_order_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'conditions.allow_stack_with' => ['nullable'],
            'conditions.strict_budget' => ['nullable', 'boolean'],
            'conditions.budget_overflow_action' => ['nullable', Rule::in(['cap', 'block'])],
            'conditions.description' => ['nullable', 'string', 'max:500'],
        ];

        if ($requireKey) {
            $rules['request_key'] = ['required', 'string', 'max:100'];
        }

        return $request->validate($rules, self::MESSAGES);
    }

    private function mergeIdempotencyKey(Request $request): void
    {
        if (! $request->filled('request_key')) {
            $header = $request->header('Idempotency-Key');
            if (is_string($header) && trim($header) !== '') {
                $request->merge(['request_key' => trim($header)]);
            }
        }
    }

    private function requireViewAccess(): void
    {
        $user = Auth::guard('web')->user();
        $hasRole = RbacService::hasAnyRole(['owner', 'marketing', 'manager', 'accountant'], $user);
        $hasPerm = RbacService::allowed('promotions.manage', $user)
            || RbacService::allowed('crm.view', $user)
            || RbacService::allowed('reports.view', $user);

        abort_unless($hasRole && $hasPerm, 403, 'Tài khoản không có quyền xem khuyến mãi.');
    }

    private function requireEvaluateAccess(): void
    {
        $user = Auth::guard('web')->user();
        $hasRole = RbacService::hasAnyRole(['owner', 'marketing', 'manager', 'accountant', 'cashier'], $user);
        $hasPerm = RbacService::allowed('promotions.manage', $user)
            || RbacService::allowed('crm.view', $user)
            || RbacService::allowed('reports.view', $user)
            || RbacService::allowed('orders.discount', $user);

        abort_unless($hasRole && $hasPerm, 403, 'Tài khoản không có quyền xem trước khuyến mãi.');
    }

    private function requireApplyAccess(): void
    {
        $user = Auth::guard('web')->user();
        $allowed = RbacService::allowed('promotions.manage', $user)
            || (RbacService::hasAnyRole(['cashier', 'manager'], $user) && RbacService::allowed('orders.discount', $user));

        abort_unless($allowed, 403, 'Tài khoản không có quyền áp dụng khuyến mãi lên đơn hàng.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(?int $excludePromoId = null): array
    {
        $tierOptions = DB::table('membership_tiers')->orderBy('sort_order')->get(['code', 'name']);
        if ($tierOptions->isEmpty()) {
            $tierOptions = collect([
                (object) ['code' => 'standard', 'name' => 'Chuẩn'],
                (object) ['code' => 'silver', 'name' => 'Bạc'],
                (object) ['code' => 'gold', 'name' => 'Vàng'],
            ]);
        }

        return [
            'kinds' => PromotionRuleEngine::KINDS,
            'channels' => PromotionRuleEngine::CHANNELS,
            'daysOfWeek' => PromotionRuleEngine::DAYS_OF_WEEK,
            'products' => DB::table('products')->where('available', true)->orderBy('name')->get(['id', 'name', 'price']),
            'categories' => DB::table('categories')->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'combos' => DB::table('combo_deals')->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'price']),
            'branches' => DB::table('branches')->where('active', true)->orderBy('id')->get(['id', 'code', 'name']),
            'tiers' => $tierOptions,
            'otherPromotions' => DB::table('promotions')
                ->when($excludePromoId !== null, fn ($q) => $q->where('id', '!=', $excludePromoId))
                ->orderByDesc('priority')->orderBy('id')
                ->get(['id', 'code', 'name']),
        ];
    }
}
