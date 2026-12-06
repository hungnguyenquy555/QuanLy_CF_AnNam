<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use App\Support\Stock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C06.13: Trả hàng nhà cung cấp (stock_documents kind 'return').
 * Liên kết đúng stock_lot_id của phiếu nhập gốc, kiểm tra không vượt tồn khả dụng
 * và không vượt số lượng lô gốc, giảm tồn kho + giảm công nợ nhà cung cấp.
 */
final class PurchaseReturnService
{
    /**
     * List posted supplier returns with lines.
     *
     * @return Collection<int, object>
     */
    public function list(): Collection
    {
        $docs = DB::table('stock_documents as d')
            ->join('suppliers as s', 's.id', '=', 'd.supplier_id')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.kind', 'return')
            ->select('d.*', 's.name as supplier_name', 's.code as supplier_code', 'w.name as warehouse_name', 'u.name as user_name')
            ->orderByDesc('d.id')
            ->limit(100)
            ->get();

        if ($docs->isEmpty()) {
            return collect();
        }

        $lines = DB::table('stock_document_lines as dl')
            ->join('ingredients as i', 'i.id', '=', 'dl.ingredient_id')
            ->whereIn('dl.stock_document_id', $docs->pluck('id')->all())
            ->select('dl.*', 'i.name as ingredient_name', 'i.unit')
            ->orderBy('dl.id')
            ->get()
            ->groupBy('stock_document_id');

        return $docs->map(function (object $doc) use ($lines): object {
            $doc->lines = $lines->get($doc->id, collect());
            $doc->total_cost = (int) $doc->lines->sum('total_cost');

            return $doc;
        });
    }

    /**
     * Returnable lots that came from posted purchase receipts and still have quantity > 0.
     *
     * @return Collection<int, object>
     */
    public function returnableLots(): Collection
    {
        return DB::table('stock_lots as lot')
            ->join('stock_documents as d', 'd.id', '=', 'lot.stock_document_id')
            ->join('suppliers as s', 's.id', '=', 'd.supplier_id')
            ->join('ingredients as i', 'i.id', '=', 'lot.ingredient_id')
            ->join('warehouses as w', 'w.id', '=', 'lot.warehouse_id')
            ->where('d.kind', 'receipt')
            ->where('d.status', 'posted')
            ->whereNotNull('d.supplier_id')
            ->where('lot.quantity_milli', '>', 0)
            ->select(
                'lot.id',
                'lot.code',
                'lot.quantity_milli',
                'lot.expires_on',
                'lot.warehouse_id',
                'lot.ingredient_id',
                'd.id as receipt_id',
                'd.supplier_id',
                'd.purchase_order_id',
                's.name as supplier_name',
                'i.name as ingredient_name',
                'i.unit',
                'w.name as warehouse_name'
            )
            ->orderByDesc('lot.id')
            ->limit(200)
            ->get();
    }

    /**
     * Create and post a supplier return document atomically with idempotency.
     *
     * @param  array<string, mixed>  $data
     * @return array{document_id: int, supplier_id: int, status: string, total_cost: int, _replayed: bool, message: string}
     */
    public function createAndPost(array $data, int $actorId, string $requestKey): array
    {
        $supplierId = (int) $data['supplier_id'];
        $reason = trim((string) $data['reason']);

        $normalizedLines = [];
        foreach ($data['lines'] as $line) {
            $lotId = (int) $line['stock_lot_id'];
            $qtyMilli = InventoryService::decimalToMilli((string) $line['quantity']);
            abort_if($qtyMilli <= 0, 422, 'Số lượng trả hàng phải lớn hơn 0.');

            $normalizedLines[] = [
                'stock_lot_id' => $lotId,
                'quantity_milli' => $qtyMilli,
            ];
        }

        $payload = [
            'supplier_id' => $supplierId,
            'reason' => $reason,
            'lines' => $normalizedLines,
        ];

        $result = IdempotencyService::run(
            'c06.return.create',
            $requestKey,
            $payload,
            function () use ($supplierId, $reason, $normalizedLines, $actorId, $requestKey): array {
                $supplier = DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
                abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

                $firstLot = DB::table('stock_lots')->where('id', $normalizedLines[0]['stock_lot_id'])->first();
                abort_unless($firstLot !== null, 422, 'Không tìm thấy lô hàng gốc để trả.');

                $warehouseId = (int) $firstLot->warehouse_id;
                $warehouse = DB::table('warehouses')->where('id', $warehouseId)->first();
                abort_unless($warehouse !== null && (bool) $warehouse->active, 409, 'Kho xuất trả đang ngừng hoạt động.');

                $firstReceipt = $firstLot->stock_document_id
                    ? DB::table('stock_documents')->find((int) $firstLot->stock_document_id)
                    : null;

                $now = now();
                $docId = (int) DB::table('stock_documents')->insertGetId([
                    'kind' => 'return',
                    'status' => 'draft',
                    'warehouse_id' => $warehouseId,
                    'target_warehouse_id' => null,
                    'purchase_order_id' => $firstReceipt?->purchase_order_id,
                    'supplier_id' => $supplierId,
                    'user_id' => $actorId,
                    'request_key' => $requestKey,
                    'reason' => mb_substr($reason, 0, 200),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $returnedInDoc = [];
                $totalReturnCost = 0;

                foreach ($normalizedLines as $line) {
                    $lot = DB::table('stock_lots')->where('id', $line['stock_lot_id'])->lockForUpdate()->first();
                    abort_unless($lot !== null, 422, 'Không tìm thấy lô hàng cần trả.');

                    $receipt = $lot->stock_document_id
                        ? DB::table('stock_documents')->find((int) $lot->stock_document_id)
                        : null;
                    abort_unless(
                        $receipt !== null
                        && $receipt->kind === 'receipt'
                        && $receipt->status === 'posted'
                        && (int) $receipt->supplier_id === $supplierId,
                        422,
                        'Chọn đúng lô đã nhập từ nhà cung cấp này.'
                    );

                    $originalLine = DB::table('stock_document_lines')
                        ->where('stock_lot_id', $lot->id)
                        ->where('stock_document_id', $receipt->id)
                        ->first();
                    abort_unless($originalLine !== null, 422, 'Không tìm thấy dòng phiếu nhập gốc của lô này.');

                    $ingredient = DB::table('ingredients')->where('id', $lot->ingredient_id)->lockForUpdate()->first();
                    abort_unless($ingredient !== null, 404, 'Không tìm thấy nguyên liệu.');

                    $qtyMilli = $line['quantity_milli'];
                    abort_if(
                        (int) $ingredient->stock_milli - $qtyMilli < (int) $ingredient->reserved_milli,
                        409,
                        'Số lượng trả vượt tồn khả dụng hoặc nguyên liệu đang được giữ cho pha chế.'
                    );
                    abort_if(
                        (int) $lot->quantity_milli < $qtyMilli,
                        409,
                        'Số lượng trả vượt tồn còn lại của lô '.$lot->code.'.'
                    );

                    $alreadyReturned = (int) DB::table('stock_document_lines as dl')
                        ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
                        ->where('dl.stock_lot_id', $lot->id)
                        ->where('d.kind', 'return')
                        ->where('d.status', 'posted')
                        ->sum('dl.quantity_milli');
                    $alreadyReturned += $returnedInDoc[$lot->id] ?? 0;

                    abort_if(
                        $alreadyReturned + $qtyMilli > (int) $originalLine->quantity_milli,
                        409,
                        'Số lượng trả vượt quá số lượng lô gốc đã nhập.'
                    );

                    $returnCost = intdiv((int) $originalLine->total_cost * ($alreadyReturned + $qtyMilli), (int) $originalLine->quantity_milli)
                        - intdiv((int) $originalLine->total_cost * $alreadyReturned, (int) $originalLine->quantity_milli);
                    $returnedInDoc[$lot->id] = ($returnedInDoc[$lot->id] ?? 0) + $qtyMilli;

                    $docLineId = (int) DB::table('stock_document_lines')->insertGetId([
                        'stock_document_id' => $docId,
                        'ingredient_id' => (int) $ingredient->id,
                        'quantity_milli' => $qtyMilli,
                        'total_cost' => $returnCost,
                        'purchase_order_line_id' => $originalLine->purchase_order_line_id,
                        'stock_lot_id' => (int) $lot->id,
                        'lot_code' => $lot->code,
                        'expires_on' => $lot->expires_on,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $newStock = (int) $ingredient->stock_milli - $qtyMilli;
                    DB::table('ingredients')->where('id', $ingredient->id)->update([
                        'stock_milli' => $newStock,
                        'stock_decimal' => InventoryService::milliToDecimal($newStock),
                        'updated_at' => $now,
                    ]);

                    Stock::movement((int) $ingredient->id, 'return', -$qtyMilli, $reason, (string) $ingredient->avg_cost, [
                        'stock_document_id' => $docId,
                        'stock_document_line_id' => $docLineId,
                        'warehouse_id' => (int) $lot->warehouse_id,
                        'stock_lot_id' => (int) $lot->id,
                    ]);

                    $totalReturnCost += $returnCost;
                }

                DB::table('stock_documents')->where('id', $docId)->update([
                    'status' => 'posted',
                    'posted_at' => $now,
                    'updated_at' => $now,
                ]);

                AuditService::record('purchase.return_posted', 'stock_document', $docId, [
                    'supplier_id' => $supplierId,
                    'total_cost' => $totalReturnCost,
                    'line_count' => count($normalizedLines),
                ], reason: $reason, branchId: RbacService::defaultBranchId(), actorId: $actorId);

                return [
                    'resource_type' => 'stock_document',
                    'resource_id' => $docId,
                    'document_id' => $docId,
                    'supplier_id' => $supplierId,
                    'status' => 'posted',
                    'total_cost' => $totalReturnCost,
                    'status_code' => 201,
                    'message' => 'Đã ghi sổ phiếu trả hàng nhà cung cấp #'.$docId.' và giảm công nợ tương ứng.',
                ];
            },
            actorId: $actorId
        );

        return [
            'document_id' => (int) $result['document_id'],
            'supplier_id' => (int) $result['supplier_id'],
            'status' => (string) $result['status'],
            'total_cost' => (int) $result['total_cost'],
            '_replayed' => (bool) ($result['_replayed'] ?? false),
            'message' => (bool) ($result['_replayed'] ?? false)
                ? 'Phiếu trả hàng #'.$result['document_id'].' đã được ghi sổ trước đó.'
                : (string) $result['message'],
        ];
    }
}
