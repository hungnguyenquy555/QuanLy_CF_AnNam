<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D12_Dashboard\DashboardScope;
use App\Domains\Management\Services\D12_Dashboard\DashboardService;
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
 * D12 — Dashboard tổng quan (D12.01..D12.28). Chỉ đọc: không có route POST/PUT/DELETE.
 */
class D12_DashboardController extends DomainController
{
    /**
     * @var array<string, string>
     */
    public const PERIODS = [
        'today' => 'Hôm nay',
        'yesterday' => 'Hôm qua',
        '7d' => '7 ngày gần nhất',
        '30d' => '30 ngày gần nhất',
        'month' => 'Tháng này',
        'last_month' => 'Tháng trước',
        'custom' => 'Tùy chọn',
    ];

    private const NO_STORE = ['Cache-Control' => 'no-store, private, max-age=0', 'Pragma' => 'no-cache'];

    private const MESSAGES = [
        'period.in' => 'Kỳ xem không hợp lệ.',
        'from.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
        'to.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
        'channel.in' => 'Kênh bán hàng không hợp lệ.',
        'branch_id.integer' => 'Cơ sở không hợp lệ.',
        'branch_id.exists' => 'Cơ sở không tồn tại.',
        'product_sort.in' => 'Tiêu chí xếp hạng món không hợp lệ.',
    ];

    public function __construct(private readonly DashboardService $dashboard) {}

    /**
     * D12.01..D12.27: toàn bộ dashboard theo bộ lọc (HTML hoặc JSON).
     */
    public function index(Request $request): Response|JsonResponse
    {
        $user = $this->requireDashboardAccess();
        $filters = $this->filters($request, $user);
        $data = $this->dashboard->build($filters, $user);

        if ($request->expectsJson()) {
            return response()->json(['data' => $data])->withHeaders(self::NO_STORE);
        }

        return response()->view('admin.d12.index', [
            'data' => $data,
            'periods' => self::PERIODS,
            'period' => (string) $request->input('period', $request->filled('from') ? 'custom' : 'month'),
            'channels' => DashboardScope::CHANNELS,
            'branches' => $this->visibleBranches($user),
        ])->withHeaders(self::NO_STORE);
    }

    /**
     * D12.28: phần số liệu hiện tại (bàn, đơn, nhân viên, tồn kho) để điện thoại làm mới định kỳ.
     */
    public function live(Request $request): JsonResponse
    {
        $user = $this->requireDashboardAccess();
        $filters = $this->filters($request, $user);
        $scope = ['channel' => $filters['channel'], 'branch_id' => $filters['branch_id']];

        return response()->json([
            'generated_at' => now()->toDateTimeString(),
            'data' => $this->dashboard->liveData($scope, DashboardService::canViewCost($user)),
        ])->withHeaders(self::NO_STORE);
    }

    private function requireDashboardAccess(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active) && DashboardService::canView($user),
            403,
            'Dashboard tổng quan chỉ dành cho Chủ quán, Quản lý hoặc Kế toán.'
        );

        return $user;
    }

    /**
     * D12.27: lọc kỳ, cơ sở, kênh theo quyền.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, channel: string|null, branch_id: int|null, product_sort: string}
     */
    private function filters(Request $request, object $user): array
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'channel' => ['nullable', Rule::in(array_keys(DashboardScope::CHANNELS))],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'product_sort' => ['nullable', Rule::in(['quantity', 'revenue'])],
        ], self::MESSAGES);

        $today = CarbonImmutable::now()->startOfDay();
        [$from, $to] = match ($data['period'] ?? null) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            '7d' => [$today->subDays(6), $today],
            '30d' => [$today->subDays(29), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            default => [
                isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay() : $today->startOfMonth(),
                isset($data['to']) ? CarbonImmutable::parse($data['to'])->startOfDay() : (isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay()->max($today) : $today),
            ],
        };

        if ($to->lt($from)) {
            throw ValidationException::withMessages(['to' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.']);
        }
        if (DashboardScope::days($from, $to) > DashboardScope::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Khoảng thời gian tối đa '.DashboardScope::MAX_RANGE_DAYS.' ngày.']);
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
            'branch_id' => $branchId,
            'product_sort' => (string) ($data['product_sort'] ?? 'quantity'),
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
