<?php

namespace App\Domains\Management\Services\D09_Cashbook;

use App\Domains\Pos\Services\B06_CashShift\DrawerCash;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D09.03 số dư đầu kỳ có duyệt và D09.06 chuyển tiền giữa các quỹ.
 *
 * Chuyển quỹ = hai vế cân bằng trong `finance_cash_book` (cùng `fund_transfers.id`, danh mục `internal_transfer`) nên
 * tổng quỹ toàn quán không đổi và không tính vào thu/chi. Phí chuyển là khoản chi thật, ghi riêng qua
 * {@see PaymentService::postFinanceVoucher()} (một phiếu D08 đã ghi sổ). Bút toán đã ghi không sửa/xóa (BR-04):
 * sai thì đảo bằng cặp bút toán ngược.
 */
class FundTransferService
{
    public const KIND_INTERNAL = 'internal';

    public const KIND_REVERSAL = 'reversal';

    public function __construct(private readonly CashbookLedgerService $ledger) {}

    /**
     * D09.03: đề nghị số dư đầu kỳ (chưa ghi sổ cho đến khi được duyệt).
     *
     * @param  array{amount: int, occurred_at: string, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function requestOpening(int $accountId, array $data, int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('d09.opening.request', $idempotencyKey, $data + ['account_id' => $accountId], function () use ($accountId, $data, $actorId): array {
            $account = DB::table('finance_accounts')->where('id', $accountId)->lockForUpdate()->first();
            abort_unless($account, 404, 'Không tìm thấy quỹ hoặc tài khoản.');
            abort_if(DB::table('finance_cash_book')->where('source_key', $this->ledger->openingKey($accountId))->exists(), 409, 'Số dư đầu kỳ của quỹ này đã được ghi sổ, không thể ghi lại. Hãy dùng bút toán điều chỉnh.');
            abort_if($this->ledger->openingRequest($accountId) !== null, 409, 'Quỹ này đang có đề nghị số dư đầu kỳ chờ duyệt.');

            $request = [
                'amount' => (int) $data['amount'],
                'occurred_at' => Carbon::parse($data['occurred_at'])->format('Y-m-d H:i:s'),
                'note' => $data['note'] ?? null,
                'requested_by' => $actorId,
                'requested_at' => now()->format('Y-m-d H:i:s'),
            ];
            $requestId = (int) DB::table('finance_opening_requests')->insertGetId([
                'finance_account_id' => $accountId,
                'amount' => $request['amount'],
                'occurred_at' => $request['occurred_at'],
                'note' => $request['note'] !== null ? mb_substr((string) $request['note'], 0, 255) : null,
                'status' => 'pending',
                'requested_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record('d09.opening.requested', 'finance_account', $accountId, $request + ['request_id' => $requestId], reason: $request['note'], actorId: $actorId);

            return ['resource_type' => 'finance_account', 'resource_id' => $accountId, 'request_id' => $requestId, 'status' => 'pending_approval', 'status_code' => 201];
        }, $actorId);
    }

    /**
     * D09.03: duyệt (ghi một bút toán opening, đúng một lần) hoặc từ chối đề nghị. Người duyệt khác người đề nghị,
     * trừ chủ quán.
     *
     * @return array<string, mixed>
     */
    public function decideOpening(int $accountId, bool $approve, ?string $note, int $actorId, bool $actorIsOwner, string $idempotencyKey): array
    {
        $payload = ['account_id' => $accountId, 'approve' => $approve, 'note' => $note];

        return IdempotencyService::run('d09.opening.decide', $idempotencyKey, $payload, function () use ($accountId, $approve, $note, $actorId, $actorIsOwner): array {
            $account = DB::table('finance_accounts')->where('id', $accountId)->lockForUpdate()->first();
            abort_unless($account, 404, 'Không tìm thấy quỹ hoặc tài khoản.');
            $request = $this->ledger->openingRequest($accountId);
            abort_if($request === null, 409, 'Không có đề nghị số dư đầu kỳ chờ duyệt.');
            abort_if(! $actorIsOwner && (int) $request['requested_by'] === $actorId, 403, 'Người đề nghị không được tự duyệt số dư đầu kỳ.');

            DB::table('finance_opening_requests')->where('id', $request['id'])->update([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $actorId,
                'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 255) : null,
                'updated_at' => now(),
            ]);

            if (! $approve) {
                AuditService::record('d09.opening.rejected', 'finance_account', $accountId, $request, reason: $note, actorId: $actorId);

                return ['resource_type' => 'finance_account', 'resource_id' => $accountId, 'status' => 'rejected'];
            }

            DB::table('finance_cash_book')->insert([
                'occurred_at' => $request['occurred_at'],
                'fund' => $account->code,
                'direction' => 'in',
                'amount' => (int) $request['amount'],
                'category_code' => CashbookLedgerService::CATEGORY_OPENING,
                'description' => mb_substr('Số dư đầu kỳ '.$account->name.($request['note'] ? ' · '.$request['note'] : ''), 0, 255),
                'source_key' => $this->ledger->openingKey($accountId),
                'user_id' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('finance_accounts')->where('id', $accountId)->update(['opening_balance' => (int) $request['amount'], 'updated_at' => now()]);
            AuditService::record('d09.opening.approved', 'finance_account', $accountId, $request + ['approved_by' => $actorId, 'approved_at' => now()->format('Y-m-d H:i:s')], reason: $note, actorId: $actorId);

            return ['resource_type' => 'finance_account', 'resource_id' => $accountId, 'status' => 'posted'];
        }, $actorId);
    }

    /**
     * D09.06: chuyển tiền giữa hai quỹ — hai vế liên kết, phí xử lý riêng.
     *
     * @param  array{from_account_id: int, to_account_id: int, amount: int, fee?: int|null, fee_side?: string|null, occurred_at?: string|null, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function transfer(array $data, int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('d09.transfer.create', $idempotencyKey, $data, function () use ($data, $actorId): array {
            abort_if((int) $data['from_account_id'] === (int) $data['to_account_id'], 422, 'Quỹ nguồn và quỹ đích phải khác nhau.');
            $accounts = DB::table('finance_accounts')->whereIn('id', [$data['from_account_id'], $data['to_account_id']])->lockForUpdate()->get()->keyBy('id');
            $from = $accounts->get((int) $data['from_account_id']);
            $to = $accounts->get((int) $data['to_account_id']);
            abort_unless($from && $to, 404, 'Không tìm thấy quỹ nguồn hoặc quỹ đích.');
            abort_unless($from->active && $to->active, 409, 'Quỹ đã ngừng sử dụng, không thể chuyển tiền.');

            $amount = (int) $data['amount'];
            $fee = (int) ($data['fee'] ?? 0);
            $feeAccount = ($data['fee_side'] ?? 'from') === 'to' ? $to : $from;
            $needFromSource = $amount + ($feeAccount->id === $from->id ? $fee : 0);
            $available = $this->ledger->balance((string) $from->code);
            abort_if($available < $needFromSource, 409, 'Số dư quỹ nguồn không đủ để chuyển (khả dụng '.number_format($available, 0, ',', '.').' ₫).');

            $occurredAt = filled($data['occurred_at'] ?? null) ? Carbon::parse((string) $data['occurred_at']) : now();
            abort_if($occurredAt->isFuture(), 422, 'Thời điểm chuyển tiền không được ở tương lai.');
            $note = trim((string) ($data['note'] ?? ''));

            $transferId = (int) DB::table('fund_transfers')->insertGetId([
                'occurred_at' => $occurredAt,
                'kind' => self::KIND_INTERNAL,
                'amount' => $amount,
                'from_account' => $from->code,
                'to_account' => $to->code,
                'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $label = 'Chuyển quỹ #'.$transferId.': '.$from->name.' → '.$to->name.($note !== '' ? ' · '.$note : '');
            $this->postLeg($occurredAt, (string) $from->code, 'out', $amount, $label, 'd09:transfer:'.$transferId.':out', $actorId);
            $this->postLeg($occurredAt, (string) $to->code, 'in', $amount, $label, 'd09:transfer:'.$transferId.':in', $actorId);

            $feeVoucherId = null;
            if ($fee > 0) {
                $feeVoucherId = PaymentService::postFinanceVoucher('out', 'other_expense', $fee, (string) $feeAccount->code, 'Phí chuyển tiền quỹ #'.$transferId, 'd09:transfer-fee:'.$transferId, $actorId);
            }

            $at = $occurredAt->format('Y-m-d H:i:s');
            if ($from->code === 'cash') {
                DrawerCash::move(self::code($transferId), 'out', $amount, 'Chuyển tiền sang '.$to->name, $actorId, $at);
            } elseif ($to->code === 'cash') {
                DrawerCash::move(self::code($transferId), 'in', $amount, 'Nhận tiền từ '.$from->name, $actorId, $at);
            }
            if ($feeVoucherId !== null && $feeAccount->code === 'cash') {
                DrawerCash::forVoucher((int) $feeVoucherId, 'out', $fee, 'Phí chuyển tiền', $actorId, $at);
            }

            AuditService::record('d09.transfer.created', 'fund_transfer', $transferId, [
                'from' => $from->code, 'to' => $to->code, 'amount' => $amount, 'fee' => $fee,
                'fee_account' => $feeAccount->code, 'fee_voucher_id' => $feeVoucherId,
            ], reason: $note !== '' ? $note : null, actorId: $actorId);

            return ['resource_type' => 'fund_transfer', 'resource_id' => $transferId, 'transfer_id' => $transferId, 'fee_voucher_id' => $feeVoucherId, 'status_code' => 201];
        }, $actorId);
    }

    /**
     * Mã lệnh chuyển quỹ gắn ở dòng két, để Sổ quỹ không tính hai lần.
     */
    public static function code(int $transferId): string
    {
        return 'CQ-'.str_pad((string) $transferId, 5, '0', STR_PAD_LEFT);
    }

    /**
     * BR-04: đảo một lần chuyển quỹ bằng cặp bút toán ngược (không xóa bút toán gốc). Phí ngân hàng đã chi không đảo.
     *
     * @return array<string, mixed>
     */
    public function reverse(int $transferId, string $reason, int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('d09.transfer.reverse', $idempotencyKey, ['transfer_id' => $transferId, 'reason' => $reason], function () use ($transferId, $reason, $actorId): array {
            $transfer = DB::table('fund_transfers')->where('id', $transferId)->lockForUpdate()->first();
            abort_unless($transfer && $transfer->kind === self::KIND_INTERNAL, 404, 'Không tìm thấy lệnh chuyển quỹ.');
            abort_if(DB::table('finance_cash_book')->where('source_key', 'd09:transfer:'.$transferId.':rev-in')->exists(), 409, 'Lệnh chuyển quỹ này đã được đảo.');
            $available = $this->ledger->balance((string) $transfer->to_account);
            abort_if($available < (int) $transfer->amount, 409, 'Số dư quỹ đích không đủ để đảo lệnh chuyển.');

            $reversalId = (int) DB::table('fund_transfers')->insertGetId([
                'occurred_at' => now(),
                'kind' => self::KIND_REVERSAL,
                'amount' => (int) $transfer->amount,
                'from_account' => $transfer->to_account,
                'to_account' => $transfer->from_account,
                'note' => mb_substr('Đảo lệnh #'.$transferId.': '.$reason, 0, 255),
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $label = 'Đảo chuyển quỹ #'.$transferId.' (chứng từ #'.$reversalId.'): '.$reason;
            $this->postLeg(now(), (string) $transfer->to_account, 'out', (int) $transfer->amount, $label, 'd09:transfer:'.$transferId.':rev-out', $actorId);
            $this->postLeg(now(), (string) $transfer->from_account, 'in', (int) $transfer->amount, $label, 'd09:transfer:'.$transferId.':rev-in', $actorId);

            if (DrawerCash::passed(self::code($transferId))) {
                DrawerCash::move(self::code($reversalId), $transfer->from_account === 'cash' ? 'in' : 'out', (int) $transfer->amount, 'Đảo chuyển quỹ', $actorId);
            }

            AuditService::record('d09.transfer.reversed', 'fund_transfer', $transferId, ['reversal_id' => $reversalId, 'amount' => (int) $transfer->amount], reason: $reason, actorId: $actorId);

            return ['resource_type' => 'fund_transfer', 'resource_id' => $reversalId, 'reversal_id' => $reversalId, 'status_code' => 201];
        }, $actorId);
    }

    public function transfers(): Collection
    {
        return DB::table('fund_transfers as t')
            ->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->whereIn('t.kind', [self::KIND_INTERNAL, self::KIND_REVERSAL])
            ->orderByDesc('t.occurred_at')->orderByDesc('t.id')->limit(200)
            ->get(['t.*', 'u.name as created_by_name'])
            ->map(function (object $row): object {
                $row->reversed = $row->kind === self::KIND_INTERNAL
                    && DB::table('finance_cash_book')->where('source_key', 'd09:transfer:'.$row->id.':rev-in')->exists();
                $row->fee = (int) DB::table('finance_vouchers')->where('source_key', 'd09:transfer-fee:'.$row->id)->value('amount');

                return $row;
            });
    }

    private function postLeg(Carbon $occurredAt, string $fund, string $direction, int $amount, string $description, string $sourceKey, int $actorId): void
    {
        DB::table('finance_cash_book')->insert([
            'occurred_at' => $occurredAt,
            'fund' => $fund,
            'direction' => $direction,
            'amount' => $amount,
            'category_code' => CashbookLedgerService::CATEGORY_INTERNAL,
            'description' => mb_substr($description, 0, 255),
            'source_key' => $sourceKey,
            'user_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
