<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Facades\DB;

/**
 * C06.05 (Ghi nhận hàng thực tế đã nhận), C06.06 (Nhập từng phần),
 * C06.07 (Kiểm tra số lượng & chất lượng — chỉ nhập phần đạt),
 * C06.08 (Ghi nhận lô hàng & hạn sử dụng, chặn lô hết hạn),
 * C06.10 (Ghi nhận chi phí vận chuyển tách riêng khi post, không trùng).
 */
final class PurchaseReceiptService
{
    public static function receivedForPoLine(int $poLineId): int
    {
        return (int) DB::table('stock_document_lines as dl')
            ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
            ->where('dl.purchase_order_line_id', $poLineId)
            ->where('d.kind', 'receipt')
            ->where('d.status', 'posted')
            ->sum('dl.quantity_milli');
    }

    /**
     * C06.05..C06.08: Create a receipt against an approved/partial PO (with QC & lot/expiry),
     * optionally posting immediately.
     *
     * @param  array<string, mixed>  $data
     * @return array{document_id: int, purchase_order_id: int, status: string, po_status: string, total_cost: int, _replayed: bool, message: string}
     */
    public function create(int $purchaseOrderId, array $data, int $actorId, string $requestKey): array
    {
        $warehouseId = (int) $data['warehouse_id'];
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== ''
            ? trim((string) $data['reason'])
            : 'Nhận hàng đơn mua #'.$purchaseOrderId;
        $postNow = ! empty($data['post_now']);

        $normalizedLines = [];
        foreach ($data['lines'] as $line) {
            $poLineId = (int) $line['purchase_order_line_id'];
            $acceptedRaw = $line['accepted_quantity'] ?? $line['quantity'] ?? null;
            abort_if($acceptedRaw === null || $acceptedRaw === '', 422, 'Vui lòng nhập số lượng đạt chuẩn.');
            $acceptedMilli = InventoryService::decimalToMilli((string) $acceptedRaw);
            abort_if($acceptedMilli <= 0, 422, 'Số lượng đạt nhập kho phải lớn hơn 0.');

            $rejectedRaw = $line['rejected_quantity'] ?? '0';
            $rejectedMilli = InventoryService::decimalToMilli((string) $rejectedRaw);
            abort_if($rejectedMilli < 0, 422, 'Số lượng không đạt không được âm.');

            $qcNote = isset($line['qc_note']) && trim((string) $line['qc_note']) !== ''
                ? trim((string) $line['qc_note'])
                : null;
            if ($rejectedMilli > 0) {
                abort_if($qcNote === null, 422, 'Khi có số lượng không đạt, bắt buộc ghi rõ lý do kiểm tra chất lượng (QC).');
            }

            $lotCode = isset($line['lot_code']) && trim((string) $line['lot_code']) !== ''
                ? trim((string) $line['lot_code'])
                : null;
            $expiresOn = ! empty($line['expires_on']) ? (string) $line['expires_on'] : null;

            $normalizedLines[] = [
                'purchase_order_line_id' => $poLineId,
                'accepted_milli' => $acceptedMilli,
                'rejected_milli' => $rejectedMilli,
                'delivered_milli' => $acceptedMilli + $rejectedMilli,
                'qc_note' => $qcNote,
                'lot_code' => $lotCode,
                'expires_on' => $expiresOn,
            ];
        }

        $payload = [
            'purchase_order_id' => $purchaseOrderId,
            'warehouse_id' => $warehouseId,
            'reason' => $reason,
            'post_now' => $postNow,
            'lines' => $normalizedLines,
        ];

        $result = IdempotencyService::run(
            'c06.receipt.create',
            $requestKey,
            $payload,
            function () use ($purchaseOrderId, $warehouseId, $reason, $normalizedLines, $actorId, $requestKey): array {
                $order = DB::table('purchase_orders')->where('id', $purchaseOrderId)->lockForUpdate()->first();
                abort_unless($order !== null, 404, 'Không tìm thấy đơn mua hàng.');
                abort_unless(
                    in_array($order->status, ['approved', 'partial'], true),
                    409,
                    'Đơn mua chưa được phê duyệt hoặc đã nhận đủ hàng.'
                );

                $warehouse = DB::table('warehouses')->where('id', $warehouseId)->first();
                abort_unless($warehouse !== null && (bool) $warehouse->active, 409, 'Kho nhận không tồn tại hoặc đang ngừng hoạt động.');

                $poLines = DB::table('purchase_order_lines')
                    ->where('purchase_order_id', $purchaseOrderId)
                    ->get()
                    ->keyBy('id');

                $ingredientIds = $poLines->pluck('ingredient_id')->unique()->all();
                $ingredients = DB::table('ingredients')->whereIn('id', $ingredientIds)->get()->keyBy('id');

                $inThisDoc = [];
                $preparedLines = [];
                $today = now()->toDateString();

                foreach ($normalizedLines as $line) {
                    $poLine = $poLines->get($line['purchase_order_line_id']);
                    abort_unless($poLine !== null, 422, 'Dòng đơn mua không hợp lệ.');

                    $ingredient = $ingredients->get($poLine->ingredient_id);
                    abort_unless($ingredient !== null, 422, 'Nguyên liệu không tồn tại.');

                    // C06.08: Lot expiry validation
                    if ($line['expires_on'] !== null) {
                        abort_if($line['expires_on'] < $today, 422, 'Không được nhập lô đã hết hạn sử dụng.');
                    } elseif ((int) ($ingredient->shelf_life_days ?? 0) > 0) {
                        abort(422, 'Nguyên liệu '.$ingredient->name.' quản lý hạn sử dụng bắt buộc khai báo ngày hết hạn.');
                    }

                    // C06.06: Prevent over-receiving beyond ordered quantity
                    $alreadyReceived = self::receivedForPoLine((int) $poLine->id) + ($inThisDoc[$poLine->id] ?? 0);
                    $acceptedMilli = $line['accepted_milli'];
                    abort_if(
                        $alreadyReceived + $acceptedMilli > (int) $poLine->quantity_milli,
                        409,
                        'Số lượng nhận vượt quá số lượng đã đặt trên đơn mua cho '.$ingredient->name.'.'
                    );

                    $estimatedCost = intdiv((int) $poLine->total_cost * ($alreadyReceived + $acceptedMilli), (int) $poLine->quantity_milli)
                        - intdiv((int) $poLine->total_cost * $alreadyReceived, (int) $poLine->quantity_milli);

                    $inThisDoc[$poLine->id] = ($inThisDoc[$poLine->id] ?? 0) + $acceptedMilli;
                    $preparedLines[] = $line + [
                        'ingredient_id' => (int) $poLine->ingredient_id,
                        'estimated_cost' => $estimatedCost,
                    ];
                }

                $now = now();
                $docId = (int) DB::table('stock_documents')->insertGetId([
                    'kind' => 'receipt',
                    'status' => 'draft',
                    'warehouse_id' => $warehouseId,
                    'target_warehouse_id' => null,
                    'purchase_order_id' => $purchaseOrderId,
                    'supplier_id' => (int) $order->supplier_id,
                    'user_id' => $actorId,
                    'request_key' => $requestKey,
                    'reason' => mb_substr($reason, 0, 200),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $qcLines = [];
                foreach ($preparedLines as $pl) {
                    $docLineId = (int) DB::table('stock_document_lines')->insertGetId([
                        'stock_document_id' => $docId,
                        'ingredient_id' => $pl['ingredient_id'],
                        'quantity_milli' => $pl['accepted_milli'],
                        'total_cost' => $pl['estimated_cost'],
                        'purchase_order_line_id' => $pl['purchase_order_line_id'],
                        'stock_lot_id' => null,
                        'lot_code' => $pl['lot_code'],
                        'expires_on' => $pl['expires_on'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $qcLines[(string) $docLineId] = [
                        'purchase_order_line_id' => $pl['purchase_order_line_id'],
                        'ingredient_id' => $pl['ingredient_id'],
                        'delivered_milli' => $pl['delivered_milli'],
                        'accepted_milli' => $pl['accepted_milli'],
                        'rejected_milli' => $pl['rejected_milli'],
                        'qc_note' => $pl['qc_note'],
                        'qc_status' => $pl['rejected_milli'] > 0 ? 'partial_pass' : 'passed',
                    ];
                }

                PurchaseSchema::putMeta('c06.receipt_qc.'.$docId, [
                    'inspected_by' => $actorId,
                    'inspected_at' => $now->toDateTimeString(),
                    'lines' => $qcLines,
                ]);

                AuditService::record('purchase.receipt_created', 'stock_document', $docId, [
                    'purchase_order_id' => $purchaseOrderId,
                    'warehouse_id' => $warehouseId,
                    'line_count' => count($preparedLines),
                ], branchId: RbacService::defaultBranchId(), actorId: $actorId);

                return [
                    'resource_type' => 'stock_document',
                    'resource_id' => $docId,
                    'document_id' => $docId,
                    'purchase_order_id' => $purchaseOrderId,
                    'status' => 'draft',
                    'po_status' => (string) $order->status,
                    'total_cost' => (int) array_sum(array_column($preparedLines, 'estimated_cost')),
                    'status_code' => 201,
                    'message' => 'Đã tạo phiếu nhận hàng nháp #'.$docId.'. Tồn kho chỉ tăng khi ghi sổ phiếu nhận.',
                ];
            },
            actorId: $actorId
        );

        $replayed = (bool) ($result['_replayed'] ?? false);
        $docId = (int) $result['document_id'];

        if ($postNow) {
            $posted = $this->post($docId, $actorId);

            return [
                'document_id' => $docId,
                'purchase_order_id' => $purchaseOrderId,
                'status' => $posted['status'],
                'po_status' => $posted['po_status'],
                'total_cost' => $posted['total_cost'],
                '_replayed' => $replayed || $posted['replayed'],
                'message' => $posted['message'],
            ];
        }

        return [
            'document_id' => $docId,
            'purchase_order_id' => $purchaseOrderId,
            'status' => (string) $result['status'],
            'po_status' => (string) $result['po_status'],
            'total_cost' => (int) $result['total_cost'],
            '_replayed' => $replayed,
            'message' => $replayed
                ? 'Phiếu nhận #'.$docId.' đã được tạo trước đó.'
                : (string) $result['message'],
        ];
    }

    /**
     * Post a draft purchase receipt: increases stock & moving average cost via InventoryService::recordPurchase,
     * creates stock_lots, updates PO status (partial -> completed), and posts separate shipping voucher once if configured.
     *
     * @return array{document_id: int, purchase_order_id: int|null, status: string, po_status: string, total_cost: int, replayed: bool, message: string}
     */
    public function post(int $documentId, int $actorId): array
    {
        return DB::transaction(function () use ($documentId, $actorId): array {
            $document = DB::table('stock_documents')->where('id', $documentId)->lockForUpdate()->first();
            abort_unless($document !== null, 404, 'Không tìm thấy phiếu nhận hàng.');
            abort_unless($document->kind === 'receipt', 409, 'Chứng từ không phải phiếu nhận hàng.');

            if ($document->status === 'posted') {
                $poStatus = $document->purchase_order_id
                    ? (string) DB::table('purchase_orders')->where('id', $document->purchase_order_id)->value('status')
                    : '';
                $totalCost = (int) DB::table('stock_document_lines')->where('stock_document_id', $documentId)->sum('total_cost');

                return [
                    'document_id' => $documentId,
                    'purchase_order_id' => $document->purchase_order_id ? (int) $document->purchase_order_id : null,
                    'status' => 'posted',
                    'po_status' => $poStatus,
                    'total_cost' => $totalCost,
                    'replayed' => true,
                    'message' => 'Phiếu nhận #'.$documentId.' đã được ghi sổ trước đó.',
                ];
            }

            abort_unless($document->status === 'draft', 409, 'Chỉ phiếu nhận ở trạng thái nháp mới được ghi sổ.');
            abort_unless(
                DB::table('warehouses')->where('id', $document->warehouse_id)->where('active', true)->exists(),
                409,
                'Kho nhận đang ngừng hoạt động.'
            );

            $purchase = $document->purchase_order_id
                ? DB::table('purchase_orders')->where('id', $document->purchase_order_id)->lockForUpdate()->first()
                : null;

            if ($purchase !== null) {
                abort_unless(
                    in_array($purchase->status, ['approved', 'partial'], true)
                    && (int) $document->supplier_id === (int) $purchase->supplier_id,
                    409,
                    'Đơn mua chưa được duyệt hoặc đã nhận đủ.'
                );
            }

            $lines = DB::table('stock_document_lines')
                ->where('stock_document_id', $documentId)
                ->orderBy('ingredient_id')
                ->orderBy('id')
                ->get();
            abort_if($lines->isEmpty(), 422, 'Phiếu nhận hàng không có dòng hàng nào.');

            $today = now()->toDateString();
            $receivedInDoc = [];
            $documentTotalCost = 0;

            foreach ($lines as $line) {
                $ingredient = DB::table('ingredients')->where('id', $line->ingredient_id)->lockForUpdate()->first();
                abort_unless($ingredient !== null, 404, 'Không tìm thấy nguyên liệu.');

                $qtyMilli = (int) $line->quantity_milli;
                $cost = (int) $line->total_cost;

                if ($line->expires_on !== null) {
                    abort_if($line->expires_on < $today, 422, 'Không được nhập lô đã hết hạn sử dụng.');
                }

                $lotCode = $line->lot_code ?: ('PN-'.$documentId.'-'.$line->id);

                if ($purchase !== null) {
                    $poLine = DB::table('purchase_order_lines')
                        ->where('id', $line->purchase_order_line_id)
                        ->where('purchase_order_id', $purchase->id)
                        ->first();
                    abort_unless($poLine !== null && (int) $poLine->ingredient_id === (int) $line->ingredient_id, 422, 'Dòng nhận hàng không khớp đơn mua.');

                    $before = self::receivedForPoLine((int) $poLine->id) + ($receivedInDoc[$poLine->id] ?? 0);
                    abort_if($before + $qtyMilli > (int) $poLine->quantity_milli, 409, 'Số lượng nhận vượt quá số lượng đặt trên đơn mua.');

                    // Exact integer VND cumulative-difference allocation (zero rounding drift across partial receipts)
                    $cost = intdiv((int) $poLine->total_cost * ($before + $qtyMilli), (int) $poLine->quantity_milli)
                        - intdiv((int) $poLine->total_cost * $before, (int) $poLine->quantity_milli);
                    $receivedInDoc[$poLine->id] = ($receivedInDoc[$poLine->id] ?? 0) + $qtyMilli;
                }

                $links = [
                    'stock_document_id' => $documentId,
                    'stock_document_line_id' => (int) $line->id,
                    'warehouse_id' => (int) $document->warehouse_id,
                    'lot_code' => $lotCode,
                    'expires_on' => $line->expires_on,
                ];

                InventoryService::recordPurchase($ingredient, $qtyMilli, $cost, $document->reason, $links);

                $createdLotId = DB::table('stock_lots')
                    ->where('stock_document_id', $documentId)
                    ->where('ingredient_id', $ingredient->id)
                    ->orderByDesc('id')
                    ->value('id');

                DB::table('stock_document_lines')->where('id', $line->id)->update([
                    'stock_lot_id' => $createdLotId,
                    'lot_code' => $lotCode,
                    'total_cost' => $cost,
                    'updated_at' => now(),
                ]);

                $documentTotalCost += $cost;
            }

            $now = now();
            DB::table('stock_documents')->where('id', $documentId)->update([
                'status' => 'posted',
                'posted_at' => $now,
                'updated_at' => $now,
            ]);

            $newPoStatus = '';
            if ($purchase !== null) {
                $allComplete = DB::table('purchase_order_lines')
                    ->where('purchase_order_id', $purchase->id)
                    ->get()
                    ->every(fn (object $pl): bool => self::receivedForPoLine((int) $pl->id) >= (int) $pl->quantity_milli);

                $newPoStatus = $allComplete ? 'completed' : 'partial';
                DB::table('purchase_orders')->where('id', $purchase->id)->update([
                    'status' => $newPoStatus,
                    'updated_at' => $now,
                ]);

                // C06.10: If shipping was configured as separate expense, post finance voucher once (never double-counted!)
                $poMeta = PurchaseSchema::getMeta('c06.po.'.$purchase->id);
                if (($poMeta['shipping_allocation'] ?? 'allocate') === 'separate' && (int) ($poMeta['shipping_cost'] ?? 0) > 0) {
                    $poCode = (string) ($purchase->code ?? ($poMeta['code'] ?? ('PO-'.$purchase->id)));
                    PaymentService::postFinanceVoucher(
                        'out',
                        'other_expense',
                        (int) $poMeta['shipping_cost'],
                        'bank',
                        'Chi phí vận chuyển đơn mua '.$poCode,
                        'c06:po:'.$purchase->id.':shipping',
                        $actorId
                    );
                }
            }

            AuditService::record('purchase.receipt_posted', 'stock_document', $documentId, [
                'purchase_order_id' => $purchase ? (int) $purchase->id : null,
                'po_status' => $newPoStatus,
                'total_cost' => $documentTotalCost,
                'line_count' => $lines->count(),
            ], branchId: RbacService::defaultBranchId(), actorId: $actorId);

            return [
                'document_id' => $documentId,
                'purchase_order_id' => $purchase ? (int) $purchase->id : null,
                'status' => 'posted',
                'po_status' => $newPoStatus,
                'total_cost' => $documentTotalCost,
                'replayed' => false,
                'message' => 'Đã ghi sổ phiếu nhận hàng #'.$documentId.' và cập nhật tồn kho.',
            ];
        }, 3);
    }
}
