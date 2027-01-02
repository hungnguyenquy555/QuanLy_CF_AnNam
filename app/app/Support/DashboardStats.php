<?php

namespace App\Support;

use App\Domains\Management\Services\D12_Dashboard\DashboardFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Figures for the owner's overview page: revenue trend, best sellers, payment mix, busy hours and what is
 * happening on the floor right now. Revenue = completed orders' item total minus discount, minus refunds that lower
 * revenue on the day they were made (same rule as reports);
 * money collected = successful payments minus refunds. Orders from sample tables are always left out.
 * Net profit follows the report too: revenue minus the ingredients used, running costs and waste, plus other income.
 */
class DashboardStats
{
    public const TREND_DAYS = 14;

    public const WINDOW_DAYS = 7;

    /**
     * @return array<string, mixed>
     */
    public static function build(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->startOfDay();
        $trendStart = $today->subDays(self::TREND_DAYS - 1);
        $windowStart = $today->subDays(self::WINDOW_DAYS - 1);

        $orders = DB::table('orders')->where('is_demo', false)->where('status', 'completed')
            ->whereBetween('completed_at', [$trendStart, $now->endOfDay()])->get(['id', 'discount_amount', 'completed_at']);
        $lines = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIn('b.order_id', $orders->pluck('id'))->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->get(['i.id', 'b.order_id', 'i.product_id', 'i.name_snapshot', 'i.quantity', 'i.line_total']);
        $grossByOrder = $lines->groupBy('order_id')->map(fn (Collection $rows) => (int) $rows->sum('line_total'));
        $discountByOrder = $orders->pluck('discount_amount', 'id');
        $shares = [];
        foreach ($lines->groupBy('order_id') as $orderId => $rows) {
            $shares += OrderLedger::allocateDiscount($rows, (int) $discountByOrder[$orderId]);
        }
        foreach ($lines as $line) {
            $line->net = (int) $line->line_total - ($shares[$line->id] ?? 0);
        }
        // Same rule as the report: refunds that lower revenue count on the day they were made.
        $revenueRefunds = DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('o.is_demo', false)->where('r.revenue_adjustment', '>', 0)
            ->whereBetween('r.created_at', [$trendStart, $now->endOfDay()])->get(['r.revenue_adjustment', 'r.created_at'])
            ->groupBy(fn ($refund) => CarbonImmutable::parse($refund->created_at)->toDateString())
            ->map(fn (Collection $rows) => (int) $rows->sum('revenue_adjustment'));
        foreach ($orders as $order) {
            $order->revenue = max(0, ($grossByOrder[$order->id] ?? 0) - (int) $order->discount_amount);
            $order->at = CarbonImmutable::parse($order->completed_at);
            $order->day = $order->at->toDateString();
        }

        $trend = [];
        for ($day = $trendStart; $day <= $today; $day = $day->addDay()) {
            $dayOrders = $orders->where('day', $day->toDateString());
            $trend[] = ['date' => $day, 'revenue' => (int) $dayOrders->sum('revenue') - ($revenueRefunds[$day->toDateString()] ?? 0), 'orders' => $dayOrders->count()];
        }
        $todayRow = $trend[count($trend) - 1];
        $yesterdayRow = $trend[count($trend) - 2];

        $windowOrders = $orders->filter(fn ($order) => $order->at >= $windowStart);
        $windowLines = $lines->whereIn('order_id', $windowOrders->pluck('id'));
        $images = DB::table('products')->whereIn('id', $windowLines->pluck('product_id')->unique())->pluck('image_path', 'id');
        $top = $windowLines->groupBy('product_id')->map(fn (Collection $rows, $productId) => [
            'name' => $rows->first()->name_snapshot,
            'quantity' => (int) $rows->sum('quantity'),
            'revenue' => (int) $rows->sum('net'),
            'image' => ProductImage::url($images[$productId] ?? null),
        ])->sortByDesc('quantity')->take(5)->values();

        $hours = array_fill_keys(range(6, 22), 0);
        foreach ($windowOrders as $order) {
            $hour = min(22, max(6, (int) $order->at->format('G')));
            $hours[$hour]++;
        }

        $money = fn (string $method): int => (int) DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('o.is_demo', false)->where('p.status', 'succeeded')->where('p.method', $method)
            ->whereBetween('p.created_at', [$windowStart, $now->endOfDay()])->sum('p.amount')
            - (int) DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id')
                ->where('o.is_demo', false)->where('r.method', $method)
                ->whereBetween('r.created_at', [$windowStart, $now->endOfDay()])->sum('r.amount');

        $kitchen = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')->where('o.status', 'open')->where('b.status', 'confirmed')
            ->whereIn('i.status', ['pending', 'preparing', 'ready'])->selectRaw('i.status, sum(i.quantity) as qty')->groupBy('i.status')->pluck('qty', 'status');
        $finance = app(DashboardFinanceService::class);
        $todayLines = $lines->whereIn('order_id', $orders->where('day', $today->toDateString())->pluck('id'));
        $ingredientCost = $finance->cogsForLines($todayLines);
        $costs = $finance->expenses($today, $now->endOfDay());
        $profit = $finance->profit($todayRow['revenue'], $ingredientCost['total'], $costs['operating_total'], $costs['waste']);

        return [
            'today' => $todayRow,
            'yesterday' => $yesterdayRow,
            'average' => $todayRow['orders'] > 0 ? intdiv($todayRow['revenue'], $todayRow['orders']) : null,
            'trend' => $trend,
            'trendTotal' => array_sum(array_column($trend, 'revenue')),
            'top' => $top,
            'hours' => $hours,
            'windowOrders' => $windowOrders->count(),
            'payments' => ['cash' => $money('cash'), 'transfer' => $money('transfer')],
            'kitchen' => ['pending' => (int) ($kitchen['pending'] ?? 0), 'preparing' => (int) ($kitchen['preparing'] ?? 0), 'ready' => (int) ($kitchen['ready'] ?? 0)],
            'pendingBatches' => DB::table('order_batches')->where('status', 'pending')->count(),
            'openRequests' => DB::table('service_requests')->where('status', 'open')->count(),
            'ingredientCost' => $ingredientCost['total'],
            'linesWithoutCost' => $ingredientCost['lines_without_cost'],
            'operatingExpenses' => $costs['operating_total'],
            'waste' => $costs['waste'],
            'otherIncome' => $costs['other_income'],
            'netProfitToday' => $profit['operating_profit'] + $costs['other_income'],
        ];
    }

    /**
     * Change against a previous figure as a signed percentage, or null when there is nothing to compare with.
     */
    public static function change(int $current, int $previous): ?int
    {
        return $previous > 0 ? (int) round(($current - $previous) * 100 / $previous) : null;
    }
}
