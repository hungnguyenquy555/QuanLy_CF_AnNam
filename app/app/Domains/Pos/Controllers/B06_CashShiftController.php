<?php

namespace App\Domains\Pos\Controllers;

use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Domains\Pos\Services\B06_CashShift\DrawerExpenseSlip;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Quản lý ca bán hàng và két tiền (SRS B06.01..B06.19).
 */
class B06_CashShiftController extends DomainController
{
    public function __construct(
        private readonly CashShiftService $shifts,
        private readonly DrawerExpenseSlip $slips,
    ) {}

    /**
     * B06.04, B06.05, B06.11, B06.18: màn ca hiện tại, tổng hợp theo phương thức, tiền mặt dự kiến, cảnh báo.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireView();

        $shift = $this->shifts->current();
        $summary = $shift ? $this->shifts->summary($shift) : null;
        $overdue = $this->canApprove() || RbacService::allowed('shifts.view') ? $this->shifts->overdueShifts() : collect();

        if ($request->expectsJson()) {
            return response()->json([
                'shift' => $shift,
                'summary' => $summary,
                'overdue' => $overdue->values(),
                'warning_hours' => $this->shifts->warningHours(),
            ]);
        }

        return view('pos.b06.index', [
            'shift' => $shift,
            'summary' => $summary,
            'movements' => $shift ? $this->shifts->movements((int) $shift->id) : collect(),
            'overdue' => $overdue,
            'warningHours' => $this->shifts->warningHours(),
            'expenseLimit' => $this->shifts->expenseLimit(),
            'expenseCategories' => $shift ? $this->slips->categories() : collect(),
            'registers' => $this->shifts->registers(),
            'staff' => $this->cashierCandidates(),
            'canOperate' => $this->canOperate(),
            'canApprove' => $this->canApprove(),
            'holderName' => $shift ? DB::table('users')->where('id', $shift->handover_to ?: $shift->opened_by)->value('name') : null,
            'denominations' => CashShiftService::DENOMINATIONS,
            'methods' => CashShiftService::PAYMENT_METHODS,
        ]);
    }

    /**
     * B06.01, B06.02, B06.03: mở ca, nhập tiền đầu ca thực đếm, gán thu ngân chịu trách nhiệm.
     */
    public function open(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireOperate();
        $data = $request->validate([
            'register_name' => ['nullable', 'string', 'max:60'],
            'cashier_id' => ['nullable', 'integer', 'exists:users,id'],
            'opening_cash' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'denominations' => ['nullable', 'array'],
            'denominations.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'received_from' => ['nullable', 'integer', 'exists:users,id'],
            'confirm_count' => ['accepted'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'confirm_count.accepted' => 'Hãy xác nhận đã kiểm đếm và nhận bàn giao tiền đầu ca.',
        ]);

        $actorId = (int) Auth::id();
        $cashierId = (int) ($data['cashier_id'] ?? $actorId);
        if ($cashierId !== $actorId) {
            abort_unless($this->canApprove(), 403, 'Chỉ quản lý được mở ca thay cho thu ngân khác.');
            $cashier = DB::table('users')->find($cashierId);
            abort_unless($cashier && $cashier->active && RbacService::allowed('shifts.own', $cashier) || ($cashier && RbacService::allowed('shifts.approve', $cashier)), 422, 'Nhân viên được gán không có quyền giữ két.');
        }

        [$opening, $denominations] = $this->resolveCount($data, 'opening_cash');
        $register = trim((string) ($data['register_name'] ?? '')) ?: CashShiftService::DEFAULT_REGISTER;

        $result = $this->shifts->open([
            'register_name' => $register,
            'cashier_id' => $cashierId,
            'opening_cash' => $opening,
            'denominations' => $denominations,
            'received_from' => isset($data['received_from']) ? (int) $data['received_from'] : null,
            'note' => $data['note'] ?? null,
        ], $actorId, $this->idempotencyKey($request), $this->defaultBranchId());

        return $this->respond($request, 'Đã mở ca '.$register.' với tiền đầu ca '.$this->shifts->formatMoney($opening).'.', $result, 201);
    }

    /**
     * B06.06, B06.07, B06.09: phiếu thu khác, phiếu chi, bàn giao tiền vào/ra két.
     */
    public function movement(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireOperate();
        $data = $request->validate([
            'kind' => ['required', Rule::in(['other_in', 'expense', 'handover_in', 'handover_out'])],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'max:150'],
            'category' => [Rule::excludeIf($request->input('kind') !== 'expense'), 'nullable', 'string', Rule::in($this->slips->categories()->pluck('code'))],
            'voucher_ref' => ['nullable', 'string', 'max:40'],
            'counterpart_id' => [Rule::requiredIf(in_array($request->input('kind'), ['handover_in', 'handover_out'], true)), 'nullable', 'integer', 'exists:users,id'],
        ], [
            'category.in' => 'Hãy chọn khoản chi có trong danh sách.',
            'counterpart_id.required' => 'Hãy chọn người giao/nhận tiền.',
        ]);

        if ($data['kind'] === 'expense' && (int) $data['amount'] > $this->shifts->expenseLimit()) {
            abort_unless($this->canApprove(), 403, 'Khoản chi vượt hạn mức thu ngân, cần quản lý ghi nhận.');
            abort_if(blank($data['voucher_ref'] ?? null), 422, 'Khoản chi lớn cần số chứng từ.');
        }
        if (isset($data['counterpart_id'])) {
            $data['counterpart_name'] = (string) DB::table('users')->where('id', $data['counterpart_id'])->value('name');
            $data['counterpart_id'] = (int) $data['counterpart_id'];
        }
        $data['amount'] = (int) $data['amount'];

        $result = $this->shifts->recordMovement($id, $data, (int) Auth::id(), $this->idempotencyKey($request));
        $labels = ['other_in' => 'phiếu thu', 'expense' => 'phiếu chi', 'handover_in' => 'bàn giao vào két', 'handover_out' => 'bàn giao ra khỏi két'];

        $slip = isset($result['slip_code']) ? ' Mã '.$result['slip_code'].', đã có trong Thu chi và Sổ quỹ nên không cần ghi lại.' : '';

        return $this->respond($request, 'Đã ghi '.$labels[$data['kind']].' '.$this->shifts->formatMoney($data['amount']).'.'.$slip, $result, 201);
    }

    /**
     * B06.07: hủy khoản chi ghi nhầm khi ca còn mở.
     */
    public function cancelExpense(Request $request, int $id, int $movementId): RedirectResponse|JsonResponse
    {
        $this->requireOperate();
        $data = $request->validate(['reason' => ['required', 'string', 'max:100']], ['reason.required' => 'Hãy ghi lý do hủy khoản chi.']);
        $result = $this->shifts->cancelExpense($id, $movementId, trim($data['reason']), (int) Auth::id(), $this->canApprove(), $this->idempotencyKey($request));

        return $this->respond($request, 'Đã hủy khoản chi '.$this->shifts->formatMoney((int) $result['amount']).', tiền đã cộng lại vào két.', $result, 201);
    }

    /**
     * B06.03, B06.09: bàn giao trách nhiệm két cho thu ngân khác giữa ca.
     */
    public function handover(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireOperate();
        $data = $request->validate([
            'to_user_id' => ['required', 'integer', 'exists:users,id'],
            'counted_amount' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $receiver = DB::table('users')->find((int) $data['to_user_id']);
        abort_unless($receiver && $receiver->active && (RbacService::allowed('shifts.own', $receiver) || RbacService::allowed('shifts.approve', $receiver)), 422, 'Người nhận không có quyền giữ két.');

        $result = $this->shifts->handoverCashier($id, (int) $data['to_user_id'], (int) $data['counted_amount'], $data['note'] ?? null, (int) Auth::id(), $this->idempotencyKey($request));

        return $this->respond($request, 'Đã bàn giao két cho '.$receiver->name.'.', $result);
    }

    /**
     * B06.10–B06.14: kiểm đếm cuối ca, tính chênh lệch, lý do, chốt ca.
     */
    public function close(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireOperate();
        $data = $request->validate([
            'counted_cash' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'denominations' => ['nullable', 'array'],
            'denominations.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'close_note' => ['nullable', 'string', 'max:255'],
        ]);
        [$counted, $denominations] = $this->resolveCount($data, 'counted_cash');

        $result = $this->shifts->close($id, [
            'counted_cash' => $counted,
            'denominations' => $denominations,
            'close_note' => $data['close_note'] ?? null,
        ], (int) Auth::id(), $this->idempotencyKey($request));

        $difference = (int) $result['difference'];
        $text = $difference === 0 ? 'khớp tiền dự kiến' : ($difference > 0 ? 'thừa ' : 'thiếu ').$this->shifts->formatMoney(abs($difference));

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã chốt ca: '.$text.'.', 'data' => $result]);
        }

        return redirect()->route('b06.show', $id)->with('success', 'Đã chốt ca: '.$text.'.');
    }

    /**
     * B06.17: lịch sử ca, lọc ngày/két/nhân viên/trạng thái.
     */
    public function history(Request $request): View|JsonResponse
    {
        $this->requireView();
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'register' => ['nullable', 'string', 'max:60'],
            'user_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['open', 'closed', 'pending_approval', 'approved'])],
        ]);
        $rows = $this->shifts->history($filters, $this->seesAllShifts() ? null : (int) Auth::id());

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows->values()]);
        }

        return view('pos.b06.history', [
            'rows' => $rows,
            'filters' => $filters,
            'registers' => $this->shifts->registers(),
            'staff' => $this->cashierCandidates(),
        ]);
    }

    /**
     * Chi tiết ca: báo cáo, điều chỉnh, phê duyệt (B06.15, B06.19).
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->requireView();
        $shift = $this->shifts->findOrFail($id);
        $this->requireShiftVisible($shift);
        $report = $this->shifts->reportData($shift);
        $adjustmentTotals = $this->shifts->adjustmentTotals($shift);

        if ($request->expectsJson()) {
            return response()->json([
                'shift' => $shift,
                'report' => $report,
                'adjustments' => $this->shifts->adjustments($id)->values(),
                'adjustment_totals' => $adjustmentTotals,
            ]);
        }

        return view('pos.b06.show', [
            'shift' => $shift,
            'report' => $report,
            'adjustments' => $this->shifts->adjustments($id),
            'adjustmentTotals' => $adjustmentTotals,
            'movements' => $this->shifts->movements($id),
            'trail' => $this->shifts->auditTrail($id),
            'names' => $this->userNames($shift),
            'methods' => CashShiftService::PAYMENT_METHODS,
            'canApprove' => $this->canApprove(),
            'canRequestAdjustment' => $this->canRequestAdjustment(),
            'canExplain' => $this->canExplain($shift),
        ]);
    }

    /**
     * B06.16: in báo cáo chốt ca.
     */
    public function print(int $id): View
    {
        $this->requireView();
        $shift = $this->shifts->findOrFail($id);
        $this->requireShiftVisible($shift);
        abort_if($shift->status !== 'closed', 409, 'Chỉ in báo cáo cho ca đã chốt.');

        return view('pos.b06.print', [
            'shift' => $shift,
            'report' => $this->shifts->reportData($shift),
            'adjustmentTotals' => $this->shifts->adjustmentTotals($shift),
            'names' => $this->userNames($shift),
            'methods' => CashShiftService::PAYMENT_METHODS,
        ]);
    }

    /**
     * B06.15: phê duyệt hoặc yêu cầu giải trình.
     */
    public function review(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireApprove();
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'request_explanation'])],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $shift = $this->shifts->review($id, $data['decision'], $data['note'] ?? null, (int) Auth::id(), $this->isOwner());
        $message = $data['decision'] === 'approve' ? 'Đã phê duyệt báo cáo chốt ca.' : 'Đã gửi yêu cầu giải trình.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $shift]);
        }

        return back()->with('success', $message);
    }

    /**
     * Giải trình chênh lệch theo yêu cầu quản lý (append-only).
     */
    public function explain(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireView();
        $shift = $this->shifts->findOrFail($id);
        abort_unless($this->canExplain($shift), 403, 'Chỉ thu ngân của ca hoặc quản lý được giải trình.');
        $data = $request->validate(['explanation' => ['required', 'string', 'max:255']]);
        $this->shifts->explain($id, $data['explanation'], (int) Auth::id());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã ghi giải trình.'], 201);
        }

        return back()->with('success', 'Đã ghi giải trình.');
    }

    /**
     * B06.19: đề nghị bút toán điều chỉnh cho ca đã chốt.
     */
    public function storeAdjustment(Request $request, int $id): RedirectResponse|JsonResponse
    {
        abort_unless($this->canRequestAdjustment(), 403, 'Tài khoản không có quyền điều chỉnh ca đã chốt.');
        $data = $request->validate([
            'amount_delta' => ['required', 'integer', 'min:-1000000000', 'max:1000000000', 'not_in:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $result = $this->shifts->requestAdjustment($id, (int) $data['amount_delta'], $data['reason'], (int) Auth::id(), $this->idempotencyKey($request));

        return $this->respond($request, 'Đã tạo đề nghị điều chỉnh, chờ phê duyệt.', $result, 201);
    }

    /**
     * B06.19: duyệt/từ chối bút toán điều chỉnh.
     */
    public function decideAdjustment(Request $request, int $adjustmentId): RedirectResponse|JsonResponse
    {
        $this->requireApprove();
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])]]);
        $adjustment = $this->shifts->decideAdjustment($adjustmentId, $data['decision'] === 'approve', (int) Auth::id(), $this->isOwner());
        $message = $data['decision'] === 'approve' ? 'Đã duyệt bút toán điều chỉnh.' : 'Đã từ chối bút toán điều chỉnh.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $adjustment]);
        }

        return back()->with('success', $message);
    }

    /**
     * B06.18: danh sách ca mở quá ngưỡng cho quản lý.
     */
    public function alerts(Request $request): JsonResponse
    {
        abort_unless($this->canApprove() || RbacService::allowed('shifts.view'), 403, 'Tài khoản không có quyền xem cảnh báo ca.');

        return response()->json([
            'warning_hours' => $this->shifts->warningHours(),
            'data' => $this->shifts->overdueShifts()->values(),
        ]);
    }

    private function canOperate(): bool
    {
        return RbacService::allowed('shifts.own') || RbacService::allowed('shifts.approve');
    }

    private function canApprove(): bool
    {
        return RbacService::allowed('shifts.approve');
    }

    private function canRequestAdjustment(): bool
    {
        return RbacService::allowed('shifts.approve') || RbacService::allowed('finance.manage');
    }

    private function seesAllShifts(): bool
    {
        return RbacService::allowed('shifts.view') || RbacService::allowed('shifts.approve');
    }

    private function isOwner(): bool
    {
        return in_array('owner', RbacService::rolesOf(), true);
    }

    private function canExplain(object $shift): bool
    {
        $userId = (int) Auth::id();

        return $shift->status === 'closed' && (
            $this->canApprove()
            || in_array($userId, [(int) $shift->opened_by, (int) $shift->closed_by, (int) $shift->handover_to], true)
        );
    }

    private function requireView(): void
    {
        abort_unless($this->canOperate() || RbacService::allowed('shifts.view'), 403, 'Tài khoản không có quyền xem ca bán hàng.');
    }

    private function requireOperate(): void
    {
        abort_unless($this->canOperate(), 403, 'Tài khoản không có quyền thao tác két tiền.');
    }

    private function requireApprove(): void
    {
        abort_unless($this->canApprove(), 403, 'Chỉ quản lý hoặc chủ quán được phê duyệt.');
    }

    private function requireShiftVisible(object $shift): void
    {
        if ($this->seesAllShifts()) {
            return;
        }
        $userId = (int) Auth::id();
        abort_unless(in_array($userId, [(int) $shift->opened_by, (int) $shift->closed_by, (int) $shift->handover_to], true), 403, 'Thu ngân chỉ xem được ca của mình.');
    }

    private function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        abort_unless(is_string($key) && trim($key) !== '', 422, 'Thiếu khóa chống trùng lặp (idempotency_key).');

        return trim($key);
    }

    /**
     * Tiền nhập trực tiếp hoặc theo mệnh giá (ưu tiên mệnh giá nếu có).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: array<int, int>}
     */
    private function resolveCount(array $data, string $field): array
    {
        $denominations = array_filter((array) ($data['denominations'] ?? []), fn ($qty) => (int) $qty > 0);
        if ($denominations !== []) {
            [$total, $clean] = $this->shifts->countDenominations($denominations);
            abort_if(isset($data[$field]) && $data[$field] !== null && (int) $data[$field] !== $total, 422, 'Tổng theo mệnh giá không khớp số tiền nhập.');

            return [$total, $clean];
        }
        abort_if(! isset($data[$field]) || $data[$field] === null, 422, 'Hãy nhập số tiền thực đếm hoặc số tờ theo mệnh giá.');

        return [(int) $data[$field], []];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(Request $request, string $message, array $result, int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], ($result['_replayed'] ?? false) ? 200 : $status);
        }

        return back()->with('success', $message);
    }

    private function cashierCandidates(): \Illuminate\Support\Collection
    {
        return DB::table('users')
            ->where('active', true)
            ->whereIn('role', ['owner', 'manager', 'cashier'])
            ->orderBy('name')
            ->get(['id', 'name', 'role']);
    }

    /**
     * @return array<string, string|null>
     */
    private function userNames(object $shift): array
    {
        $ids = array_filter([(int) $shift->opened_by, (int) $shift->closed_by, (int) $shift->handover_to, (int) $shift->approved_by]);
        $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');

        return [
            'opened_by' => $names[$shift->opened_by] ?? null,
            'closed_by' => $shift->closed_by ? ($names[$shift->closed_by] ?? null) : null,
            'handover_to' => $shift->handover_to ? ($names[$shift->handover_to] ?? null) : null,
            'approved_by' => $shift->approved_by ? ($names[$shift->approved_by] ?? null) : null,
        ];
    }
}
