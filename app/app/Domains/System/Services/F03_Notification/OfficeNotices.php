<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Domains\Management\Services\D06_Attendance\WorkScheduleService;
use App\Domains\Management\Services\D07_Payroll\PayrollRuleService;
use App\Domains\Management\Services\D10_Debt\DebtService;
use App\Domains\Operations\Services\C04_Inventory\StocktakeService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService;
use App\Domains\Operations\Services\C06_Purchase\PurchaseSchema;
use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Support\VnDate;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the people running the shop have to look at or decide, and the answers their staff are waiting for
 * (F03.07, F03.11, F03.13, F03.14).
 */
final class OfficeNotices
{
    use WritesNotices;

    /**
     * Kinds open() lists completely: something it no longer lists has been dealt with.
     */
    public const OPEN_EVENTS = ['shift.attention', 'approval.needed', 'customer.message'];

    private const RECENT_HOURS = 24;

    /**
     * Shifts that did not add up stop asking for attention after this long.
     */
    private const SHIFT_DAYS = 7;

    public function __construct(
        private readonly CashShiftService $shifts,
        private readonly PurchaseOrderService $purchaseOrders,
    ) {}

    /**
     * Everything still waiting for someone, source by source: the kinds a source lists completely, and its list. The
     * scanner reads each one on its own, so a source that fails does not silence the others.
     *
     * @return array<string, array{0: list<string>, 1: Closure(): list<Notice>}>
     */
    public function open(): array
    {
        return [
            'ca két' => [['shift.attention'], fn (): array => $this->shifts()],
            'việc chờ duyệt' => [['approval.needed'], fn (): array => [
                ...$this->moneyToApprove(), ...$this->purchasesToApprove(), ...$this->stocktakesToApprove(), ...$this->staffRequests(),
                ...$this->payrollsToApprove(),
            ]],
            'tin của khách' => [['customer.message'], fn (): array => $this->customerMessages()],
        ];
    }

    /**
     * What has just happened and leaves nothing to do, source by source.
     *
     * @return array<string, Closure(): list<Notice>>
     */
    public function happened(): array
    {
        return [
            'hoàn tiền' => fn (): array => $this->refunds(),
            'chuyển khoản chưa khớp' => fn (): array => $this->unmatchedTransfers(),
            'đổi lịch làm' => fn (): array => $this->scheduleChanges(),
            'trả lời yêu cầu' => fn (): array => $this->answers(),
        ];
    }

    /**
     * @return list<Notice>
     */
    private function shifts(): array
    {
        $unbalanced = DB::table('cash_shifts as c')->leftJoin('users as u', 'u.id', '=', 'c.closed_by')
            ->where('c.status', 'closed')->whereNull('c.approved_at')->where('c.difference', '!=', 0)
            ->where('c.closed_at', '>=', now()->subDays(self::SHIFT_DAYS))->orderBy('c.id')
            ->get(['c.id', 'c.difference', 'c.closed_at', 'c.close_note', 'c.branch_id', 'u.name as closed_by_name'])
            ->map(fn (object $shift): Notice => $this->shiftNotice(
                $shift,
                'lệch két: '.($shift->difference > 0 ? 'thừa ' : 'thiếu ').$this->vnd(abs((int) $shift->difference)),
                $shift->closed_by_name.' chốt lúc '.VnDate::show($shift->closed_at).($shift->close_note ? ' · Lý do: '.$shift->close_note : ' · Chưa ghi lý do'),
                'danger',
                $shift->closed_at,
            ));
        $forgotten = $this->shifts->overdueShifts()->map(fn (object $shift): Notice => $this->shiftNotice(
            $shift,
            'mở '.($shift->open_hours < 48 ? $shift->open_hours.' giờ' : intdiv($shift->open_hours, 24).' ngày').' chưa chốt',
            $shift->opened_by_name.' mở lúc '.VnDate::show($shift->opened_at),
            'warning',
            null,
        ));

        return [...$unbalanced, ...$forgotten];
    }

    private function shiftNotice(object $shift, string $problem, string $message, string $level, ?string $at): Notice
    {
        return new Notice(
            event: 'shift.attention',
            key: 'shift.attention:'.$shift->id.':'.$level,
            title: 'Ca #'.$shift->id.' '.$problem,
            message: $message,
            link: fn (NotificationRecipient $person): ?string => $person->can('shifts.approve', 'shifts.view') ? $this->to('b06.show', $shift->id) : null,
            level: $level,
            at: $at,
            branchId: $shift->branch_id,
        );
    }

    /**
     * Vouchers, opening balances, debts and corrections to a closed shift.
     *
     * @return list<Notice>
     */
    private function moneyToApprove(): array
    {
        $vouchers = DB::table('finance_vouchers')->where('status', 'pending_approval')->orderBy('id')
            ->get(['id', 'voucher_code', 'direction', 'amount', 'description', 'user_id', 'branch_id', 'created_at'])
            ->map(fn (object $voucher): Notice => $this->approval(
                'voucher:'.$voucher->id, ($voucher->direction === 'in' ? 'phiếu thu ' : 'phiếu chi ').($voucher->voucher_code ?? '#'.$voucher->id),
                $this->vnd((int) $voucher->amount).' · '.$voucher->description, $voucher->created_at, $voucher->user_id, $voucher->branch_id,
                fn (NotificationRecipient $person): ?string => $person->can('finance.manage') ? $this->to('d08.vouchers.show', $voucher->id) : null,
            ));
        $openings = DB::table('finance_opening_requests as r')->join('finance_accounts as a', 'a.id', '=', 'r.finance_account_id')
            ->where('r.status', 'pending')->orderBy('r.id')->get(['r.id', 'r.amount', 'r.requested_by', 'r.created_at', 'a.name'])
            ->map(fn (object $opening): Notice => $this->approval(
                'opening:'.$opening->id, 'số dư đầu kỳ của '.$opening->name,
                $this->vnd((int) $opening->amount), $opening->created_at, $opening->requested_by, null,
                fn (NotificationRecipient $person): ?string => $person->can('finance.manage') ? $this->to('d09.index') : null,
            ));
        $debts = DB::table('business_debts')->where('status', 'pending_approval')->orderBy('id')
            ->get(['id', 'party_name', 'kind', 'amount', 'created_by', 'branch_id', 'created_at'])
            ->map(fn (object $debt): Notice => $this->approval(
                'debt:'.$debt->id, 'công nợ của '.$debt->party_name,
                (DebtService::KINDS[$debt->kind] ?? 'Công nợ').' '.$this->vnd((int) $debt->amount), $debt->created_at, $debt->created_by, $debt->branch_id,
                fn (NotificationRecipient $person): ?string => $person->is('owner') ? $this->to('d10.debts.show', $debt->id) : null,
            ));
        $corrections = DB::table('cash_shift_adjustments as a')->join('cash_shifts as c', 'c.id', '=', 'a.cash_shift_id')
            ->where('a.status', 'pending')->orderBy('a.id')
            ->get(['a.id', 'a.cash_shift_id', 'a.amount_delta', 'a.reason', 'a.requested_by', 'a.created_at', 'c.branch_id'])
            ->map(fn (object $correction): Notice => $this->approval(
                'correction:'.$correction->id, 'điều chỉnh ca #'.$correction->cash_shift_id,
                ($correction->amount_delta > 0 ? '+' : '').$this->vnd((int) $correction->amount_delta).' · Lý do: '.$correction->reason,
                $correction->created_at, $correction->requested_by, $correction->branch_id,
                fn (NotificationRecipient $person): ?string => $person->can('shifts.approve') ? $this->to('b06.show', $correction->cash_shift_id) : null,
            ));

        return [...$vouchers, ...$openings, ...$debts, ...$corrections];
    }

    /**
     * Purchase requests and orders; an order above the manager's limit is for the owner alone.
     *
     * @return list<Notice>
     */
    private function purchasesToApprove(): array
    {
        $approves = fn (NotificationRecipient $person): bool => $person->is('owner', 'manager') && $person->can('purchasing.manage', 'inventory.manage');
        $requests = DB::table('purchase_requests as r')->leftJoin('users as u', 'u.id', '=', 'r.requested_by')
            ->where('r.status', 'pending')->orderBy('r.id')->get(['r.id', 'r.code', 'r.reason', 'r.requested_by', 'r.created_at', 'u.name as asked_by'])
            ->map(fn (object $request): Notice => $this->approval(
                'purchase-request:'.$request->id, 'yêu cầu mua '.($request->code ?? '#'.$request->id),
                $this->askedBy($request->asked_by).$request->reason, $request->created_at, $request->requested_by, null,
                fn (NotificationRecipient $person): ?string => $approves($person) ? $this->to('c06.requests.index') : null,
            ));
        $drafts = DB::table('purchase_orders as p')->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->where('p.status', 'draft')->orderBy('p.id')->get(['p.*', 's.name as supplier_name']);
        $managerLimit = $drafts->isNotEmpty() ? PurchaseSchema::managerApprovalLimit() : 0;
        $orders = $drafts->map(function (object $order) use ($approves, $managerLimit): Notice {
            $total = $this->purchaseOrders->grandTotal($order);

            return $this->approval(
                'purchase-order:'.$order->id, 'đơn mua '.($order->code ?? '#'.$order->id),
                $this->vnd($total).' · '.$order->supplier_name, $order->created_at, $order->user_id, $order->branch_id,
                fn (NotificationRecipient $person): ?string => $approves($person) && ($total <= $managerLimit || $person->is('owner')) ? $this->to('c06.orders.show', $order->id) : null,
            );
        });

        return [...$requests, ...$orders];
    }

    /**
     * @return list<Notice>
     */
    private function stocktakesToApprove(): array
    {
        return DB::table('stocktakes as s')->join('warehouses as w', 'w.id', '=', 's.warehouse_id')->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.status', 'submitted')->orderBy('s.id')
            ->get(['s.id', 's.code', 's.kind', 's.created_by', 's.updated_at', 'w.name as warehouse_name', 'w.branch_id', 'u.name as asked_by'])
            ->map(fn (object $stocktake): Notice => $this->approval(
                'stocktake:'.$stocktake->id, mb_strtolower(StocktakeService::KINDS[$stocktake->kind] ?? 'Kiểm kê').' '.$stocktake->code,
                $this->askedBy($stocktake->asked_by).$stocktake->warehouse_name, $stocktake->updated_at, $stocktake->created_by, $stocktake->branch_id,
                fn (NotificationRecipient $person): ?string => $person->is('owner', 'manager') && $person->can('inventory.manage') ? $this->to('c04.stocktakes.show', $stocktake->id) : null,
            ))->all();
    }

    /**
     * Leave, shift swaps, corrected hours and shifts staff signed up for.
     *
     * @return list<Notice>
     */
    private function staffRequests(): array
    {
        $manages = fn (string $page): Closure => fn (NotificationRecipient $person): ?string => $person->is('owner', 'manager') ? $page : null;
        $leaves = DB::table('leave_requests as r')->join('users as u', 'u.id', '=', 'r.user_id')->where('r.status', 'pending')->orderBy('r.id')
            ->get(['r.id', 'r.user_id', 'r.kind', 'r.start_date', 'r.end_date', 'r.reason', 'r.created_at', 'u.name', 'u.branch_id'])
            ->map(fn (object $leave): Notice => $this->approval(
                'leave:'.$leave->id, $leave->name.' xin '.mb_strtolower($this->leaveLabel($leave)),
                $this->leaveDays($leave).($leave->reason ? ' · Lý do: '.$leave->reason : ''), $leave->created_at, $leave->user_id, $leave->branch_id,
                $manages($this->to('d06.requests')),
            ));
        $hours = DB::table('attendance_adjustments as a')->join('attendance_records as r', 'r.id', '=', 'a.attendance_record_id')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('a.status', 'pending')->orderBy('a.id')->get(['a.id', 'a.reason', 'a.requested_by', 'a.created_at', 'u.name', 'u.branch_id'])
            ->map(fn (object $change): Notice => $this->approval(
                'hours:'.$change->id, 'giờ công của '.$change->name,
                (string) $change->reason, $change->created_at, $change->requested_by, $change->branch_id, $manages($this->to('d06.requests')),
            ));
        $signUps = DB::table('work_schedules as w')->join('work_shifts as s', 's.id', '=', 'w.work_shift_id')->join('users as u', 'u.id', '=', 'w.user_id')
            ->where('w.status', 'registered')->where('w.work_date', '>=', now()->toDateString())->orderBy('w.id')
            ->get(['w.id', 'w.user_id', 'w.work_date', 'w.created_at', 'w.branch_id', 's.name as shift_name', 'u.name'])
            ->map(fn (object $signUp): Notice => $this->approval(
                'sign-up:'.$signUp->id, $signUp->name.' đăng ký ca',
                $signUp->shift_name.' '.VnDate::show($signUp->work_date), $signUp->created_at, $signUp->user_id, $signUp->branch_id,
                $manages($this->to('d06.index', ['date' => substr((string) $signUp->work_date, 0, 10)])),
            ));

        return [...$leaves, ...$hours, ...$signUps];
    }

    /**
     * Payrolls still in draft although their month is over, so nobody has been paid from them yet.
     *
     * @return list<Notice>
     */
    private function payrollsToApprove(): array
    {
        return DB::table('payroll_runs')->where('status', 'draft')->where('period', '<', now()->format('Y-m'))->orderBy('id')
            ->get(['id', 'period', 'branch_id'])
            ->map(fn (object $run): Notice => $this->approval(
                'payroll:'.$run->id, 'bảng lương '.PayrollRuleService::monthLabel((string) $run->period),
                'Tháng đã hết. Xem lại giờ công và số tiền rồi duyệt để trả lương.', null, null, $run->branch_id,
                fn (NotificationRecipient $person): ?string => $person->can('payroll.manage') ? $this->to('d07.runs.show', $run->id) : null,
            ))->all();
    }

    /**
     * @return list<Notice>
     */
    private function customerMessages(): array
    {
        $reviews = DB::table('reviews')->where('status', 'pending')->orderByDesc('id')->get(['id', 'author_name', 'rating']);
        $messages = DB::table('contact_messages')->where('status', 'new')->orderByDesc('id')->get(['id', 'name']);
        $notices = [];
        if ($reviews->isNotEmpty()) {
            $notices[] = $this->customerNotice('reviews', $reviews, $reviews->count().' đánh giá chờ duyệt', '#danh-gia',
                $reviews->map(fn (object $review): string => $review->author_name.' ('.$review->rating.' sao)')->all());
        }
        if ($messages->isNotEmpty()) {
            $notices[] = $this->customerNotice('messages', $messages, $messages->count().' lời nhắn chưa trả lời', '#lien-he', $messages->pluck('name')->all());
        }

        return $notices;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  array<int, string>  $names
     */
    private function customerNotice(string $what, Collection $rows, string $title, string $tab, array $names): Notice
    {
        return new Notice(
            event: 'customer.message',
            key: 'customer.message:'.$what,
            title: $title,
            message: 'Từ '.$this->listed($names),
            link: fn (NotificationRecipient $person): ?string => $person->role === 'owner' ? $this->to('admin.website').$tab : null,
            items: $rows->pluck('id')->all(),
        );
    }

    /**
     * @return list<Notice>
     */
    private function refunds(): array
    {
        return DB::table('refunds as r')->join('orders as o', 'o.id', '=', 'r.order_id')->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.created_at', '>=', now()->subHours(self::RECENT_HOURS))->orderBy('r.id')
            ->get(['r.id', 'r.order_id', 'r.amount', 'r.reason', 'r.user_id', 'r.created_at', 'o.order_code', 'o.branch_id', 'u.name'])
            ->map(fn (object $refund): Notice => new Notice(
                event: 'money.unusual',
                key: 'money.unusual:refund:'.$refund->id,
                title: 'Hoàn tiền '.$this->vnd((int) $refund->amount),
                message: 'Đơn '.($refund->order_code ?? '#'.$refund->order_id).' · '.$refund->name.($refund->reason ? ' · Lý do: '.$refund->reason : ''),
                link: fn (NotificationRecipient $person): ?string => $this->orderPage($person, (int) $refund->order_id),
                level: 'warning',
                at: $refund->created_at,
                doneBy: $refund->user_id,
                branchId: $refund->branch_id,
            ))->all();
    }

    /**
     * @return list<Notice>
     */
    private function unmatchedTransfers(): array
    {
        return $this->newest(DB::table('payments as p'), 'payments', 'p')->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('p.reconcile_status', 'mismatch')->where('p.updated_at', '>=', now()->subHours(self::RECENT_HOURS))->orderBy('p.id')
            ->get(['p.id', 'p.order_id', 'p.amount', 'p.reconciled_by', 'p.updated_at', 'o.order_code', 'o.branch_id'])
            ->map(fn (object $payment): Notice => new Notice(
                event: 'money.unusual',
                key: 'money.unusual:transfer:'.$payment->id,
                title: 'Chuyển khoản không khớp: '.$this->vnd((int) $payment->amount),
                message: 'Đơn '.($payment->order_code ?? '#'.$payment->order_id),
                link: fn (NotificationRecipient $person): ?string => $person->can('finance.manage', 'shifts.approve') ? $this->to('b04.reconcile', ['state' => 'mismatch']) : null,
                level: 'danger',
                at: $payment->updated_at,
                doneBy: $payment->reconciled_by,
                branchId: $payment->branch_id,
            ))->all();
    }

    /**
     * Shifts given to or taken from someone. A whole week published at once is one notification, so a minute's changes
     * are told together once that minute is over.
     *
     * @return list<Notice>
     */
    private function scheduleChanges(): array
    {
        return DB::table('work_schedules as w')->join('work_shifts as s', 's.id', '=', 'w.work_shift_id')
            ->whereIn('w.status', ['scheduled', 'cancelled'])->where('w.work_date', '>=', now()->toDateString())
            ->where('w.updated_at', '>=', now()->subHours(self::RECENT_HOURS))->where('w.updated_at', '<', now()->startOfMinute())
            ->orderBy('w.work_date')->orderBy('s.start_time')
            ->get(['w.user_id', 'w.work_date', 'w.status', 'w.updated_at', 's.name', 's.start_time', 's.end_time'])
            ->groupBy(fn (object $shift): string => $shift->user_id.'|'.$shift->status.'|'.substr((string) $shift->updated_at, 0, 16))
            ->map(function (Collection $shifts): Notice {
                $isCancelled = $shifts[0]->status === 'cancelled';

                return new Notice(
                    event: 'schedule.mine',
                    key: 'schedule.mine:'.$shifts[0]->status.':'.substr((string) $shifts[0]->updated_at, 0, 16),
                    title: $isCancelled ? 'Bạn được bỏ '.$shifts->count().' ca làm' : 'Bạn được xếp '.$shifts->count().' ca làm',
                    message: $this->listed($shifts->map(fn (object $shift): string => $shift->name.' '.VnDate::show(substr((string) $shift->work_date, 0, 10))
                        .' ('.substr((string) $shift->start_time, 0, 5).'–'.substr((string) $shift->end_time, 0, 5).')')->all()),
                    link: fn (): string => $this->to('d06.index', ['date' => substr((string) $shifts[0]->work_date, 0, 10)]),
                    level: $isCancelled ? 'warning' : 'info',
                    at: $shifts[0]->updated_at,
                    people: [(int) $shifts[0]->user_id],
                );
            })->values()->all();
    }

    /**
     * Decisions on what staff asked for.
     *
     * @return list<Notice>
     */
    private function answers(): array
    {
        $since = now()->subHours(self::RECENT_HOURS);
        $leaves = DB::table('leave_requests')->whereIn('status', ['approved', 'rejected'])->where('approved_at', '>=', $since)->orderBy('id')->get()
            ->map(fn (object $leave): Notice => $this->answer('leave:'.$leave->id, $leave, (int) $leave->user_id, $this->leaveLabel($leave), $this->leaveDays($leave)));
        $hours = DB::table('attendance_adjustments')->whereIn('status', ['approved', 'rejected'])->where('approved_at', '>=', $since)
            ->whereNotNull('requested_by')->orderBy('id')->get()
            ->map(fn (object $change): Notice => $this->answer('hours:'.$change->id, $change, (int) $change->requested_by, 'Sửa giờ công', (string) $change->reason));

        return [...$leaves, ...$hours];
    }

    private function answer(string $key, object $request, int $askedBy, string $what, string $message): Notice
    {
        $isApproved = $request->status === 'approved';

        return new Notice(
            event: 'schedule.mine',
            key: 'schedule.mine:'.$key,
            title: $what.': '.($isApproved ? 'đã được duyệt' : 'không được duyệt'),
            message: $message,
            link: fn (): string => $this->to('d06.requests'),
            level: $isApproved ? 'success' : 'warning',
            at: $request->approved_at,
            people: [$askedBy],
            doneBy: $request->approved_by,
        );
    }

    private function approval(string $key, string $what, string $message, ?string $at, int|string|null $askedBy, int|string|null $branchId, Closure $link): Notice
    {
        return new Notice(
            event: 'approval.needed',
            key: 'approval.needed:'.$key,
            title: 'Chờ duyệt: '.$what,
            message: $message,
            link: $link,
            level: 'warning',
            at: $at,
            doneBy: $askedBy !== null ? (int) $askedBy : null,
            branchId: $branchId !== null ? (int) $branchId : null,
        );
    }

    private function askedBy(?string $name): string
    {
        return $name !== null ? $name.' đề nghị · ' : '';
    }

    private function leaveLabel(object $leave): string
    {
        return WorkScheduleService::LEAVE_KINDS[$leave->kind] ?? 'Đổi ca';
    }

    private function leaveDays(object $leave): string
    {
        $from = VnDate::show(substr((string) $leave->start_date, 0, 10));
        $to = VnDate::show(substr((string) ($leave->end_date ?? $leave->start_date), 0, 10));

        return $from === $to ? $from : $from.' đến '.$to;
    }
}
