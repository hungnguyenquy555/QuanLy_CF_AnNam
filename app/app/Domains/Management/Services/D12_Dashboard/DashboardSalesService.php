<?php

namespace App\Domains\Management\Services\D12_Dashboard;

use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Support\OrderLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D12 — Số liệu bán hàng (D12.01..D12.06, D12.12, D12.13, D12.16, D12.18..D12.21). CHỈ ĐỌC.
 *
 * Định nghĩa thống nhất với báo cáo (ReportController / D13) và OrderLedger:
 * - Doanh thu được ghi nhận khi đơn hoàn tất (orders.completed_at), theo ngày kinh doanh tại múi giờ ứng dụng.
 * - Doanh thu đơn = tổng dòng đã xác nhận, chưa hủy − giảm giá (discount_amount + points_discount, tối đa bằng tạm tính),
 *   như OrderLedger::summary; giảm giá chia về từng dòng bằng OrderLedger::allocateDiscount.
 * - Doanh thu thuần = doanh thu đơn − phần hoàn tiền làm giảm doanh thu (refunds.revenue_adjustment) tính vào ngày hoàn.
 *   Tiền trả lại do khách trả thừa không phải doanh thu nên không trừ.
 * - Không tính phí giao hàng, phụ thu, thuế, cọc đặt bàn (orders.deposit_amount đã vào két qua cash_movements),
 *   góp vốn hay chuyển quỹ: các khoản đó không phải doanh thu bán hàng.
 * - Đơn demo luôn bị loại (orders.is_demo), như D09/D13.
 */
final class DashboardSalesService
{
    /**
     * Dữ liệu thô của một kỳ: đơn hoàn tất, các dòng hợp lệ (kèm doanh thu thuần từng dòng) và hoàn tiền trong kỳ.
     *
     * @param  array<string, mixed>  $filters
     * @return array{orders: Collection<int, object>, lines: Collection<int, object>, refunds: Collection<int, object>}
     */
    public function load(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $orders = DashboardScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'completed')
            ->whereBetween('o.completed_at', [$from, $to])
            ->orderBy('o.id')
            ->get(['o.id', 'o.channel', 'o.discount_amount', 'o.points_discount', 'o.member_card_discount', 'o.completed_at', 'o.table_session_id']);

        $lines = $orders->isEmpty() ? collect() : DB::table('order_items as i')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIntegerInRaw('b.order_id', $orders->pluck('id'))
            ->where('b.status', 'confirmed')
            ->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')
            ->get(['i.id', 'b.order_id', 'i.product_id', 'i.name_snapshot', 'i.quantity', 'i.line_total']);

        $linesByOrder = $lines->groupBy('order_id');
        foreach ($orders as $order) {
            $orderLines = $linesByOrder->get($order->id, collect());
            $subtotal = (int) $orderLines->sum('line_total');
            $discount = min((int) $order->discount_amount + (int) ($order->points_discount ?? 0) + (int) ($order->member_card_discount ?? 0), $subtotal);
            $shares = OrderLedger::allocateDiscount($orderLines, $discount);
            foreach ($orderLines as $line) {
                $line->net = (int) $line->line_total - ($shares[(int) $line->id] ?? 0);
                $line->completed_at = $order->completed_at;
            }
            $order->subtotal = $subtotal;
            $order->discount = $discount;
            $order->revenue = $subtotal - $discount;
            $order->at = CarbonImmutable::parse((string) $order->completed_at);
        }

        $refunds = DashboardScope::applyOrderScope(
            DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id'),
            $filters
        )
            ->where(fn ($q) => $q->where('r.status', 'succeeded')->orWhereNull('r.status'))
            ->whereBetween('r.created_at', [$from, $to])
            ->get(['r.id', 'r.order_id', 'r.order_item_id', 'r.method', 'r.amount', 'r.revenue_adjustment', 'r.created_at', 'o.channel']);

        return ['orders' => $orders, 'lines' => $lines, 'refunds' => $refunds];
    }

    /**
     * D12.01/D12.02/D12.06: doanh thu thuần và đơn hoàn tất của một kỳ.
     *
     * @param  array<string, mixed>  $filters
     * @return array{net_revenue: int, orders: int}
     */
    public function revenueBetween(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $data = $this->load($from, $to, $filters);

        return [
            'net_revenue' => (int) $data['orders']->sum('revenue') - (int) $data['refunds']->sum('revenue_adjustment'),
            'orders' => $data['orders']->count(),
        ];
    }

    /**
     * D12.01..D12.06: KPI bán hàng của kỳ đã nạp.
     *
     * @param  array{orders: Collection<int, object>, lines: Collection<int, object>, refunds: Collection<int, object>}  $data
     * @return array<string, int|null>
     */
    public function kpis(array $data, CarbonImmutable $to): array
    {
        $orders = $data['orders'];
        $lines = $data['lines'];
        $gross = (int) $orders->sum('subtotal');
        $discounts = (int) $orders->sum('discount');
        $revenueRefunds = (int) $data['refunds']->sum('revenue_adjustment');
        $netRevenue = $gross - $discounts - $revenueRefunds;
        $completed = $orders->count();

        $returnedQty = $this->returnedQuantities($lines, $to);
        $sold = (int) $lines->sum('quantity');
        $returned = (int) array_sum($returnedQty);

        $guestRows = $orders->whereNotNull('table_session_id')->isEmpty() ? collect() : DB::table('table_sessions')
            ->whereIn('id', $orders->pluck('table_session_id')->filter()->unique())
            ->whereNotNull('guests_count')
            ->pluck('guests_count', 'id');
        $guestOrders = $orders->filter(fn (object $order): bool => $order->table_session_id !== null && $guestRows->has($order->table_session_id))->count();

        return [
            'gross' => $gross,
            'discounts' => $discounts,
            'revenue_refunds' => $revenueRefunds,
            'net_revenue' => $netRevenue,
            'completed_orders' => $completed,
            'average_order_value' => $completed > 0 ? intdiv($netRevenue, $completed) : null,
            'items_sold' => $sold - $returned,
            'items_returned' => $returned,
            'guests' => $guestOrders > 0 ? (int) $guestRows->sum() : null,
            'guests_recorded_orders' => $guestOrders,
        ];
    }

    /**
     * D12.03: đơn hoàn tất / đang xử lý / đã hủy trong kỳ.
     *
     * @param  array<string, mixed>  $filters
     * @return array{completed: int, processing: int, cancelled: int}
     */
    public function orderStatusCounts(CarbonImmutable $from, CarbonImmutable $to, array $filters, int $completed): array
    {
        $processing = DashboardScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'open')->whereBetween('o.created_at', [$from, $to])->count();
        $cancelled = DashboardScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'cancelled')->whereBetween('o.updated_at', [$from, $to])->count();

        return ['completed' => $completed, 'processing' => $processing, 'cancelled' => $cancelled];
    }

    /**
     * D12.13: doanh thu thuần và số đơn theo khung, khung không bán = 0.
     *
     * @param  array{orders: Collection<int, object>, lines: Collection<int, object>, refunds: Collection<int, object>}  $data
     * @param  list<array{key: string, label: string, from: CarbonImmutable, to: CarbonImmutable}>  $buckets
     * @return list<array{key: string, label: string, revenue: int, orders: int}>
     */
    public function revenueSeries(array $data, array $buckets, string $granularity): array
    {
        $revenue = array_fill_keys(array_column($buckets, 'key'), 0);
        $orders = $revenue;
        foreach ($data['orders'] as $order) {
            $key = DashboardScope::bucketKey($order->at, $granularity);
            if (array_key_exists($key, $revenue)) {
                $revenue[$key] += (int) $order->revenue;
                $orders[$key]++;
            }
        }
        foreach ($data['refunds'] as $refund) {
            $key = DashboardScope::bucketKey(CarbonImmutable::parse((string) $refund->created_at), $granularity);
            if (array_key_exists($key, $revenue)) {
                $revenue[$key] -= (int) $refund->revenue_adjustment;
            }
        }

        return array_map(fn (array $bucket): array => [
            'key' => $bucket['key'],
            'label' => $bucket['label'],
            'revenue' => $revenue[$bucket['key']],
            'orders' => $orders[$bucket['key']],
        ], $buckets);
    }

    /**
     * Số lượng, doanh thu thuần theo món (dòng hợp lệ, trừ dòng đã hoàn).
     *
     * @param  Collection<int, object>  $lines
     * @return Collection<int, array{product_id: int, name: string, quantity: int, revenue: int, line_ids: list<int>}>
     */
    public function productTotals(Collection $lines, CarbonImmutable $to): Collection
    {
        $returned = $this->returnedQuantities($lines, $to);

        return $lines->groupBy('product_id')->map(function (Collection $rows, $productId) use ($returned): array {
            $returnedQty = (int) $rows->sum(fn (object $line): int => $returned[(int) $line->id] ?? 0);

            return [
                'product_id' => (int) $productId,
                'name' => (string) $rows->last()->name_snapshot,
                'quantity' => (int) $rows->sum('quantity') - $returnedQty,
                'revenue' => (int) $rows->sum('net'),
                'line_ids' => $rows->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ];
        })->values();
    }

    /**
     * D12.16: top món bán chạy theo số lượng hợp lệ hoặc doanh thu.
     *
     * @param  Collection<int, array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    public function topProducts(Collection $products, string $sort, int $limit = 10): array
    {
        $metric = $sort === 'revenue' ? 'revenue' : 'quantity';

        return $products
            ->filter(fn (array $row): bool => $row[$metric] > 0)
            ->sort(fn (array $a, array $b): int => [$b[$metric], $b['quantity'], $a['name']] <=> [$a[$metric], $a['quantity'], $b['name']])
            ->take($limit)
            ->map(fn (array $row): array => ['product_id' => $row['product_id'], 'name' => $row['name'], 'quantity' => $row['quantity'], 'revenue' => $row['revenue']])
            ->values()
            ->all();
    }

    /**
     * D12.18: món bán chậm trong kỳ (kể cả món không bán được), chỉ món đang mở bán, có trước cuối kỳ.
     *
     * @param  Collection<int, array<string, mixed>>  $products
     * @return list<array{product_id: int, name: string, quantity: int, revenue: int}>
     */
    public function slowProducts(Collection $products, CarbonImmutable $to, int $limit = 10): array
    {
        $sold = $products->keyBy('product_id');

        return DB::table('products')
            ->where('available', true)
            ->where('is_demo', false)
            ->whereNull('discontinued_at')
            ->where('created_at', '<=', $to)
            ->get(['id', 'name'])
            ->map(fn (object $product): array => [
                'product_id' => (int) $product->id,
                'name' => (string) $product->name,
                'quantity' => (int) ($sold[(int) $product->id]['quantity'] ?? 0),
                'revenue' => (int) ($sold[(int) $product->id]['revenue'] ?? 0),
            ])
            ->sort(fn (array $a, array $b): int => [$a['quantity'], $a['revenue'], $a['name']] <=> [$b['quantity'], $b['revenue'], $b['name']])
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * D12.19: số đơn và số khách thực ghi theo giờ hoàn tất đơn.
     *
     * @param  Collection<int, object>  $orders
     * @return list<array{hour: int, orders: int, guests: int}>
     */
    public function busyHours(Collection $orders): array
    {
        $guests = $orders->whereNotNull('table_session_id')->isEmpty() ? collect() : DB::table('table_sessions')
            ->whereIn('id', $orders->pluck('table_session_id')->filter()->unique())
            ->whereNotNull('guests_count')
            ->pluck('guests_count', 'id');

        $hours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hours[$hour] = ['hour' => $hour, 'orders' => 0, 'guests' => 0];
        }
        foreach ($orders as $order) {
            $hour = (int) $order->at->format('G');
            $hours[$hour]['orders']++;
            $hours[$hour]['guests'] += (int) ($order->table_session_id !== null ? ($guests[$order->table_session_id] ?? 0) : 0);
        }

        return array_values($hours);
    }

    /**
     * D12.20: tiền thực thu theo phương thức trong kỳ, trừ hoàn tiền cùng phương thức (như sổ quỹ D09).
     *
     * @param  array<string, mixed>  $filters
     * @param  Collection<int, object>  $refunds
     * @return list<array{method: string, label: string, collected: int, refunded: int, net: int}>
     */
    public function paymentMethods(CarbonImmutable $from, CarbonImmutable $to, array $filters, Collection $refunds): array
    {
        $paid = DashboardScope::applyOrderScope(
            DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id'),
            $filters
        )
            ->where('p.status', 'succeeded')
            ->whereBetween('p.created_at', [$from, $to])
            ->selectRaw('p.method, SUM(p.amount) as total')
            ->groupBy('p.method')
            ->pluck('total', 'method')
            ->map(fn ($total): int => (int) $total);
        $refunded = $refunds->groupBy('method')->map(fn (Collection $rows): int => (int) $rows->sum('amount'));

        $methods = collect(array_keys(CashShiftService::PAYMENT_METHODS))
            ->merge($paid->keys())->merge($refunded->keys())->unique()->values();

        return $methods
            ->map(fn (string $method): array => [
                'method' => $method,
                'label' => CashShiftService::PAYMENT_METHODS[$method] ?? $method,
                'collected' => (int) ($paid[$method] ?? 0),
                'refunded' => (int) ($refunded[$method] ?? 0),
                'net' => (int) ($paid[$method] ?? 0) - (int) ($refunded[$method] ?? 0),
            ])
            ->filter(fn (array $row): bool => $row['collected'] !== 0 || $row['refunded'] !== 0)
            ->values()
            ->all();
    }

    /**
     * D12.21: đơn hoàn tất và doanh thu thuần theo kênh bán chuẩn.
     *
     * @param  array{orders: Collection<int, object>, lines: Collection<int, object>, refunds: Collection<int, object>}  $data
     * @return list<array{channel: string, label: string, orders: int, revenue: int}>
     */
    public function channels(array $data): array
    {
        $rows = [];
        foreach (DashboardScope::CHANNELS as $channel => $label) {
            $orders = $data['orders']->where('channel', $channel);
            $rows[] = [
                'channel' => $channel,
                'label' => $label,
                'orders' => $orders->count(),
                'revenue' => (int) $orders->sum('revenue') - (int) $data['refunds']->where('channel', $channel)->sum('revenue_adjustment'),
            ];
        }

        return $rows;
    }

    /**
     * Số lượng đã hoàn theo dòng: dòng có phiếu hoàn gắn order_item_id (đến cuối kỳ) bị trừ toàn bộ số lượng một lần.
     *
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
