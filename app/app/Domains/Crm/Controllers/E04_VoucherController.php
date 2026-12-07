<?php

namespace App\Domains\Crm\Controllers;

use App\Domains\Crm\Services\E04_Voucher\VoucherIssuanceService;
use App\Domains\Crm\Services\E04_Voucher\VoucherService;
use App\Domains\Crm\Services\E04_Voucher\VoucherStatsService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\RbacService;
use App\Support\OrderLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * E04 — Quản lý voucher (E04.01..E04.17).
 *
 * Phân quyền (BR-05):
 * - Xem danh sách, chi tiết, lịch sử, thống kê, danh sách chưa dùng: owner, marketing (vouchers.manage), manager (crm.view).
 * - Tạo, tạo hàng loạt, sửa, phát hành tự động, thu hồi: CHỈ owner và marketing (vouchers.manage).
 * - Kiểm tra / giữ chỗ / chốt / giải phóng / xử lý hủy hoàn voucher trên đơn: owner, marketing, cashier, manager.
 */
class E04_VoucherController extends DomainController
{
    private const MESSAGES = [
        'code.required' => 'Vui lòng nhập mã voucher.',
        'code.max' => 'Mã voucher tối đa 40 ký tự.',
        'code.regex' => 'Mã voucher chỉ gồm chữ, số, dấu gạch ngang hoặc gạch dưới.',
        'prefix.required' => 'Vui lòng nhập tiền tố mã voucher.',
        'prefix.max' => 'Tiền tố tối đa 16 ký tự.',
        'prefix.regex' => 'Tiền tố chỉ gồm chữ, số, dấu gạch ngang hoặc gạch dưới.',
        'quantity.required' => 'Vui lòng nhập số lượng mã cần phát hành.',
        'quantity.integer' => 'Số lượng mã phải là số nguyên.',
        'quantity.min' => 'Số lượng mã tối thiểu là 1.',
        'quantity.max' => 'Mỗi đợt tạo hàng loạt tối đa 200 mã.',
        'code_length.integer' => 'Độ dài mã ngẫu nhiên phải là số nguyên.',
        'code_length.min' => 'Độ dài mã ngẫu nhiên tối thiểu 6 ký tự.',
        'code_length.max' => 'Độ dài mã ngẫu nhiên tối đa 12 ký tự.',
        'name.required' => 'Vui lòng nhập tên chương trình voucher.',
        'name.max' => 'Tên chương trình tối đa 120 ký tự.',
        'type.required' => 'Vui lòng chọn loại giảm giá.',
        'type.in' => 'Loại giảm giá phải là percent hoặc fixed.',
        'value.required' => 'Vui lòng nhập giá trị giảm.',
        'value.integer' => 'Giá trị giảm phải là số nguyên.',
        'value.min' => 'Giá trị giảm phải lớn hơn 0.',
        'max_discount.integer' => 'Mức giảm tối đa phải là số nguyên VND.',
        'max_discount.min' => 'Mức giảm tối đa phải lớn hơn 0 VND.',
        'min_order.integer' => 'Giá trị đơn tối thiểu phải là số nguyên VND.',
        'min_order.min' => 'Giá trị đơn tối thiểu không được âm.',
        'usage_limit.integer' => 'Tổng lượt sử dụng phải là số nguyên.',
        'usage_limit.min' => 'Tổng lượt sử dụng tối thiểu là 1.',
        'per_customer_limit.integer' => 'Số lượt mỗi khách phải là số nguyên.',
        'per_customer_limit.min' => 'Số lượt mỗi khách tối thiểu là 1.',
        'starts_at.date' => 'Thời điểm bắt đầu không hợp lệ.',
        'expires_at.date' => 'Thời điểm hết hạn không hợp lệ.',
        'assigned_customer_id.integer' => 'Mã khách hàng không hợp lệ.',
        'assigned_segment_id.integer' => 'Mã nhóm khách hàng không hợp lệ.',
        'trigger.required' => 'Vui lòng chọn trigger phát hành tự động.',
        'trigger.in' => 'Trigger phát hành không hợp lệ.',
        'valid_days.integer' => 'Số ngày hiệu lực phải là số nguyên.',
        'valid_days.min' => 'Số ngày hiệu lực tối thiểu 1 ngày.',
        'valid_days.max' => 'Số ngày hiệu lực tối đa 365 ngày.',
        'date.date_format' => 'Ngày xử lý phải theo định dạng YYYY-MM-DD.',
        'mode.in' => 'Chế độ sinh nhật phải là day hoặc month.',
        'reason.required' => 'Vui lòng nhập lý do thao tác.',
        'reason.min' => 'Lý do tối thiểu 3 ký tự.',
        'reason.max' => 'Lý do tối đa 255 ký tự.',
        'request_key.required' => 'Thiếu khóa chống trùng lặp.',
        'request_key.max' => 'Khóa chống trùng lặp không hợp lệ.',
        'subtotal.required_without' => 'Vui lòng nhập tạm tính đơn hàng hoặc mã đơn.',
        'subtotal.integer' => 'Tạm tính đơn hàng phải là số nguyên VND.',
        'subtotal.min' => 'Tạm tính đơn hàng không được âm.',
        'from.date_format' => 'Từ ngày phải theo định dạng YYYY-MM-DD.',
        'to.date_format' => 'Đến ngày phải theo định dạng YYYY-MM-DD.',
        'to.after_or_equal' => 'Đến ngày phải lớn hơn hoặc bằng từ ngày.',
    ];

    public function __construct(
        private readonly VoucherService $vouchers,
        private readonly VoucherIssuanceService $issuance,
        private readonly VoucherStatsService $stats,
    ) {}

    /**
     * E04.01..E04.17 — Danh sách voucher và bộ lọc.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireViewAccess();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'status' => ['nullable', Rule::in(['active', 'revoked', 'expired', 'scheduled', 'exhausted'])],
            'assigned' => ['nullable', Rule::in(['customer', 'segment', 'public'])],
        ], self::MESSAGES);

        $rows = $this->stats->listVouchers($filters);
        $unused = $this->stats->unusedAndExpiring(7, 'all');

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows, 'unused_count' => $unused->count(), 'filters' => $filters]);
        }

        return view('crm.e04.index', [
            'vouchers' => $rows,
            'filters' => $filters,
            'unusedCount' => $unused->count(),
            'canManage' => RbacService::allowed('vouchers.manage'),
        ]);
    }

    /**
     * Form tạo voucher đơn lẻ, hàng loạt và phát hành tự động.
     */
    public function create(Request $request): View
    {
        $this->requireManageAccess();

        return view('crm.e04.create', [
            'customers' => DB::table('customers')->whereNull('merged_into_id')->whereNull('deletion_requested_at')->orderBy('name')->limit(100)->get(['id', 'code', 'name']),
            'segments' => DB::table('crm_segments')->orderBy('name')->get(['id', 'name', 'kind']),
            'triggers' => VoucherIssuanceService::TRIGGERS,
        ]);
    }

    /**
     * E04.01, E04.03–E04.10 — Tạo 1 mã voucher.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManageAccess();
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'max_discount' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'min_order' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'assigned_customer_id' => ['nullable', 'integer', 'min:1'],
            'assigned_segment_id' => ['nullable', 'integer', 'min:1'],
            'restore_on_cancel' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->vouchers->create($data, (int) $actor->id, (string) $data['request_key']);
        $message = 'Đã tạo voucher '.$result['code'].'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['_replayed'] ? 200 : 201);
        }

        return redirect()->route('e04.show', $result['resource_id'])->with('success', $message);
    }

    /**
     * E04.02 — Tạo hàng loạt mã voucher theo tiền tố (1..200 mã).
     */
    public function batchStore(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManageAccess();
        $data = $request->validate([
            'prefix' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9_-]+$/'],
            'quantity' => ['required', 'integer', 'min:1', 'max:200'],
            'code_length' => ['nullable', 'integer', 'min:6', 'max:12'],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'max_discount' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'min_order' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'assigned_segment_id' => ['nullable', 'integer', 'min:1'],
            'restore_on_cancel' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->vouchers->batchCreate($data, (int) $actor->id, (string) $data['request_key']);
        $message = 'Đã phát hành hàng loạt '.$result['quantity'].' mã voucher với tiền tố '.$result['prefix'].'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['_replayed'] ? 200 : 201);
        }

        return redirect()->route('e04.index', ['q' => $result['prefix']])->with('success', $message);
    }

    /**
     * E04.11 — Phát hành voucher tự động theo trigger (first_order, birthday, segment).
     */
    public function autoIssue(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManageAccess();
        $data = $request->validate([
            'trigger' => ['required', Rule::in(array_keys(VoucherIssuanceService::TRIGGERS))],
            'name' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'max_discount' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'min_order' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'segment_id' => ['nullable', 'integer', 'min:1'],
            'mode' => ['nullable', Rule::in(['day', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'campaign_tag' => ['nullable', 'string', 'max:20'],
            'restore_on_cancel' => ['nullable', 'boolean'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->issuance->autoIssue($data, (int) $actor->id, (string) $data['request_key']);
        $message = 'Phát hành tự động ('.$result['trigger'].'): đã cấp '.$result['issued'].' voucher, bỏ qua trùng '.$result['skipped_duplicate'].'.';

        if ($request->expectsJson()) {
            $status = ($result['_replayed'] ?? false) ? 200 : (int) ($result['status_code'] ?? 200);

            return response()->json(['message' => $message, 'data' => $result], $status);
        }

        return redirect()->route('e04.index')->with('success', $message);
    }

    /**
     * E04.15 — Chi tiết voucher, đơn đang giữ chỗ và lịch sử sử dụng.
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->requireViewAccess();
        $detail = $this->stats->findDetail($id);

        if ($request->expectsJson()) {
            return response()->json(['data' => $detail]);
        }

        return view('crm.e04.show', $detail + [
            'canManage' => RbacService::allowed('vouchers.manage'),
            'customers' => DB::table('customers')->whereNull('merged_into_id')->whereNull('deletion_requested_at')->orderBy('name')->limit(100)->get(['id', 'code', 'name']),
            'segments' => DB::table('crm_segments')->orderBy('name')->get(['id', 'name', 'kind']),
        ]);
    }

    /**
     * Sửa quy tắc / gia hạn voucher.
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManageAccess();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'max_discount' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'min_order' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'assigned_customer_id' => ['nullable', 'integer', 'min:1'],
            'assigned_segment_id' => ['nullable', 'integer', 'min:1'],
            'restore_on_cancel' => ['nullable', 'boolean'],
        ], self::MESSAGES);

        $voucher = $this->vouchers->update($id, $data, (int) $actor->id);
        $message = 'Đã cập nhật voucher '.$voucher->code.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $voucher]);
        }

        return redirect()->route('e04.show', $id)->with('success', $message);
    }

    /**
     * E04.13 — Thu hồi voucher (vô hiệu các lượt chưa dùng, giữ nguyên lịch sử).
     */
    public function revoke(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireManageAccess();
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], self::MESSAGES);

        $voucher = $this->vouchers->revoke($id, (string) $data['reason'], (int) $actor->id);
        $message = 'Đã thu hồi voucher '.$voucher->code.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $voucher]);
        }

        return redirect()->route('e04.show', $id)->with('success', $message);
    }

    /**
     * E04.15, E04.16 — Thống kê tỷ lệ sử dụng và lịch sử sử dụng voucher.
     */
    public function stats(Request $request): View|JsonResponse
    {
        $this->requireViewAccess();

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'code' => ['nullable', 'string', 'max:40'],
            'customer_q' => ['nullable', 'string', 'max:80'],
            'order_id' => ['nullable', 'integer', 'min:1'],
        ], self::MESSAGES);

        $from = $filters['from'] ?? now()->timezone(VoucherStatsService::TZ)->startOfMonth()->toDateString();
        $to = $filters['to'] ?? now()->timezone(VoucherStatsService::TZ)->toDateString();

        $summary = $this->stats->summary($from, $to);
        $history = $this->stats->redemptionHistory($filters + ['from' => $from, 'to' => $to], 150);
        $unused = $this->stats->unusedAndExpiring(7, 'all');

        if ($request->expectsJson()) {
            return response()->json([
                'summary' => $summary,
                'history' => $history,
                'unused' => $unused,
            ]);
        }

        return view('crm.e04.stats', [
            'summary' => $summary,
            'history' => $history,
            'unused' => $unused,
            'filters' => $filters + ['from' => $from, 'to' => $to],
            'canManage' => RbacService::allowed('vouchers.manage'),
        ]);
    }

    /**
     * E04.17 — Danh sách voucher chưa sử dụng / sắp hết hạn để thu hồi nhanh.
     */
    public function unused(Request $request): View|JsonResponse
    {
        $this->requireViewAccess();

        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'mode' => ['nullable', Rule::in(['all', 'unused', 'expiring'])],
            'q' => ['nullable', 'string', 'max:80'],
        ], self::MESSAGES);

        $days = (int) ($data['days'] ?? 7);
        $mode = (string) ($data['mode'] ?? 'all');
        $rows = $this->stats->unusedAndExpiring($days, $mode, $data['q'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows, 'days' => $days, 'mode' => $mode]);
        }

        return view('crm.e04.stats', [
            'summary' => $this->stats->summary(
                now()->timezone(VoucherStatsService::TZ)->startOfMonth()->toDateString(),
                now()->timezone(VoucherStatsService::TZ)->toDateString()
            ),
            'history' => collect(),
            'unused' => $rows,
            'filters' => ['days' => $days, 'mode' => $mode, 'q' => $data['q'] ?? '', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()],
            'canManage' => RbacService::allowed('vouchers.manage'),
        ]);
    }

    /**
     * E04.12 — Kiểm tra tính hợp lệ của voucher trên đơn hàng hoặc tạm tính.
     */
    public function validateCode(Request $request): JsonResponse
    {
        $this->requireOrderVoucherAccess();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'subtotal' => ['nullable', 'required_without:order_id', 'integer', 'min:0', 'max:100000000000'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
        ], self::MESSAGES);

        $excludeOrderId = null;
        $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;

        if (! empty($data['order_id'])) {
            $order = DB::table('orders')->find((int) $data['order_id']);
            abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
            $excludeOrderId = (int) $order->id;
            $subtotal = isset($data['subtotal']) ? (int) $data['subtotal'] : OrderLedger::summary($order)['subtotal'];
            $customerId ??= $order->customer_id !== null ? (int) $order->customer_id : null;
        } else {
            $subtotal = (int) $data['subtotal'];
        }

        $result = $this->vouchers->validateForOrder((string) $data['code'], $subtotal, $customerId, $excludeOrderId);

        if (! $result['ok']) {
            return response()->json([
                'valid' => false,
                'message' => $result['message'],
                'data' => ['discount' => 0],
            ], $result['conflict'] ? 409 : 422);
        }

        return response()->json([
            'valid' => true,
            'message' => $result['message'],
            'data' => [
                'voucher_id' => (int) $result['voucher']->id,
                'code' => $result['voucher']->code,
                'name' => $result['voucher']->name,
                'type' => $result['voucher']->type,
                'discount' => $result['discount'],
                'discount_formatted' => MoneyService::formatVnd($result['discount']),
                'held_count' => $result['held_count'],
                'redeemed_count' => $result['redeemed_count'],
            ],
        ]);
    }

    /**
     * Giữ chỗ voucher trên đơn đang mở trước khi thanh toán.
     */
    public function hold(Request $request, int $orderId): JsonResponse
    {
        $actor = $this->requireOrderVoucherAccess();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'request_key' => ['nullable', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->vouchers->holdOnOrder(
            $orderId,
            (string) $data['code'],
            isset($data['customer_id']) ? (int) $data['customer_id'] : null,
            (int) $actor->id,
            $data['request_key'] ?? null
        );

        return response()->json([
            'message' => 'Đã giữ chỗ voucher '.$result['voucher_code'].' cho đơn #'.$orderId.'.',
            'data' => $result,
        ]);
    }

    /**
     * Chốt sử dụng voucher khi thanh toán thành công (idempotent).
     */
    public function commit(Request $request, int $orderId): JsonResponse
    {
        $actor = $this->requireOrderVoucherAccess();
        $data = $request->validate([
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->vouchers->commitRedemption($orderId, (string) $data['request_key'], (int) $actor->id);

        return response()->json([
            'message' => 'Đã chốt sử dụng voucher '.$result['voucher_code'].' cho đơn #'.$orderId.'.',
            'data' => $result,
        ]);
    }

    /**
     * Giải phóng giữ chỗ voucher khi thanh toán thất bại hoặc gỡ trước khi thu tiền.
     */
    public function release(Request $request, int $orderId): JsonResponse
    {
        $actor = $this->requireOrderVoucherAccess();
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], self::MESSAGES);

        $result = $this->vouchers->releaseHold($orderId, (string) $data['reason'], (int) $actor->id);

        return response()->json([
            'message' => $result['released'] ? 'Đã giải phóng voucher đang giữ của đơn #'.$orderId.'.' : 'Đơn không giữ voucher nào.',
            'data' => $result,
        ]);
    }

    /**
     * E04.14 — Xử lý voucher khi hủy hoặc hoàn toàn phần đơn theo cờ restore_on_cancel.
     */
    public function cancelHandle(Request $request, int $orderId): JsonResponse
    {
        $actor = $this->requireOrderVoucherAccess();
        $data = $request->validate([
            'event_type' => ['required', Rule::in(['cancel', 'full_refund', 'refund'])],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->vouchers->handleOrderCancelOrRefund(
            $orderId,
            (string) $data['event_type'],
            (string) $data['reason'],
            (int) $actor->id,
            (string) $data['request_key']
        );

        return response()->json([
            'message' => $result['restored'] ? 'Đã khôi phục lượt voucher cho đơn #'.$orderId.'.' : 'Đã ghi nhận giữ nguyên trạng thái voucher theo chính sách.',
            'data' => $result,
        ]);
    }

    private function requireViewAccess(): object
    {
        $user = Auth::guard('web')->user();
        $allowed = $user !== null
            && (! isset($user->active) || $user->active)
            && (RbacService::allowed('vouchers.manage', $user) || RbacService::allowed('crm.view', $user));
        abort_unless($allowed, 403, 'Tài khoản không có quyền xem thông tin voucher.');

        return $user;
    }

    private function requireManageAccess(): object
    {
        $this->requirePermission('vouchers.manage');

        return Auth::guard('web')->user();
    }

    private function requireOrderVoucherAccess(): object
    {
        $user = Auth::guard('web')->user();
        $allowed = $user !== null
            && (! isset($user->active) || $user->active)
            && (RbacService::allowed('vouchers.manage', $user)
                || RbacService::allowed('orders.discount', $user)
                || RbacService::allowed('crm.lookup', $user));
        abort_unless($allowed, 403, 'Tài khoản không có quyền kiểm tra hoặc áp dụng voucher lên đơn.');

        return $user;
    }
}
