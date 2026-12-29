<?php

namespace App\Http\Controllers;

use App\Support\CashDrawer;
use App\Support\OrderLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentAttemptController extends Controller
{
    public function store(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(['amount' => 'required|integer|min:1|max:1000000000', 'request_key' => 'required|uuid']);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            $existing = DB::table('payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->order_id === $id && $existing->amount === (int) $data['amount'] && $existing->method === 'transfer', 409);

                return;
            }
            abort_unless($order->status === 'open', 409);
            $summary = OrderLedger::summary($order);
            abort_if((int) $data['amount'] > $summary['outstanding'], 422, 'Số tiền vượt số dư còn phải thu.');
            $shift = CashDrawer::requireOpen();
            DB::table('payments')->insert([
                'order_id' => $id, 'user_id' => auth()->id(), 'cash_shift_id' => $shift->id,
                'method' => 'transfer', 'amount' => $data['amount'], 'request_key' => $data['request_key'],
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('payment.pending', 'order', $id, ['amount' => $data['amount']]);
        }, 3);

        return back()->with('success', 'Đã tạo giao dịch chờ đối chiếu tiền thực nhận.');
    }

    public function resolve(Request $request, int $id, int $payment): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'status' => 'required|in:succeeded,failed,cancelled',
            'reason' => 'required_unless:status,succeeded|nullable|string|max:255',
            'reference' => 'required_if:status,succeeded|nullable|string|max:80',
            'transfer_verified' => 'accepted_if:status,succeeded',
        ]);

        return DB::transaction(function () use ($request, $id, $payment, $data) {
            abort_unless(DB::table('orders')->where('id', $id)->lockForUpdate()->first(), 404);
            $attempt = DB::table('payments')->where('order_id', $id)->where('id', $payment)->lockForUpdate()->first();
            abort_unless($attempt && $attempt->method === 'transfer', 404);
            if ($attempt->status !== 'pending') {
                abort_unless($attempt->status === $data['status'], 409, 'Giao dịch đã được xử lý.');

                return back()->with('success', 'Giao dịch đã được xử lý trước đó.');
            }
            if ($data['status'] === 'succeeded') {
                abort_if(DB::table('payments')->where('bank_transaction_id', $data['reference'])->exists(), 409, 'Mã giao dịch ngân hàng đã được ghi nhận.');
                $request->merge(['method' => 'transfer', 'amount' => $attempt->amount, 'request_key' => $attempt->request_key]);
                DB::table('payments')->where('id', $payment)->update(['bank_transaction_id' => $data['reference']]);

                return app(OrderController::class)->pay($request, $id);
            }
            DB::table('payments')->where('id', $payment)->update([
                'status' => $data['status'], 'failure_reason' => $data['reason'], 'updated_at' => now(),
            ]);
            $this->audit('payment.'.$data['status'], 'order', $id, ['payment_id' => $payment, 'reason' => $data['reason']]);

            return back()->with('success', 'Đã cập nhật trạng thái giao dịch.');
        }, 3);
    }
}
