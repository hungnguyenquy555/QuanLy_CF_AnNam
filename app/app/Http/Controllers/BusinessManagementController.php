<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Support\Finance;

class BusinessManagementController extends Controller
{
    public function index(): View
    {
        $this->role(['owner']);

        $today = now()->toDateString();
        $combos = DB::table('combo_deals as c')
            ->leftJoin('combo_items as i', 'i.combo_id', '=', 'c.id')
            ->select('c.*', DB::raw('count(i.id) as item_count'))
            ->groupBy('c.id', 'c.name', 'c.price', 'c.description', 'c.active', 'c.created_at', 'c.updated_at')
            ->orderBy('c.name')->get();
        $products = DB::table('products')->where('available', true)->orderBy('name')->get(['id', 'name', 'price']);
        $users = DB::table('users')->where('active', true)->orderBy('name')->get(['id', 'name', 'role']);
        $attendance = DB::table('attendance_records as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.work_date', $today)->select('a.*', 'u.name as user_name')->orderBy('u.name')->get();
        $expenses = DB::table('business_expenses')->orderByDesc('occurred_at')->limit(20)->get();
        $transfers = DB::table('fund_transfers')->orderByDesc('occurred_at')->limit(20)->get();
        $assets = DB::table('business_assets')->orderBy('name')->get();
        $debts = DB::table('business_debts')->orderByRaw("case when status = 'open' then 0 else 1 end")->orderBy('due_on')->get();
        $salary = DB::table('salary_payments as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->select('s.*', 'u.name as user_name')->orderByDesc('paid_at')->limit(20)->get();
        $cashFlow = Finance::cashFlow(now()->subDays(29)->startOfDay(), now()->endOfDay());

        return view('admin.business', compact('combos', 'products', 'users', 'attendance', 'expenses', 'transfers', 'assets', 'debts', 'salary', 'cashFlow'));
    }

    public function storeCombo(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'price' => 'required|integer|min:0|max:100000000',
            'description' => 'nullable|string|max:1000',
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
            'quantities' => 'required|array',
        ]);
        $comboId = DB::table('combo_deals')->insertGetId([
            'name' => $data['name'], 'price' => $data['price'], 'description' => $data['description'] ?? null,
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (array_unique($data['product_ids']) as $productId) {
            $quantity = max(1, min(99, (int) ($data['quantities'][$productId] ?? 1)));
            DB::table('combo_items')->insert([
                'combo_id' => $comboId, 'product_id' => $productId, 'quantity' => $quantity,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->audit('combo.created', 'combo', $comboId, ['name' => $data['name'], 'price' => $data['price']]);

        return back()->with('success', 'Đã tạo combo và thành phần.');
    }

    public function toggleCombo(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $combo = DB::table('combo_deals')->find($id);
        abort_unless($combo, 404);
        DB::table('combo_deals')->where('id', $id)->update(['active' => ! $combo->active, 'updated_at' => now()]);
        $this->audit('combo.toggled', 'combo', $id, ['active' => ! $combo->active]);

        return back()->with('success', 'Đã cập nhật trạng thái combo.');
    }

    public function attendance(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'work_date' => 'required|date',
            'action' => 'required|in:in,out,absent',
            'note' => 'nullable|string|max:255',
        ]);
        $record = DB::table('attendance_records')->where('user_id', $data['user_id'])->where('work_date', $data['work_date'])->first();
        if ($data['action'] === 'absent') {
            $values = ['status' => 'absent', 'check_in_at' => null, 'check_out_at' => null, 'minutes' => 0];
        } elseif ($data['action'] === 'in') {
            $values = ['status' => 'present', 'check_in_at' => now(), 'check_out_at' => null, 'minutes' => 0];
        } else {
            abort_unless($record && $record->check_in_at, 422, 'Nhân viên chưa có giờ vào cho ngày này.');
            $minutes = max(0, (int) now()->diffInMinutes(\Illuminate\Support\Carbon::parse($record->check_in_at)));
            $values = ['status' => 'present', 'check_out_at' => now(), 'minutes' => $minutes];
        }
        $values += ['note' => $data['note'] ?? null, 'created_by' => Auth::id(), 'updated_at' => now()];
        if ($record) {
            DB::table('attendance_records')->where('id', $record->id)->update($values);
        } else {
            DB::table('attendance_records')->insert($values + [
                'user_id' => $data['user_id'], 'work_date' => $data['work_date'], 'created_at' => now(),
            ]);
        }

        return back()->with('success', 'Đã cập nhật chấm công.');
    }

    public function salary(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'amount' => 'required|integer|min:0|max:1000000000',
            'method' => 'required|in:cash,transfer',
            'paid_at' => 'required|date',
            'note' => 'nullable|string|max:255',
        ]);
        $id = DB::table('salary_payments')->insertGetId($data + [
            'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Finance::postVoucher('out', 'salary', (int) $data['amount'], $data['method'] === 'cash' ? 'cash' : 'bank',
            'Lương nhân viên kỳ '.$data['period'], 'salary:'.$id, Auth::id());
        $this->audit('salary.paid', 'salary_payment', $id, ['user_id' => $data['user_id'], 'amount' => $data['amount']]);

        return back()->with('success', 'Đã ghi khoản chi lương.');
    }

    public function expense(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'occurred_at' => 'required|date',
            'category' => 'required|string|max:60',
            'amount' => 'required|integer|min:1|max:1000000000',
            'description' => 'required|string|max:255',
            'payment_method' => 'required|in:cash,transfer',
        ]);
        $id = DB::table('business_expenses')->insertGetId($data + ['created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
        Finance::postVoucher('out', 'other_expense', (int) $data['amount'], $data['payment_method'] === 'cash' ? 'cash' : 'bank',
            $data['description'], 'expense:'.$id, Auth::id());
        $this->audit('expense.created', 'business_expense', $id, $data);

        return back()->with('success', 'Đã ghi chi phí hoạt động.');
    }

    public function transfer(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'occurred_at' => 'required|date',
            'kind' => 'required|in:deposit,withdraw,transfer',
            'amount' => 'required|integer|min:1|max:1000000000',
            'from_account' => 'required|string|max:80',
            'to_account' => 'required|string|max:80',
            'note' => 'nullable|string|max:255',
        ]);
        $id = DB::table('fund_transfers')->insertGetId($data + ['created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
        if ($data['kind'] === 'deposit') {
            Finance::postVoucher('in', 'capital_in', (int) $data['amount'], 'cash', 'Nộp quỹ: '.$data['note'], 'fund:'.$id, Auth::id());
        } elseif ($data['kind'] === 'withdraw') {
            Finance::postVoucher('out', 'capital_out', (int) $data['amount'], 'cash', 'Rút quỹ: '.$data['note'], 'fund:'.$id, Auth::id());
        }
        $this->audit('fund.transfer', 'fund_transfer', $id, $data);

        return back()->with('success', 'Đã ghi chuyển/nộp/rút quỹ.');
    }

    public function asset(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'category' => 'required|string|max:60',
            'acquired_on' => 'required|date',
            'quantity' => 'required|integer|min:1|max:100000',
            'cost' => 'required|integer|min:0|max:100000000000',
            'residual_value' => 'required|integer|min:0|max:100000000000',
            'status' => 'required|in:in_use,stored,disposed',
            'note' => 'nullable|string|max:255',
        ]);
        $id = DB::table('business_assets')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        $this->audit('asset.created', 'business_asset', $id, $data);

        return back()->with('success', 'Đã thêm tài sản.');
    }

    public function debt(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'party_name' => 'required|string|max:120',
            'kind' => 'required|in:receivable,payable',
            'amount' => 'required|integer|min:1|max:100000000000',
            'paid_amount' => 'nullable|integer|min:0|max:100000000000',
            'due_on' => 'nullable|date',
            'status' => 'required|in:open,closed',
            'note' => 'nullable|string|max:255',
        ]);
        $paid = (int) ($data['paid_amount'] ?? 0);
        abort_if($paid > (int) $data['amount'], 422, 'Số đã thanh toán không được lớn hơn tổng công nợ.');
        $data['paid_amount'] = $paid;
        $id = DB::table('business_debts')->insertGetId($data + ['created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit('debt.created', 'business_debt', $id, $data);

        return back()->with('success', 'Đã ghi công nợ.');
    }
}
