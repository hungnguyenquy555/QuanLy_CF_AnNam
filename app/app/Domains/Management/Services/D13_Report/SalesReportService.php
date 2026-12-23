<?php

namespace App\Domains\Management\Services\D13_Report;

use App\Domains\Shared\RbacService;
use App\Support\OrderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D13.01..D13.12 — Báo cáo doanh thu & bán hàng (CHỈ ĐỌC).
 *
 * Định nghĩa khớp 100% với D12 (DashboardSalesService) & OrderLedger:
 * - Doanh thu ghi nhận theo `orders.completed_at` tại múi giờ `Asia/Ho_Chi_Minh`.
 * - Loại bỏ hoàn toàn đơn demo (`orders.is_demo = true`).
 * - Doanh thu đơn = tổng `order_items.line_total` (batch confirmed, item != cancelled) - giảm giá (`discount_amount + points_discount`, tối đa bằng tạm tính).
 * - Doanh thu thuần = tổng doanh thu đơn - `refunds.revenue_adjustment` (phiếu hoàn `status = 'succeeded'` hoặc null, theo `refunds.created_at`).
 * - Phí giao hàng, phụ thu, thuế, cọc đặt bàn không cộng vào doanh thu bán hàng (chỉ hiển thị tham chiếu riêng nếu cần).
 */
final class SalesReportService
{
    /**
     * Tải toàn bộ dữ liệu gốc một lần (không N+1) để tái sử dụng cho nhiều chiều báo cáo.
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array{orders: Collection<int, object>, lines: Collection<int, object>, refunds: Collection<int, object>, returned_by_line: array<int, int>, staff_names: array<int, string>, branches: array<int, string>, area_by_session: array<int, string>}
     */
    public function load(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $orderCols = [
            'o.id', 'o.channel', 'o.status', 'o.discount_amount', 'o.completed_at', 'o.created_at', 'o.table_session_id',
        ];
        foreach (['source', 'branch_id', 'waiter_id', 'customer_id', 'points_discount', 'member_card_discount', 'surcharge_amount', 'tax_amount', 'delivery_fee', 'voucher_id', 'voucher_discount'] as $col) {
            if (ReportScope::hasColumn('orders', $col)) {
                $orderCols[] = 'o.'.$col;
            }
        }

        $orders = ReportScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'completed')
            ->whereBetween('o.completed_at', [$from, $to])
            ->orderBy('o.id')
            ->get($orderCols);

        $orderIds = $orders->pluck('id')->all();

        $batchesByOrder = collect();
        $lines = collect();

        if ($orderIds !== []) {
            $batchCols = ['id', 'order_id'];
            if (ReportScope::hasColumn('order_batches', 'confirmed_by')) {
                $batchCols[] = 'confirmed_by';
            }
            if (ReportScope::hasColumn('order_batches', 'source')) {
                $batchCols[] = 'source';
            }

            $batchesByOrder = DB::table('order_batches')
                ->whereIntegerInRaw('order_id', $orderIds)
                ->where('status', 'confirmed')
                ->orderBy('id')
                ->get($batchCols)
                ->groupBy('order_id');

            $itemCols = [
                'i.id', 'b.order_id', 'i.product_id', 'i.product_size_id', 'i.name_snapshot', 'i.size_name_snapshot',
                'i.unit_price', 'i.quantity', 'i.line_total', 'i.topping_ids',
                'p.category_id as product_category_id', 'p.category as product_category_name',
                'c.name as category_table_name',
            ];
            foreach (['discount_allocated', 'cogs_amount', 'category_id_snapshot', 'category_name_snapshot', 'reprepare_count', 'started_by', 'served_by'] as $col) {
                if (ReportScope::hasColumn('order_items', $col)) {
                    $itemCols[] = 'i.'.$col;
                }
            }

            $lines = DB::table('order_items as i')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->whereIntegerInRaw('b.order_id', $orderIds)
                ->where('b.status', 'confirmed')
                ->where('i.status', '!=', 'cancelled')
                ->orderBy('i.id')
                ->get($itemCols);
        }

        $defaultBranchId = ReportScope::defaultBranchId();
        $linesByOrder = $lines->groupBy('order_id');

        foreach ($orders as $order) {
            $orderLines = $linesByOrder->get($order->id, collect());
            $subtotal = (int) $orderLines->sum('line_total');
            $orderDiscount = (int) $order->discount_amount + (int) ($order->points_discount ?? 0) + (int) ($order->member_card_discount ?? 0);
            $allocatedSum = (int) $orderLines->sum(fn (object $l): int => (int) ($l->discount_allocated ?? 0));

            if ($orderDiscount === 0 && $allocatedSum > 0) {
                $discount = min($allocatedSum, $subtotal);
            } else {
                $discount = min($orderDiscount, $subtotal);
            }

            $useStoredAllocation = $discount > 0 && $allocatedSum === $discount;
            $shares = $useStoredAllocation ? [] : OrderLedger::allocateDiscount($orderLines, $discount);

            $confirmedBatches = $batchesByOrder->get($order->id, collect());
            $firstBatch = $confirmedBatches->first();

            // D13.07: 1 người phụ trách chính mỗi đơn (waiter_id ưu tiên, fallback confirmed_by), không cộng trùng vai trò.
            $primaryStaffId = ! empty($order->waiter_id)
                ? (int) $order->waiter_id
                : (! empty($firstBatch?->confirmed_by) ? (int) $firstBatch->confirmed_by : null);

            $resolvedSource = ! empty($order->source)
                ? (string) $order->source
                : (! empty($firstBatch?->source) ? (string) $firstBatch->source : 'pos');

            $resolvedBranchId = ! empty($order->branch_id) ? (int) $order->branch_id : $defaultBranchId;
            $at = CarbonImmutable::parse((string) ($order->completed_at ?? $order->created_at), ReportScope::TIMEZONE)
                ->setTimezone(ReportScope::TIMEZONE);

            foreach ($orderLines as $line) {
                $share = $useStoredAllocation
                    ? (int) ($line->discount_allocated ?? 0)
                    : ($shares[(int) $line->id] ?? 0);
                $line->discount_share = $share;
                $line->net = (int) $line->line_total - $share;
                $line->completed_at = $order->completed_at;
                $line->at = $at;
                $line->resolved_category = $this->resolveCategoryName($line);
                $line->resolved_branch_id = $resolvedBranchId;
                $line->resolved_channel = (string) $order->channel;
                $line->resolved_source = $resolvedSource;
            }

            $order->subtotal = $subtotal;
            $order->discount = $discount;
            $order->revenue = $subtotal - $discount;
            $order->at = $at;
            $order->primary_staff_id = $primaryStaffId;
            $order->resolved_source = $resolvedSource;
            $order->resolved_branch_id = $resolvedBranchId;
        }

        $refundCols = [
            'r.id', 'r.order_id', 'r.order_item_id', 'r.method', 'r.amount', 'r.revenue_adjustment',
            'r.status', 'r.reason', 'r.created_at', 'o.channel', 'o.table_session_id',
        ];
        foreach (['source', 'branch_id', 'waiter_id'] as $col) {
            if (ReportScope::hasColumn('orders', $col)) {
                $refundCols[] = 'o.'.$col;
            }
        }

        $refunds = ReportScope::applyOrderScope(
            DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id'),
            $filters
        )
            ->where(fn ($q) => $q->where('r.status', 'succeeded')->orWhereNull('r.status'))
            ->whereBetween('r.created_at', [$from, $to])
            ->orderBy('r.id')
            ->get($refundCols);

        // Nạp thông tin nhân viên phụ trách đơn cho cả refund (nếu đơn gốc nằm ngoài kỳ) không N+1
        $refundOrderIds = $refunds->pluck('order_id')->diff($orderIds)->unique()->values()->all();
        $refundBatches = $refundOrderIds !== []
            ? DB::table('order_batches')
                ->whereIntegerInRaw('order_id', $refundOrderIds)
                ->where('status', 'confirmed')
                ->orderBy('id')
                ->get(['order_id', 'confirmed_by', 'source'])
                ->groupBy('order_id')
            : collect();
        $ordersKeyed = $orders->keyBy('id');

        foreach ($refunds as $refund) {
            $refund->at = CarbonImmutable::parse((string) $refund->created_at, ReportScope::TIMEZONE)->setTimezone(ReportScope::TIMEZONE);
            $origOrder = $ordersKeyed->get($refund->order_id);
            if ($origOrder) {
                $refund->primary_staff_id = $origOrder->primary_staff_id;
                $refund->resolved_source = $origOrder->resolved_source;
                $refund->resolved_branch_id = $origOrder->resolved_branch_id;
            } else {
                $fb = $refundBatches->get($refund->order_id, collect())->first();
                $refund->primary_staff_id = ! empty($refund->waiter_id)
                    ? (int) $refund->waiter_id
                    : (! empty($fb?->confirmed_by) ? (int) $fb->confirmed_by : null);
                $refund->resolved_source = ! empty($refund->source) ? (string) $refund->source : (! empty($fb?->source) ? (string) $fb->source : 'pos');
                $refund->resolved_branch_id = ! empty($refund->branch_id) ? (int) $refund->branch_id : $defaultBranchId;
            }
        }

        // Nạp tên nhân viên, chi nhánh và khu vực bàn bằng batch query
        $staffIds = $orders->pluck('primary_staff_id')
            ->merge($refunds->pluck('primary_staff_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $staffNames = $staffIds !== []
            ? DB::table('users')->whereIn('id', $staffIds)->pluck('name', 'id')->map(fn ($v): string => (string) $v)->all()
            : [];

        $branches = DB::table('branches')->pluck('name', 'id')->map(fn ($v): string => (string) $v)->all();

        $sessionIds = $orders->pluck('table_session_id')
            ->merge($refunds->pluck('table_session_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $areaBySession = [];
        if ($sessionIds !== []) {
            $areaRows = DB::table('table_sessions as ts')
                ->join('cafe_tables as ct', 'ct.id', '=', 'ts.cafe_table_id')
                ->leftJoin('areas as a', 'a.id', '=', 'ct.area_id')
                ->whereIntegerInRaw('ts.id', $sessionIds)
                ->get(['ts.id as session_id', 'ct.area as table_area', 'a.name as area_name']);
            foreach ($areaRows as $row) {
                $areaName = trim((string) ($row->area_name ?: $row->table_area ?: ''));
                $areaBySession[(int) $row->session_id] = $areaName !== '' ? $areaName : 'Khu vực chung';
            }
        }

        $returnedByLine = $this->returnedQuantities($lines, $to);

        return [
            'orders' => $orders,
            'lines' => $lines,
            'refunds' => $refunds,
            'returned_by_line' => $returnedByLine,
            'staff_names' => $staffNames,
            'branches' => $branches,
            'area_by_session' => $areaBySession,
        ];
    }

    /**
     * Tổng hợp KPI bán hàng khớp 100% D12.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int|null>
     */
    public function summary(array $data): array
    {
        $orders = $data['orders'];
        $lines = $data['lines'];
        $refunds = $data['refunds'];

        $gross = (int) $orders->sum('subtotal');
        $discounts = (int) $orders->sum('discount');
        $revenueRefunds = (int) $refunds->sum('revenue_adjustment');
        $netRevenue = $gross - $discounts - $revenueRefunds;
        $completed = $orders->count();
        $returned = (int) array_sum($data['returned_by_line']);
        $sold = (int) $lines->sum('quantity');

        return [
            'gross' => $gross,
            'discounts' => $discounts,
            'revenue_refunds' => $revenueRefunds,
            'refund_amount_total' => (int) $refunds->sum('amount'),
            'net_revenue' => $netRevenue,
            'completed_orders' => $completed,
            'average_order_value' => $completed > 0 ? intdiv($netRevenue, $completed) : null,
            'items_sold' => $sold - $returned,
            'items_returned' => $returned,
            'surcharge_total' => (int) $orders->sum(fn (object $o): int => (int) ($o->surcharge_amount ?? 0)),
            'tax_total' => (int) $orders->sum(fn (object $o): int => (int) ($o->tax_amount ?? 0)),
            'delivery_fee_total' => (int) $orders->sum(fn (object $o): int => (int) ($o->delivery_fee ?? 0)),
        ];
    }

    /**
     * D13.01 — Doanh thu thuần theo ngày kinh doanh.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{date: string, label: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>
     */
    public function byDay(array $data, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $buckets = [];
        for ($d = $from->startOfDay(); $d->lte($to); $d = $d->addDay()) {
            $key = $d->toDateString();
            $buckets[$key] = [
                'date' => $key,
                'label' => $d->format('d/m/Y'),
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
        }

        foreach ($data['orders'] as $order) {
            $key = $order->at->toDateString();
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['orders']++;
            $buckets[$key]['gross'] += (int) $order->subtotal;
            $buckets[$key]['discounts'] += (int) $order->discount;
            $buckets[$key]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $key = $refund->at->toDateString();
            if (! isset($buckets[$key])) {
                continue;
            }
            $adj = (int) $refund->revenue_adjustment;
            $buckets[$key]['refunds'] += $adj;
            $buckets[$key]['net_revenue'] -= $adj;
        }

        return array_values($buckets);
    }

    /**
     * D13.02 — Doanh thu theo tuần (Thứ Hai – Chủ Nhật).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{week_key: string, label: string, from: string, to: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>
     */
    public function byWeek(array $data, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $weeks = [];
        $cursor = $from->startOfWeek(CarbonImmutable::MONDAY);
        $endWeek = $to->startOfWeek(CarbonImmutable::MONDAY);

        while ($cursor->lte($endWeek)) {
            $key = $cursor->format('o-\WW');
            $sunday = $cursor->endOfWeek(CarbonImmutable::SUNDAY);
            $weeks[$key] = [
                'week_key' => $key,
                'label' => 'Tuần '.$cursor->format('W/o').' ('.$cursor->format('d/m').'–'.$sunday->format('d/m').')',
                'from' => $cursor->toDateString(),
                'to' => $sunday->toDateString(),
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
            $cursor = $cursor->addWeek();
        }

        foreach ($data['orders'] as $order) {
            $key = $order->at->format('o-\WW');
            if (! isset($weeks[$key])) {
                continue;
            }
            $weeks[$key]['orders']++;
            $weeks[$key]['gross'] += (int) $order->subtotal;
            $weeks[$key]['discounts'] += (int) $order->discount;
            $weeks[$key]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $key = $refund->at->format('o-\WW');
            if (! isset($weeks[$key])) {
                continue;
            }
            $adj = (int) $refund->revenue_adjustment;
            $weeks[$key]['refunds'] += $adj;
            $weeks[$key]['net_revenue'] -= $adj;
        }

        return array_values($weeks);
    }

    /**
     * D13.03 — Doanh thu theo tháng, kèm so sánh kỳ tháng liền trước.
     *
     * @param  array<string, mixed>  $data
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return list<array{month: string, label: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int, prev_month: string, prev_net_revenue: int, diff: int, change_bp: int|null, change_label: string}>
     */
    public function byMonth(array $data, CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $months = [];
        for ($m = $from->startOfMonth(); $m->lte($to->startOfMonth()); $m = $m->addMonthNoOverflow()) {
            $key = $m->format('Y-m');
            $months[$key] = [
                'month' => $key,
                'label' => $m->format('m/Y'),
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
        }

        foreach ($data['orders'] as $order) {
            $key = $order->at->format('Y-m');
            if (! isset($months[$key])) {
                continue;
            }
            $months[$key]['orders']++;
            $months[$key]['gross'] += (int) $order->subtotal;
            $months[$key]['discounts'] += (int) $order->discount;
            $months[$key]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $key = $refund->at->format('Y-m');
            if (! isset($months[$key])) {
                continue;
            }
            $adj = (int) $refund->revenue_adjustment;
            $months[$key]['refunds'] += $adj;
            $months[$key]['net_revenue'] -= $adj;
        }

        // Tải tháng liền trước của tháng đầu tiên trong 1 truy vấn duy nhất
        $firstMonth = $from->startOfMonth();
        $prevFirst = $firstMonth->subMonthNoOverflow();
        $prevFirstData = $this->load($prevFirst->startOfMonth(), $prevFirst->endOfMonth(), $filters);
        $prevNetByMonth = [
            $prevFirst->format('Y-m') => $this->summary($prevFirstData)['net_revenue'],
        ];
        foreach ($months as $key => $row) {
            $prevNetByMonth[$key] = $row['net_revenue'];
        }

        $result = [];
        foreach ($months as $key => $row) {
            $prevKey = CarbonImmutable::createFromFormat('Y-m-d', $key.'-01', ReportScope::TIMEZONE)
                ->subMonthNoOverflow()
                ->format('Y-m');
            $prevNet = $prevNetByMonth[$prevKey] ?? 0;
            $diff = $row['net_revenue'] - $prevNet;
            $bp = ReportScope::growthBasisPoints($row['net_revenue'], $prevNet);
            $result[] = $row + [
                'prev_month' => $prevKey,
                'prev_net_revenue' => $prevNet,
                'diff' => $diff,
                'change_bp' => $bp,
                'change_label' => $bp === null ? 'Không xác định (kỳ gốc = 0)' : ReportScope::formatBp($bp, true),
            ];
        }

        return $result;
    }

    /**
     * D13.04 — Doanh thu theo quý.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{quarter: string, label: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>
     */
    public function byQuarter(array $data, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $quarters = [];
        $cursor = $from->firstOfQuarter();
        $endQ = $to->firstOfQuarter();

        while ($cursor->lte($endQ)) {
            $qNum = (int) $cursor->quarter;
            $key = $cursor->format('Y').'-Q'.$qNum;
            $quarters[$key] = [
                'quarter' => $key,
                'label' => 'Quý '.$qNum.'/'.$cursor->format('Y'),
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
            $cursor = $cursor->addMonthsNoOverflow(3);
        }

        foreach ($data['orders'] as $order) {
            $key = $order->at->format('Y').'-Q'.$order->at->quarter;
            if (! isset($quarters[$key])) {
                continue;
            }
            $quarters[$key]['orders']++;
            $quarters[$key]['gross'] += (int) $order->subtotal;
            $quarters[$key]['discounts'] += (int) $order->discount;
            $quarters[$key]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $key = $refund->at->format('Y').'-Q'.$refund->at->quarter;
            if (! isset($quarters[$key])) {
                continue;
            }
            $adj = (int) $refund->revenue_adjustment;
            $quarters[$key]['refunds'] += $adj;
            $quarters[$key]['net_revenue'] -= $adj;
        }

        return array_values($quarters);
    }

    /**
     * D13.05 — Doanh thu theo năm, kèm chi tiết đủ 12 tháng mỗi năm.
     *
     * @param  array<string, mixed>  $data
     * @return array{years: list<array<string, mixed>>, months_12: list<array<string, mixed>>}
     */
    public function byYear(array $data, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $years = [];
        $months12 = [];
        $startYear = (int) $from->format('Y');
        $endYear = (int) $to->format('Y');

        for ($y = $startYear; $y <= $endYear; $y++) {
            $years[(string) $y] = [
                'year' => (string) $y,
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
            for ($m = 1; $m <= 12; $m++) {
                $ym = sprintf('%04d-%02d', $y, $m);
                $months12[$ym] = [
                    'year' => (string) $y,
                    'month' => $ym,
                    'label' => sprintf('%02d/%04d', $m, $y),
                    'orders' => 0,
                    'gross' => 0,
                    'discounts' => 0,
                    'refunds' => 0,
                    'net_revenue' => 0,
                ];
            }
        }

        foreach ($data['orders'] as $order) {
            $y = $order->at->format('Y');
            $ym = $order->at->format('Y-m');
            if (isset($years[$y])) {
                $years[$y]['orders']++;
                $years[$y]['gross'] += (int) $order->subtotal;
                $years[$y]['discounts'] += (int) $order->discount;
                $years[$y]['net_revenue'] += (int) $order->revenue;
            }
            if (isset($months12[$ym])) {
                $months12[$ym]['orders']++;
                $months12[$ym]['gross'] += (int) $order->subtotal;
                $months12[$ym]['discounts'] += (int) $order->discount;
                $months12[$ym]['net_revenue'] += (int) $order->revenue;
            }
        }

        foreach ($data['refunds'] as $refund) {
            $y = $refund->at->format('Y');
            $ym = $refund->at->format('Y-m');
            $adj = (int) $refund->revenue_adjustment;
            if (isset($years[$y])) {
                $years[$y]['refunds'] += $adj;
                $years[$y]['net_revenue'] -= $adj;
            }
            if (isset($months12[$ym])) {
                $months12[$ym]['refunds'] += $adj;
                $months12[$ym]['net_revenue'] -= $adj;
            }
        }

        return [
            'years' => array_values($years),
            'months_12' => array_values($months12),
        ];
    }

    /**
     * D13.06 — Doanh thu theo khung giờ (chỉ rõ mốc thời gian dùng để nhóm).
     *
     * @param  array<string, mixed>  $data
     * @return array{timestamp_basis: string, rows: list<array{hour: int, label: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>}
     */
    public function byHour(array $data): array
    {
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[$h] = [
                'hour' => $h,
                'label' => sprintf('%02d:00–%02d:59', $h, $h),
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
        }

        foreach ($data['orders'] as $order) {
            $h = (int) $order->at->format('G');
            $hours[$h]['orders']++;
            $hours[$h]['gross'] += (int) $order->subtotal;
            $hours[$h]['discounts'] += (int) $order->discount;
            $hours[$h]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $h = (int) $refund->at->format('G');
            $adj = (int) $refund->revenue_adjustment;
            $hours[$h]['refunds'] += $adj;
            $hours[$h]['net_revenue'] -= $adj;
        }

        return [
            'timestamp_basis' => 'orders.completed_at (múi giờ '.ReportScope::TIMEZONE.', fallback created_at nếu trống)',
            'rows' => array_values($hours),
        ];
    }

    /**
     * D13.07 — Doanh thu theo nhân viên (1 người phụ trách chính mỗi đơn: waiter_id hoặc confirmed_by fallback).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{staff_id: int|null, staff_name: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>
     */
    public function byStaff(array $data): array
    {
        $staffNames = $data['staff_names'];
        $groups = [];

        $ensure = function (?int $staffId) use (&$groups, $staffNames): string {
            $key = $staffId !== null ? (string) $staffId : 'unassigned';
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'staff_id' => $staffId,
                    'staff_name' => $staffId !== null ? ($staffNames[$staffId] ?? 'Nhân viên #'.$staffId) : 'Chưa gắn nhân viên',
                    'orders' => 0,
                    'gross' => 0,
                    'discounts' => 0,
                    'refunds' => 0,
                    'net_revenue' => 0,
                ];
            }

            return $key;
        };

        foreach ($data['orders'] as $order) {
            $key = $ensure($order->primary_staff_id);
            $groups[$key]['orders']++;
            $groups[$key]['gross'] += (int) $order->subtotal;
            $groups[$key]['discounts'] += (int) $order->discount;
            $groups[$key]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $key = $ensure($refund->primary_staff_id);
            $adj = (int) $refund->revenue_adjustment;
            $groups[$key]['refunds'] += $adj;
            $groups[$key]['net_revenue'] -= $adj;
        }

        $rows = array_values($groups);
        usort($rows, fn (array $a, array $b): int => [$b['net_revenue'], $b['orders'], $a['staff_name']] <=> [$a['net_revenue'], $a['orders'], $b['staff_name']]);

        return $rows;
    }

    /**
     * D13.08 — Doanh thu theo sản phẩm (đã phân bổ giảm giá và trừ số lượng dòng bị hoàn).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{product_id: int, name: string, category: string, quantity: int, returned_quantity: int, net_quantity: int, gross: int, discount: int, net_revenue: int, line_ids: list<int>}>
     */
    public function byProduct(array $data): array
    {
        $returned = $data['returned_by_line'];
        $rows = [];

        foreach ($data['lines'] as $line) {
            $pid = (int) $line->product_id;
            if (! isset($rows[$pid])) {
                $rows[$pid] = [
                    'product_id' => $pid,
                    'name' => (string) $line->name_snapshot,
                    'category' => (string) $line->resolved_category,
                    'quantity' => 0,
                    'returned_quantity' => 0,
                    'net_quantity' => 0,
                    'gross' => 0,
                    'discount' => 0,
                    'net_revenue' => 0,
                    'line_ids' => [],
                ];
            }
            $qty = (int) $line->quantity;
            $ret = $returned[(int) $line->id] ?? 0;
            $rows[$pid]['name'] = (string) $line->name_snapshot;
            $rows[$pid]['quantity'] += $qty;
            $rows[$pid]['returned_quantity'] += $ret;
            $rows[$pid]['net_quantity'] += ($qty - $ret);
            $rows[$pid]['gross'] += (int) $line->line_total;
            $rows[$pid]['discount'] += (int) $line->discount_share;
            $rows[$pid]['net_revenue'] += (int) $line->net;
            $rows[$pid]['line_ids'][] = (int) $line->id;
        }

        $list = array_values($rows);
        usort($list, fn (array $a, array $b): int => [$b['net_revenue'], $b['net_quantity'], $a['name']] <=> [$a['net_revenue'], $a['net_quantity'], $b['name']]);

        return $list;
    }

    /**
     * D13.09 — Doanh thu theo danh mục (snapshot tại thời điểm bán).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{category: string, quantity: int, gross: int, discount: int, net_revenue: int}>
     */
    public function byCategory(array $data): array
    {
        $returned = $data['returned_by_line'];
        $groups = [];

        foreach ($data['lines'] as $line) {
            $cat = (string) $line->resolved_category;
            if (! isset($groups[$cat])) {
                $groups[$cat] = [
                    'category' => $cat,
                    'quantity' => 0,
                    'gross' => 0,
                    'discount' => 0,
                    'net_revenue' => 0,
                ];
            }
            $qty = (int) $line->quantity - ($returned[(int) $line->id] ?? 0);
            $groups[$cat]['quantity'] += $qty;
            $groups[$cat]['gross'] += (int) $line->line_total;
            $groups[$cat]['discount'] += (int) $line->discount_share;
            $groups[$cat]['net_revenue'] += (int) $line->net;
        }

        $list = array_values($groups);
        usort($list, fn (array $a, array $b): int => [$b['net_revenue'], $a['category']] <=> [$a['net_revenue'], $b['category']]);

        return $list;
    }

    /**
     * D13.10 — Doanh thu theo kênh bán và theo nguồn đơn (hai chiều tách biệt, không cộng trùng QR + tại bàn).
     *
     * @param  array<string, mixed>  $data
     * @return array{channels: list<array{channel: string, label: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>, sources: list<array{source: string, label: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>}
     */
    public function byChannelAndSource(array $data): array
    {
        $channels = [];
        foreach (ReportScope::CHANNELS as $code => $label) {
            $channels[$code] = [
                'channel' => $code,
                'label' => $label,
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
        }

        $sources = [];
        foreach (ReportScope::SOURCES as $code => $label) {
            $sources[$code] = [
                'source' => $code,
                'label' => $label,
                'orders' => 0,
                'gross' => 0,
                'discounts' => 0,
                'refunds' => 0,
                'net_revenue' => 0,
            ];
        }

        foreach ($data['orders'] as $order) {
            $ch = (string) $order->channel;
            if (! isset($channels[$ch])) {
                $channels[$ch] = ['channel' => $ch, 'label' => $ch, 'orders' => 0, 'gross' => 0, 'discounts' => 0, 'refunds' => 0, 'net_revenue' => 0];
            }
            $channels[$ch]['orders']++;
            $channels[$ch]['gross'] += (int) $order->subtotal;
            $channels[$ch]['discounts'] += (int) $order->discount;
            $channels[$ch]['net_revenue'] += (int) $order->revenue;

            $src = (string) $order->resolved_source;
            if (! isset($sources[$src])) {
                $sources[$src] = ['source' => $src, 'label' => $src, 'orders' => 0, 'gross' => 0, 'discounts' => 0, 'refunds' => 0, 'net_revenue' => 0];
            }
            $sources[$src]['orders']++;
            $sources[$src]['gross'] += (int) $order->subtotal;
            $sources[$src]['discounts'] += (int) $order->discount;
            $sources[$src]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $adj = (int) $refund->revenue_adjustment;
            $ch = (string) $refund->channel;
            if (! isset($channels[$ch])) {
                $channels[$ch] = ['channel' => $ch, 'label' => $ch, 'orders' => 0, 'gross' => 0, 'discounts' => 0, 'refunds' => 0, 'net_revenue' => 0];
            }
            $channels[$ch]['refunds'] += $adj;
            $channels[$ch]['net_revenue'] -= $adj;

            $src = (string) $refund->resolved_source;
            if (! isset($sources[$src])) {
                $sources[$src] = ['source' => $src, 'label' => $src, 'orders' => 0, 'gross' => 0, 'discounts' => 0, 'refunds' => 0, 'net_revenue' => 0];
            }
            $sources[$src]['refunds'] += $adj;
            $sources[$src]['net_revenue'] -= $adj;
        }

        return [
            'channels' => array_values($channels),
            'sources' => array_values(array_filter($sources, fn (array $r): bool => $r['orders'] > 0 || $r['refunds'] !== 0)),
        ];
    }

    /**
     * D13.11 — Doanh thu theo khu vực bàn (có nhóm "Không gắn bàn").
     *
     * @param  array<string, mixed>  $data
     * @return list<array{area: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>
     */
    public function byArea(array $data): array
    {
        $areaMap = $data['area_by_session'];
        $groups = [];

        $resolve = fn (?int $sessionId): string => $sessionId !== null
            ? ($areaMap[$sessionId] ?? 'Không gắn bàn')
            : 'Không gắn bàn';

        foreach ($data['orders'] as $order) {
            $area = $resolve($order->table_session_id !== null ? (int) $order->table_session_id : null);
            if (! isset($groups[$area])) {
                $groups[$area] = ['area' => $area, 'orders' => 0, 'gross' => 0, 'discounts' => 0, 'refunds' => 0, 'net_revenue' => 0];
            }
            $groups[$area]['orders']++;
            $groups[$area]['gross'] += (int) $order->subtotal;
            $groups[$area]['discounts'] += (int) $order->discount;
            $groups[$area]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $area = $resolve($refund->table_session_id !== null ? (int) $refund->table_session_id : null);
            if (! isset($groups[$area])) {
                $groups[$area] = ['area' => $area, 'orders' => 0, 'gross' => 0, 'discounts' => 0, 'refunds' => 0, 'net_revenue' => 0];
            }
            $adj = (int) $refund->revenue_adjustment;
            $groups[$area]['refunds'] += $adj;
            $groups[$area]['net_revenue'] -= $adj;
        }

        $list = array_values($groups);
        usort($list, fn (array $a, array $b): int => [$b['net_revenue'], $a['area']] <=> [$a['net_revenue'], $b['area']]);

        return $list;
    }

    /**
     * D13.12 — Doanh thu theo chi nhánh (lọc trong phạm vi chi nhánh người dùng có quyền).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{branch_id: int|null, branch_name: string, orders: int, gross: int, discounts: int, refunds: int, net_revenue: int}>
     */
    public function byBranch(array $data, object $user): array
    {
        $branchNames = $data['branches'];
        $groups = [];
        $allowed = [];

        foreach ($data['orders'] as $order) {
            $bid = $order->resolved_branch_id;
            if ($bid !== null && ! ($allowed[$bid] ??= RbacService::canAccessBranch($bid, $user))) {
                continue;
            }
            $key = $bid !== null ? (string) $bid : 'none';
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'branch_id' => $bid,
                    'branch_name' => $bid !== null ? ($branchNames[$bid] ?? 'Cơ sở #'.$bid) : 'Cơ sở mặc định',
                    'orders' => 0,
                    'gross' => 0,
                    'discounts' => 0,
                    'refunds' => 0,
                    'net_revenue' => 0,
                ];
            }
            $groups[$key]['orders']++;
            $groups[$key]['gross'] += (int) $order->subtotal;
            $groups[$key]['discounts'] += (int) $order->discount;
            $groups[$key]['net_revenue'] += (int) $order->revenue;
        }

        foreach ($data['refunds'] as $refund) {
            $bid = $refund->resolved_branch_id;
            if ($bid !== null && ! ($allowed[$bid] ??= RbacService::canAccessBranch($bid, $user))) {
                continue;
            }
            $key = $bid !== null ? (string) $bid : 'none';
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'branch_id' => $bid,
                    'branch_name' => $bid !== null ? ($branchNames[$bid] ?? 'Cơ sở #'.$bid) : 'Cơ sở mặc định',
                    'orders' => 0,
                    'gross' => 0,
                    'discounts' => 0,
                    'refunds' => 0,
                    'net_revenue' => 0,
                ];
            }
            $adj = (int) $refund->revenue_adjustment;
            $groups[$key]['refunds'] += $adj;
            $groups[$key]['net_revenue'] -= $adj;
        }

        $list = array_values($groups);
        usort($list, fn (array $a, array $b): int => [$b['net_revenue'], $a['branch_name']] <=> [$a['net_revenue'], $b['branch_name']]);

        return $list;
    }

    private function resolveCategoryName(object $line): string
    {
        $snapshot = trim((string) ($line->category_name_snapshot ?? ''));
        if ($snapshot !== '') {
            return $snapshot;
        }
        $catTable = trim((string) ($line->category_table_name ?? ''));
        if ($catTable !== '') {
            return $catTable;
        }
        $productCat = trim((string) ($line->product_category_name ?? ''));

        return $productCat !== '' ? $productCat : 'Chưa phân loại';
    }

    /**
     * @param  Collection<int, object>  $lines
     * @return array<int, int>
     */
    private function returnedQuantities(Collection $lines, CarbonImmutable $to): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $refundedItemIds = DB::table('refunds')
            ->whereIntegerInRaw('order_item_id', $lines->pluck('id'))
            ->where(fn ($q) => $q->where('status', 'succeeded')->orWhereNull('status'))
            ->where('created_at', '<=', $to)
            ->distinct()
            ->pluck('order_item_id')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        $result = [];
        foreach ($lines as $line) {
            if ($refundedItemIds->has((int) $line->id)) {
                $result[(int) $line->id] = (int) $line->quantity;
            }
        }

        return $result;
    }
}
