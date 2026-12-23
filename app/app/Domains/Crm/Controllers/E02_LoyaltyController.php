<?php

namespace App\Domains\Crm\Controllers;

use App\Domains\Crm\Services\E02_Loyalty\LoyaltyLedgerService;
use App\Domains\Crm\Services\E02_Loyalty\LoyaltyRules;
use App\Domains\Crm\Services\E02_Loyalty\LoyaltyStatsService;
use App\Domains\Crm\Services\E02_Loyalty\MemberCardService;
use App\Domains\Crm\Services\E02_Loyalty\PaidMemberCardService;
use App\Domains\Crm\Services\E02_Loyalty\PointsService;
use App\Domains\Crm\Services\E02_Loyalty\TierService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * E02 — Quản lý thành viên và tích điểm (E02.01..E02.20).
 *
 * Quyền: xem = crm.view (tra cứu thẻ/điểm thêm crm.lookup); cấu hình hạng, xét hạng, hết hạn, thưởng = loyalty.manage;
 * điều chỉnh điểm = loyalty.adjust; đổi điểm = loyalty.redeem. Các quyền loyalty.* mặc định chỉ Chủ quán.
 */
class E02_LoyaltyController extends DomainController
{
    private const MESSAGES = [
        'code.required' => 'Vui lòng nhập mã hạng.',
        'code.alpha_dash' => 'Mã hạng chỉ gồm chữ, số, gạch ngang, gạch dưới.',
        'code.max' => 'Mã hạng tối đa 20 ký tự.',
        'name.required' => 'Vui lòng nhập tên.',
        'name.max' => 'Tên tối đa 80 ký tự.',
        'sort_order.required' => 'Vui lòng nhập thứ tự hạng.',
        'sort_order.integer' => 'Thứ tự hạng phải là số nguyên.',
        'sort_order.min' => 'Thứ tự hạng không được âm.',
        'sort_order.max' => 'Thứ tự hạng tối đa 1000.',
        'min_points.integer' => 'Ngưỡng điểm phải là số nguyên.',
        'min_points.min' => 'Ngưỡng điểm không được âm.',
        'min_points.max' => 'Ngưỡng điểm vượt giới hạn.',
        'min_spend.integer' => 'Ngưỡng chi tiêu phải là số nguyên VND.',
        'min_spend.min' => 'Ngưỡng chi tiêu không được âm.',
        'min_spend.max' => 'Ngưỡng chi tiêu vượt giới hạn.',
        'discount_percent.integer' => 'Phần trăm ưu đãi phải là số nguyên.',
        'discount_percent.min' => 'Phần trăm ưu đãi không được âm.',
        'discount_percent.max' => 'Phần trăm ưu đãi tối đa 100.',
        'benefits.array' => 'Danh sách quyền lợi không hợp lệ.',
        'benefits.max' => 'Tối đa 10 quyền lợi cho một hạng.',
        'benefits.*.title.max' => 'Tên quyền lợi tối đa 120 ký tự.',
        'benefits.*.condition.max' => 'Điều kiện quyền lợi tối đa 255 ký tự.',
        'benefits.*.limit.integer' => 'Giới hạn quyền lợi phải là số nguyên.',
        'benefits.*.limit.min' => 'Giới hạn quyền lợi tối thiểu 1.',
        'benefits.*.limit.max' => 'Giới hạn quyền lợi tối đa 1000.',
        'period_months.required' => 'Vui lòng nhập số tháng của kỳ xét.',
        'period_months.integer' => 'Kỳ xét phải là số nguyên tháng.',
        'period_months.min' => 'Kỳ xét tối thiểu 1 tháng.',
        'period_months.max' => 'Kỳ xét tối đa 36 tháng.',
        'direction.required' => 'Vui lòng chọn cộng hoặc trừ điểm.',
        'direction.in' => 'Hướng điều chỉnh không hợp lệ.',
        'points.required' => 'Vui lòng nhập số điểm.',
        'points.integer' => 'Số điểm phải là số nguyên.',
        'points.min' => 'Số điểm phải lớn hơn 0.',
        'points.max' => 'Số điểm vượt giới hạn cho phép.',
        'reason.required' => 'Vui lòng nhập lý do.',
        'reason.min' => 'Lý do tối thiểu 5 ký tự.',
        'reason.max' => 'Lý do tối đa 200 ký tự.',
        'request_key.required' => 'Thiếu khóa chống trùng lặp.',
        'request_key.max' => 'Khóa chống trùng lặp không hợp lệ.',
        'token.required' => 'Vui lòng quét hoặc nhập mã QR thành viên.',
        'token.max' => 'Mã QR thành viên không hợp lệ.',
        'valid_months.required' => 'Vui lòng nhập thời hạn điểm (tháng).',
        'valid_months.integer' => 'Thời hạn điểm phải là số nguyên tháng.',
        'valid_months.min' => 'Thời hạn điểm tối thiểu 1 tháng.',
        'valid_months.max' => 'Thời hạn điểm tối đa 60 tháng.',
        'as_of.date_format' => 'Ngày xử lý phải theo định dạng YYYY-MM-DD.',
        'mode.required' => 'Vui lòng chọn chạy theo ngày hoặc theo tháng.',
        'mode.in' => 'Chế độ chạy không hợp lệ.',
        'date.required' => 'Vui lòng chọn ngày chạy.',
        'date.date_format' => 'Ngày chạy phải theo định dạng YYYY-MM-DD.',
        'event_code.required' => 'Vui lòng nhập mã sự kiện.',
        'event_code.alpha_dash' => 'Mã sự kiện chỉ gồm chữ, số, gạch ngang, gạch dưới.',
        'event_code.max' => 'Mã sự kiện tối đa 30 ký tự.',
        'event_name.required' => 'Vui lòng nhập tên sự kiện.',
        'event_name.max' => 'Tên sự kiện tối đa 120 ký tự.',
        'customer_ids.required' => 'Vui lòng chọn khách hàng nhận thưởng.',
        'customer_ids.array' => 'Danh sách khách hàng không hợp lệ.',
        'customer_ids.max' => 'Tối đa 500 khách mỗi lần.',
        'customer_ids.*.integer' => 'Mã khách hàng không hợp lệ.',
        'max_recipients.required' => 'Vui lòng nhập giới hạn số người nhận.',
        'max_recipients.integer' => 'Giới hạn người nhận phải là số nguyên.',
        'max_recipients.min' => 'Giới hạn người nhận tối thiểu 1.',
        'max_recipients.max' => 'Giới hạn người nhận tối đa 10000.',
        'from.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
        'to.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
        'to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
    ];

    public function __construct(
        private readonly LoyaltyLedgerService $ledger,
        private readonly PointsService $points,
        private readonly TierService $tiers,
        private readonly MemberCardService $cards,
        private readonly LoyaltyStatsService $stats,
        private readonly PaidMemberCardService $paidCards,
    ) {}

    /**
     * Tổng quan: quy tắc (E02.06), hạng (E02.02–E02.05), thống kê (E02.20), danh sách thành viên, công cụ.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireAny(['crm.view']);
        $filters = $this->periodFilters($request);
        $search = $request->validate(['q' => ['nullable', 'string', 'max:120']])['q'] ?? null;

        $data = [
            'rules' => LoyaltyRules::summary(),
            'tiers' => $this->tiers->all(),
            'stats' => $this->stats->summary($filters['from'], $filters['to']),
            'members' => $this->stats->members($search),
            'mismatches' => $this->ledger->mismatches(),
        ];
        if ($request->expectsJson()) {
            return response()->json($data);
        }

        return view('crm.e02.index', $data + [
            'search' => $search,
            'canManage' => RbacService::allowed('loyalty.manage'),
        ]);
    }

    /**
     * E02.20 — Thống kê hiệu quả chương trình theo kỳ.
     */
    public function stats(Request $request): JsonResponse
    {
        $this->requireAny(['crm.view']);
        $filters = $this->periodFilters($request);

        return response()->json(['data' => $this->stats->summary($filters['from'], $filters['to'])]);
    }

    /**
     * E02.15, E02.16 — Thẻ thành viên và lịch sử giao dịch điểm của một khách.
     */
    public function member(Request $request, int $customerId): View|JsonResponse
    {
        $this->requireAny(['crm.view', 'crm.lookup']);
        $card = $this->cards->card($customerId);
        $history = $this->ledger->history($customerId);
        $ledgerSum = $this->ledger->ledgerSum($customerId);

        if ($request->expectsJson()) {
            return response()->json(['card' => $card, 'history' => $history, 'ledger_sum' => $ledgerSum]);
        }

        return view('crm.e02.member', [
            'card' => $card,
            'history' => $history,
            'ledgerSum' => $ledgerSum,
            'rules' => LoyaltyRules::summary(),
            'canAdjust' => RbacService::allowed('loyalty.adjust'),
            'canRedeem' => RbacService::allowed('loyalty.redeem'),
        ]);
    }

    /**
     * E02.17 — Tạo mã QR thành viên có hạn dùng (không chứa thông tin cá nhân).
     */
    public function qr(Request $request, int $customerId): View|JsonResponse
    {
        $this->requireAny(['crm.view', 'crm.lookup']);
        $qr = $this->cards->issueQr($customerId);
        if ($request->expectsJson()) {
            return response()->json(['data' => $qr]);
        }

        return view('crm.e02.card', ['card' => $this->cards->card($customerId), 'qr' => $qr]);
    }

    /**
     * E02.17 — Tra cứu thẻ thành viên từ mã QR quét tại quầy.
     */
    public function resolveQr(Request $request): JsonResponse
    {
        $this->requireAny(['crm.view', 'crm.lookup']);
        $data = $request->validate(['token' => ['required', 'string', 'max:1000']], self::MESSAGES);

        return response()->json(['data' => $this->cards->resolveQr((string) $data['token'])]);
    }

    /**
     * E02.02, E02.03, E02.05 — Tạo hạng thành viên.
     */
    public function storeTier(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $data = $request->validate(['code' => ['required', 'alpha_dash', 'max:20']] + $this->tierRules(), self::MESSAGES);
        $tier = $this->tiers->create($data, $actor);

        return $this->respond($request, 'Đã tạo hạng '.$tier->name.'.', ['data' => $tier], 201);
    }

    /**
     * E02.02–E02.05 — Cập nhật tên, thứ tự, ngưỡng, ưu đãi và quyền lợi của hạng.
     */
    public function updateTier(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $data = $request->validate($this->tierRules(), self::MESSAGES);
        $tier = $this->tiers->update($id, $data, $actor);

        return $this->respond($request, 'Đã cập nhật hạng '.$tier->name.'.', ['data' => $tier]);
    }

    public function toggleTier(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $tier = $this->tiers->toggle($id, $actor);

        return $this->respond($request, ($tier->active ? 'Đã bật' : 'Đã tạm dừng').' hạng '.$tier->name.'.', ['data' => $tier]);
    }

    /**
     * E02.03 (lên hạng) / E02.04 (duy trì, hạ hạng) — Xét lại hạng theo kỳ.
     */
    public function reviewTiers(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $data = $request->validate([
            'period_months' => ['required', 'integer', 'min:1', 'max:36'],
            'allow_downgrade' => ['nullable', 'boolean'],
        ], self::MESSAGES);
        $result = $this->tiers->review((int) $data['period_months'], (bool) ($data['allow_downgrade'] ?? false), $actor);

        return $this->respond($request, 'Đã xét hạng '.$result['reviewed'].' thành viên: '.$result['upgraded'].' lên hạng, '
            .$result['downgraded'].' hạ hạng.', ['data' => $result]);
    }

    /**
     * E02.13 — Điều chỉnh điểm có lý do và người duyệt.
     */
    public function adjust(Request $request, int $customerId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.adjust']);
        $data = $request->validate([
            'direction' => ['required', Rule::in(['add', 'subtract'])],
            'points' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->points->adjust($customerId, $data['direction'], (int) $data['points'], trim($data['reason']), $actor, $data['request_key']);

        return $this->respond($request, 'Đã điều chỉnh '.$result['points'].' điểm. Số dư: '.$result['balance_after'].' điểm.', ['data' => $result],
            $result['_replayed'] ? 200 : 201, route('e02.members.show', $customerId));
    }

    /**
     * E02.08 — Đổi điểm lấy voucher ưu đãi cá nhân.
     */
    public function redeemVoucher(Request $request, int $customerId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.redeem']);
        $data = $request->validate([
            'points' => ['required', 'integer', 'min:1', 'max:1000000'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->points->redeemForVoucher($customerId, (int) $data['points'], $actor, $data['request_key']);

        return $this->respond($request, 'Đã đổi điểm lấy voucher '.$result['voucher_code'].'.', ['data' => $result],
            $result['_replayed'] ? 200 : 201, route('e02.members.show', $customerId));
    }

    /**
     * E02.10 — Dùng điểm giảm giá cho đơn đang mở (giữ điểm).
     */
    public function applyOrderPoints(Request $request, int $orderId): JsonResponse
    {
        $actor = $this->requireAny(['loyalty.redeem']);
        $data = $request->validate([
            'points' => ['required', 'integer', 'min:1', 'max:1000000'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->points->applyToOrder($orderId, (int) $data['points'], $actor, $data['request_key']);

        return response()->json(['message' => 'Đã dùng '.$result['points'].' điểm giảm giá cho đơn #'.$orderId.'.', 'data' => $result],
            $result['_replayed'] ? 200 : 201);
    }

    /**
     * E02.10 — Hoàn điểm đang giữ trên đơn chưa hoàn tất.
     */
    public function releaseOrderPoints(Request $request, int $orderId): JsonResponse
    {
        $actor = $this->requireAny(['loyalty.redeem']);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']], self::MESSAGES);
        $result = $this->points->releaseFromOrder($orderId, trim($data['reason']), (int) $actor->id);

        return response()->json(['message' => 'Đã hoàn '.$result['points'].' điểm cho khách.', 'data' => $result]);
    }

    /**
     * E02.14 — Thu hồi điểm của các đơn đã hủy (và hoàn điểm đang giữ).
     */
    public function reconcileCancellations(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $result = $this->points->reconcileCancelledOrders((int) $actor->id);

        return $this->respond($request, 'Đã xử lý '.$result['orders'].' đơn hủy: thu hồi '.$result['reversed'].' điểm, hoàn '
            .$result['released'].' điểm giữ, thiếu '.$result['shortfall'].' điểm.', ['data' => $result]);
    }

    /**
     * E02.12 — Xử lý điểm hết hạn theo lô.
     */
    public function expire(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $data = $request->validate([
            'valid_months' => ['required', 'integer', 'min:1', 'max:60'],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ], self::MESSAGES);
        $asOf = isset($data['as_of']) ? Carbon::createFromFormat('Y-m-d', $data['as_of'])->endOfDay() : now();
        abort_if($asOf->isFuture() && ! $asOf->isToday(), 422, 'Không xử lý hết hạn cho ngày trong tương lai.');
        $result = $this->points->expire((int) $data['valid_months'], $asOf, (int) $actor->id);

        return $this->respond($request, 'Đã ghi hết hạn '.$result['points'].' điểm của '.$result['customers'].' khách.', ['data' => $result]);
    }

    /**
     * E02.18 — Tặng điểm sinh nhật.
     */
    public function birthdayBonus(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $data = $request->validate([
            'points' => ['required', 'integer', 'min:1', 'max:100000'],
            'mode' => ['required', Rule::in(['day', 'month'])],
            'date' => ['required', 'date_format:Y-m-d'],
        ], self::MESSAGES);
        $result = $this->points->birthdayBonus((int) $data['points'], $data['mode'], Carbon::createFromFormat('Y-m-d', $data['date']), (int) $actor->id);

        return $this->respond($request, 'Đã tặng điểm sinh nhật cho '.$result['granted'].' khách (bỏ qua '.$result['skipped'].' khách đã nhận).', ['data' => $result]);
    }

    /**
     * E02.19 — Tặng điểm theo sự kiện có giới hạn người nhận.
     */
    public function eventBonus(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAny(['loyalty.manage']);
        $data = $request->validate([
            'event_code' => ['required', 'alpha_dash', 'max:30'],
            'event_name' => ['required', 'string', 'max:120'],
            'points' => ['required', 'integer', 'min:1', 'max:100000'],
            'customer_ids' => ['required', 'array', 'max:500'],
            'customer_ids.*' => ['integer'],
            'max_recipients' => ['required', 'integer', 'min:1', 'max:10000'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->points->eventBonus($data['event_code'], $data['event_name'], (int) $data['points'], $data['customer_ids'],
            (int) $data['max_recipients'], $actor, $data['request_key']);

        return $this->respond($request, 'Sự kiện '.$result['event_code'].': tặng '.$result['granted'].' khách, trùng '.$result['duplicate']
            .', vượt giới hạn '.$result['over_limit'].'.', ['data' => $result], $result['_replayed'] ? 200 : 201);
    }

    /**
     * @return array<string, list<string>>
     */
    private function tierRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
            'min_points' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'min_spend' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'discount_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'benefits' => ['nullable', 'array', 'max:10'],
            'benefits.*.title' => ['nullable', 'string', 'max:120'],
            'benefits.*.condition' => ['nullable', 'string', 'max:255'],
            'benefits.*.limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array{from: string, to: string}
     */
    private function periodFilters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], self::MESSAGES);

        return [
            'from' => $data['from'] ?? now()->startOfMonth()->toDateString(),
            'to' => $data['to'] ?? now()->toDateString(),
        ];
    }

    /**
     * Cho qua khi người dùng có ít nhất một trong các quyền (kiểm ở server, 403 nếu không).
     *
     * @param  list<string>  $permissions
     */
    private function requireAny(array $permissions): object
    {
        $user = Auth::guard('web')->user();
        $allowed = $user !== null && collect($permissions)->contains(fn (string $permission): bool => RbacService::allowed($permission, $user));
        abort_unless($allowed, 403, 'Tài khoản không có quyền thao tác chức năng thành viên & tích điểm.');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, string $message, array $payload, int $status = 200, ?string $redirect = null): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message] + $payload, $status);
        }

        return ($redirect ? redirect($redirect) : redirect()->route('e02.index'))->with('success', $message);
    }

    /**
     * Thẻ thành viên trả phí: danh sách thẻ đã bán và form bán thẻ tại quầy.
     */
    public function paidCards(): View
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);

        return view('crm.e02.paid-cards', [
            'terms' => $this->paidCards->terms(),
            'cards' => $this->paidCards->recent(),
        ]);
    }

    /**
     * Bán thẻ thành viên tại quầy (tiền mặt vào két ca đang mở, hoặc chuyển khoản).
     */
    public function sellPaidCard(Request $request): RedirectResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'name' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:160'],
            'method' => ['required', Rule::in(['cash', 'transfer'])],
            'request_key' => ['required', 'string', 'max:100'],
        ], ['phone.required' => 'Vui lòng nhập số điện thoại khách.', 'email.email' => 'Email không hợp lệ.']);
        $result = $this->paidCards->sell([
            'phone' => $data['phone'], 'name' => (string) ($data['name'] ?? ''), 'email' => $data['email'] ?? null, 'method' => $data['method'],
        ], (int) Auth::id(), $data['request_key']);

        return redirect()->route('e02.paid-cards')->with('success', 'Đã bán thẻ '.$result['code'].'.');
    }

    /**
     * Áp giảm giá thẻ thành viên cho đơn đang mở (một lần mỗi ngày).
     */
    public function applyPaidCard(Request $request, int $orderId): RedirectResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'card' => ['required', 'string', 'max:30'],
            'request_key' => ['required', 'string', 'max:100'],
        ], ['card.required' => 'Nhập mã thẻ hoặc số điện thoại khách.']);
        $result = $this->paidCards->applyToOrder($orderId, $data['card'], (int) Auth::id(), $data['request_key']);

        return back()->with('success', 'Đã giảm '.number_format((int) $result['amount'], 0, ',', '.').' ₫ bằng thẻ '.$result['code'].'.');
    }

    /**
     * Gỡ giảm giá thẻ thành viên khỏi đơn đang mở; lượt dùng hôm nay được trả lại.
     */
    public function releasePaidCard(Request $request, int $orderId): RedirectResponse
    {
        $this->requireRoles(['owner', 'manager', 'cashier']);
        $this->paidCards->releaseFromOrder($orderId, 'Thu ngân gỡ thẻ khỏi đơn', (int) Auth::id());

        return back()->with('success', 'Đã gỡ giảm giá thẻ thành viên.');
    }
}
