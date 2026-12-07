<?php

namespace App\Domains\Management\Services\D13_Report;

use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;

/**
 * D13 — Bộ điều phối báo cáo & thống kê hợp nhất (`D13.01`..`D13.45`).
 *
 * CHỈ ĐỌC 100%. Kiểm tra RBAC nghiêm ngặt ở server:
 * - Xem D13: Chủ quán (`owner`), Quản lý (`manager`), Kế toán (`accountant`) có quyền `reports.view`.
 * - Số liệu tài chính nhạy cảm (giá vốn, lợi nhuận, chi phí, dòng tiền, công nợ, tiền lương, giá trị tồn/nhập/NCC):
 *   CHỈ Chủ quán (`owner`) và Kế toán (`accountant`) có quyền `reports.profit`.
 */
final class ReportService
{
    /**
     * @var array<string, string>
     */
    public const SECTIONS = [
        'overview' => 'Tổng quan báo cáo',
        'sales' => 'Doanh thu & bán hàng',
        'daily' => 'Doanh thu theo ngày',
        'weekly' => 'Doanh thu theo tuần',
        'monthly' => 'Doanh thu theo tháng',
        'quarterly' => 'Doanh thu theo quý',
        'yearly' => 'Doanh thu theo năm',
        'hourly' => 'Doanh thu theo khung giờ',
        'staff' => 'Doanh thu theo nhân viên',
        'products' => 'Doanh thu theo sản phẩm',
        'categories' => 'Doanh thu theo danh mục',
        'channels' => 'Kênh bán & nguồn đơn',
        'areas' => 'Doanh thu theo khu vực',
        'branches' => 'Doanh thu theo chi nhánh',
        'finance' => 'Tổng hợp tài chính',
        'cogs' => 'Giá vốn hàng bán',
        'product_profit' => 'Lợi nhuận từng sản phẩm',
        'store_profit' => 'Lợi nhuận toàn quán',
        'expenses' => 'Chi phí hoạt động',
        'cashflow' => 'Dòng tiền & sổ quỹ',
        'debts' => 'Công nợ & tuổi nợ',
        'inventory' => 'Tồn kho hiện tại',
        'stock_io' => 'Nhập – Xuất – Tồn',
        'consumption' => 'Tiêu hao nguyên liệu',
        'waste' => 'Thất thoát & hao hụt',
        'stocktakes' => 'Chênh lệch kiểm kê',
        'suppliers' => 'Nhà cung cấp',
        'purchasing' => 'Mua hàng',
        'employees' => 'Nhân viên',
        'attendance' => 'Chấm công',
        'payroll' => 'Tiền lương',
        'customers' => 'Khách hàng mới & quay lại',
        'loyalty' => 'Thành viên & điểm thưởng',
        'promotions' => 'Khuyến mãi',
        'vouchers' => 'Sử dụng voucher',
        'cancellations' => 'Đơn & món bị hủy',
        'refunds' => 'Giao dịch hoàn tiền',
        'shifts' => 'Chốt ca bán hàng',
        'payment_methods' => 'Phương thức thanh toán',
        'kitchen' => 'Hiệu suất pha chế',
        'tables' => 'Hiệu suất sử dụng bàn',
        'reviews' => 'Đánh giá khách hàng',
    ];

    /**
     * Các mục báo cáo nhạy cảm chỉ Chủ quán / Kế toán (`reports.profit`) mới được phép truy cập.
     *
     * @var list<string>
     */
    public const SENSITIVE_SECTIONS = [
        'finance',
        'cogs',
        'product_profit',
        'store_profit',
        'expenses',
        'cashflow',
        'debts',
        'payroll',
    ];

    public function __construct(
        private readonly SalesReportService $sales,
        private readonly FinanceReportService $finance,
        private readonly InventoryOpsReportService $ops,
        private readonly HrCustomerReportService $hrCustomer,
    ) {}

    public static function canView(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'manager', 'accountant'], $user)
            && RbacService::allowed('reports.view', $user);
    }

    public static function canViewCost(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner', 'accountant'], $user)
            && RbacService::allowed('reports.profit', $user);
    }

    public static function isSensitiveSection(string $section): bool
    {
        return in_array($section, self::SENSITIVE_SECTIONS, true);
    }

    /**
     * @return array<string, string>
     */
    public static function visibleSections(bool $canViewCost): array
    {
        if ($canViewCost) {
            return self::SECTIONS;
        }

        return array_filter(
            self::SECTIONS,
            fn (string $label, string $key): bool => ! self::isSensitiveSection($key),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Trả dữ liệu đầy đủ hoặc một section cụ thể, luôn kiểm tra quyền trước khi tính phần tài chính.
     *
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, source: string|null, branch_id: int|null}  $filters
     * @return array<string, mixed>
     */
    public function build(string $section, array $filters, object $user, ?bool $includeCostParam = null): array
    {
        abort_unless(array_key_exists($section, self::SECTIONS), 404, 'Không tìm thấy loại báo cáo yêu cầu.');

        $canViewCost = self::canViewCost($user);
        if ($includeCostParam === true && ! $canViewCost) {
            abort(403, 'Tài khoản không có quyền xem hoặc xuất dữ liệu giá vốn, lợi nhuận, tài chính.');
        }
        if (self::isSensitiveSection($section) && ! $canViewCost) {
            abort(403, 'Tài khoản không có quyền truy cập báo cáo tài chính / giá vốn / tiền lương.');
        }

        $effectiveCost = $canViewCost && ($includeCostParam !== false);
        $from = $filters['from'];
        $to = $filters['to'];

        if ($section === 'overview') {
            return $this->buildOverview($filters, $user, $effectiveCost);
        }

        return $this->buildSection($section, $from, $to, $filters, $user, $effectiveCost);
    }

    /**
     * D13.41 — So sánh hai kỳ tùy chọn (chênh lệch tuyệt đối và tỷ lệ basis points; gốc = 0 trả null).
     *
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, source: string|null, branch_id: int|null}  $filters
     * @param  array{from: CarbonImmutable, to: CarbonImmutable}  $compareRange
     * @return array<string, mixed>
     */
    public function compare(array $filters, array $compareRange, object $user): array
    {
        $canViewCost = self::canViewCost($user);
        $fromA = $filters['from'];
        $toA = $filters['to'];
        $fromB = $compareRange['from'];
        $toB = $compareRange['to'];

        $salesA = $this->sales->load($fromA, $toA, $filters);
        $salesB = $this->sales->load($fromB, $toB, $filters);
        $sumA = $this->sales->summary($salesA);
        $sumB = $this->sales->summary($salesB);
        $cancelA = $this->ops->cancellations($fromA, $toA, $filters);
        $cancelB = $this->ops->cancellations($fromB, $toB, $filters);

        $metric = function (string $key, string $label, string $unit, ?int $a, ?int $b): array {
            $va = $a ?? 0;
            $vb = $b ?? 0;
            $diff = $va - $vb;
            $bp = $vb === 0 ? null : ReportScope::growthBasisPoints($va, $vb);

            return [
                'key' => $key,
                'label' => $label,
                'unit' => $unit,
                'period_a' => $a,
                'period_b' => $b,
                'diff' => $diff,
                'change_bp' => $bp,
                'change_label' => $bp === null ? 'Không xác định (kỳ gốc = 0)' : ReportScope::formatBp($bp, true),
            ];
        };

        $metrics = [
            $metric('net_revenue', 'Doanh thu thuần', 'VND', $sumA['net_revenue'], $sumB['net_revenue']),
            $metric('gross', 'Tiền món (trước giảm/hoàn)', 'VND', $sumA['gross'], $sumB['gross']),
            $metric('discounts', 'Giảm giá', 'VND', $sumA['discounts'], $sumB['discounts']),
            $metric('revenue_refunds', 'Hoàn tiền trừ doanh thu', 'VND', $sumA['revenue_refunds'], $sumB['revenue_refunds']),
            $metric('completed_orders', 'Số đơn hoàn tất', 'count', $sumA['completed_orders'], $sumB['completed_orders']),
            $metric('average_order_value', 'Giá trị trung bình / đơn', 'VND', $sumA['average_order_value'], $sumB['average_order_value']),
            $metric('items_sold', 'Số món bán hợp lệ', 'count', $sumA['items_sold'], $sumB['items_sold']),
            $metric('cancelled_items', 'Số lượng món hủy', 'count', $cancelA['cancelled_quantity'], $cancelB['cancelled_quantity']),
        ];

        $extraProvisional = false;
        if ($canViewCost) {
            $cogsA = $this->finance->cogs($salesA['lines']);
            $cogsB = $this->finance->cogs($salesB['lines']);
            $expA = $this->finance->expenses($fromA, $toA, $filters['branch_id']);
            $expB = $this->finance->expenses($fromB, $toB, $filters['branch_id']);
            $wasteA = $this->finance->wasteCost($fromA, $toA, $filters);
            $wasteB = $this->finance->wasteCost($fromB, $toB, $filters);
            $profitA = $this->finance->storeProfit($sumA['net_revenue'], $cogsA, $expA, $wasteA);
            $profitB = $this->finance->storeProfit($sumB['net_revenue'], $cogsB, $expB, $wasteB);
            $extraProvisional = (bool) ($expA['has_unposted'] || $expB['has_unposted']);

            $metrics[] = $metric('cogs', 'Giá vốn hàng bán (thực tế)', 'VND', $profitA['cogs'], $profitB['cogs']);
            $metrics[] = $metric('operating_expenses', 'Chi phí hoạt động', 'VND', $profitA['operating_expenses'], $profitB['operating_expenses']);
            $metrics[] = $metric('waste', 'Thất thoát / hao hụt', 'VND', $profitA['waste'], $profitB['waste']);
            $metrics[] = $metric('gross_profit', 'Lợi nhuận gộp', 'VND', $profitA['gross_profit'], $profitB['gross_profit']);
            $metrics[] = $metric('operating_profit', 'Lợi nhuận hoạt động', 'VND', $profitA['operating_profit'], $profitB['operating_profit']);
        }

        return [
            'section' => 'compare',
            'section_title' => 'So sánh báo cáo giữa hai kỳ',
            'can_view_cost' => $canViewCost,
            'metadata' => ReportScope::metadata($filters, ['orders', 'order_items', 'refunds'], $extraProvisional),
            'period_a' => ['from' => $fromA->toDateString(), 'to' => $toA->toDateString()],
            'period_b' => ['from' => $fromB->toDateString(), 'to' => $toB->toDateString()],
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, source: string|null, branch_id: int|null}  $filters
     * @return array<string, mixed>
     */
    private function buildOverview(array $filters, object $user, bool $canViewCost): array
    {
        $from = $filters['from'];
        $to = $filters['to'];

        $salesData = $this->sales->load($from, $to, $filters);
        $salesSummary = $this->sales->summary($salesData);
        $products = $this->sales->byProduct($salesData);
        $channelSource = $this->sales->byChannelAndSource($salesData);

        $inventory = $this->ops->inventory($canViewCost);
        $cancellations = $this->ops->cancellations($from, $to, $filters);
        $refunds = $this->ops->refunds($from, $to, $filters);
        $shifts = $this->ops->shifts($from, $to, $filters);
        $paymentMethods = $this->ops->paymentMethods($from, $to, $filters);
        $kitchen = $this->ops->kitchenPerformance($from, $to, $filters);
        $tables = $this->ops->tableUtilization($from, $to, $filters);
        $reviews = $this->ops->reviews($from, $to);

        $customers = $this->hrCustomer->customersRetention($from, $to, $filters, $salesData);
        $loyalty = $this->hrCustomer->loyalty($from, $to);
        $promotions = $this->hrCustomer->promotions($from, $to, $salesData);
        $vouchers = $this->hrCustomer->vouchers($from, $to, $filters);
        $employees = $this->hrCustomer->employees($from, $to, $filters, $canViewCost);
        $attendance = $this->hrCustomer->attendance($from, $to, $filters);

        $extraProvisional = false;
        $sources = ['orders', 'order_batches', 'order_items', 'payments', 'refunds', 'cash_shifts', 'ingredients', 'customers', 'reviews'];

        $payload = [
            'section' => 'overview',
            'section_title' => self::SECTIONS['overview'],
            'can_view_cost' => $canViewCost,
            'sales' => [
                'summary' => $salesSummary,
                'by_day' => $this->sales->byDay($salesData, $from, $to),
                'by_week' => $this->sales->byWeek($salesData, $from, $to),
                'by_month' => $this->sales->byMonth($salesData, $from, $to, $filters),
                'by_quarter' => $this->sales->byQuarter($salesData, $from, $to),
                'by_year' => $this->sales->byYear($salesData, $from, $to),
                'by_hour' => $this->sales->byHour($salesData),
                'by_staff' => $this->sales->byStaff($salesData),
                'by_product' => $products,
                'by_category' => $this->sales->byCategory($salesData),
                'by_channel' => $channelSource['channels'],
                'by_source' => $channelSource['sources'],
                'by_area' => $this->sales->byArea($salesData),
                'by_branch' => $this->sales->byBranch($salesData, $user),
            ],
            'operations' => [
                'inventory' => $inventory,
                'cancellations' => $cancellations,
                'refunds' => $refunds,
                'shifts' => $shifts,
                'payment_methods' => $paymentMethods,
                'kitchen' => $kitchen,
                'tables' => $tables,
                'reviews' => $reviews,
            ],
            'hr_customer' => [
                'employees' => $employees,
                'attendance' => $attendance,
                'customers' => $customers,
                'loyalty' => $loyalty,
                'promotions' => $promotions,
                'vouchers' => $vouchers,
            ],
        ];

        if ($canViewCost) {
            $cogs = $this->finance->cogs($salesData['lines']);
            $expenses = $this->finance->expenses($from, $to, $filters['branch_id']);
            $wasteCost = $this->finance->wasteCost($from, $to, $filters);
            $storeProfit = $this->finance->storeProfit($salesSummary['net_revenue'], $cogs, $expenses, $wasteCost);
            $payroll = $this->hrCustomer->payroll($from, $to, $filters);
            $extraProvisional = (bool) ($expenses['has_unposted'] || $payroll['has_draft_runs']);

            $payload['finance'] = [
                'cogs' => $cogs,
                'product_profit' => $this->finance->productProfit($products, $cogs),
                'store_profit' => $storeProfit,
                'expenses' => $expenses,
                'cashflow' => $this->finance->cashflow($from, $to),
                'debts' => $this->finance->debts($from, $to, $filters['branch_id']),
            ];
            $payload['hr_customer']['payroll'] = $payroll;
            $sources = array_merge($sources, ['stock_movements', 'finance_vouchers', 'finance_cash_book', 'business_debts', 'payroll_runs']);
        }

        $payload['metadata'] = ReportScope::metadata($filters, array_values(array_unique($sources)), $extraProvisional);

        return $payload;
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, source: string|null, branch_id: int|null}  $filters
     * @return array<string, mixed>
     */
    private function buildSection(
        string $section,
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $filters,
        object $user,
        bool $canViewCost
    ): array {
        $extraProvisional = false;
        $sources = [];
        $data = [];

        switch ($section) {
            case 'sales':
                $salesData = $this->sales->load($from, $to, $filters);
                $cs = $this->sales->byChannelAndSource($salesData);
                $data = [
                    'summary' => $this->sales->summary($salesData),
                    'by_day' => $this->sales->byDay($salesData, $from, $to),
                    'by_week' => $this->sales->byWeek($salesData, $from, $to),
                    'by_month' => $this->sales->byMonth($salesData, $from, $to, $filters),
                    'by_quarter' => $this->sales->byQuarter($salesData, $from, $to),
                    'by_year' => $this->sales->byYear($salesData, $from, $to),
                    'by_hour' => $this->sales->byHour($salesData),
                    'by_staff' => $this->sales->byStaff($salesData),
                    'by_product' => $this->sales->byProduct($salesData),
                    'by_category' => $this->sales->byCategory($salesData),
                    'by_channel' => $cs['channels'],
                    'by_source' => $cs['sources'],
                    'by_area' => $this->sales->byArea($salesData),
                    'by_branch' => $this->sales->byBranch($salesData, $user),
                ];
                $sources = ['orders', 'order_batches', 'order_items', 'refunds', 'table_sessions', 'cafe_tables'];
                break;

            case 'daily':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byDay($salesData, $from, $to)];
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'weekly':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byWeek($salesData, $from, $to)];
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'monthly':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byMonth($salesData, $from, $to, $filters)];
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'quarterly':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byQuarter($salesData, $from, $to)];
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'yearly':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData)] + $this->sales->byYear($salesData, $from, $to);
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'hourly':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData)] + $this->sales->byHour($salesData);
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'staff':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byStaff($salesData)];
                $sources = ['orders', 'order_batches', 'order_items', 'refunds', 'users'];
                break;

            case 'products':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byProduct($salesData)];
                $sources = ['orders', 'order_items', 'refunds'];
                break;

            case 'categories':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byCategory($salesData)];
                $sources = ['orders', 'order_items', 'products', 'categories'];
                break;

            case 'channels':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData)] + $this->sales->byChannelAndSource($salesData);
                $sources = ['orders', 'order_batches', 'refunds'];
                break;

            case 'areas':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byArea($salesData)];
                $sources = ['orders', 'table_sessions', 'cafe_tables', 'areas'];
                break;

            case 'branches':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = ['summary' => $this->sales->summary($salesData), 'rows' => $this->sales->byBranch($salesData, $user)];
                $sources = ['orders', 'branches', 'refunds'];
                break;

            case 'finance':
                $salesData = $this->sales->load($from, $to, $filters);
                $salesSummary = $this->sales->summary($salesData);
                $cogs = $this->finance->cogs($salesData['lines']);
                $expenses = $this->finance->expenses($from, $to, $filters['branch_id']);
                $wasteCost = $this->finance->wasteCost($from, $to, $filters);
                $extraProvisional = (bool) $expenses['has_unposted'];
                $data = [
                    'cogs' => $cogs,
                    'product_profit' => $this->finance->productProfit($this->sales->byProduct($salesData), $cogs),
                    'store_profit' => $this->finance->storeProfit($salesSummary['net_revenue'], $cogs, $expenses, $wasteCost),
                    'expenses' => $expenses,
                    'cashflow' => $this->finance->cashflow($from, $to),
                    'debts' => $this->finance->debts($from, $to, $filters['branch_id']),
                ];
                $sources = ['orders', 'stock_movements', 'finance_vouchers', 'finance_cash_book', 'business_debts', 'debt_payments'];
                break;

            case 'cogs':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = $this->finance->cogs($salesData['lines']);
                $sources = ['order_items', 'stock_movements'];
                break;

            case 'product_profit':
                $salesData = $this->sales->load($from, $to, $filters);
                $cogs = $this->finance->cogs($salesData['lines']);
                $data = [
                    'cogs_summary' => [
                        'actual_total' => $cogs['actual_total'],
                        'estimated_fallback_total' => $cogs['estimated_fallback_total'],
                        'estimated_count' => $cogs['estimated_count'],
                    ],
                    'rows' => $this->finance->productProfit($this->sales->byProduct($salesData), $cogs),
                ];
                $sources = ['order_items', 'stock_movements', 'refunds'];
                break;

            case 'store_profit':
                $salesData = $this->sales->load($from, $to, $filters);
                $salesSummary = $this->sales->summary($salesData);
                $cogs = $this->finance->cogs($salesData['lines']);
                $expenses = $this->finance->expenses($from, $to, $filters['branch_id']);
                $wasteCost = $this->finance->wasteCost($from, $to, $filters);
                $extraProvisional = (bool) $expenses['has_unposted'];
                $data = $this->finance->storeProfit($salesSummary['net_revenue'], $cogs, $expenses, $wasteCost);
                $sources = ['orders', 'order_items', 'stock_movements', 'finance_vouchers', 'waste_classifications'];
                break;

            case 'expenses':
                $data = $this->finance->expenses($from, $to, $filters['branch_id']);
                $extraProvisional = (bool) $data['has_unposted'];
                $sources = ['finance_vouchers', 'finance_categories'];
                break;

            case 'cashflow':
                $data = $this->finance->cashflow($from, $to);
                $sources = ['finance_cash_book', 'finance_accounts', 'payments', 'refunds', 'cash_movements'];
                break;

            case 'debts':
                $data = $this->finance->debts($from, $to, $filters['branch_id']);
                $sources = ['business_debts', 'debt_payments', 'suppliers', 'supplier_payments'];
                break;

            case 'inventory':
                $data = $this->ops->inventory($canViewCost);
                $sources = ['ingredients'];
                break;

            case 'stock_io':
                $data = $this->ops->stockInOutBalance($from, $to, $canViewCost);
                $sources = ['ingredients', 'stock_movements'];
                break;

            case 'consumption':
                $data = $this->ops->consumption($from, $to, $canViewCost);
                $sources = ['stock_movements', 'waste_classifications', 'ingredients'];
                break;

            case 'waste':
                $data = $this->ops->waste($from, $to, $canViewCost);
                $sources = ['waste_classifications', 'stock_movements', 'stocktake_lines'];
                break;

            case 'stocktakes':
                $data = $this->ops->stocktakes($from, $to, $canViewCost);
                $sources = ['stocktakes', 'stocktake_lines', 'warehouses'];
                break;

            case 'suppliers':
                $data = $this->ops->suppliers($from, $to, $canViewCost);
                $sources = ['suppliers', 'purchase_orders', 'stock_documents', 'supplier_payments'];
                break;

            case 'purchasing':
                $data = $this->ops->purchasing($from, $to, $canViewCost);
                $sources = ['purchase_orders', 'purchase_order_lines', 'stock_documents'];
                break;

            case 'employees':
                $data = $this->hrCustomer->employees($from, $to, $filters, $canViewCost);
                $sources = ['employees', 'users', 'orders', 'cash_shifts', 'attendance_records'];
                break;

            case 'attendance':
                $data = $this->hrCustomer->attendance($from, $to, $filters);
                $sources = ['attendance_records', 'attendance_adjustments', 'leave_requests'];
                break;

            case 'payroll':
                $data = $this->hrCustomer->payroll($from, $to, $filters);
                $extraProvisional = (bool) $data['has_draft_runs'];
                $sources = ['payroll_runs', 'payroll_items', 'payroll_period_entries', 'salary_payments'];
                break;

            case 'customers':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = $this->hrCustomer->customersRetention($from, $to, $filters, $salesData);
                $sources = ['customers', 'orders', 'refunds'];
                break;

            case 'loyalty':
                $data = $this->hrCustomer->loyalty($from, $to);
                $sources = ['customer_loyalty', 'loyalty_transactions'];
                break;

            case 'promotions':
                $salesData = $this->sales->load($from, $to, $filters);
                $data = $this->hrCustomer->promotions($from, $to, $salesData);
                $sources = ['promotions', 'orders'];
                break;

            case 'vouchers':
                $data = $this->hrCustomer->vouchers($from, $to, $filters);
                $sources = ['marketing_vouchers', 'voucher_redemptions', 'orders'];
                break;

            case 'cancellations':
                $data = $this->ops->cancellations($from, $to, $filters);
                $sources = ['orders', 'order_items'];
                break;

            case 'refunds':
                $data = $this->ops->refunds($from, $to, $filters);
                $sources = ['refunds', 'orders'];
                break;

            case 'shifts':
                $data = $this->ops->shifts($from, $to, $filters);
                $sources = ['cash_shifts'];
                break;

            case 'payment_methods':
                $data = $this->ops->paymentMethods($from, $to, $filters);
                $sources = ['payments', 'refunds', 'orders'];
                break;

            case 'kitchen':
                $data = $this->ops->kitchenPerformance($from, $to, $filters);
                $sources = ['kitchen_events', 'order_items'];
                break;

            case 'tables':
                $data = $this->ops->tableUtilization($from, $to, $filters);
                $sources = ['cafe_tables', 'areas', 'table_sessions'];
                break;

            case 'reviews':
                $data = $this->ops->reviews($from, $to);
                $sources = ['reviews'];
                break;
        }

        return [
            'section' => $section,
            'section_title' => self::SECTIONS[$section],
            'can_view_cost' => $canViewCost,
            'metadata' => ReportScope::metadata($filters, $sources, $extraProvisional),
            'data' => $data,
        ];
    }
}
