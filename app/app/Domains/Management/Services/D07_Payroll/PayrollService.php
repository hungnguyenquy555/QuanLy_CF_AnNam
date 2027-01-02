<?php

namespace App\Domains\Management\Services\D07_Payroll;

use App\Domains\Management\Services\D06_Attendance\AttendanceService;
use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Domains\Pos\Services\B06_CashShift\DrawerCash;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Nghiệp vụ tiền lương D07.10..D07.18:
 * Tổng hợp công từ D06, cảnh báo thiếu dữ liệu, tính lương số nguyên VND, tạo nháp, duyệt, chốt,
 * kỳ bổ sung, thanh toán từng phần/toàn bộ ghi sổ quỹ 1 lần, phiếu lương cá nhân và xuất CSV.
 */
class PayrollService
{
    public const RUN_STATUSES = [
        'draft' => 'Bản nháp',
        'approved' => 'Đã phê duyệt',
        'locked' => 'Đã chốt cứng',
    ];

    public const PAYMENT_METHODS = [
        'cash' => 'Tiền mặt (Quỹ tiền mặt)',
        'transfer' => 'Chuyển khoản (Ngân hàng)',
    ];

    /** Phần của mức lương quyết định số tiền, lưu kèm trong từng dòng lương. */
    private const RATE_FIELDS = ['pay_basis', 'hourly_rate', 'shift_rate', 'monthly_salary'];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly PayrollRuleService $rules,
    ) {}

    /**
     * Danh sách các kỳ bảng lương.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function listRuns(array $filters = []): Collection
    {
        $query = DB::table('payroll_runs as pr')
            ->leftJoin('branches as b', 'b.id', '=', 'pr.branch_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'pr.created_by')
            ->leftJoin('users as au', 'au.id', '=', 'pr.approved_by')
            ->select([
                'pr.*',
                'b.name as branch_name',
                'b.code as branch_code',
                'cu.name as creator_name',
                'au.name as approver_name',
            ]);

        if (! empty($filters['branch_id'])) {
            $query->where('pr.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['period'])) {
            $query->where('pr.period', 'like', trim((string) $filters['period']).'%');
        }
        if (! empty($filters['status']) && array_key_exists($filters['status'], self::RUN_STATUSES)) {
            $query->where('pr.status', (string) $filters['status']);
        }

        $runs = $query->orderByDesc('pr.id')->get();
        if ($runs->isEmpty()) {
            return collect();
        }

        $itemCounts = DB::table('payroll_items')
            ->whereIn('payroll_run_id', $runs->pluck('id')->all())
            ->selectRaw('payroll_run_id, COUNT(*) as cnt')
            ->groupBy('payroll_run_id')
            ->pluck('cnt', 'payroll_run_id');

        return $runs->map(function (object $run) use ($itemCounts): object {
            $snapshot = json_decode((string) ($run->snapshot ?? '{}'), true) ?: [];
            $run->id = (int) $run->id;
            $run->branch_id = (int) $run->branch_id;
            $run->total_gross = (int) $run->total_gross;
            $run->total_net = (int) $run->total_net;
            $run->total_paid = (int) $run->total_paid;
            $run->remaining_amount = max(0, $run->total_net - $run->total_paid);
            $run->item_count = (int) ($itemCounts[$run->id] ?? 0);
            $run->is_supplement = (bool) ($snapshot['is_supplement'] ?? str_contains((string) $run->period, '#'));
            $run->base_period = (string) ($snapshot['base_period'] ?? PayrollRuleService::parsePeriod((string) $run->period)['base_period']);
            $run->warning_count = count($snapshot['warnings'] ?? []);

            return $run;
        });
    }

    /**
     * Chi tiết một bảng lương kèm các dòng nhân viên, cảnh báo, chênh lệch và lịch sử trả lương.
     */
    public function findRunOrFail(int $runId): object
    {
        $run = DB::table('payroll_runs as pr')
            ->leftJoin('branches as b', 'b.id', '=', 'pr.branch_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'pr.created_by')
            ->leftJoin('users as au', 'au.id', '=', 'pr.approved_by')
            ->where('pr.id', $runId)
            ->select([
                'pr.*',
                'b.name as branch_name',
                'b.code as branch_code',
                'cu.name as creator_name',
                'au.name as approver_name',
            ])
            ->first();

        abort_unless($run !== null, 404, 'Không tìm thấy bảng lương.');

        $snapshot = json_decode((string) ($run->snapshot ?? '{}'), true) ?: [];
        $run->id = (int) $run->id;
        $run->branch_id = (int) $run->branch_id;
        $run->total_gross = (int) $run->total_gross;
        $run->total_net = (int) $run->total_net;
        $run->total_paid = (int) $run->total_paid;
        $run->remaining_amount = max(0, $run->total_net - $run->total_paid);
        $run->snapshot_data = $snapshot;
        $run->warnings = $snapshot['warnings'] ?? [];
        $run->comparison = $snapshot['comparison'] ?? null;
        $run->is_supplement = (bool) ($snapshot['is_supplement'] ?? str_contains((string) $run->period, '#'));
        $run->base_period = (string) ($snapshot['base_period'] ?? PayrollRuleService::parsePeriod((string) $run->period)['base_period']);

        $items = DB::table('payroll_items as pi')
            ->join('users as u', 'u.id', '=', 'pi.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->where('pi.payroll_run_id', $runId)
            ->select([
                'pi.*',
                'u.name as user_name',
                'u.role as user_role',
                'e.code as employee_code',
                'e.full_name as employee_name',
                'e.department',
                'e.position',
            ])
            ->orderBy('e.full_name')
            ->orderBy('u.name')
            ->get()
            ->map(function (object $item): object {
                $meta = json_decode((string) ($item->note ?? '{}'), true);
                $item->id = (int) $item->id;
                $item->payroll_run_id = (int) $item->payroll_run_id;
                $item->user_id = (int) $item->user_id;
                $item->worked_minutes = (int) $item->worked_minutes;
                $item->overtime_minutes = (int) $item->overtime_minutes;
                $item->base_amount = (int) $item->base_amount;
                $item->overtime_amount = (int) $item->overtime_amount;
                $item->allowance_amount = (int) $item->allowance_amount;
                $item->bonus_amount = (int) $item->bonus_amount;
                $item->tip_amount = (int) $item->tip_amount;
                $item->deduction_amount = (int) $item->deduction_amount;
                $item->advance_amount = (int) $item->advance_amount;
                $item->net_amount = (int) $item->net_amount;
                $item->paid_amount = (int) $item->paid_amount;
                $item->gross_amount = $item->base_amount + $item->overtime_amount + $item->allowance_amount + $item->bonus_amount + $item->tip_amount;
                $item->remaining_amount = max(0, $item->net_amount - $item->paid_amount);
                $item->display_name = $item->employee_name ?: $item->user_name;
                $item->meta = is_array($meta) ? $meta : ['raw_note' => $item->note];

                return $item;
            });

        $run->items = $items;

        $payments = DB::table('salary_payments as sp')
            ->join('users as u', 'u.id', '=', 'sp.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('users as cu', 'cu.id', '=', 'sp.created_by')
            ->where('sp.period', (string) $run->period)
            ->whereIn('sp.user_id', $items->pluck('user_id')->all() ?: [0])
            ->select([
                'sp.*',
                'u.name as user_name',
                'e.full_name as employee_name',
                'e.code as employee_code',
                'cu.name as creator_name',
            ])
            ->orderByDesc('sp.id')
            ->get()
            ->map(function (object $p): object {
                $p->id = (int) $p->id;
                $p->amount = (int) $p->amount;
                $p->display_name = $p->employee_name ?: $p->user_name;

                return $p;
            });

        $run->payments = $payments;

        return $run;
    }

    /**
     * Tổng hợp dữ liệu chấm công từ D06 và phát cảnh báo thiếu checkout / tăng ca chờ duyệt / điều chỉnh chờ duyệt (D07.10).
     *
     * @return array<string, mixed>
     */
    public function previewAttendanceAndWarnings(string $period, int $branchId): array
    {
        $parsed = PayrollRuleService::parsePeriod($period);
        $fromDate = $parsed['from_date'];
        $toDate = $parsed['to_date'];

        $attSummary = $this->attendance->summarizeAttendance([
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'branch_id' => $branchId,
        ]);

        $pendingAdjustments = $this->attendance->listAdjustments([
            'branch_id' => $branchId,
            'status' => 'pending',
        ])->filter(static fn (object $adj): bool => (string) $adj->work_date >= $fromDate && (string) $adj->work_date <= $toDate)->values();

        $warnings = [];
        $workingNow = DB::table('attendance_records')->whereDate('work_date', now()->toDateString())
            ->whereNotNull('check_in_at')->whereNull('check_out_at')->pluck('user_id')->map(intval(...))->all();

        foreach ($attSummary['rows'] as $row) {
            $unclosed = (int) $row->unclosed_count - (in_array((int) $row->user_id, $workingNow, true) ? 1 : 0);
            if ($unclosed > 0) {
                $warnings[] = [
                    'type' => 'unclosed_checkout',
                    'severity' => 'warning',
                    'user_id' => (int) $row->user_id,
                    'employee_code' => (string) $row->employee_code,
                    'full_name' => (string) $row->full_name,
                    'count' => $unclosed,
                    'message' => $row->full_name.' có '.$unclosed.' ca chưa check-out trong kỳ '.$parsed['base_period'].'.',
                ];
            }

            if ((int) $row->overtime_pending_minutes > 0) {
                $warnings[] = [
                    'type' => 'overtime_pending',
                    'severity' => 'warning',
                    'user_id' => (int) $row->user_id,
                    'employee_code' => (string) $row->employee_code,
                    'full_name' => (string) $row->full_name,
                    'minutes' => (int) $row->overtime_pending_minutes,
                    'message' => $row->full_name.' có '.$row->overtime_pending_minutes.' phút tăng ca đang chờ quản lý xác nhận (chưa được tính vào lương).',
                ];
            }
        }

        foreach ($pendingAdjustments as $adj) {
            $warnings[] = [
                'type' => 'adjustment_pending',
                'severity' => 'info',
                'user_id' => (int) $adj->user_id,
                'employee_code' => (string) ($adj->employee_code ?? ''),
                'full_name' => (string) $adj->display_name,
                'adjustment_id' => (int) $adj->id,
                'work_date' => (string) $adj->work_date,
                'message' => $adj->display_name.' có yêu cầu điều chỉnh chấm công ngày '.$adj->work_date.' đang chờ duyệt.',
            ];
        }

        return [
            'period_info' => $parsed,
            'attendance_summary' => $attSummary,
            'pending_adjustments' => $pendingAdjustments,
            'warnings' => $warnings,
        ];
    }

    /**
     * Ước tính thu nhập gộp hiện tại của nhân viên trong kỳ để kiểm tra trần % khấu trừ ngay khi lập khoản trừ (D07.07).
     */
    public function estimateUserGrossForPeriod(string $basePeriod, int $branchId, int $userId): int
    {
        $parsed = PayrollRuleService::parsePeriod($basePeriod);
        $computed = $this->computePayrollDataset($parsed, $branchId, [], null);

        foreach ($computed['items'] as $item) {
            if ((int) $item['user_id'] === $userId) {
                return (int) $item['gross_amount'];
            }
        }

        return 0;
    }

    /**
     * Tạo bảng lương nháp cho kỳ (chính thức hoặc bổ sung), chặn trùng cùng kỳ/chi nhánh (D07.11, D07.12, D07.14).
     *
     * @param  array<string, mixed>  $data
     */
    public function createPayrollRun(array $data, ?string $idempotencyKey, int $actorId): object
    {
        $rawPeriod = (string) $data['period'];
        $parsed = PayrollRuleService::parsePeriod($rawPeriod);
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : RbacService::defaultBranchId();
        $isSupplementFlag = (bool) ($data['is_supplement'] ?? false);
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;
        $manualItems = is_array($data['manual_items'] ?? null) ? $data['manual_items'] : [];

        RbacService::requireBranchAccess($branchId);

        $execute = fn (): array => $this->storeDraft($parsed, $branchId, $isSupplementFlag, $note, $manualItems, $actorId);

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd07.payroll.create',
                $idempotencyKey,
                [
                    'period' => $parsed['period'],
                    'branch_id' => $branchId,
                    'is_supplement' => $isSupplementFlag || $parsed['is_supplement'],
                    'note' => $note,
                    'manual_items' => $manualItems,
                ],
                $execute,
                $actorId
            );

            return $this->findRunOrFail((int) $result['resource_id']);
        }

        $result = DB::transaction($execute, 3);

        return $this->findRunOrFail((int) $result['resource_id']);
    }

    /**
     * Ghi bản nháp mới; nơi gọi đã kiểm tra quyền và mở transaction.
     *
     * @param  array{period: string, base_period: string, is_supplement: bool, suffix: string|null, from_date: string, to_date: string}  $parsed
     * @param  array<string, mixed>  $manualItems
     * @param  bool  $automatic  do máy tự lập: nhật ký không ghi tên người nào
     * @return array{resource_type: string, resource_id: int, status_code: int}
     */
    private function storeDraft(array $parsed, int $branchId, bool $isSupplementFlag, ?string $note, array $manualItems, int $actorId, bool $automatic = false): array
    {
        $period = $parsed['period'];
        $basePeriod = $parsed['base_period'];
        $isSupplement = $parsed['is_supplement'] || $isSupplementFlag;

        if ($isSupplement && ! $parsed['is_supplement']) {
            // Tự sinh mã kỳ bổ sung kế tiếp (VD: 2026-12#S1, 2026-12#S2)
            $existingSupCount = DB::table('payroll_runs')
                ->where('branch_id', $branchId)
                ->where('period', 'like', $basePeriod.'#%')
                ->lockForUpdate()
                ->count();
            $suffix = 'S'.($existingSupCount + 1);
            while (DB::table('payroll_runs')->where('branch_id', $branchId)->where('period', $basePeriod.'#'.$suffix)->exists()) {
                $existingSupCount++;
                $suffix = 'S'.($existingSupCount + 1);
            }
            $period = $basePeriod.'#'.$suffix;
            $parsed['period'] = $period;
            $parsed['is_supplement'] = true;
            $parsed['suffix'] = $suffix;
        }

        if (! $isSupplement) {
            $duplicate = DB::table('payroll_runs')
                ->where('branch_id', $branchId)
                ->where('period', $period)
                ->lockForUpdate()
                ->exists();

            abort_if(
                $duplicate,
                409,
                'Bảng lương kỳ '.$period.' của cơ sở này đã tồn tại. Nếu cần điều chỉnh sau khi duyệt/chốt, hãy tạo bảng lương bổ sung.'
            );
        } else {
            $dupSup = DB::table('payroll_runs')
                ->where('branch_id', $branchId)
                ->where('period', $period)
                ->lockForUpdate()
                ->exists();
            abort_if($dupSup, 409, 'Mã bảng lương bổ sung '.$period.' đã tồn tại.');
        }

        $dataset = $isSupplement
            ? $this->computeSupplementDataset($parsed, $branchId, $manualItems)
            : $this->computePayrollDataset($parsed, $branchId, $manualItems, null);

        abort_if($dataset['items'] === [], 422, $isSupplement
            ? 'Không phát sinh khoản chênh lệch hoặc điều chỉnh bổ sung nào so với các bảng lương đã duyệt/chốt của kỳ '.$basePeriod.'.'
            : 'Chưa có nhân viên hợp lệ hoặc dữ liệu công để lập bảng lương kỳ '.$period.'.');

        $comparison = $this->buildComparisonWithPreviousRun($branchId, $basePeriod, $dataset['items'], null);

        $snapshot = [
            'version' => 1,
            'period' => $period,
            'base_period' => $basePeriod,
            'is_supplement' => $isSupplement,
            'from_date' => $parsed['from_date'],
            'to_date' => $parsed['to_date'],
            'branch_id' => $branchId,
            'note' => $note,
            'policy' => $dataset['policy'],
            'warnings' => $dataset['warnings'],
            'attendance_totals' => $dataset['attendance_totals'],
            'rules_snapshot' => $dataset['rules_snapshot'],
            'comparison' => $comparison,
            'manual_items' => $manualItems,
            'history' => [[
                'event' => 'created',
                'at' => now()->toDateTimeString(),
                'by' => $actorId,
                'total_gross' => $dataset['total_gross'],
                'total_net' => $dataset['total_net'],
            ]],
        ];

        $runId = (int) DB::table('payroll_runs')->insertGetId([
            'period' => $period,
            'branch_id' => $branchId,
            'status' => 'draft',
            'total_gross' => $dataset['total_gross'],
            'total_net' => $dataset['total_net'],
            'total_paid' => 0,
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'created_by' => $actorId,
            'approved_by' => null,
            'approved_at' => null,
            'locked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->insertPayrollItems($runId, $dataset['items']);

        AuditService::record(
            'd07.payroll_created',
            'payroll_run',
            $runId,
            [
                'period' => $period,
                'base_period' => $basePeriod,
                'is_supplement' => $isSupplement,
                'employee_count' => count($dataset['items']),
                'total_gross' => $dataset['total_gross'],
                'total_net' => $dataset['total_net'],
                'warning_count' => count($dataset['warnings']),
            ],
            null,
            [
                'status' => 'draft',
                'total_gross' => $dataset['total_gross'],
                'total_net' => $dataset['total_net'],
                'total_paid' => 0,
            ],
            $note,
            $branchId,
            $automatic ? null : $actorId
        );

        return [
            'resource_type' => 'payroll_run',
            'resource_id' => $runId,
            'status_code' => 201,
        ];
    }

    /**
     * Tính lại bảng lương nháp (chặn 409 nếu bảng đã duyệt hoặc đã chốt cứng) (D07.11, D07.14).
     *
     * @param  array<string, mixed>|null  $manualItems  null là giữ các khoản cộng trừ bằng tay đang có
     */
    public function recalculateRun(int $runId, ?array $manualItems, int $actorId): object
    {
        DB::transaction(function () use ($runId, $manualItems, $actorId): void {
            $run = DB::table('payroll_runs')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run !== null, 404, 'Không tìm thấy bảng lương.');

            RbacService::requireBranchAccess((int) $run->branch_id);

            abort_if(
                $run->status === 'locked',
                409,
                'Bảng lương đã chốt cứng, không thể sửa hoặc tính lại. Vui lòng tạo bảng lương bổ sung.'
            );
            abort_if(
                $run->status !== 'draft',
                409,
                'Chỉ bảng lương ở trạng thái nháp mới được phép tính lại.'
            );

            $parsed = PayrollRuleService::parsePeriod((string) $run->period);
            $oldSnapshot = json_decode((string) ($run->snapshot ?? '{}'), true) ?: [];
            $isSupplement = (bool) ($oldSnapshot['is_supplement'] ?? $parsed['is_supplement']);
            $manualItems ??= is_array($oldSnapshot['manual_items'] ?? null) ? $oldSnapshot['manual_items'] : [];

            $dataset = $isSupplement
                ? $this->computeSupplementDataset($parsed, (int) $run->branch_id, $manualItems)
                : $this->computePayrollDataset($parsed, (int) $run->branch_id, $manualItems, $runId);

            abort_if($dataset['items'] === [], 422, 'Không có dòng nhân viên hợp lệ để tính lại.');

            $history = is_array($oldSnapshot['history'] ?? null) ? $oldSnapshot['history'] : [];
            $history[] = [
                'event' => 'recalculated',
                'at' => now()->toDateTimeString(),
                'by' => $actorId,
                'prev_total_net' => (int) $run->total_net,
                'new_total_net' => $dataset['total_net'],
                'delta_total_net' => $dataset['total_net'] - (int) $run->total_net,
            ];

            $snapshot = $this->draftSnapshot($run, $parsed, $isSupplement, $dataset, $oldSnapshot['note'] ?? null, $manualItems, $history);
            $this->rewriteDraft($runId, $dataset, $snapshot, replaceItems: true);

            AuditService::record(
                'd07.payroll_recalculated',
                'payroll_run',
                $runId,
                [
                    'period' => (string) $run->period,
                    'prev_total_net' => (int) $run->total_net,
                    'new_total_net' => $dataset['total_net'],
                ],
                ['total_gross' => (int) $run->total_gross, 'total_net' => (int) $run->total_net],
                ['total_gross' => $dataset['total_gross'], 'total_net' => $dataset['total_net']],
                null,
                (int) $run->branch_id,
                $actorId
            );
        }, 3);

        return $this->findRunOrFail($runId);
    }

    /**
     * Mở bản nháp của tháng khi đã có công để tính, hoặc đưa bản nháp đang có về đúng số liệu hiện tại (D07.11). Máy tự gọi
     * theo lịch nên không hỏi quyền của người đang đăng nhập. Bảng đã duyệt hoặc đã chốt giữ nguyên.
     *
     * @return 'created'|'updated'|'unchanged'|'empty'|'closed' 'updated' chỉ khi giờ công hoặc số tiền của ai đó đổi
     */
    public function keepDraftCurrent(string $month, int $branchId, int $createdBy, string $note): string
    {
        $parsed = PayrollRuleService::parsePeriod($month);

        return DB::transaction(function () use ($parsed, $branchId, $createdBy, $note): string {
            $run = DB::table('payroll_runs')->where('branch_id', $branchId)->where('period', $parsed['period'])->lockForUpdate()->first();
            if ($run !== null && $run->status !== 'draft') {
                return 'closed';
            }

            $old = $run !== null ? (json_decode((string) $run->snapshot, true) ?: []) : [];
            $manualItems = is_array($old['manual_items'] ?? null) ? $old['manual_items'] : [];
            // Tháng đã qua giữ mức lương lúc hết tháng, để đổi lương cho tháng mới không làm đổi tiền của tháng cũ còn chờ duyệt.
            $keptRates = $run !== null && $parsed['period'] < now()->format('Y-m') ? $this->ratesInDraft((int) $run->id) : [];
            $dataset = $this->computePayrollDataset($parsed, $branchId, $manualItems, $run !== null ? (int) $run->id : null, $keptRates);
            if ($run === null) {
                if ($dataset['items'] === []) {
                    return 'empty';
                }
                $this->storeDraft($parsed, $branchId, false, $note, [], $createdBy, automatic: true);

                return 'created';
            }

            $changed = ! $this->draftHolds((int) $run->id, $dataset['items']);
            $history = is_array($old['history'] ?? null) ? $old['history'] : [];
            if ($changed) {
                // Các lần máy cập nhật liền nhau gộp thành một dòng, nếu không mỗi lượt vào ra ca lại thêm một dòng.
                $last = $history !== [] && ($history[array_key_last($history)]['event'] ?? null) === 'auto_updated' ? array_pop($history) : null;
                $history[] = [
                    'event' => 'auto_updated',
                    'at' => now()->toDateTimeString(),
                    'prev_total_net' => $last['prev_total_net'] ?? (int) $run->total_net,
                    'new_total_net' => $dataset['total_net'],
                ];
            }

            $snapshot = $this->draftSnapshot($run, $parsed, false, $dataset, $old['note'] ?? null, $manualItems, $history);
            if ($changed || json_decode((string) json_encode($snapshot), true) != $old) {
                $this->rewriteDraft((int) $run->id, $dataset, $snapshot, replaceItems: $changed);
            }

            return $changed ? 'updated' : 'unchanged';
        }, 3);
    }

    /**
     * Mức lương của từng người mà bản nháp đang tính theo.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ratesInDraft(int $runId): array
    {
        return DB::table('payroll_items')->where('payroll_run_id', $runId)->pluck('note', 'user_id')
            ->map(static fn (?string $note): array => array_intersect_key(json_decode((string) $note, true) ?: [], array_flip(self::RATE_FIELDS)))
            ->all();
    }

    /**
     * Những người có mức lương trong hồ sơ nay đã khác mức mà bảng của tháng đã qua đang giữ.
     *
     * @return list<array{name: string, kept: string, now: string}>
     */
    public function ratesChangedSince(object $run): array
    {
        $toDate = PayrollRuleService::parsePeriod((string) $run->period)['to_date'];

        return collect($run->items)->map(function (object $item) use ($run, $toDate): array {
            return [
                'name' => (string) $item->display_name,
                'kept' => self::rateText($item->meta),
                'now' => self::rateText($this->rules->resolveEffectiveRateForUser((int) $item->user_id, (int) $run->branch_id, $toDate)),
            ];
        })->filter(static fn (array $change): bool => $change['kept'] !== $change['now'])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private static function rateText(array $rate): string
    {
        return match ($rate['pay_basis'] ?? 'hourly') {
            'monthly' => MoneyService::formatVnd((int) ($rate['monthly_salary'] ?? 0)).'/tháng',
            'shift' => MoneyService::formatVnd((int) ($rate['shift_rate'] ?? 0)).'/ca',
            default => MoneyService::formatVnd((int) ($rate['hourly_rate'] ?? 0)).'/giờ',
        };
    }

    /**
     * Bản nháp đang lưu đúng những dòng lương này chưa.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function draftHolds(int $runId, array $items): bool
    {
        $columns = [
            'user_id', 'worked_minutes', 'overtime_minutes', 'base_amount', 'overtime_amount', 'allowance_amount', 'bonus_amount',
            'tip_amount', 'deduction_amount', 'advance_amount', 'net_amount', 'note',
        ];
        $asText = static fn (array $row): array => array_map(strval(...), array_intersect_key($row, array_flip($columns)));

        $stored = DB::table('payroll_items')->where('payroll_run_id', $runId)->get($columns)
            ->mapWithKeys(fn (object $row): array => [(int) $row->user_id => $asText((array) $row)])->all();
        $computed = collect($items)->mapWithKeys(fn (array $item): array => [(int) $item['user_id'] => $asText($item)])->all();

        return $stored == $computed;
    }

    /**
     * @param  array{period: string, base_period: string, is_supplement: bool, suffix: string|null, from_date: string, to_date: string}  $parsed
     * @param  array<string, mixed>  $dataset
     * @param  array<string, mixed>  $manualItems
     * @param  list<array<string, mixed>>  $history
     * @return array<string, mixed>
     */
    private function draftSnapshot(object $run, array $parsed, bool $isSupplement, array $dataset, ?string $note, array $manualItems, array $history): array
    {
        return [
            'version' => 1,
            'period' => (string) $run->period,
            'base_period' => $parsed['base_period'],
            'is_supplement' => $isSupplement,
            'from_date' => $parsed['from_date'],
            'to_date' => $parsed['to_date'],
            'branch_id' => (int) $run->branch_id,
            'note' => $note,
            'policy' => $dataset['policy'],
            'warnings' => $dataset['warnings'],
            'attendance_totals' => $dataset['attendance_totals'],
            'rules_snapshot' => $dataset['rules_snapshot'],
            'comparison' => $this->buildComparisonWithPreviousRun((int) $run->branch_id, $parsed['base_period'], $dataset['items'], (int) $run->id),
            'manual_items' => $manualItems,
            'history' => $history,
        ];
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @param  array<string, mixed>  $snapshot
     */
    private function rewriteDraft(int $runId, array $dataset, array $snapshot, bool $replaceItems): void
    {
        if ($replaceItems) {
            DB::table('payroll_items')->where('payroll_run_id', $runId)->delete();
            $this->insertPayrollItems($runId, $dataset['items']);
        }

        DB::table('payroll_runs')->where('id', $runId)->update([
            'total_gross' => $dataset['total_gross'],
            'total_net' => $dataset['total_net'],
            'total_paid' => 0,
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    /**
     * Giờ công cho người đọc: "8 giờ 5 phút".
     */
    public static function hours(int $minutes): string
    {
        [$hours, $rest] = [intdiv($minutes, 60), $minutes % 60];

        return trim(($hours > 0 ? $hours.' giờ ' : '').($rest > 0 || $hours === 0 ? $rest.' phút' : ''));
    }

    /**
     * Kiểm tra và phê duyệt bảng lương (`draft -> approved`), lưu đối chiếu chênh lệch (D07.13).
     */
    public function approveRun(int $runId, ?string $note, int $actorId): object
    {
        DB::transaction(function () use ($runId, $note, $actorId): void {
            $run = DB::table('payroll_runs')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run !== null, 404, 'Không tìm thấy bảng lương.');

            RbacService::requireBranchAccess((int) $run->branch_id);

            abort_if($run->status === 'locked', 409, 'Bảng lương đã chốt cứng, không thể thay đổi.');
            abort_if($run->status !== 'draft', 409, 'Bảng lương đã được phê duyệt trước đó.');

            $items = DB::table('payroll_items')->where('payroll_run_id', $runId)->get();
            abort_if($items->isEmpty(), 422, 'Bảng lương không có dòng nhân viên nào để phê duyệt.');

            $snapshot = json_decode((string) ($run->snapshot ?? '{}'), true) ?: [];
            $history = is_array($snapshot['history'] ?? null) ? $snapshot['history'] : [];
            $history[] = [
                'event' => 'approved',
                'at' => now()->toDateTimeString(),
                'by' => $actorId,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'total_gross' => (int) $run->total_gross,
                'total_net' => (int) $run->total_net,
            ];
            $snapshot['history'] = $history;
            $snapshot['approved_note'] = $note !== null && trim($note) !== '' ? trim($note) : null;

            DB::table('payroll_runs')->where('id', $runId)->update([
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd07.payroll_approved',
                'payroll_run',
                $runId,
                [
                    'period' => (string) $run->period,
                    'total_gross' => (int) $run->total_gross,
                    'total_net' => (int) $run->total_net,
                    'paid_amount_preserved' => 0,
                ],
                ['status' => 'draft'],
                ['status' => 'approved'],
                $note !== null && trim($note) !== '' ? trim($note) : null,
                (int) $run->branch_id,
                $actorId
            );
        }, 3);

        return $this->findRunOrFail($runId);
    }

    /**
     * Chốt cứng bảng lương (`approved -> locked`), đóng băng snapshot công thức & dữ liệu (D07.14).
     */
    public function lockRun(int $runId, ?string $note, int $actorId): object
    {
        DB::transaction(function () use ($runId, $note, $actorId): void {
            $run = DB::table('payroll_runs')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run !== null, 404, 'Không tìm thấy bảng lương.');

            RbacService::requireBranchAccess((int) $run->branch_id);

            abort_if($run->status === 'locked', 409, 'Bảng lương đã được chốt cứng trước đó.');
            abort_if($run->status !== 'approved', 422, 'Vui lòng phê duyệt bảng lương trước khi chốt cứng.');

            $items = DB::table('payroll_items')->where('payroll_run_id', $runId)->get()->map(fn (object $it): array => [
                'id' => (int) $it->id,
                'user_id' => (int) $it->user_id,
                'worked_minutes' => (int) $it->worked_minutes,
                'overtime_minutes' => (int) $it->overtime_minutes,
                'base_amount' => (int) $it->base_amount,
                'overtime_amount' => (int) $it->overtime_amount,
                'allowance_amount' => (int) $it->allowance_amount,
                'bonus_amount' => (int) $it->bonus_amount,
                'tip_amount' => (int) $it->tip_amount,
                'deduction_amount' => (int) $it->deduction_amount,
                'advance_amount' => (int) $it->advance_amount,
                'net_amount' => (int) $it->net_amount,
                'paid_amount' => (int) $it->paid_amount,
            ])->all();

            $snapshot = json_decode((string) ($run->snapshot ?? '{}'), true) ?: [];
            $history = is_array($snapshot['history'] ?? null) ? $snapshot['history'] : [];
            $history[] = [
                'event' => 'locked',
                'at' => now()->toDateTimeString(),
                'by' => $actorId,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ];

            $snapshot['history'] = $history;
            $snapshot['locked_snapshot'] = [
                'locked_at' => now()->toDateTimeString(),
                'locked_by' => $actorId,
                'rounding_rule' => 'InventoryService::roundVnd (bcmath half away from zero)',
                'formula' => [
                    'hourly' => 'round(regular_minutes * hourly_rate / 60)',
                    'shift' => 'sum(shift_rate_by_code ?? default_shift_rate)',
                    'monthly' => 'round(monthly_salary * worked_units / standard_units)',
                    'overtime' => 'round(overtime_confirmed_minutes * hourly_base * overtime_multiplier_pct / 6000)',
                    'net' => 'max(0, base + overtime + allowance + bonus + tip - deduction - advance)',
                ],
                'frozen_items' => $items,
            ];

            DB::table('payroll_runs')->where('id', $runId)->update([
                'status' => 'locked',
                'locked_at' => now(),
                'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd07.payroll_locked',
                'payroll_run',
                $runId,
                [
                    'period' => (string) $run->period,
                    'total_gross' => (int) $run->total_gross,
                    'total_net' => (int) $run->total_net,
                    'total_paid' => (int) $run->total_paid,
                ],
                ['status' => 'approved'],
                ['status' => 'locked'],
                $note !== null && trim($note) !== '' ? trim($note) : null,
                (int) $run->branch_id,
                $actorId
            );
        }, 3);

        return $this->findRunOrFail($runId);
    }

    /**
     * Ghi nhận thanh toán lương (từng phần hoặc toàn bộ), cập nhật salary_payments, payroll_items, payroll_runs
     * và ghi sổ quỹ finance_cash_book đúng 1 lần qua PaymentService::postFinanceVoucher (D07.15).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function recordPayment(int $runId, int $userId, array $data, ?string $idempotencyKey, int $actorId): array
    {
        $amount = (int) ($data['amount'] ?? 0);
        $method = (string) ($data['method'] ?? 'cash');
        $paidAtInput = trim((string) ($data['paid_at'] ?? ''));
        $paidAt = $paidAtInput === '' ? now()->toDateTimeString() : CarbonImmutable::parse($paidAtInput)->toDateTimeString();
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        abort_if($amount <= 0, 422, 'Số tiền thanh toán lương phải lớn hơn 0.');
        abort_unless(array_key_exists($method, self::PAYMENT_METHODS), 422, 'Phương thức thanh toán lương không hợp lệ.');

        $execute = function () use ($runId, $userId, $amount, $method, $paidAt, $note, $actorId): array {
            $run = DB::table('payroll_runs')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run !== null, 404, 'Không tìm thấy bảng lương.');

            RbacService::requireBranchAccess((int) $run->branch_id);

            abort_unless(
                in_array($run->status, ['approved', 'locked'], true),
                422,
                'Chỉ được phép thanh toán cho bảng lương đã phê duyệt hoặc đã chốt.'
            );

            $item = DB::table('payroll_items')
                ->where('payroll_run_id', $runId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            abort_unless($item !== null, 404, 'Không tìm thấy dòng lương của nhân viên trong bảng lương này.');

            $remaining = (int) $item->net_amount - (int) $item->paid_amount;
            abort_if($remaining <= 0, 422, 'Nhân viên này đã được thanh toán đủ lương trong kỳ.');
            abort_if(
                $amount > $remaining,
                422,
                'Số tiền thanh toán ('.number_format($amount).' đ) vượt quá số lương còn phải trả ('.number_format($remaining).' đ).'
            );

            $empName = (string) (DB::table('employees')->where('user_id', $userId)->value('full_name')
                ?? DB::table('users')->where('id', $userId)->value('name')
                ?? ('NV#'.$userId));

            $paymentNote = $note !== null ? '[PR#'.$runId.'] '.$note : '[PR#'.$runId.'] Chi trả lương kỳ '.$run->period;
            $paymentId = (int) DB::table('salary_payments')->insertGetId([
                'user_id' => $userId,
                'period' => (string) $run->period,
                'amount' => $amount,
                'method' => $method,
                'paid_at' => $paidAt,
                'note' => mb_substr($paymentNote, 0, 255),
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $newPaidAmount = (int) $item->paid_amount + $amount;
            DB::table('payroll_items')->where('id', $item->id)->update([
                'paid_amount' => $newPaidAmount,
                'updated_at' => now(),
            ]);

            $newTotalPaid = (int) DB::table('payroll_items')
                ->where('payroll_run_id', $runId)
                ->sum('paid_amount');

            DB::table('payroll_runs')->where('id', $runId)->update([
                'total_paid' => $newTotalPaid,
                'updated_at' => now(),
            ]);

            $fund = $method === 'cash' ? 'cash' : 'bank';
            $sourceKey = 'd07:salary-payment:'.$paymentId;
            $voucherDescription = 'Chi trả lương kỳ '.$run->period.' — '.$empName;

            $voucherId = PaymentService::postFinanceVoucher(
                'out',
                'salary',
                $amount,
                $fund,
                $voucherDescription,
                $sourceKey,
                $actorId
            );
            // Thu ngân xem được dòng ở két nên lý do không ghi tên người nhận lương.
            $shiftId = $fund === 'cash' ? DrawerCash::forVoucher($voucherId, 'out', $amount, 'Trả lương nhân viên', $actorId, $paidAt) : null;

            AuditService::record(
                'd07.salary_paid',
                'salary_payment',
                $paymentId,
                [
                    'payroll_run_id' => $runId,
                    'period' => (string) $run->period,
                    'user_id' => $userId,
                    'amount' => $amount,
                    'method' => $method,
                    'fund' => $fund,
                    'finance_voucher_id' => $voucherId,
                    'cash_shift_id' => $shiftId,
                    'source_key' => $sourceKey,
                    'remaining_after' => max(0, (int) $item->net_amount - $newPaidAmount),
                ],
                ['paid_amount' => (int) $item->paid_amount],
                ['paid_amount' => $newPaidAmount],
                $note,
                (int) $run->branch_id,
                $actorId
            );

            return [
                'resource_type' => 'salary_payment',
                'resource_id' => $paymentId,
                'status_code' => 201,
                'payment_id' => $paymentId,
                'voucher_id' => $voucherId,
                'source_key' => $sourceKey,
                'paid_amount' => $newPaidAmount,
                'remaining_amount' => max(0, (int) $item->net_amount - $newPaidAmount),
                'run_total_paid' => $newTotalPaid,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.payroll.pay',
                $idempotencyKey,
                [
                    'payroll_run_id' => $runId,
                    'user_id' => $userId,
                    'amount' => $amount,
                    'method' => $method,
                    // Chỉ tính giờ trả do người dùng chọn: giờ hệ thống tự điền đổi từng giây, gửi lại sẽ bị coi là yêu cầu khác.
                    'paid_at' => $paidAtInput === '' ? null : $paidAt,
                    'note' => $note,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Lấy phiếu lương cá nhân của 1 nhân viên trong 1 bảng lương (D07.16).
     *
     * @return array{run: object, item: object, payments: Collection<int, object>}
     */
    public function getPayslip(int $runId, int $userId): array
    {
        $run = $this->findRunOrFail($runId);
        $item = $run->items->firstWhere('user_id', $userId);
        abort_unless($item !== null, 404, 'Không tìm thấy phiếu lương cho nhân viên trong kỳ này.');

        $payments = $run->payments->where('user_id', $userId)->values();

        return [
            'run' => $run,
            'item' => $item,
            'payments' => $payments,
        ];
    }

    /**
     * Danh sách các phiếu lương đã duyệt/chốt của chính nhân viên đang đăng nhập (D07.16).
     *
     * @return Collection<int, object>
     */
    public function listUserPayslips(int $userId): Collection
    {
        return DB::table('payroll_items as pi')
            ->join('payroll_runs as pr', 'pr.id', '=', 'pi.payroll_run_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pr.branch_id')
            ->where('pi.user_id', $userId)
            ->whereIn('pr.status', ['approved', 'locked'])
            ->select([
                'pi.*',
                'pr.period',
                'pr.status as run_status',
                'pr.approved_at',
                'pr.locked_at',
                'b.name as branch_name',
            ])
            ->orderByDesc('pr.id')
            ->get()
            ->map(function (object $row): object {
                $row->payroll_run_id = (int) $row->payroll_run_id;
                $row->net_amount = (int) $row->net_amount;
                $row->paid_amount = (int) $row->paid_amount;
                $row->remaining_amount = max(0, $row->net_amount - $row->paid_amount);

                return $row;
            });
    }

    /**
     * Tra cứu lịch sử trả lương & tình trạng công nợ lương theo kỳ/nhân viên (D07.17).
     *
     * @param  array<string, mixed>  $filters
     * @return array{payments: Collection<int, object>, items: Collection<int, object>, totals: array<string, int>}
     */
    public function listPaymentHistory(array $filters = []): array
    {
        $payQuery = DB::table('salary_payments as sp')
            ->join('users as u', 'u.id', '=', 'sp.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('users as cu', 'cu.id', '=', 'sp.created_by')
            ->select([
                'sp.*',
                'u.name as user_name',
                'u.branch_id',
                'e.code as employee_code',
                'e.full_name as employee_name',
                'cu.name as creator_name',
            ]);

        if (! empty($filters['branch_id'])) {
            ReportScope::applyBranchScope($payQuery, (int) $filters['branch_id'], 'u.branch_id');
        }
        if (! empty($filters['user_id'])) {
            $payQuery->where('sp.user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['period'])) {
            $payQuery->where('sp.period', 'like', trim((string) $filters['period']).'%');
        }
        if (! empty($filters['method']) && array_key_exists($filters['method'], self::PAYMENT_METHODS)) {
            $payQuery->where('sp.method', (string) $filters['method']);
        }

        $payments = $payQuery->orderByDesc('sp.paid_at')->orderByDesc('sp.id')->get()->map(function (object $p): object {
            $p->id = (int) $p->id;
            $p->amount = (int) $p->amount;
            $p->display_name = $p->employee_name ?: $p->user_name;

            return $p;
        });

        $itemQuery = DB::table('payroll_items as pi')
            ->join('payroll_runs as pr', 'pr.id', '=', 'pi.payroll_run_id')
            ->join('users as u', 'u.id', '=', 'pi.user_id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->whereIn('pr.status', ['approved', 'locked'])
            ->select([
                'pi.*',
                'pr.period',
                'pr.status as run_status',
                'pr.branch_id',
                'u.name as user_name',
                'e.code as employee_code',
                'e.full_name as employee_name',
            ]);

        if (! empty($filters['branch_id'])) {
            $itemQuery->where('pr.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['user_id'])) {
            $itemQuery->where('pi.user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['period'])) {
            $itemQuery->where('pr.period', 'like', trim((string) $filters['period']).'%');
        }

        $items = $itemQuery->orderByDesc('pr.id')->orderBy('u.name')->get()->map(function (object $it): object {
            $it->net_amount = (int) $it->net_amount;
            $it->paid_amount = (int) $it->paid_amount;
            $it->remaining_amount = max(0, $it->net_amount - $it->paid_amount);
            $it->payment_status = match (true) {
                $it->net_amount === 0 || $it->paid_amount >= $it->net_amount => 'paid',
                $it->paid_amount > 0 => 'partial',
                default => 'unpaid',
            };
            $it->display_name = $it->employee_name ?: $it->user_name;

            return $it;
        });

        if (! empty($filters['payment_status'])) {
            $targetStatus = (string) $filters['payment_status'];
            $items = $items->filter(fn (object $it): bool => $it->payment_status === $targetStatus)->values();
        }

        $totals = [
            'total_net' => (int) $items->sum('net_amount'),
            'total_paid' => (int) $items->sum('paid_amount'),
            'total_remaining' => (int) $items->sum('remaining_amount'),
            'voucher_paid_sum' => (int) $payments->sum('amount'),
        ];

        return [
            'payments' => $payments,
            'items' => $items,
            'totals' => $totals,
        ];
    }

    /**
     * Xuất bảng lương CSV UTF-8 BOM (D07.18).
     *
     * @return array{headers: list<string>, rows: list<list<string>>, filename: string}
     */
    public function exportPayrollCsv(int $runId, int $actorId): array
    {
        $run = $this->findRunOrFail($runId);
        RbacService::requireBranchAccess($run->branch_id);

        $headers = [
            'Kỳ lương',
            'Trạng thái bảng lương',
            'Mã nhân viên',
            'Họ và tên',
            'Bộ phận',
            'Hình thức lương',
            'Phút công chuẩn',
            'Giờ công chuẩn',
            'Phút tăng ca duyệt',
            'Giờ tăng ca duyệt',
            'Lương cơ bản (VND)',
            'Tiền tăng ca (VND)',
            'Phụ cấp (VND)',
            'Thưởng (VND)',
            'Tiền tip (VND)',
            'Khấu trừ (VND)',
            'Trừ tạm ứng (VND)',
            'Thực lĩnh (VND)',
            'Đã thanh toán (VND)',
            'Còn phải trả (VND)',
        ];

        $rows = [];
        foreach ($run->items as $item) {
            $payBasis = (string) ($item->meta['pay_basis'] ?? 'hourly');
            $rows[] = [
                (string) $run->period,
                self::RUN_STATUSES[$run->status] ?? (string) $run->status,
                (string) ($item->employee_code ?? ('U-'.$item->user_id)),
                (string) $item->display_name,
                (string) ($item->department ?? ''),
                PayrollRuleService::PAY_BASES[$payBasis] ?? $payBasis,
                (string) $item->worked_minutes,
                AttendanceService::formatHoursFromMinutes($item->worked_minutes),
                (string) $item->overtime_minutes,
                AttendanceService::formatHoursFromMinutes($item->overtime_minutes),
                (string) $item->base_amount,
                (string) $item->overtime_amount,
                (string) $item->allowance_amount,
                (string) $item->bonus_amount,
                (string) $item->tip_amount,
                (string) $item->deduction_amount,
                (string) $item->advance_amount,
                (string) $item->net_amount,
                (string) $item->paid_amount,
                (string) $item->remaining_amount,
            ];
        }

        AuditService::record(
            'd07.payroll_exported',
            'payroll_run',
            $runId,
            ['period' => (string) $run->period, 'row_count' => count($rows)],
            null,
            null,
            null,
            $run->branch_id,
            $actorId
        );

        $safePeriod = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $run->period) ?: (string) $runId;

        return [
            'headers' => $headers,
            'rows' => $rows,
            'filename' => 'bang-luong-'.$safePeriod.'.csv',
        ];
    }

    /**
     * Tính toàn bộ dữ liệu bảng lương cho kỳ thường.
     *
     * @param  array{period: string, base_period: string, is_supplement: bool, suffix: string|null, from_date: string, to_date: string}  $parsed
     * @param  array<string, mixed>  $manualItems
     * @return array<string, mixed>
     */
    private function computePayrollDataset(array $parsed, int $branchId, array $manualItems, ?int $excludeDraftRunId, array $keptRates = []): array
    {
        $basePeriod = $parsed['base_period'];
        $fromDate = $parsed['from_date'];
        $toDate = $parsed['to_date'];

        $preview = $this->previewAttendanceAndWarnings($basePeriod, $branchId);
        $attSummary = $preview['attendance_summary'];
        $attByUser = $attSummary['rows']->keyBy('user_id');

        $entries = $this->rules->listPeriodEntries($basePeriod, $branchId);
        $policy = $this->rules->resolveBranchPolicy($branchId, $toDate);

        // Lấy danh sách bản ghi chấm công chi tiết từ D06 để tính lương theo mã ca / số ngày công
        $attRecords = $this->attendance->listAttendanceRecords([
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'branch_id' => $branchId,
        ]);
        $shiftCodeMap = DB::table('work_shifts')->pluck('code', 'id')->all();

        $paidLeaveDaysByUser = $this->countPaidLeaveDaysByUser($fromDate, $toDate, $branchId);

        $staffRows = DB::table('users as u')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->where(fn (Builder $staff): Builder => ReportScope::applyBranchScope($staff, $branchId, 'u.branch_id'))
            ->where('u.active', true)
            ->where(function ($q): void {
                $q->whereNull('e.status')->orWhere('e.status', '!=', 'resigned');
            })
            ->select([
                'u.id as user_id',
                'u.name as user_name',
                'u.role as user_role',
                'e.id as employee_id',
                'e.code as employee_code',
                'e.full_name',
                'e.department',
                'e.employment_type',
            ])
            ->get()
            ->keyBy('user_id');

        // Hợp nhất mọi user có trong chi nhánh hoặc có công / có khoản cộng trừ trong kỳ
        $userIds = collect($staffRows->keys())
            ->merge($attByUser->keys())
            ->merge($entries['bonuses']->pluck('user_id'))
            ->merge($entries['deductions']->pluck('user_id'))
            ->merge($entries['advances']->pluck('user_id'))
            ->merge(array_map('intval', array_keys($manualItems)))
            ->filter(fn ($id): bool => (int) $id > 0)
            ->unique()
            ->values();

        // Tính phân bổ tiền tip cho các quỹ tip trong kỳ (D07.09)
        $tipAllocations = $this->computeTipAllocations($entries['tip_pools'], $userIds->all(), $attByUser);

        $items = [];
        $totalGross = 0;
        $totalNet = 0;

        foreach ($userIds as $uid) {
            $uid = (int) $uid;
            $att = $attByUser->get($uid);
            $userRecs = $attRecords->where('user_id', $uid);
            $rate = $this->rules->resolveEffectiveRateForUser($uid, $branchId, $toDate);
            // Mức có ngày hiệu lực đã đúng theo từng tháng; hồ sơ chỉ ghi mức hiện nay nên mới cần mức giữ lại.
            if ($rate['entry_id'] === null) {
                $rate = [...$rate, ...($keptRates[$uid] ?? [])];
            }

            $regularMinutes = (int) ($att->regular_minutes ?? 0);
            $confirmedOtMinutes = (int) ($att->overtime_confirmed_minutes ?? 0);
            $workedShifts = (int) ($att->worked_shifts ?? 0);
            $lateCount = (int) ($att->late_count ?? 0);
            $leaveDays = (int) ($att->leave_days ?? 0);
            $paidLeaveDays = (int) ($paidLeaveDaysByUser[$uid] ?? 0);

            $hasAnyActivity = $att !== null
                || $entries['bonuses']->where('user_id', $uid)->isNotEmpty()
                || $entries['deductions']->where('user_id', $uid)->isNotEmpty()
                || ($tipAllocations[$uid] ?? 0) > 0
                || isset($manualItems[(string) $uid])
                || isset($manualItems[$uid])
                || ($rate['pay_basis'] === 'monthly' && $rate['monthly_salary'] > 0 && $paidLeaveDays > 0);

            if (! $hasAnyActivity) {
                continue;
            }

            $baseAmount = $this->computeBaseAmount(
                $rate,
                $regularMinutes,
                $workedShifts,
                $paidLeaveDays,
                $userRecs,
                $shiftCodeMap
            );
            $overtimeAmount = $this->computeOvertimeAmount($rate, $confirmedOtMinutes);

            // Phụ cấp (D07.05)
            $allowanceAmount = 0;
            $appliedAllowances = [];
            foreach ($entries['allowances'] as $al) {
                if ($al->user_id !== null && (int) $al->user_id !== $uid) {
                    continue;
                }
                if ($workedShifts < (int) ($al->min_shifts ?? 0)) {
                    continue;
                }
                if (isset($al->max_late_count) && $al->max_late_count !== null && $lateCount > (int) $al->max_late_count) {
                    continue;
                }
                $allowanceAmount += (int) $al->amount;
                $appliedAllowances[] = ['title' => $al->title, 'amount' => (int) $al->amount];
            }

            // Thưởng (D07.06)
            $bonusEntries = $entries['bonuses']->where('user_id', $uid);
            $bonusAmount = (int) $bonusEntries->sum('amount');

            // Tip (D07.09)
            $tipAmount = (int) ($tipAllocations[$uid] ?? 0);

            // Override thủ công nếu truyền vào (cho phép cộng thêm ở bước nháp)
            $manual = $manualItems[$uid] ?? $manualItems[(string) $uid] ?? [];
            if (is_array($manual)) {
                $allowanceAmount += max(0, (int) ($manual['allowance_delta'] ?? 0));
                $bonusAmount += max(0, (int) ($manual['bonus_delta'] ?? 0));
            }

            $grossAmount = $baseAmount + $overtimeAmount + $allowanceAmount + $bonusAmount + $tipAmount;

            // Khấu trừ hợp lệ + kiểm tra trần % (D07.07)
            $deductionEntries = $entries['deductions']->where('user_id', $uid);
            $deductionAmount = (int) $deductionEntries->sum('amount');
            if (is_array($manual)) {
                $deductionAmount += max(0, (int) ($manual['deduction_delta'] ?? 0));
            }

            if ($deductionAmount > 0) {
                $caps = $deductionEntries->pluck('max_percent_cap')->filter()->map(fn ($v): int => (int) $v)->all();
                $effectiveCapPct = $caps !== [] ? min($caps) : $policy['deduction_cap_pct'];
                $maxAllowed = InventoryService::roundVnd(bcdiv(bcmul((string) $grossAmount, (string) $effectiveCapPct, 4), '100', 4));
                abort_if(
                    $deductionAmount > $maxAllowed,
                    422,
                    'Khấu trừ của nhân viên #'.$uid.' ('.number_format($deductionAmount).' đ) vượt quá giới hạn trần '.$effectiveCapPct.'% thu nhập gộp ('.number_format($maxAllowed).' đ).'
                );
            }

            // Tạm ứng còn phải khấu trừ (D07.08)
            $advBal = $this->rules->advanceBalanceForUser($uid, $branchId, $basePeriod);
            $remainingAdv = $advBal['remaining_advance'];
            $availableForAdvance = max(0, $grossAmount - $deductionAmount);

            if (is_array($manual) && array_key_exists('advance_deduct_amount', $manual) && $manual['advance_deduct_amount'] !== null && $manual['advance_deduct_amount'] !== '') {
                $advanceAmount = max(0, (int) $manual['advance_deduct_amount']);
                abort_if(
                    $advanceAmount > $remainingAdv,
                    422,
                    'Số khấu trừ tạm ứng của nhân viên #'.$uid.' vượt quá tổng tạm ứng chưa trừ ('.number_format($remainingAdv).' đ).'
                );
                abort_if(
                    $advanceAmount > $availableForAdvance,
                    422,
                    'Số khấu trừ tạm ứng vượt quá thu nhập còn lại sau khấu trừ.'
                );
            } else {
                $advanceAmount = min($remainingAdv, $availableForAdvance);
            }

            $netAmount = max(0, $grossAmount - $deductionAmount - $advanceAmount);

            $staffObj = $staffRows->get($uid);
            $itemMeta = [
                'pay_basis' => $rate['pay_basis'],
                'hourly_rate' => $rate['hourly_rate'],
                'shift_rate' => $rate['shift_rate'],
                'monthly_salary' => $rate['monthly_salary'],
                'overtime_multiplier_pct' => $rate['overtime_multiplier_pct'],
                'effective_date' => $rate['effective_date'],
                'worked_shifts' => $workedShifts,
                'effective_minutes' => (int) ($att->effective_minutes ?? 0),
                'late_count' => $lateCount,
                'late_minutes' => (int) ($att->late_minutes ?? 0),
                'early_leave_count' => (int) ($att->early_leave_count ?? 0),
                'absent_count' => (int) ($att->absent_count ?? 0),
                'leave_days' => $leaveDays,
                'paid_leave_days' => $paidLeaveDays,
                'allowances' => $appliedAllowances,
                'advance_balance_before' => $remainingAdv,
                'advance_balance_after' => max(0, $remainingAdv - $advanceAmount),
                'display_name' => $staffObj ? ($staffObj->full_name ?: $staffObj->user_name) : ($att->full_name ?? 'NV#'.$uid),
            ];

            $items[] = [
                'user_id' => $uid,
                'worked_minutes' => $regularMinutes,
                'overtime_minutes' => $confirmedOtMinutes,
                'base_amount' => $baseAmount,
                'overtime_amount' => $overtimeAmount,
                'allowance_amount' => $allowanceAmount,
                'bonus_amount' => $bonusAmount,
                'tip_amount' => $tipAmount,
                'deduction_amount' => $deductionAmount,
                'advance_amount' => $advanceAmount,
                'gross_amount' => $grossAmount,
                'net_amount' => $netAmount,
                'paid_amount' => 0,
                'note' => json_encode($itemMeta, JSON_UNESCAPED_UNICODE),
            ];

            $totalGross += $grossAmount;
            $totalNet += $netAmount;
        }

        return [
            'items' => $items,
            'total_gross' => $totalGross,
            'total_net' => $totalNet,
            'policy' => $policy,
            'warnings' => $preview['warnings'],
            'attendance_totals' => $attSummary['totals'],
            'rules_snapshot' => [
                'allowance_count' => $entries['allowances']->count(),
                'bonus_count' => $entries['bonuses']->count(),
                'deduction_count' => $entries['deductions']->count(),
                'advance_count' => $entries['advances']->count(),
                'tip_pool_count' => $entries['tip_pools']->count(),
            ],
        ];
    }

    /**
     * Tính bảng lương bổ sung (`2026-12#S1`): lấy phần chênh lệch so với các bảng lương đã duyệt/chốt trong cùng kỳ gốc
     * cộng thêm các điều chỉnh bổ sung thủ công (nếu có) (D07.14).
     *
     * @param  array{period: string, base_period: string, is_supplement: bool, suffix: string|null, from_date: string, to_date: string}  $parsed
     * @param  array<string, mixed>  $manualItems
     * @return array<string, mixed>
     */
    private function computeSupplementDataset(array $parsed, int $branchId, array $manualItems): array
    {
        $basePeriod = $parsed['base_period'];
        $fullDataset = $this->computePayrollDataset($parsed, $branchId, [], null);

        $priorItems = DB::table('payroll_items as pi')
            ->join('payroll_runs as pr', 'pr.id', '=', 'pi.payroll_run_id')
            ->where('pr.branch_id', $branchId)
            ->whereIn('pr.status', ['approved', 'locked'])
            ->where(function ($q) use ($basePeriod): void {
                $q->where('pr.period', $basePeriod)
                    ->orWhere('pr.period', 'like', $basePeriod.'#%');
            })
            ->get();

        $priorByUser = [];
        foreach ($priorItems as $pi) {
            $uid = (int) $pi->user_id;
            if (! isset($priorByUser[$uid])) {
                $priorByUser[$uid] = [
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
                ];
            }
            foreach (array_keys($priorByUser[$uid]) as $k) {
                $priorByUser[$uid][$k] += (int) $pi->{$k};
            }
        }

        $fullByUser = collect($fullDataset['items'])->keyBy('user_id');
        $allUserIds = $fullByUser->keys()
            ->merge(array_keys($priorByUser))
            ->merge(array_map('intval', array_keys($manualItems)))
            ->unique()
            ->values();

        $suppItems = [];
        $totalGross = 0;
        $totalNet = 0;

        foreach ($allUserIds as $uid) {
            $uid = (int) $uid;
            $full = $fullByUser->get($uid);
            $prior = $priorByUser[$uid] ?? [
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
            ];

            $manual = $manualItems[$uid] ?? $manualItems[(string) $uid] ?? [];
            $manualBonus = is_array($manual) ? max(0, (int) ($manual['bonus_amount'] ?? 0)) : 0;
            $manualAllowance = is_array($manual) ? max(0, (int) ($manual['allowance_amount'] ?? 0)) : 0;
            $manualBase = is_array($manual) ? max(0, (int) ($manual['base_amount'] ?? 0)) : 0;
            $manualDeduction = is_array($manual) ? max(0, (int) ($manual['deduction_amount'] ?? 0)) : 0;
            $manualNote = is_array($manual) && ! empty($manual['reason']) ? trim((string) $manual['reason']) : null;

            $dWorked = max(0, (int) ($full['worked_minutes'] ?? 0) - $prior['worked_minutes']);
            $dOtMin = max(0, (int) ($full['overtime_minutes'] ?? 0) - $prior['overtime_minutes']);
            $dBase = max(0, (int) ($full['base_amount'] ?? 0) - $prior['base_amount']) + $manualBase;
            $dOtAmt = max(0, (int) ($full['overtime_amount'] ?? 0) - $prior['overtime_amount']);
            $dAllowance = max(0, (int) ($full['allowance_amount'] ?? 0) - $prior['allowance_amount']) + $manualAllowance;
            $dBonus = max(0, (int) ($full['bonus_amount'] ?? 0) - $prior['bonus_amount']) + $manualBonus;
            $dTip = max(0, (int) ($full['tip_amount'] ?? 0) - $prior['tip_amount']);
            $dDeduction = max(0, (int) ($full['deduction_amount'] ?? 0) - $prior['deduction_amount']) + $manualDeduction;
            $dGross = $dBase + $dOtAmt + $dAllowance + $dBonus + $dTip;
            $dAdvance = min((int) ($full['advance_amount'] ?? 0), max(0, $dGross - $dDeduction));

            $dNet = max(0, $dGross - $dDeduction - $dAdvance);

            if ($dGross === 0 && $dDeduction === 0 && $dAdvance === 0 && $dNet === 0) {
                continue;
            }

            $meta = $full ? (json_decode((string) $full['note'], true) ?: []) : [];
            $meta['is_supplement'] = true;
            $meta['supplement_reason'] = $manualNote ?? 'Bổ sung chênh lệch sau chốt kỳ '.$basePeriod;

            $suppItems[] = [
                'user_id' => $uid,
                'worked_minutes' => $dWorked,
                'overtime_minutes' => $dOtMin,
                'base_amount' => $dBase,
                'overtime_amount' => $dOtAmt,
                'allowance_amount' => $dAllowance,
                'bonus_amount' => $dBonus,
                'tip_amount' => $dTip,
                'deduction_amount' => $dDeduction,
                'advance_amount' => $dAdvance,
                'gross_amount' => $dGross,
                'net_amount' => $dNet,
                'paid_amount' => 0,
                'note' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ];

            $totalGross += $dGross;
            $totalNet += $dNet;
        }

        return [
            'items' => $suppItems,
            'total_gross' => $totalGross,
            'total_net' => $totalNet,
            'policy' => $fullDataset['policy'],
            'warnings' => $fullDataset['warnings'],
            'attendance_totals' => $fullDataset['attendance_totals'],
            'rules_snapshot' => $fullDataset['rules_snapshot'],
        ];
    }

    /**
     * @param  array<string, mixed>  $rate
     * @param  Collection<int, object>  $userAttendanceRecords
     * @param  array<int, string>  $shiftCodeMap
     */
    private function computeBaseAmount(
        array $rate,
        int $regularMinutes,
        int $workedShifts,
        int $paidLeaveDays,
        Collection $userAttendanceRecords,
        array $shiftCodeMap
    ): int {
        $basis = (string) ($rate['pay_basis'] ?? 'hourly');

        if ($basis === 'shift') {
            $defaultShiftRate = (int) ($rate['shift_rate'] ?? 0);
            $shiftRates = is_array($rate['shift_rates'] ?? null) ? $rate['shift_rates'] : [];
            $sum = 0;
            $counted = 0;

            foreach ($userAttendanceRecords as $rec) {
                if ($rec->status === 'absent' && $rec->approved_adjustment === null) {
                    continue;
                }
                if ($rec->check_out_at === null && $rec->approved_adjustment === null) {
                    continue;
                }
                $shiftId = $rec->meta['work_shift_id'] ?? null;
                $shiftCode = $shiftId !== null && isset($shiftCodeMap[(int) $shiftId])
                    ? strtoupper((string) $shiftCodeMap[(int) $shiftId])
                    : null;

                $sum += ($shiftCode !== null && isset($shiftRates[$shiftCode]))
                    ? (int) $shiftRates[$shiftCode]
                    : $defaultShiftRate;
                $counted++;
            }

            if ($workedShifts > $counted) {
                $sum += ($workedShifts - $counted) * $defaultShiftRate;
            }

            return $sum;
        }

        if ($basis === 'monthly') {
            $monthlySalary = (int) ($rate['monthly_salary'] ?? 0);
            $proration = (string) ($rate['monthly_proration'] ?? 'days');

            if ($proration === 'fixed') {
                return ($workedShifts > 0 || $regularMinutes > 0 || $paidLeaveDays > 0) ? $monthlySalary : 0;
            }

            if ($proration === 'hours') {
                $stdMinutes = max(1, (int) ($rate['standard_hours'] ?? PayrollRuleService::DEFAULT_STANDARD_HOURS) * 60);

                return InventoryService::roundVnd(
                    bcdiv(bcmul((string) $monthlySalary, (string) $regularMinutes, 4), (string) $stdMinutes, 4)
                );
            }

            // Phân bổ theo ngày/ca công thực tế + nghỉ phép hưởng lương trên số ngày công chuẩn
            $distinctWorkDates = $userAttendanceRecords
                ->filter(fn (object $rec): bool => ! ($rec->status === 'absent' && $rec->approved_adjustment === null)
                    && ($rec->check_out_at !== null || $rec->approved_adjustment !== null))
                ->pluck('work_date')
                ->unique()
                ->count();

            $workedUnits = max($distinctWorkDates, $workedShifts > 0 ? 1 : 0) + $paidLeaveDays;
            if ($workedUnits <= 0) {
                return 0;
            }
            $stdDays = max(1, (int) ($rate['standard_days'] ?? PayrollRuleService::DEFAULT_STANDARD_DAYS));

            return InventoryService::roundVnd(
                bcdiv(bcmul((string) $monthlySalary, (string) $workedUnits, 4), (string) $stdDays, 4)
            );
        }

        // Mặc định: tính theo giờ công chuẩn (D07.01)
        $hourlyRate = (int) ($rate['hourly_rate'] ?? 0);

        return InventoryService::roundVnd(
            bcdiv(bcmul((string) $regularMinutes, (string) $hourlyRate, 4), '60', 4)
        );
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function computeOvertimeAmount(array $rate, int $confirmedOtMinutes): int
    {
        if ($confirmedOtMinutes <= 0) {
            return 0;
        }

        $otPct = max(100, (int) ($rate['overtime_multiplier_pct'] ?? PayrollRuleService::DEFAULT_OVERTIME_MULTIPLIER_PCT));
        $basis = (string) ($rate['pay_basis'] ?? 'hourly');

        if ((int) ($rate['hourly_rate'] ?? 0) > 0) {
            $hourlyBase = (string) ((int) $rate['hourly_rate']);
        } elseif ($basis === 'shift' && (int) ($rate['shift_rate'] ?? 0) > 0) {
            $hourlyBase = bcdiv((string) ((int) $rate['shift_rate']), '8', 4);
        } elseif ($basis === 'monthly' && (int) ($rate['monthly_salary'] ?? 0) > 0) {
            $stdHours = max(1, (int) ($rate['standard_hours'] ?? PayrollRuleService::DEFAULT_STANDARD_HOURS));
            $hourlyBase = bcdiv((string) ((int) $rate['monthly_salary']), (string) $stdHours, 4);
        } else {
            $hourlyBase = '0';
        }

        return InventoryService::roundVnd(
            bcdiv(
                bcmul(bcmul((string) $confirmedOtMinutes, $hourlyBase, 4), (string) $otPct, 4),
                '6000',
                4
            )
        );
    }

    /**
     * @param  Collection<int, object>  $tipPools
     * @param  list<int>  $branchUserIds
     * @param  Collection<int, object>  $attByUser
     * @return array<int, int>
     */
    private function computeTipAllocations(Collection $tipPools, array $branchUserIds, Collection $attByUser): array
    {
        $totals = array_fill_keys($branchUserIds, 0);

        foreach ($tipPools as $pool) {
            $poolAmount = max(0, (int) ($pool->total_amount ?? 0));
            if ($poolAmount <= 0) {
                continue;
            }
            $rule = (string) ($pool->distribution_rule ?? 'by_shifts');
            $explicitIds = array_values(array_unique(array_filter(array_map('intval', (array) ($pool->eligible_user_ids ?? [])))));

            $candidates = $explicitIds !== []
                ? $explicitIds
                : $attByUser->filter(fn (object $r): bool => (int) $r->worked_shifts > 0 || (int) $r->regular_minutes > 0)
                    ->keys()
                    ->map(fn ($id): int => (int) $id)
                    ->all();

            if ($candidates === []) {
                $candidates = $branchUserIds;
            }

            $weights = [];
            foreach ($candidates as $uid) {
                $att = $attByUser->get($uid);
                $weights[$uid] = match ($rule) {
                    'equal' => 1,
                    'by_minutes' => max(0, (int) ($att->regular_minutes ?? 0)),
                    default => max(0, (int) ($att->worked_shifts ?? 0)),
                };
            }

            $allocated = PayrollRuleService::allocateTipInteger($poolAmount, $weights);
            foreach ($allocated as $uid => $share) {
                $totals[$uid] = ($totals[$uid] ?? 0) + $share;
            }
        }

        return $totals;
    }

    /**
     * @return array<int, int>
     */
    private function countPaidLeaveDaysByUser(string $fromDate, string $toDate, int $branchId): array
    {
        $leaves = DB::table('leave_requests as lr')
            ->join('users as u', 'u.id', '=', 'lr.user_id')
            ->where(fn (Builder $staff): Builder => ReportScope::applyBranchScope($staff, $branchId, 'u.branch_id'))
            ->whereNotIn('lr.kind', ['shift_swap', 'unpaid'])
            ->where('lr.status', 'approved')
            ->where('lr.start_date', '<=', $toDate)
            ->where('lr.end_date', '>=', $fromDate)
            ->select(['lr.user_id', 'lr.start_date', 'lr.end_date'])
            ->get();

        $pStart = CarbonImmutable::parse($fromDate);
        $pEnd = CarbonImmutable::parse($toDate);
        $result = [];

        foreach ($leaves as $lv) {
            $lStart = CarbonImmutable::parse((string) $lv->start_date);
            $lEnd = CarbonImmutable::parse((string) $lv->end_date);
            $cStart = $lStart->gt($pStart) ? $lStart : $pStart;
            $cEnd = $lEnd->lt($pEnd) ? $lEnd : $pEnd;
            if ($cEnd->gte($cStart)) {
                $days = $cStart->diffInDays($cEnd) + 1;
                $uid = (int) $lv->user_id;
                $result[$uid] = ($result[$uid] ?? 0) + $days;
            }
        }

        return $result;
    }

    /**
     * So sánh tổng hợp kỳ hiện tại với kỳ đã duyệt/chốt gần nhất trước đó (D07.13).
     *
     * @param  list<array<string, mixed>>  $currentItems
     * @return array<string, mixed>|null
     */
    private function buildComparisonWithPreviousRun(int $branchId, string $basePeriod, array $currentItems, ?int $excludeRunId): ?array
    {
        $prevRunQuery = DB::table('payroll_runs')
            ->where('branch_id', $branchId)
            ->whereIn('status', ['approved', 'locked'])
            ->where('period', '<', $basePeriod);

        if ($excludeRunId !== null) {
            $prevRunQuery->where('id', '!=', $excludeRunId);
        }

        $prevRun = $prevRunQuery->orderByDesc('period')->orderByDesc('id')->first();
        if (! $prevRun) {
            return null;
        }

        $prevItemsByUser = DB::table('payroll_items')
            ->where('payroll_run_id', $prevRun->id)
            ->get()
            ->keyBy('user_id');

        $currentTotalNet = array_sum(array_column($currentItems, 'net_amount'));
        $currentTotalGross = array_sum(array_column($currentItems, 'gross_amount'));

        $byUser = [];
        foreach ($currentItems as $cur) {
            $uid = (int) $cur['user_id'];
            $prevItem = $prevItemsByUser->get($uid);
            $prevNet = $prevItem ? (int) $prevItem->net_amount : 0;
            $byUser[$uid] = [
                'prev_net' => $prevNet,
                'cur_net' => (int) $cur['net_amount'],
                'delta_net' => (int) $cur['net_amount'] - $prevNet,
            ];
        }

        return [
            'previous_run_id' => (int) $prevRun->id,
            'previous_period' => (string) $prevRun->period,
            'previous_total_gross' => (int) $prevRun->total_gross,
            'previous_total_net' => (int) $prevRun->total_net,
            'delta_total_gross' => $currentTotalGross - (int) $prevRun->total_gross,
            'delta_total_net' => $currentTotalNet - (int) $prevRun->total_net,
            'by_user' => $byUser,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function insertPayrollItems(int $runId, array $items): void
    {
        $seenUsers = [];
        foreach ($items as $item) {
            $uid = (int) $item['user_id'];
            abort_if(isset($seenUsers[$uid]), 409, 'Phát hiện trùng lặp nhân viên trong bảng lương.');
            $seenUsers[$uid] = true;

            DB::table('payroll_items')->insert([
                'payroll_run_id' => $runId,
                'user_id' => $uid,
                'worked_minutes' => (int) $item['worked_minutes'],
                'overtime_minutes' => (int) $item['overtime_minutes'],
                'base_amount' => (int) $item['base_amount'],
                'overtime_amount' => (int) $item['overtime_amount'],
                'allowance_amount' => (int) $item['allowance_amount'],
                'bonus_amount' => (int) $item['bonus_amount'],
                'tip_amount' => (int) $item['tip_amount'],
                'deduction_amount' => (int) $item['deduction_amount'],
                'advance_amount' => (int) $item['advance_amount'],
                'net_amount' => (int) $item['net_amount'],
                'paid_amount' => 0,
                'note' => (string) $item['note'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
