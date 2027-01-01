<?php

namespace App\Domains\Management\Services\D07_Payroll;

use App\Domains\Shared\AuditService;
use App\Support\DailyWarning;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Bảng lương tự lập (D07.11, D07.12): mỗi tháng máy mở một bản nháp từ giờ chấm công rồi giữ cho nó khớp với giờ công,
 * mức lương và các khoản cộng trừ hiện có. Máy chỉ động vào bản nháp; duyệt, chốt và trả lương vẫn do người làm.
 */
final class PayrollAutoService
{
    public const SETTING = 'payroll_auto';

    private const NOTE = 'Máy tự lập từ giờ chấm công';

    public function __construct(
        private readonly PayrollService $payroll,
    ) {}

    /**
     * @return array{from: string, by: int}|null Tháng đầu tiên được tự lập và người đã bật; null khi đang tắt.
     */
    public function setting(): ?array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::SETTING)->value('value'), true);
        $from = is_array($saved) ? (string) ($saved['from'] ?? '') : '';
        $by = is_array($saved) ? (int) ($saved['by'] ?? 0) : 0;

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from) === 1 && $by > 0 ? ['from' => $from, 'by' => $by] : null;
    }

    /**
     * Bật từ tháng này; bảng lương của các tháng trước đó không bao giờ được tự tạo.
     */
    public function turnOn(int $actorId): void
    {
        if ($this->setting() !== null) {
            return;
        }
        $from = now()->format('Y-m');
        DB::table('settings')->updateOrInsert(['key' => self::SETTING], [
            'value' => json_encode(['from' => $from, 'by' => $actorId]), 'updated_at' => now(), 'created_at' => now(),
        ]);
        AuditService::record('d07.auto_payroll_on', 'setting', 0, ['from' => $from], actorId: $actorId);
    }

    public function turnOff(int $actorId): void
    {
        $setting = $this->setting();
        if ($setting === null) {
            return;
        }
        DB::table('settings')->where('key', self::SETTING)->delete();
        AuditService::record('d07.auto_payroll_off', 'setting', 0, ['from' => $setting['from']], actorId: $actorId);
    }

    /**
     * Bảng này có đang được máy giữ cập nhật không.
     */
    public function keeps(object $run): bool
    {
        $setting = $this->setting();

        return $setting !== null && $run->status === 'draft' && $this->covers($setting['from'], (string) $run->period);
    }

    /**
     * Mỗi cơ sở xử lý riêng từng tháng: một bảng vướng lỗi không chặn các bảng còn lại.
     *
     * @return array{created: int, updated: int, problems: list<array{branch_id: int, period: string, message: string}>}
     */
    public function refresh(): array
    {
        $result = ['created' => 0, 'updated' => 0, 'problems' => []];
        $setting = $this->setting();
        if ($setting === null) {
            return $result;
        }

        foreach (DB::table('branches')->where('active', true)->orderBy('id')->get(['id', 'name']) as $branch) {
            foreach ($this->openMonths($setting['from'], (int) $branch->id) as $month) {
                try {
                    $outcome = $this->payroll->keepDraftCurrent($month, (int) $branch->id, $setting['by'], self::NOTE);
                    if (isset($result[$outcome])) {
                        $result[$outcome]++;
                    }
                } catch (Throwable $exception) {
                    $result['problems'][] = [
                        'branch_id' => (int) $branch->id,
                        'period' => $month,
                        'message' => $branch->name.', '.PayrollRuleService::monthLabel($month).': '.($exception instanceof HttpExceptionInterface
                            ? $exception->getMessage()
                            : 'máy gặp lỗi khi tính, chi tiết nằm trong nhật ký lỗi.'),
                    ];
                    DailyWarning::write('d07:auto:'.$branch->id.':'.$month, 'Chưa tự cập nhật được bảng lương', $exception, [
                        'branch_id' => (int) $branch->id,
                        'period' => $month,
                    ]);
                }
            }
        }

        return $result;
    }

    /**
     * Tháng này, tháng trước (giờ công hay được sửa vào đầu tháng sau) và những bản nháp cũ hơn còn chờ duyệt.
     *
     * @return list<string>
     */
    private function openMonths(string $from, int $branchId): array
    {
        $waiting = DB::table('payroll_runs')->where('branch_id', $branchId)->where('status', 'draft')->pluck('period')->all();

        return collect([now()->format('Y-m'), now()->startOfMonth()->subMonth()->format('Y-m'), ...$waiting])
            ->filter(fn (string $month): bool => $this->covers($from, $month))
            ->unique()->sort()->values()->all();
    }

    /**
     * Bảng bổ sung (kỳ có dấu #) là khoản chênh lệch do người lập, máy không tự sửa.
     */
    private function covers(string $from, string $period): bool
    {
        return ! str_contains($period, '#') && $period >= $from && $period <= now()->format('Y-m');
    }
}
