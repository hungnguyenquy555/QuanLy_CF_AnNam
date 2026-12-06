<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PurchasingController extends Controller
{
    public function index(): View
    {
        $this->role(['owner']);
        $orders = DB::table('purchase_orders as p')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->select('p.*', 's.name as supplier_name')->orderByDesc('p.id')->limit(60)->get();
        $lines = DB::table('purchase_order_lines as l')->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')->select('l.*', 'i.name as ingredient_name', 'i.unit')->whereIn('purchase_order_id', $orders->pluck('id'))->get();
        foreach ($lines as $line) {
            $line->received = WarehouseController::received($line->id);
        }

        return view('admin.purchasing', [
            'orders' => $orders, 'lines' => $lines->groupBy('purchase_order_id'),
            'suppliers' => DB::table('suppliers')->where('active', true)->get(),
            'ingredients' => DB::table('ingredients')->orderBy('name')->get(),
            'warehouses' => DB::table('warehouses')->where('active', true)->get(),
            'lowStock' => DB::table('ingredients')->whereRaw('stock_milli - reserved_milli <= low_stock_milli')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id', 'request_key' => 'required|uuid',
            'due_on' => 'nullable|date_format:Y-m-d', 'note' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1|max:30', 'lines.*.ingredient_id' => 'required|integer|exists:ingredients,id',
            'lines.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3', 'lines.*.total_cost' => 'required|integer|min:0|max:1000000000',
        ]);
        DB::transaction(function () use ($data) {
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            abort_unless($supplier->active, 409, 'Nhà cung cấp đã ngừng hợp tác.');
            if (DB::table('purchase_orders')->where('request_key', $data['request_key'])->exists()) {
                return;
            }
            $order = DB::table('purchase_orders')->insertGetId([
                'supplier_id' => $supplier->id, 'user_id' => auth()->id(), 'request_key' => $data['request_key'],
                'due_on' => $data['due_on'] ?? null, 'note' => $data['note'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($data['lines'] as $line) {
                DB::table('purchase_order_lines')->insert([
                    'purchase_order_id' => $order, 'ingredient_id' => $line['ingredient_id'],
                    'quantity_milli' => (int) bcmul((string) $line['quantity'], '1000', 0),
                    'total_cost' => $line['total_cost'], 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit('purchase.created', 'purchase_order', $order);
        }, 3);

        return back()->with('success', 'Đã tạo đơn mua nháp. Đơn mua chưa làm tăng tồn.');
    }

    public function approve(int $id): RedirectResponse
    {
        $this->role(['owner']);
        DB::transaction(function () use ($id) {
            $order = DB::table('purchase_orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless(in_array($order->status, ['draft', 'approved'], true), 409);
            abort_unless(DB::table('suppliers')->where('id', $order->supplier_id)->where('active', true)->exists(), 409);
            DB::table('purchase_orders')->where('id', $id)->update(['status' => 'approved', 'updated_at' => now()]);
            $this->audit('purchase.approved', 'purchase_order', $id);
        }, 3);

        return back()->with('success', 'Đã duyệt đơn mua. Có thể lập phiếu nhận từng phần.');
    }
}
