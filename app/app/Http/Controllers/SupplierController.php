<?php

namespace App\Http\Controllers;

use App\Support\CashDrawer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public static function balance(int $supplier): int
    {
        $value = DB::table('stock_document_lines as l')->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->where('d.supplier_id', $supplier)->where('d.status', 'posted')
            ->selectRaw("COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN l.total_cost WHEN d.kind = 'return' THEN -l.total_cost ELSE 0 END),0) as total")->value('total');
        $paid = DB::table('supplier_payments')->where('supplier_id', $supplier)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE -amount END),0) as total")->value('total');

        return (int) $value - (int) $paid;
    }

    public function index(): View
    {
        $this->role(['owner']);
        $suppliers = DB::table('suppliers')->orderBy('name')->get();
        foreach ($suppliers as $supplier) {
            $supplier->balance = self::balance($supplier->id);
        }

        return view('admin.suppliers', [
            'suppliers' => $suppliers, 'ingredients' => DB::table('ingredients')->orderBy('name')->get(),
            'quotes' => DB::table('supplier_quotes as q')->join('ingredients as i', 'i.id', '=', 'q.ingredient_id')->join('suppliers as s', 's.id', '=', 'q.supplier_id')
                ->select('q.*', 'i.name as ingredient_name', 'i.unit', 's.name as supplier_name')->orderByDesc('q.id')->limit(100)->get(),
            'payments' => DB::table('supplier_payments as p')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->select('p.*', 's.name as supplier_name')->orderByDesc('p.id')->limit(50)->get(),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('suppliers')->ignore($id)],
            'name' => 'required|string|max:120', 'phone' => 'nullable|string|max:25', 'email' => 'nullable|email|max:160',
            'address' => 'nullable|string|max:255', 'tax_code' => 'nullable|string|max:30', 'note' => 'nullable|string|max:2000',
            'active' => 'required|boolean',
        ]);
        if ($id) {
            abort_unless(DB::table('suppliers')->where('id', $id)->exists(), 404);
            DB::table('suppliers')->where('id', $id)->update($data + ['updated_at' => now()]);
        } else {
            $id = DB::table('suppliers')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        }
        $this->audit('supplier.saved', 'supplier', $id);

        return back()->with('success', 'Đã lưu nhà cung cấp.');
    }

    public function quote(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id', 'ingredient_id' => 'required|integer|exists:ingredients,id',
            'quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3', 'total_cost' => 'required|integer|min:0|max:1000000000',
        ]);
        DB::table('supplier_quotes')->insert([
            'supplier_id' => $data['supplier_id'], 'ingredient_id' => $data['ingredient_id'],
            'quantity_milli' => (int) bcmul((string) $data['quantity'], '1000', 0), 'total_cost' => $data['total_cost'],
            'user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('supplier.quote_added', 'supplier', $data['supplier_id']);

        return back()->with('success', 'Đã lưu báo giá mới và giữ lịch sử giá cũ.');
    }

    public function payment(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id', 'amount' => 'required|integer|min:1|max:1000000000',
            'method' => 'required|in:cash,transfer', 'direction' => 'required|in:in,out',
            'reference' => 'required|string|max:100', 'request_key' => 'required|uuid',
        ]);
        DB::transaction(function () use ($data) {
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            $existing = DB::table('supplier_payments')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->supplier_id === $supplier->id && $existing->amount === (int) $data['amount'] && $existing->direction === $data['direction'], 409);

                return;
            }
            $balance = self::balance($supplier->id);
            abort_if($data['direction'] === 'out' ? $data['amount'] > max(0, $balance) : $data['amount'] > max(0, -$balance), 409, 'Số tiền vượt công nợ cần thanh toán hoặc số tiền cần nhận lại.');
            $shift = $data['method'] === 'cash' ? CashDrawer::requireOpen() : null;
            if ($shift && $data['direction'] === 'out') {
                abort_if(CashDrawer::summary($shift)['expected'] < $data['amount'], 409, 'Két không đủ tiền.');
            }
            $payment = DB::table('supplier_payments')->insertGetId($data + ['user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            if ($shift) {
                DB::table('cash_movements')->insert([
                    'cash_shift_id' => $shift->id, 'user_id' => auth()->id(), 'type' => $data['direction'],
                    'amount' => $data['amount'], 'reason' => 'NCC '.$supplier->code.' · thanh toán #'.$payment, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit('supplier.payment_recorded', 'supplier', $supplier->id, ['payment_id' => $payment]);
        }, 3);

        return back()->with('success', 'Đã ghi nhận thanh toán thực tế.');
    }
}
