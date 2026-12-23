<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C06.03 (Tạo PO nháp), C06.04 (Phê duyệt PO có kiểm tra hạn mức/quyền),
 * C06.09 (Chiết khấu mua hàng), C06.10 (Chi phí vận chuyển).
 *
 * BẤT BIẾN: Đơn mua (kể cả đã duyệt) TUYỆT ĐỐI KHÔNG làm tăng tồn kho!
 */
final class PurchaseOrderService
{
    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        'draft' => 'Nháp',
        'approved' => 'Đã duyệt',
        'partial' => 'Nhận một phần',
        'completed' => 'Hoàn tất nhận hàng',
        'received' => 'Hoàn tất nhận hàng',
        'cancelled' => 'Đã hủy',
    ];

    /**
     * Integer VND proportional allocation with deterministic largest-remainder rounding (NO float).
     * Sum of returned shares always equals $amount when $amount >= 0 and weights sum > 0.
     *
     * @param  array<int, int>  $weights  key => non-negative weight
     * @return array<int, int> key => integer VND share
     */
    public static function allocateInteger(array $weights, int $amount): array
    {
        $keys = array_keys($weights);
        sort($keys);
        $totalWeight = 0;
        foreach ($keys as $k) {
            $totalWeight += max(0, (int) $weights[$k]);
        }

        $shares = array_fill_keys($keys, 0);
        if ($amount <= 0 || $totalWeight <= 0 || $keys === []) {
            return $shares;
        }

        $remainders = [];
        foreach ($keys as $k) {
            $w = max(0, (int) $weights[$k]);
            $exact = $amount * $w;
            $shares[$k] = intdiv($exact, $totalWeight);
            $remainders[$k] = $exact % $totalWeight;
        }

        $left = $amount - array_sum($shares);
        uksort($remainders, fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice(array_keys($remainders), 0, $left) as $k) {
            $shares[$k]++;
        }

        return $shares;
    }

    /**
     * C06.03, C06.09, C06.10: Create a draft purchase order with exact integer VND discount & shipping allocation.
     * NEVER increases inventory.
     *
     * @param  array<string, mixed>  $data
     * @return array{order_id: int, code: string, status: string, subtotal: int, discount_amount: int, shipping_cost: int, grand_total: int, _replayed: bool, message: string}
     */
    public function create(array $data, int $actorId, string $requestKey): array
    {
        $supplierId = (int) $data['supplier_id'];
        $discountAmount = (int) ($data['discount_amount'] ?? 0);
        $shippingCost = (int) ($data['shipping_cost'] ?? 0);
        $shippingAllocation = (string) ($data['shipping_allocation'] ?? 'allocate');
        abort_unless(in_array($shippingAllocation, ['allocate', 'separate'], true), 422, 'Chế độ phân bổ phí vận chuyển không hợp lệ.');
        abort_if($discountAmount < 0, 422, 'Chiết khấu mua hàng không được âm.');
        abort_if($shippingCost < 0, 422, 'Chi phí vận chuyển không được âm.');

        $normalizedLines = [];
        foreach ($data['lines'] as $idx => $line) {
            $ingredientId = (int) $line['ingredient_id'];
            $quantityMilli = InventoryService::decimalToMilli((string) $line['quantity']);
            abort_if($quantityMilli <= 0, 422, 'Số lượng đặt hàng phải lớn hơn 0.');

            if (isset($line['total_cost']) && $line['total_cost'] !== '' && $line['total_cost'] !== null) {
                $grossCost = (int) $line['total_cost'];
            } elseif (isset($line['unit_price']) && $line['unit_price'] !== '' && $line['unit_price'] !== null) {
                $raw = bcdiv(bcmul((string) $quantityMilli, (string) ((int) $line['unit_price']), 6), '1000', 6);
                $grossCost = (int) bcdiv(bcadd($raw, '0.5', 6), '1', 0);
            } else {
                abort(422, 'Mỗi dòng đơn mua cần khai báo thành tiền hoặc đơn giá (VND).');
            }
            abort_if($grossCost < 0, 422, 'Thành tiền dòng hàng không được âm.');

            $normalizedLines[(int) $idx] = [
                'ingredient_id' => $ingredientId,
                'quantity_milli' => $quantityMilli,
                'gross_cost' => $grossCost,
            ];
        }

        $subtotal = 0;
        foreach ($normalizedLines as $l) {
            $subtotal += $l['gross_cost'];
        }
        abort_if($discountAmount > $subtotal, 422, 'Chiết khấu mua hàng không được vượt quá tổng tiền hàng.');

        // C06.09: Allocate integer VND discount proportionally via MoneyService::allocateDiscount
        $discountInput = [];
        foreach ($normalizedLines as $idx => $l) {
            $discountInput[] = (object) ['id' => $idx, 'line_total' => $l['gross_cost']];
        }
        $discountShares = MoneyService::allocateDiscount($discountInput, $discountAmount);

        // C06.10: Allocate shipping cost proportionally when shipping_allocation === 'allocate'
        $shippingWeights = [];
        $netSum = 0;
        foreach ($normalizedLines as $idx => $l) {
            $net = $l['gross_cost'] - ($discountShares[$idx] ?? 0);
            $shippingWeights[$idx] = $net;
            $netSum += $net;
        }
        if ($netSum === 0) {
            foreach ($normalizedLines as $idx => $l) {
                $shippingWeights[$idx] = $l['quantity_milli'];
            }
        }
        $shippingShares = $shippingAllocation === 'allocate'
            ? self::allocateInteger($shippingWeights, $shippingCost)
            : array_fill_keys(array_keys($normalizedLines), 0);

        $computedLines = [];
        foreach ($normalizedLines as $idx => $l) {
            $disc = (int) ($discountShares[$idx] ?? 0);
            $ship = (int) ($shippingShares[$idx] ?? 0);
            $netTotal = $l['gross_cost'] - $disc + $ship;
            $computedLines[] = [
                'ingredient_id' => $l['ingredient_id'],
                'quantity_milli' => $l['quantity_milli'],
                'gross_cost' => $l['gross_cost'],
                'discount_allocated' => $disc,
                'shipping_allocated' => $ship,
                'total_cost' => $netTotal,
            ];
        }

        $grandTotal = $subtotal - $discountAmount + $shippingCost;
        $purchaseRequestId = ! empty($data['purchase_request_id']) ? (int) $data['purchase_request_id'] : null;
        $dueOn = ! empty($data['due_on']) ? (string) $data['due_on'] : null;
        $expectedOn = ! empty($data['expected_on']) ? (string) $data['expected_on'] : null;
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        $payload = [
            'supplier_id' => $supplierId,
            'purchase_request_id' => $purchaseRequestId,
            'due_on' => $dueOn,
            'expected_on' => $expectedOn,
            'discount_amount' => $discountAmount,
            'shipping_cost' => $shippingCost,
            'shipping_allocation' => $shippingAllocation,
            'note' => $note,
            'lines' => $computedLines,
        ];

        $result = IdempotencyService::run(
            'c06.purchase_order.create',
            $requestKey,
            $payload,
            function () use (
                $supplierId,
                $purchaseRequestId,
                $dueOn,
                $expectedOn,
                $note,
                $discountAmount,
                $shippingCost,
                $shippingAllocation,
                $subtotal,
                $grandTotal,
                $computedLines,
                $actorId,
                $requestKey
            ): array {
                $supplier = DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
                abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');
                abort_unless((bool) $supplier->active, 409, 'Nhà cung cấp đã ngừng hợp tác.');

                if ($purchaseRequestId !== null) {
                    $pr = DB::table('purchase_requests')->where('id', $purchaseRequestId)->lockForUpdate()->first();
                    abort_unless($pr !== null, 404, 'Không tìm thấy yêu cầu mua hàng liên kết.');
                    abort_unless($pr->status === 'approved', 409, 'Chỉ có thể lập đơn mua từ yêu cầu mua hàng đã được phê duyệt.');
                }

                $ingredientIds = array_values(array_unique(array_column($computedLines, 'ingredient_id')));
                $ingredients = DB::table('ingredients')->whereIn('id', $ingredientIds)->get()->keyBy('id');
                foreach ($computedLines as $line) {
                    $ing = $ingredients->get($line['ingredient_id']);
                    abort_unless($ing !== null, 422, 'Nguyên liệu không tồn tại.');
                    abort_unless((bool) $ing->active, 422, 'Nguyên liệu '.$ing->name.' đã ngừng sử dụng.');
                }

                $branchId = RbacService::defaultBranchId();
                $code = DocumentSequenceService::next('PO', $branchId);
                $now = now();

                $orderInsert = PurchaseSchema::filter('purchase_orders', [
                    'code' => $code,
                    'branch_id' => $branchId,
                    'supplier_id' => $supplier->id,
                    'user_id' => $actorId,
                    'purchase_request_id' => $purchaseRequestId,
                    'request_key' => $requestKey,
                    'status' => 'draft',
                    'due_on' => $dueOn,
                    'expected_on' => $expectedOn,
                    'discount_amount' => $discountAmount,
                    'shipping_cost' => $shippingCost,
                    'subtotal_amount' => $subtotal,
                    'total_amount' => $grandTotal,
                    'note' => $note,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $orderId = (int) DB::table('purchase_orders')->insertGetId($orderInsert);

                $lineMeta = [];
                foreach ($computedLines as $line) {
                    $lineInsert = PurchaseSchema::filter('purchase_order_lines', [
                        'purchase_order_id' => $orderId,
                        'ingredient_id' => $line['ingredient_id'],
                        'quantity_milli' => $line['quantity_milli'],
                        'total_cost' => $line['total_cost'],
                        'discount_allocated' => $line['discount_allocated'],
                        'shipping_allocated' => $line['shipping_allocated'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $lineId = (int) DB::table('purchase_order_lines')->insertGetId($lineInsert);
                    $lineMeta[(string) $lineId] = [
                        'gross_cost' => $line['gross_cost'],
                        'discount_allocated' => $line['discount_allocated'],
                        'shipping_allocated' => $line['shipping_allocated'],
                        'net_total_cost' => $line['total_cost'],
                    ];
                }

                PurchaseSchema::putMeta('c06.po.'.$orderId, [
                    'code' => $code,
                    'subtotal' => $subtotal,
                    'discount_amount' => $discountAmount,
                    'shipping_cost' => $shippingCost,
                    'shipping_allocation' => $shippingAllocation,
                    'grand_total' => $grandTotal,
                    'expected_on' => $expectedOn,
                    'purchase_request_id' => $purchaseRequestId,
                    'lines' => $lineMeta,
                ]);

                if ($purchaseRequestId !== null) {
                    DB::table('purchase_requests')->where('id', $purchaseRequestId)->update([
                        'status' => 'ordered',
                        'updated_at' => $now,
                    ]);
                }

                AuditService::record('purchase_order.created', 'purchase_order', $orderId, [
                    'code' => $code,
                    'supplier_id' => (int) $supplier->id,
                    'line_count' => count($computedLines),
                    'subtotal' => $subtotal,
                    'discount_amount' => $discountAmount,
                    'shipping_cost' => $shippingCost,
                    'shipping_allocation' => $shippingAllocation,
                    'grand_total' => $grandTotal,
                ], branchId: $branchId, actorId: $actorId);

                return [
                    'resource_type' => 'purchase_order',
                    'resource_id' => $orderId,
                    'order_id' => $orderId,
                    'code' => $code,
                    'status' => 'draft',
                    'subtotal' => $subtotal,
                    'discount_amount' => $discountAmount,
                    'shipping_cost' => $shippingCost,
                    'grand_total' => $grandTotal,
                    'status_code' => 201,
                    'message' => 'Đã tạo đơn mua nháp '.$code.'. Đơn mua chưa làm tăng tồn kho.',
                ];
            },
            actorId: $actorId
        );

        return [
            'order_id' => (int) $result['order_id'],
            'code' => (string) $result['code'],
            'status' => (string) $result['status'],
            'subtotal' => (int) $result['subtotal'],
            'discount_amount' => (int) $result['discount_amount'],
            'shipping_cost' => (int) $result['shipping_cost'],
            'grand_total' => (int) $result['grand_total'],
            '_replayed' => (bool) ($result['_replayed'] ?? false),
            'message' => (bool) ($result['_replayed'] ?? false)
                ? 'Đơn mua '.$result['code'].' đã được tạo trước đó.'
                : (string) $result['message'],
        ];
    }

    /**
     * C06.04: Approve a draft purchase order. Enforces manager approval limit; NEVER increases stock.
     *
     * @return array{order_id: int, code: string, status: string, replayed: bool, message: string}
     */
    public function approve(int $orderId, int $actorId, bool $isOwner, ?string $note = null): array
    {
        return DB::transaction(function () use ($orderId, $actorId, $isOwner, $note): array {
            $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn mua hàng.');

            $meta = PurchaseSchema::getMeta('c06.po.'.$orderId);
            $code = (string) ($order->code ?? ($meta['code'] ?? ('PO-'.$orderId)));

            if ($order->status === 'approved') {
                return [
                    'order_id' => $orderId,
                    'code' => $code,
                    'status' => 'approved',
                    'replayed' => true,
                    'message' => 'Đơn mua '.$code.' đã được phê duyệt trước đó.',
                ];
            }

            abort_unless($order->status === 'draft', 409, 'Chỉ đơn mua ở trạng thái nháp mới được phê duyệt.');

            $supplier = DB::table('suppliers')->where('id', $order->supplier_id)->first();
            abort_unless($supplier && (bool) $supplier->active, 409, 'Nhà cung cấp đã ngừng hợp tác, không thể duyệt đơn mua.');

            $grandTotal = $this->orderGrandTotal($order, $meta);
            if (! $isOwner) {
                $limit = PurchaseSchema::managerApprovalLimit();
                abort_if(
                    $grandTotal > $limit,
                    403,
                    'Đơn mua vượt hạn mức phê duyệt của quản lý ('.MoneyService::formatVnd($limit).'); cần chủ quán phê duyệt.'
                );
            }

            $now = now();
            $update = PurchaseSchema::filter('purchase_orders', [
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('purchase_orders')->where('id', $orderId)->update($update);

            $meta['approved_by'] = $actorId;
            $meta['approved_at'] = $now->toDateTimeString();
            if ($note !== null && trim($note) !== '') {
                $meta['approval_note'] = trim($note);
            }
            PurchaseSchema::putMeta('c06.po.'.$orderId, $meta);

            AuditService::record(
                'purchase_order.approved',
                'purchase_order',
                $orderId,
                ['code' => $code, 'grand_total' => $grandTotal],
                before: ['status' => $order->status],
                after: ['status' => 'approved', 'approved_by' => $actorId],
                reason: $note,
                branchId: RbacService::defaultBranchId(),
                actorId: $actorId
            );

            return [
                'order_id' => $orderId,
                'code' => $code,
                'status' => 'approved',
                'replayed' => false,
                'message' => 'Đã phê duyệt đơn mua '.$code.'. Có thể lập phiếu nhận hàng từng phần (tồn kho chỉ tăng khi ghi sổ phiếu nhận).',
            ];
        }, 3);
    }

    /**
     * Cancel a draft or unreceived approved PO (never hard-deleted, BR-04).
     *
     * @return array{order_id: int, status: string, replayed: bool, message: string}
     */
    public function cancel(int $orderId, int $actorId, string $reason): array
    {
        return DB::transaction(function () use ($orderId, $actorId, $reason): array {
            $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_unless($order !== null, 404, 'Không tìm thấy đơn mua hàng.');

            if ($order->status === 'cancelled') {
                return ['order_id' => $orderId, 'status' => 'cancelled', 'replayed' => true, 'message' => 'Đơn mua đã được hủy trước đó.'];
            }

            abort_unless(in_array($order->status, ['draft', 'approved'], true), 409, 'Không thể hủy đơn mua đã phát sinh nhận hàng.');
            $hasPostedReceipt = DB::table('stock_documents')
                ->where('purchase_order_id', $orderId)
                ->where('kind', 'receipt')
                ->where('status', 'posted')
                ->exists();
            abort_if($hasPostedReceipt, 409, 'Đơn mua đã có phiếu nhận hàng ghi sổ, không thể hủy.');

            DB::table('purchase_orders')->where('id', $orderId)->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);

            $meta = PurchaseSchema::getMeta('c06.po.'.$orderId);
            $meta['cancel_reason'] = trim($reason);
            PurchaseSchema::putMeta('c06.po.'.$orderId, $meta);

            AuditService::record(
                'purchase_order.cancelled',
                'purchase_order',
                $orderId,
                ['code' => $order->code ?? ($meta['code'] ?? ('PO-'.$orderId))],
                before: ['status' => $order->status],
                after: ['status' => 'cancelled'],
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: $actorId
            );

            return ['order_id' => $orderId, 'status' => 'cancelled', 'replayed' => false, 'message' => 'Đã hủy đơn mua.'];
        }, 3);
    }

    /**
     * Full PO details with lines, received quantities, receipts, QC notes and totals.
     *
     * @return array{order: object, lines: Collection<int, object>, receipts: Collection<int, object>, meta: array<string, mixed>, summary: array<string, int|string>}
     */
    public function find(int $orderId): array
    {
        $order = DB::table('purchase_orders as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.id', $orderId)
            ->select('p.*', 's.name as supplier_name', 's.code as supplier_code', 'u.name as creator_name')
            ->first();
        abort_unless($order !== null, 404, 'Không tìm thấy đơn mua hàng.');

        $meta = PurchaseSchema::getMeta('c06.po.'.$orderId);
        $approverId = $order->approved_by ?? ($meta['approved_by'] ?? null);
        $order->display_code = $order->code ?? ($meta['code'] ?? ('PO-'.$orderId));
        $order->approver_name = $approverId !== null
            ? DB::table('users')->where('id', (int) $approverId)->value('name')
            : null;
        $order->approved_at_display = $order->approved_at ?? ($meta['approved_at'] ?? null);
        $order->expected_on_display = $order->expected_on ?? ($meta['expected_on'] ?? null);

        $rawLines = DB::table('purchase_order_lines as l')
            ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
            ->where('l.purchase_order_id', $orderId)
            ->select('l.*', 'i.code as ingredient_code', 'i.name as ingredient_name', 'i.unit', 'i.shelf_life_days')
            ->orderBy('l.id')
            ->get();

        $receivedMap = DB::table('stock_document_lines as dl')
            ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
            ->where('d.kind', 'receipt')
            ->where('d.status', 'posted')
            ->whereIn('dl.purchase_order_line_id', $rawLines->pluck('id')->all())
            ->selectRaw('dl.purchase_order_line_id, COALESCE(SUM(dl.quantity_milli), 0) as qty, COALESCE(SUM(dl.total_cost), 0) as cost')
            ->groupBy('dl.purchase_order_line_id')
            ->get()
            ->keyBy('purchase_order_line_id');

        $lineMetaMap = is_array($meta['lines'] ?? null) ? $meta['lines'] : [];

        $orderedMilli = 0;
        $receivedMilli = 0;
        $receivedValue = 0;
        $lines = $rawLines->map(function (object $line) use ($receivedMap, $lineMetaMap, &$orderedMilli, &$receivedMilli, &$receivedValue): object {
            $rec = $receivedMap->get($line->id);
            $recQty = (int) ($rec->qty ?? 0);
            $recCost = (int) ($rec->cost ?? 0);
            $lm = $lineMetaMap[(string) $line->id] ?? [];

            $line->received_milli = $recQty;
            $line->remaining_milli = max(0, (int) $line->quantity_milli - $recQty);
            $line->received_cost = $recCost;
            $line->gross_cost = (int) ($lm['gross_cost'] ?? $line->total_cost);
            $line->discount_allocated = (int) ($lm['discount_allocated'] ?? ($line->discount_allocated ?? 0));
            $line->shipping_allocated = (int) ($lm['shipping_allocated'] ?? ($line->shipping_allocated ?? 0));

            $orderedMilli += (int) $line->quantity_milli;
            $receivedMilli += $recQty;
            $receivedValue += $recCost;

            return $line;
        });

        $receipts = DB::table('stock_documents as d')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.purchase_order_id', $orderId)
            ->where('d.kind', 'receipt')
            ->select('d.*', 'w.name as warehouse_name', 'u.name as user_name')
            ->orderByDesc('d.id')
            ->get();

        $receiptLines = $receipts->isNotEmpty()
            ? DB::table('stock_document_lines as dl')
                ->join('ingredients as i', 'i.id', '=', 'dl.ingredient_id')
                ->whereIn('dl.stock_document_id', $receipts->pluck('id')->all())
                ->select('dl.*', 'i.name as ingredient_name', 'i.unit')
                ->orderBy('dl.id')
                ->get()
                ->groupBy('stock_document_id')
            : collect();

        $receipts = $receipts->map(function (object $doc) use ($receiptLines): object {
            $doc->lines = $receiptLines->get($doc->id, collect());
            $doc->qc = PurchaseSchema::getMeta('c06.receipt_qc.'.$doc->id);
            $doc->total_cost = (int) $doc->lines->sum('total_cost');

            return $doc;
        });

        $discountAmount = (int) ($order->discount_amount ?? ($meta['discount_amount'] ?? 0));
        $shippingCost = (int) ($order->shipping_cost ?? ($meta['shipping_cost'] ?? 0));
        $shippingAllocation = (string) ($meta['shipping_allocation'] ?? 'allocate');
        $linesTotal = (int) $lines->sum('total_cost');
        $subtotal = (int) ($meta['subtotal'] ?? ($linesTotal + $discountAmount - ($shippingAllocation === 'allocate' ? $shippingCost : 0)));
        $grandTotal = $this->orderGrandTotal($order, $meta, $linesTotal);

        return [
            'order' => $order,
            'lines' => $lines,
            'receipts' => $receipts,
            'meta' => $meta,
            'summary' => [
                'ordered_milli' => $orderedMilli,
                'received_milli' => $receivedMilli,
                'remaining_milli' => max(0, $orderedMilli - $receivedMilli),
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'shipping_cost' => $shippingCost,
                'shipping_allocation' => $shippingAllocation,
                'grand_total' => $grandTotal,
                'received_value' => $receivedValue,
            ],
        ];
    }

    /**
     * What an order comes to: the amount its approval is judged by.
     */
    public function grandTotal(object $order): int
    {
        return $this->orderGrandTotal($order, PurchaseSchema::getMeta('c06.po.'.$order->id));
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function orderGrandTotal(object $order, array $meta, ?int $linesTotal = null): int
    {
        if (isset($meta['grand_total'])) {
            return (int) $meta['grand_total'];
        }
        if (isset($order->total_amount) && $order->total_amount !== null) {
            return (int) $order->total_amount;
        }
        $sum = $linesTotal ?? (int) DB::table('purchase_order_lines')->where('purchase_order_id', $order->id)->sum('total_cost');
        $shippingAllocation = (string) ($meta['shipping_allocation'] ?? 'allocate');
        $shippingCost = (int) ($order->shipping_cost ?? ($meta['shipping_cost'] ?? 0));

        return $shippingAllocation === 'separate' ? $sum + $shippingCost : $sum;
    }
}
