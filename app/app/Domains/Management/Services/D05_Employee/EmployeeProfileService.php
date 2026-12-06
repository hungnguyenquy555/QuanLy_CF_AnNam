<?php

namespace App\Domains\Management\Services\D05_Employee;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\RbacService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Core employee profile, avatar, branch, contract documents and safe CSV export (D05.01..D05.10, D05.13, D05.20).
 */
class EmployeeProfileService
{
    public const STATUSES = [
        'active' => 'Đang làm việc',
        'probation' => 'Thử việc',
        'suspended' => 'Tạm khóa',
        'resigned' => 'Đã nghỉ việc',
    ];

    public const EMPLOYMENT_TYPES = [
        'full_time' => 'Toàn thời gian',
        'part_time' => 'Bán thời gian',
        'seasonal' => 'Thời vụ',
        'intern' => 'Thực tập',
    ];

    public const DEPARTMENTS = [
        'cashier' => 'Thu ngân',
        'waiter' => 'Phục vụ',
        'barista' => 'Pha chế',
        'warehouse' => 'Kho',
        'management' => 'Quản lý',
        'accountant' => 'Kế toán',
        'marketing' => 'Marketing',
    ];

    public const CONTRACT_DOC_KINDS = [
        'contract' => 'Hợp đồng lao động',
        'id_card' => 'CCCD / Giấy tờ tùy thân',
        'other' => 'Hồ sơ nhân sự khác',
    ];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function listEmployees(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = DB::table('employees as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->select([
                'e.*',
                'u.email as account_email',
                'u.role as account_role',
                'u.active as account_active',
                'u.last_login_at as account_last_login_at',
                'b.name as branch_name',
                'b.code as branch_code',
            ]);

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function ($sub) use ($term): void {
                $sub->where('e.code', 'like', $term)
                    ->orWhere('e.full_name', 'like', $term)
                    ->orWhere('e.position', 'like', $term);
            });
        }

        if (! empty($filters['status']) && array_key_exists($filters['status'], self::STATUSES)) {
            $query->where('e.status', $filters['status']);
        }

        if (! empty($filters['department'])) {
            $query->where('e.department', $filters['department']);
        }

        if (! empty($filters['employment_type']) && array_key_exists($filters['employment_type'], self::EMPLOYMENT_TYPES)) {
            $query->where('e.employment_type', $filters['employment_type']);
        }

        if (! empty($filters['branch_id'])) {
            $query->where('e.branch_id', (int) $filters['branch_id']);
        }

        if (! empty($filters['role'])) {
            $roleFilter = (string) $filters['role'];
            $query->where(function ($sub) use ($roleFilter): void {
                $sub->where('u.role', $roleFilter)
                    ->orWhereExists(function ($ur) use ($roleFilter): void {
                        $ur->selectRaw('1')
                            ->from('user_roles as ur')
                            ->whereColumn('ur.user_id', 'u.id')
                            ->where('ur.role_code', $roleFilter);
                    });
            });
        }

        return $query->orderByRaw("case e.status when 'active' then 0 when 'probation' then 1 when 'suspended' then 2 else 3 end")
            ->orderBy('e.full_name')
            ->orderBy('e.id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return array{total: int, active: int, probation: int, suspended: int, resigned: int, with_account: int}
     */
    public function summaryCounts(?int $branchId = null): array
    {
        $base = DB::table('employees');
        if ($branchId !== null) {
            $base->where('branch_id', $branchId);
        }

        $rows = $base->select('status', 'user_id')->get();

        return [
            'total' => $rows->count(),
            'active' => $rows->where('status', 'active')->count(),
            'probation' => $rows->where('status', 'probation')->count(),
            'suspended' => $rows->where('status', 'suspended')->count(),
            'resigned' => $rows->where('status', 'resigned')->count(),
            'with_account' => $rows->whereNotNull('user_id')->count(),
        ];
    }

    public function findEmployeeOrFail(int $id): object
    {
        $employee = DB::table('employees as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->select([
                'e.*',
                'u.name as account_name',
                'u.email as account_email',
                'u.role as account_role',
                'u.active as account_active',
                'u.branch_id as account_branch_id',
                'u.last_login_at as account_last_login_at',
                'b.name as branch_name',
                'b.code as branch_code',
            ])
            ->where('e.id', $id)
            ->first();

        abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');

        return $employee;
    }

    /**
     * @return list<string>
     */
    public function assignedRolesForUser(?int $userId): array
    {
        if (! $userId) {
            return [];
        }

        $primary = DB::table('users')->where('id', $userId)->value('role');
        $extras = DB::table('user_roles')->where('user_id', $userId)->pluck('role_code')->all();

        return array_values(array_unique(array_filter(array_merge([$primary], $extras))));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEmployee(array $data, ?string $idempotencyKey, int $actorId, bool $canManageCompensation = true): int
    {
        $branchId = isset($data['branch_id']) && $data['branch_id'] !== null
            ? (int) $data['branch_id']
            : RbacService::defaultBranchId();

        RbacService::requireBranchAccess($branchId);

        $execute = function () use ($data, $branchId, $actorId, $canManageCompensation): array {
            $code = ! empty($data['code'])
                ? strtoupper(trim((string) $data['code']))
                : DocumentSequenceService::next('NV', $branchId, 'global', 4);

            abort_if(
                DB::table('employees')->where('code', $code)->exists(),
                422,
                'Mã nhân viên đã tồn tại trong hệ thống.'
            );

            $payload = [
                'code' => $code,
                'branch_id' => $branchId,
                'full_name' => trim((string) $data['full_name']),
                'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
                'email' => isset($data['email']) && trim((string) $data['email']) !== '' ? mb_strtolower(trim((string) $data['email'])) : null,
                'hire_date' => $data['hire_date'] ?? null,
                'position' => isset($data['position']) && trim((string) $data['position']) !== '' ? trim((string) $data['position']) : null,
                'department' => isset($data['department']) && trim((string) $data['department']) !== '' ? trim((string) $data['department']) : null,
                'employment_type' => (string) ($data['employment_type'] ?? 'full_time'),
                'hourly_rate' => $canManageCompensation ? max(0, (int) ($data['hourly_rate'] ?? 0)) : 0,
                'shift_rate' => $canManageCompensation ? max(0, (int) ($data['shift_rate'] ?? 0)) : 0,
                'monthly_salary' => $canManageCompensation ? max(0, (int) ($data['monthly_salary'] ?? 0)) : 0,
                'contract_note' => $canManageCompensation && isset($data['contract_note']) && trim((string) $data['contract_note']) !== ''
                    ? trim((string) $data['contract_note'])
                    : null,
                'status' => (string) ($data['status'] ?? 'active'),
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $employeeId = (int) DB::table('employees')->insertGetId($payload);

            AuditService::record(
                'd05.employee_created',
                'employee',
                $employeeId,
                ['code' => $code, 'department' => $payload['department'], 'employment_type' => $payload['employment_type']],
                null,
                $payload,
                null,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'employee',
                'resource_id' => $employeeId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run(
                'd05.employee.create',
                $idempotencyKey,
                $this->normalizeCreatePayloadForHash($data, $branchId, $canManageCompensation),
                $execute,
                $actorId
            );

            return (int) $result['resource_id'];
        }

        $result = DB::transaction($execute, 3);

        return (int) $result['resource_id'];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateEmployee(int $id, array $data, int $actorId, bool $canManageCompensation = true): void
    {
        DB::transaction(function () use ($id, $data, $actorId, $canManageCompensation): void {
            $existing = DB::table('employees')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');

            $this->guardManageableOwnerEmployee($existing, $actorId);

            $targetBranchId = isset($data['branch_id']) && $data['branch_id'] !== null
                ? (int) $data['branch_id']
                : (int) ($existing->branch_id ?? RbacService::defaultBranchId());

            if ($existing->branch_id !== null) {
                RbacService::requireBranchAccess((int) $existing->branch_id);
            }
            RbacService::requireBranchAccess($targetBranchId);

            $newCode = isset($data['code']) && trim((string) $data['code']) !== ''
                ? strtoupper(trim((string) $data['code']))
                : (string) $existing->code;

            if ($newCode !== $existing->code) {
                abort_if(
                    DB::table('employees')->where('code', $newCode)->where('id', '!=', $id)->exists(),
                    422,
                    'Mã nhân viên mới đã được sử dụng.'
                );
            }

            $newStatus = (string) ($data['status'] ?? $existing->status);
            if ($existing->status === 'resigned' && $newStatus !== 'resigned') {
                abort(422, 'Nhân viên đã nghỉ việc, không thể đổi lại trạng thái làm việc.');
            }
            if ($newStatus === 'resigned' && $existing->status !== 'resigned') {
                abort(422, 'Vui lòng sử dụng chức năng ghi nhận nghỉ việc để thu hồi phiên và lưu ngày nghỉ.');
            }
            if ($newStatus === 'suspended' && $existing->status !== 'suspended' && $existing->user_id !== null) {
                abort(422, 'Vui lòng sử dụng chức năng khóa tài khoản để tạm khóa và thu hồi phiên.');
            }
            if ($existing->status === 'suspended' && $newStatus === 'active' && $existing->user_id !== null) {
                abort(422, 'Vui lòng sử dụng chức năng khôi phục tài khoản để mở khóa và rà soát quyền.');
            }

            $update = [
                'code' => $newCode,
                'branch_id' => $targetBranchId,
                'full_name' => trim((string) $data['full_name']),
                'phone' => array_key_exists('phone', $data)
                    ? (trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null)
                    : $existing->phone,
                'email' => array_key_exists('email', $data)
                    ? (trim((string) $data['email']) !== '' ? mb_strtolower(trim((string) $data['email'])) : null)
                    : $existing->email,
                'hire_date' => array_key_exists('hire_date', $data) ? $data['hire_date'] : $existing->hire_date,
                'position' => array_key_exists('position', $data)
                    ? (trim((string) $data['position']) !== '' ? trim((string) $data['position']) : null)
                    : $existing->position,
                'department' => array_key_exists('department', $data)
                    ? (trim((string) $data['department']) !== '' ? trim((string) $data['department']) : null)
                    : $existing->department,
                'employment_type' => (string) ($data['employment_type'] ?? $existing->employment_type),
                'status' => $newStatus,
                'updated_at' => now(),
            ];

            if ($canManageCompensation) {
                if (array_key_exists('hourly_rate', $data)) {
                    $update['hourly_rate'] = max(0, (int) ($data['hourly_rate'] ?? 0));
                }
                if (array_key_exists('shift_rate', $data)) {
                    $update['shift_rate'] = max(0, (int) ($data['shift_rate'] ?? 0));
                }
                if (array_key_exists('monthly_salary', $data)) {
                    $update['monthly_salary'] = max(0, (int) ($data['monthly_salary'] ?? 0));
                }
                if (array_key_exists('contract_note', $data)) {
                    $update['contract_note'] = $data['contract_note'] !== null && trim((string) $data['contract_note']) !== ''
                        ? trim((string) $data['contract_note'])
                        : null;
                }
            }

            DB::table('employees')->where('id', $id)->update($update);

            if ($existing->user_id !== null) {
                if ((int) $existing->branch_id !== $targetBranchId) {
                    $this->syncLinkedUserBranch((int) $existing->user_id, $targetBranchId);
                }
                DB::table('users')->where('id', $existing->user_id)->update([
                    'name' => $update['full_name'],
                    'phone' => $update['phone'],
                    'updated_at' => now(),
                ]);
            }

            $beforeArr = (array) $existing;
            $afterArr = array_merge($beforeArr, $update);
            $diffBefore = [];
            $diffAfter = [];
            foreach (array_diff(array_keys($update), ['updated_at']) as $field) {
                $bVal = $beforeArr[$field] ?? null;
                $aVal = $update[$field] ?? null;
                $diffBefore[$field] = is_array($bVal) || is_object($bVal) ? json_encode($bVal, JSON_UNESCAPED_UNICODE) : $bVal;
                $diffAfter[$field] = is_array($aVal) || is_object($aVal) ? json_encode($aVal, JSON_UNESCAPED_UNICODE) : $aVal;
            }
            $changes = AuditService::diff($diffBefore, $diffAfter);

            AuditService::record(
                'd05.employee_updated',
                'employee',
                $id,
                ['changes' => $changes],
                $beforeArr,
                $afterArr,
                isset($data['reason']) ? trim((string) $data['reason']) : null,
                $targetBranchId,
                $actorId
            );
        }, 3);
    }

    public function assignBranch(int $id, int $branchId, ?string $reason, int $actorId): void
    {
        RbacService::requireBranchAccess($branchId);

        DB::transaction(function () use ($id, $branchId, $reason, $actorId): void {
            $employee = DB::table('employees')->where('id', $id)->lockForUpdate()->first();
            abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');

            $this->guardManageableOwnerEmployee($employee, $actorId);
            if ($employee->branch_id !== null) {
                RbacService::requireBranchAccess((int) $employee->branch_id);
            }

            $branch = DB::table('branches')->where('id', $branchId)->where('active', true)->first();
            abort_unless($branch !== null, 422, 'Cơ sở làm việc không tồn tại hoặc đang ngừng hoạt động.');

            $oldBranchId = $employee->branch_id;
            DB::table('employees')->where('id', $id)->update([
                'branch_id' => $branchId,
                'updated_at' => now(),
            ]);

            if ($employee->user_id !== null) {
                $this->syncLinkedUserBranch((int) $employee->user_id, $branchId);
            }

            AuditService::record(
                'd05.branch_assigned',
                'employee',
                $id,
                ['branch_code' => $branch->code, 'branch_name' => $branch->name],
                ['branch_id' => $oldBranchId],
                ['branch_id' => $branchId],
                $reason ? trim($reason) : null,
                $branchId,
                $actorId
            );
        }, 3);
    }

    public function uploadAvatar(int $id, UploadedFile $file, int $actorId): string
    {
        $employee = DB::table('employees')->where('id', $id)->first();
        abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');

        $this->guardManageableOwnerEmployee($employee, $actorId);
        if ($employee->branch_id !== null) {
            RbacService::requireBranchAccess((int) $employee->branch_id);
        }

        $path = $file->store('avatars/employees/'.$id, 'local');
        abort_unless($path !== false, 422, 'Không thể lưu ảnh đại diện.');

        DB::transaction(function () use ($id, $employee, $path, $actorId): void {
            $oldPath = $employee->avatar_path;
            DB::table('employees')->where('id', $id)->update([
                'avatar_path' => $path,
                'updated_at' => now(),
            ]);

            if ($employee->user_id !== null) {
                DB::table('users')->where('id', $employee->user_id)->update([
                    'avatar_path' => $path,
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'd05.avatar_updated',
                'employee',
                $id,
                ['storage_disk' => 'local'],
                ['avatar_path' => $oldPath],
                ['avatar_path' => $path],
                null,
                $employee->branch_id ? (int) $employee->branch_id : null,
                $actorId
            );

            if ($oldPath && $oldPath !== $path && Storage::disk('local')->exists($oldPath)) {
                Storage::disk('local')->delete($oldPath);
            }
        }, 3);

        return $path;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function storeContractDocument(int $employeeId, array $data, UploadedFile $file, int $actorId): int
    {
        $employee = DB::table('employees')->where('id', $employeeId)->first();
        abort_unless($employee !== null, 404, 'Không tìm thấy hồ sơ nhân viên.');

        $this->guardManageableOwnerEmployee($employee, $actorId);
        if ($employee->branch_id !== null) {
            RbacService::requireBranchAccess((int) $employee->branch_id);
        }

        $path = $file->store('hr-contracts/employees/'.$employeeId, 'local');
        abort_unless($path !== false, 422, 'Không thể lưu tài liệu hồ sơ nhân viên.');

        return DB::transaction(function () use ($employeeId, $employee, $data, $file, $path, $actorId): int {
            $structured = [
                'employee_id' => $employeeId,
                'employee_code' => $employee->code,
                'contract_type' => $data['contract_type'] ?? $employee->employment_type,
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
            ];

            $docId = (int) DB::table('document_records')->insertGetId([
                'kind' => (string) ($data['kind'] ?? 'contract'),
                'title' => trim((string) $data['title']),
                'file_path' => $path,
                'mime_type' => $file->getMimeType(),
                'status' => 'reviewed',
                'structured_data' => json_encode($structured, JSON_UNESCAPED_UNICODE),
                'review_note' => isset($data['review_note']) ? trim((string) $data['review_note']) : null,
                'uploaded_by' => $actorId,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd05.contract_uploaded',
                'employee',
                $employeeId,
                ['document_id' => $docId, 'kind' => $data['kind'] ?? 'contract', 'title' => trim((string) $data['title'])],
                null,
                $structured,
                null,
                $employee->branch_id ? (int) $employee->branch_id : null,
                $actorId
            );

            return $docId;
        }, 3);
    }

    /**
     * @return Collection<int, object>
     */
    public function listContractDocuments(int $employeeId): Collection
    {
        return DB::table('document_records as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')
            ->select('d.*', 'u.name as uploader_name')
            ->whereIn('d.kind', array_keys(self::CONTRACT_DOC_KINDS))
            ->where('d.file_path', 'like', 'hr-contracts/employees/'.$employeeId.'/%')
            ->orderByDesc('d.id')
            ->get()
            ->map(function (object $doc): object {
                $doc->meta = json_decode((string) ($doc->structured_data ?? '{}'), true) ?: [];

                return $doc;
            });
    }

    public function findContractDocumentOrFail(int $employeeId, int $docId): object
    {
        $doc = DB::table('document_records')
            ->where('id', $docId)
            ->where('file_path', 'like', 'hr-contracts/employees/'.$employeeId.'/%')
            ->first();

        abort_unless($doc !== null, 404, 'Không tìm thấy tài liệu hồ sơ nhân viên.');

        return $doc;
    }

    /**
     * Build safe export rows (D05.20): sensitive PII/salary/contract fields are omitted by default.
     *
     * @param  array<string, mixed>  $filters
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    public function exportCsvData(array $filters, bool $includeSensitive, int $actorId, bool $actorIsOwner = false): array
    {
        $query = DB::table('employees as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->select([
                'e.id',
                'e.code',
                'e.full_name',
                'e.position',
                'e.department',
                'e.employment_type',
                'e.hire_date',
                'e.resigned_at',
                'e.status',
                'e.phone',
                'e.email',
                'e.hourly_rate',
                'e.shift_rate',
                'e.monthly_salary',
                'b.name as branch_name',
                'u.role as account_role',
                'u.active as account_active',
            ]);

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function ($sub) use ($term): void {
                $sub->where('e.code', 'like', $term)
                    ->orWhere('e.full_name', 'like', $term)
                    ->orWhere('e.position', 'like', $term);
            });
        }
        if (! empty($filters['status']) && array_key_exists($filters['status'], self::STATUSES)) {
            $query->where('e.status', $filters['status']);
        }
        if (! empty($filters['department'])) {
            $query->where('e.department', $filters['department']);
        }
        if (! empty($filters['employment_type']) && array_key_exists($filters['employment_type'], self::EMPLOYMENT_TYPES)) {
            $query->where('e.employment_type', $filters['employment_type']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('e.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['role'])) {
            $roleFilter = (string) $filters['role'];
            $query->where(function ($sub) use ($roleFilter): void {
                $sub->where('u.role', $roleFilter)
                    ->orWhereExists(function ($ur) use ($roleFilter): void {
                        $ur->selectRaw('1')
                            ->from('user_roles as ur')
                            ->whereColumn('ur.user_id', 'u.id')
                            ->where('ur.role_code', $roleFilter);
                    });
            });
        }

        $items = $query->orderBy('e.code')->get();

        $headers = [
            'Mã nhân viên',
            'Họ và tên',
            'Vị trí công việc',
            'Bộ phận',
            'Loại hình làm việc',
            'Cơ sở',
            'Ngày vào làm',
            'Trạng thái',
            'Vai trò tài khoản',
        ];

        if ($includeSensitive) {
            $headers = array_merge($headers, [
                'Số điện thoại',
                'Email',
                'Lương giờ (VND)',
                'Lương ca (VND)',
                'Lương tháng (VND)',
            ]);
        }

        $rows = [];
        foreach ($items as $item) {
            $row = [
                (string) $item->code,
                (string) $item->full_name,
                (string) ($item->position ?? ''),
                self::DEPARTMENTS[$item->department ?? ''] ?? (string) ($item->department ?? ''),
                self::EMPLOYMENT_TYPES[$item->employment_type ?? ''] ?? (string) ($item->employment_type ?? ''),
                (string) ($item->branch_name ?? ''),
                (string) ($item->hire_date ?? ''),
                self::STATUSES[$item->status ?? ''] ?? (string) ($item->status ?? ''),
                $item->account_role ? (RbacService::SYSTEM_ROLES[$item->account_role] ?? (string) $item->account_role) : 'Chưa cấp tài khoản',
            ];

            if ($includeSensitive) {
                $redactOwner = ! $actorIsOwner && $item->account_role === 'owner';
                $row = array_merge($row, $redactOwner ? ['', '', '', '', ''] : [
                    (string) ($item->phone ?? ''),
                    (string) ($item->email ?? ''),
                    (string) ((int) $item->hourly_rate),
                    (string) ((int) $item->shift_rate),
                    (string) ((int) $item->monthly_salary),
                ]);
            }

            $rows[] = $row;
        }

        AuditService::record(
            'd05.employees_exported',
            'employee',
            0,
            ['count' => count($rows), 'include_sensitive' => $includeSensitive],
            null,
            null,
            null,
            ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null,
            $actorId
        );

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function guardManageableOwnerEmployee(object $employee, int $actorId): void
    {
        if ($employee->user_id === null) {
            return;
        }

        $targetRoles = $this->assignedRolesForUser((int) $employee->user_id);
        if (! in_array('owner', $targetRoles, true)) {
            return;
        }

        $actor = DB::table('users')->where('id', $actorId)->first();
        if (! RbacService::hasAnyRole(['owner'], $actor)) {
            abort(403, 'Chỉ chủ quán mới được phép chỉnh sửa hồ sơ của chủ quán.');
        }
    }

    private function syncLinkedUserBranch(int $userId, int $branchId): void
    {
        DB::table('users')->where('id', $userId)->update([
            'branch_id' => $branchId,
            'updated_at' => now(),
        ]);

        $roleCodes = DB::table('user_roles')->where('user_id', $userId)->pluck('role_code')->all();
        if ($roleCodes !== []) {
            DB::table('user_roles')->where('user_id', $userId)->delete();
            foreach (array_values(array_unique($roleCodes)) as $roleCode) {
                DB::table('user_roles')->insert([
                    'user_id' => $userId,
                    'role_code' => $roleCode,
                    'branch_id' => $branchId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeCreatePayloadForHash(array $data, int $branchId, bool $canManageCompensation = true): array
    {
        return [
            'code' => isset($data['code']) ? strtoupper(trim((string) $data['code'])) : '',
            'branch_id' => $branchId,
            'full_name' => trim((string) ($data['full_name'] ?? '')),
            'phone' => trim((string) ($data['phone'] ?? '')),
            'email' => mb_strtolower(trim((string) ($data['email'] ?? ''))),
            'hire_date' => $data['hire_date'] ?? null,
            'position' => trim((string) ($data['position'] ?? '')),
            'department' => trim((string) ($data['department'] ?? '')),
            'employment_type' => (string) ($data['employment_type'] ?? 'full_time'),
            'hourly_rate' => $canManageCompensation ? (int) ($data['hourly_rate'] ?? 0) : 0,
            'shift_rate' => $canManageCompensation ? (int) ($data['shift_rate'] ?? 0) : 0,
            'monthly_salary' => $canManageCompensation ? (int) ($data['monthly_salary'] ?? 0) : 0,
            'contract_note' => $canManageCompensation ? trim((string) ($data['contract_note'] ?? '')) : '',
            'status' => (string) ($data['status'] ?? 'active'),
        ];
    }
}
