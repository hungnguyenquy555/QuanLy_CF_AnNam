<?php

namespace App\Domains\Management\Services\D10_Debt;

use App\Domains\Pos\Services\B06_CashShift\DrawerCash;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Khoản phải thu / phải trả ngoài nhà cung cấp trên `business_debts` + `debt_payments` (D10.01, D10.03, D10.05..D10.07, D10.10).
 *
 * - Công nợ chỉ hình thành khi được duyệt: Chủ quán tạo -> `open`; Kế toán tạo -> `pending_approval` chờ Chủ quán duyệt.
 * - Không thanh toán vượt dư nợ (409). Không sửa/xóa khoản đã phát sinh: sửa sai bằng phiếu đảo thanh toán hoặc hủy khoản chưa thanh toán.
 * - Mỗi thanh toán / đảo thanh toán ghi đúng 1 phiếu thu/chi + 1 dòng sổ quỹ qua PaymentService::postFinanceVoucher (source_key duy nhất).
 * - Tiền mặt thu / trả khi đang có ca mở thì đi qua két của ca đó: thêm 1 dòng ở két gắn mã phiếu, Sổ quỹ vẫn chỉ tính theo phiếu.
 */
final class DebtService
{
    public const KINDS = [
        'receivable' => 'Phải thu',
        'payable' => 'Phải trả',
    ];

    public const STATUSES = [
        'pending_approval' => 'Chờ chủ duyệt',
        'open' => 'Đang nợ',
        'closed' => 'Đã tất toán',
        'rejected' => 'Bị từ chối',
        'cancelled' => 'Đã hủy',
    ];

    public const METHODS = [
        'cash' => 'Tiền mặt',
        'transfer' => 'Chuyển khoản',
    ];

    /**
     * `debt_payments.method` của dòng đảo thanh toán (số tiền dương nhưng làm giảm số đã trả).
     */
    public const REVERSAL_METHOD = 'reversal';

    public const VOUCHER_CATEGORY = 'other_debt';

    public static function canManage(?object $user = null): bool
    {
        return RbacService::allowed('debts.manage', $user);
    }

    public static function canApprove(?object $user = null): bool
    {
        return in_array('owner', RbacService::rolesOf($user), true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function list(array $filters = [], ?string $today = null): Collection
    {
        $kind = (string) ($filters['kind'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $q = trim((string) ($filters['q'] ?? ''));

        $rows = DB::table('business_debts as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.created_by')
            ->select('d.*', 'u.name as creator_name')
            ->when($kind !== '', fn ($query) => $query->where('d.kind', $kind))
            ->when($status !== '', fn ($query) => $query->where('d.status', $status))
            ->when($q !== '', function ($query) use ($q): void {
                $query->where(function ($inner) use ($q): void {
                    $inner->where('d.party_name', 'like', '%'.$q.'%')->orWhere('d.note', 'like', '%'.$q.'%');
                });
            })
            ->orderByRaw("case when d.status = 'pending_approval' then 0 when d.status = 'open' then 1 else 2 end")
            ->orderBy('d.due_on')
            ->orderByDesc('d.id')
            ->get();

        return $rows->map(fn (object $row): object => $this->hydrate($row, $today));
    }

    public function find(int $id, ?string $today = null): object
    {
        $row = DB::table('business_debts as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.created_by')
            ->select('d.*', 'u.name as creator_name')
            ->where('d.id', $id)
            ->first();
        abort_unless($row !== null, 404, 'Không tìm thấy khoản công nợ.');

        return $this->hydrate($row, $today);
    }

    /**
     * D10.01 / D10.03 / D10.07: Ghi nhận khoản phải thu hoặc phải trả.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, object $actor, string $requestKey): object
    {
        $kind = (string) $data['kind'];
        $partyName = trim((string) $data['party_name']);
        $amount = (int) $data['amount'];
        $note = trim((string) ($data['note'] ?? ''));
        $createdOn = CarbonImmutable::now()->toDateString();
        $dueOn = $this->resolveDueOn($data, $createdOn);

        abort_unless(array_key_exists($kind, self::KINDS), 422, 'Loại công nợ không hợp lệ.');
        abort_if($partyName === '', 422, 'Vui lòng nhập tên khách hàng / đối tác.');
        abort_if($amount <= 0, 422, 'Số tiền công nợ phải là số nguyên dương.');
        abort_if($note === '', 422, 'Vui lòng nhập số chứng từ / căn cứ phát sinh công nợ.');

        $customerId = isset($data['customer_id']) && $data['customer_id'] !== '' ? (int) $data['customer_id'] : null;
        $orderId = isset($data['order_id']) && $data['order_id'] !== '' ? (int) $data['order_id'] : null;
        $documentRef = trim((string) ($data['document_ref'] ?? ''));
        abort_if($customerId !== null && $kind !== 'receivable', 422, 'Chỉ khoản phải thu mới gắn với khách hàng.');

        $status = self::canApprove($actor) ? 'open' : 'pending_approval';
        $payload = [
            'kind' => $kind,
            'party_name' => $partyName,
            'amount' => $amount,
            'due_on' => $dueOn,
            'note' => $note,
            'customer_id' => $customerId,
            'order_id' => $orderId,
            'document_ref' => $documentRef,
        ];

        $result = IdempotencyService::run(
            'd10.debt.create',
            $requestKey,
            $payload,
            function () use ($kind, $partyName, $amount, $dueOn, $note, $status, $actor, $customerId, $orderId, $documentRef): array {
                if ($customerId !== null) {
                    $this->assertWithinCreditLimit($customerId, $amount);
                }
                $now = now();
                $id = (int) DB::table('business_debts')->insertGetId([
                    'party_name' => mb_substr($partyName, 0, 120),
                    'customer_id' => $customerId,
                    'order_id' => $orderId,
                    'document_ref' => $documentRef !== '' ? mb_substr($documentRef, 0, 60) : null,
                    'kind' => $kind,
                    'amount' => $amount,
                    'paid_amount' => 0,
                    'due_on' => $dueOn,
                    'status' => $status,
                    'note' => mb_substr($note, 0, 255),
                    'created_by' => (int) $actor->id,
                    'approved_by' => $status === 'open' ? (int) $actor->id : null,
                    'approved_at' => $status === 'open' ? $now : null,
                    'branch_id' => RbacService::defaultBranchId(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                AuditService::record(
                    action: 'd10.debt_created',
                    subjectType: 'business_debt',
                    subjectId: $id,
                    details: ['kind' => $kind, 'party_name' => $partyName, 'amount' => $amount, 'due_on' => $dueOn, 'status' => $status],
                    after: ['status' => $status, 'amount' => $amount, 'paid_amount' => 0],
                    reason: $note,
                    branchId: RbacService::defaultBranchId(),
                    actorId: (int) $actor->id,
                );

                return ['resource_type' => 'business_debt', 'resource_id' => $id, 'status_code' => 201];
            },
            actorId: (int) $actor->id,
        );

        return $this->find((int) $result['resource_id']);
    }

    /**
     * D10.03: Chủ quán duyệt khoản công nợ do Kế toán ghi nhận.
     */
    public function approve(int $id, object $actor): object
    {
        abort_unless(self::canApprove($actor), 403, 'Chỉ Chủ quán mới được duyệt công nợ.');

        DB::transaction(function () use ($id, $actor): void {
            $debt = $this->lock($id);
            if ($debt->status === 'open') {
                return;
            }
            abort_unless($debt->status === 'pending_approval', 409, 'Chỉ khoản đang chờ duyệt mới có thể duyệt.');

            if ($debt->customer_id !== null) {
                $this->assertWithinCreditLimit((int) $debt->customer_id, (int) $debt->amount, $id);
            }
            DB::table('business_debts')->where('id', $id)->update(['status' => 'open', 'approved_by' => (int) $actor->id, 'approved_at' => now(), 'updated_at' => now()]);
            AuditService::record(
                action: 'd10.debt_approved',
                subjectType: 'business_debt',
                subjectId: $id,
                before: ['status' => $debt->status],
                after: ['status' => 'open'],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->find($id);
    }

    public function reject(int $id, string $reason, object $actor): object
    {
        abort_unless(self::canApprove($actor), 403, 'Chỉ Chủ quán mới được từ chối công nợ.');
        $reason = trim($reason);
        abort_if($reason === '', 422, 'Vui lòng nhập lý do từ chối.');

        DB::transaction(function () use ($id, $reason, $actor): void {
            $debt = $this->lock($id);
            abort_unless($debt->status === 'pending_approval', 409, 'Chỉ khoản đang chờ duyệt mới có thể từ chối.');

            DB::table('business_debts')->where('id', $id)->update(['status' => 'rejected', 'updated_at' => now()]);
            AuditService::record(
                action: 'd10.debt_rejected',
                subjectType: 'business_debt',
                subjectId: $id,
                before: ['status' => $debt->status],
                after: ['status' => 'rejected'],
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->find($id);
    }

    /**
     * Hủy khoản ghi nhầm khi chưa có thanh toán ròng (không xóa cứng, BR-04).
     */
    public function cancel(int $id, string $reason, object $actor): object
    {
        $reason = trim($reason);
        abort_if($reason === '', 422, 'Vui lòng nhập lý do hủy khoản công nợ.');

        DB::transaction(function () use ($id, $reason, $actor): void {
            $debt = $this->lock($id);
            abort_unless(in_array($debt->status, ['open', 'pending_approval'], true), 409, 'Khoản công nợ này không thể hủy.');
            abort_if((int) $debt->paid_amount > 0, 409, 'Khoản đã có thanh toán, hãy đảo các thanh toán trước khi hủy.');

            DB::table('business_debts')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            AuditService::record(
                action: 'd10.debt_cancelled',
                subjectType: 'business_debt',
                subjectId: $id,
                before: ['status' => $debt->status],
                after: ['status' => 'cancelled'],
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->find($id);
    }

    /**
     * D10.07: Thiết lập / gia hạn thời hạn thanh toán (theo ngày cụ thể hoặc số ngày điều khoản).
     *
     * @param  array<string, mixed>  $data
     */
    public function setDueDate(int $id, array $data, object $actor): object
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        abort_if($reason === '', 422, 'Vui lòng nhập lý do thay đổi hạn thanh toán.');

        DB::transaction(function () use ($id, $data, $reason, $actor): void {
            $debt = $this->lock($id);
            abort_unless(in_array($debt->status, ['open', 'pending_approval'], true), 409, 'Chỉ khoản chưa tất toán mới được đổi hạn thanh toán.');

            $dueOn = $this->resolveDueOn($data, substr((string) $debt->created_at, 0, 10));
            abort_if($dueOn === null, 422, 'Vui lòng nhập hạn thanh toán hoặc số ngày điều khoản.');

            DB::table('business_debts')->where('id', $id)->update(['due_on' => $dueOn, 'updated_at' => now()]);
            AuditService::record(
                action: 'd10.debt_due_date_set',
                subjectType: 'business_debt',
                subjectId: $id,
                before: ['due_on' => $debt->due_on ? substr((string) $debt->due_on, 0, 10) : null],
                after: ['due_on' => $dueOn],
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->find($id);
    }

    /**
     * D10.05 / D10.06: Ghi nhận thanh toán (toàn phần hoặc từng phần) vào khoản công nợ và sổ quỹ.
     *
     * @param  array<string, mixed>  $data
     * @return array{debt: object, payment_id: int, replayed: bool}
     */
    public function pay(int $id, array $data, object $actor, string $requestKey): array
    {
        $amount = (int) $data['amount'];
        $method = (string) $data['method'];
        $note = trim((string) ($data['note'] ?? ''));

        abort_if($amount <= 0, 422, 'Số tiền thanh toán phải lớn hơn 0.');
        abort_unless(array_key_exists($method, self::METHODS), 422, 'Phương thức thanh toán không hợp lệ.');

        $result = IdempotencyService::run(
            'd10.debt.pay',
            $requestKey,
            ['debt_id' => $id, 'amount' => $amount, 'method' => $method, 'note' => $note],
            function () use ($id, $amount, $method, $note, $actor, $requestKey): array {
                $debt = $this->lock($id);
                abort_unless($debt->status === 'open', 409, 'Chỉ khoản công nợ đang mở (đã duyệt, chưa tất toán) mới được thanh toán.');

                $before = (int) $debt->paid_amount;
                $remaining = (int) $debt->amount - $before;
                abort_if($amount > $remaining, 409, 'Số tiền thanh toán vượt dư nợ còn lại ('.MoneyService::formatVnd($remaining).').');

                $now = now();
                $paymentId = (int) DB::table('debt_payments')->insertGetId([
                    'business_debt_id' => $id,
                    'amount' => $amount,
                    'method' => $method,
                    'source_key' => 'd10:pay:'.hash('sha256', $requestKey),
                    'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                    'paid_by' => (int) $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $isReceivable = $debt->kind === 'receivable';
                $voucherId = PaymentService::postFinanceVoucher(
                    $isReceivable ? 'in' : 'out',
                    self::VOUCHER_CATEGORY,
                    $amount,
                    $method === 'cash' ? 'cash' : 'bank',
                    ($isReceivable ? 'Thu nợ ' : 'Trả nợ ').$debt->party_name.' · công nợ #'.$id.' · TT #'.$paymentId,
                    'd10:debt_payment:'.$paymentId,
                    (int) $actor->id,
                );

                DB::table('debt_payments')->where('id', $paymentId)->update(['finance_voucher_id' => $voucherId]);
                $shiftId = $method === 'cash' ? $this->moveDrawerCash(
                    $voucherId,
                    $isReceivable ? 'in' : 'out',
                    $amount,
                    ($isReceivable ? 'Thu nợ ' : 'Trả nợ ').$debt->party_name.' · công nợ #'.$id,
                    (int) $actor->id,
                ) : null;

                $after = $before + $amount;
                $status = $after >= (int) $debt->amount ? 'closed' : 'open';
                DB::table('business_debts')->where('id', $id)->update([
                    'paid_amount' => $after,
                    'status' => $status,
                    'updated_at' => $now,
                ]);

                AuditService::record(
                    action: 'd10.debt_payment_recorded',
                    subjectType: 'business_debt',
                    subjectId: $id,
                    details: ['payment_id' => $paymentId, 'amount' => $amount, 'method' => $method, 'finance_voucher_id' => $voucherId, 'cash_shift_id' => $shiftId],
                    before: ['paid_amount' => $before, 'status' => $debt->status],
                    after: ['paid_amount' => $after, 'status' => $status],
                    reason: $note !== '' ? $note : null,
                    branchId: RbacService::defaultBranchId(),
                    actorId: (int) $actor->id,
                );

                return ['resource_type' => 'debt_payment', 'resource_id' => $paymentId, 'status_code' => 201];
            },
            actorId: (int) $actor->id,
        );

        return [
            'debt' => $this->find($id),
            'payment_id' => (int) $result['resource_id'],
            'replayed' => (bool) ($result['_replayed'] ?? false),
        ];
    }

    /**
     * Đảo một thanh toán đã ghi (chứng từ bù, không sửa/xóa dòng gốc). Mỗi thanh toán chỉ đảo được 1 lần (source_key unique).
     */
    public function reversePayment(int $debtId, int $paymentId, string $reason, object $actor, string $requestKey): object
    {
        $reason = trim($reason);
        abort_if($reason === '', 422, 'Vui lòng nhập lý do đảo thanh toán.');

        IdempotencyService::run(
            'd10.debt.reverse_payment',
            $requestKey,
            ['debt_id' => $debtId, 'payment_id' => $paymentId, 'reason' => $reason],
            function () use ($debtId, $paymentId, $reason, $actor): array {
                $debt = $this->lock($debtId);
                $payment = DB::table('debt_payments')->where('id', $paymentId)->where('business_debt_id', $debtId)->first();
                abort_unless($payment !== null, 404, 'Không tìm thấy thanh toán của khoản công nợ này.');
                abort_if($payment->method === self::REVERSAL_METHOD, 409, 'Không thể đảo một chứng từ đảo.');

                $reversalKey = 'd10:reversal:'.$paymentId;
                abort_if(DB::table('debt_payments')->where('reversal_of_id', $paymentId)->exists(), 409, 'Thanh toán này đã được đảo trước đó.');

                $amount = (int) $payment->amount;
                $before = (int) $debt->paid_amount;
                abort_if($amount > $before, 409, 'Số đã thanh toán không đủ để đảo.');

                $now = now();
                $reversalId = (int) DB::table('debt_payments')->insertGetId([
                    'business_debt_id' => $debtId,
                    'reversal_of_id' => $paymentId,
                    'amount' => $amount,
                    'method' => self::REVERSAL_METHOD,
                    'source_key' => $reversalKey,
                    'note' => mb_substr('Đảo TT #'.$paymentId.': '.$reason, 0, 255),
                    'paid_by' => (int) $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $isReceivable = $debt->kind === 'receivable';
                $voucherId = PaymentService::postFinanceVoucher(
                    $isReceivable ? 'out' : 'in',
                    self::VOUCHER_CATEGORY,
                    $amount,
                    $payment->method === 'cash' ? 'cash' : 'bank',
                    'Đảo thanh toán công nợ #'.$debtId.' · TT #'.$paymentId.': '.$reason,
                    'd10:debt_payment_reversal:'.$paymentId,
                    (int) $actor->id,
                );

                DB::table('debt_payments')->where('id', $reversalId)->update(['finance_voucher_id' => $voucherId]);
                $shiftId = $this->wentThroughDrawer($payment) ? $this->moveDrawerCash(
                    $voucherId,
                    $isReceivable ? 'out' : 'in',
                    $amount,
                    ($isReceivable ? 'Hủy thu nợ ' : 'Hủy trả nợ ').$debt->party_name.' · công nợ #'.$debtId,
                    (int) $actor->id,
                ) : null;

                $after = $before - $amount;
                $status = $debt->status === 'closed' ? 'open' : $debt->status;
                DB::table('business_debts')->where('id', $debtId)->update([
                    'paid_amount' => $after,
                    'status' => $status,
                    'updated_at' => $now,
                ]);

                AuditService::record(
                    action: 'd10.debt_payment_reversed',
                    subjectType: 'business_debt',
                    subjectId: $debtId,
                    details: ['payment_id' => $paymentId, 'reversal_id' => $reversalId, 'amount' => $amount, 'finance_voucher_id' => $voucherId, 'cash_shift_id' => $shiftId],
                    before: ['paid_amount' => $before, 'status' => $debt->status],
                    after: ['paid_amount' => $after, 'status' => $status],
                    reason: $reason,
                    branchId: RbacService::defaultBranchId(),
                    actorId: (int) $actor->id,
                );

                return ['resource_type' => 'debt_payment', 'resource_id' => $reversalId, 'status_code' => 201];
            },
            actorId: (int) $actor->id,
        );

        return $this->find($debtId);
    }

    /**
     * D10.10: Lịch sử chứng từ, thanh toán, đảo và điều chỉnh của một khoản công nợ (cũ -> mới).
     *
     * @return list<array{at: string, type: string, label: string, amount: int|null, actor: string|null, note: string|null, payment_id: int|null, reversible: bool}>
     */
    public function history(int $id): array
    {
        $debt = $this->find($id);
        $events = [[
            'at' => (string) $debt->created_at,
            'type' => 'created',
            'label' => 'Phát sinh công nợ ('.$debt->kind_label.')',
            'amount' => (int) $debt->amount,
            'actor' => $debt->creator_name,
            'note' => $debt->note,
            'payment_id' => null,
            'reversible' => false,
        ]];

        $payments = DB::table('debt_payments as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.paid_by')
            ->where('p.business_debt_id', $id)
            ->select('p.*', 'u.name as actor_name')
            ->orderBy('p.id')
            ->get();
        $reversedIds = $payments->whereNotNull('reversal_of_id')
            ->map(fn (object $p): int => (int) $p->reversal_of_id)
            ->values()
            ->all();

        foreach ($payments as $payment) {
            $isReversal = $payment->method === self::REVERSAL_METHOD;
            $events[] = [
                'at' => (string) $payment->created_at,
                'type' => $isReversal ? 'reversal' : 'payment',
                'label' => $isReversal ? 'Đảo thanh toán' : 'Thanh toán #'.$payment->id.' ('.(self::METHODS[$payment->method] ?? $payment->method).')',
                'amount' => $isReversal ? -(int) $payment->amount : (int) $payment->amount,
                'actor' => $payment->actor_name,
                'note' => $payment->note,
                'payment_id' => (int) $payment->id,
                'reversible' => ! $isReversal && ! in_array((int) $payment->id, $reversedIds, true),
            ];
        }

        $audits = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.subject_type', 'business_debt')
            ->where('a.subject_id', $id)
            ->whereIn('a.action', ['d10.debt_approved', 'd10.debt_rejected', 'd10.debt_cancelled', 'd10.debt_due_date_set'])
            ->select('a.*', 'u.name as actor_name')
            ->orderBy('a.id')
            ->get();
        $labels = [
            'd10.debt_approved' => 'Chủ quán duyệt công nợ',
            'd10.debt_rejected' => 'Chủ quán từ chối công nợ',
            'd10.debt_cancelled' => 'Hủy khoản công nợ',
            'd10.debt_due_date_set' => 'Điều chỉnh hạn thanh toán',
        ];
        foreach ($audits as $audit) {
            $after = json_decode((string) ($audit->after_snapshot ?? '{}'), true) ?: [];
            $events[] = [
                'at' => (string) $audit->created_at,
                'type' => 'adjustment',
                'label' => ($labels[$audit->action] ?? $audit->action).(isset($after['due_on']) ? ' → '.$after['due_on'] : ''),
                'amount' => null,
                'actor' => $audit->actor_name,
                'note' => $audit->reason ?? null,
                'payment_id' => null,
                'reversible' => false,
            ];
        }

        usort($events, fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        return $events;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveDueOn(array $data, string $baseDate): ?string
    {
        if (! empty($data['due_on'])) {
            return CarbonImmutable::parse((string) $data['due_on'])->toDateString();
        }
        if (isset($data['term_days']) && $data['term_days'] !== '' && $data['term_days'] !== null) {
            return CarbonImmutable::parse($baseDate)->addDays(max(0, (int) $data['term_days']))->toDateString();
        }

        return null;
    }

    /**
     * D10.03: tổng dư nợ phải thu đang mở của khách + khoản mới không vượt `customers.credit_limit` (null = không cho mua chịu).
     */
    private function assertWithinCreditLimit(int $customerId, int $amount, ?int $exceptDebtId = null): void
    {
        $customer = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first(['id', 'credit_limit']);
        abort_unless($customer !== null, 422, 'Không tìm thấy khách hàng.');
        abort_if($customer->credit_limit === null, 409, 'Khách hàng này chưa được cấp hạn mức mua chịu.');

        $outstanding = (int) DB::table('business_debts')
            ->where('customer_id', $customerId)
            ->where('kind', 'receivable')
            ->whereIn('status', ['open', 'pending_approval'])
            ->when($exceptDebtId !== null, fn ($query) => $query->where('id', '!=', $exceptDebtId))
            ->sum(DB::raw('amount - paid_amount'));
        $limit = (int) $customer->credit_limit;
        abort_if($outstanding + $amount > $limit, 409, 'Vượt hạn mức mua chịu của khách ('.MoneyService::formatVnd($limit).', đang nợ '.MoneyService::formatVnd($outstanding).').');
    }

    private function lock(int $id): object
    {
        $debt = DB::table('business_debts')->where('id', $id)->lockForUpdate()->first();
        abort_unless($debt !== null, 404, 'Không tìm thấy khoản công nợ.');

        return $debt;
    }

    private function hydrate(object $row, ?string $today = null): object
    {
        $todayDate = CarbonImmutable::parse($today ?? now()->toDateString())->startOfDay();
        $row->id = (int) $row->id;
        $row->amount = (int) $row->amount;
        $row->paid_amount = (int) $row->paid_amount;
        $row->remaining = in_array($row->status, ['open', 'pending_approval'], true) ? max(0, $row->amount - $row->paid_amount) : 0;
        $row->kind_label = self::KINDS[$row->kind] ?? $row->kind;
        $row->status_label = self::STATUSES[$row->status] ?? $row->status;
        $row->due_on = $row->due_on ? substr((string) $row->due_on, 0, 10) : null;
        $row->days_to_due = $row->due_on !== null
            ? (int) $todayDate->diffInDays(CarbonImmutable::parse($row->due_on)->startOfDay(), false)
            : null;
        $row->overdue_days = $row->days_to_due !== null && $row->days_to_due < 0 && $row->remaining > 0 ? -$row->days_to_due : 0;
        $row->remaining_formatted = MoneyService::formatVnd($row->remaining);
        $row->amount_formatted = MoneyService::formatVnd($row->amount);
        $row->paid_formatted = MoneyService::formatVnd($row->paid_amount);

        return $row;
    }

    /**
     * Ghi tiền mặt của một phiếu công nợ vào két của ca đang mở, trả về mã ca. Mã phiếu ở cuối lý do để Sổ quỹ không tính hai lần.
     * Chưa mở ca thì không ghi két: tiền đầu ca sau được đếm lại nên vẫn đúng. Gọi trong transaction của khoản thu / trả.
     */
    private function moveDrawerCash(int $voucherId, string $type, int $amount, string $reason, int $actorId): ?int
    {
        return DrawerCash::forVoucher($voucherId, $type, $amount, $reason, $actorId);
    }

    /**
     * Khoản trả này đã lấy / bỏ tiền ở két, nên khi đảo thì két cũng phải đổi lại.
     */
    private function wentThroughDrawer(object $payment): bool
    {
        $code = $payment->method === 'cash' ? DB::table('finance_vouchers')->where('id', $payment->finance_voucher_id)->value('voucher_code') : null;

        return DrawerCash::passed($code);
    }
}
