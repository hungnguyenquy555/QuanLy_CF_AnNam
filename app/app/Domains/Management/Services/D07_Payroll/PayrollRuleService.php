<?php

namespace App\Domains\Management\Services\D07_Payroll;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quản lý quy tắc lương, hệ số tăng ca, phụ cấp, thưởng, khấu trừ, tạm ứng và phân bổ tiền tip (D07.01..D07.09).
 * Toàn bộ tính toán sử dụng số nguyên VND và bcmath; không dùng float/double.
 */
class PayrollRuleService
{
    public const PAY_BASES = [
        'hourly' => 'Theo giờ công',
        'shift' => 'Theo ca làm việc',
        'monthly' => 'Theo tháng (phân bổ kỳ công)',
    ];

    public const MONTHLY_PRORATION_MODES = [
        'days' => 'Theo ngày/ca công thực tế trên chuẩn kỳ',
        'hours' => 'Theo giờ công thực tế trên giờ chuẩn',
        'fixed' => 'Trọn tháng khi có phát sinh công',
    ];

    public const ALLOWANCE_TYPES = [
        'meal' => 'Phụ cấp ăn trưa / ăn ca',
        'transport' => 'Phụ cấp đi lại',
        'housing' => 'Phụ cấp nhà ở',
        'responsibility' => 'Phụ cấp trách nhiệm',
        'diligence' => 'Phụ cấp chuyên cần',
        'other' => 'Phụ cấp khác',
    ];

    public const TIP_DISTRIBUTION_RULES = [
        'by_shifts' => 'Chia theo số ca làm việc',
        'by_minutes' => 'Chia theo số phút công chuẩn',
        'equal' => 'Chia đều cho nhân viên tham gia',
    ];

    public const DEFAULT_STANDARD_DAYS = 26;

    public const DEFAULT_STANDARD_HOURS = 208;

    public const DEFAULT_OVERTIME_MULTIPLIER_PCT = 150;

    public const DEFAULT_DEDUCTION_CAP_PCT = 30;

    /**
     * Phân tích mã kỳ lương (`2026-12` hoặc kỳ bổ sung `2026-12#S1`, `2026-12#B1`, `2026-12-S1`).
     *
     * @return array{period: string, base_period: string, is_supplement: bool, suffix: string|null, from_date: string, to_date: string}
     */
    public static function parsePeriod(string $period): array
    {
        $clean = trim($period);
        abort_unless(
            preg_match('/^(\d{4}-\d{2})(?:[#-]([A-Za-z0-9]{1,12}))?$/', $clean, $matches) === 1,
            422,
            'Định dạng kỳ lương không hợp lệ (ví dụ: 2026-12 hoặc 2026-12#B1).'
        );

        $basePeriod = $matches[1];
        $suffix = isset($matches[2]) && $matches[2] !== '' ? strtoupper($matches[2]) : null;
        $monthDate = CarbonImmutable::createFromFormat('Y-m-d', $basePeriod.'-01');
        abort_unless($monthDate !== false, 422, 'Tháng kỳ lương không hợp lệ.');

        $normalized = $suffix !== null ? $basePeriod.'#'.$suffix : $basePeriod;

        return [
            'period' => $normalized,
            'base_period' => $basePeriod,
            'is_supplement' => $suffix !== null,
            'suffix' => $suffix,
            'from_date' => $monthDate->startOfMonth()->toDateString(),
            'to_date' => $monthDate->endOfMonth()->toDateString(),
        ];
    }

    /**
     * Kỳ lương viết cho người đọc: "tháng 1/2027".
     */
    public static function monthLabel(string $period): string
    {
        return 'tháng '.(int) substr($period, 5, 2).'/'.substr($period, 0, 4);
    }

    /**
     * Lưu thiết lập mức lương nhân viên kèm ngày hiệu lực & hệ số tăng ca (D07.01..D07.04).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveEmployeeRate(array $data, ?string $idempotencyKey, int $actorId): array
    {
        $userId = (int) $data['user_id'];
        $payBasis = (string) ($data['pay_basis'] ?? 'hourly');
        abort_unless(array_key_exists($payBasis, self::PAY_BASES), 422, 'Hình thức trả lương không hợp lệ.');

        $hourlyRate = max(0, (int) ($data['hourly_rate'] ?? 0));
        $shiftRate = max(0, (int) ($data['shift_rate'] ?? 0));
        $monthlySalary = max(0, (int) ($data['monthly_salary'] ?? 0));
        $standardDays = (int) ($data['standard_days'] ?? self::DEFAULT_STANDARD_DAYS);
        $standardHours = (int) ($data['standard_hours'] ?? self::DEFAULT_STANDARD_HOURS);
        $monthlyProration = (string) ($data['monthly_proration'] ?? 'days');
        $otPct = (int) ($data['overtime_multiplier_pct'] ?? self::DEFAULT_OVERTIME_MULTIPLIER_PCT);
        $effectiveDate = CarbonImmutable::parse((string) ($data['effective_date'] ?? now()->toDateString()))->toDateString();
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        abort_if($standardDays < 1 || $standardDays > 31, 422, 'Số ngày công chuẩn kỳ phải từ 1 đến 31.');
        abort_if($standardHours < 1 || $standardHours > 400, 422, 'Số giờ công chuẩn kỳ phải từ 1 đến 400.');
        abort_unless(array_key_exists($monthlyProration, self::MONTHLY_PRORATION_MODES), 422, 'Quy tắc phân bổ lương tháng không hợp lệ.');
        abort_if($otPct < 100 || $otPct > 500, 422, 'Hệ số tăng ca (%) phải từ 100 đến 500.');

        $shiftRates = $this->normalizeShiftRatesMap($data['shift_rates'] ?? [], $data['shift_rates_text'] ?? null);

        $execute = function () use (
            $userId,
            $payBasis,
            $hourlyRate,
            $shiftRate,
            $shiftRates,
            $monthlySalary,
            $standardDays,
            $standardHours,
            $monthlyProration,
            $otPct,
            $effectiveDate,
            $note,
            $actorId
        ): array {
            $staff = $this->assertActiveEmployeeByUserId($userId);
            $branchId = $staff->branch_id !== null ? (int) $staff->branch_id : RbacService::defaultBranchId();
            RbacService::requireBranchAccess($branchId);

            $snapshot = [
                'user_id' => $userId,
                'employee_id' => (int) $staff->employee_id,
                'branch_id' => $branchId,
                'pay_basis' => $payBasis,
                'hourly_rate' => $hourlyRate,
                'shift_rate' => $shiftRate,
                'shift_rates' => $shiftRates,
                'monthly_salary' => $monthlySalary,
                'standard_days' => $standardDays,
                'standard_hours' => $standardHours,
                'monthly_proration' => $monthlyProration,
                'overtime_multiplier_pct' => $otPct,
                'effective_date' => $effectiveDate,
                'note' => $note,
            ];

            $before = [
                'hourly_rate' => (int) $staff->hourly_rate,
                'shift_rate' => (int) $staff->shift_rate,
                'monthly_salary' => (int) $staff->monthly_salary,
            ];

            // Chỉ đồng bộ trực tiếp bảng employees nếu ngày hiệu lực đã đến (<= hôm nay)
            if ($effectiveDate <= now()->toDateString()) {
                DB::table('employees')->where('id', $staff->employee_id)->update([
                    'hourly_rate' => $hourlyRate,
                    'shift_rate' => $shiftRate,
                    'monthly_salary' => $monthlySalary,
                    'updated_at' => now(),
                ]);
            }

            $entryId = (int) DB::table('payroll_employee_rules')->insertGetId([
                'scope' => 'employee',
                'branch_id' => $branchId,
                'user_id' => $userId,
                'employee_id' => DB::table('employees')->where('id', $staff->employee_id)->exists() ? (int) $staff->employee_id : null,
                'pay_basis' => $payBasis,
                'hourly_rate' => $hourlyRate,
                'shift_rate' => $shiftRate,
                'shift_rates' => json_encode($shiftRates),
                'monthly_salary' => $monthlySalary,
                'standard_days' => $standardDays,
                'standard_hours' => $standardHours,
                'monthly_proration' => $monthlyProration,
                'overtime_multiplier_pct' => $otPct,
                'effective_date' => $effectiveDate,
                'note' => $note !== null ? mb_substr($note, 0, 255) : null,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd07.rate_rule_saved',
                'payroll_employee_rule',
                $entryId,
                [
                    'user_id' => $userId,
                    'employee_id' => (int) $staff->employee_id,
                    'pay_basis' => $payBasis,
                    'effective_date' => $effectiveDate,
                    'overtime_multiplier_pct' => $otPct,
                ],
                $before,
                $snapshot,
                $note,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'payroll_rate_rule',
                'resource_id' => $entryId,
                'status_code' => 201,
                'rule' => $snapshot + ['entry_id' => $entryId],
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.rule.rate',
                $idempotencyKey,
                [
                    'user_id' => $userId,
                    'pay_basis' => $payBasis,
                    'hourly_rate' => $hourlyRate,
                    'shift_rate' => $shiftRate,
                    'shift_rates' => $shiftRates,
                    'monthly_salary' => $monthlySalary,
                    'standard_days' => $standardDays,
                    'standard_hours' => $standardHours,
                    'monthly_proration' => $monthlyProration,
                    'overtime_multiplier_pct' => $otPct,
                    'effective_date' => $effectiveDate,
                    'note' => $note,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Cấu hình chính sách tăng ca & chuẩn kỳ công mặc định theo chi nhánh (D07.03, D07.04).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveOvertimePolicy(array $data, int $actorId): array
    {
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : RbacService::defaultBranchId();
        RbacService::requireBranchAccess($branchId);

        $otPct = (int) ($data['overtime_multiplier_pct'] ?? self::DEFAULT_OVERTIME_MULTIPLIER_PCT);
        $standardDays = (int) ($data['standard_days'] ?? self::DEFAULT_STANDARD_DAYS);
        $standardHours = (int) ($data['standard_hours'] ?? self::DEFAULT_STANDARD_HOURS);
        $deductionCapPct = (int) ($data['deduction_cap_pct'] ?? self::DEFAULT_DEDUCTION_CAP_PCT);
        $effectiveDate = CarbonImmutable::parse((string) ($data['effective_date'] ?? now()->toDateString()))->toDateString();

        abort_if($otPct < 100 || $otPct > 500, 422, 'Hệ số tăng ca (%) phải từ 100 đến 500.');
        abort_if($standardDays < 1 || $standardDays > 31, 422, 'Số ngày công chuẩn phải từ 1 đến 31.');
        abort_if($standardHours < 1 || $standardHours > 400, 422, 'Số giờ công chuẩn phải từ 1 đến 400.');
        abort_if($deductionCapPct < 1 || $deductionCapPct > 100, 422, 'Trần khấu trừ (%) phải từ 1 đến 100.');

        return DB::transaction(function () use ($branchId, $otPct, $standardDays, $standardHours, $deductionCapPct, $effectiveDate, $actorId): array {
            $snapshot = [
                'branch_id' => $branchId,
                'overtime_multiplier_pct' => $otPct,
                'standard_days' => $standardDays,
                'standard_hours' => $standardHours,
                'deduction_cap_pct' => $deductionCapPct,
                'effective_date' => $effectiveDate,
            ];

            $entryId = (int) DB::table('payroll_employee_rules')->insertGetId([
                'scope' => 'branch',
                'branch_id' => $branchId,
                'overtime_multiplier_pct' => $otPct,
                'standard_days' => $standardDays,
                'standard_hours' => $standardHours,
                'deduction_cap_pct' => $deductionCapPct,
                'effective_date' => $effectiveDate,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd07.overtime_policy_saved',
                'payroll_employee_rule',
                $entryId,
                ['effective_date' => $effectiveDate, 'overtime_multiplier_pct' => $otPct],
                null,
                $snapshot,
                null,
                $branchId,
                $actorId
            );

            return $snapshot + ['entry_id' => $entryId];
        }, 3);
    }

    /**
     * Tạo khoản phụ cấp cho kỳ lương (D07.05).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveAllowance(array $data, ?string $idempotencyKey, int $actorId): array
    {
        $periodRaw = trim((string) ($data['period'] ?? 'all'));
        $period = $periodRaw === 'all' ? 'all' : self::parsePeriod($periodRaw)['base_period'];
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : RbacService::defaultBranchId();
        $userId = ! empty($data['user_id']) ? (int) $data['user_id'] : null;
        $allowanceType = (string) ($data['allowance_type'] ?? 'other');
        $title = trim((string) ($data['title'] ?? (self::ALLOWANCE_TYPES[$allowanceType] ?? 'Phụ cấp')));
        $amount = (int) ($data['amount'] ?? 0);
        $minShifts = max(0, (int) ($data['min_shifts'] ?? 0));
        $maxLateCount = isset($data['max_late_count']) && $data['max_late_count'] !== '' ? max(0, (int) $data['max_late_count']) : null;
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        abort_unless(array_key_exists($allowanceType, self::ALLOWANCE_TYPES), 422, 'Loại phụ cấp không hợp lệ.');
        abort_if($amount <= 0, 422, 'Số tiền phụ cấp phải lớn hơn 0.');
        abort_if($title === '', 422, 'Vui lòng nhập tên khoản phụ cấp.');

        $execute = function () use ($period, $branchId, $userId, $allowanceType, $title, $amount, $minShifts, $maxLateCount, $note, $actorId): array {
            RbacService::requireBranchAccess($branchId);
            if ($userId !== null) {
                $this->assertActiveEmployeeByUserId($userId);
            }

            $snapshot = [
                'period' => $period,
                'branch_id' => $branchId,
                'user_id' => $userId,
                'allowance_type' => $allowanceType,
                'title' => $title,
                'amount' => $amount,
                'min_shifts' => $minShifts,
                'max_late_count' => $maxLateCount,
                'note' => $note,
            ];

            $entryId = $this->storeEntry('allowance', $snapshot, $actorId);

            AuditService::record(
                'd07.allowance_saved',
                'payroll_period_entry',
                $entryId,
                ['period' => $period, 'allowance_type' => $allowanceType, 'amount' => $amount, 'min_shifts' => $minShifts],
                null,
                $snapshot,
                $note,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'payroll_allowance',
                'resource_id' => $entryId,
                'status_code' => 201,
                'entry' => $snapshot + ['entry_id' => $entryId],
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.rule.allowance',
                $idempotencyKey,
                [
                    'period' => $period,
                    'branch_id' => $branchId,
                    'user_id' => $userId,
                    'allowance_type' => $allowanceType,
                    'title' => $title,
                    'amount' => $amount,
                    'min_shifts' => $minShifts,
                    'max_late_count' => $maxLateCount,
                    'note' => $note,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Ghi nhận tiền thưởng cho nhân viên trong kỳ (D07.06).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveBonus(array $data, ?string $idempotencyKey, int $actorId): array
    {
        $periodInfo = self::parsePeriod((string) $data['period']);
        $basePeriod = $periodInfo['base_period'];
        $userId = (int) $data['user_id'];
        $amount = (int) ($data['amount'] ?? 0);
        $reason = trim((string) ($data['reason'] ?? ''));

        abort_if($amount <= 0, 422, 'Số tiền thưởng phải lớn hơn 0.');
        abort_if(mb_strlen($reason) < 3, 422, 'Vui lòng nhập lý do thưởng tối thiểu 3 ký tự.');

        $execute = function () use ($basePeriod, $userId, $amount, $reason, $data, $actorId): array {
            $staff = $this->assertActiveEmployeeByUserId($userId);
            $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : (int) ($staff->branch_id ?? RbacService::defaultBranchId());
            RbacService::requireBranchAccess($branchId);

            $approvedBy = ! empty($data['approved_by']) ? (int) $data['approved_by'] : $actorId;
            $approverName = (string) (DB::table('users')->where('id', $approvedBy)->value('name') ?? 'Quản trị');

            $snapshot = [
                'period' => $basePeriod,
                'branch_id' => $branchId,
                'user_id' => $userId,
                'amount' => $amount,
                'reason' => $reason,
                'approved_by' => $approvedBy,
                'approved_by_name' => $approverName,
            ];

            $entryId = $this->storeEntry('bonus', $snapshot, $actorId);

            AuditService::record(
                'd07.bonus_saved',
                'payroll_period_entry',
                $entryId,
                ['period' => $basePeriod, 'amount' => $amount, 'approved_by' => $approvedBy],
                null,
                $snapshot,
                $reason,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'payroll_bonus',
                'resource_id' => $entryId,
                'status_code' => 201,
                'entry' => $snapshot + ['entry_id' => $entryId],
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.rule.bonus',
                $idempotencyKey,
                [
                    'period' => $basePeriod,
                    'user_id' => $userId,
                    'amount' => $amount,
                    'reason' => $reason,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Ghi nhận khoản khấu trừ hợp lệ có căn cứ, trần % tối đa và người duyệt (D07.07).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveDeduction(array $data, ?string $idempotencyKey, int $actorId, ?int $estimatedGrossForCheck = null): array
    {
        $periodInfo = self::parsePeriod((string) $data['period']);
        $basePeriod = $periodInfo['base_period'];
        $userId = (int) $data['user_id'];
        $amount = (int) ($data['amount'] ?? 0);
        $basis = trim((string) ($data['basis'] ?? $data['reason'] ?? ''));
        $maxPercentCap = isset($data['max_percent_cap']) && $data['max_percent_cap'] !== ''
            ? (int) $data['max_percent_cap']
            : null;

        abort_if($amount <= 0, 422, 'Số tiền khấu trừ phải lớn hơn 0.');
        abort_if(mb_strlen($basis) < 3, 422, 'Vui lòng nhập căn cứ khấu trừ tối thiểu 3 ký tự.');

        $execute = function () use ($basePeriod, $userId, $amount, $basis, $maxPercentCap, $data, $actorId, $estimatedGrossForCheck): array {
            $staff = $this->assertActiveEmployeeByUserId($userId);
            $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : (int) ($staff->branch_id ?? RbacService::defaultBranchId());
            RbacService::requireBranchAccess($branchId);

            $policy = $this->resolveBranchPolicy($branchId, $periodInfoEnd = CarbonImmutable::createFromFormat('Y-m-d', $basePeriod.'-01')->endOfMonth()->toDateString());
            $effectiveCap = $maxPercentCap ?? $policy['deduction_cap_pct'];
            abort_if($effectiveCap < 1 || $effectiveCap > 100, 422, 'Giới hạn trần khấu trừ (%) phải từ 1 đến 100.');

            // Kiểm tra trần khấu trừ so với thu nhập ước tính/mức lương nền nếu có số tham chiếu > 0
            $existingTotal = $this->sumUserPeriodEntries('deduction', $basePeriod, $branchId, $userId);
            $referenceBase = $estimatedGrossForCheck ?? ((int) $staff->monthly_salary > 0 ? (int) $staff->monthly_salary : null);
            if ($referenceBase !== null && $referenceBase > 0) {
                $maxAllowed = InventoryService::roundVnd(bcdiv(bcmul((string) $referenceBase, (string) $effectiveCap, 4), '100', 4));
                abort_if(
                    ($existingTotal + $amount) > $maxAllowed,
                    422,
                    'Tổng khoản khấu trừ ('.number_format($existingTotal + $amount).' đ) vượt quá trần '.$effectiveCap.'% thu nhập cho phép ('.number_format($maxAllowed).' đ).'
                );
            }

            $approvedBy = ! empty($data['approved_by']) ? (int) $data['approved_by'] : $actorId;
            $approverName = (string) (DB::table('users')->where('id', $approvedBy)->value('name') ?? 'Quản trị');

            $snapshot = [
                'period' => $basePeriod,
                'branch_id' => $branchId,
                'user_id' => $userId,
                'amount' => $amount,
                'basis' => $basis,
                'max_percent_cap' => $effectiveCap,
                'approved_by' => $approvedBy,
                'approved_by_name' => $approverName,
            ];

            $entryId = $this->storeEntry('deduction', $snapshot, $actorId);

            AuditService::record(
                'd07.deduction_saved',
                'payroll_period_entry',
                $entryId,
                ['period' => $basePeriod, 'amount' => $amount, 'max_percent_cap' => $effectiveCap, 'approved_by' => $approvedBy],
                null,
                $snapshot,
                $basis,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'payroll_deduction',
                'resource_id' => $entryId,
                'status_code' => 201,
                'entry' => $snapshot + ['entry_id' => $entryId],
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.rule.deduction',
                $idempotencyKey,
                [
                    'period' => $basePeriod,
                    'user_id' => $userId,
                    'amount' => $amount,
                    'basis' => $basis,
                    'max_percent_cap' => $maxPercentCap,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Ghi nhận khoản tạm ứng lương cho nhân viên trong kỳ (D07.08).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveAdvance(array $data, ?string $idempotencyKey, int $actorId): array
    {
        $periodInfo = self::parsePeriod((string) $data['period']);
        $basePeriod = $periodInfo['base_period'];
        $userId = (int) $data['user_id'];
        $amount = (int) ($data['amount'] ?? 0);
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : 'Tạm ứng lương kỳ '.$basePeriod;

        abort_if($amount <= 0, 422, 'Số tiền tạm ứng phải lớn hơn 0.');

        $execute = function () use ($basePeriod, $userId, $amount, $note, $data, $actorId): array {
            $staff = $this->assertActiveEmployeeByUserId($userId);
            $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : (int) ($staff->branch_id ?? RbacService::defaultBranchId());
            RbacService::requireBranchAccess($branchId);

            $snapshot = [
                'period' => $basePeriod,
                'branch_id' => $branchId,
                'user_id' => $userId,
                'amount' => $amount,
                'note' => $note,
                'advanced_at' => (string) ($data['advanced_at'] ?? now()->toDateString()),
            ];

            $entryId = $this->storeEntry('advance', $snapshot, $actorId);

            AuditService::record(
                'd07.advance_saved',
                'payroll_period_entry',
                $entryId,
                ['period' => $basePeriod, 'amount' => $amount],
                null,
                $snapshot,
                $note,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'payroll_advance',
                'resource_id' => $entryId,
                'status_code' => 201,
                'entry' => $snapshot + ['entry_id' => $entryId],
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.rule.advance',
                $idempotencyKey,
                [
                    'period' => $basePeriod,
                    'user_id' => $userId,
                    'amount' => $amount,
                    'note' => $note,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Ghi nhận quỹ tiền tip kỳ và quy tắc phân bổ (D07.09).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveTipPool(array $data, ?string $idempotencyKey, int $actorId): array
    {
        $periodInfo = self::parsePeriod((string) $data['period']);
        $basePeriod = $periodInfo['base_period'];
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : RbacService::defaultBranchId();
        $totalAmount = (int) ($data['total_amount'] ?? 0);
        $rule = (string) ($data['distribution_rule'] ?? 'by_shifts');
        $eligibleUserIds = array_values(array_unique(array_filter(array_map('intval', (array) ($data['eligible_user_ids'] ?? [])))));
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;

        abort_if($totalAmount <= 0, 422, 'Tổng tiền tip phải lớn hơn 0.');
        abort_unless(array_key_exists($rule, self::TIP_DISTRIBUTION_RULES), 422, 'Quy tắc phân bổ tiền tip không hợp lệ.');

        $execute = function () use ($basePeriod, $branchId, $totalAmount, $rule, $eligibleUserIds, $note, $actorId): array {
            RbacService::requireBranchAccess($branchId);

            $snapshot = [
                'period' => $basePeriod,
                'branch_id' => $branchId,
                'total_amount' => $totalAmount,
                'distribution_rule' => $rule,
                'eligible_user_ids' => $eligibleUserIds,
                'note' => $note,
            ];

            $entryId = $this->storeEntry('tip_pool', $snapshot, $actorId);

            AuditService::record(
                'd07.tip_pool_saved',
                'payroll_period_entry',
                $entryId,
                ['period' => $basePeriod, 'total_amount' => $totalAmount, 'distribution_rule' => $rule],
                null,
                $snapshot,
                $note,
                $branchId,
                $actorId
            );

            return [
                'resource_type' => 'payroll_tip_pool',
                'resource_id' => $entryId,
                'status_code' => 201,
                'entry' => $snapshot + ['entry_id' => $entryId],
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            return IdempotencyService::run(
                'd07.rule.tip',
                $idempotencyKey,
                [
                    'period' => $basePeriod,
                    'branch_id' => $branchId,
                    'total_amount' => $totalAmount,
                    'distribution_rule' => $rule,
                    'eligible_user_ids' => $eligibleUserIds,
                    'note' => $note,
                ],
                $execute,
                $actorId
            );
        }

        return DB::transaction($execute, 3);
    }

    /**
     * Hủy hiệu lực một khoản phụ cấp/thưởng/khấu trừ/tạm ứng/tip bằng trạng thái `cancelled` (không xóa dòng, có audit).
     */
    public function cancelRuleEntry(int $entryId, ?string $reason, int $actorId): void
    {
        DB::transaction(function () use ($entryId, $reason, $actorId): void {
            $entry = DB::table('payroll_period_entries')->where('id', $entryId)->lockForUpdate()->first();
            abort_unless($entry !== null, 404, 'Không tìm thấy khoản quy tắc lương cần hủy.');

            if ($entry->branch_id !== null) {
                RbacService::requireBranchAccess((int) $entry->branch_id);
            }
            abort_if($entry->status === 'cancelled', 409, 'Khoản quy tắc này đã được hủy trước đó.');

            $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : 'Hủy khoản quy tắc trước khi chốt bảng lương';
            DB::table('payroll_period_entries')->where('id', $entryId)->update([
                'status' => 'cancelled',
                'cancelled_by' => $actorId,
                'cancelled_at' => now(),
                'cancel_reason' => mb_substr($cleanReason, 0, 255),
                'updated_at' => now(),
            ]);

            AuditService::record(
                'd07.entry_cancelled',
                'payroll_period_entry',
                $entryId,
                ['cancelled_action' => 'd07.'.$entry->kind.'_saved'],
                ['active' => true],
                ['active' => false],
                $cleanReason,
                $entry->branch_id !== null ? (int) $entry->branch_id : null,
                $actorId
            );
        }, 3);
    }

    /**
     * Lấy quy tắc mức lương đang có hiệu lực cho nhân viên tại ngày kết thúc kỳ (`effective_date <= $asOfDate`).
     *
     * @return array<string, mixed>
     */
    public function resolveEffectiveRateForUser(int $userId, int $branchId, string $asOfDate): array
    {
        $employee = DB::table('employees')->where('user_id', $userId)->first();
        $policy = $this->resolveBranchPolicy($branchId, $asOfDate);

        $rule = DB::table('payroll_employee_rules')
            ->where('scope', 'employee')
            ->where('branch_id', $branchId)
            ->where('user_id', $userId)
            ->where('effective_date', '<=', $asOfDate)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();

        if ($rule !== null) {
            return [
                'entry_id' => (int) $rule->id,
                'user_id' => $userId,
                'pay_basis' => (string) ($rule->pay_basis ?? 'hourly'),
                'hourly_rate' => (int) $rule->hourly_rate,
                'shift_rate' => (int) $rule->shift_rate,
                'shift_rates' => json_decode((string) ($rule->shift_rates ?? '[]'), true) ?: [],
                'monthly_salary' => (int) $rule->monthly_salary,
                'standard_days' => (int) ($rule->standard_days ?? $policy['standard_days']),
                'standard_hours' => (int) ($rule->standard_hours ?? $policy['standard_hours']),
                'monthly_proration' => (string) ($rule->monthly_proration ?? 'days'),
                'overtime_multiplier_pct' => (int) ($rule->overtime_multiplier_pct ?? $policy['overtime_multiplier_pct']),
                'effective_date' => substr((string) $rule->effective_date, 0, 10),
            ];
        }

        $hourly = (int) ($employee->hourly_rate ?? 0);
        $shift = (int) ($employee->shift_rate ?? 0);
        $monthly = (int) ($employee->monthly_salary ?? 0);
        $inferredBasis = match (true) {
            $hourly > 0 => 'hourly',
            $shift > 0 => 'shift',
            $monthly > 0 => 'monthly',
            default => 'hourly',
        };

        return [
            'entry_id' => null,
            'user_id' => $userId,
            'pay_basis' => $inferredBasis,
            'hourly_rate' => $hourly,
            'shift_rate' => $shift,
            'shift_rates' => [],
            'monthly_salary' => $monthly,
            'standard_days' => $policy['standard_days'],
            'standard_hours' => $policy['standard_hours'],
            'monthly_proration' => 'days',
            'overtime_multiplier_pct' => $policy['overtime_multiplier_pct'],
            'effective_date' => $asOfDate,
        ];
    }

    /**
     * @return array{overtime_multiplier_pct: int, standard_days: int, standard_hours: int, deduction_cap_pct: int, effective_date: string}
     */
    public function resolveBranchPolicy(int $branchId, string $asOfDate): array
    {
        $policy = DB::table('payroll_employee_rules')
            ->where('scope', 'branch')
            ->where('branch_id', $branchId)
            ->where('effective_date', '<=', $asOfDate)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();

        if ($policy !== null) {
            return [
                'overtime_multiplier_pct' => (int) ($policy->overtime_multiplier_pct ?? self::DEFAULT_OVERTIME_MULTIPLIER_PCT),
                'standard_days' => (int) ($policy->standard_days ?? self::DEFAULT_STANDARD_DAYS),
                'standard_hours' => (int) ($policy->standard_hours ?? self::DEFAULT_STANDARD_HOURS),
                'deduction_cap_pct' => (int) ($policy->deduction_cap_pct ?? self::DEFAULT_DEDUCTION_CAP_PCT),
                'effective_date' => substr((string) $policy->effective_date, 0, 10),
            ];
        }

        return [
            'overtime_multiplier_pct' => self::DEFAULT_OVERTIME_MULTIPLIER_PCT,
            'standard_days' => self::DEFAULT_STANDARD_DAYS,
            'standard_hours' => self::DEFAULT_STANDARD_HOURS,
            'deduction_cap_pct' => self::DEFAULT_DEDUCTION_CAP_PCT,
            'effective_date' => $asOfDate,
        ];
    }

    /**
     * Liệt kê các quy tắc & khoản cộng/trừ đang hiệu lực cho kỳ lương.
     *
     * @return array{
     *     rates: Collection<int, object>,
     *     allowances: Collection<int, object>,
     *     bonuses: Collection<int, object>,
     *     deductions: Collection<int, object>,
     *     advances: Collection<int, object>,
     *     tip_pools: Collection<int, object>
     * }
     */
    public function listPeriodEntries(string $basePeriod, int $branchId): array
    {
        $usersById = DB::table('users as u')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->select(['u.id', 'u.name', 'e.code as employee_code', 'e.full_name'])
            ->get()
            ->keyBy('id');

        $decorate = function (array $data, int $entryId, mixed $createdAt) use ($usersById): object {
            $uid = isset($data['user_id']) && $data['user_id'] !== null ? (int) $data['user_id'] : null;
            $uObj = $uid !== null ? $usersById->get($uid) : null;

            return (object) ($data + [
                'entry_id' => $entryId,
                'created_at' => $createdAt,
                'user_display_name' => $uObj ? ($uObj->full_name ?: $uObj->name) : ($uid ? 'NV#'.$uid : 'Toàn cơ sở'),
                'employee_code' => $uObj->employee_code ?? null,
            ]);
        };

        $rates = DB::table('payroll_employee_rules')
            ->where('scope', 'employee')
            ->where('branch_id', $branchId)
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $rule): object => $decorate([
                'user_id' => (int) $rule->user_id,
                'employee_id' => $rule->employee_id !== null ? (int) $rule->employee_id : null,
                'branch_id' => (int) $rule->branch_id,
                'pay_basis' => (string) $rule->pay_basis,
                'hourly_rate' => (int) $rule->hourly_rate,
                'shift_rate' => (int) $rule->shift_rate,
                'shift_rates' => json_decode((string) ($rule->shift_rates ?? '[]'), true) ?: [],
                'monthly_salary' => (int) $rule->monthly_salary,
                'standard_days' => (int) $rule->standard_days,
                'standard_hours' => (int) $rule->standard_hours,
                'monthly_proration' => (string) $rule->monthly_proration,
                'overtime_multiplier_pct' => (int) $rule->overtime_multiplier_pct,
                'effective_date' => substr((string) $rule->effective_date, 0, 10),
                'note' => $rule->note,
            ], (int) $rule->id, $rule->created_at));

        $fetch = function (string $kind, callable $periodScope) use ($branchId, $decorate): Collection {
            $query = DB::table('payroll_period_entries')
                ->where('kind', $kind)
                ->where('branch_id', $branchId)
                ->where('status', 'active')
                ->orderByDesc('id');
            $periodScope($query);

            return $query->get()->map(fn (object $entry): object => $decorate(self::entryToArray($entry), (int) $entry->id, $entry->created_at));
        };

        return [
            'rates' => $rates,
            'allowances' => $fetch('allowance', fn ($query) => $query->whereIn('period', [$basePeriod, 'all'])),
            'bonuses' => $fetch('bonus', fn ($query) => $query->where('period', $basePeriod)),
            'deductions' => $fetch('deduction', fn ($query) => $query->where('period', $basePeriod)),
            'advances' => $fetch('advance', fn ($query) => $query->where('period', '<=', $basePeriod)),
            'tip_pools' => $fetch('tip_pool', fn ($query) => $query->where('period', $basePeriod)),
        ];
    }

    /**
     * Tính tổng tạm ứng, số đã khấu trừ từ bảng lương đã duyệt/chốt và số còn phải khấu trừ (D07.08).
     *
     * @return array{total_advanced: int, total_deducted: int, remaining_advance: int}
     */
    public function advanceBalanceForUser(int $userId, int $branchId, string $upToBasePeriod): array
    {
        $totalAdvanced = (int) DB::table('payroll_period_entries')
            ->where('kind', 'advance')
            ->where('status', 'active')
            ->where('branch_id', $branchId)
            ->where('user_id', $userId)
            ->where('period', '<=', $upToBasePeriod)
            ->sum('amount');

        $deducted = (int) DB::table('payroll_items as pi')
            ->join('payroll_runs as pr', 'pr.id', '=', 'pi.payroll_run_id')
            ->where('pr.branch_id', $branchId)
            ->where('pi.user_id', $userId)
            ->whereIn('pr.status', ['approved', 'locked'])
            ->sum('pi.advance_amount');

        $remaining = max(0, $totalAdvanced - $deducted);

        return [
            'total_advanced' => $totalAdvanced,
            'total_deducted' => $deducted,
            'remaining_advance' => $remaining,
        ];
    }

    /**
     * Map a payroll_period_entries row back to the snapshot shape the payroll engine and views use.
     *
     * @return array<string, mixed>
     */
    public static function entryToArray(object $entry): array
    {
        $base = [
            'period' => (string) $entry->period,
            'branch_id' => $entry->branch_id !== null ? (int) $entry->branch_id : null,
            'user_id' => $entry->user_id !== null ? (int) $entry->user_id : null,
        ];
        $approver = fn (): array => [
            'approved_by' => $entry->approved_by !== null ? (int) $entry->approved_by : null,
            'approved_by_name' => $entry->approved_by !== null ? (string) (DB::table('users')->where('id', $entry->approved_by)->value('name') ?? 'Quản trị') : null,
        ];

        return match ($entry->kind) {
            'allowance' => $base + [
                'allowance_type' => (string) $entry->allowance_type,
                'title' => (string) $entry->title,
                'amount' => (int) $entry->amount,
                'min_shifts' => (int) $entry->min_shifts,
                'max_late_count' => $entry->max_late_count !== null ? (int) $entry->max_late_count : null,
                'note' => $entry->note,
            ],
            'bonus' => $base + ['amount' => (int) $entry->amount, 'reason' => (string) $entry->reason] + $approver(),
            'deduction' => $base + [
                'amount' => (int) $entry->amount,
                'basis' => (string) $entry->reason,
                'max_percent_cap' => (int) $entry->max_percent_cap,
            ] + $approver(),
            'advance' => $base + [
                'amount' => (int) $entry->amount,
                'note' => $entry->note,
                'advanced_at' => $entry->advanced_at !== null ? substr((string) $entry->advanced_at, 0, 10) : null,
            ],
            'tip_pool' => $base + [
                'total_amount' => (int) $entry->amount,
                'distribution_rule' => (string) $entry->distribution_rule,
                'eligible_user_ids' => array_map('intval', json_decode((string) ($entry->eligible_user_ids ?? '[]'), true) ?: []),
                'note' => $entry->note,
            ],
            default => $base + ['amount' => (int) $entry->amount],
        };
    }

    /**
     * Phân bổ tiền tip bằng phép chia nguyên + bù dư từng đồng sao cho tổng chia khớp 100% tổng tip (D07.09).
     *
     * @param  array<int, int>  $weightsByUserId  [user_id => weight >= 0]
     * @return array<int, int>  [user_id => tip_amount_vnd]
     */
    public static function allocateTipInteger(int $totalTip, array $weightsByUserId): array
    {
        if ($totalTip <= 0 || $weightsByUserId === []) {
            return array_fill_keys(array_keys($weightsByUserId), 0);
        }

        $positiveWeights = array_filter($weightsByUserId, static fn (int $w): bool => $w > 0);
        if ($positiveWeights === []) {
            // Fallback chia đều cho tất cả user trong danh sách
            $positiveWeights = array_fill_keys(array_keys($weightsByUserId), 1);
        }

        $totalWeight = array_sum($positiveWeights);
        ksort($positiveWeights);

        $shares = array_fill_keys(array_keys($weightsByUserId), 0);
        $remainders = [];

        foreach ($positiveWeights as $uid => $weight) {
            $numerator = bcmul((string) $totalTip, (string) $weight, 0);
            $baseShare = (int) bcdiv($numerator, (string) $totalWeight, 0);
            $rem = (int) bcmod($numerator, (string) $totalWeight);

            $shares[$uid] = $baseShare;
            $remainders[] = ['user_id' => $uid, 'rem' => $rem];
        }

        $leftover = $totalTip - array_sum($shares);
        if ($leftover > 0) {
            usort($remainders, static function (array $a, array $b): int {
                $cmp = $b['rem'] <=> $a['rem'];

                return $cmp !== 0 ? $cmp : ($a['user_id'] <=> $b['user_id']);
            });

            for ($i = 0; $i < $leftover && $i < count($remainders); $i++) {
                $shares[$remainders[$i]['user_id']]++;
            }
        }

        return $shares;
    }

    /**
     * @param  mixed  $rawMap
     * @return array<string, int>
     */
    private function normalizeShiftRatesMap(mixed $rawMap, ?string $rawText = null): array
    {
        $normalized = [];

        if (is_array($rawMap)) {
            foreach ($rawMap as $code => $amount) {
                $cleanCode = strtoupper(trim((string) $code));
                $intVal = (int) $amount;
                if ($cleanCode !== '' && $intVal > 0) {
                    $normalized[$cleanCode] = $intVal;
                }
            }
        }

        if (is_string($rawText) && trim($rawText) !== '') {
            $lines = preg_split('/[\r\n,;]+/', $rawText) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || ! str_contains($line, ':')) {
                    continue;
                }
                [$code, $amount] = explode(':', $line, 2);
                $cleanCode = strtoupper(trim($code));
                $intVal = (int) preg_replace('/[^0-9]/', '', $amount);
                if ($cleanCode !== '' && $intVal > 0) {
                    $normalized[$cleanCode] = $intVal;
                }
            }
        }

        ksort($normalized);

        return $normalized;
    }

    private function sumUserPeriodEntries(string $kind, string $basePeriod, int $branchId, int $userId): int
    {
        return (int) DB::table('payroll_period_entries')
            ->where('kind', $kind)
            ->where('status', 'active')
            ->where('branch_id', $branchId)
            ->where('user_id', $userId)
            ->where('period', $basePeriod)
            ->sum('amount');
    }

    /**
     * Insert one allowance / bonus / deduction / advance / tip pool row from its snapshot (D07.05..D07.09).
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function storeEntry(string $kind, array $snapshot, int $actorId): int
    {
        $text = fn (?string $value, int $length): ?string => $value !== null && trim($value) !== '' ? mb_substr(trim($value), 0, $length) : null;

        return (int) DB::table('payroll_period_entries')->insertGetId([
            'kind' => $kind,
            'period' => (string) $snapshot['period'],
            'branch_id' => $snapshot['branch_id'] ?? null,
            'user_id' => $snapshot['user_id'] ?? null,
            'amount' => (int) ($kind === 'tip_pool' ? $snapshot['total_amount'] : $snapshot['amount']),
            'allowance_type' => $snapshot['allowance_type'] ?? null,
            'title' => $text($snapshot['title'] ?? null, 120),
            'min_shifts' => (int) ($snapshot['min_shifts'] ?? 0),
            'max_late_count' => $snapshot['max_late_count'] ?? null,
            'reason' => $text($snapshot['reason'] ?? $snapshot['basis'] ?? null, 255),
            'max_percent_cap' => $snapshot['max_percent_cap'] ?? null,
            'approved_by' => $snapshot['approved_by'] ?? null,
            'distribution_rule' => $snapshot['distribution_rule'] ?? null,
            'eligible_user_ids' => isset($snapshot['eligible_user_ids']) ? json_encode(array_values($snapshot['eligible_user_ids'])) : null,
            'advanced_at' => $snapshot['advanced_at'] ?? null,
            'note' => $text($snapshot['note'] ?? null, 255),
            'status' => 'active',
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertActiveEmployeeByUserId(int $userId): object
    {
        $user = DB::table('users')->where('id', $userId)->first();
        abort_unless($user !== null, 404, 'Không tìm thấy tài khoản nhân viên.');
        abort_if(isset($user->active) && ! $user->active, 422, 'Tài khoản nhân viên đang bị khóa.');

        $emp = DB::table('employees')->where('user_id', $userId)->first();
        abort_if($emp !== null && $emp->status === 'resigned', 422, 'Nhân viên đã nghỉ việc.');

        return (object) [
            'user_id' => (int) $user->id,
            'employee_id' => $emp !== null ? (int) $emp->id : (int) $user->id,
            'branch_id' => $emp?->branch_id ?? $user->branch_id,
            'full_name' => $emp->full_name ?? $user->name,
            'hourly_rate' => (int) ($emp->hourly_rate ?? 0),
            'shift_rate' => (int) ($emp->shift_rate ?? 0),
            'monthly_salary' => (int) ($emp->monthly_salary ?? 0),
        ];
    }
}
