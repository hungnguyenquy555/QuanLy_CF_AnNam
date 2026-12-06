<?php

namespace App\Domains\Management\Services\D09_Cashbook;

use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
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
     */
    public function accounts(bool $activeOnly = false): Collection
    {
        $balances = $this->balances();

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
        $fromDate = $from?->toDateString();
        $toDate = $to?->toDateString();
        $rows = collect();

        $book = DB::table('finance_cash_book')
            ->when($fromDate, fn ($q) => $q->whereDate('occurred_at', '>=', $fromDate))
            ->when($toDate, fn ($q) => $q->whereDate('occurred_at', '<=', $toDate))
            ->when($fund, fn ($q) => $q->where('fund', $fund))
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

        $wantsCash = $fund === null || $fund === self::POS_CASH_FUND;
        $wantsBank = $fund === null || $fund === self::POS_NONCASH_FUND;

        if ($wantsCash || $wantsBank) {
            $payments = DB::table('payments as p')
                ->leftJoin('orders as o', 'o.id', '=', 'p.order_id')
                ->where('p.status', 'succeeded')
                ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.is_demo', false))
                ->when(! $wantsBank, fn ($q) => $q->where('p.method', 'cash'))
                ->when(! $wantsCash, fn ($q) => $q->where('p.method', '!=', 'cash'))
                ->when($fromDate, fn ($q) => $q->whereDate('p.created_at', '>=', $fromDate))
                ->when($toDate, fn ($q) => $q->whereDate('p.created_at', '<=', $toDate))
                ->get(['p.id', 'p.order_id', 'p.method', 'p.amount', 'p.created_at', 'p.bank_transaction_id', 'p.reference']);
            foreach ($payments as $payment) {
                $rows->push($this->entry(
                    'payment:'.$payment->id,
                    (string) $payment->created_at,
                    $payment->method === 'cash' ? self::POS_CASH_FUND : self::POS_NONCASH_FUND,
                    'in',
                    (int) $payment->amount,
                    'sales',
                    'Thu tiền đơn #'.$payment->order_id.' ('.$payment->method.')',
                    'pos_payment',
                    (string) ($payment->bank_transaction_id ?: $payment->reference ?: 'payment:'.$payment->id)
                ));
            }

            $refunds = DB::table('refunds as r')
                ->leftJoin('orders as o', 'o.id', '=', 'r.order_id')
                ->where(fn ($q) => $q->where('r.status', 'succeeded')->orWhereNull('r.status'))
                ->where(fn ($q) => $q->whereNull('o.id')->orWhere('o.is_demo', false))
                ->when(! $wantsBank, fn ($q) => $q->where('r.method', 'cash'))
                ->when(! $wantsCash, fn ($q) => $q->where('r.method', '!=', 'cash'))
                ->when($fromDate, fn ($q) => $q->whereDate('r.created_at', '>=', $fromDate))
                ->when($toDate, fn ($q) => $q->whereDate('r.created_at', '<=', $toDate))
                ->get(['r.id', 'r.order_id', 'r.method', 'r.amount', 'r.created_at', 'r.reason']);
            foreach ($refunds as $refund) {
                $rows->push($this->entry(
                    'refund:'.$refund->id,
                    (string) $refund->created_at,
                    $refund->method === 'cash' ? self::POS_CASH_FUND : self::POS_NONCASH_FUND,
                    'out',
                    (int) $refund->amount,
                    'refund',
                    'Hoàn tiền đơn #'.$refund->order_id.': '.$refund->reason,
                    'pos_refund',
                    'refund:'.$refund->id
                ));
            }
        }

        if ($wantsCash) {
            $postedCashVoucherCodes = DB::table('finance_vouchers')
                ->where('status', 'posted')->where('fund', self::POS_CASH_FUND)->whereNotNull('voucher_code')
                ->pluck('voucher_code')->map(fn ($code) => (string) $code)->flip();
            $movements = DB::table('cash_movements')
                ->when($fromDate, fn ($q) => $q->whereDate('created_at', '>=', $fromDate))
                ->when($toDate, fn ($q) => $q->whereDate('created_at', '<=', $toDate))
                ->get(['id', 'type', 'amount', 'reason', 'created_at']);
            foreach ($movements as $movement) {
                $category = $this->drawerCategory($movement);
                if ($category === null) {
                    continue;
                }
                if (preg_match('/\(CT: ([^)]+)\)\s*$/u', (string) $movement->reason, $match) === 1 && $postedCashVoucherCodes->has(trim($match[1]))) {
                    continue;
                }
                $rows->push($this->entry(
                    'cash_movement:'.$movement->id,
                    (string) $movement->created_at,
                    self::POS_CASH_FUND,
                    (string) $movement->type,
                    (int) $movement->amount,
                    $category,
                    (string) $movement->reason,
                    'cash_drawer',
                    'cash_movement:'.$movement->id
                ));
            }
        }

        return $rows
            ->filter(fn (array $row): bool => ($from === null || $row['occurred_at'] >= $from->format('Y-m-d H:i:s'))
                && ($to === null || $row['occurred_at'] <= $to->format('Y-m-d H:i:s')))
            ->sortBy(fn (array $row): string => $row['occurred_at'].'|'.$row['key'])
            ->values();
    }

    /**
     * Số dư sổ theo quỹ (mã quỹ => số dư VND), tùy chọn tại một thời điểm.
     *
     * @return array<string, int>
     */
    public function balances(?Carbon $asOf = null): array
    {
        $balances = [];
        foreach ($this->entries(null, $asOf) as $row) {
            $balances[$row['fund']] = ($balances[$row['fund']] ?? 0) + $row['signed'];
        }

        return $balances;
    }

    public function balance(string $fund, ?Carbon $asOf = null): int
    {
        return (int) $this->entries(null, $asOf, $fund)->sum('signed');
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
        $opening = (int) $this->entries(null, $from->copy()->subSecond(), $fund)->sum('signed');
        $byDay = $this->entries($from, $to, $fund)->groupBy(fn (array $row): string => substr($row['occurred_at'], 0, 10));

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
        $entries = $this->entries($from, $to, $fund);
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
