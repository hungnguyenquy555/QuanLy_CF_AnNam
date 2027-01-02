<?php

namespace App\Domains\Management\Services\D09_Cashbook;

use App\Domains\Pos\Services\B04_Payment\PaymentCollectionService;
use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * D09 — Sổ quỹ hợp nhất (D09.01, D09.02, D09.04, D09.05, D09.10, D09.11, D09.12, D09.13).
 *
 * Sổ quỹ chỉ ĐỌC các nguồn đã ghi một lần, không ghi lại (chống cộng trùng):
 * - `finance_cash_book`: phiếu D08, chi lương D07, trả NCC chuyển khoản C06, chuyển quỹ / số dư đầu kỳ của D09.
 * - `payments` (succeeded) và `refunds` (succeeded) của POS: tiền mặt vào quỹ {@see self::POS_CASH_FUND},
 *   chuyển khoản/thẻ/ví vào quỹ {@see self::POS_NONCASH_FUND}.
 * - `cash_movements` của két (thu khác, chi trong ca, cọc đặt bàn tiền mặt, trả NCC tiền mặt). Bàn giao két giữa
 *   thu ngân là nội bộ trong két nên bỏ qua. Khoản chi trong ca ghi "(CT: mã phiếu)" trùng phiếu D08 đã ghi sổ quỹ
 *   tiền mặt được bỏ qua để không trừ hai lần.
 *
 * Cọc đặt bàn (orders.deposit_amount) đã vào két qua cash_movements lúc thu, không phải payments, nên chỉ tính một lần.
 * Số dư luôn tính từ sổ (không lưu số dư), tiền là số nguyên VND (BR-02).
 */
class CashbookLedgerService
{
    public const POS_CASH_FUND = 'cash';

    public const POS_NONCASH_FUND = 'bank';

    public const KINDS = ['cash' => 'Quỹ tiền mặt / Két', 'bank' => 'Tài khoản ngân hàng'];

    public const CATEGORY_INTERNAL = 'internal_transfer';

    public const CATEGORY_OPENING = 'opening_balance';

    public const SOURCE_LABELS = [
        'cashbook' => 'Sổ quỹ / phiếu thu chi',
        'pos_payment' => 'Thanh toán POS',
        'pos_refund' => 'Hoàn tiền POS',
        'cash_drawer' => 'Két ca bán hàng',
    ];

    public const CATEGORY_LABELS = [
        'internal_transfer' => 'Chuyển quỹ nội bộ',
        'opening_balance' => 'Số dư đầu kỳ',
        'sales' => 'Thu bán hàng POS',
        'refund' => 'Hoàn tiền khách',
        'booking_deposit' => 'Thu cọc đặt bàn',
        'supplier_payment' => 'Thanh toán nhà cung cấp',
        'drawer_other_in' => 'Thu khác tại két',
        'drawer_expense' => 'Chi trong ca',
        'salary' => 'Chi lương',
        'supplier_debt' => 'Công nợ nhà cung cấp',
        'other_expense' => 'Chi phí khác',
        'other_income' => 'Thu nhập khác',
        'capital_in' => 'Góp vốn',
        'capital_out' => 'Rút vốn',
    ];

    public function canManage(?object $user = null): bool
    {
        return RbacService::allowed('finance.manage', $user);
    }

    public function canCountCash(?object $user = null): bool
    {
        return $this->canManage($user) || RbacService::allowed('shifts.own', $user);
    }

    /**
     * D09.01/D09.02: quỹ và tài khoản, kèm số dư sổ hiện tại và người phụ trách.
     *
     * @param  array<string, int>|null  $balances  số dư đã tính sẵn, để trang không cộng sổ hai lần
     */
    public function accounts(bool $activeOnly = false, ?array $balances = null): Collection
    {
        $balances ??= $this->balances();

        return DB::table('finance_accounts as a')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->when($activeOnly, fn ($q) => $q->where('a.active', true))
            ->orderBy('a.kind')->orderBy('a.name')
            ->get(['a.*', 'b.name as branch_name'])
            ->map(function (object $account) use ($balances): object {
                $account->balance = $balances[$account->code] ?? 0;
                $custodianId = $this->custodianId((int) $account->id);
                $account->custodian_id = $custodianId;
                $account->custodian_name = $custodianId ? DB::table('users')->where('id', $custodianId)->value('name') : null;
                $account->opening_posted = DB::table('finance_cash_book')->where('source_key', $this->openingKey((int) $account->id))->exists();
                $account->opening_request = $this->openingRequest((int) $account->id);
                $account->is_low = (int) $account->low_balance_threshold > 0 && $account->balance < (int) $account->low_balance_threshold;

                return $account;
            });
    }

    public function findAccount(int $id): object
    {
        $account = DB::table('finance_accounts')->find($id);
        abort_unless($account, 404, 'Không tìm thấy quỹ hoặc tài khoản.');

        return $account;
    }

    /**
     * D09.01/D09.02: tạo quỹ tiền mặt hoặc tài khoản ngân hàng. Số tài khoản chỉ lưu dạng che bớt.
     *
     * @param  array{code: string, name: string, kind: string, bank_name?: string|null, account_number?: string|null, branch_id?: int|null, custodian_id?: int|null, low_balance_threshold?: int|null}  $data
     * @return array<string, mixed>
     */
    public function createAccount(array $data, int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('d09.account.create', $idempotencyKey, $data, function () use ($data, $actorId): array {
            abort_if(DB::table('finance_accounts')->where('code', $data['code'])->exists(), 422, 'Mã quỹ đã tồn tại.');
            abort_if($data['kind'] === 'bank' && blank($data['bank_name'] ?? null), 422, 'Tài khoản ngân hàng cần tên ngân hàng.');

            $id = (int) DB::table('finance_accounts')->insertGetId([
                'code' => $data['code'],
                'name' => $data['name'],
                'kind' => $data['kind'],
                'bank_name' => $data['kind'] === 'bank' ? $data['bank_name'] : null,
                'account_number_masked' => $data['kind'] === 'bank' ? $this->maskAccountNumber($data['account_number'] ?? null) : null,
                'opening_balance' => 0,
                'low_balance_threshold' => (int) ($data['low_balance_threshold'] ?? 0),
                'branch_id' => $data['branch_id'] ?? RbacService::defaultBranchId(),
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->setCustodian($id, $data['custodian_id'] ?? null);

            AuditService::record('d09.account.created', 'finance_account', $id, [
                'code' => $data['code'],
                'kind' => $data['kind'],
                'bank_name' => $data['bank_name'] ?? null,
                'custodian_id' => $data['custodian_id'] ?? null,
                'low_balance_threshold' => (int) ($data['low_balance_threshold'] ?? 0),
            ], actorId: $actorId);

            return ['resource_type' => 'finance_account', 'resource_id' => $id, 'account_id' => $id, 'status_code' => 201];
        }, $actorId);
    }

    /**
     * D09.01/D09.02/D09.12: sửa tên, ngân hàng, người phụ trách, ngưỡng cảnh báo, trạng thái. Mã và loại quỹ không đổi
     * vì là khóa của sổ quỹ.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateAccount(int $id, array $data, int $actorId): object
    {
        return DB::transaction(function () use ($id, $data, $actorId): object {
            $account = DB::table('finance_accounts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($account, 404, 'Không tìm thấy quỹ hoặc tài khoản.');

            $update = [
                'name' => $data['name'],
                'low_balance_threshold' => (int) ($data['low_balance_threshold'] ?? 0),
                'active' => (bool) ($data['active'] ?? true),
            ];
            if ($account->kind === 'bank') {
                abort_if(blank($data['bank_name'] ?? null), 422, 'Tài khoản ngân hàng cần tên ngân hàng.');
                $update['bank_name'] = $data['bank_name'];
                if (filled($data['account_number'] ?? null)) {
                    $update['account_number_masked'] = $this->maskAccountNumber((string) $data['account_number']);
                }
            }
            $beforeCustodian = $this->custodianId($id);
            DB::table('finance_accounts')->where('id', $id)->update($update + ['updated_at' => now()]);
            $this->setCustodian($id, $data['custodian_id'] ?? null);

            AuditService::record(
                'd09.account.updated',
                'finance_account',
                $id,
                ['changes' => AuditService::diff($account, $update)],
                ['custodian_id' => $beforeCustodian],
                ['custodian_id' => $data['custodian_id'] ?? null],
                actorId: $actorId
            );

            return DB::table('finance_accounts')->find($id);
        });
    }

    /**
     * Tạo nhanh hai quỹ mặc định khớp mã quỹ mà POS/D08 đang ghi (cash, bank).
     *
     * @return array<string, mixed>
     */
    public function ensureDefaultAccounts(int $actorId, string $idempotencyKey): array
    {
        return IdempotencyService::run('d09.account.defaults', $idempotencyKey, ['defaults' => true], function () use ($actorId): array {
            $created = [];
            foreach ([self::POS_CASH_FUND => ['Két chính / Quỹ tiền mặt', 'cash'], self::POS_NONCASH_FUND => ['Tài khoản ngân hàng chính', 'bank']] as $code => [$name, $kind]) {
                if (DB::table('finance_accounts')->where('code', $code)->exists()) {
                    continue;
                }
                $id = (int) DB::table('finance_accounts')->insertGetId([
                    'code' => $code, 'name' => $name, 'kind' => $kind,
                    'bank_name' => $kind === 'bank' ? 'Chưa cập nhật' : null,
                    'opening_balance' => 0, 'low_balance_threshold' => 0,
                    'branch_id' => RbacService::defaultBranchId(), 'active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                AuditService::record('d09.account.created', 'finance_account', $id, ['code' => $code, 'kind' => $kind, 'default' => true], actorId: $actorId);
                $created[] = $code;
            }

            return ['created' => $created, 'status_code' => 201];
        }, $actorId);
    }

    public function maskAccountNumber(?string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $number) ?? '';
        if ($digits === '') {
            return null;
        }

        return str_repeat('*', max(0, min(8, strlen($digits) - 4))).substr($digits, -4);
    }

    public function custodianId(int $accountId): ?int
    {
        $value = DB::table('finance_accounts')->where('id', $accountId)->value('custodian_user_id');

        return $value !== null ? (int) $value : null;
    }

    private function setCustodian(int $accountId, ?int $userId): void
    {
        DB::table('finance_accounts')->where('id', $accountId)->update(['custodian_user_id' => $userId, 'updated_at' => now()]);
    }

    public function openingKey(int $accountId): string
    {
        return 'd09:opening:'.$accountId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function openingRequest(int $accountId): ?array
    {
        $row = DB::table('finance_opening_requests')
            ->where('finance_account_id', $accountId)
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->first();
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'amount' => (int) $row->amount,
            'occurred_at' => (string) $row->occurred_at,
            'note' => $row->note,
            'requested_by' => (int) $row->requested_by,
            'requested_at' => (string) $row->created_at,
        ];
    }

    /**
     * Tất cả bút toán sổ quỹ đã chuẩn hóa, sắp theo thời điểm (D09.04, D09.05, D09.13).
     *
     * @return Collection<int, array{key: string, occurred_at: string, fund: string, direction: string, amount: int, signed: int, category: string, description: string, source: string, reference: string, is_internal: bool, is_opening: bool}>
     */
    public function entries(?Carbon $from = null, ?Carbon $to = null, ?string $fund = null): Collection
    {
        $rows = $this->manualEntries($from, $to, $fund);

        if ($this->isPosFund($fund)) {
            $payments = $this->paymentQuery($from, $to, $fund)
                ->get(['p.id', 'p.order_id', 'p.method', 'p.amount', 'p.created_at', 'p.bank_transaction_id', 'p.reference']);
            foreach ($payments as $payment) {
                $rows->push($this->entry(
                    'payment:'.$payment->id,
                    (string) $payment->created_at,
                    $this->posFundOf($payment->method),
                    'in',
                    (int) $payment->amount,
                    'sales',
                    'Thu tiền đơn #'.$payment->order_id.' ('.(PaymentCollectionService::METHOD_LABELS[$payment->method] ?? $payment->method).')',
                    'pos_payment',
                    (string) ($payment->bank_transaction_id ?: $payment->reference ?: 'payment:'.$payment->id)
                ));
            }

            $refunds = $this->refundQuery($from, $to, $fund)
                ->get(['r.id', 'r.order_id', 'r.method', 'r.amount', 'r.created_at', 'r.reason']);
            foreach ($refunds as $refund) {
                $rows->push($this->entry(
                    'refund:'.$refund->id,
                    (string) $refund->created_at,
                    $this->posFundOf($refund->method),
                    'out',
                    (int) $refund->amount,
                    'refund',
                    'Hoàn tiền đơn #'.$refund->order_id.': '.$refund->reason,
                    'pos_refund',
                    'refund:'.$refund->id
                ));
            }
        }

        return $rows
            ->sortBy(fn (array $row): string => $row['occurred_at'].'|'.$row['key'])
            ->values();
    }

    /**
     * Bút toán cho các bảng dòng tiền: như {@see self::entries()}, nhưng tiền bán và tiền hoàn của POS đã cộng sẵn
     * theo ngày và quỹ, để xem cả năm không phải nạp từng lần thu.
     *
     * @return Collection<int, array{key: string, occurred_at: string, fund: string, direction: string, amount: int, signed: int, category: string, description: string, source: string, reference: string, is_internal: bool, is_opening: bool}>
     */
    public function flowEntries(Carbon $from, Carbon $to, ?string $fund = null): Collection
    {
        $rows = $this->manualEntries($from, $to, $fund);

        if ($this->isPosFund($fund)) {
            $sources = [
                ['p', $this->paymentQuery($from, $to, $fund), 'in', 'sales', 'pos_payment'],
                ['r', $this->refundQuery($from, $to, $fund), 'out', 'refund', 'pos_refund'],
            ];
            foreach ($sources as [$alias, $query, $direction, $category, $source]) {
                $days = $query->selectRaw("date({$alias}.created_at) as day, {$alias}.method as method, sum({$alias}.amount) as total")
                    ->groupByRaw("date({$alias}.created_at), {$alias}.method")->orderBy('day')->get();
                foreach ($days as $day) {
                    $key = $source.':'.$day->day.':'.$day->method;
                    $rows->push($this->entry($key, (string) $day->day, $this->posFundOf($day->method), $direction, (int) $day->total, $category, self::CATEGORY_LABELS[$category], $source, $key));
                }
            }
        }

        return $rows;
    }

    /**
     * Sổ quỹ đã ghi tay hoặc từ phiếu, và thu chi khác tại két.
     *
     * @return Collection<int, array{key: string, occurred_at: string, fund: string, direction: string, amount: int, signed: int, category: string, description: string, source: string, reference: string, is_internal: bool, is_opening: bool}>
     */
    private function manualEntries(?Carbon $from, ?Carbon $to, ?string $fund): Collection
    {
        $rows = collect();

        $book = DB::table('finance_cash_book')
            ->when($from, fn (Builder $query) => $query->whereDate('occurred_at', '>=', $from->toDateString()))
            ->when($to, fn (Builder $query) => $query->whereDate('occurred_at', '<=', $to->toDateString()))
            ->when($fund, fn (Builder $query) => $query->where('fund', $fund))
            ->get();
        foreach ($book as $row) {
            $rows->push($this->entry(
                (string) $row->source_key,
                (string) $row->occurred_at,
                (string) $row->fund,
                (string) $row->direction,
                (int) $row->amount,
                (string) $row->category_code,
                (string) $row->description,
                'cashbook',
                (string) $row->source_key
            ));
        }

        if ($fund === null || $fund === self::POS_CASH_FUND) {
            foreach ($this->drawerMovements($from, $to) as $movement) {
                $rows->push($this->entry(
                    'cash_movement:'.$movement->id,
                    (string) $movement->created_at,
                    self::POS_CASH_FUND,
                    (string) $movement->type,
                    (int) $movement->amount,
                    $movement->category,
                    (string) $movement->reason,
                    'cash_drawer',
                    'cash_movement:'.$movement->id
                ));
            }
        }

        return $rows
            ->filter(fn (array $row): bool => ($from === null || $row['occurred_at'] >= $from->format('Y-m-d H:i:s'))
                && ($to === null || $row['occurred_at'] <= $to->format('Y-m-d H:i:s')))
            ->values();
    }

    /**
     * Số dư sổ theo quỹ (mã quỹ => số dư VND), tùy chọn tại một thời điểm.
     * Cộng ngay trong CSDL, cùng nguồn và cùng quy tắc loại trùng với {@see self::entries()}.
     *
     * @return array<string, int>
     */
    public function balances(?Carbon $asOf = null, ?string $fund = null): array
    {
        $balances = DB::table('finance_cash_book')
            ->when($asOf, fn (Builder $query) => $query->where('occurred_at', '<=', $asOf->format('Y-m-d H:i:s')))
            ->when($fund, fn (Builder $query) => $query->where('fund', $fund))
            ->groupBy('fund')
            ->selectRaw("fund, sum(case when direction = 'in' then amount else -amount end) as total")
            ->pluck('total', 'fund')->map(fn (mixed $total): int => (int) $total)->all();

        if ($this->isPosFund($fund)) {
            $received = $this->paymentQuery(null, $asOf, $fund)->groupBy('p.method')->selectRaw('p.method as method, sum(p.amount) as total')->get();
            $refunded = $this->refundQuery(null, $asOf, $fund)->groupBy('r.method')->selectRaw('r.method as method, -sum(r.amount) as total')->get();
            foreach ($received->concat($refunded) as $row) {
                $posFund = $this->posFundOf($row->method);
                $balances[$posFund] = ($balances[$posFund] ?? 0) + (int) $row->total;
            }
        }

        if ($fund === null || $fund === self::POS_CASH_FUND) {
            foreach ($this->drawerMovements(null, $asOf) as $movement) {
                $balances[self::POS_CASH_FUND] = ($balances[self::POS_CASH_FUND] ?? 0) + ($movement->type === 'in' ? (int) $movement->amount : -(int) $movement->amount);
            }
        }

        return $balances;
    }

    public function balance(string $fund, ?Carbon $asOf = null): int
    {
        return $this->balances($asOf, $fund)[$fund] ?? 0;
    }

    /**
     * D09.04/D09.05: giao dịch thu hoặc chi đã xác nhận, lọc theo quỹ và khoảng ngày.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function movements(string $direction, Carbon $from, Carbon $to, ?string $fund = null): Collection
    {
        return $this->entries($from, $to, $fund)
            ->where('direction', $direction)
            ->reject(fn (array $row): bool => $row['is_opening'])
            ->values();
    }

    /**
     * D09.10: dòng tiền theo ngày — đầu ngày, thu, chi (không gồm chuyển nội bộ), chuyển nội bộ tách riêng, cuối ngày.
     *
     * @return array{days: list<array<string, int|string>>, totals: array<string, int>}
     */
    public function dailyFlow(Carbon $from, Carbon $to, ?string $fund = null): array
    {
        $opening = array_sum($this->balances($from->copy()->subSecond(), $fund));

        return $this->dailyFlowOf($this->flowEntries($from, $to, $fund), $from, $to, $opening);
    }

    /**
     * Dòng tiền theo ngày của các bút toán đã đọc sẵn trong kỳ.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return array{days: list<array<string, int|string>>, totals: array<string, int>}
     */
    public function dailyFlowOf(Collection $entries, Carbon $from, Carbon $to, int $opening): array
    {
        $byDay = $entries->groupBy(fn (array $row): string => substr($row['occurred_at'], 0, 10));

        $days = [];
        $totals = ['in' => 0, 'out' => 0, 'internal_in' => 0, 'internal_out' => 0, 'opening_entries' => 0];
        $running = $opening;
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $rows = $byDay->get($day->toDateString(), collect());
            $flow = $this->flowTotals($rows);
            $dayOpening = $running;
            $running += (int) $rows->sum('signed');
            $days[] = ['date' => $day->toDateString(), 'opening' => $dayOpening] + $flow + ['net' => $flow['in'] - $flow['out'], 'closing' => $running];
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $flow[$key];
            }
        }

        return ['days' => $days, 'totals' => $totals + ['opening' => $opening, 'closing' => $running, 'net' => $totals['in'] - $totals['out']]];
    }

    /**
     * D09.11: tổng hợp theo tháng, theo quỹ và theo danh mục (chuyển nội bộ tách riêng).
     *
     * @return array{months: list<array<string, int|string>>, by_fund: array<string, array{in: int, out: int}>, by_category: array<string, array{in: int, out: int}>}
     */
    public function monthlyFlow(Carbon $from, Carbon $to, ?string $fund = null): array
    {
        return $this->monthlyFlowOf($this->flowEntries($from, $to, $fund));
    }

    /**
     * Tổng hợp theo tháng, quỹ và danh mục của các bút toán đã đọc sẵn.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return array{months: list<array<string, int|string>>, by_fund: array<string, array{in: int, out: int}>, by_category: array<string, array{in: int, out: int}>}
     */
    public function monthlyFlowOf(Collection $entries): array
    {
        $months = [];
        foreach ($entries->groupBy(fn (array $row): string => substr($row['occurred_at'], 0, 7)) as $month => $rows) {
            $flow = $this->flowTotals($rows);
            $months[$month] = ['month' => $month] + $flow + ['net' => $flow['in'] - $flow['out']];
        }
        ksort($months);

        $byFund = [];
        $byCategory = [];
        foreach ($entries as $row) {
            if ($row['is_internal'] || $row['is_opening']) {
                continue;
            }
            $byFund[$row['fund']] ??= ['in' => 0, 'out' => 0];
            $byFund[$row['fund']][$row['direction']] += $row['amount'];
            $byCategory[$row['category']] ??= ['in' => 0, 'out' => 0];
            $byCategory[$row['category']][$row['direction']] += $row['amount'];
        }
        ksort($byFund);
        ksort($byCategory);

        return ['months' => array_values($months), 'by_fund' => $byFund, 'by_category' => $byCategory];
    }

    /**
     * D09.12: quỹ có số dư khả dụng thấp hơn ngưỡng đã cấu hình.
     */
    public function lowBalanceAccounts(): Collection
    {
        return $this->accounts(true)->filter(fn (object $account): bool => $account->is_low)->values();
    }

    /**
     * D09.12: gửi thông báo cảnh báo số dư thấp tới chủ quán & kế toán (mỗi quỹ tối đa một lần mỗi ngày).
     */
    public function notifyLowBalance(int $actorId): int
    {
        $sent = 0;
        foreach ($this->lowBalanceAccounts() as $account) {
            $title = 'Cảnh báo số dư thấp: '.$account->name;
            foreach ($this->financeUserIds() as $userId) {
                $exists = DB::table('system_notifications')->where('user_id', $userId)->where('title', $title)
                    ->whereDate('created_at', now()->toDateString())->exists();
                if ($exists) {
                    continue;
                }
                DB::table('system_notifications')->insert([
                    'user_id' => $userId,
                    'title' => mb_substr($title, 0, 160),
                    'message' => mb_substr('Số dư '.number_format((int) $account->balance, 0, ',', '.').' ₫ thấp hơn ngưỡng '
                        .number_format((int) $account->low_balance_threshold, 0, ',', '.').' ₫.', 0, 500),
                    'level' => 'warning',
                    'event' => 'finance.alert',
                    'link' => '/mgmt/d09',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $sent++;
            }
        }
        if ($sent > 0) {
            AuditService::record('d09.low_balance.notified', 'finance_account', 0, ['notifications' => $sent], actorId: $actorId);
        }

        return $sent;
    }

    /**
     * @return list<int>
     */
    public function financeUserIds(): array
    {
        return DB::table('users')->where('active', true)->get(['id', 'role'])
            ->filter(fn (object $user): bool => RbacService::allowed('finance.manage', $user))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * D09.13: xuất sổ quỹ CSV với số dư chạy và nguồn tham chiếu.
     *
     * @return list<list<string|int>>
     */
    public function exportRows(Carbon $from, Carbon $to, ?string $fund = null): array
    {
        $running = (int) $this->entries(null, $from->copy()->subSecond(), $fund)->sum('signed');
        $rows = [[
            'Thời điểm', 'Mã quỹ', 'Loại', 'Chuyển nội bộ', 'Danh mục', 'Diễn giải', 'Nguồn', 'Tham chiếu', 'Tiền vào', 'Tiền ra', 'Số dư chạy',
        ]];
        $rows[] = ['', $fund ?? 'Tất cả', 'Số dư đầu kỳ báo cáo', '', '', '', '', '', '', '', $running];
        foreach ($this->entries($from, $to, $fund) as $row) {
            $running += $row['signed'];
            $rows[] = [
                $row['occurred_at'],
                $row['fund'],
                $row['direction'] === 'in' ? 'Thu' : 'Chi',
                $row['is_internal'] ? 'Có' : 'Không',
                $this->categoryLabel($row['category']),
                $this->csvSafe($row['description']),
                self::SOURCE_LABELS[$row['source']] ?? $row['source'],
                $this->csvSafe($row['reference']),
                $row['direction'] === 'in' ? $row['amount'] : 0,
                $row['direction'] === 'out' ? $row['amount'] : 0,
                $running,
            ];
        }

        return $rows;
    }

    public function categoryLabel(string $code): string
    {
        return self::CATEGORY_LABELS[$code] ?? self::CATEGORY_LABELS[strtolower($code)] ?? $code;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{in: int, out: int, internal_in: int, internal_out: int, opening_entries: int}
     */
    private function flowTotals(Collection $rows): array
    {
        $flow = ['in' => 0, 'out' => 0, 'internal_in' => 0, 'internal_out' => 0, 'opening_entries' => 0];
        foreach ($rows as $row) {
            if ($row['is_opening']) {
                $flow['opening_entries'] += $row['signed'];
            } elseif ($row['is_internal']) {
                $flow['internal_'.$row['direction']] += $row['amount'];
            } else {
                $flow[$row['direction']] += $row['amount'];
            }
        }

        return $flow;
    }

    private function isPosFund(?string $fund): bool
    {
        return in_array($fund, [null, self::POS_CASH_FUND, self::POS_NONCASH_FUND], true);
    }

    /**
     * Tiền mặt vào quỹ két, hình thức trả khác vào quỹ ngân hàng.
     */
    private function posFundOf(?string $method): string
    {
        return $method === 'cash' ? self::POS_CASH_FUND : self::POS_NONCASH_FUND;
    }

    /**
     * Khoản khách đã trả, bỏ đơn demo.
     */
    private function paymentQuery(?Carbon $from, ?Carbon $to, ?string $fund): Builder
    {
        return $this->posQuery('payments', 'p', $from, $to, $fund)->where('p.status', 'succeeded');
    }

    /**
     * Khoản đã hoàn cho khách, bỏ đơn demo.
     */
    private function refundQuery(?Carbon $from, ?Carbon $to, ?string $fund): Builder
    {
        return $this->posQuery('refunds', 'r', $from, $to, $fund)
            ->where(fn (Builder $query) => $query->where('r.status', 'succeeded')->orWhereNull('r.status'));
    }

    private function posQuery(string $table, string $alias, ?Carbon $from, ?Carbon $to, ?string $fund): Builder
    {
        return DB::table("{$table} as {$alias}")
            ->leftJoin('orders as o', 'o.id', '=', "{$alias}.order_id")
            ->where(fn (Builder $query) => $query->whereNull('o.id')->orWhere('o.is_demo', false))
            ->when($fund === self::POS_CASH_FUND, fn (Builder $query) => $query->where("{$alias}.method", 'cash'))
            ->when($fund === self::POS_NONCASH_FUND, fn (Builder $query) => $query->where("{$alias}.method", '!=', 'cash'))
            ->when($from, fn (Builder $query) => $query->where("{$alias}.created_at", '>=', $from->format('Y-m-d H:i:s')))
            ->when($to, fn (Builder $query) => $query->where("{$alias}.created_at", '<=', $to->format('Y-m-d H:i:s')));
    }

    /**
     * Thu chi khác tại két, đã gắn danh mục. Bỏ bàn giao nội bộ và khoản đã ghi sổ theo phiếu tiền mặt hoặc lệnh chuyển quỹ.
     *
     * @return Collection<int, object>
     */
    private function drawerMovements(?Carbon $from, ?Carbon $to): Collection
    {
        $postedCashVoucherCodes = DB::table('finance_vouchers')
            ->where('status', 'posted')->where('fund', self::POS_CASH_FUND)->whereNotNull('voucher_code')
            ->pluck('voucher_code')->map(fn ($code) => (string) $code)
            ->merge(DB::table('fund_transfers')->pluck('id')->map(fn ($id): string => FundTransferService::code((int) $id)))->flip();

        return DB::table('cash_movements')
            ->when($from, fn (Builder $query) => $query->where('created_at', '>=', $from->format('Y-m-d H:i:s')))
            ->when($to, fn (Builder $query) => $query->where('created_at', '<=', $to->format('Y-m-d H:i:s')))
            ->get(['id', 'type', 'amount', 'reason', 'created_at'])
            ->each(function (object $movement): void {
                $movement->category = $this->drawerCategory($movement);
            })
            ->reject(fn (object $movement): bool => $movement->category === null
                || (preg_match('/\(CT: ([^)]+)\)\s*$/u', (string) $movement->reason, $match) === 1 && $postedCashVoucherCodes->has(trim($match[1]))))
            ->values();
    }

    private function drawerCategory(object $movement): ?string
    {
        $reason = (string) $movement->reason;
        if (str_starts_with($reason, CashShiftService::PREFIX_HANDOVER_IN) || str_starts_with($reason, CashShiftService::PREFIX_HANDOVER_OUT)) {
            return null;
        }
        if (str_starts_with($reason, 'Thu cọc') || str_contains($reason, 'cọc đặt bàn')) {
            return 'booking_deposit';
        }
        if (str_starts_with($reason, 'NCC ')) {
            return 'supplier_payment';
        }

        return $movement->type === 'in' ? 'drawer_other_in' : 'drawer_expense';
    }

    /**
     * @return array{key: string, occurred_at: string, fund: string, direction: string, amount: int, signed: int, category: string, description: string, source: string, reference: string, is_internal: bool, is_opening: bool}
     */
    private function entry(string $key, string $occurredAt, string $fund, string $direction, int $amount, string $category, string $description, string $source, string $reference): array
    {
        return [
            'key' => $key,
            'occurred_at' => Carbon::parse($occurredAt)->format('Y-m-d H:i:s'),
            'fund' => $fund,
            'direction' => $direction,
            'amount' => $amount,
            'signed' => $direction === 'in' ? $amount : -$amount,
            'category' => $category,
            'description' => $description,
            'source' => $source,
            'reference' => $reference,
            'is_internal' => $category === self::CATEGORY_INTERNAL,
            'is_opening' => $category === self::CATEGORY_OPENING,
        ];
    }

    private function csvSafe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
