<?php

namespace App\Http\Controllers;

use App\Support\Stock;
use App\Support\StockLots;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class WarehouseController extends Controller
{
    public function index(): View
    {
        $this->role(['owner']);

        return view('admin.warehouse', [
            'warehouses' => DB::table('warehouses')->get(),
            'ingredients' => DB::table('ingredients')->orderBy('name')->get(),
            'documents' => DB::table('stock_documents as d')->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')->select('d.*', 'w.name as warehouse_name')->orderByDesc('d.id')->limit(60)->get(),
            'documentLines' => DB::table('stock_document_lines as l')->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')->select('l.*', 'i.name as ingredient_name', 'i.unit')->get()->groupBy('stock_document_id'),
            'lots' => DB::table('stock_lots as l')->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')->where('l.quantity_milli', '>', 0)->select('l.*', 'w.name as warehouse_name', 'i.name as ingredient_name', 'i.unit')->orderByRaw('l.expires_on is null')->orderBy('l.expires_on')->get(),
        ]);
    }

    public function createWarehouse(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['name' => 'required|string|max:100|unique:warehouses,name']);
        $id = DB::table('warehouses')->insertGetId($data + ['active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit('warehouse.created', 'warehouse', $id);

        return back()->with('success', 'Đã thêm kho.');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'kind' => 'required|in:receipt,issue,waste,transfer,return',
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'target_warehouse_id' => 'required_if:kind,transfer|nullable|integer|different:warehouse_id|exists:warehouses,id',
            'purchase_order_id' => 'nullable|integer|exists:purchase_orders,id',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'request_key' => 'required|uuid', 'reason' => 'required|string|max:200',
            'lines' => 'required|array|min:1|max:30',
            'lines.*.ingredient_id' => 'required|integer|exists:ingredients,id',
            'lines.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'lines.*.total_cost' => 'required_if:kind,receipt|nullable|integer|min:0|max:1000000000',
            'lines.*.purchase_order_line_id' => 'nullable|integer|exists:purchase_order_lines,id',
            'lines.*.stock_lot_id' => 'nullable|integer|exists:stock_lots,id',
            'lines.*.lot_code' => 'nullable|string|max:80',
            'lines.*.expires_on' => 'nullable|date_format:Y-m-d',
        ]);
        $id = DB::transaction(function () use ($data) {
            $existing = DB::table('stock_documents')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->user_id === auth()->id(), 409);

                return $existing->id;
            }
            $id = DB::table('stock_documents')->insertGetId([
                'kind' => $data['kind'], 'warehouse_id' => $data['warehouse_id'], 'target_warehouse_id' => $data['target_warehouse_id'] ?? null,
                'purchase_order_id' => $data['purchase_order_id'] ?? null, 'supplier_id' => $data['supplier_id'] ?? null,
                'user_id' => auth()->id(), 'request_key' => $data['request_key'], 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($data['lines'] as $line) {
                DB::table('stock_document_lines')->insert([
                    'stock_document_id' => $id, 'ingredient_id' => $line['ingredient_id'],
                    'quantity_milli' => (int) bcmul((string) $line['quantity'], '1000', 0), 'total_cost' => $line['total_cost'] ?? 0,
                    'purchase_order_line_id' => $line['purchase_order_line_id'] ?? null, 'stock_lot_id' => $line['stock_lot_id'] ?? null,
                    'lot_code' => $line['lot_code'] ?? null, 'expires_on' => $line['expires_on'] ?? null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit('stock.document_created', 'stock_document', $id);

            return $id;
        }, 3);

        return redirect()->route('admin.warehouse')->with('success', 'Đã lưu phiếu nháp #'.$id.'. Kho chưa thay đổi.');
    }

    public function post(int $id): RedirectResponse
    {
        $this->role(['owner']);
        DB::transaction(function () use ($id) {
            $document = DB::table('stock_documents')->where('id', $id)->lockForUpdate()->first();
            abort_unless($document, 404);
            if ($document->status === 'posted') {
                return;
            }
            abort_unless($document->status === 'draft', 409);
            abort_unless(DB::table('warehouses')->where('id', $document->warehouse_id)->where('active', true)->exists(), 409);
            $purchase = $document->purchase_order_id ? DB::table('purchase_orders')->where('id', $document->purchase_order_id)->lockForUpdate()->first() : null;
            if ($purchase) {
                abort_unless($document->kind === 'receipt' && in_array($purchase->status, ['approved', 'partial'], true) && $document->supplier_id === $purchase->supplier_id, 409, 'Đơn mua chưa được duyệt hoặc đã nhận đủ.');
            }
            $receivedInDocument = [];
            $returnedInDocument = [];
            foreach (DB::table('stock_document_lines')->where('stock_document_id', $id)->orderBy('ingredient_id')->orderBy('id')->get() as $line) {
                $ingredient = DB::table('ingredients')->where('id', $line->ingredient_id)->lockForUpdate()->first();
                $quantity = (int) $line->quantity_milli;
                $cost = (int) $line->total_cost;
                $links = ['stock_document_id' => $id, 'stock_document_line_id' => $line->id, 'warehouse_id' => $document->warehouse_id, 'stock_lot_id' => $line->stock_lot_id, 'lot_code' => $line->lot_code, 'expires_on' => $line->expires_on];
                if ($document->kind === 'receipt') {
                    if (! $line->lot_code) {
                        $line->lot_code = 'PN-'.$id.'-'.$line->id;
                        $links['lot_code'] = $line->lot_code;
                        DB::table('stock_document_lines')->where('id', $line->id)->update(['lot_code' => $line->lot_code]);
                    }
                    abort_if($line->expires_on && $line->expires_on < now()->toDateString(), 422, 'Không nhập lô đã hết hạn.');
                    if ($purchase) {
                        $purchaseLine = DB::table('purchase_order_lines')->where('id', $line->purchase_order_line_id)->where('purchase_order_id', $purchase->id)->first();
                        abort_unless($purchaseLine && $purchaseLine->ingredient_id === $line->ingredient_id, 422, 'Dòng nhận hàng không khớp đơn mua.');
                        $before = self::received((int) $purchaseLine->id) + ($receivedInDocument[$purchaseLine->id] ?? 0);
                        abort_if($before + $quantity > $purchaseLine->quantity_milli, 409, 'Số lượng nhận vượt đơn mua.');
                        $cost = intdiv($purchaseLine->total_cost * ($before + $quantity), $purchaseLine->quantity_milli) - intdiv($purchaseLine->total_cost * $before, $purchaseLine->quantity_milli);
                        $receivedInDocument[$purchaseLine->id] = ($receivedInDocument[$purchaseLine->id] ?? 0) + $quantity;
                    }
                    Stock::purchase($ingredient, $quantity, $cost, $document->reason, $links);
                    DB::table('stock_document_lines')->where('id', $line->id)->update([
                        'stock_lot_id' => DB::table('stock_lots')->where('stock_document_id', $id)->where('ingredient_id', $ingredient->id)->orderByDesc('id')->value('id'),
                    ]);
                } elseif ($document->kind === 'transfer') {
                    $cost = (int) bcdiv(bcmul((string) $quantity, (string) $ingredient->avg_cost, 4), '1000', 0);
                    abort_unless($line->stock_lot_id && $document->target_warehouse_id && DB::table('warehouses')->where('id', $document->target_warehouse_id)->where('active', true)->exists(), 422, 'Chọn lô và kho nhận.');
                    $lot = DB::table('stock_lots')->where('id', $line->stock_lot_id)->where('warehouse_id', $document->warehouse_id)->where('ingredient_id', $ingredient->id)->first();
                    abort_unless($lot, 422);
                    StockLots::take($ingredient->id, $quantity, 'transfer', $links);
                    StockLots::add($ingredient->id, $quantity, ['warehouse_id' => $document->target_warehouse_id, 'stock_document_id' => $id, 'lot_code' => $lot->code, 'expires_on' => $lot->expires_on]);
                    Stock::movement($ingredient->id, 'transfer_out', -$quantity, $document->reason, $ingredient->avg_cost, $links + ['skip_lots' => true]);
                    $links['warehouse_id'] = $document->target_warehouse_id;
                    Stock::movement($ingredient->id, 'transfer_in', $quantity, $document->reason, $ingredient->avg_cost, $links + ['skip_lots' => true]);
                } else {
                    abort_if($ingredient->stock_milli - $quantity < $ingredient->reserved_milli, 409, 'Xuất vượt tồn khả dụng hoặc nguyên liệu đang được giữ cho pha chế.');
                    if ($document->kind === 'return') {
                        $lot = DB::table('stock_lots')->where('id', $line->stock_lot_id)->where('ingredient_id', $ingredient->id)->first();
                        $receipt = $lot ? DB::table('stock_documents')->find($lot->stock_document_id) : null;
                        abort_unless($receipt && $receipt->kind === 'receipt' && $receipt->status === 'posted' && $receipt->supplier_id === $document->supplier_id && $document->supplier_id, 422, 'Chọn đúng lô đã nhập từ nhà cung cấp này.');
                        $originalLine = DB::table('stock_document_lines')->where('stock_lot_id', $lot->id)->where('stock_document_id', $receipt->id)->first();
                        abort_unless($originalLine, 422);
                        $before = (int) DB::table('stock_document_lines as l')->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
                            ->where('l.stock_lot_id', $lot->id)->where('d.kind', 'return')->where('d.status', 'posted')->sum('l.quantity_milli');
                        $before += $returnedInDocument[$lot->id] ?? 0;
                        abort_if($before + $quantity > $originalLine->quantity_milli, 409, 'Lượng trả vượt số lượng lô gốc.');
                        $cost = intdiv($originalLine->total_cost * ($before + $quantity), $originalLine->quantity_milli) - intdiv($originalLine->total_cost * $before, $originalLine->quantity_milli);
                        $returnedInDocument[$lot->id] = ($returnedInDocument[$lot->id] ?? 0) + $quantity;
                    } else {
                        $cost = (int) bcdiv(bcmul((string) $quantity, (string) $ingredient->avg_cost, 4), '1000', 0);
                    }
                    DB::table('ingredients')->where('id', $ingredient->id)->decrement('stock_milli', $quantity, ['updated_at' => now()]);
                    Stock::movement($ingredient->id, $document->kind, -$quantity, $document->reason, $ingredient->avg_cost, $links);
                }
                DB::table('stock_document_lines')->where('id', $line->id)->update(['total_cost' => $cost, 'updated_at' => now()]);
            }
            DB::table('stock_documents')->where('id', $id)->update(['status' => 'posted', 'posted_at' => now(), 'updated_at' => now()]);
            if ($purchase) {
                $complete = DB::table('purchase_order_lines')->where('purchase_order_id', $purchase->id)->get()->every(fn ($line) => self::received($line->id) >= $line->quantity_milli);
                DB::table('purchase_orders')->where('id', $purchase->id)->update(['status' => $complete ? 'received' : 'partial', 'updated_at' => now()]);
            }
            $this->audit('stock.document_posted', 'stock_document', $id);
        }, 3);

        return back()->with('success', 'Đã ghi sổ chứng từ kho.');
    }

    public static function received(int $purchaseLine): int
    {
        return (int) DB::table('stock_document_lines as l')->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->where('l.purchase_order_line_id', $purchaseLine)->where('d.status', 'posted')->where('d.kind', 'receipt')->sum('l.quantity_milli');
    }

    public function reverse(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($id, $data) {
            $document = DB::table('stock_documents')->where('id', $id)->lockForUpdate()->first();
            abort_unless($document, 404);
            if ($document->status === 'reversed') {
                return;
            }
            abort_unless($document->status === 'posted' && $document->kind !== 'transfer', 409, 'Phiếu chuyển kho cần lập phiếu chuyển trả để giữ dấu vết hai kho.');
            foreach (DB::table('stock_document_lines')->where('stock_document_id', $id)->orderBy('ingredient_id')->get() as $line) {
                $ingredient = DB::table('ingredients')->where('id', $line->ingredient_id)->lockForUpdate()->first();
                $links = ['stock_document_id' => $id, 'warehouse_id' => $document->warehouse_id, 'lot_code' => $line->lot_code, 'expires_on' => $line->expires_on];
                if ($document->kind === 'receipt') {
                    $lot = DB::table('stock_lots')->where('id', $line->stock_lot_id)->first();
                    abort_unless($lot && $lot->quantity_milli >= $line->quantity_milli, 409, 'Lô đã sử dụng hoặc đã chuyển/trả. Không thể đảo phiếu nhập.');
                    abort_if($ingredient->stock_milli - $line->quantity_milli < $ingredient->reserved_milli, 409);
                    $remainingValue = bcsub(bcdiv(bcmul((string) $ingredient->stock_milli, $ingredient->avg_cost, 4), '1000', 4), (string) $line->total_cost, 4);
                    abort_if(bccomp($remainingValue, '0', 4) < 0, 409, 'Giá trị tồn đã thay đổi. Cần điều chỉnh riêng.');
                    $newStock = $ingredient->stock_milli - $line->quantity_milli;
                    $average = $newStock > 0 ? bcdiv(bcmul($remainingValue, '1000', 4), (string) $newStock, 4) : '0';
                    DB::table('ingredients')->where('id', $ingredient->id)->update(['stock_milli' => $newStock, 'avg_cost' => $average, 'updated_at' => now()]);
                    Stock::movement($ingredient->id, 'reversal', -(int) $line->quantity_milli, $data['reason'], $ingredient->avg_cost, $links + ['stock_lot_id' => $lot->id]);
                } else {
                    $lots = json_decode($line->lot_snapshot ?? '[]', true) ?: [];
                    abort_if($lots === [], 409, 'Phiếu thiếu lịch sử lô xuất để đảo an toàn.');
                    $restored = 0;
                    foreach ($lots as $lot) {
                        $before = $restored;
                        $restored += (int) $lot['quantity_milli'];
                        $cost = intdiv($line->total_cost * $restored, $line->quantity_milli) - intdiv($line->total_cost * $before, $line->quantity_milli);
                        $ingredient = DB::table('ingredients')->where('id', $ingredient->id)->lockForUpdate()->first();
                        Stock::purchase($ingredient, (int) $lot['quantity_milli'], $cost, 'Đảo phiếu #'.$id.' '.$data['reason'], array_replace($links, $lot));
                    }
                }
            }
            DB::table('stock_documents')->where('id', $id)->update(['status' => 'reversed', 'reversed_at' => now(), 'reverse_reason' => $data['reason'], 'updated_at' => now()]);
            if ($document->purchase_order_id) {
                DB::table('purchase_orders')->where('id', $document->purchase_order_id)->update(['status' => 'partial', 'updated_at' => now()]);
            }
            $this->audit('stock.document_reversed', 'stock_document', $id, $data);
        }, 3);

        return back()->with('success', 'Đã đảo chứng từ bằng bút toán ngược.');
    }
}
