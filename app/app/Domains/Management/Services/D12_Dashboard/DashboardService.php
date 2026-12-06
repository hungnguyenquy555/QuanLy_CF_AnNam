<?php

namespace App\Domains\Management\Services\D12_Dashboard;

use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

/**
 * D12 — Dashboard tổng quan (D12.01..D12.28). Ghép số liệu từ các module nguồn, CHỈ ĐỌC (không insert/update/delete,
 * không gọi hàm ghi của module khác, không ghi audit khi xem vì SRS không yêu cầu).
 *
 * Phân quyền ở server (BR: "phân quyền giá vốn/lợi nhuận ở API"):
 * - Xem dashboard: Chủ quán, Quản lý, Kế toán có quyền `reports.view` (RbacService). Vai trò khác: 403.
 * - Giá vốn, chi phí, lợi nhuận, biên, số dư quỹ, công nợ, giá trị tồn: CHỈ Chủ quán và Kế toán (có `reports.profit`).
 *   Với người khác các khối này không được tính và không có trong JSON/HTML.
 */
final class DashboardService
{
    public function __construct(
        private readonly DashboardSalesService $sales,
        private readonly DashboardFinanceService $finance,
        private readonly DashboardLiveService $live,
    ) {}

    /**
     * SRS D12: "Chủ, quản lý theo quyền". Quyền `reports.view` của thu ngân (cấu hình cũ trong role_permissions, dùng cho
     * báo cáo ca) không mở dashboard tổng quan: chỉ Chủ quán / Quản lý / Kế toán có `reports.view`.
     */
    public static function canView(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'manager', 'accountant'], $user) && RbacService::allowed('reports.view', $user);
    }

    public static function canViewCost(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'accountant'], $user) && RbacService::allowed('reports.profit', $user);
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, branch_id: int|null, product_sort: string}  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters, object $user, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $from = $filters['from'];
        $to = $filters['to'];
        $scope = ['channel' => $filters['channel'], 'branch_id' => $filters['branch_id']];
        $canViewCost = self::canViewCost($user);

        $period = $this->sales->load($from, $to, $scope);
        $kpis = $this->sales->kpis($period, $to);
        $previous = DashboardScope::previousPeriod($from, $to);
        $previousRevenue = $this->sales->revenueBetween($previous['from'], $previous['to'], $scope);
        $granularity = DashboardScope::granularity($from, $to);
        $products = $this->sales->productTotals($period['lines'], $to);

        $data = [
            'generated_at' => $now->toDateTimeString(),
            'can_view_cost' => $canViewCost,
            'provisional' => $to->gte($now->startOfDay()),
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'channel' => $filters['channel'],
                'branch_id' => $filters['branch_id'],
                'product_sort' => $filters['product_sort'],
                'granularity' => $granularity,
            ],
            'today' => $this->sales->revenueBetween($now->startOfDay(), $now->endOfDay(), $scope),
            'month' => $this->sales->revenueBetween($now->startOfMonth(), $now->endOfDay(), $scope),
            'kpis' => $kpis,
            'orders_by_status' => $this->sales->orderStatusCounts($from, $to, $scope, $kpis['completed_orders']),
            'comparison' => [
                'previous_from' => $previous['from']->toDateString(),
                'previous_to' => $previous['to']->toDateString(),
                'previous_net_revenue' => $previousRevenue['net_revenue'],
                'previous_orders' => $previousRevenue['orders'],
                'difference' => $kpis['net_revenue'] - $previousRevenue['net_revenue'],
                'change_bp' => DashboardScope::basisPoints($kpis['net_revenue'] - $previousRevenue['net_revenue'], $previousRevenue['net_revenue']),
            ],
            'revenue_series' => $this->sales->revenueSeries($period, DashboardScope::buckets($from, $to, $granularity), $granularity),
            'top_products' => $this->sales->topProducts($products, $filters['product_sort']),
            'slow_products' => $this->sales->slowProducts($products, $to),
            'busy_hours' => $this->sales->busyHours($period['orders']),
            'payment_methods' => $this->sales->paymentMethods($from, $to, $scope, $period['refunds']),
            'channels' => $this->sales->channels($period),
            'live' => $this->liveData($scope, $canViewCost),
            'anomalies' => $this->live->anomalies(
                $from,
                $to,
                $scope,
                $kpis['net_revenue'],
                $period['refunds']->count(),
                (int) $period['refunds']->sum('amount'),
                (int) $period['lines']->sum('quantity')
            ),
        ];

        if ($canViewCost) {
            $cogs = $this->finance->cogsForLines($period['lines']);
            $expenses = $this->finance->expenses($from, $to);
            $data['finance'] = [
                'cogs' => $cogs['total'],
                'cogs_lines_without_cost' => $cogs['lines_without_cost'],
                'expenses' => $expenses,
                'total_costs' => $cogs['total'] + $expenses['operating_total'] + $expenses['waste'],
                'profit' => $this->finance->profit($kpis['net_revenue'], $cogs['total'], $expenses['operating_total'], $expenses['waste']),
                'profit_series' => $this->finance->profitSeries($period, $cogs['by_line'], $from, $to),
                'top_profit_products' => $this->finance->topProfitProducts($products, $cogs['by_line']),
                'balances' => $this->finance->balances(),
                'debts' => $this->finance->debts(),
            ];
            $data['anomalies'] = array_merge($data['anomalies'], $this->debtAnomalies($data['finance']['debts']));
        }

        return $data;
    }

    /**
     * D12.22..D12.25 + D12.28: phần "hiện tại" để điện thoại làm mới định kỳ.
     *
     * @param  array{channel: string|null, branch_id: int|null}  $scope
     * @return array<string, mixed>
     */
    public function liveData(array $scope, bool $canViewCost): array
    {
        return [
            'tables' => $this->live->tables($scope['branch_id'] ?? DashboardScope::defaultBranchId()),
            'orders' => $this->live->orders($scope),
            'staff' => $this->live->staff($scope['branch_id']),
            'stock_alerts' => $this->live->stockAlerts($canViewCost),
        ];
    }

    /**
     * @param  array{overdue_total: int, overdue_count: int}  $debts
     * @return list<array{type: string, level: string, title: string, detail: string, url: string|null}>
     */
    private function debtAnomalies(array $debts): array
    {
        if ($debts['overdue_count'] === 0) {
            return [];
        }

        return [[
            'type' => 'overdue_debts',
            'level' => 'danger',
            'title' => $debts['overdue_count'].' khoản công nợ quá hạn, tổng '.number_format($debts['overdue_total'], 0, ',', '.').' ₫',
            'detail' => 'Theo dõi và xử lý tại màn hình Quản lý công nợ (D10).',
            'url' => Route::has('d10.index') ? route('d10.index') : null,
        ]];
    }
}
