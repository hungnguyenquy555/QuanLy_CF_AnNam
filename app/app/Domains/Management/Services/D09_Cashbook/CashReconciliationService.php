<?php

namespace App\Domains\Management\Services\D09_Cashbook;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D09.07 đối soát tiền mặt, D09.08 đối soát chuyển khoản, D09.09 chênh lệch số dư và yêu cầu xử lý.
 *
 * Đối soát KHÔNG tự sửa tiền: kết quả là một hồ sơ trong `finance_reconciliations` (kèm audit `d09.reconciliation.*`) và thông báo
 * yêu cầu xử lý. Chỉ khi người có quyền tài chính chọn "ghi bút toán điều chỉnh" cho chênh lệch tiền mặt mới phát
 * sinh một phiếu thu/chi đã ghi sổ (qua {@see PaymentService::postFinanceVoucher()}), đúng một lần cho mỗi hồ sơ.
 */
class CashReconciliationService
{
    public const ACTION_CASH = 'd09.reconciliation.cash';

    public const ACTION_BANK = 'd09.reconciliation.bank';

    public const ACTION_RESOLVED = 'd09.reconciliation.resolved';

    public const SUBJECT = 'd09_reconciliation';

    /** Số ngày lệch tối đa khi ghép giao dịch sao kê với sổ theo số tiền. */
    public const MATCH_DAY_WINDOW = 2;

    public function __construct(private readonly CashbookLedgerService $ledger) {}

    /**
     * D09.07: so số dư sổ quỹ tiền mặt với tiền thực đếm. Không đổi số dư.
     *
     * @param  array{counted: int, note?: string|null, denominations?: array<int, int>}  $data
     * @return array<string, mixed>
     */
    public function countCash(int $accountId, array $data, int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('d09.reconcile.cash', $idempotencyKey, $data + ['account_id' => $accountId], function () use ($accountId, $data, $actorId): array {
            $account = $this->ledger->findAccount($accountId);
            abort_unless($account->kind === 'cash', 422, 'Chỉ kiểm đếm được quỹ tiền mặt.');
            abort_unless((bool) $account->active, 409, 'Quỹ đã ngừng sử dụng.');

            $book = $this->ledger->balance((string) $account->code);
            $counted = (int) $data['counted'];
            $difference = $counted - $book;
            $details = [
                'type' => 'cash',
                'account_id' => $accountId,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'book_balance' => $book,
                'counted' => $counted,
                'difference' => $difference,
                'denominations' => $data['denominations'] ?? [],
                'note' => $data['note'] ?? null,
                'status' => $difference === 0 ? 'matched' : 'open',
            ];
            $caseId = $this->storeCase($accountId, 'cash', null, null, $book, $counted, $difference, ['denominations' => $details['denominations']], $data['note'] ?? null, $details['status'], $actorId);
            AuditService::record(self::ACTION_CASH, self::SUBJECT, $caseId, $details, reason: $data['note'] ?? null, actorId: $actorId);
            if ($difference !== 0) {
                $this->notify('Chênh lệch quỹ tiền mặt '.$account->name, 'Kiểm đếm lệch '.$this->vnd($difference).' so với sổ (hồ sơ #'.$caseId.'). Cần xử lý.');
            }

            return ['resource_type' => self::SUBJECT, 'resource_id' => $caseId, 'case_id' => $caseId, 'book_balance' => $book, 'counted' => $counted, 'difference' => $difference, 'status' => $details['status'], 'status_code' => 201];
        }, $actorId);
    }

    /**
     * D09.08: ghép từng dòng sao kê (ngày; số tiền có dấu; tham chiếu) với giao dịch sổ của tài khoản ngân hàng.
     * Ưu tiên khớp theo mã tham chiếu, sau đó theo số tiền + chiều + ngày gần nhất (±{@see self::MATCH_DAY_WINDOW} ngày).
     *
     * @param  list<array{date: string, amount: int, reference: string}>  $lines
     * @return array<string, mixed>
     */
    public function reconcileBank(int $accountId, Carbon $from, Carbon $to, array $lines, int $actorId, string $idempotencyKey): array
    {
        $payload = ['account_id' => $accountId, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'lines' => $lines];

        return IdempotencyService::run('d09.reconcile.bank', $idempotencyKey, $payload, function () use ($accountId, $from, $to, $lines, $actorId): array {
            $account = $this->ledger->findAccount($accountId);
            abort_unless($account->kind === 'bank', 422, 'Chỉ đối soát sao kê cho tài khoản ngân hàng.');

            $book = $this->ledger->entries($from->copy()->startOfDay(), $to->copy()->endOfDay(), (string) $account->code)
                ->reject(fn (array $row): bool => $row['is_opening'])
                ->values()->all();
            $usedBook = [];
            $matched = [];
            $statementOnly = [];

            $pending = [];
            foreach ($lines as $index => $line) {
                $direction = $line['amount'] >= 0 ? 'in' : 'out';
                $amount = abs($line['amount']);
                $found = null;
                if ($line['reference'] !== '') {
                    foreach ($book as $bookIndex => $row) {
                        if (! isset($usedBook[$bookIndex]) && $row['direction'] === $direction && $row['amount'] === $amount && $row['reference'] === $line['reference']) {
                            $found = $bookIndex;
                            break;
                        }
                    }
                }
                if ($found === null) {
                    $pending[$index] = [$direction, $amount];

                    continue;
                }
                $usedBook[$found] = true;
                $matched[] = ['statement' => $line, 'book_key' => $book[$found]['key'], 'by' => 'reference'];
            }
            foreach ($pending as $index => [$direction, $amount]) {
                $line = $lines[$index];
                $lineDate = Carbon::parse($line['date'])->startOfDay();
                $best = null;
                $bestGap = null;
                foreach ($book as $bookIndex => $row) {
                    if (isset($usedBook[$bookIndex]) || $row['direction'] !== $direction || $row['amount'] !== $amount) {
                        continue;
                    }
                    $gap = (int) abs(Carbon::parse(substr($row['occurred_at'], 0, 10))->diffInDays($lineDate));
                    if ($gap <= self::MATCH_DAY_WINDOW && ($bestGap === null || $gap < $bestGap)) {
                        $best = $bookIndex;
                        $bestGap = $gap;
                    }
                }
                if ($best === null) {
                    $statementOnly[] = $line;

                    continue;
                }
                $usedBook[$best] = true;
                $matched[] = ['statement' => $line, 'book_key' => $book[$best]['key'], 'by' => 'amount_date'];
            }
            $bookOnly = [];
            foreach ($book as $bookIndex => $row) {
                if (! isset($usedBook[$bookIndex])) {
                    $bookOnly[] = ['key' => $row['key'], 'occurred_at' => $row['occurred_at'], 'direction' => $row['direction'], 'amount' => $row['amount'], 'description' => $row['description']];
                }
            }

            $paymentIds = collect($matched)->pluck('book_key')
                ->filter(fn (string $key): bool => str_starts_with($key, 'payment:'))
                ->map(fn (string $key): int => (int) substr($key, 8))->values()->all();
            if ($paymentIds !== []) {
                DB::table('payments')->whereIn('id', $paymentIds)->update(['reconcile_status' => 'matched', 'reconciled_at' => now(), 'reconciled_by' => $actorId]);
            }

            $statementNet = array_sum(array_column($lines, 'amount'));
            $bookNet = (int) array_sum(array_column($book, 'signed'));
            $open = $statementOnly !== [] || $bookOnly !== [];
            $details = [
                'type' => 'bank',
                'account_id' => $accountId,
                'account_code' => $account->code,
                'account_name' => $account->name,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'statement_net' => $statementNet,
                'book_net' => $bookNet,
                'difference' => $statementNet - $bookNet,
                'matched_count' => count($matched),
                'statement_only' => array_slice($statementOnly, 0, 200),
                'book_only' => array_slice($bookOnly, 0, 200),
                'status' => $open ? 'open' : 'matched',
            ];
            $caseId = $this->storeCase($accountId, 'bank', $details['from'], $details['to'], $bookNet, $statementNet, $details['difference'], [
                'matched_count' => $details['matched_count'],
                'statement_only' => $details['statement_only'],
                'book_only' => $details['book_only'],
            ], null, $details['status'], $actorId);
            AuditService::record(self::ACTION_BANK, self::SUBJECT, $caseId, [
                'account_id' => $accountId, 'from' => $details['from'], 'to' => $details['to'],
                'matched_count' => $details['matched_count'], 'difference' => $details['difference'], 'status' => $details['status'],
            ], actorId: $actorId);
            if ($open) {
                $this->notify('Sao kê chưa khớp: '.$account->name, count($statementOnly).' dòng sao kê và '.count($bookOnly).' giao dịch sổ chưa khớp (hồ sơ #'.$caseId.').');
            }

            return ['resource_type' => self::SUBJECT, 'resource_id' => $caseId, 'case_id' => $caseId, 'matched_count' => count($matched),
                'statement_only' => $statementOnly, 'book_only' => $bookOnly, 'difference' => $details['difference'], 'status' => $details['status'], 'status_code' => 201];
        }, $actorId);
    }

    /**
     * Đọc sao kê dạng văn bản: mỗi dòng "YYYY-MM-DD;số tiền;tham chiếu" (dấu ; , hoặc tab). Số tiền nguyên, âm là tiền ra.
     *
     * @return list<array{date: string, amount: int, reference: string}>
     */
    public function parseStatement(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($text)) ?: [] as $number => $raw) {
            $raw = trim($raw);
            if ($raw === '' || str_starts_with($raw, '#')) {
                continue;
            }
            $parts = array_map('trim', preg_split('/[;\t,]/', $raw, 3) ?: []);
            $lineNo = $number + 1;
            abort_if(count($parts) < 2, 422, 'Dòng sao kê '.$lineNo.' thiếu ngày hoặc số tiền.');
            abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $parts[0]) === 1 && strtotime($parts[0]) !== false, 422, 'Dòng sao kê '.$lineNo.': ngày phải theo định dạng YYYY-MM-DD.');
            $amountText = str_replace(['.', ' '], '', $parts[1]);
            abort_unless(preg_match('/^[+-]?\d{1,15}$/', $amountText) === 1 && (int) $amountText !== 0, 422, 'Dòng sao kê '.$lineNo.': số tiền phải là số nguyên VND khác 0.');
            $lines[] = ['date' => $parts[0], 'amount' => (int) $amountText, 'reference' => mb_substr((string) ($parts[2] ?? ''), 0, 100)];
        }
        abort_if($lines === [], 422, 'Sao kê chưa có dòng giao dịch nào.');
        abort_if(count($lines) > 1000, 422, 'Mỗi lần đối soát tối đa 1.000 dòng sao kê.');

        return $lines;
    }

    /**
     * D09.09: hồ sơ đối soát kèm trạng thái xử lý (mới nhất trước).
     */
    public function cases(?string $status = null): Collection
    {
        return $this->caseQuery()
            ->when($status !== null, fn ($query) => $query->where('r.status', $status))
            ->orderByDesc('r.id')->limit(300)
            ->get()
            ->map(fn (object $row): object => $this->hydrateCase($row));
    }

    public function findCase(int $caseId): object
    {
        $row = $this->caseQuery()->where('r.id', $caseId)->first();
        abort_unless($row, 404, 'Không tìm thấy hồ sơ đối soát.');

        return $this->hydrateCase($row);
    }

    private function caseQuery(): Builder
    {
        return DB::table('finance_reconciliations as r')
            ->join('finance_accounts as a', 'a.id', '=', 'r.finance_account_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->select('r.*', 'a.code as account_code', 'a.name as account_name', 'u.name as user_name');
    }

    /**
     * Keep the shape the views read: `data` (type, account, balances, payload), `resolution` and `status`.
     */
    private function hydrateCase(object $row): object
    {
        $payload = json_decode((string) ($row->payload ?? ''), true) ?: [];
        $isCash = $row->type === 'cash';
        $row->user_id = (int) $row->created_by;
        $row->action = $isCash ? self::ACTION_CASH : self::ACTION_BANK;
        $row->data = $payload + [
            'type' => $row->type,
            'account_id' => (int) $row->finance_account_id,
            'account_code' => $row->account_code,
            'account_name' => $row->account_name,
            'difference' => (int) $row->difference,
            'note' => $row->note,
            'status' => $row->status,
        ] + ($isCash
            ? ['book_balance' => (int) $row->book_balance, 'counted' => (int) $row->counted_or_statement]
            : ['from' => $row->period_from ? substr((string) $row->period_from, 0, 10) : null, 'to' => $row->period_to ? substr((string) $row->period_to, 0, 10) : null,
                'book_net' => (int) $row->book_balance, 'statement_net' => (int) $row->counted_or_statement]);
        $row->resolution = $row->resolution !== null ? [
            'resolution' => $row->resolution,
            'note' => $row->resolution_note,
            'voucher_id' => $row->adjust_voucher_id !== null ? (int) $row->adjust_voucher_id : null,
            'resolved_by' => $row->resolved_by !== null ? (int) $row->resolved_by : null,
            'at' => (string) $row->resolved_at,
        ] : null;

        return $row;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeCase(int $accountId, string $type, ?string $from, ?string $to, int $book, int $countedOrStatement, int $difference, array $payload, ?string $note, string $status, int $actorId): int
    {
        return (int) DB::table('finance_reconciliations')->insertGetId([
            'finance_account_id' => $accountId,
            'type' => $type,
            'period_from' => $from,
            'period_to' => $to,
            'book_balance' => $book,
            'counted_or_statement' => $countedOrStatement,
            'difference' => $difference,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'status' => $status,
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * D09.09: xử lý một hồ sơ chênh lệch — giải trình (không đổi tiền) hoặc ghi bút toán điều chỉnh (chỉ tiền mặt).
     * Người xử lý khác người lập hồ sơ, trừ chủ quán.
     *
     * @return array<string, mixed>
     */
    public function resolve(int $caseId, string $resolution, string $note, int $actorId, bool $actorIsOwner, string $idempotencyKey): array
    {
        $payload = ['case_id' => $caseId, 'resolution' => $resolution, 'note' => $note];

        return IdempotencyService::run('d09.reconcile.resolve', $idempotencyKey, $payload, function () use ($caseId, $resolution, $note, $actorId, $actorIsOwner): array {
            DB::table('finance_reconciliations')->where('id', $caseId)->lockForUpdate()->first();
            $case = $this->findCase($caseId);
            abort_if($case->status !== 'open', 409, 'Hồ sơ đối soát này không còn chờ xử lý.');
            abort_if(! $actorIsOwner && (int) $case->user_id === $actorId, 403, 'Người lập hồ sơ đối soát không được tự xử lý chênh lệch.');

            $voucherId = null;
            if ($resolution === 'adjust') {
                abort_unless(($case->data['type'] ?? '') === 'cash', 422, 'Chênh lệch ngân hàng xử lý bằng phiếu thu/chi (D08) hoặc giải trình, không điều chỉnh tự động.');
                $difference = (int) $case->data['difference'];
                $voucherId = PaymentService::postFinanceVoucher(
                    $difference > 0 ? 'in' : 'out',
                    $difference > 0 ? 'other_income' : 'other_expense',
                    abs($difference),
                    (string) $case->data['account_code'],
                    'Điều chỉnh '.($difference > 0 ? 'thừa' : 'thiếu').' quỹ tiền mặt theo kiểm đếm #'.$caseId.': '.$note,
                    'd09:reconcile-adjust:'.$caseId,
                    $actorId
                );
            }
            DB::table('finance_reconciliations')->where('id', $caseId)->update([
                'status' => 'resolved',
                'resolution' => $resolution,
                'resolution_note' => mb_substr($note, 0, 255),
                'adjust_voucher_id' => $voucherId,
                'resolved_by' => $actorId,
                'resolved_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record(self::ACTION_RESOLVED, self::SUBJECT, $caseId, [
                'resolution' => $resolution,
                'note' => $note,
                'voucher_id' => $voucherId,
                'resolved_by' => $actorId,
            ], reason: $note, actorId: $actorId);

            return ['resource_type' => self::SUBJECT, 'resource_id' => $caseId, 'resolution' => $resolution, 'voucher_id' => $voucherId];
        }, $actorId);
    }

    private function notify(string $title, string $message): void
    {
        foreach ($this->ledger->financeUserIds() as $userId) {
            DB::table('system_notifications')->insert([
                'user_id' => $userId,
                'title' => mb_substr($title, 0, 160),
                'message' => mb_substr($message, 0, 500),
                'level' => 'warning',
                'event' => 'finance.alert',
                'link' => '/mgmt/d09/discrepancies',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function vnd(int $amount): string
    {
        return ($amount < 0 ? '-' : '+').number_format(abs($amount), 0, ',', '.').' ₫';
    }
}
