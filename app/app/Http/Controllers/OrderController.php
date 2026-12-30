<?php

namespace App\Http\Controllers;

use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Shared\InventoryService;
use App\Support\CashDrawer;
use App\Support\ComboLines;
use App\Support\Loyalty;
use App\Support\OrderItems;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\Stock;
use App\Support\TableGroup;
use App\Support\VietQr;
use App\Support\Voucher;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class OrderController extends Controller
{
    public function cancel(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $this->permission('orders.refund');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            if ($order->status === 'cancelled') {
                return;
            }
            abort_unless($order->status === 'open', 409, 'Đơn đã hoàn tất.');
            abort_if(OrderLedger::summary($order)['net_paid'] > 0, 409, 'Hãy hủy từng món và hoàn tiền trước khi đóng đơn.');
            $this->closeAsCancelled($order, $data['reason']);
        }, 3);

        return redirect()->route('staff.orders')->with('success', 'Đã hủy đơn và giải phóng bàn.');
    }

    /**
     * Owner only: cancel an order that already took money and give all of it back, in one step. Everything happens
     * together or not at all, so the drawer, the stock and the table always agree.
     */
    public function cancelAndRefund(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('orders.refund');
        $data = $request->validate([
            'method' => 'required|in:cash,transfer',
            'amount' => 'required|integer|min:1|max:1000000000',
            'reason' => 'required|string|max:255',
            'request_key' => 'required|uuid',
        ]);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            if (DB::table('refunds')->where('request_key', $data['request_key'])->where('order_id', $id)->exists()) {
                return;
            }
            abort_unless($order->status === 'open', 409, $order->status === 'cancelled' ? 'Đơn đã hủy.' : 'Đơn đã hoàn tất.');
            abort_if($order->channel === 'delivery', 409, 'Đơn giao hàng cần xử lý trả hàng và hoàn tiền ở màn Giao hàng.');
            $received = OrderLedger::summary($order)['net_paid'];
            abort_unless($received === (int) $data['amount'], 409, 'Số tiền đã thu vừa thay đổi. Hãy tải lại trang và kiểm tra trước khi hoàn.');
            $shift = $data['method'] === 'cash' ? CashDrawer::requireOpen() : CashDrawer::current(true);
            // The order never counted as a sale, so giving its money back lowers no revenue and takes back no points.
            $refundId = DB::table('refunds')->insertGetId([
                'order_id' => $id, 'cash_shift_id' => $shift?->id, 'user_id' => Auth::id(), 'method' => $data['method'],
                'amount' => $received, 'revenue_adjustment' => 0, 'reason' => $data['reason'],
                'request_key' => $data['request_key'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('order.refunded', 'order', $id, ['refund_id' => $refundId, 'method' => $data['method'], 'amount' => $received, 'revenue_adjustment' => 0, 'reason' => $data['reason']]);
            $this->closeAsCancelled($order, $data['reason']);
        }, 3);

        return redirect()->route('staff.orders')->with('success', 'Đã hủy đơn và ghi nhận hoàn '.number_format((int) $data['amount'], 0, ',', '.').' ₫ '.($data['method'] === 'cash' ? 'tiền mặt. Hãy lấy tiền trong két trả khách.' : 'chuyển khoản. Hãy chuyển tiền lại cho khách.'));
    }

    /**
     * Cancel every dish, waiting batch and pending payment of an open order and free its table. Call inside a
     * transaction after locking the order row, once no money is left on it.
     */
    private function closeAsCancelled(object $order, string $reason): void
    {
        $batches = DB::table('order_batches')->where('order_id', $order->id)->get();
        $items = DB::table('order_items')->whereIn('order_batch_id', $batches->where('status', 'confirmed')->pluck('id'))->where('status', '!=', 'cancelled')->get();
        abort_if(Auth::user()->role !== 'owner' && $items->contains('status', 'served'), 409, 'Món đã giao cần chủ quán xử lý.');
        foreach ($items as $item) {
            if (! Stock::releaseForItem($item->id) && $item->status !== 'pending') {
                InventoryService::classifyCancelledAfterPrep($item->id, $reason);
            }
            DB::table('order_items')->where('id', $item->id)->update([
                'status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_by' => Auth::id(), 'cancelled_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('order_batches')->where('order_id', $order->id)->where('status', 'pending')->update([
            'status' => 'rejected', 'rejection_reason' => $reason, 'updated_at' => now(),
        ]);
        DB::table('payments')->where('order_id', $order->id)->where('status', 'pending')->update(['status' => 'cancelled', 'failure_reason' => $reason, 'updated_at' => now()]);
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
        if ($order->table_session_id) {
            DB::table('table_sessions')->where('id', $order->table_session_id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            OrderLedger::closeGuestRequests($order->table_session_id);
            TableGroup::release($order->table_session_id);
        }
        $this->audit('order.cancelled', 'order', $order->id, ['reason' => $reason]);
    }

    public function index(Request $request): View
    {
        $this->role(['owner', 'manager', 'cashier']);
        $filters = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'channel' => 'nullable|in:dine_in,takeaway,delivery',
            'status' => 'nullable|in:open,completed,cancelled',
            'q' => 'nullable|string|max:100',
            'source' => 'nullable|in:pos,qr,web',
        ]);
        $date = $filters['date'] ?? now()->toDateString();
        $orders = DB::table('orders as o')->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            // A finished order belongs to the day it was completed, as in the revenue figures; any other order to the day it was opened.
            ->where(fn ($day) => $day->whereDate('o.completed_at', $date)->orWhere(fn ($unfinished) => $unfinished->whereNull('o.completed_at')->whereDate('o.created_at', $date)))
            ->when($filters['channel'] ?? null, fn ($query, $channel) => $query->where('o.channel', $channel))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('o.status', $status))
            ->when($filters['source'] ?? null, fn ($query, $source) => $query->whereExists(fn ($batch) => $batch->selectRaw('1')->from('order_batches')->whereColumn('order_batches.order_id', 'o.id')->where('order_batches.source', $source)))
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(fn ($search) => $search->where('o.id', ltrim($term, '#'))->orWhere('t.name', 'like', '%'.$term.'%')->orWhere('o.contact_name', 'like', '%'.$term.'%')))
            ->select('o.*', 't.name as table_name')->orderByDesc('o.id')->get();
        $itemsByOrder = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIn('b.order_id', $orders->pluck('id'))->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')->get(['b.order_id', 'i.product_id', 'i.quantity', 'i.name_snapshot', 'i.size_name_snapshot'])->groupBy('order_id');
        foreach ($orders as $order) {
            $order->place = OrderLedger::label($order, $order->table_name);
            $order->summary = OrderLedger::summary($order);
            $order->workflow = OrderLedger::workflow($order);
            $order->items = $itemsByOrder[$order->id] ?? collect();
        }
        $realOrders = $orders->where('is_demo', false);
        $totals = [
            'count' => $realOrders->where('status', '!=', 'cancelled')->count(),
            'open' => $realOrders->where('status', 'open')->count(),
            'collected' => $realOrders->sum(fn ($order) => $order->summary['net_paid']),
            'cups' => $realOrders->sum(fn ($order) => $order->items->sum('quantity')),
        ];

        return view('staff.orders', compact('orders', 'filters', 'date', 'totals'));
    }

    public function show(int $id): View|RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $order = DB::table('orders')->find($id);
        abort_unless($order, 404);
        $table = null;
        if ($order->table_session_id) {
            $session = DB::table('table_sessions')->find($order->table_session_id);
            $table = DB::table('cafe_tables')->find($session->cafe_table_id);
            if ($order->status === 'open' && ! $session->closed_at) {
                return redirect()->route('staff.table', $table->id);
            }
        }
        $order->place = OrderLedger::label($order, $table?->name);
        $context = OrderLedger::context($order);
        $shift = CashDrawer::current();

        return view('staff.order-detail', compact('order', 'table', 'context', 'shift'));
    }

    public function takeawayPage(): View
    {
        $this->role(['owner', 'manager', 'cashier']);

        return view('staff.order', [
            'table' => null, 'catalog' => OrderItems::catalog(false), 'combos' => ComboLines::catalog(ComboLines::TAKEAWAY), 'formAction' => route('staff.takeaway'),
            'backUrl' => route('staff.dashboard'), 'heading' => 'Đơn mang đi mới', 'cartKey' => 'takeaway',
        ]);
    }

    public function storeTakeaway(Request $request): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(OrderItems::rules());
        $orderId = DB::transaction(function () use ($data) {
            $existing = DB::table('order_batches')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                return $existing->order_id;
            }
            $today = now()->toDateString();
            $pickupNumber = (int) DB::table('orders')->where('pickup_date', $today)->lockForUpdate()->max('pickup_number') + 1;
            $orderId = DB::table('orders')->insertGetId([
                'table_session_id' => null, 'channel' => 'takeaway', 'pickup_date' => $today, 'pickup_number' => $pickupNumber,
                'is_demo' => false, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $batchId = DB::table('order_batches')->insertGetId([
                'order_id' => $orderId, 'request_key' => $data['request_key'], 'receipt_token' => Str::random(48),
                'status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            OrderItems::insert($batchId, $data['items'], false, ComboLines::TAKEAWAY);
            Stock::reserveForBatch($batchId);
            $this->audit('order.takeaway_created', 'order', $orderId, ['pickup_number' => $pickupNumber]);
            ReceiptPrinter::queueTicket($batchId);

            return $orderId;
        }, 3);
        $pickupNumber = DB::table('orders')->where('id', $orderId)->value('pickup_number');
        DB::table('pos_drafts')->where('user_id', Auth::id())->where('request_key', $data['request_key'])->delete();

        return redirect()->route('staff.orders.show', $orderId)->with('success', 'Đã tạo đơn mang đi số '.$pickupNumber.' và chuyển đến pha chế.');
    }

    public function pay(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $this->permission('orders.pay');
        $data = $request->validate([
            'method' => 'required|in:cash,transfer',
            'amount' => 'required|integer|min:1|max:1000000000',
            'tendered' => 'nullable|integer|min:0|max:1000000000',
            'reference' => 'nullable|string|max:80',
            'request_key' => 'required|uuid',
            'transfer_verified' => 'accepted_if:method,transfer',
            'voucher_code' => 'nullable|string|max:40',
        ], ['transfer_verified.accepted_if' => 'Hãy đối chiếu tiền chuyển khoản thực nhận rồi tích xác nhận.']);
        $result = DB::transaction(function () use ($id, $data, $request) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            $existing = DB::table('payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->order_id === $id && $existing->amount === (int) $data['amount'] && $existing->method === $data['method'], 409);

                if ($existing->status === 'succeeded') {
                    return ['order' => $order, 'completed' => $order->status === 'completed'];
                }
                abort_unless($existing->status === 'pending', 409, 'Giao dịch đã kết thúc. Hãy tạo yêu cầu mới.');
            }
            abort_unless($order->status === 'open', 409, 'Đơn đã đóng, không thể thu thêm.');
            if ($order->channel === 'delivery') {
                $delivery = DB::table('deliveries')->where('order_id', $id)->first();
                if ($delivery && $delivery->cod_received > 0 && ! $delivery->reconciled_at) {
                    abort_unless($request->attributes->get('delivery.reconcile_id') === $delivery->id, 409, 'COD đã thu bởi người giao. Hãy đối soát tiền bàn giao tại màn Giao hàng.');
                }
            }
            abort_if(DB::table('order_batches')->where('order_id', $id)->where('status', 'pending')->exists(), 409, 'Còn lượt gọi chờ xác nhận. Hãy xác nhận hoặc từ chối trước khi thu tiền.');
            $shift = CashDrawer::requireOpen();
            if (filled($data['voucher_code'] ?? null)) {
                Voucher::applyToOrder($id, (string) $data['voucher_code']);
                $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            }
            $summary = OrderLedger::summary($order);
            $amount = (int) $data['amount'];
            abort_if($summary['outstanding'] === 0, 409, 'Đơn không còn tiền cần thu.');
            abort_if($amount > $summary['outstanding'], 422, 'Số tiền vượt số còn phải thu ('.number_format($summary['outstanding'], 0, ',', '.').' ₫).');
            $tendered = null;
            $change = null;
            if ($data['method'] === 'cash') {
                $tendered = (int) ($data['tendered'] ?? $amount);
                abort_if($tendered < $amount, 422, 'Tiền khách đưa ít hơn số tiền thu.');
                $change = $tendered - $amount;
            }
            if ($data['method'] === 'transfer' && filled($data['reference'] ?? null)) {
                abort_if(DB::table('payments')->where('bank_transaction_id', $data['reference'])
                    ->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))->exists(), 409, 'Mã giao dịch ngân hàng đã được ghi nhận.');
            }
            $paymentValues = [
                'order_id' => $id, 'user_id' => Auth::id(), 'cash_shift_id' => $shift->id, 'method' => $data['method'],
                'amount' => $amount, 'tendered' => $tendered, 'change_given' => $change,
                'reference' => $data['method'] === 'transfer' ? ($data['reference'] ?? null) : null,
                'request_key' => $data['request_key'], 'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now(),
                'bank_transaction_id' => $data['method'] === 'transfer' ? ($data['reference'] ?? null) : null,
            ];
            if ($existing) {
                unset($paymentValues['created_at']);
                DB::table('payments')->where('id', $existing->id)->update($paymentValues);
                $paymentId = (int) $existing->id;
            } else {
                $paymentId = (int) DB::table('payments')->insertGetId($paymentValues);
            }
            $this->audit('order.paid', 'order', $id, ['method' => $data['method'], 'amount' => $amount, 'tendered' => $tendered, 'change' => $change]);
            $completed = OrderLedger::tryComplete($id);
            ReceiptPrinter::queueAfterPayment($paymentId);

            return ['order' => $order, 'completed' => $completed, 'change' => $change];
        }, 3);

        $order = $result['order'];
        $changeText = ! empty($result['change']) ? ' Tiền thối khách: '.number_format($result['change'], 0, ',', '.').' ₫.' : '';
        if ($result['completed']) {
            $message = match ($order->channel) {
                'delivery' => 'Đã đối soát tiền và hoàn tất đơn giao hàng.',
                'takeaway' => 'Đã thanh toán và hoàn tất đơn mang đi.',
                default => 'Đã thanh toán và đóng bàn.',
            };

            return redirect()->route('staff.dashboard')->with('success', $message.$changeText);
        }
        $outstanding = OrderLedger::summary(DB::table('orders')->find($id))['outstanding'];
        $message = $outstanding > 0
            ? 'Đã ghi nhận thanh toán. Còn phải thu '.number_format($outstanding, 0, ',', '.').' ₫.'
            : 'Đã thu đủ tiền. Đơn sẽ hoàn tất khi giao hết món.';

        return back()->with('success', $message.$changeText);
    }

    /**
     * VietQR code for the guest to scan: the shop account, the amount the cashier is collecting and the order number as the transfer note.
     */
    public function transferQr(Request $request, int $id): Response
    {
        $this->role(['owner', 'manager', 'cashier']);
        abort_unless(VietQr::isConfigured(), 404, 'Chưa cấu hình tài khoản ngân hàng.');
        $order = DB::table('orders')->find($id);
        abort_unless($order && $order->status === 'open', 404);
        $outstanding = OrderLedger::summary($order)['outstanding'];
        abort_if($outstanding === 0, 409, 'Đơn không còn tiền cần thu.');
        $amount = min($outstanding, max(1, (int) $request->query('amount', $outstanding)));
        $svg = (new SvgWriter)->write(new QrCode(data: VietQr::payload($amount, VietQr::note($order)), size: 300, margin: 10))->getString();

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, max-age=300']);
    }

    public function discount(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $this->permission('orders.discount');
        $data = $request->validate([
            'type' => 'required|in:amount,percent',
            'value' => 'required|integer|min:0|max:1000000000',
            'reason' => 'required_unless:value,0|nullable|string|max:255',
        ], ['reason.required_unless' => 'Hãy nhập lý do giảm giá.']);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless($order->status === 'open', 409, 'Đơn đã đóng, không thể đổi giảm giá.');
            abort_if($order->voucher_id !== null, 409, 'Đơn đang dùng voucher '.$order->voucher_code.'. Hãy gỡ mã trước khi giảm giá tay.');
            $summary = OrderLedger::summary($order);
            $value = (int) $data['value'];
            abort_if($data['type'] === 'percent' && $value > 100, 422, 'Phần trăm giảm giá tối đa 100%.');
            $discount = $data['type'] === 'percent' ? intdiv($summary['subtotal'] * $value, 100) : $value;
            abort_if($discount > $summary['subtotal'], 422, 'Giảm giá không được lớn hơn tổng tiền món.');
            if (Auth::user()->role !== 'owner') {
                $limit = ShopSettings::int('cashier_discount_limit');
                abort_if($discount * 100 > $summary['subtotal'] * $limit, 409, 'Vượt mức giảm giá thu ngân được phép ('.$limit.'%). Hãy nhờ chủ quán thực hiện.');
            }
            abort_if($summary['net_paid'] > $summary['subtotal'] - $discount, 409, 'Khách đã trả nhiều hơn số tiền sau giảm giá. Hãy hoàn tiền phần chênh lệch thay vì giảm giá.');
            DB::table('orders')->where('id', $id)->update([
                'discount_amount' => $discount, 'discount_reason' => $discount > 0 ? $data['reason'] : null,
                'discount_by' => $discount > 0 ? Auth::id() : null, 'updated_at' => now(),
            ]);
            $this->audit('order.discounted', 'order', $id, [
                'from' => (int) $order->discount_amount, 'to' => $discount, 'type' => $data['type'], 'value' => $value, 'reason' => $data['reason'] ?? null,
            ]);
            OrderLedger::tryComplete($id);
        }, 3);

        return back()->with('success', 'Đã cập nhật giảm giá.');
    }

    public function refund(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $this->permission('orders.refund');
        $data = $request->validate([
            'method' => 'required|in:cash,transfer',
            'amount' => 'required|integer|min:1|max:1000000000',
            'reason' => 'required|string|max:255',
            'request_key' => 'required|uuid',
        ]);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            $existing = DB::table('refunds')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->order_id === $id && $existing->amount === (int) $data['amount'] && $existing->method === $data['method'], 409);

                return;
            }
            abort_if($order->status === 'cancelled', 409, 'Đơn đã hủy.');
            $summary = OrderLedger::summary($order);
            $refundable = $order->status === 'open' ? $summary['credit'] : $summary['net_paid'];
            abort_if($refundable <= 0, 409, $order->status === 'open'
                ? 'Đơn đang mở chỉ được hoàn phần khách trả dư (ví dụ sau khi hủy món đã thanh toán).'
                : 'Đơn không còn tiền để hoàn.');
            abort_if((int) $data['amount'] > $refundable, 422, 'Số tiền hoàn tối đa là '.number_format($refundable, 0, ',', '.').' ₫.');
            $shift = $data['method'] === 'cash' ? CashDrawer::requireOpen() : CashDrawer::current(true);
            // Giving back money paid beyond what is owed is not a sale adjustment; only the rest lowers revenue.
            $revenueAdjustment = max(0, (int) $data['amount'] - $summary['credit']);
            $refundId = DB::table('refunds')->insertGetId([
                'order_id' => $id, 'cash_shift_id' => $shift?->id, 'user_id' => Auth::id(), 'method' => $data['method'],
                'amount' => $data['amount'], 'revenue_adjustment' => $revenueAdjustment, 'reason' => $data['reason'],
                'request_key' => $data['request_key'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ((int) ($order->customer_id ?? 0) > 0) {
                Loyalty::reverseForRefund($refundId, (int) $order->customer_id, $revenueAdjustment);
            }
            $this->audit('order.refunded', 'order', $id, ['refund_id' => $refundId, 'method' => $data['method'], 'amount' => (int) $data['amount'], 'revenue_adjustment' => $revenueAdjustment, 'reason' => $data['reason']]);
        }, 3);

        return back()->with('success', 'Đã ghi nhận hoàn tiền '.number_format((int) $data['amount'], 0, ',', '.').' ₫.');
    }
}
