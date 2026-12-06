<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\InventoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C06.15 (Tra cứu lịch sử mua hàng theo NCC, ngày, trạng thái)
 * & C06.16 (Xuất báo cáo mua hàng CSV UTF-8 BOM, ẩn giá vốn/số tiền khi thiếu quyền tài chính).
 */
final class PurchaseReportService
{
    /**
     * C06.15: Query purchase order history with filters and financial redaction.
     *
     * @param  array<string, mixed>  $filters
     * @return array{orders: Collection<int, array<string, mixed>>, totals: array<string, int>}
     */
    public function history(array $filters = [], bool $canViewFinance = false): array
    {
        $query = DB::table('purchase_orders as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->select('p.*', 's.name as supplier_name', 's.code as supplier_code', 'u.name as creator_name')
            ->orderByDesc('p.id')
            ->limit(200);

        if (! empty($filters['supplier_id'])) {
            $query->where('p.supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $status = (string) $filters['status'];
            if ($status === 'completed') {
                $query->whereIn('p.status', ['completed', 'received']);
            } else {
                $query->where('p.status', $status);
            }
        }
        if (! empty($filters['from'])) {
            $query->where('p.created_at', '>=', (string) $filters['from'].' 00:00:00');
        }
        if (! empty($filters['to'])) {
            $query->where('p.created_at', '<=', (string) $filters['to'].' 23:59:59');
        }
        if (! empty($filters['q'])) {
            $needle = '%'.mb_strtolower(trim((string) $filters['q'])).'%';
            $query->where(function ($sub) use ($needle): void {
                $sub->whereRaw('LOWER(s.name) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(p.note, \'\')) LIKE ?', [$needle]);
                if (PurchaseSchema::has('purchase_orders', 'code')) {
                    $sub->orWhereRaw('LOWER(COALESCE(p.code, \'\')) LIKE ?', [$needle]);
                }
            });
        }

        $orders = $query->get();
        if ($orders->isEmpty()) {
            return [
                'orders' => collect(),
                'totals' => $this->emptyTotals($canViewFinance),
            ];
        }

        $orderIds = $orders->pluck('id')->all();

        $lineStats = DB::table('purchase_order_lines')
            ->whereIn('purchase_order_id', $orderIds)
            ->selectRaw('purchase_order_id, COUNT(*) as lines_count, COALESCE(SUM(quantity_milli), 0) as ordered_milli, COALESCE(SUM(total_cost), 0) as lines_cost')
            ->groupBy('purchase_order_id')
            ->get()
            ->keyBy('purchase_order_id');

        $docStats = DB::table('stock_document_lines as dl')
            ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
            ->whereIn('d.purchase_order_id', $orderIds)
            ->where('d.status', 'posted')
            ->selectRaw("
                d.purchase_order_id,
                COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN dl.quantity_milli ELSE 0 END), 0) as received_milli,
                COALESCE(SUM(CASE WHEN d.kind = 'receipt' THEN dl.total_cost ELSE 0 END), 0) as received_value,
                COALESCE(SUM(CASE WHEN d.kind = 'return' THEN dl.quantity_milli ELSE 0 END), 0) as returned_milli,
                COALESCE(SUM(CASE WHEN d.kind = 'return' THEN dl.total_cost ELSE 0 END), 0) as returned_value
            ")
            ->groupBy('d.purchase_order_id')
            ->get()
            ->keyBy('purchase_order_id');

        $totals = $this->emptyTotals($canViewFinance);
        $rows = [];

        foreach ($orders as $order) {
            $meta = PurchaseSchema::getMeta('c06.po.'.$order->id);
            $ls = $lineStats->get($order->id);
            $ds = $docStats->get($order->id);

            $code = (string) ($order->code ?? ($meta['code'] ?? ('PO-'.$order->id)));
            $orderedMilli = (int) ($ls->ordered_milli ?? 0);
            $receivedMilli = (int) ($ds->received_milli ?? 0);
            $returnedMilli = (int) ($ds->returned_milli ?? 0);
            $linesCount = (int) ($ls->lines_count ?? 0);

            $row = [
                'id' => (int) $order->id,
                'code' => $code,
                'supplier_id' => (int) $order->supplier_id,
                'supplier_code' => $order->supplier_code,
                'supplier_name' => $order->supplier_name,
                'creator_name' => $order->creator_name ?? '—',
                'status' => (string) $order->status,
                'status_label' => PurchaseOrderService::STATUS_LABELS[$order->status] ?? (string) $order->status,
                'due_on' => $order->due_on,
                'note' => $order->note,
                'created_at' => (string) $order->created_at,
                'lines_count' => $linesCount,
                'ordered_milli' => $orderedMilli,
                'received_milli' => $receivedMilli,
                'returned_milli' => $returnedMilli,
            ];

            $totals['orders_count']++;
            $totals['ordered_milli'] += $orderedMilli;
            $totals['received_milli'] += $receivedMilli;
            $totals['returned_milli'] += $returnedMilli;

            if ($canViewFinance) {
                $discount = (int) ($order->discount_amount ?? ($meta['discount_amount'] ?? 0));
                $shipping = (int) ($order->shipping_cost ?? ($meta['shipping_cost'] ?? 0));
                $shippingAlloc = (string) ($meta['shipping_allocation'] ?? 'allocate');
                $linesCost = (int) ($ls->lines_cost ?? 0);
                $grandTotal = (int) ($meta['grand_total'] ?? ($shippingAlloc === 'separate' ? $linesCost + $shipping : $linesCost));
                $receivedValue = (int) ($ds->received_value ?? 0);
                $returnedValue = (int) ($ds->returned_value ?? 0);

                $row['discount_amount'] = $discount;
                $row['shipping_cost'] = $shipping;
                $row['grand_total'] = $grandTotal;
                $row['received_value'] = $receivedValue;
                $row['returned_value'] = $returnedValue;

                $totals['grand_total'] += $grandTotal;
                $totals['received_value'] += $receivedValue;
                $totals['returned_value'] += $returnedValue;
            }

            $rows[] = $row;
        }

        return [
            'orders' => collect($rows),
            'totals' => $totals,
        ];
    }

    /**
     * C06.16: Build CSV export rows; hides all monetary columns when !$canViewFinance.
     *
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, header: list<string>, rows: list<list<string|int>>}
     */
    public function exportCsvRows(array $filters, bool $canViewFinance): array
    {
        $history = $this->history($filters, $canViewFinance);

        $header = [
            'Mã đơn mua',
            'Mã NCC',
            'Nhà cung cấp',
            'Ngày tạo',
            'Trạng thái',
            'Số dòng hàng',
            'Tổng lượng đặt',
            'Tổng lượng đã nhận',
            'Tổng lượng trả hàng',
        ];

        if ($canViewFinance) {
            $header = array_merge($header, [
                'Chiết khấu (VND)',
                'Phí vận chuyển (VND)',
                'Tổng giá trị đặt (VND)',
                'Giá trị đã nhận (VND)',
                'Giá trị trả hàng (VND)',
            ]);
        }

        $csvRows = [];
        foreach ($history['orders'] as $order) {
            $line = [
                $order['code'],
                (string) $order['supplier_code'],
                (string) $order['supplier_name'],
                (string) $order['created_at'],
                (string) $order['status_label'],
                (int) $order['lines_count'],
                InventoryService::milliToDecimal((int) $order['ordered_milli']),
                InventoryService::milliToDecimal((int) $order['received_milli']),
                InventoryService::milliToDecimal((int) $order['returned_milli']),
            ];

            if ($canViewFinance) {
                $line = array_merge($line, [
                    (int) ($order['discount_amount'] ?? 0),
                    (int) ($order['shipping_cost'] ?? 0),
                    (int) ($order['grand_total'] ?? 0),
                    (int) ($order['received_value'] ?? 0),
                    (int) ($order['returned_value'] ?? 0),
                ]);
            }

            $csvRows[] = $line;
        }

        return [
            'filename' => 'bao-cao-mua-hang-'.now()->format('Ymd').'.csv',
            'header' => $header,
            'rows' => $csvRows,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyTotals(bool $canViewFinance): array
    {
        $totals = [
            'orders_count' => 0,
            'ordered_milli' => 0,
            'received_milli' => 0,
            'returned_milli' => 0,
        ];
        if ($canViewFinance) {
            $totals['grand_total'] = 0;
            $totals['received_value'] = 0;
            $totals['returned_value'] = 0;
        }

        return $totals;
    }
}
