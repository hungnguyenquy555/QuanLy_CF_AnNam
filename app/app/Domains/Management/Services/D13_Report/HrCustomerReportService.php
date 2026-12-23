<?php

namespace App\Domains\Management\Services\D13_Report;

use App\Domains\Management\Services\D05_Employee\EmployeeProfileService;
use App\Domains\Management\Services\D06_Attendance\AttendanceService;
use App\Domains\Management\Services\D07_Payroll\PayrollService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * D13.26..D13.33 — Báo cáo Nhân sự, Chấm công, Tiền lương, Khách hàng mới/quay lại, Thành viên, Khuyến mãi & Voucher.
 *
 * CHỈ ĐỌC.
 */
final class HrCustomerReportService
{
    public function __construct(
        private readonly AttendanceService $attendance,
    ) {}

    /**
     * D13.26 — Báo cáo nhân viên theo trạng thái, bộ phận và chỉ số công việc trong kỳ.
     *
     * @param  array{branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function employees(CarbonImmutable $from, CarbonImmutable $to, array $filters, bool $canViewCost): array
    {
        $branchId = $filters['branch_id'] ?? null;

        $empQuery = DB::table('employees as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->select('e.*', 'u.role as account_role', 'u.active as account_active', 'b.name as branch_name')
            ->orderBy('e.full_name');

        if ($branchId !== null) {
            ReportScope::applyBranchScope($empQuery, (int) $branchId, 'e.branch_id');
        }

        $employees = $empQuery->get();

        // Chỉ số công việc trong kỳ (1 batch query mỗi nguồn, không N+1)
        $orderQuery = ReportScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'completed')
            ->whereBetween('o.completed_at', [$from, $to])
            ->get(['o.id', 'o.waiter_id']);

        $batchConfirmedBy = $orderQuery->isNotEmpty()
            ? DB::table('order_batches')
                ->whereIntegerInRaw('order_id', $orderQuery->pluck('id'))
                ->where('status', 'confirmed')
                ->orderBy('id')
                ->get(['order_id', 'confirmed_by'])
                ->groupBy('order_id')
            : collect();

        $ordersByStaff = [];
        foreach ($orderQuery as $o) {
            $sid = ! empty($o->waiter_id)
                ? (int) $o->waiter_id
                : (int) ($batchConfirmedBy->get($o->id)?->first()?->confirmed_by ?? 0);
            if ($sid > 0) {
                $ordersByStaff[$sid] = ($ordersByStaff[$sid] ?? 0) + 1;
            }
        }

        $shiftsByStaff = DB::table('cash_shifts')
            ->whereBetween('opened_at', [$from, $to])
            ->selectRaw('opened_by, COUNT(*) as cnt')
            ->groupBy('opened_by')
            ->pluck('cnt', 'opened_by');

        $attByStaff = DB::table('attendance_records')
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('check_out_at')
            ->selectRaw('user_id, COALESCE(SUM(minutes), 0) as mins')
            ->groupBy('user_id')
            ->pluck('mins', 'user_id');

        $byStatus = [];
        foreach (EmployeeProfileService::STATUSES as $code => $label) {
            $byStatus[$code] = ['status' => $code, 'label' => $label, 'count' => 0];
        }

        $byDepartment = [];
        $rows = [];

        foreach ($employees as $emp) {
            $status = (string) ($emp->status ?? 'active');
            $byStatus[$status] = [
                'status' => $status,
                'label' => EmployeeProfileService::STATUSES[$status] ?? $status,
                'count' => ($byStatus[$status]['count'] ?? 0) + 1,
            ];

            $dept = (string) ($emp->department ?: 'other');
            $deptLabel = EmployeeProfileService::DEPARTMENTS[$dept] ?? ($dept === 'other' ? 'Chưa phân bộ phận' : $dept);
            $byDepartment[$dept] = [
                'department' => $dept,
                'label' => $deptLabel,
                'count' => ($byDepartment[$dept]['count'] ?? 0) + 1,
            ];

            $uid = $emp->user_id ? (int) $emp->user_id : null;
            $row = [
                'employee_id' => (int) $emp->id,
                'user_id' => $uid,
                'code' => (string) $emp->code,
                'full_name' => (string) $emp->full_name,
                'department' => $dept,
                'department_label' => $deptLabel,
                'position' => (string) ($emp->position ?? ''),
                'employment_type' => (string) ($emp->employment_type ?? ''),
                'status' => $status,
                'status_label' => EmployeeProfileService::STATUSES[$status] ?? $status,
                'branch_name' => (string) ($emp->branch_name ?? 'Cơ sở mặc định'),
                'orders_handled' => $uid !== null ? ($ordersByStaff[$uid] ?? 0) : 0,
                'shifts_opened' => $uid !== null ? (int) ($shiftsByStaff[$uid] ?? 0) : 0,
                'worked_minutes' => $uid !== null ? (int) ($attByStaff[$uid] ?? 0) : 0,
            ];

            if ($canViewCost) {
                $row['hourly_rate'] = (int) ($emp->hourly_rate ?? 0);
                $row['shift_rate'] = (int) ($emp->shift_rate ?? 0);
                $row['monthly_salary'] = (int) ($emp->monthly_salary ?? 0);
            }

            $rows[] = $row;
        }

        return [
            'total_employees' => count($rows),
            'by_status' => array_values($byStatus),
            'by_department' => array_values($byDepartment),
            'rows' => $rows,
        ];
    }

    /**
     * D13.27 — Báo cáo chấm công (giờ thường, nghỉ, tăng ca xác nhận, điều chỉnh).
     *
     * @param  array{branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function attendance(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $branchId = $filters['branch_id'] ?? null;

        $summary = $this->attendance->summarizeAttendance([
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'branch_id' => $branchId,
        ]);

        $adjQuery = DB::table('attendance_adjustments as aa')
            ->join('attendance_records as ar', 'ar.id', '=', 'aa.attendance_record_id')
            ->join('users as u', 'u.id', '=', 'ar.user_id')
            ->whereBetween('ar.work_date', [$fromDate, $toDate]);
        if ($branchId !== null) {
            ReportScope::applyBranchScope($adjQuery, (int) $branchId, 'u.branch_id');
        }
        $adjCounts = $adjQuery->selectRaw('aa.status, COUNT(*) as cnt')->groupBy('aa.status')->pluck('cnt', 'status');

        $leaveQuery = DB::table('leave_requests as lr')
            ->join('users as u', 'u.id', '=', 'lr.user_id')
            ->where('lr.kind', '!=', 'shift_swap')
            ->where('lr.start_date', '<=', $toDate)
            ->where('lr.end_date', '>=', $fromDate);
        if ($branchId !== null) {
            ReportScope::applyBranchScope($leaveQuery, (int) $branchId, 'u.branch_id');
        }
        $leaveCounts = $leaveQuery->selectRaw('lr.status, COUNT(*) as cnt')->groupBy('lr.status')->pluck('cnt', 'status');

        $rows = [];
        foreach ($summary['rows'] as $row) {
            $rows[] = (array) $row;
        }

        return [
            'has_data' => (bool) $summary['has_data'],
            'totals' => $summary['totals'] ?? [
                'worked_shifts' => 0,
                'regular_minutes' => 0,
                'regular_hours' => '0,00 giờ',
                'overtime_confirmed_minutes' => 0,
                'overtime_confirmed_hours' => '0,00 giờ',
                'overtime_pending_minutes' => 0,
                'late_count' => 0,
                'early_leave_count' => 0,
                'absent_count' => 0,
                'leave_days' => 0,
                'adjustment_count' => 0,
                'unclosed_count' => 0,
            ],
            'adjustments_by_status' => [
                'approved' => (int) ($adjCounts['approved'] ?? 0),
                'pending' => (int) ($adjCounts['pending'] ?? 0),
                'rejected' => (int) ($adjCounts['rejected'] ?? 0),
            ],
            'leaves_by_status' => [
                'approved' => (int) ($leaveCounts['approved'] ?? 0),
                'pending' => (int) ($leaveCounts['pending'] ?? 0),
                'rejected' => (int) ($leaveCounts['rejected'] ?? 0),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * D13.28 — Báo cáo tiền lương (tổng lương, đã trả, còn phải trả theo kỳ). CHỈ Chủ quán / Kế toán.
     *
     * @param  array{branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function payroll(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $fromYm = $from->format('Y-m');
        $toYm = $to->format('Y-m');
        $branchId = $filters['branch_id'] ?? null;

        $runsQuery = DB::table('payroll_runs as pr')
            ->leftJoin('branches as b', 'b.id', '=', 'pr.branch_id')
            ->select('pr.*', 'b.name as branch_name')
            ->orderByDesc('pr.id');

        if ($branchId !== null) {
            ReportScope::applyBranchScope($runsQuery, (int) $branchId, 'pr.branch_id');
        }

        $runs = $runsQuery->get()->filter(function (object $r) use ($fromYm, $toYm): bool {
            $base = substr((string) $r->period, 0, 7);

            return $base >= $fromYm && $base <= $toYm;
        })->values();

        $runIds = $runs->pluck('id')->all();
        $items = $runIds !== []
            ? DB::table('payroll_items as pi')
                ->join('users as u', 'u.id', '=', 'pi.user_id')
                ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
                ->whereIn('pi.payroll_run_id', $runIds)
                ->select('pi.*', 'u.name as user_name', 'e.code as employee_code', 'e.full_name as employee_name')
                ->get()
            : collect();

        $entriesQuery = DB::table('payroll_period_entries')
            ->where('status', 'active')
            ->select('kind', 'period', 'branch_id', 'amount');
        if ($branchId !== null) {
            ReportScope::applyBranchScope($entriesQuery, (int) $branchId, 'branch_id');
        }
        $entries = $entriesQuery->get()->filter(function (object $e) use ($fromYm, $toYm): bool {
            if ($e->period === 'all') {
                return true;
            }
            $base = substr((string) $e->period, 0, 7);

            return $base >= $fromYm && $base <= $toYm;
        });

        $entriesByKind = [];
        foreach ($entries as $entry) {
            $k = (string) $entry->kind;
            $entriesByKind[$k] = [
                'kind' => $k,
                'count' => ($entriesByKind[$k]['count'] ?? 0) + 1,
                'amount' => ($entriesByKind[$k]['amount'] ?? 0) + (int) $entry->amount,
            ];
        }

        $salPayQuery = DB::table('salary_payments as sp')
            ->join('users as u', 'u.id', '=', 'sp.user_id')
            ->whereBetween('sp.paid_at', [$from, $to]);
        if ($branchId !== null) {
            ReportScope::applyBranchScope($salPayQuery, (int) $branchId, 'u.branch_id');
        }
        $salaryPaymentsTotal = (int) $salPayQuery->sum('sp.amount');

        $runRows = [];
        $totalGross = 0;
        $totalNet = 0;
        $totalPaid = 0;

        foreach ($runs as $run) {
            $gross = (int) $run->total_gross;
            $net = (int) $run->total_net;
            $paid = (int) $run->total_paid;
            $totalGross += $gross;
            $totalNet += $net;
            $totalPaid += $paid;

            $runRows[] = [
                'id' => (int) $run->id,
                'period' => (string) $run->period,
                'branch_name' => (string) ($run->branch_name ?? 'Cơ sở mặc định'),
                'status' => (string) $run->status,
                'status_label' => PayrollService::RUN_STATUSES[$run->status] ?? (string) $run->status,
                'total_gross' => $gross,
                'total_net' => $net,
                'total_paid' => $paid,
                'remaining' => max(0, $net - $paid),
            ];
        }

        $byEmployee = [];
        foreach ($items as $item) {
            $uid = (int) $item->user_id;
            if (! isset($byEmployee[$uid])) {
                $byEmployee[$uid] = [
                    'user_id' => $uid,
                    'employee_code' => (string) ($item->employee_code ?? ('U-'.$uid)),
                    'name' => (string) ($item->employee_name ?: $item->user_name),
                    'worked_minutes' => 0,
                    'overtime_minutes' => 0,
                    'base_amount' => 0,
                    'overtime_amount' => 0,
                    'allowance_amount' => 0,
                    'bonus_amount' => 0,
                    'tip_amount' => 0,
                    'deduction_amount' => 0,
                    'advance_amount' => 0,
                    'net_amount' => 0,
                    'paid_amount' => 0,
                    'remaining' => 0,
                ];
            }
            $byEmployee[$uid]['worked_minutes'] += (int) $item->worked_minutes;
            $byEmployee[$uid]['overtime_minutes'] += (int) $item->overtime_minutes;
            $byEmployee[$uid]['base_amount'] += (int) $item->base_amount;
            $byEmployee[$uid]['overtime_amount'] += (int) $item->overtime_amount;
            $byEmployee[$uid]['allowance_amount'] += (int) $item->allowance_amount;
            $byEmployee[$uid]['bonus_amount'] += (int) $item->bonus_amount;
            $byEmployee[$uid]['tip_amount'] += (int) $item->tip_amount;
            $byEmployee[$uid]['deduction_amount'] += (int) $item->deduction_amount;
            $byEmployee[$uid]['advance_amount'] += (int) $item->advance_amount;
            $byEmployee[$uid]['net_amount'] += (int) $item->net_amount;
            $byEmployee[$uid]['paid_amount'] += (int) $item->paid_amount;
            $byEmployee[$uid]['remaining'] = max(0, $byEmployee[$uid]['net_amount'] - $byEmployee[$uid]['paid_amount']);
        }

        $employeeRows = array_values($byEmployee);
        usort($employeeRows, fn (array $a, array $b): int => [$b['net_amount'], $a['name']] <=> [$a['net_amount'], $b['name']]);

        return [
            'runs_count' => count($runRows),
            'has_draft_runs' => $runs->contains('status', 'draft'),
            'total_gross' => $totalGross,
            'total_net' => $totalNet,
            'total_paid' => $totalPaid,
            'total_remaining' => max(0, $totalNet - $totalPaid),
            'salary_payments_in_period' => $salaryPaymentsTotal,
            'runs' => $runRows,
            'by_employee' => $employeeRows,
            'entries_by_kind' => array_values($entriesByKind),
        ];
    }

    /**
     * D13.29 & D13.30 — Báo cáo khách hàng mới (giao dịch hợp lệ đầu tiên trong kỳ) & khách hàng quay lại (đã có giao dịch hợp lệ trước kỳ).
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function customersRetention(CarbonImmutable $from, CarbonImmutable $to, array $filters, array $salesData): array
    {
        $orders = $salesData['orders']->whereNotNull('customer_id');
        $refundsByOrder = $salesData['refunds']->groupBy('order_id');
        $customerIds = $orders->pluck('customer_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $registeredInPeriod = DB::table('customers')
            ->whereBetween('created_at', [$from, $to])
            ->count();

        if ($customerIds === []) {
            return [
                'registered_in_period' => $registeredInPeriod,
                'active_customers_count' => 0,
                'new_customers_count' => 0,
                'returning_customers_count' => 0,
                'returning_rate_bp' => null,
                'new_customers_revenue' => 0,
                'returning_customers_revenue' => 0,
                'new_customers' => [],
                'returning_customers' => [],
            ];
        }

        $firstOrders = DB::table('orders')
            ->where('is_demo', false)
            ->where('status', 'completed')
            ->whereIntegerInRaw('customer_id', $customerIds)
            ->selectRaw('customer_id, MIN(completed_at) as first_completed_at')
            ->groupBy('customer_id')
            ->pluck('first_completed_at', 'customer_id');

        $customerInfo = DB::table('customers')
            ->whereIntegerInRaw('id', $customerIds)
            ->get(['id', 'name', 'phone', 'created_at'])
            ->keyBy('id');

        $byCustomer = [];
        foreach ($orders as $order) {
            $cid = (int) $order->customer_id;
            $orderRefund = (int) ($refundsByOrder->get($order->id)?->sum('revenue_adjustment') ?? 0);
            if (! isset($byCustomer[$cid])) {
                $info = $customerInfo->get($cid);
                $firstAtStr = $firstOrders[$cid] ?? $order->completed_at;
                $firstAt = CarbonImmutable::parse((string) $firstAtStr, ReportScope::TIMEZONE);
                $isNew = $firstAt->gte($from) && $firstAt->lte($to);

                $byCustomer[$cid] = [
                    'customer_id' => $cid,
                    'name' => (string) ($info->name ?? 'Khách #'.$cid),
                    'phone_masked' => $this->maskPhone($info->phone ?? null),
                    'first_order_at' => $firstAt->toDateTimeString(),
                    'segment' => $isNew ? 'new' : 'returning',
                    'orders_count' => 0,
                    'net_revenue' => 0,
                ];
            }
            $byCustomer[$cid]['orders_count']++;
            $byCustomer[$cid]['net_revenue'] += ((int) $order->revenue - $orderRefund);
        }

        $newList = array_values(array_filter($byCustomer, fn (array $c): bool => $c['segment'] === 'new'));
        $retList = array_values(array_filter($byCustomer, fn (array $c): bool => $c['segment'] === 'returning'));
        usort($newList, fn (array $a, array $b): int => $b['net_revenue'] <=> $a['net_revenue']);
        usort($retList, fn (array $a, array $b): int => $b['net_revenue'] <=> $a['net_revenue']);

        $totalActive = count($byCustomer);

        return [
            'registered_in_period' => $registeredInPeriod,
            'active_customers_count' => $totalActive,
            'new_customers_count' => count($newList),
            'returning_customers_count' => count($retList),
            'returning_rate_bp' => ReportScope::basisPoints(count($retList), $totalActive),
            'new_customers_revenue' => (int) array_sum(array_column($newList, 'net_revenue')),
            'returning_customers_revenue' => (int) array_sum(array_column($retList, 'net_revenue')),
            'new_customers' => $newList,
            'returning_customers' => $retList,
        ];
    }

    /**
     * D13.31 — Báo cáo thành viên & điểm thưởng (hạng, phát hành, sử dụng, hoàn trả, hết hạn).
     *
     * @return array<string, mixed>
     */
    public function loyalty(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tiersRaw = DB::table('customer_loyalty')
            ->selectRaw('tier, COUNT(*) as members_count, COALESCE(SUM(points), 0) as current_points, COALESCE(SUM(lifetime_points), 0) as lifetime_points')
            ->groupBy('tier')
            ->get()
            ->keyBy('tier');

        $tierLabels = ['standard' => 'Chuẩn', 'silver' => 'Bạc', 'gold' => 'Vàng'];
        $tiers = [];
        foreach (array_unique(array_merge(array_keys($tierLabels), $tiersRaw->keys()->all())) as $code) {
            $t = $tiersRaw->get($code);
            $tiers[] = [
                'tier' => (string) $code,
                'label' => $tierLabels[$code] ?? (string) $code,
                'members_count' => (int) ($t->members_count ?? 0),
                'current_points' => (int) ($t->current_points ?? 0),
                'lifetime_points' => (int) ($t->lifetime_points ?? 0),
            ];
        }

        $txns = DB::table('loyalty_transactions')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('kind, COUNT(*) as cnt, COALESCE(SUM(points), 0) as net_points')
            ->groupBy('kind')
            ->get()
            ->keyBy('kind');

        $earned = (int) ($txns->get('earn')->net_points ?? 0);
        $redeemed = abs((int) ($txns->get('redeem')->net_points ?? 0));
        $refunded = abs((int) ($txns->get('refund')->net_points ?? 0));
        $expired = abs((int) ($txns->get('expire')->net_points ?? 0));
        $adjusted = (int) ($txns->get('adjust')->net_points ?? 0);

        return [
            'total_members' => (int) array_sum(array_column($tiers, 'members_count')),
            'total_current_points' => (int) array_sum(array_column($tiers, 'current_points')),
            'tiers' => $tiers,
            'period_movements' => [
                'earned_points' => $earned,
                'redeemed_points' => $redeemed,
                'refunded_points' => $refunded,
                'expired_points' => $expired,
                'adjusted_points' => $adjusted,
                'net_change' => (int) $txns->sum('net_points'),
            ],
        ];
    }

    /**
     * D13.32 — Báo cáo khuyến mãi (doanh thu đơn áp dụng, giá trị giảm, số lượt).
     *
     * @param  array<string, mixed>  $salesData
     * @return array<string, mixed>
     */
    public function promotions(CarbonImmutable $from, CarbonImmutable $to, array $salesData): array
    {
        $hasPromotionsTable = ReportScope::hasTable('promotions');
        $catalog = $hasPromotionsTable
            ? DB::table('promotions')->orderByDesc('id')->get()->keyBy('id')
            : collect();

        $hasPromoId = ReportScope::hasColumn('orders', 'promotion_id');
        $promoOrderRows = collect();

        if ($hasPromoId) {
            $promoOrderRows = DB::table('orders as o')
                ->where('o.is_demo', false)
                ->where('o.status', 'completed')
                ->whereNotNull('o.promotion_id')
                ->whereBetween('o.completed_at', [$from, $to])
                ->get(['o.id', 'o.promotion_id', 'o.discount_amount']);
        }

        $ordersKeyed = $salesData['orders']->keyBy('id');
        $refundsByOrder = $salesData['refunds']->groupBy('order_id');

        $byPromotion = [];
        $promoOrderIds = [];
        foreach ($promoOrderRows as $pr) {
            $order = $ordersKeyed->get($pr->id);
            if (! $order) {
                continue;
            }
            $promoOrderIds[$order->id] = true;
            $pid = (int) $pr->promotion_id;
            $cat = $catalog->get($pid);
            if (! isset($byPromotion[$pid])) {
                $byPromotion[$pid] = [
                    'promotion_id' => $pid,
                    'name' => (string) ($cat->name ?? 'Khuyến mãi #'.$pid),
                    'active' => (bool) ($cat->active ?? false),
                    'orders_count' => 0,
                    'gross_revenue' => 0,
                    'discount_total' => 0,
                    'net_revenue' => 0,
                ];
            }
            $ref = (int) ($refundsByOrder->get($order->id)?->sum('revenue_adjustment') ?? 0);
            $byPromotion[$pid]['orders_count']++;
            $byPromotion[$pid]['gross_revenue'] += (int) $order->subtotal;
            $byPromotion[$pid]['discount_total'] += (int) $order->discount;
            $byPromotion[$pid]['net_revenue'] += ((int) $order->revenue - $ref);
        }

        // Giảm giá đơn hàng không gắn voucher (giảm giá trực tiếp / khuyến mãi thủ công)
        $manualOrders = 0;
        $manualGross = 0;
        $manualDiscount = 0;
        $manualNet = 0;
        foreach ($salesData['orders'] as $order) {
            if (isset($promoOrderIds[$order->id])) {
                continue;
            }
            $voucherId = $order->voucher_id ?? null;
            if ((int) $order->discount > 0 && empty($voucherId)) {
                $ref = (int) ($refundsByOrder->get($order->id)?->sum('revenue_adjustment') ?? 0);
                $manualOrders++;
                $manualGross += (int) $order->subtotal;
                $manualDiscount += (int) $order->discount;
                $manualNet += ((int) $order->revenue - $ref);
            }
        }

        $rows = array_values($byPromotion);
        if ($manualOrders > 0) {
            $rows[] = [
                'promotion_id' => null,
                'name' => 'Giảm giá trực tiếp / ưu đãi khác (không gắn voucher)',
                'active' => true,
                'orders_count' => $manualOrders,
                'gross_revenue' => $manualGross,
                'discount_total' => $manualDiscount,
                'net_revenue' => $manualNet,
            ];
        }

        usort($rows, fn (array $a, array $b): int => $b['discount_total'] <=> $a['discount_total']);

        return [
            'catalog_count' => $catalog->count(),
            'active_catalog_count' => $catalog->where('active', true)->count(),
            'total_orders_discounted' => (int) array_sum(array_column($rows, 'orders_count')),
            'total_discount_amount' => (int) array_sum(array_column($rows, 'discount_total')),
            'total_net_revenue' => (int) array_sum(array_column($rows, 'net_revenue')),
            'rows' => $rows,
        ];
    }

    /**
     * D13.33 — Báo cáo sử dụng voucher (phát hành, sử dụng, thu hồi/tạm dừng, hết hạn, tỷ lệ sử dụng).
     *
     * @param  array{channel?: string|null, source?: string|null, branch_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function vouchers(CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        $now = CarbonImmutable::now(ReportScope::TIMEZONE);
        $vouchers = DB::table('marketing_vouchers')->orderByDesc('id')->get();

        $allUsedByVoucher = DB::table('voucher_redemptions')
            ->selectRaw('voucher_id, COUNT(*) as cnt')
            ->groupBy('voucher_id')
            ->pluck('cnt', 'voucher_id');

        $periodRedemptions = ReportScope::applyOrderScope(
            DB::table('voucher_redemptions as vr')
                ->join('orders as o', 'o.id', '=', 'vr.order_id'),
            $filters
        )
            ->whereBetween('vr.created_at', [$from, $to])
            ->groupBy('vr.voucher_id')
            ->selectRaw('vr.voucher_id, COUNT(*) as used_count, COALESCE(SUM(vr.discount_amount), 0) as discount_total')
            ->get()
            ->keyBy('voucher_id');

        $activeCount = 0;
        $inactiveCount = 0;
        $expiredCount = 0;
        $totalLimit = 0;
        $totalUsedAllTimeForLimited = 0;
        $rows = [];

        foreach ($vouchers as $v) {
            $isExpired = ! empty($v->expires_at) && CarbonImmutable::parse((string) $v->expires_at, ReportScope::TIMEZONE)->lt($now);
            $isActive = (bool) $v->active && ! $isExpired;

            if ($isExpired) {
                $expiredCount++;
            } elseif (! $v->active) {
                $inactiveCount++;
            } else {
                $activeCount++;
            }

            $allUsed = (int) ($allUsedByVoucher[$v->id] ?? 0);
            $limit = $v->usage_limit !== null ? (int) $v->usage_limit : null;
            if ($limit !== null) {
                $totalLimit += $limit;
                $totalUsedAllTimeForLimited += min($limit, $allUsed);
            }

            $pr = $periodRedemptions->get($v->id);
            $periodUsed = (int) ($pr->used_count ?? 0);
            $periodDiscount = (int) ($pr->discount_total ?? 0);

            $rows[] = [
                'voucher_id' => (int) $v->id,
                'code' => (string) $v->code,
                'name' => (string) $v->name,
                'type' => (string) $v->type,
                'value' => (int) $v->value,
                'status' => $isExpired ? 'expired' : ($isActive ? 'active' : 'revoked'),
                'status_label' => $isExpired ? 'Hết hạn' : ($isActive ? 'Đang hoạt động' : 'Đã thu hồi / tạm dừng'),
                'usage_limit' => $limit,
                'used_all_time' => $allUsed,
                'used_in_period' => $periodUsed,
                'discount_in_period' => $periodDiscount,
                'usage_rate_bp' => $limit !== null ? ReportScope::basisPoints($allUsed, $limit) : null,
                'expires_at' => $v->expires_at ? (string) $v->expires_at : null,
            ];
        }

        return [
            'total_vouchers' => $vouchers->count(),
            'active_count' => $activeCount,
            'revoked_count' => $inactiveCount,
            'expired_count' => $expiredCount,
            'redemptions_in_period' => (int) array_sum(array_column($rows, 'used_in_period')),
            'discount_in_period' => (int) array_sum(array_column($rows, 'discount_in_period')),
            'overall_usage_rate_bp' => ReportScope::basisPoints($totalUsedAllTimeForLimited, $totalLimit),
            'rows' => $rows,
        ];
    }

    private function maskPhone(?string $phone): string
    {
        $clean = trim((string) $phone);
        if ($clean === '') {
            return '—';
        }
        if (strlen($clean) <= 4) {
            return str_repeat('*', strlen($clean));
        }

        return str_repeat('*', strlen($clean) - 4).substr($clean, -4);
    }
}
