<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D13_Report\ReportExportService;
use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Domains\Management\Services\D13_Report\ReportService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * D13 — Báo cáo và thống kê (`D13.01`..`D13.45`).
 *
 * CHỈ ĐỌC TUYỆT ĐỐI: chỉ có route GET, không thay đổi dữ liệu nguồn, không ghi audit_logs/settings khi xem/in/xuất.
 */
class D13_ReportController extends DomainController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private, max-age=0', 'Pragma' => 'no-cache'];

    private const MESSAGES = [
        'period.in' => 'Kỳ báo cáo không hợp lệ.',
        'from.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
        'to.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
        'compare_from.date_format' => 'Ngày bắt đầu kỳ đối chiếu phải theo định dạng YYYY-MM-DD.',
        'compare_to.date_format' => 'Ngày kết thúc kỳ đối chiếu phải theo định dạng YYYY-MM-DD.',
        'channel.in' => 'Kênh bán hàng không hợp lệ.',
        'source.in' => 'Nguồn đơn hàng không hợp lệ.',
        'branch_id.integer' => 'Chi nhánh không hợp lệ.',
        'branch_id.exists' => 'Chi nhánh không tồn tại.',
        'format.in' => 'Định dạng xuất báo cáo chỉ hỗ trợ CSV hoặc XLSX.',
    ];

    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportExportService $exporter,
    ) {}

    /**
     * Tổng quan hoặc tab báo cáo theo bộ lọc (HTML hoặc JSON).
     */
    public function index(Request $request): Response|JsonResponse
    {
        $user = $this->requireReportAccess();
        $filters = $this->filters($request, $user);
        $section = (string) $request->input('section', 'overview');
        $includeCostParam = $request->has('include_cost') ? $request->boolean('include_cost') : null;

        $report = $this->reports->build($section, $filters, $user, $includeCostParam);

        if ($request->expectsJson()) {
            return response()->json(['data' => $report])->withHeaders(self::NO_STORE);
        }

        return response()->view('admin.d13.index', $this->viewPayload($request, $user, $filters, $report))
            ->withHeaders(self::NO_STORE);
    }

    /**
     * D13.01..D13.40 — Xem chi tiết từng chuyên mục báo cáo (HTML hoặc JSON).
     */
    public function section(Request $request, string $section): Response|JsonResponse
    {
        $user = $this->requireReportAccess();
        $filters = $this->filters($request, $user);
        $includeCostParam = $request->has('include_cost') ? $request->boolean('include_cost') : null;

        $report = $this->reports->build($section, $filters, $user, $includeCostParam);

        if ($request->expectsJson()) {
            return response()->json(['data' => $report])->withHeaders(self::NO_STORE);
        }

        return response()->view('admin.d13.index', $this->viewPayload($request, $user, $filters, $report))
            ->withHeaders(self::NO_STORE);
    }

    /**
     * D13.41 — So sánh báo cáo giữa 2 kỳ tùy chọn (chênh lệch tuyệt đối & basis points).
     */
    public function compare(Request $request): Response|JsonResponse
    {
        $user = $this->requireReportAccess();
        $filters = $this->filters($request, $user);
        if ($request->has('include_cost') && $request->boolean('include_cost') && ! ReportService::canViewCost($user)) {
            abort(403, 'Tài khoản không có quyền xem số liệu giá vốn, lợi nhuận.');
        }

        $compareRange = $this->compareRange($request, $filters);
        $report = $this->reports->compare($filters, $compareRange, $user);

        if ($request->expectsJson()) {
            return response()->json(['data' => $report])->withHeaders(self::NO_STORE);
        }

        return response()->view('admin.d13.index', $this->viewPayload($request, $user, $filters, $report))
            ->withHeaders(self::NO_STORE);
    }

    /**
     * D13.42 — Xuất báo cáo Excel (.xlsx) hoặc CSV (UTF-8 BOM), tự động ẩn cột tài chính nếu thiếu quyền.
     */
    public function export(Request $request): Response
    {
        $user = $this->requireReportAccess();
        $filters = $this->filters($request, $user);

        $validated = $request->validate([
            'section' => ['nullable', 'string', 'max:40'],
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
            'include_cost' => ['nullable', 'boolean'],
        ], self::MESSAGES);

        $section = (string) ($validated['section'] ?? 'overview');
        $format = (string) ($validated['format'] ?? 'csv');
        $includeCostParam = $request->has('include_cost') ? $request->boolean('include_cost') : null;

        if ($includeCostParam === true && ! ReportService::canViewCost($user)) {
            abort(403, 'Tài khoản không có quyền xuất dữ liệu giá vốn, lợi nhuận, tài chính.');
        }

        if ($section === 'compare') {
            $compareRange = $this->compareRange($request, $filters);
            $payload = $this->reports->compare($filters, $compareRange, $user);
        } else {
            $payload = $this->reports->build($section, $filters, $user, $includeCostParam);
        }

        $table = $this->exporter->buildTable($section, $payload);

        if ($format === 'xlsx') {
            $binary = $this->exporter->toXlsx($section, $payload);

            return response($binary, 200, array_merge(self::NO_STORE, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$table['filename_base'].'.xlsx"',
            ]));
        }

        $csv = $this->exporter->toCsv($section, $payload);

        return response($csv, 200, array_merge(self::NO_STORE, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$table['filename_base'].'.csv"',
        ]));
    }

    /**
     * D13.43 & D13.44 — Bản in / PDF-HTML tối ưu CSS @media print, kèm header no-store.
     */
    public function print(Request $request): Response
    {
        $user = $this->requireReportAccess();
        $filters = $this->filters($request, $user);

        $section = (string) $request->input('section', 'overview');
        $includeCostParam = $request->has('include_cost') ? $request->boolean('include_cost') : null;

        if ($includeCostParam === true && ! ReportService::canViewCost($user)) {
            abort(403, 'Tài khoản không có quyền in dữ liệu giá vốn, lợi nhuận, tài chính.');
        }

        if ($section === 'compare') {
            $compareRange = $this->compareRange($request, $filters);
            $report = $this->reports->compare($filters, $compareRange, $user);
        } else {
            $report = $this->reports->build($section, $filters, $user, $includeCostParam);
        }

        return response()->view('admin.d13.print', [
            'report' => $report,
            'section' => $section,
        ])->withHeaders(self::NO_STORE);
    }

    private function requireReportAccess(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active) && ReportService::canView($user),
            403,
            'Báo cáo và thống kê chỉ dành cho Chủ quán, Quản lý hoặc Kế toán.'
        );

        return $user;
    }

    /**
     * @return array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, source: string|null, branch_id: int|null}
     */
    private function filters(Request $request, object $user): array
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(array_keys(ReportScope::PERIODS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'channel' => ['nullable', Rule::in(array_keys(ReportScope::CHANNELS))],
            'source' => ['nullable', Rule::in(array_keys(ReportScope::SOURCES))],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ], self::MESSAGES);

        [$from, $to] = ReportScope::resolvePeriodRange(
            $data['period'] ?? null,
            $data['from'] ?? null,
            $data['to'] ?? null,
        );

        if ($to->lt($from)) {
            throw ValidationException::withMessages(['to' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.']);
        }
        if (ReportScope::days($from, $to) > ReportScope::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Khoảng thời gian báo cáo tối đa '.ReportScope::MAX_RANGE_DAYS.' ngày.']);
        }

        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        if ($branchId === null && ! RbacService::hasAnyRole(['owner'], $user) && ! empty($user->branch_id)) {
            $branchId = (int) $user->branch_id;
        }
        if ($branchId !== null) {
            $this->requireBranch($branchId);
        }

        return [
            'from' => $from,
            'to' => $to->endOfDay(),
            'channel' => $data['channel'] ?? null,
            'source' => $data['source'] ?? null,
            'branch_id' => $branchId,
        ];
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable}  $filters
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    private function compareRange(Request $request, array $filters): array
    {
        $data = $request->validate([
            'compare_from' => ['nullable', 'date_format:Y-m-d'],
            'compare_to' => ['nullable', 'date_format:Y-m-d'],
        ], self::MESSAGES);

        $days = ReportScope::days($filters['from'], $filters['to']);
        $compFrom = isset($data['compare_from'])
            ? CarbonImmutable::parse($data['compare_from'], ReportScope::TIMEZONE)->startOfDay()
            : $filters['from']->startOfDay()->subDays($days);
        $compTo = isset($data['compare_to'])
            ? CarbonImmutable::parse($data['compare_to'], ReportScope::TIMEZONE)->startOfDay()
            : $compFrom->addDays($days - 1);

        if ($compTo->lt($compFrom)) {
            throw ValidationException::withMessages(['compare_to' => 'Ngày kết thúc kỳ đối chiếu phải lớn hơn hoặc bằng ngày bắt đầu.']);
        }
        if (ReportScope::days($compFrom, $compTo) > ReportScope::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['compare_to' => 'Khoảng thời gian đối chiếu tối đa '.ReportScope::MAX_RANGE_DAYS.' ngày.']);
        }

        return [
            'from' => $compFrom,
            'to' => $compTo->endOfDay(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function viewPayload(Request $request, object $user, array $filters, array $report): array
    {
        $canViewCost = (bool) ($report['can_view_cost'] ?? false);
        $period = (string) $request->input('period', $request->filled('from') ? 'custom' : 'month');

        return [
            'report' => $report,
            'section' => (string) ($report['section'] ?? 'overview'),
            'sections' => ReportService::visibleSections($canViewCost),
            'periods' => ReportScope::PERIODS,
            'period' => $period,
            'channels' => ReportScope::CHANNELS,
            'sources' => ReportScope::SOURCES,
            'branches' => $this->visibleBranches($user),
            'filters' => $filters,
            'canViewCost' => $canViewCost,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function visibleBranches(object $user): array
    {
        return DB::table('branches')->where('active', true)->orderBy('id')->get(['id', 'name'])
            ->filter(fn (object $branch): bool => RbacService::canAccessBranch((int) $branch->id, $user))
            ->mapWithKeys(fn (object $branch): array => [(int) $branch->id => (string) $branch->name])
            ->all();
    }
}
