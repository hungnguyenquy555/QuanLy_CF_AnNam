<?php

namespace App\Http\Controllers;

use App\Support\CashDrawer;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ShiftController extends Controller
{
    public function report(int $id): View
    {
        $this->role(['owner', 'manager', 'cashier']);
        $shift = DB::table('cash_shifts')->find($id);
        abort_unless($shift && $shift->status === 'closed', 404);
        $summary = $shift->close_snapshot ? json_decode($shift->close_snapshot, true) : CashDrawer::summary($shift);

        return view('staff.print-shift', compact('shift', 'summary'));
    }

    public function index(): View
    {
        $this->role(['owner', 'manager', 'cashier']);
        $shift = CashDrawer::current();
        $summary = $shift ? CashDrawer::summary($shift) : null;
        $movements = $shift ? DB::table('cash_movements as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.cash_shift_id', $shift->id)->select('m.*', 'u.name as user_name')->orderByDesc('m.id')->get() : collect();
        $openedBy = $shift ? DB::table('users')->where('id', $shift->opened_by)->value('name') : null;
        $history = DB::table('cash_shifts as c')->join('users as o', 'o.id', '=', 'c.opened_by')
            ->leftJoin('users as k', 'k.id', '=', 'c.closed_by')->where('c.status', 'closed')
            ->select('c.*', 'o.name as opened_by_name', 'k.name as closed_by_name')->orderByDesc('c.id')->limit(20)->get();

        return view('staff.shift', compact('shift', 'summary', 'movements', 'openedBy', 'history'));
    }

    public function open(Request $request): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(['opening_cash' => 'required|integer|min:0|max:1000000000']);
        try {
            $shiftId = DB::table('cash_shifts')->insertGetId([
                'opened_by' => Auth::id(), 'opened_at' => now(), 'opening_cash' => $data['opening_cash'],
                'status' => 'open', 'open_marker' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            abort(409, 'Đã có ca đang mở. Hãy chốt ca hiện tại trước khi mở ca mới.');
        }
        $this->audit('shift.opened', 'cash_shift', $shiftId, ['opening_cash' => (int) $data['opening_cash']]);

        return redirect()->route('staff.shift')->with('success', 'Đã mở ca với tiền đầu ca '.number_format((int) $data['opening_cash'], 0, ',', '.').' ₫.');
    }

    public function movement(Request $request): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'type' => 'required|in:in,out',
            'amount' => 'required|integer|min:1|max:1000000000',
            'reason' => 'required|string|max:200',
        ]);
        DB::transaction(function () use ($data) {
            $shift = CashDrawer::requireOpen();
            if ($data['type'] === 'out') {
                abort_if((int) $data['amount'] > CashDrawer::summary($shift)['expected'], 409, 'Số tiền chi vượt tiền mặt dự kiến trong két.');
            }
            $movementId = DB::table('cash_movements')->insertGetId([
                'cash_shift_id' => $shift->id, 'user_id' => Auth::id(), 'type' => $data['type'],
                'amount' => $data['amount'], 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('shift.cash_'.$data['type'], 'cash_shift', $shift->id, ['movement_id' => $movementId, 'amount' => (int) $data['amount'], 'reason' => $data['reason']]);
        }, 3);

        return back()->with('success', $data['type'] === 'in' ? 'Đã ghi khoản nộp thêm vào két.' : 'Đã ghi khoản chi từ két.');
    }

    public function close(Request $request): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'counted_cash' => 'required|integer|min:0|max:1000000000',
            'close_note' => 'nullable|string|max:255',
        ]);
        $difference = DB::transaction(function () use ($data) {
            $shift = CashDrawer::requireOpen();
            $summary = CashDrawer::summary($shift);
            $difference = (int) $data['counted_cash'] - $summary['expected'];
            abort_if($difference !== 0 && blank($data['close_note'] ?? null), 422, 'Tiền đếm lệch '.number_format($difference, 0, ',', '.').' ₫ so với dự kiến. Hãy ghi lý do chênh lệch.');
            DB::table('cash_shifts')->where('id', $shift->id)->update([
                'closed_by' => Auth::id(), 'closed_at' => now(), 'expected_cash' => $summary['expected'],
                'counted_cash' => $data['counted_cash'], 'difference' => $difference, 'close_note' => $data['close_note'] ?? null,
                'status' => 'closed', 'open_marker' => null, 'updated_at' => now(), 'close_snapshot' => json_encode($summary),
            ]);
            $this->audit('shift.closed', 'cash_shift', $shift->id, $summary + ['counted' => (int) $data['counted_cash'], 'difference' => $difference]);

            return $difference;
        }, 3);

        $result = $difference === 0 ? 'khớp tiền dự kiến' : ($difference > 0 ? 'thừa ' : 'thiếu ').($difference === 0 ? '' : number_format(abs($difference), 0, ',', '.').' ₫');

        return redirect()->route('staff.shift')->with('success', 'Đã chốt ca: tiền đếm '.$result.'.');
    }
}
