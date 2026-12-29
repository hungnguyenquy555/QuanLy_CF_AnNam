<?php

namespace App\Domains\Pos\Controllers;

use App\Domains\Pos\Services\B04_Payment\OrderAdjustmentService;
use App\Domains\Pos\Services\B04_Payment\PaymentCollectionService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\PaymentService;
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
 * Module B04 — Thanh toán (SRS B04.01..B04.24). Tiền thu đi qua Shared\PaymentService; webhook provider cần route công khai (xem docs/contract-requests/B04.md).
 */
final class B04_PaymentController extends DomainController
{
    public function __construct(
        private readonly PaymentCollectionService $collector,
        private readonly OrderAdjustmentService $adjustments
    ) {}

    /**
     * B04.22 — Màn thanh toán của đơn: số dư, lịch sử payment/refund, người xử lý.
     */
    public function show(Request $request, int $orderId): View|JsonResponse
    {
        $this->requirePermission('orders.view');
        $order = $this->order($orderId);
        $data = [
            'order' => $order,
            'summary' => OrderLedger::summary($order),
            'payments' => DB::table('payments as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.order_id', $orderId)->orderBy('p.id')
                ->get(['p.id', 'p.method', 'p.amount', 'p.tendered', 'p.change_given', 'p.status', 'p.reference', 'p.bank_transaction_id', 'p.failure_reason', 'p.reconcile_status', 'p.created_at', 'u.name as user_name']),
            'refunds' => DB::table('refunds as r')->leftJoin('users as u', 'u.id', '=', 'r.user_id')
                ->where('r.order_id', $orderId)->orderBy('r.id')
                ->get(['r.id', 'r.method', 'r.amount', 'r.reason', 'r.status', 'r.created_at', 'u.name as user_name']),
            'lines' => $this->adjustments->activeLines($orderId),
        ];

        if ($request->expectsJson()) {
            return response()->json($data);
        }

        $tableName = DB::table('table_sessions as s')->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('s.id', $order->table_session_id)->value('t.name');

        return view('pos.b04.show', $data + [
            'place' => OrderLedger::label($order, $tableName),
            'methodLabels' => PaymentCollectionService::METHOD_LABELS,
            'statusLabels' => PaymentCollectionService::STATUS_LABELS,
            'canPay' => RbacService::allowed('orders.pay'),
            'canDiscount' => RbacService::allowed('orders.discount'),
            'canRefund' => RbacService::allowed('orders.refund'),
        ]);
    }

    /**
     * B04.01, B04.05, B04.07, B04.08, B04.11, B04.12, B04.24 — Thu tiền mặt/thẻ, một phần hoặc nhiều lần.
     */
    public function collect(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $data = $request->validate([
            'method' => ['required', Rule::in(['cash', 'card'])],
            'amount' => 'required|integer|min:1|max:1000000000',
            'tendered' => 'nullable|integer|min:0|max:1000000000',
            'reference' => 'nullable|string|max:60',
            'request_key' => 'required|string|max:100',
        ]);
        $result = $this->collector->collect($orderId, $data, (int) Auth::id());

        return $this->respond($request, $result, $result['completed'] ? 'Đã thu đủ, đơn hoàn tất.' : 'Đã ghi nhận khoản thu.', 201, $orderId);
    }

    /**
     * B04.02, B04.06 — Tạo giao dịch chuyển khoản/ví ở trạng thái chờ.
     */
    public function createAttempt(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $data = $request->validate([
            'method' => ['required', Rule::in(['transfer', 'ewallet'])],
            'amount' => 'nullable|integer|min:1|max:1000000000',
            'request_key' => 'required|string|max:100',
        ]);
        $result = $this->collector->createAttempt($orderId, $data['method'], isset($data['amount']) ? (int) $data['amount'] : null, $data['request_key'], (int) Auth::id());

        return $this->respond($request, $result, 'Đã tạo giao dịch chờ xác minh.', $result['created'] ? 201 : 200, $orderId);
    }

    /**
     * B04.03 — Nội dung mã VietQR theo đúng số tiền của giao dịch chờ.
     */
    public function qr(int $orderId, int $paymentId): JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);

        return response()->json(['data' => $this->collector->qrFor($orderId, $paymentId)]);
    }

    /**
     * B04.04 — Thu ngân đối chiếu tiền thực nhận; lệch số tiền thì không ghi nhận.
     */
    public function confirm(Request $request, int $orderId, int $paymentId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $data = $request->validate([
            'reference' => 'required|string|max:80',
            'received_amount' => 'required|integer|min:0|max:1000000000',
        ]);
        $result = $this->collector->confirmTransfer($orderId, $paymentId, $data['reference'], (int) $data['received_amount'], (int) Auth::id());

        return $this->respond($request, $result, $result['message'], 200, $orderId);
    }

    /**
     * B04.21 — Ghi nhận giao dịch thất bại/hủy với mã lỗi.
     */
    public function fail(Request $request, int $orderId, int $paymentId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $data = $request->validate([
            'status' => ['required', Rule::in(['failed', 'cancelled'])],
            'error_code' => 'nullable|string|max:40',
            'reason' => 'required|string|max:200',
        ]);
        $payment = $this->collector->failAttempt($orderId, $paymentId, $data['status'], (string) ($data['error_code'] ?? ''), $data['reason'], (int) Auth::id());

        return $this->respond($request, ['payment_id' => (int) $payment->id, 'status' => $payment->status], 'Đã ghi nhận giao dịch không thành công.', 200, $orderId);
    }

    /**
     * B04.13, B04.14 — Giảm giá theo % hoặc số tiền, giới hạn theo quyền.
     */
    public function discount(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.discount');
        $this->order($orderId);
        $data = $request->validate([
            'type' => ['required', Rule::in(['percent', 'amount'])],
            'value' => 'required|integer|min:0|max:1000000000',
            'reason' => 'nullable|string|max:255',
        ]);
        $result = $this->adjustments->applyDiscount($orderId, $data['type'], (int) $data['value'], $data['reason'] ?? null, Auth::user());

        return $this->respond($request, $result, 'Đã cập nhật giảm giá.', 200, $orderId);
    }

    /**
     * B04.15 — Phụ thu có lý do, hiển thị trước khi thu.
     */
    public function surcharge(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.discount');
        $this->order($orderId);
        $data = $request->validate([
            'type' => ['required', Rule::in(['percent', 'amount'])],
            'value' => 'required|integer|min:0|max:1000000000',
            'reason' => 'nullable|string|max:255',
        ]);
        $result = $this->adjustments->applySurcharge($orderId, $data['type'], (int) $data['value'], $data['reason'] ?? null, (int) Auth::id());

        return $this->respond($request, $result, 'Đã cập nhật phụ thu.', 200, $orderId);
    }

    /**
     * B04.16 — Áp voucher (lượt dùng ghi khi đơn hoàn tất).
     */
    public function voucher(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $data = $request->validate(['code' => 'required|string|max:40', 'phone' => 'nullable|string|max:20'], ['code.required' => 'Hãy nhập mã voucher.']);
        $result = $this->adjustments->applyVoucher($orderId, $data['code'], $data['phone'] ?? null);

        return $this->voucherReply($request, $result, 'Đã áp voucher '.$result['code'].', giảm '.MoneyService::formatVnd($result['discount']).'.');
    }

    /**
     * B04.16 — Gỡ voucher khi chưa thu tiền.
     */
    public function removeVoucher(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $result = $this->adjustments->removeVoucher($orderId, (int) Auth::id());

        return $this->voucherReply($request, $result, 'Đã gỡ voucher '.$result['code'].'.');
    }

    /**
     * Voucher được nhập ở cả trang thanh toán, trang bàn và trang đơn, nên trả nhân viên về đúng trang vừa bấm.
     *
     * @param  array<string, mixed>  $result
     */
    private function voucherReply(Request $request, array $result, string $message): RedirectResponse|JsonResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $message, 'data' => $result]) : back()->with('success', $message);
    }

    /**
     * B04.09, B04.10 — Gợi ý chia tiền theo khách hoặc theo món (chỉ tính, không ghi tiền).
     */
    public function split(Request $request, int $orderId): JsonResponse
    {
        $this->requirePermission('orders.pay');
        $this->order($orderId);
        $data = $request->validate([
            'mode' => ['required', Rule::in(['guests', 'items'])],
            'guests' => 'required_if:mode,guests|nullable|integer',
            'groups' => 'required_if:mode,items|nullable|array|max:50',
            'groups.*' => 'array',
            'groups.*.*' => 'integer',
        ]);

        return response()->json(['data' => $data['mode'] === 'guests'
            ? $this->adjustments->splitByGuests($orderId, (int) $data['guests'])
            : $this->adjustments->splitByItems($orderId, $data['groups'])]);
    }

    /**
     * B04.19, B04.20 — Hoàn tiền toàn bộ/một phần; có quyền, lý do, không vượt tiền đã thu.
     */
    public function refund(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('orders.refund');
        $this->order($orderId);
        $data = $request->validate([
            'method' => ['required', Rule::in(['cash', 'transfer', 'card', 'ewallet'])],
            'amount' => 'required|integer|min:1|max:1000000000',
            'reason' => 'required|string|max:255',
            'order_item_id' => 'nullable|integer',
            'request_key' => 'required|string|max:100',
        ]);
        if (isset($data['order_item_id'])) {
            abort_unless(DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')->where('b.order_id', $orderId)->where('i.id', $data['order_item_id'])->exists(),
                422, 'Món hoàn tiền không thuộc đơn.');
        }
        $refundId = PaymentService::recordRefund($orderId, $data, (int) Auth::id());

        return $this->respond($request, ['refund_id' => $refundId, 'outstanding' => OrderLedger::summary($this->order($orderId))['outstanding']], 'Đã ghi nhận hoàn tiền.', 201, $orderId);
    }

    /**
     * B04.23 — Danh sách giao dịch chuyển khoản/ví cần đối soát (chờ hoặc lệch).
     */
    public function reconcile(Request $request): View|JsonResponse
    {
        abort_unless(RbacService::allowed('finance.manage') || RbacService::allowed('shifts.approve'), 403, 'Tài khoản không có quyền đối soát giao dịch.');
        $filters = $request->validate([
            'state' => ['nullable', Rule::in(['pending', 'mismatch', 'matched'])],
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);
        $query = DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->whereIn('p.method', ['transfer', 'ewallet', 'card']);
        $state = $filters['state'] ?? null;
        if ($state === 'pending') {
            $query->where('p.status', 'pending')->where(fn ($q) => $q->whereNull('p.reconcile_status')->orWhere('p.reconcile_status', '!=', 'mismatch'));
        } elseif ($state === 'mismatch') {
            $query->where('p.reconcile_status', 'mismatch');
        } elseif ($state === 'matched') {
            $query->where('p.reconcile_status', 'matched');
        }
        if (! empty($filters['from'])) {
            $query->whereDate('p.created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('p.created_at', '<=', $filters['to']);
        }
        $rows = $query->orderByDesc('p.id')->limit(200)
            ->get(['p.id', 'p.order_id', 'o.order_code', 'p.method', 'p.amount', 'p.status', 'p.bank_transaction_id', 'p.reconcile_status', 'p.failure_reason', 'p.created_at', 'u.name as user_name']);

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows]);
        }

        return view('pos.b04.reconcile', ['rows' => $rows, 'filters' => $filters, 'methodLabels' => PaymentCollectionService::METHOD_LABELS, 'statusLabels' => PaymentCollectionService::STATUS_LABELS]);
    }

    private function order(int $orderId): object
    {
        $order = DB::table('orders')->find($orderId);
        abort_unless($order !== null, 404, 'Không tìm thấy đơn hàng.');
        if ($order->branch_id) {
            $this->requireBranch((int) $order->branch_id);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(Request $request, array $data, string $message, int $status, int $orderId): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $data], $status);
        }

        return redirect()->route('b04.show', $orderId)->with('status', $message);
    }
}
