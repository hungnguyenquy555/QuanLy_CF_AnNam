<?php

namespace App\Domains\Pos\Controllers;

use App\Domains\Pos\Services\B01_PosScreen\PosCatalogService;
use App\Domains\Pos\Services\B01_PosScreen\PosDraftService;
use App\Domains\Pos\Services\B01_PosScreen\PosSendService;
use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Shared\DomainController;
use App\Support\CashDrawer;
use App\Support\ComboLines;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Module B01 — Màn hình bán hàng POS (SRS B01.01..B01.12, B01.18..B01.20; B01.13..B01.17 hoãn).
 */
final class B01_PosScreenController extends DomainController
{
    private const ROLES = ['owner', 'manager', 'cashier', 'waiter'];

    private const CART_KEY_RULE = ['required', 'string', 'max:100', 'regex:/^(dine_in|takeaway|delivery|table-[0-9]+)$/'];

    public function __construct(
        private readonly PosCatalogService $catalog,
        private readonly PosDraftService $drafts,
        private readonly PosSendService $sender
    ) {}

    /**
     * B01.01..B01.08 — Màn POS: nhóm món, món, bán chạy, hình thức bán, bàn, ca đang mở.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireRoles(self::ROLES);
        $branchId = $this->resolveBranchId($request);

        $data = [
            'categories' => $this->catalog->categories(),
            'products' => $this->catalog->products(null, null, false, 'dine_in', $branchId),
            'combos' => $this->catalog->combos(),
            'bestSellers' => $this->catalog->bestSellers(),
            'channels' => $this->catalog->channels(),
            'deliveryZones' => $this->catalog->deliveryZones(),
            'tables' => $this->catalog->tables($branchId),
            'drafts' => $this->drafts->listFor((int) Auth::guard('web')->id()),
            'shiftOpen' => CashDrawer::current() !== null,
            'branchId' => $branchId,
        ];

        if ($request->expectsJson()) {
            return response()->json($data);
        }

        return view('pos.b01.index', $data + [
            // The full order page takes these roles only; the others open the payment page.
            'usesOrderPage' => in_array(Auth::guard('web')->user()?->role, ['owner', 'manager', 'cashier'], true),
        ]);
    }

    /**
     * B01.02..B01.04, B01.06 — Danh sách món theo nhóm và từ khóa.
     */
    public function products(Request $request): JsonResponse
    {
        $this->requireRoles(self::ROLES);
        $branchId = $this->resolveBranchId($request);
        $filters = $request->validate([
            'category_id' => 'nullable|integer',
            'q' => 'nullable|string|max:60',
            'channel' => 'nullable|in:dine_in,takeaway,delivery',
            'table_id' => 'nullable|integer',
        ]);
        $isDemo = $this->demoFlagOfTable($filters['table_id'] ?? null);

        return response()->json([
            'products' => $this->catalog->products($filters['category_id'] ?? null, $filters['q'] ?? null, $isDemo, $filters['channel'] ?? 'dine_in', $branchId),
            'combos' => $this->catalog->combos($isDemo, $filters['channel'] ?? 'dine_in'),
        ]);
    }

    /**
     * B01.10 — Size, topping, đường, đá và phụ thu của một món.
     */
    public function productDetail(Request $request, int $id): JsonResponse
    {
        $this->requireRoles(self::ROLES);
        $branchId = $this->resolveBranchId($request);
        $detail = $this->catalog->productDetail($id, $this->demoFlagOfTable($request->integer('table_id') ?: null), (string) $request->input('channel', 'dine_in'), $branchId);
        abort_unless($detail, 404, 'Không tìm thấy món.');

        return response()->json($detail);
    }

    /**
     * B01.09, B01.11, B01.12, B01.18 — Tính lại giá đơn nháp ở server (không tin giá từ trình duyệt).
     */
    public function price(Request $request): JsonResponse
    {
        $this->requireRoles(self::ROLES);
        $branchId = $this->resolveBranchId($request);
        $data = $request->validate([
            'channel' => 'required|in:dine_in,takeaway,delivery',
            'table_id' => 'nullable|integer',
            'delivery_zone_id' => 'nullable|integer',
        ] + $this->lineRules());

        return response()->json($this->drafts->price(
            $data['lines'] ?? [],
            $data['channel'],
            $this->demoFlagOfTable($data['table_id'] ?? null),
            $branchId,
            isset($data['delivery_zone_id']) ? (int) $data['delivery_zone_id'] : null
        ));
    }

    /**
     * B01.19 — Lưu nháp theo nhân viên và khóa giỏ.
     */
    public function saveDraft(Request $request): JsonResponse
    {
        $this->requireRoles(self::ROLES);
        $data = $request->validate([
            'cart_key' => self::CART_KEY_RULE,
            'request_key' => 'required|uuid',
        ] + $this->lineRules(true));

        return response()->json($this->drafts->save((int) Auth::guard('web')->id(), $data['cart_key'], $data['lines'], $data['request_key']));
    }

    /**
     * B01.19 — Khôi phục nháp của chính nhân viên đang đăng nhập.
     */
    public function showDraft(Request $request, string $cartKey): JsonResponse
    {
        $this->requireRoles(self::ROLES);
        abort_unless(preg_match('/^(dine_in|takeaway|delivery|table-[0-9]+)$/', $cartKey) === 1, 404);

        return response()->json(['draft' => $this->drafts->restore((int) Auth::guard('web')->id(), $cartKey)]);
    }

    /**
     * B01.20 — Gửi đơn đến quầy pha chế đúng một lần (idempotency theo request_key).
     */
    public function send(Request $request): JsonResponse
    {
        $this->requireRoles(self::ROLES);
        $this->requirePermission('orders.create');
        $branchId = $this->resolveBranchId($request);
        $data = $request->validate([
            'request_key' => 'required|uuid',
            'channel' => 'required|in:dine_in,takeaway,delivery',
            'table_id' => 'nullable|integer',
            'cart_key' => ['nullable', 'string', 'max:100'],
            'delivery' => 'nullable|array',
            'delivery.zone_id' => 'nullable|integer',
            'delivery.recipient' => 'nullable|string|max:80',
            'delivery.phone' => 'nullable|string|max:25',
            'delivery.address' => 'nullable|string|max:255',
        ] + $this->lineRules(true));

        $result = $this->sender->send($data, $data['request_key'], $branchId);

        return response()->json(['message' => 'Đã gửi đơn đến quầy pha chế.', 'print_warning' => ReceiptPrinter::ticketProblem((int) $result['batch_id'])] + $result, ($result['_replayed'] ?? false) ? 200 : 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function lineRules(bool $required = false): array
    {
        return [
            'lines' => ($required ? 'required' : 'nullable').'|array|max:'.PosDraftService::MAX_LINES,
            'lines.*.product_id' => 'required_without:lines.*.combo_id|nullable|integer|exists:products,id',
            'lines.*.combo_id' => 'nullable|integer|exists:combo_deals,id',
            'lines.*.combo_choices' => 'nullable|array|max:20',
            'lines.*.combo_choices.*' => ['string', 'regex:'.ComboLines::CHOICE_PATTERN],
            'lines.*.size_id' => 'nullable|integer',
            'lines.*.topping_ids' => 'nullable|array|max:20',
            'lines.*.topping_ids.*' => 'integer',
            'lines.*.option_value_ids' => 'nullable|array|max:20',
            'lines.*.option_value_ids.*' => 'integer',
            'lines.*.quantity' => 'required|integer|min:1|max:'.PosDraftService::MAX_QUANTITY,
            'lines.*.note' => 'nullable|string|max:300',
        ];
    }

    private function demoFlagOfTable(?int $tableId): bool
    {
        if (! $tableId) {
            return false;
        }

        return (bool) DB::table('cafe_tables')->where('id', $tableId)->value('is_demo');
    }

    private function resolveBranchId(Request $request): int
    {
        $user = Auth::guard('web')->user();
        $requested = $request->integer('branch_id');
        $branchId = $requested > 0 ? $requested : (int) ($user?->branch_id ?: $this->defaultBranchId());
        $this->requireBranch($branchId);

        return $branchId;
    }
}
