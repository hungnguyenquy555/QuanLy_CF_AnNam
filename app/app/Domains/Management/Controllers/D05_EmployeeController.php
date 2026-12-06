<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D05_Employee\EmployeeAccountService;
use App\Domains\Management\Services\D05_Employee\EmployeePerformanceService;
use App\Domains\Management\Services\D05_Employee\EmployeeProfileService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D05 — Quản lý nhân viên (D05.01..D05.20).
 */
class D05_EmployeeController extends DomainController
{
    public function __construct(
        private readonly EmployeeProfileService $profiles,
        private readonly EmployeeAccountService $accounts,
        private readonly EmployeePerformanceService $performance,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeD05();

        $filters = [
            'q' => $request->query('q'),
            'status' => $request->query('status'),
            'department' => $request->query('department'),
            'employment_type' => $request->query('employment_type'),
            'branch_id' => $request->query('branch_id'),
            'role' => $request->query('role'),
        ];

        $actor = Auth::guard('web')->user();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);
        if (! $isOwner) {
            if (! empty($actor?->branch_id)) {
                $filters['branch_id'] = (int) $actor->branch_id;
            } elseif (! empty($filters['branch_id'])) {
                $this->requireBranch((int) $filters['branch_id']);
            }
        }

        $employees = $this->profiles->listEmployees($filters);
        $summary = $this->profiles->summaryCounts(! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);
        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $roles = DB::table('roles')->where('active', true)->orderBy('id')->get();

        return view('admin.d05.index', [
            'employees' => $employees,
            'summary' => $summary,
            'filters' => $filters,
            'branches' => $branches,
            'roles' => $roles,
            'statuses' => EmployeeProfileService::STATUSES,
            'employmentTypes' => EmployeeProfileService::EMPLOYMENT_TYPES,
            'departments' => EmployeeProfileService::DEPARTMENTS,
            'defaultBranchId' => $this->defaultBranchId(),
            'isOwner' => $isOwner,
            'canManageSensitive' => $this->canManageSensitive($actor),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]{3,30}$/'],
            'full_name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:160'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'hire_date' => ['nullable', 'date'],
            'position' => ['nullable', 'string', 'max:80'],
            'department' => ['nullable', 'string', 'max:60'],
            'employment_type' => ['required', Rule::in(array_keys(EmployeeProfileService::EMPLOYMENT_TYPES))],
            'hourly_rate' => ['nullable', 'integer', 'min:0'],
            'shift_rate' => ['nullable', 'integer', 'min:0'],
            'monthly_salary' => ['nullable', 'integer', 'min:0'],
            'contract_note' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(['active', 'probation', 'suspended'])],
        ], [
            'code.regex' => 'Mã nhân viên chỉ gồm chữ cái, số, dấu gạch ngang hoặc gạch dưới (3–30 ký tự).',
            'full_name.required' => 'Vui lòng nhập họ và tên nhân viên.',
        ]);

        $actor = Auth::guard('web')->user();
        $idempotencyKey = $this->resolveIdempotencyKey($request);
        $employeeId = $this->profiles->createEmployee(
            $data,
            $idempotencyKey,
            (int) Auth::guard('web')->id(),
            $this->canManageSensitive($actor)
        );

        return redirect()
            ->route('d05.employees.show', $employeeId)
            ->with('success', 'Đã tạo hồ sơ nhân viên thành công.');
    }

    public function show(Request $request, int $id): View
    {
        $this->authorizeD05();

        $employee = $this->profiles->findEmployeeOrFail($id);
        if ($employee->branch_id !== null) {
            $this->requireBranch((int) $employee->branch_id);
        }

        $actor = Auth::guard('web')->user();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);
        $canViewSensitive = $this->canAccessCompensation($employee, $actor);

        if (! $canViewSensitive) {
            $employee->hourly_rate = null;
            $employee->shift_rate = null;
            $employee->monthly_salary = null;
            $employee->contract_note = null;
        }

        $assignedRoles = $this->profiles->assignedRolesForUser($employee->user_id ? (int) $employee->user_id : null);
        $contracts = $canViewSensitive ? $this->profiles->listContractDocuments($id) : collect();

        $auditLogs = $this->performance->auditHistory($id, $employee->user_id ? (int) $employee->user_id : null, [
            'action' => $request->query('audit_action'),
            'from_date' => $request->query('audit_from'),
            'to_date' => $request->query('audit_to'),
        ]);

        $salesStats = $this->performance->salesPerformance($employee->user_id ? (int) $employee->user_id : null);
        $baristaStats = $this->performance->baristaPerformance($employee->user_id ? (int) $employee->user_id : null);

        $branches = DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get();
        $roles = DB::table('roles')->where('active', true)->orderBy('id')->get();

        return view('admin.d05.show', [
            'employee' => $employee,
            'assignedRoles' => $assignedRoles,
            'contracts' => $contracts,
            'auditLogs' => $auditLogs,
            'salesStats' => $salesStats,
            'baristaStats' => $baristaStats,
            'branches' => $branches,
            'roles' => $roles,
            'statuses' => EmployeeProfileService::STATUSES,
            'employmentTypes' => EmployeeProfileService::EMPLOYMENT_TYPES,
            'departments' => EmployeeProfileService::DEPARTMENTS,
            'contractDocKinds' => EmployeeProfileService::CONTRACT_DOC_KINDS,
            'isOwner' => $isOwner,
            'canViewSensitive' => $canViewSensitive,
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $employee = $this->profiles->findEmployeeOrFail($id);
        $actor = Auth::guard('web')->user();
        $canManageComp = $this->canAccessCompensation($employee, $actor);

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]{3,30}$/'],
            'full_name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:160'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'hire_date' => ['nullable', 'date'],
            'position' => ['nullable', 'string', 'max:80'],
            'department' => ['nullable', 'string', 'max:60'],
            'employment_type' => ['required', Rule::in(array_keys(EmployeeProfileService::EMPLOYMENT_TYPES))],
            'hourly_rate' => ['nullable', 'integer', 'min:0'],
            'shift_rate' => ['nullable', 'integer', 'min:0'],
            'monthly_salary' => ['nullable', 'integer', 'min:0'],
            'contract_note' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(['active', 'probation', 'suspended', 'resigned'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->profiles->updateEmployee($id, $data, (int) Auth::guard('web')->id(), $canManageComp);

        return back()->with('success', 'Đã cập nhật hồ sơ nhân viên.');
    }

    public function uploadAvatar(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'avatar.required' => 'Vui lòng chọn ảnh đại diện.',
            'avatar.image' => 'Tệp tải lên phải là hình ảnh hợp lệ.',
        ]);

        $this->profiles->uploadAvatar($id, $request->file('avatar'), (int) Auth::guard('web')->id());

        return back()->with('success', 'Đã cập nhật ảnh đại diện riêng tư cho nhân viên.');
    }

    public function showAvatar(int $id)
    {
        $this->authorizeD05();

        $employee = $this->profiles->findEmployeeOrFail($id);
        if ($employee->branch_id !== null) {
            $this->requireBranch((int) $employee->branch_id);
        }

        abort_unless(
            ! empty($employee->avatar_path) && Storage::disk('local')->exists((string) $employee->avatar_path),
            404,
            'Chưa có ảnh đại diện.'
        );

        return Storage::disk('local')->response((string) $employee->avatar_path);
    }

    public function storeContract(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $employee = $this->profiles->findEmployeeOrFail($id);
        if ($employee->branch_id !== null) {
            $this->requireBranch((int) $employee->branch_id);
        }
        $actor = Auth::guard('web')->user();
        abort_unless($this->canAccessCompensation($employee, $actor), 403, 'Không có quyền quản lý hồ sơ hợp đồng nhân viên này.');

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(EmployeeProfileService::CONTRACT_DOC_KINDS))],
            'title' => ['required', 'string', 'max:160'],
            'contract_type' => ['nullable', Rule::in(array_keys(EmployeeProfileService::EMPLOYMENT_TYPES))],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'review_note' => ['nullable', 'string', 'max:1000'],
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:10240'],
        ]);

        $this->profiles->storeContractDocument($id, $data, $request->file('file'), (int) $actor->id);

        return back()->with('success', 'Đã lưu tài liệu hợp đồng / hồ sơ nhân sự.');
    }

    public function downloadContract(int $id, int $docId)
    {
        $this->authorizeD05();

        $employee = $this->profiles->findEmployeeOrFail($id);
        if ($employee->branch_id !== null) {
            $this->requireBranch((int) $employee->branch_id);
        }

        $actor = Auth::guard('web')->user();
        abort_unless($this->canAccessCompensation($employee, $actor), 403, 'Không có quyền truy cập hồ sơ hợp đồng này.');

        $doc = $this->profiles->findContractDocumentOrFail($id, $docId);
        abort_unless(Storage::disk('local')->exists((string) $doc->file_path), 404, 'Tệp hồ sơ không tồn tại.');

        $ext = pathinfo((string) $doc->file_path, PATHINFO_EXTENSION);
        $filename = str($doc->title)->slug().($ext ? '.'.$ext : '');

        return Storage::disk('local')->download((string) $doc->file_path, $filename);
    }

    public function createAccount(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'email' => ['required', 'email', 'max:160'],
            'password' => ['required', 'string', 'min:12'],
            'role' => ['required', 'string', 'max:30', 'exists:roles,code'],
            'extra_roles' => ['nullable', 'array'],
            'extra_roles.*' => ['string', 'max:30', 'exists:roles,code'],
        ], [
            'password.min' => 'Mật khẩu tài khoản nhân viên phải có ít nhất 12 ký tự.',
        ]);

        $idempotencyKey = $this->resolveIdempotencyKey($request);
        $this->accounts->createAccount($id, $data, $idempotencyKey, Auth::guard('web')->user());

        return back()->with('success', 'Đã tạo tài khoản đăng nhập cho nhân viên (mật khẩu đã được mã hóa an toàn).');
    }

    public function assignRoles(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'role' => ['required', 'string', 'max:30', 'exists:roles,code'],
            'extra_roles' => ['nullable', 'array'],
            'extra_roles.*' => ['string', 'max:30', 'exists:roles,code'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->accounts->assignRoles(
            $id,
            (string) $data['role'],
            $data['extra_roles'] ?? [],
            $data['reason'] ?? null,
            Auth::guard('web')->user()
        );

        return back()->with('success', 'Đã cập nhật vai trò và ghi nhật ký phân quyền.');
    }

    public function assignBranch(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->profiles->assignBranch(
            $id,
            (int) $data['branch_id'],
            $data['reason'] ?? null,
            (int) Auth::guard('web')->id()
        );

        return back()->with('success', 'Đã cập nhật cơ sở làm việc cho nhân viên.');
    }

    public function lockAccount(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->accounts->lockAccount($id, $data['reason'] ?? null, Auth::guard('web')->user());

        return back()->with('success', 'Đã khóa tài khoản và thu hồi toàn bộ phiên đăng nhập hiện có.');
    }

    public function unlockAccount(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->accounts->unlockAccount($id, $data['reason'] ?? null, Auth::guard('web')->user());

        return back()->with('success', 'Đã khôi phục tài khoản và kiểm tra phạm vi quyền hợp lệ.');
    }

    public function resign(Request $request, int $id): RedirectResponse
    {
        $this->authorizeD05();

        $data = $request->validate([
            'resigned_at' => ['required', 'date'],
            'handover_note' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->accounts->resignEmployee(
            $id,
            (string) $data['resigned_at'],
            $data['handover_note'] ?? null,
            $data['reason'] ?? null,
            Auth::guard('web')->user()
        );

        return back()->with('success', 'Đã ghi nhận nghỉ việc, vô hiệu hóa tài khoản và giữ nguyên lịch sử nghiệp vụ.');
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeD05();

        $actor = Auth::guard('web')->user();
        $isOwner = RbacService::hasAnyRole(['owner'], $actor);
        $includeSensitive = $request->boolean('include_sensitive', false);
        if ($includeSensitive) {
            abort_unless(
                $this->canManageSensitive($actor),
                403,
                'Không có quyền xuất thông tin nhạy cảm của nhân viên.'
            );
        }

        $filters = [
            'q' => $request->query('q'),
            'status' => $request->query('status'),
            'department' => $request->query('department'),
            'employment_type' => $request->query('employment_type'),
            'branch_id' => $request->query('branch_id'),
            'role' => $request->query('role'),
        ];

        if (! $isOwner) {
            if (! empty($actor?->branch_id)) {
                $filters['branch_id'] = (int) $actor->branch_id;
            } elseif (! empty($filters['branch_id'])) {
                $this->requireBranch((int) $filters['branch_id']);
            }
        }

        $export = $this->profiles->exportCsvData($filters, $includeSensitive, (int) $actor->id, $isOwner);

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $export['headers']);
            foreach ($export['rows'] as $row) {
                $safeRow = array_map(function (string $cell): string {
                    if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, $row);
                fputcsv($out, $safeRow);
            }
            fclose($out);
        }, 'danh-sach-nhan-vien.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function authorizeD05(): void
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active)
            && (RbacService::hasAnyRole(['owner', 'manager'], $user) || RbacService::allowed('users.manage', $user)),
            403,
            'Tài khoản không có quyền truy cập chức năng quản lý nhân viên.'
        );
    }

    private function canManageSensitive(?object $actor): bool
    {
        if (! $actor) {
            return false;
        }

        return RbacService::hasAnyRole(['owner'], $actor) || RbacService::allowed('users.manage', $actor);
    }

    private function canAccessCompensation(object $employee, ?object $actor): bool
    {
        if (! $actor) {
            return false;
        }
        if (RbacService::hasAnyRole(['owner'], $actor)) {
            return true;
        }
        if (($employee->account_role ?? null) === 'owner') {
            return false;
        }
        if ($employee->user_id !== null && in_array('owner', $this->profiles->assignedRolesForUser((int) $employee->user_id), true)) {
            return false;
        }

        return RbacService::allowed('users.manage', $actor);
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        $raw = $request->input('idempotency_key')
            ?? $request->input('request_key')
            ?? $request->header('Idempotency-Key');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
