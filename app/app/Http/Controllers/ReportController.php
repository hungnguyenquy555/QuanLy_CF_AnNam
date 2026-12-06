<?php

namespace App\Http\Controllers;

use App\Support\OrderLedger;
use App\Support\Finance;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * Sales, collections, cost and cancellations for a date range (real orders only, demo data excluded).
     */
    public function index(Request $request): View|StreamedResponse
    {
        $this->role(['owner']);
        $this->permission('reports.view');
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'export' => 'nullable|in:daily,products',
        ]);
        $start = CarbonImmutable::parse($data['from'] ?? now()->toDateString())->startOfDay();
        $end = CarbonImmutable::parse($data['to'] ?? $start->toDateString())->endOfDay();
        abort_if($start->diffInDays($end) > 366, 422, 'Chỉ xem tối đa một năm mỗi lần.');
        $report = $this->build($start, $end);

        if (($data['export'] ?? null) !== null) {
            return $this->export($data['export'], $report, $start, $end);
        }

        return view('admin.reports', $report + ['from' => $start->toDateString(), 'to' => $end->toDateString()]);
    }

    /**
     * Compute every figure the report page and CSV exports need.
     *
     * @return array<string, mixed>
     */
    private function build(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $orders = DB::table('orders')->where('is_demo', false)->where('status', 'completed')
            ->whereBetween('completed_at', [$start, $end])->get(['id', 'channel', 'discount_amount', 'discount_reason', 'discount_by', 'completed_at']);
        $items = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIn('b.order_id', $orders->pluck('id'))->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
            ->get(['i.id', 'b.order_id', 'i.product_id', 'i.name_snapshot', 'i.size_name_snapshot', 'i.quantity', 'i.line_total']);
        $grossByOrder = $items->groupBy('order_id')->map(fn (Collection $lines) => (int) $lines->sum('line_total'));
        // BR-02: the order discount is shared over its lines so product revenue adds up to net sales.
        $discountByOrder = $orders->pluck('discount_amount', 'id');
        $shares = [];
        foreach ($items->groupBy('order_id') as $orderId => $lines) {
            $shares += OrderLedger::allocateDiscount($lines, (int) $discountByOrder[$orderId]);
        }
        foreach ($items as $item) {
            $item->net = (int) $item->line_total - ($shares[$item->id] ?? 0);
        }
        foreach ($orders as $order) {
            $order->gross = $grossByOrder[$order->id] ?? 0;
            $order->revenue = $order->gross - (int) $order->discount_amount;
            $order->completed = CarbonImmutable::parse($order->completed_at);
        }

        $payments = DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('o.is_demo', false)->where('p.status', 'succeeded')->whereBetween('p.created_at', [$start, $end])
            ->get(['p.method', 'p.amount', 'p.created_at']);
        $refunds = DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('o.is_demo', false)->whereBetween('r.created_at', [$start, $end])
            ->get(['r.method', 'r.amount', 'r.revenue_adjustment', 'r.created_at']);

        $movements = DB::table('stock_movements as m')
            ->leftJoin('order_items as i', 'i.id', '=', 'm.order_item_id')
            ->leftJoin('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->leftJoin('orders as o', 'o.id', '=', 'b.order_id')
            ->whereIn('m.type', ['consume', 'waste', 'stocktake'])->whereBetween('m.created_at', [$start, $end])
            ->where(fn ($query) => $query->whereNull('m.order_item_id')->orWhere('o.is_demo', false))
            ->get(['m.type', 'm.change_milli', 'm.unit_cost', 'i.status as item_status']);
        $value = fn (object $movement): float => $movement->change_milli / 1000 * (float) ($movement->unit_cost ?? 0);
        // BR-03: ingredients of an item cancelled after preparation are a loss, not the cost of something sold.
        $consumed = $movements->where('type', 'consume');
        $cancelledAfterPrep = (int) round(-$consumed->where('item_status', 'cancelled')->sum($value));
        $cogs = (int) round(-$consumed->where('item_status', '!=', 'cancelled')->sum($value));
        $waste = (int) round(-$movements->where('type', 'waste')->sum($value));
        $stocktake = (int) round($movements->where('type', 'stocktake')->sum($value));

        $gross = (int) $orders->sum('gross');
        $discounts = (int) $orders->sum('discount_amount');
        $refundTotal = (int) $refunds->sum('amount');
        // Money given back from an overpayment was never counted as a sale; only revenue adjustments lower net sales.
        $revenueRefunds = (int) $refunds->sum('revenue_adjustment');
        $netSales = $gross - $discounts - $revenueRefunds;

        $days = [];
        foreach (CarbonPeriod::create($start, '1 day', $end->startOfDay()) as $day) {
            $key = $day->toDateString();
            $dayOrders = $orders->filter(fn ($order) => $order->completed->toDateString() === $key);
            $dayPayments = $payments->filter(fn ($payment) => substr((string) $payment->created_at, 0, 10) === $key);
            $dayRefunds = $refunds->filter(fn ($refund) => substr((string) $refund->created_at, 0, 10) === $key);
            $days[] = [
                'date' => $key,
                'orders' => $dayOrders->count(),
                'gross' => (int) $dayOrders->sum('gross'),
                'discounts' => (int) $dayOrders->sum('discount_amount'),
                'refunds' => (int) $dayRefunds->sum('revenue_adjustment'),
                'cash' => (int) $dayPayments->where('method', 'cash')->sum('amount') - (int) $dayRefunds->where('method', 'cash')->sum('amount'),
                'transfer' => (int) $dayPayments->where('method', 'transfer')->sum('amount') - (int) $dayRefunds->where('method', 'transfer')->sum('amount'),
            ];
        }

        $hours = $orders->groupBy(fn ($order) => (int) $order->completed->format('G'))->map(fn (Collection $group) => [
            'orders' => $group->count(), 'revenue' => (int) $group->sum('revenue'),
        ])->sortKeys();
        $products = $items->groupBy(fn ($item) => $item->name_snapshot.($item->size_name_snapshot ? ' · '.$item->size_name_snapshot : ''))
            ->map(fn (Collection $lines, string $name) => ['name' => $name, 'product_id' => $lines->first()->product_id, 'quantity' => (int) $lines->sum('quantity'), 'gross' => (int) $lines->sum('line_total'), 'revenue' => (int) $lines->sum('net')])
            ->sortByDesc('revenue')->values();
        $channels = collect(['dine_in' => 'Tại bàn', 'takeaway' => 'Mang đi'])->map(fn (string $label, string $channel) => [
            'label' => $label,
            'orders' => $orders->where('channel', $channel)->count(),
            'revenue' => (int) $orders->where('channel', $channel)->sum('revenue'),
        ]);
        $cancellations = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')->leftJoin('users as u', 'u.id', '=', 'i.cancelled_by')
            ->where('o.is_demo', false)->where('i.status', 'cancelled')->whereBetween('i.cancelled_at', [$start, $end])
            ->orderByDesc('i.cancelled_at')->get(['i.cancelled_at', 'i.product_id', 'i.name_snapshot', 'i.size_name_snapshot', 'i.quantity', 'i.line_total', 'i.cancel_reason', 'b.order_id', 'u.name as user_name']);
        $discountedOrders = $orders->where('discount_amount', '>', 0)->sortByDesc('completed_at')->values();
        $discountUsers = DB::table('users')->whereIn('id', $discountedOrders->pluck('discount_by')->filter())->pluck('name', 'id');
        $operatingExpenses = Finance::expenseTotal($start, $end);
        $otherIncome = Finance::otherIncomeTotal($start, $end);
        $grossProfit = $netSales - $cogs - $cancelledAfterPrep - $waste + $stocktake;

        return [
            'summary' => [
                'orders' => $orders->count(),
                'gross' => $gross,
                'discounts' => $discounts,
                'refunds' => $revenueRefunds,
                'refunds_paid' => $refundTotal,
                'net_sales' => $netSales,
                'average' => $orders->count() ? (int) round(($gross - $discounts) / $orders->count()) : 0,
                'collected_cash' => (int) $payments->where('method', 'cash')->sum('amount') - (int) $refunds->where('method', 'cash')->sum('amount'),
                'collected_transfer' => (int) $payments->where('method', 'transfer')->sum('amount') - (int) $refunds->where('method', 'transfer')->sum('amount'),
                'cogs' => $cogs,
                'cancelled_after_prep' => $cancelledAfterPrep,
                'waste' => $waste,
                'stocktake' => $stocktake,
                'gross_profit' => $netSales - $cogs - $cancelledAfterPrep - $waste + $stocktake,
                'operating_expenses' => $operatingExpenses,
                'other_income' => $otherIncome,
                'net_profit' => $grossProfit - $operatingExpenses + $otherIncome,
            ],
            'days' => $days,
            'hours' => $hours,
            'products' => $products,
            'channels' => $channels,
            'cancellations' => $cancellations,
            'discountedOrders' => $discountedOrders,
            'discountUsers' => $discountUsers,
        ];
    }

    /**
     * Excel-friendly CSV (UTF-8 with BOM) of the daily table or product sales.
     *
     * @param  array<string, mixed>  $report
     */
    private function export(string $type, array $report, CarbonImmutable $start, CarbonImmutable $end): StreamedResponse
    {
        $this->audit('report.exported', 'report', 0, ['type' => $type, 'from' => $start->toDateString(), 'to' => $end->toDateString()]);
        $rows = $type === 'daily'
            ? array_merge([['Ngày', 'Số đơn hoàn tất', 'Tiền món', 'Giảm giá', 'Hoàn tiền trừ doanh thu', 'Thu tiền mặt (ròng)', 'Thu chuyển khoản (ròng)']],
                array_map(fn (array $day) => [$day['date'], $day['orders'], $day['gross'], $day['discounts'], $day['refunds'], $day['cash'], $day['transfer']], $report['days']))
            : array_merge([['Món', 'Số lượng', 'Tiền món', 'Doanh thu sau giảm giá']],
                $report['products']->map(fn (array $product) => [$product['name'], $product['quantity'], $product['gross'], $product['revenue']])->all());
        $filename = sprintf('bao-cao-%s-%s-den-%s.csv', $type === 'daily' ? 'theo-ngay' : 'theo-mon', $start->toDateString(), $end->toDateString());

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($handle, $row, ',', '"', '');
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
