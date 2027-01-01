<?php

namespace App\Domains\Pos\Services\B06_CashShift;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ca bán hàng và két tiền (SRS B06.01..B06.19, BR-04).
 *
 * Tiền mặt dự kiến = đầu ca + thu tiền mặt + thu khác − chi − hoàn tiền mặt − bàn giao ra + bàn giao vào.
 * Chuyển khoản/thẻ/ví không tính vào két. Ca đã chốt bất biến; điều chỉnh qua `cash_shift_adjustments`.
 *
 * Phân loại movement được mã hoá bằng tiền tố trong `cash_movements.reason` (bảng chỉ có `type` in/out),
 * nên tổng `in`/`out` vẫn khớp với `App\Support\CashDrawer::summary()` của màn cũ.
 */
class CashShiftService
{
    public const DEFAULT_REGISTER = 'Két chính';

    public const PREFIX_OTHER_IN = '[Thu khác';

    public const PREFIX_EXPENSE = '[Chi';

    public const PREFIX_EXPENSE_CANCEL = '[Hủy chi #';

    public const PREFIX_HANDOVER_IN = '[Bàn giao vào]';

    public const PREFIX_HANDOVER_OUT = '[Bàn giao ra]';

    /** Mệnh giá tiền Việt Nam dùng khi kiểm đếm theo tờ (B06.10). */
    public const DENOMINATIONS = [500000, 200000, 100000, 50000, 20000, 10000, 5000, 2000, 1000, 500];

    public const PAYMENT_METHODS = [
        'cash' => 'Tiền mặt',
        'transfer' => 'Chuyển khoản',
        'card' => 'Thẻ',
        'ewallet' => 'Ví điện tử',
    ];

    /** Ngưỡng mặc định (giờ) để cảnh báo ca chưa đóng (B06.18). */
    public const DEFAULT_WARNING_HOURS = 12;

    /** Hạn mức chi mặc định trong ca mà thu ngân được tự ghi (B06.07). */
    public const DEFAULT_EXPENSE_LIMIT = 1000000;

    public function __construct(private readonly DrawerExpenseSlip $slips) {}

    public function find(int $id): ?object
    {
        return DB::table('cash_shifts')->find($id);
    }

    public function findOrFail(int $id): object
    {
        $shift = $this->find($id);
        abort_unless($shift, 404, 'Không tìm thấy ca bán hàng.');

        return $shift;
    }

    /**
     * Ca đang mở (tùy chọn theo két).
     */
    public function current(?string $register = null, bool $lock = false): ?object
    {
        $query = DB::table('cash_shifts')->where('status', 'open');
        if ($register !== null) {
            $query->where('register_name', $register);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->orderBy('id')->first();
    }

    /**
     * Ca đang mở, khóa để ghi; 409 nếu ca đã chốt hoặc không tồn tại.
     */
    public function requireOpenShift(int $shiftId): object
    {
        $shift = DB::table('cash_shifts')->where('id', $shiftId)->lockForUpdate()->first();
        abort_unless($shift, 404, 'Không tìm thấy ca bán hàng.');
        abort_if($shift->status !== 'open', 409, 'Ca đã chốt, không thể ghi nhận thêm. Hãy dùng chứng từ điều chỉnh.');

        return $shift;
    }

    public function warningHours(): int
    {
        $value = DB::table('settings')->where('key', 'shift_open_warning_hours')->value('value');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : self::DEFAULT_WARNING_HOURS;
    }

    public function expenseLimit(): int
    {
        $value = DB::table('settings')->where('key', 'shift_expense_approval_limit')->value('value');

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : self::DEFAULT_EXPENSE_LIMIT;
    }

    /**
     * B06.10: tổng tiền theo mệnh giá. Trả về [tổng, chi tiết đã chuẩn hóa].
     *
     * @param  array<int|string, int|string|null>  $denominations
     * @return array{0: int, 1: array<int, int>}
     */
    public function countDenominations(array $denominations): array
    {
        $total = 0;
        $clean = [];
        foreach (self::DENOMINATIONS as $face) {
            $qty = (int) ($denominations[$face] ?? $denominations[(string) $face] ?? 0);
            abort_if($qty < 0, 422, 'Số tờ không được âm.');
            if ($qty > 0) {
                $clean[$face] = $qty;
                $total += $face * $qty;
            }
        }

        return [$total, $clean];
    }

    /**
     * B06.01–B06.03: mở ca cho két và thu ngân chịu trách nhiệm, ghi số dư đầu ca thực đếm.
     *
     * @param  array{register_name: string, cashier_id: int, opening_cash: int, denominations?: array<int, int>, received_from?: int|null, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function open(array $data, int $actorId, string $idempotencyKey, int $branchId): array
    {
        return IdempotencyService::run('b06.shift.open', $idempotencyKey, $data, function () use ($data, $actorId, $branchId): array {
            $register = $data['register_name'];
            abort_if($this->current($register, true), 409, 'Két "'.$register.'" đang có ca mở. Hãy chốt ca hiện tại trước khi mở ca mới.');
            abort_if($this->current(null, true), 409, 'Đã có ca đang mở. Phiên bản V1 chỉ cho phép một ca mở tại một thời điểm.');

            try {
                $shiftId = (int) DB::table('cash_shifts')->insertGetId([
                    'branch_id' => $branchId,
                    'register_name' => $register,
                    'opened_by' => $data['cashier_id'],
                    'opened_at' => now(),
                    'opening_cash' => $data['opening_cash'],
                    'status' => 'open',
                    'open_marker' => true,
                    'handover_amount' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException) {
                abort(409, 'Đã có ca đang mở. Hãy chốt ca hiện tại trước khi mở ca mới.');
            }

            AuditService::record('shift.opened', 'cash_shift', $shiftId, [
                'register_name' => $register,
                'cashier_id' => $data['cashier_id'],
                'opening_cash' => $data['opening_cash'],
                'denominations' => $data['denominations'] ?? [],
                'received_from' => $data['received_from'] ?? null,
                'note' => $data['note'] ?? null,
            ], null, null, null, $branchId, $actorId);

            return ['resource_type' => 'cash_shift', 'resource_id' => $shiftId, 'shift_id' => $shiftId, 'status_code' => 201];
        });
    }

    /**
     * B06.06 / B06.07 / B06.09: ghi movement tiền mặt vào ca đang mở. Khoản chi có phiếu chi đi kèm ({@see DrawerExpenseSlip}).
     *
     * @param  array{kind: string, amount: int, reason: string, category?: string|null, voucher_ref?: string|null, counterpart_name?: string|null, counterpart_id?: int|null}  $data
     * @return array<string, mixed>
     */
    public function recordMovement(int $shiftId, array $data, int $actorId, string $idempotencyKey): array
    {
        $scope = 'b06.shift.movement';

        return IdempotencyService::run($scope, $idempotencyKey, $data + ['shift_id' => $shiftId], function () use ($shiftId, $data, $actorId): array {
            $shift = $this->requireOpenShift($shiftId);
            $kind = $data['kind'];
            $type = in_array($kind, ['other_in', 'handover_in'], true) ? 'in' : 'out';

            if ($type === 'out') {
                abort_if($data['amount'] > $this->summary($shift)['expected'], 409, 'Số tiền chi/bàn giao vượt tiền mặt dự kiến trong két.');
            }

            $reason = $this->composeReason($kind, $data);
            $movementId = (int) DB::table('cash_movements')->insertGetId([
                'cash_shift_id' => $shift->id,
                'user_id' => $actorId,
                'type' => $type,
                'amount' => $data['amount'],
                'reason' => mb_substr($reason, 0, 200),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $slipCode = $kind === 'expense' ? $this->slips->attach($movementId, $shift, $data, $actorId) : null;

            AuditService::record('shift.movement.'.$kind, 'cash_shift', (int) $shift->id, [
                'movement_id' => $movementId,
                'slip_code' => $slipCode,
                'amount' => $data['amount'],
                'reason' => $data['reason'],
                'category' => $data['category'] ?? null,
                'voucher_ref' => $data['voucher_ref'] ?? null,
                'counterpart_id' => $data['counterpart_id'] ?? null,
            ], null, null, null, $shift->branch_id ? (int) $shift->branch_id : null, $actorId);

            return ['resource_type' => 'cash_movement', 'resource_id' => $movementId, 'movement_id' => $movementId, 'slip_code' => $slipCode, 'status_code' => 201];
        });
    }

    /**
     * Hủy khoản chi ghi nhầm khi ca còn mở: trả tiền lại két bằng một dòng ngược và đảo phiếu chi đi kèm, không xóa dòng
     * cũ (BR-04). Người ghi khoản chi tự hủy được, của người khác thì cần quản lý.
     *
     * @return array<string, mixed>
     */
    public function cancelExpense(int $shiftId, int $movementId, string $reason, int $actorId, bool $actorCanApprove, string $idempotencyKey): array
    {
        $payload = ['shift_id' => $shiftId, 'movement_id' => $movementId, 'reason' => $reason];

        return IdempotencyService::run('b06.shift.expense_cancel', $idempotencyKey, $payload, function () use ($shiftId, $movementId, $reason, $actorId, $actorCanApprove): array {
            $shift = $this->requireOpenShift($shiftId);
            $movement = DB::table('cash_movements')->where('id', $movementId)->where('cash_shift_id', $shift->id)->first();
            abort_unless($movement !== null && str_starts_with((string) $movement->reason, self::PREFIX_EXPENSE), 404, 'Không tìm thấy khoản chi này trong ca.');
            abort_unless($actorCanApprove || (int) $movement->user_id === $actorId, 403, 'Chỉ người ghi khoản chi hoặc quản lý mới hủy được.');
            $mark = self::PREFIX_EXPENSE_CANCEL.$movementId.'] ';
            abort_if(DB::table('cash_movements')->where('cash_shift_id', $shift->id)->where('reason', 'like', $mark.'%')->exists(), 409, 'Khoản chi này đã được hủy rồi.');

            $slipCode = $this->slips->reverse($movement, $reason, $actorId);
            $returnId = (int) DB::table('cash_movements')->insertGetId([
                'cash_shift_id' => $shift->id,
                'user_id' => $actorId,
                'type' => 'in',
                'amount' => (int) $movement->amount,
                'reason' => DrawerExpenseSlip::withCode($mark.$this->expenseText($movement).': '.$reason, $slipCode),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record('shift.expense_cancelled', 'cash_shift', (int) $shift->id, [
                'movement_id' => $movementId,
                'return_movement_id' => $returnId,
                'amount' => (int) $movement->amount,
                'slip_code' => $slipCode,
            ], null, null, $reason, $shift->branch_id ? (int) $shift->branch_id : null, $actorId);

            return ['resource_type' => 'cash_movement', 'resource_id' => $returnId, 'amount' => (int) $movement->amount, 'slip_code' => $slipCode, 'status_code' => 201];
        });
    }

    /**
     * B06.03 / B06.09: bàn giao trách nhiệm két cho thu ngân khác giữa ca (người giao, người nhận, số tiền, thời điểm).
     *
     * @return array<string, mixed>
     */
    public function handoverCashier(int $shiftId, int $toUserId, int $countedAmount, ?string $note, int $actorId, string $idempotencyKey): array
    {
        $payload = ['shift_id' => $shiftId, 'to' => $toUserId, 'amount' => $countedAmount, 'note' => $note];

        return IdempotencyService::run('b06.shift.handover', $idempotencyKey, $payload, function () use ($shiftId, $toUserId, $countedAmount, $note, $actorId): array {
            $shift = $this->requireOpenShift($shiftId);
            $fromUserId = (int) ($shift->handover_to ?: $shift->opened_by);
            abort_if($fromUserId === $toUserId, 422, 'Người nhận bàn giao phải khác người đang giữ két.');
            $expected = $this->summary($shift)['expected'];

            DB::table('cash_shifts')->where('id', $shift->id)->update([
                'handover_to' => $toUserId,
                'handover_amount' => $countedAmount,
                'updated_at' => now(),
            ]);

            AuditService::record('shift.handover', 'cash_shift', (int) $shift->id, [
                'from_user_id' => $fromUserId,
                'to_user_id' => $toUserId,
                'counted_amount' => $countedAmount,
                'expected_at_handover' => $expected,
                'difference_at_handover' => $countedAmount - $expected,
                'handed_over_at' => now()->toDateTimeString(),
                'note' => $note,
            ], null, null, $note, $shift->branch_id ? (int) $shift->branch_id : null, $actorId);

            return ['resource_type' => 'cash_shift', 'resource_id' => (int) $shift->id, 'expected' => $expected];
        });
    }

    /**
     * B06.10–B06.14: kiểm đếm, tính dự kiến, chênh lệch, bắt buộc lý do nếu lệch, chốt và snapshot.
     *
     * @param  array{counted_cash: int, denominations?: array<int, int>, close_note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function close(int $shiftId, array $data, int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('b06.shift.close', $idempotencyKey, $data + ['shift_id' => $shiftId], function () use ($shiftId, $data, $actorId): array {
            $shift = $this->requireOpenShift($shiftId);
            $summary = $this->summary($shift);
            $difference = (int) $data['counted_cash'] - $summary['expected'];
            $note = trim((string) ($data['close_note'] ?? ''));
            abort_if(
                $difference !== 0 && $note === '',
                422,
                'Tiền đếm lệch '.$this->formatMoney($difference).' so với dự kiến. Hãy nhập lý do chênh lệch.'
            );

            $snapshot = $summary + [
                'counted' => (int) $data['counted_cash'],
                'difference' => $difference,
                'denominations' => $data['denominations'] ?? [],
                'explained_by' => $difference !== 0 ? $actorId : null,
                'closed_at' => now()->toDateTimeString(),
            ];

            DB::table('cash_shifts')->where('id', $shift->id)->update([
                'closed_by' => $actorId,
                'closed_at' => now(),
                'expected_cash' => $summary['expected'],
                'counted_cash' => (int) $data['counted_cash'],
                'difference' => $difference,
                'close_note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'status' => 'closed',
                'open_marker' => null,
                'close_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            AuditService::record('shift.closed', 'cash_shift', (int) $shift->id, $snapshot, null, null, $note !== '' ? $note : null, $shift->branch_id ? (int) $shift->branch_id : null, $actorId);

            return [
                'resource_type' => 'cash_shift',
                'resource_id' => (int) $shift->id,
                'expected' => $summary['expected'],
                'counted' => (int) $data['counted_cash'],
                'difference' => $difference,
            ];
        });
    }

    /**
     * B06.15: quản lý phê duyệt hoặc yêu cầu giải trình; không sửa số liệu ca.
     */
    public function review(int $shiftId, string $decision, ?string $note, int $actorId, bool $actorIsOwner): object
    {
        return DB::transaction(function () use ($shiftId, $decision, $note, $actorId, $actorIsOwner): object {
            $shift = DB::table('cash_shifts')->where('id', $shiftId)->lockForUpdate()->first();
            abort_unless($shift, 404, 'Không tìm thấy ca bán hàng.');
            abort_if($shift->status !== 'closed', 409, 'Chỉ phê duyệt ca đã chốt.');
            abort_if($shift->approved_at !== null, 409, 'Báo cáo chốt ca đã được phê duyệt.');
            abort_if(! $actorIsOwner && (int) $shift->closed_by === $actorId, 403, 'Người chốt ca không được tự phê duyệt báo cáo của mình.');

            if ($decision === 'approve') {
                abort_if((int) $shift->difference !== 0 && blank($shift->close_note), 422, 'Ca lệch tiền chưa có lý do, không thể phê duyệt.');
                $update = ['approved_by' => $actorId, 'approved_at' => now(), 'approval_note' => $note !== null ? mb_substr($note, 0, 255) : 'Đã duyệt'];
            } else {
                abort_if(blank($note), 422, 'Hãy nhập nội dung cần giải trình.');
                $update = ['approval_note' => mb_substr('Yêu cầu giải trình: '.$note, 0, 255)];
            }
            DB::table('cash_shifts')->where('id', $shiftId)->update($update + ['updated_at' => now()]);

            AuditService::record(
                $decision === 'approve' ? 'shift.approved' : 'shift.explanation_requested',
                'cash_shift',
                $shiftId,
                ['note' => $note],
                null,
                null,
                $note,
                $shift->branch_id ? (int) $shift->branch_id : null,
                $actorId
            );

            return DB::table('cash_shifts')->find($shiftId);
        });
    }

    /**
     * Thu ngân giải trình theo yêu cầu (append-only vào audit, không sửa ca đã chốt).
     */
    public function explain(int $shiftId, string $explanation, int $actorId): void
    {
        $shift = $this->findOrFail($shiftId);
        abort_if($shift->status !== 'closed', 409, 'Chỉ giải trình cho ca đã chốt.');
        AuditService::record('shift.explained', 'cash_shift', $shiftId, ['explanation' => $explanation], null, null, $explanation, $shift->branch_id ? (int) $shift->branch_id : null, $actorId);
    }

    /**
     * B06.19: tạo bút toán điều chỉnh (chứng từ bù) cho ca đã chốt, chờ duyệt.
     *
     * @return array<string, mixed>
     */
    public function requestAdjustment(int $shiftId, int $amountDelta, string $reason, int $actorId, string $idempotencyKey): array
    {
        $payload = ['shift_id' => $shiftId, 'amount_delta' => $amountDelta, 'reason' => $reason];

        return IdempotencyService::run('b06.shift.adjustment', $idempotencyKey, $payload, function () use ($shiftId, $amountDelta, $reason, $actorId): array {
            $shift = DB::table('cash_shifts')->where('id', $shiftId)->lockForUpdate()->first();
            abort_unless($shift, 404, 'Không tìm thấy ca bán hàng.');
            abort_if($shift->status !== 'closed', 409, 'Chỉ điều chỉnh ca đã chốt; ca đang mở hãy ghi phiếu thu/chi.');
            abort_if($amountDelta === 0, 422, 'Số tiền điều chỉnh phải khác 0.');

            $adjustmentId = (int) DB::table('cash_shift_adjustments')->insertGetId([
                'cash_shift_id' => $shiftId,
                'amount_delta' => $amountDelta,
                'reason' => mb_substr($reason, 0, 255),
                'status' => 'pending',
                'requested_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record('shift.adjustment.requested', 'cash_shift', $shiftId, [
                'adjustment_id' => $adjustmentId,
                'amount_delta' => $amountDelta,
            ], null, null, $reason, $shift->branch_id ? (int) $shift->branch_id : null, $actorId);

            return ['resource_type' => 'cash_shift_adjustment', 'resource_id' => $adjustmentId, 'adjustment_id' => $adjustmentId, 'status_code' => 201];
        });
    }

    /**
     * B06.19: duyệt hoặc từ chối bút toán điều chỉnh; người duyệt khác người đề nghị (trừ chủ quán).
     */
    public function decideAdjustment(int $adjustmentId, bool $approve, int $actorId, bool $actorIsOwner): object
    {
        return DB::transaction(function () use ($adjustmentId, $approve, $actorId, $actorIsOwner): object {
            $adjustment = DB::table('cash_shift_adjustments')->where('id', $adjustmentId)->lockForUpdate()->first();
            abort_unless($adjustment, 404, 'Không tìm thấy bút toán điều chỉnh.');
            abort_if($adjustment->status !== 'pending', 409, 'Bút toán điều chỉnh đã được xử lý.');
            abort_if(! $actorIsOwner && (int) $adjustment->requested_by === $actorId, 403, 'Người đề nghị không được tự duyệt điều chỉnh.');

            DB::table('cash_shift_adjustments')->where('id', $adjustmentId)->update([
                'status' => $approve ? 'approved' : 'rejected',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            $branchId = DB::table('cash_shifts')->where('id', $adjustment->cash_shift_id)->value('branch_id');

            AuditService::record(
                $approve ? 'shift.adjustment.approved' : 'shift.adjustment.rejected',
                'cash_shift',
                (int) $adjustment->cash_shift_id,
                ['adjustment_id' => $adjustmentId, 'amount_delta' => (int) $adjustment->amount_delta],
                null,
                null,
                null,
                $branchId ? (int) $branchId : null,
                $actorId
            );

            return DB::table('cash_shift_adjustments')->find($adjustmentId);
        });
    }

    /**
     * B06.04, B06.05, B06.08, B06.11: tổng hợp doanh thu theo phương thức và tiền mặt dự kiến từ sổ quỹ ca.
     *
     * @return array<string, mixed>
     */
    public function summary(object $shift): array
    {
        $payments = DB::table('payments')
            ->where('cash_shift_id', $shift->id)
            ->where('status', 'succeeded')
            ->selectRaw('method, SUM(amount) as total, COUNT(*) as cnt')
            ->groupBy('method')
            ->get()
            ->keyBy('method');
        $refunds = DB::table('refunds')
            ->where('cash_shift_id', $shift->id)
            ->where('status', 'succeeded')
            ->selectRaw('method, SUM(amount) as total, COUNT(*) as cnt')
            ->groupBy('method')
            ->get()
            ->keyBy('method');

        $salesByMethod = [];
        $refundsByMethod = [];
        foreach (array_keys(self::PAYMENT_METHODS) as $method) {
            $salesByMethod[$method] = (int) ($payments[$method]->total ?? 0);
            $refundsByMethod[$method] = (int) ($refunds[$method]->total ?? 0);
        }
        foreach ($payments as $method => $row) {
            $salesByMethod[$method] ??= (int) $row->total;
        }
        foreach ($refunds as $method => $row) {
            $refundsByMethod[$method] ??= (int) $row->total;
        }

        $buckets = ['other_in' => 0, 'expense' => 0, 'expense_cancel' => 0, 'handover_in' => 0, 'handover_out' => 0];
        foreach (DB::table('cash_movements')->where('cash_shift_id', $shift->id)->get(['type', 'amount', 'reason']) as $movement) {
            $buckets[$this->classify($movement)] += (int) $movement->amount;
        }

        $summary = [
            'opening' => (int) $shift->opening_cash,
            'sales_by_method' => $salesByMethod,
            'refunds_by_method' => $refundsByMethod,
            'sales_total' => array_sum($salesByMethod),
            'refunds_total' => array_sum($refundsByMethod),
            'payments_count' => (int) $payments->sum('cnt'),
            'refunds_count' => (int) $refunds->sum('cnt'),
            'cash_sales' => $salesByMethod['cash'],
            'cash_refunds' => $refundsByMethod['cash'],
            'other_in' => $buckets['other_in'],
            'expense' => $buckets['expense'] - $buckets['expense_cancel'],
            'handover_in' => $buckets['handover_in'],
            'handover_out' => $buckets['handover_out'],
        ];
        $summary['net_revenue'] = $summary['sales_total'] - $summary['refunds_total'];
        $summary['expected'] = $summary['opening'] + $summary['cash_sales'] + $summary['other_in']
            - $summary['expense'] - $summary['cash_refunds'] - $summary['handover_out'] + $summary['handover_in'];

        return $summary;
    }

    /**
     * Snapshot đã chốt (bất biến) hoặc tổng hợp sống nếu ca đang mở.
     *
     * @return array<string, mixed>
     */
    public function reportData(object $shift): array
    {
        if ($shift->status === 'closed' && $shift->close_snapshot) {
            $snapshot = json_decode((string) $shift->close_snapshot, true);
            if (is_array($snapshot) && isset($snapshot['sales_by_method'])) {
                return $snapshot;
            }
        }

        return $this->summary($shift);
    }

    /**
     * Tổng điều chỉnh đã duyệt và chênh lệch sau điều chỉnh (B06.19).
     *
     * @return array{approved_delta: int, adjusted_difference: int|null}
     */
    public function adjustmentTotals(object $shift): array
    {
        $delta = (int) DB::table('cash_shift_adjustments')->where('cash_shift_id', $shift->id)->where('status', 'approved')->sum('amount_delta');

        return [
            'approved_delta' => $delta,
            'adjusted_difference' => $shift->difference !== null ? (int) $shift->difference + $delta : null,
        ];
    }

    /**
     * Movement của ca, đã phân loại. Khoản chi có thêm nội dung, mã phiếu, danh mục và đã hủy hay chưa.
     */
    public function movements(int $shiftId): Collection
    {
        $rows = DB::table('cash_movements as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.cash_shift_id', $shiftId)
            ->orderByDesc('m.id')
            ->get(['m.*', 'u.name as user_name']);
        $categories = $this->slips->categoryNames($rows->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $cancelled = $rows->map(fn (object $row): int => preg_match('/^\[Hủy chi #(\d+)\]/u', (string) $row->reason, $match) === 1 ? (int) $match[1] : 0)->filter()->flip();

        return $rows->map(function (object $row) use ($categories, $cancelled): object {
            $row->kind = $this->classify($row);
            $row->text = in_array($row->kind, ['expense', 'expense_cancel'], true) ? $this->expenseText($row) : (string) $row->reason;
            $row->slip_code = DrawerExpenseSlip::codeIn((string) $row->reason);
            $row->category_name = $categories[(int) $row->id] ?? null;
            $row->cancelled = $cancelled->has((int) $row->id);
            $row->cancellable = ! $row->cancelled && str_starts_with((string) $row->reason, self::PREFIX_EXPENSE);

            return $row;
        });
    }

    public function adjustments(int $shiftId): Collection
    {
        return DB::table('cash_shift_adjustments as a')
            ->leftJoin('users as r', 'r.id', '=', 'a.requested_by')
            ->leftJoin('users as p', 'p.id', '=', 'a.approved_by')
            ->where('a.cash_shift_id', $shiftId)
            ->orderByDesc('a.id')
            ->get(['a.*', 'r.name as requested_by_name', 'p.name as approved_by_name']);
    }

    public function auditTrail(int $shiftId): Collection
    {
        return DB::table('audit_logs as l')
            ->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.subject_type', 'cash_shift')
            ->where('l.subject_id', $shiftId)
            ->orderByDesc('l.id')
            ->limit(50)
            ->get(['l.id', 'l.action', 'l.reason', 'l.details', 'l.created_at', 'u.name as user_name']);
    }

    /**
     * B06.17: lịch sử ca, lọc theo ngày, két, nhân viên, trạng thái.
     *
     * @param  array<string, mixed>  $filters
     */
    public function history(array $filters, ?int $onlyUserId = null): Collection
    {
        $query = DB::table('cash_shifts as c')
            ->leftJoin('users as o', 'o.id', '=', 'c.opened_by')
            ->leftJoin('users as k', 'k.id', '=', 'c.closed_by')
            ->leftJoin('users as a', 'a.id', '=', 'c.approved_by')
            ->select('c.*', 'o.name as opened_by_name', 'k.name as closed_by_name', 'a.name as approved_by_name');

        if (filled($filters['from'] ?? null)) {
            $query->where('c.opened_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay());
        }
        if (filled($filters['to'] ?? null)) {
            $query->where('c.opened_at', '<=', Carbon::parse((string) $filters['to'])->endOfDay());
        }
        if (filled($filters['register'] ?? null)) {
            $query->where('c.register_name', (string) $filters['register']);
        }
        if (filled($filters['user_id'] ?? null)) {
            $userId = (int) $filters['user_id'];
            $query->where(fn ($q) => $q->where('c.opened_by', $userId)->orWhere('c.closed_by', $userId)->orWhere('c.handover_to', $userId));
        }
        if ($onlyUserId !== null) {
            $query->where(fn ($q) => $q->where('c.opened_by', $onlyUserId)->orWhere('c.closed_by', $onlyUserId)->orWhere('c.handover_to', $onlyUserId));
        }
        $status = (string) ($filters['status'] ?? '');
        if ($status === 'open' || $status === 'closed') {
            $query->where('c.status', $status);
        } elseif ($status === 'pending_approval') {
            $query->where('c.status', 'closed')->whereNull('c.approved_at');
        } elseif ($status === 'approved') {
            $query->whereNotNull('c.approved_at');
        }

        return $query->orderByDesc('c.opened_at')->orderByDesc('c.id')->limit(200)->get();
    }

    /**
     * B06.18: ca mở quá ngưỡng giờ cấu hình.
     */
    public function overdueShifts(?int $hours = null): Collection
    {
        $hours ??= $this->warningHours();

        return DB::table('cash_shifts as c')
            ->leftJoin('users as o', 'o.id', '=', 'c.opened_by')
            ->where('c.status', 'open')
            ->where('c.opened_at', '<=', now()->subHours($hours))
            ->orderBy('c.opened_at')
            ->get(['c.*', 'o.name as opened_by_name'])
            ->map(function (object $row): object {
                $row->open_hours = (int) Carbon::parse($row->opened_at)->diffInHours(now());

                return $row;
            });
    }

    /**
     * @return list<string>
     */
    public function registers(): array
    {
        $names = DB::table('cash_shifts')->distinct()->orderBy('register_name')->pluck('register_name')->filter()->all();

        return array_values(array_unique(array_merge([self::DEFAULT_REGISTER], $names)));
    }

    public function classify(object $movement): string
    {
        $reason = (string) $movement->reason;
        if ($movement->type === 'in') {
            return match (true) {
                str_starts_with($reason, self::PREFIX_HANDOVER_IN) => 'handover_in',
                str_starts_with($reason, self::PREFIX_EXPENSE_CANCEL) => 'expense_cancel',
                default => 'other_in',
            };
        }

        return str_starts_with($reason, self::PREFIX_HANDOVER_OUT) ? 'handover_out' : 'expense';
    }

    public function formatMoney(int $amount): string
    {
        return ($amount < 0 ? '-' : '').number_format(abs($amount), 0, ',', '.').' ₫';
    }

    /**
     * Nội dung khoản chi, bỏ phần đánh dấu ở đầu và mã phiếu ở cuối.
     */
    private function expenseText(object $movement): string
    {
        return (string) preg_replace('/^\[[^\]]*\]\s*/u', '', DrawerExpenseSlip::withoutCode((string) $movement->reason));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function composeReason(string $kind, array $data): string
    {
        $reason = trim((string) $data['reason']);
        $counterpart = trim((string) ($data['counterpart_name'] ?? ''));

        return match ($kind) {
            'other_in' => self::PREFIX_OTHER_IN.'] '.$reason,
            'expense' => self::PREFIX_EXPENSE.'] '.$reason,
            'handover_in' => self::PREFIX_HANDOVER_IN.' từ '.$counterpart.': '.$reason,
            'handover_out' => self::PREFIX_HANDOVER_OUT.' cho '.$counterpart.': '.$reason,
        };
    }
}
