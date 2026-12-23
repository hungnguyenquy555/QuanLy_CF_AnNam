<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService;
use App\Domains\Management\Services\D09_Cashbook\CashReconciliationService;
use App\Domains\Management\Services\D09_Cashbook\FundTransferService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D09 — Quản lý sổ quỹ và dòng tiền (D09.01..D09.13).
 *
 * Quyền: `finance.manage` (chủ quán, kế toán) toàn quyền; thu ngân (`shifts.own`) chỉ được kiểm đếm quỹ tiền mặt
 * dạng "đếm mù" (không thấy số dư sổ); vai trò khác nhận 403.
 */
class D09_CashbookController extends DomainController
{
    private const KEY_MESSAGES = [
        'request_key.required' => 'Thiếu khóa chống trùng lặp (request_key).',
        'request_key.max' => 'Khóa chống trùng lặp tối đa 100 ký tự.',
    ];

    public function __construct(
        private readonly CashbookLedgerService $ledger,
        private readonly FundTransferService $transfers,
        private readonly CashReconciliationService $reconciliation,
    ) {}

    /**
     * D09.01, D09.02, D09.03, D09.12: danh sách quỹ, số dư sổ, đầu kỳ chờ duyệt và cảnh báo số dư thấp.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireFinance();
        $balances = $this->ledger->balances();
        $accounts = $this->ledger->accounts(false, $balances);
        $declared = $accounts->pluck('code')->all();
        $undeclared = collect($balances)->reject(fn (int $balance, string $fund): bool => in_array($fund, $declared, true))->all();
        $data = [
            'accounts' => $accounts,
            'undeclared' => $undeclared,
            'total' => array_sum($balances),
            'lowBalance' => $accounts->where('active', true)->where('is_low', true)->values(),
            'users' => DB::table('users')->where('active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'actorId' => (int) Auth::id(),
            'isOwner' => RbacService::hasAnyRole(['owner']),
        ];

        if ($request->expectsJson()) {
            return response()->json(['accounts' => $accounts->values(), 'undeclared' => $undeclared, 'total' => $data['total'], 'low_balance' => $data['lowBalance']->pluck('code')]);
        }

        return view('admin.d09.index', $data);
    }

    /**
     * D09.01/D09.02: tạo quỹ tiền mặt hoặc tài khoản ngân hàng.
     */
    public function storeAccount(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $request->merge(['code' => strtolower(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z0-9_-]{2,20}$/'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(array_keys(CashbookLedgerService::KINDS))],
            'bank_name' => ['nullable', 'required_if:kind,bank', 'string', 'max:80'],
            'account_number' => ['nullable', 'string', 'regex:/^[0-9 .-]{4,40}$/'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'custodian_id' => ['nullable', 'integer', 'exists:users,id'],
            'low_balance_threshold' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + [
            'code.required' => 'Vui lòng nhập mã quỹ.',
            'code.regex' => 'Mã quỹ gồm 2–20 ký tự chữ thường, số, gạch ngang hoặc gạch dưới.',
            'name.required' => 'Vui lòng nhập tên quỹ.',
            'kind.in' => 'Loại quỹ phải là tiền mặt hoặc ngân hàng.',
            'kind.required' => 'Vui lòng chọn loại quỹ.',
            'bank_name.required_if' => 'Tài khoản ngân hàng cần tên ngân hàng.',
            'account_number.regex' => 'Số tài khoản chỉ gồm chữ số (4–40 ký tự).',
            'custodian_id.exists' => 'Người phụ trách không tồn tại.',
            'low_balance_threshold.integer' => 'Ngưỡng cảnh báo phải là số nguyên VND.',
            'low_balance_threshold.min' => 'Ngưỡng cảnh báo không được âm.',
        ]);
        if (filled($data['branch_id'] ?? null)) {
            $this->requireBranch((int) $data['branch_id']);
        }
        $key = $data['request_key'];
        unset($data['request_key']);
        $result = $this->ledger->createAccount($data, (int) $actor->id, $key);

        return $this->done($request, $result, 'Đã tạo quỹ '.$data['name'].'.', 201);
    }

    public function updateAccount(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'account_number' => ['nullable', 'string', 'regex:/^[0-9 .-]{4,40}$/'],
            'custodian_id' => ['nullable', 'integer', 'exists:users,id'],
            'low_balance_threshold' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Vui lòng nhập tên quỹ.',
            'account_number.regex' => 'Số tài khoản chỉ gồm chữ số (4–40 ký tự).',
            'custodian_id.exists' => 'Người phụ trách không tồn tại.',
            'low_balance_threshold.integer' => 'Ngưỡng cảnh báo phải là số nguyên VND.',
            'low_balance_threshold.min' => 'Ngưỡng cảnh báo không được âm.',
        ]);
        $account = $this->ledger->findAccount($id);
        if ($account->branch_id) {
            $this->requireBranch((int) $account->branch_id);
        }
        $data['active'] = $request->has('active') ? $request->boolean('active') : (bool) $account->active;
        $this->ledger->updateAccount($id, $data, (int) $actor->id);

        return $this->done($request, ['account_id' => $id], 'Đã cập nhật quỹ.');
    }

    public function defaultAccounts(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate(['request_key' => ['required', 'string', 'max:100']], self::KEY_MESSAGES);
        $result = $this->ledger->ensureDefaultAccounts((int) $actor->id, $data['request_key']);

        return $this->done($request, $result, 'Đã khởi tạo quỹ mặc định.', 201);
    }

    /**
     * D09.03: đề nghị số dư đầu kỳ.
     */
    public function requestOpening(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
            'note' => ['nullable', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + [
            'amount.required' => 'Vui lòng nhập số dư đầu kỳ.',
            'amount.integer' => 'Số dư đầu kỳ phải là số nguyên VND.',
            'amount.min' => 'Số dư đầu kỳ không được âm.',
            'occurred_at.required' => 'Vui lòng nhập thời điểm số dư đầu kỳ.',
            'occurred_at.date' => 'Thời điểm số dư đầu kỳ không hợp lệ.',
            'occurred_at.before_or_equal' => 'Thời điểm số dư đầu kỳ không được ở tương lai.',
        ]);
        $key = $data['request_key'];
        unset($data['request_key']);
        $result = $this->transfers->requestOpening($id, $data, (int) $actor->id, $key);

        return $this->done($request, $result, 'Đã gửi đề nghị số dư đầu kỳ, chờ duyệt.', 201);
    }

    public function decideOpening(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + ['decision.in' => 'Quyết định phải là duyệt hoặc từ chối.', 'decision.required' => 'Vui lòng chọn duyệt hoặc từ chối.']);
        $result = $this->transfers->decideOpening($id, $data['decision'] === 'approve', $data['note'] ?? null, (int) $actor->id, RbacService::hasAnyRole(['owner']), $data['request_key']);

        return $this->done($request, $result, $data['decision'] === 'approve' ? 'Đã duyệt và ghi sổ số dư đầu kỳ.' : 'Đã từ chối đề nghị số dư đầu kỳ.');
    }

    /**
     * D09.04 (tiền vào) và D09.05 (tiền ra / hoàn).
     */
    public function entries(Request $request): View|JsonResponse
    {
        $this->requireFinance();
        [$from, $to, $fund] = $this->period($request);
        $direction = $request->validate(['direction' => ['nullable', Rule::in(['in', 'out'])]], ['direction.in' => 'Chiều giao dịch không hợp lệ.'])['direction'] ?? 'in';
        $rows = $this->ledger->movements($direction, $from, $to, $fund);

        if ($request->expectsJson()) {
            return response()->json(['direction' => $direction, 'total' => (int) $rows->where('is_internal', false)->sum('amount'), 'internal_total' => (int) $rows->where('is_internal', true)->sum('amount'), 'data' => $rows]);
        }

        return view('admin.d09.entries', $this->filterData($from, $to, $fund) + ['rows' => $rows, 'direction' => $direction, 'ledger' => $this->ledger]);
    }

    /**
     * D09.06: danh sách và tạo lệnh chuyển quỹ.
     */
    public function transfersIndex(Request $request): View|JsonResponse
    {
        $this->requireFinance();
        $rows = $this->transfers->transfers();
        if ($request->expectsJson()) {
            return response()->json(['data' => $rows]);
        }

        return view('admin.d09.transfers', ['rows' => $rows, 'accounts' => $this->ledger->accounts(true), 'accountNames' => DB::table('finance_accounts')->pluck('name', 'code')->all()]);
    }

    public function storeTransfer(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'from_account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'to_account_id' => ['required', 'integer', 'exists:finance_accounts,id', 'different:from_account_id'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'fee' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'fee_side' => ['nullable', Rule::in(['from', 'to'])],
            'occurred_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + [
            'from_account_id.required' => 'Vui lòng chọn quỹ nguồn.',
            'to_account_id.required' => 'Vui lòng chọn quỹ đích.',
            'to_account_id.different' => 'Quỹ nguồn và quỹ đích phải khác nhau.',
            'amount.required' => 'Vui lòng nhập số tiền chuyển.',
            'amount.integer' => 'Số tiền phải là số nguyên VND.',
            'amount.min' => 'Số tiền chuyển phải lớn hơn 0.',
            'fee.integer' => 'Phí chuyển phải là số nguyên VND.',
            'fee.min' => 'Phí chuyển không được âm.',
        ]);
        $key = $data['request_key'];
        unset($data['request_key']);
        $result = $this->transfers->transfer($data, (int) $actor->id, $key);

        return $this->done($request, $result, 'Đã ghi lệnh chuyển quỹ.', 201);
    }

    public function reverseTransfer(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:200'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + ['reason.required' => 'Vui lòng nhập lý do đảo lệnh chuyển.', 'reason.min' => 'Lý do đảo tối thiểu 3 ký tự.']);
        $result = $this->transfers->reverse($id, $data['reason'], (int) $actor->id, $data['request_key']);

        return $this->done($request, $result, 'Đã đảo lệnh chuyển quỹ bằng bút toán ngược.', 201);
    }

    /**
     * D09.07: kiểm đếm quỹ tiền mặt. Thu ngân chỉ đếm mù, không thấy số dư sổ.
     */
    public function cashCount(Request $request): View
    {
        $actor = $this->requireCashCounter();
        $canManage = $this->ledger->canManage($actor);
        $accounts = $canManage
            ? $this->ledger->accounts(true)->where('kind', 'cash')->values()
            : DB::table('finance_accounts')->where('active', true)->where('kind', 'cash')->orderBy('name')->get(['id', 'code', 'name']);
        $cases = $canManage ? $this->reconciliation->cases()->filter(fn (object $c): bool => ($c->data['type'] ?? '') === 'cash')->take(20)->values() : collect();

        return view('admin.d09.cash_count', ['accounts' => $accounts, 'cases' => $cases, 'canManage' => $canManage]);
    }

    public function storeCashCount(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireCashCounter();
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'counted' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'note' => ['nullable', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + [
            'account_id.required' => 'Vui lòng chọn quỹ tiền mặt.',
            'counted.required' => 'Vui lòng nhập số tiền thực đếm.',
            'counted.integer' => 'Tiền thực đếm phải là số nguyên VND.',
            'counted.min' => 'Tiền thực đếm không được âm.',
        ]);
        $result = $this->reconciliation->countCash((int) $data['account_id'], ['counted' => (int) $data['counted'], 'note' => $data['note'] ?? null], (int) $actor->id, $data['request_key']);
        if (! $this->ledger->canManage($actor)) {
            $result = ['case_id' => $result['case_id'], 'counted' => $result['counted'], '_replayed' => $result['_replayed'] ?? false];
        }
        $message = isset($result['difference'])
            ? ($result['difference'] === 0 ? 'Kiểm đếm khớp sổ quỹ.' : 'Đã ghi nhận chênh lệch '.number_format($result['difference'], 0, ',', '.').' ₫ và tạo yêu cầu xử lý.')
            : 'Đã ghi nhận kết quả kiểm đếm.';

        return $this->done($request, $result, $message, 201);
    }

    /**
     * D09.08: đối soát chuyển khoản với sao kê.
     */
    public function bankReconcile(Request $request): View
    {
        $this->requireFinance();
        $cases = $this->reconciliation->cases()->filter(fn (object $c): bool => ($c->data['type'] ?? '') === 'bank')->take(20)->values();

        return view('admin.d09.bank_reconcile', ['accounts' => $this->ledger->accounts(true)->where('kind', 'bank')->values(), 'cases' => $cases, 'result' => session('d09_bank_result')]);
    }

    public function storeBankReconcile(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'statement' => ['nullable', 'required_without:statement_file', 'string', 'max:200000'],
            'statement_file' => ['nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + [
            'account_id.required' => 'Vui lòng chọn tài khoản ngân hàng.',
            'from_date.required' => 'Vui lòng nhập ngày bắt đầu.',
            'to_date.required' => 'Vui lòng nhập ngày kết thúc.',
            'to_date.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
            'statement.required_without' => 'Vui lòng dán sao kê hoặc tải tệp CSV.',
            'statement_file.mimes' => 'Tệp sao kê phải là CSV hoặc TXT.',
        ]);
        $text = $request->hasFile('statement_file') ? (string) file_get_contents((string) $request->file('statement_file')->getRealPath()) : (string) $data['statement'];
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $lines = $this->reconciliation->parseStatement($text);
        $result = $this->reconciliation->reconcileBank((int) $data['account_id'], Carbon::parse($data['from_date']), Carbon::parse($data['to_date']), $lines, (int) $actor->id, $data['request_key']);

        if ($request->expectsJson()) {
            return response()->json(['data' => $result], ($result['_replayed'] ?? false) ? 200 : 201);
        }

        return redirect()->route('d09.bank.index')->with('d09_bank_result', $result)
            ->with('success', $result['status'] === 'matched' ? 'Sao kê khớp hoàn toàn với sổ quỹ.' : 'Đã đối soát, còn giao dịch chưa khớp cần xử lý.');
    }

    /**
     * D09.09: hồ sơ chênh lệch và xử lý.
     */
    public function discrepancies(Request $request): View|JsonResponse
    {
        $this->requireFinance();
        $status = $request->validate(['status' => ['nullable', Rule::in(['open', 'resolved', 'matched'])]])['status'] ?? 'open';
        $cases = $this->reconciliation->cases($status);
        if ($request->expectsJson()) {
            return response()->json(['status' => $status, 'data' => $cases->map(fn (object $c): array => ['id' => $c->id, 'status' => $c->status] + $c->data)->values()]);
        }

        return view('admin.d09.discrepancies', ['cases' => $cases, 'status' => $status, 'actorId' => (int) Auth::id(), 'isOwner' => RbacService::hasAnyRole(['owner'])]);
    }

    public function resolveDiscrepancy(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $data = $request->validate([
            'resolution' => ['required', Rule::in(['explained', 'adjust'])],
            'note' => ['required', 'string', 'min:3', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::KEY_MESSAGES + [
            'resolution.required' => 'Vui lòng chọn cách xử lý.',
            'resolution.in' => 'Cách xử lý không hợp lệ.',
            'note.required' => 'Vui lòng nhập nội dung giải trình.',
            'note.min' => 'Nội dung giải trình tối thiểu 3 ký tự.',
        ]);
        $result = $this->reconciliation->resolve($id, $data['resolution'], $data['note'], (int) $actor->id, RbacService::hasAnyRole(['owner']), $data['request_key']);

        return $this->done($request, $result, $data['resolution'] === 'adjust' ? 'Đã ghi bút toán điều chỉnh và đóng hồ sơ.' : 'Đã ghi giải trình và đóng hồ sơ.');
    }

    /**
     * D09.10: dòng tiền theo ngày.
     */
    public function dailyFlow(Request $request): View|JsonResponse
    {
        $this->requireFinance();
        [$from, $to, $fund] = $this->period($request);
        $flow = $this->ledger->dailyFlow($from, $to, $fund);
        if ($request->expectsJson()) {
            return response()->json($flow);
        }

        return view('admin.d09.flow', $this->filterData($from, $to, $fund) + ['mode' => 'daily', 'flow' => $flow, 'ledger' => $this->ledger]);
    }

    /**
     * D09.11: dòng tiền theo tháng, quỹ, danh mục.
     */
    public function monthlyFlow(Request $request): View|JsonResponse
    {
        $this->requireFinance();
        if (! $request->filled('from_date')) {
            $request->merge(['from_date' => now()->startOfYear()->toDateString()]);
        }
        [$from, $to, $fund] = $this->period($request);
        $flow = $this->ledger->monthlyFlow($from, $to, $fund);
        if ($request->expectsJson()) {
            return response()->json($flow);
        }

        return view('admin.d09.flow', $this->filterData($from, $to, $fund) + ['mode' => 'monthly', 'flow' => $flow, 'ledger' => $this->ledger]);
    }

    /**
     * D09.12: gửi thông báo số dư thấp.
     */
    public function notifyLowBalance(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireFinance();
        $sent = $this->ledger->notifyLowBalance((int) $actor->id);

        return $this->done($request, ['notifications' => $sent, 'low_accounts' => $this->ledger->lowBalanceAccounts()->pluck('code')], $sent > 0 ? 'Đã gửi '.$sent.' thông báo số dư thấp.' : 'Không có cảnh báo mới cần gửi.');
    }

    /**
     * D09.13: xuất sổ quỹ CSV (UTF-8 BOM) với số dư chạy và nguồn tham chiếu.
     */
    public function export(Request $request): StreamedResponse
    {
        $actor = $this->requireFinance();
        [$from, $to, $fund] = $this->period($request);
        $rows = $this->ledger->exportRows($from, $to, $fund);
        $this->auditAction('d09.cashbook.exported', 'finance_account', 0, ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'fund' => $fund, 'rows' => count($rows) - 2]);
        $filename = 'so-quy-'.($fund ?? 'tat-ca').'-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string|null}
     */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'fund' => ['nullable', 'string', 'max:20'],
        ], [
            'from_date.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
            'to_date.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
            'to_date.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        ]);
        $from = Carbon::parse($data['from_date'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $to = Carbon::parse($data['to_date'] ?? now()->toDateString())->endOfDay();
        abort_if($from->diffInDays($to) > 400, 422, 'Khoảng thời gian tối đa 400 ngày.');

        return [$from, $to, filled($data['fund'] ?? null) ? (string) $data['fund'] : null];
    }

    /**
     * @return array<string, mixed>
     */
    private function filterData(Carbon $from, Carbon $to, ?string $fund): array
    {
        $funds = DB::table('finance_accounts')->orderBy('name')->pluck('name', 'code')->all();
        $funds += [CashbookLedgerService::POS_CASH_FUND => 'Tiền mặt', CashbookLedgerService::POS_NONCASH_FUND => 'Ngân hàng'];

        return ['fromDate' => $from->toDateString(), 'toDate' => $to->toDateString(), 'fund' => $fund, 'funds' => $funds];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function done(Request $request, array $result, string $message, int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], ($result['_replayed'] ?? false) ? 200 : $status);
        }

        return back()->with('success', $message);
    }

    private function requireFinance(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless($user && $this->ledger->canManage($user), 403, 'Sổ quỹ chỉ dành cho Chủ quán hoặc Kế toán (finance.manage).');

        return $user;
    }

    private function requireCashCounter(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless($user && $this->ledger->canCountCash($user), 403, 'Tài khoản không có quyền kiểm đếm quỹ tiền mặt.');

        return $user;
    }
}
