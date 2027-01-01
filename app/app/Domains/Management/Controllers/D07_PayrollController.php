<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D07_Payroll\PayrollAutoService;
use App\Domains\Management\Services\D07_Payroll\PayrollRuleService;
use App\Domains\Management\Services\D07_Payroll\PayrollService;
use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D07 — Quản lý tiền lương (D07.01..D07.18).
 */
class D07_PayrollController extends DomainController
{
    public function __construct(
        private readonly PayrollService $payroll,
        private readonly PayrollRuleService $rules,
        private readonly PayrollAutoService $auto,
    ) {}

    /**
     * Danh sách bảng lương theo kỳ (D07.12, D07.13, D07.14).
     */
    public function index(Request $request): View|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);

        $filters = [
            'period' => $request->query('period'),
            'status' => $request->query('status'),
            'branch_id' => $request->query('branch_id'),
        ];

        if (! $isOwner && ! empty($actor->branch_id)) {
            $filters['branch_id'] = (int) $actor->branch_id;
        } elseif (! empty($filters['branch_id'])) {
            $this->requireBranch((int) $filters['branch_id']);
        }

        $autoProblems = $this->refreshAutoPayroll();
        $runs = $this->payroll->listRuns($filters);
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $defaultPeriod = now()->format('Y-m');

        if ($request->expectsJson()) {
            return response()->json(['data' => $runs]);
        }

        return view('admin.d07.index', [
            'viewMode' => 'runs',
            'runs' => $runs->each(function (object $run): void {
                $run->is_auto = $this->auto->keeps($run);
            }),
            'auto' => $this->auto->setting(),
            'autoProblems' => $autoProblems,
            'filters' => $filters,
            'branches' => $branches,
            'statuses' => PayrollService::RUN_STATUSES,
            'defaultPeriod' => $defaultPeriod,
            'defaultBranchId' => $this->resolveBranchId($actor, $filters['branch_id']),
            'isOwner' => $isOwner,
        ]);
    }

    /**
     * Bật hoặc tắt bảng lương tự lập (D07.11); chỉ chủ quán, vì nó áp dụng cho mọi cơ sở.
     */
    public function saveAuto(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        abort_unless(RbacService::hasAnyRole(['owner'], $actor), 403, 'Chỉ chủ quán được bật hoặc tắt bảng lương tự lập.');
        $request->validate(['on' => ['required', 'boolean']]);

        if ($request->boolean('on')) {
            $this->auto->turnOn((int) $actor->id);
            $message = 'Đã bật. Từ tháng này, mỗi tháng máy tự lập một bảng lương.';
        } else {
            $this->auto->turnOff((int) $actor->id);
            $message = 'Đã tắt. Các bảng lương đã có vẫn giữ nguyên.';
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $this->auto->setting()]);
        }

        return redirect()->route('d07.index')->with('success', $message);
    }

    /**
     * Đưa các bảng lương tự lập về đúng giờ công hiện tại ngay trước khi hiện ra (D07.11).
     *
     * @return list<string> những bảng chưa cập nhật được và lý do, chỉ của các cơ sở người này được xem
     */
    private function refreshAutoPayroll(): array
    {
        return collect($this->auto->refresh()['problems'])
            ->filter(fn (array $problem): bool => RbacService::canAccessBranch($problem['branch_id']))
            ->pluck('message')->values()->all();
    }

    /**
     * Màn hình tổng hợp công từ D06, cảnh báo thiếu dữ liệu & lập bảng lương nháp (D07.10..D07.12).
     */
    public function create(Request $request): View|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);

        $period = (string) $request->query('period', now()->format('Y-m'));
        $branchId = $this->resolveBranchId($actor, $request->query('branch_id'));
        $this->requireBranch($branchId);

        $preview = $this->payroll->previewAttendanceAndWarnings($period, $branchId);
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();

        if ($request->expectsJson()) {
            return response()->json($preview);
        }

        return view('admin.d07.index', [
            'viewMode' => 'create',
            'period' => $preview['period_info']['period'],
            'basePeriod' => $preview['period_info']['base_period'],
            'preview' => $preview,
            'branches' => $branches,
            'branchId' => $branchId,
            'defaultPeriod' => $preview['period_info']['base_period'],
            'defaultBranchId' => $branchId,
            'statuses' => PayrollService::RUN_STATUSES,
            'isOwner' => $isOwner,
        ]);
    }

    /**
     * Tạo bảng lương nháp cho kỳ (chính thức hoặc bổ sung) (D07.11, D07.12, D07.14).
     */
    public function storeRun(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'period' => ['required', 'string', 'max:20', 'regex:/^\d{4}-\d{2}(?:[#-][A-Za-z0-9]{1,12})?$/'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'is_supplement' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
            'manual_items' => ['nullable', 'array'],
        ], [
            'period.required' => 'Vui lòng nhập kỳ lương.',
            'period.regex' => 'Kỳ lương phải theo định dạng YYYY-MM hoặc YYYY-MM#S1.',
        ]);

        $data['branch_id'] = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $run = $this->payroll->createPayrollRun($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã tạo bảng lương nháp.', 'data' => $run], 201);
        }

        return redirect()
            ->route('d07.runs.show', $run->id)
            ->with('success', 'Đã tạo bảng lương kỳ '.$run->period.' ở trạng thái nháp.');
    }

    /**
     * Chi tiết bảng lương kỳ (D07.12..D07.15).
     */
    public function show(Request $request, int $runId): View|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $autoProblems = $this->refreshAutoPayroll();
        $run = $this->payroll->findRunOrFail($runId);
        $this->requireBranch($run->branch_id);

        if ($request->expectsJson()) {
            return response()->json(['data' => $run]);
        }

        $isAuto = $this->auto->keeps($run);
        $monthIsOver = $run->base_period < now()->format('Y-m');

        return view('admin.d07.show', [
            'run' => $run,
            'isAuto' => $isAuto,
            'autoProblems' => $autoProblems,
            'monthIsOver' => $monthIsOver,
            'rateChanges' => $isAuto && $monthIsOver ? $this->payroll->ratesChangedSince($run) : [],
            'statuses' => PayrollService::RUN_STATUSES,
            'paymentMethods' => PayrollService::PAYMENT_METHODS,
            'payBases' => PayrollRuleService::PAY_BASES,
        ]);
    }

    /**
     * Tính lại bảng lương nháp (D07.11, D07.14 chặn nếu đã chốt).
     */
    public function recalculate(Request $request, int $runId): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $data = $request->validate([
            'manual_items' => ['nullable', 'array'],
        ]);

        $run = $this->payroll->recalculateRun($runId, $data['manual_items'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã tính lại bảng lương nháp.', 'data' => $run]);
        }

        return back()->with('success', 'Đã tính lại số liệu bảng lương nháp.');
    }

    /**
     * Phê duyệt bảng lương (draft -> approved) (D07.13).
     */
    public function approve(Request $request, int $runId): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'seen_total_net' => ['nullable', 'integer'],
        ]);

        $problems = $this->auto->refresh()['problems'];
        $run = $this->payroll->findRunOrFail($runId);
        $this->requireBranch($run->branch_id);
        foreach ($problems as $problem) {
            abort_if($problem['branch_id'] === $run->branch_id && $problem['period'] === $run->period, 422, $problem['message']);
        }
        abort_if(
            isset($data['seen_total_net']) && (int) $data['seen_total_net'] !== $run->total_net,
            409,
            'Giờ công hoặc mức lương vừa thay đổi nên bảng này đã được tính lại. Xem lại số mới rồi bấm Phê duyệt lần nữa.'
        );

        $run = $this->payroll->approveRun($runId, $data['note'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã phê duyệt bảng lương.', 'data' => $run]);
        }

        return back()->with('success', 'Đã phê duyệt bảng lương kỳ '.$run->period.'.');
    }

    /**
     * Chốt cứng bảng lương (approved -> locked) (D07.14).
     */
    public function lock(Request $request, int $runId): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $run = $this->payroll->lockRun($runId, $data['note'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã chốt cứng bảng lương.', 'data' => $run]);
        }

        return back()->with('success', 'Đã chốt cứng bảng lương kỳ '.$run->period.'. Mọi điều chỉnh sau chốt phải lập bảng lương bổ sung.');
    }

    /**
     * Ghi nhận thanh toán lương một phần hoặc toàn bộ và ghi sổ quỹ (D07.15).
     */
    public function pay(Request $request, int $runId): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', Rule::in(array_keys(PayrollService::PAYMENT_METHODS))],
            'paid_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'user_id.required' => 'Vui lòng chọn nhân viên cần trả lương.',
            'amount.required' => 'Vui lòng nhập số tiền thanh toán.',
            'amount.min' => 'Số tiền thanh toán phải lớn hơn 0.',
            'method.required' => 'Vui lòng chọn phương thức chi trả.',
        ]);

        $result = $this->payroll->recordPayment(
            $runId,
            (int) $data['user_id'],
            $data,
            $this->resolveIdempotencyKey($request),
            (int) $actor->id
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Đã ghi nhận thanh toán lương và cập nhật sổ quỹ.',
                'data' => $result,
            ], 201);
        }

        return back()->with('success', 'Đã ghi nhận trả lương '.number_format((int) $data['amount']).' ₫ và hạch toán sổ quỹ.');
    }

    /**
     * Xuất bảng lương CSV UTF-8 BOM (chống CSV formula injection) (D07.18).
     */
    public function export(Request $request, int $runId): StreamedResponse
    {
        $actor = $this->authorizePayrollManage();
        $export = $this->payroll->exportPayrollCsv($runId, (int) $actor->id);

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $export['headers']);
            foreach ($export['rows'] as $row) {
                $safeRow = array_map(function (string $cell): string {
                    if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, $row);
                fputcsv($out, $safeRow);
            }
            fclose($out);
        }, $export['filename'], [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Trang cấu hình mức lương, tăng ca, phụ cấp, thưởng, khấu trừ, tạm ứng, tiền tip (D07.01..D07.09).
     */
    public function rules(Request $request): View|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);

        $periodInfo = PayrollRuleService::parsePeriod((string) $request->query('period', now()->format('Y-m')));
        $branchId = $this->resolveBranchId($actor, $request->query('branch_id'));
        $this->requireBranch($branchId);

        $entries = $this->rules->listPeriodEntries($periodInfo['base_period'], $branchId);
        $policy = $this->rules->resolveBranchPolicy($branchId, $periodInfo['to_date']);
        $staffList = $this->listBranchStaff($branchId, $periodInfo['base_period'], $periodInfo['to_date']);
        $workShifts = DB::table('work_shifts')->where('branch_id', $branchId)->where('active', true)->orderBy('start_time')->get();
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();

        if ($request->expectsJson()) {
            return response()->json([
                'period' => $periodInfo['base_period'],
                'branch_id' => $branchId,
                'policy' => $policy,
                'entries' => $entries,
                'staff' => $staffList,
            ]);
        }

        return view('admin.d07.rules', [
            'period' => $periodInfo['base_period'],
            'branchId' => $branchId,
            'branches' => $branches,
            'policy' => $policy,
            'entries' => $entries,
            'staffList' => $staffList,
            'workShifts' => $workShifts,
            'payBases' => PayrollRuleService::PAY_BASES,
            'monthlyProrations' => PayrollRuleService::MONTHLY_PRORATION_MODES,
            'allowanceTypes' => PayrollRuleService::ALLOWANCE_TYPES,
            'tipRules' => PayrollRuleService::TIP_DISTRIBUTION_RULES,
            'isOwner' => $isOwner,
        ]);
    }

    public function saveRate(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'pay_basis' => ['required', Rule::in(array_keys(PayrollRuleService::PAY_BASES))],
            'hourly_rate' => ['nullable', 'integer', 'min:0'],
            'shift_rate' => ['nullable', 'integer', 'min:0'],
            'shift_rates' => ['nullable', 'array'],
            'shift_rates_text' => ['nullable', 'string', 'max:1000'],
            'monthly_salary' => ['nullable', 'integer', 'min:0'],
            'standard_days' => ['nullable', 'integer', 'min:1', 'max:31'],
            'standard_hours' => ['nullable', 'integer', 'min:1', 'max:400'],
            'monthly_proration' => ['nullable', Rule::in(array_keys(PayrollRuleService::MONTHLY_PRORATION_MODES))],
            'overtime_multiplier_pct' => ['nullable', 'integer', 'min:100', 'max:500'],
            'effective_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $res = $this->rules->saveEmployeeRate($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã lưu mức lương nhân viên.', 'data' => $res['rule']], 201);
        }

        return back()->with('success', 'Đã lưu thiết lập mức lương có hiệu lực từ '.$data['effective_date'].'.');
    }

    public function saveOvertimePolicy(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'overtime_multiplier_pct' => ['required', 'integer', 'min:100', 'max:500'],
            'standard_days' => ['required', 'integer', 'min:1', 'max:31'],
            'standard_hours' => ['required', 'integer', 'min:1', 'max:400'],
            'deduction_cap_pct' => ['required', 'integer', 'min:1', 'max:100'],
            'effective_date' => ['required', 'date'],
        ]);

        $data['branch_id'] = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $policy = $this->rules->saveOvertimePolicy($data, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã lưu chính sách tăng ca & chuẩn kỳ công.', 'data' => $policy], 201);
        }

        return back()->with('success', 'Đã cập nhật chính sách tăng ca ('.$policy['overtime_multiplier_pct'].'%) và chuẩn kỳ công.');
    }

    public function saveAllowance(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'period' => ['required', 'string', 'max:20'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'allowance_type' => ['required', Rule::in(array_keys(PayrollRuleService::ALLOWANCE_TYPES))],
            'title' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'integer', 'min:1'],
            'min_shifts' => ['nullable', 'integer', 'min:0', 'max:62'],
            'max_late_count' => ['nullable', 'integer', 'min:0', 'max:62'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $data['branch_id'] = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $res = $this->rules->saveAllowance($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã thêm phụ cấp.', 'data' => $res['entry']], 201);
        }

        return back()->with('success', 'Đã thêm khoản phụ cấp “'.$data['title'].'”.');
    }

    public function saveBonus(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'period' => ['required', 'string', 'max:20', 'regex:/^\d{4}-\d{2}$/'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'approved_by' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $data['branch_id'] = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $res = $this->rules->saveBonus($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ghi nhận tiền thưởng.', 'data' => $res['entry']], 201);
        }

        return back()->with('success', 'Đã ghi nhận khoản thưởng '.number_format((int) $data['amount']).' ₫.');
    }

    public function saveDeduction(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'period' => ['required', 'string', 'max:20', 'regex:/^\d{4}-\d{2}$/'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'basis' => ['required', 'string', 'min:3', 'max:255'],
            'max_percent_cap' => ['nullable', 'integer', 'min:1', 'max:100'],
            'approved_by' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $branchId = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $data['branch_id'] = $branchId;
        $estimatedGross = $this->payroll->estimateUserGrossForPeriod((string) $data['period'], $branchId, (int) $data['user_id']);

        $res = $this->rules->saveDeduction(
            $data,
            $this->resolveIdempotencyKey($request),
            (int) $actor->id,
            $estimatedGross > 0 ? $estimatedGross : null
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ghi nhận khoản khấu trừ hợp lệ.', 'data' => $res['entry']], 201);
        }

        return back()->with('success', 'Đã ghi nhận khoản khấu trừ hợp lệ '.number_format((int) $data['amount']).' ₫.');
    }

    public function saveAdvance(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'period' => ['required', 'string', 'max:20', 'regex:/^\d{4}-\d{2}$/'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
            'advanced_at' => ['nullable', 'date'],
        ]);

        $data['branch_id'] = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $res = $this->rules->saveAdvance($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ghi nhận tạm ứng lương.', 'data' => $res['entry']], 201);
        }

        return back()->with('success', 'Đã ghi nhận tạm ứng '.number_format((int) $data['amount']).' ₫.');
    }

    public function saveTipPool(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();

        $data = $request->validate([
            'period' => ['required', 'string', 'max:20', 'regex:/^\d{4}-\d{2}$/'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'total_amount' => ['required', 'integer', 'min:1'],
            'distribution_rule' => ['required', Rule::in(array_keys(PayrollRuleService::TIP_DISTRIBUTION_RULES))],
            'eligible_user_ids' => ['nullable', 'array'],
            'eligible_user_ids.*' => ['integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $data['branch_id'] = $this->resolveBranchId($actor, $data['branch_id'] ?? null);
        $res = $this->rules->saveTipPool($data, $this->resolveIdempotencyKey($request), (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã lưu quỹ tiền tip kỳ.', 'data' => $res['entry']], 201);
        }

        return back()->with('success', 'Đã lưu quỹ tiền tip '.number_format((int) $data['total_amount']).' ₫.');
    }

    public function cancelEntry(Request $request, int $entryId): RedirectResponse|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        $this->rules->cancelRuleEntry($entryId, $data['reason'] ?? null, (int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã hủy hiệu lực khoản quy tắc lương.']);
        }

        return back()->with('success', 'Đã hủy hiệu lực khoản quy tắc lương (đã lưu vết nhật ký).');
    }

    /**
     * Danh sách phiếu lương cá nhân của nhân viên đang đăng nhập (D07.16).
     */
    public function myPayslips(Request $request): View|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $payslips = $this->payroll->listUserPayslips((int) $actor->id);

        if ($request->expectsJson()) {
            return response()->json(['data' => $payslips]);
        }

        return view('admin.d07.payslip', [
            'viewMode' => 'list',
            'payslips' => $payslips,
            'statuses' => PayrollService::RUN_STATUSES,
            'actor' => $actor,
        ]);
    }

    /**
     * Xem chi tiết phiếu lương của 1 nhân viên trong kỳ (D07.16).
     * Chỉ chính nhân viên sở hữu (khi bảng lương đã duyệt/chốt) hoặc người có quyền payroll.manage / owner được xem.
     */
    public function payslip(Request $request, int $runId, int $userId): View|JsonResponse
    {
        $actor = $this->requireActiveUser();
        $canManage = $this->hasPayrollManage($actor);

        if (! $canManage) {
            abort_unless((int) $actor->id === $userId, 403, 'Bạn chỉ được phép xem phiếu lương của chính mình.');
        }

        $data = $this->payroll->getPayslip($runId, $userId);

        if ($canManage) {
            $this->requireBranch($data['run']->branch_id);
        } else {
            abort_unless(
                in_array($data['run']->status, ['approved', 'locked'], true),
                403,
                'Phiếu lương chưa được phê duyệt, không thể truy cập.'
            );
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $data]);
        }

        return view('admin.d07.payslip', [
            'viewMode' => 'detail',
            'run' => $data['run'],
            'item' => $data['item'],
            'payments' => $data['payments'],
            'statuses' => PayrollService::RUN_STATUSES,
            'paymentMethods' => PayrollService::PAYMENT_METHODS,
            'payBases' => PayrollRuleService::PAY_BASES,
            'canManage' => $canManage,
        ]);
    }

    /**
     * Tra cứu lịch sử trả lương & số đã trả / còn nợ (D07.17).
     */
    public function history(Request $request): View|JsonResponse
    {
        $actor = $this->authorizePayrollManage();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);

        $filters = [
            'period' => $request->query('period'),
            'user_id' => $request->query('user_id'),
            'method' => $request->query('method'),
            'payment_status' => $request->query('payment_status'),
            'branch_id' => $request->query('branch_id'),
        ];

        if (! $isOwner && ! empty($actor->branch_id)) {
            $filters['branch_id'] = (int) $actor->branch_id;
        } elseif (! empty($filters['branch_id'])) {
            $this->requireBranch((int) $filters['branch_id']);
        }

        $history = $this->payroll->listPaymentHistory($filters);
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $staffList = $this->listBranchStaff(
            ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : $this->resolveBranchId($actor, null),
            now()->format('Y-m'),
            now()->endOfMonth()->toDateString()
        );

        if ($request->expectsJson()) {
            return response()->json($history);
        }

        return view('admin.d07.index', [
            'viewMode' => 'history',
            'history' => $history,
            'filters' => $filters,
            'branches' => $branches,
            'staffList' => $staffList,
            'paymentMethods' => PayrollService::PAYMENT_METHODS,
            'statuses' => PayrollService::RUN_STATUSES,
            'defaultPeriod' => now()->format('Y-m'),
            'defaultBranchId' => $this->resolveBranchId($actor, $filters['branch_id'] ?? null),
            'isOwner' => $isOwner,
        ]);
    }

    private function requireActiveUser(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active),
            403,
            'Tài khoản không hợp lệ hoặc đã bị khóa.'
        );

        return $user;
    }

    private function hasPayrollManage(?object $user = null): bool
    {
        $user ??= Auth::guard('web')->user();
        if (! $user || (isset($user->active) && ! $user->active)) {
            return false;
        }

        return RbacService::hasAnyRole(['owner'], $user) || RbacService::allowed('payroll.manage', $user);
    }

    private function authorizePayrollManage(): object
    {
        $user = $this->requireActiveUser();
        abort_unless(
            $this->hasPayrollManage($user),
            403,
            'Tài khoản không có quyền quản lý tiền lương.'
        );

        return $user;
    }

    private function resolveBranchId(object $actor, mixed $requestedBranchId): int
    {
        if (! RbacService::hasAnyRole(['owner'], $actor) && ! empty($actor->branch_id)) {
            return (int) $actor->branch_id;
        }

        if ($requestedBranchId !== null && $requestedBranchId !== '') {
            return (int) $requestedBranchId;
        }

        return $this->defaultBranchId();
    }

    private function listBranchStaff(int $branchId, string $basePeriod, string $asOfDate)
    {
        $users = DB::table('users as u')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->where(fn (Builder $staff): Builder => ReportScope::applyBranchScope($staff, $branchId, 'u.branch_id'))
            ->where('u.active', true)
            ->where(function ($q): void {
                $q->whereNull('e.status')->orWhere('e.status', '!=', 'resigned');
            })
            ->select([
                'u.id',
                'u.name',
                'u.role',
                'e.code as employee_code',
                'e.full_name',
                'e.department',
                'e.hourly_rate',
                'e.shift_rate',
                'e.monthly_salary',
            ])
            ->orderBy('u.name')
            ->get();

        return $users->map(function (object $u) use ($branchId, $basePeriod, $asOfDate): object {
            $u->display_name = $u->full_name ?: $u->name;
            $u->effective_rate = $this->rules->resolveEffectiveRateForUser((int) $u->id, $branchId, $asOfDate);
            $u->advance_balance = $this->rules->advanceBalanceForUser((int) $u->id, $branchId, $basePeriod);

            return $u;
        });
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        $raw = $request->input('request_key')
            ?? $request->input('idempotency_key')
            ?? $request->header('Idempotency-Key');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
