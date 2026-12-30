<?php

namespace Tests\Feature\D07;

use App\Domains\Management\Services\D07_Payroll\PayrollRuleService;
use App\Domains\Management\Services\D07_Payroll\PayrollService;
use App\Domains\Shared\RbacService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D07PayrollTest extends TestCase
{
    use RefreshDatabase;

    private function defaultBranchId(): int
    {
        $id = DB::table('branches')->where('is_default', true)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        return RbacService::defaultBranchId();
    }

    private function createStaffUser(string $role, int $branchId, string $name = 'Nhân viên Test', string $department = 'barista'): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);

        DB::table('employees')->insert([
            'user_id' => $user->id,
            'branch_id' => $branchId,
            'code' => 'NV-'.Str::upper(Str::random(6)),
            'full_name' => $name,
            'department' => $department,
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function createWorkShift(int $branchId, string $code, string $name, string $start = '08:00', string $end = '12:00', bool $overnight = false): int
    {
        return (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => $code,
            'name' => $name,
            'start_time' => $start,
            'end_time' => $end,
            'overnight' => $overnight,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function recordAttendanceViaD06(
        User $staff,
        User $manager,
        int $branchId,
        int $shiftId,
        string $workDate,
        string $checkInTime,
        string $checkOutTime,
        bool $confirmOvertime = false
    ): int {
        DB::table('work_schedules')->insert([
            'user_id' => $staff->id,
            'work_shift_id' => $shiftId,
            'branch_id' => $branchId,
            'work_date' => $workDate,
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travelTo(CarbonImmutable::parse($checkInTime, 'Asia/Ho_Chi_Minh'));
        $this->actingAs($staff)->postJson('/mgmt/d06/attendance/check-in')->assertCreated();

        $this->travelTo(CarbonImmutable::parse($checkOutTime, 'Asia/Ho_Chi_Minh'));
        $co = $this->actingAs($staff)->postJson('/mgmt/d06/attendance/check-out')->assertOk();
        $attId = (int) $co->json('data.id');

        if ($confirmOvertime) {
            $this->actingAs($manager)->postJson("/mgmt/d06/attendance/{$attId}/overtime/confirm", [
                'decision' => 'confirm',
                'reason' => 'Xác nhận tăng ca hợp lệ cho kỳ lương',
            ])->assertOk();
        }

        $this->travelBack();

        return $attId;
    }

    public function test_d07_srs_acceptance_full_lifecycle_hourly_ot_bonus_advance_lock_supplement_partial_pay_and_cashbook_once(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán An Nam', 'management');
        $accountant = $this->createStaffUser('accountant', $branchId, 'Kế toán Lan', 'accountant');
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý Bình', 'management');
        $barista = $this->createStaffUser('barista', $branchId, 'Pha chế Tâm', 'barista');
        $otherStaff = $this->createStaffUser('waiter', $branchId, 'Phục vụ Tú', 'waiter');

        // Khi chưa có bảng lương phải hiển thị "Chưa có dữ liệu"
        $this->actingAs($accountant)->get('/mgmt/d07')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu');

        // 1) Tạo dữ liệu chấm công thật qua luồng D06: 4h công chuẩn (240p) + 2h tăng ca đã xác nhận (120p)
        $shiftId = $this->createWorkShift($branchId, 'CA-SANG-D07', 'Ca sáng', '08:00', '12:00');
        $this->recordAttendanceViaD06(
            $barista,
            $manager,
            $branchId,
            $shiftId,
            '2026-12-03',
            '2026-12-03 08:00:00',
            '2026-12-03 14:00:00',
            confirmOvertime: true
        );

        // 2) Cấu hình lương giờ = 30.000 đ, hệ số OT = 150% (1.5x), hiệu lực 2026-12-01
        // Và cấu hình lương tương lai 2027-01-01 = 50.000 đ để kiểm tra không áp dụng nhầm vào kỳ 2026-12
        $this->actingAs($accountant)->postJson('/mgmt/d07/rules/rates', [
            'request_key' => (string) Str::uuid(),
            'user_id' => $barista->id,
            'pay_basis' => 'hourly',
            'hourly_rate' => 30000,
            'overtime_multiplier_pct' => 150,
            'effective_date' => '2026-12-01',
        ])->assertCreated();

        $this->actingAs($accountant)->postJson('/mgmt/d07/rules/rates', [
            'request_key' => (string) Str::uuid(),
            'user_id' => $barista->id,
            'pay_basis' => 'hourly',
            'hourly_rate' => 50000,
            'overtime_multiplier_pct' => 200,
            'effective_date' => '2027-01-01',
        ])->assertCreated();

        // Thêm phụ cấp 50.000 đ (điều kiện >= 1 ca), thưởng 100.000 đ, tạm ứng 100.000 đ
        $this->actingAs($accountant)->postJson('/mgmt/d07/rules/allowances', [
            'request_key' => (string) Str::uuid(),
            'period' => '2026-12',
            'branch_id' => $branchId,
            'user_id' => $barista->id,
            'allowance_type' => 'meal',
            'title' => 'Phụ cấp ăn ca',
            'amount' => 50000,
            'min_shifts' => 1,
        ])->assertCreated();

        $this->actingAs($accountant)->postJson('/mgmt/d07/rules/bonuses', [
            'request_key' => (string) Str::uuid(),
            'period' => '2026-12',
            'branch_id' => $branchId,
            'user_id' => $barista->id,
            'amount' => 100000,
            'reason' => 'Thưởng hiệu suất tháng 12',
        ])->assertCreated();

        $this->actingAs($accountant)->postJson('/mgmt/d07/rules/advances', [
            'request_key' => (string) Str::uuid(),
            'period' => '2026-12',
            'branch_id' => $branchId,
            'user_id' => $barista->id,
            'amount' => 100000,
            'note' => 'Tạm ứng giữa tháng 12',
        ])->assertCreated();

        // 3) Tạo bảng lương nháp (kỳ 2026-12) với idempotency key
        // Tính toán kỳ vọng:
        // - base = 240p * 30.000 / 60 = 120.000 đ
        // - ot = 120p * 30.000 * 150 / 6000 = 90.000 đ
        // - allowance = 50.000 đ, bonus = 100.000 đ -> gross = 360.000 đ
        // - advance = 100.000 đ -> net = 260.000 đ, paid = 0 đ
        $createKey = (string) Str::uuid();
        $createPayload = [
            'request_key' => $createKey,
            'period' => '2026-12',
            'branch_id' => $branchId,
            'note' => 'Bảng lương tháng 12/2026',
        ];
        $runRes = $this->actingAs($accountant)->postJson('/mgmt/d07/runs', $createPayload)->assertCreated();
        $runId = (int) $runRes->json('data.id');

        $runRes->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.total_gross', 360000)
            ->assertJsonPath('data.total_net', 260000)
            ->assertJsonPath('data.total_paid', 0);

        $item = collect($runRes->json('data.items'))->firstWhere('user_id', $barista->id);
        $this->assertNotNull($item);
        $this->assertSame(240, $item['worked_minutes']);
        $this->assertSame(120, $item['overtime_minutes']);
        $this->assertSame(120000, $item['base_amount']);
        $this->assertSame(90000, $item['overtime_amount']);
        $this->assertSame(50000, $item['allowance_amount']);
        $this->assertSame(100000, $item['bonus_amount']);
        $this->assertSame(100000, $item['advance_amount']);
        $this->assertSame(260000, $item['net_amount']);
        $this->assertSame(0, $item['paid_amount']);

        // Replay cùng request_key không tạo trùng
        $this->actingAs($accountant)->postJson('/mgmt/d07/runs', $createPayload)->assertCreated();
        $this->assertSame(1, DB::table('payroll_runs')->where('period', '2026-12')->where('branch_id', $branchId)->count());

        // Chặn tạo trùng bảng lương chính thức cùng kỳ/chi nhánh với key khác -> 409
        $this->actingAs($accountant)->postJson('/mgmt/d07/runs', [
            'request_key' => (string) Str::uuid(),
            'period' => '2026-12',
            'branch_id' => $branchId,
        ])->assertStatus(409);

        // Chưa duyệt: nhân viên chưa xem được phiếu lương nháp -> 403
        $this->actingAs($barista)->get("/mgmt/d07/runs/{$runId}/payslips/{$barista->id}")->assertForbidden();

        // 4) Phê duyệt -> Chốt cứng; kiểm tra tính/chốt KHÔNG đánh dấu là đã trả (paid_amount = 0)
        $this->actingAs($owner)->postJson("/mgmt/d07/runs/{$runId}/approve", [
            'note' => 'Đã đối chiếu công và thưởng',
        ])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.total_paid', 0);

        $this->actingAs($owner)->postJson("/mgmt/d07/runs/{$runId}/lock", [
            'note' => 'Chốt cứng kỳ lương 12/2026',
        ])->assertOk()
            ->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.total_paid', 0);

        $this->assertDatabaseHas('payroll_items', [
            'payroll_run_id' => $runId,
            'user_id' => $barista->id,
            'paid_amount' => 0,
        ]);

        // Bảng đã chốt KHÔNG cho sửa / tính lại -> 409
        $this->actingAs($owner)->postJson("/mgmt/d07/runs/{$runId}/recalculate")->assertStatus(409);

        // 5) Trả lương một phần 100.000 đ + kiểm tra sổ quỹ finance_cash_book có ĐÚNG 1 dòng + replay idempotency không nhân đôi
        $payKey1 = (string) Str::uuid();
        $payPayload1 = [
            'request_key' => $payKey1,
            'user_id' => $barista->id,
            'amount' => 100000,
            'method' => 'cash',
            'note' => 'Trả lương đợt 1 tiền mặt',
        ];

        $payRes1 = $this->actingAs($accountant)->postJson("/mgmt/d07/runs/{$runId}/pay", $payPayload1)->assertCreated();
        $paymentId1 = (int) $payRes1->json('data.payment_id');
        $payRes1->assertJsonPath('data.paid_amount', 100000)
            ->assertJsonPath('data.remaining_amount', 160000);

        $this->assertSame(1, DB::table('salary_payments')->count());
        $this->assertSame(1, DB::table('finance_vouchers')->where('source_key', 'd07:salary-payment:'.$paymentId1)->count());
        $this->assertSame(1, DB::table('finance_cash_book')->where('source_key', 'voucher:d07:salary-payment:'.$paymentId1)->count());
        $this->assertSame(1, DB::table('finance_cash_book')->count());

        // Replay cùng request_key + cùng payload -> KHÔNG tạo thêm payment hay dòng sổ quỹ!
        // Gửi lại sau vài giây vẫn là cùng một lần trả; cùng khóa mà đổi số tiền thì bị chặn.
        $this->travel(5)->seconds();
        $this->actingAs($accountant)->postJson("/mgmt/d07/runs/{$runId}/pay", $payPayload1)->assertCreated()
            ->assertJsonPath('data.payment_id', $paymentId1);
        $this->postJson("/mgmt/d07/runs/{$runId}/pay", ['amount' => 90000] + $payPayload1)->assertStatus(409);
        // Giờ trả chỉ có khoảng trắng cũng là "không chọn giờ", kể cả khi dịch vụ được gọi thẳng (không qua form).
        $direct = app(PayrollService::class)->recordPayment($runId, (int) $payPayload1['user_id'], ['paid_at' => '   '] + $payPayload1, (string) $payPayload1['request_key'], (int) $accountant->id);
        $this->assertSame($paymentId1, $direct['payment_id']);
        $this->assertTrue($direct['_replayed']);
        $this->travelBack();
        $this->assertSame(1, DB::table('salary_payments')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->count());

        // Cùng request_key khác payload -> 409
        $this->actingAs($accountant)->postJson("/mgmt/d07/runs/{$runId}/pay", [
            'request_key' => $payKey1,
            'user_id' => $barista->id,
            'amount' => 150000,
            'method' => 'cash',
        ])->assertStatus(409);

        // Chặn trả vượt quá số còn lại (170.000 > 160.000) -> 422
        $this->actingAs($accountant)->postJson("/mgmt/d07/runs/{$runId}/pay", [
            'request_key' => (string) Str::uuid(),
            'user_id' => $barista->id,
            'amount' => 170000,
            'method' => 'transfer',
        ])->assertStatus(422);

        // Trả tiếp phần còn lại 160.000 đ qua chuyển khoản
        $payRes2 = $this->actingAs($accountant)->postJson("/mgmt/d07/runs/{$runId}/pay", [
            'request_key' => (string) Str::uuid(),
            'user_id' => $barista->id,
            'amount' => 160000,
            'method' => 'transfer',
            'note' => 'Trả nốt phần còn lại qua ngân hàng',
        ])->assertCreated();
        $payRes2->assertJsonPath('data.paid_amount', 260000)
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.run_total_paid', 260000);

        $this->assertSame(2, DB::table('salary_payments')->count());
        $this->assertSame(2, DB::table('finance_cash_book')->count());

        // 6) Tạo kỳ bổ sung sau chốt (thưởng bổ sung 80.000 đ -> kỳ 2026-12#S1 chỉ tính phần chênh lệch 80.000 đ)
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/bonuses', [
            'request_key' => (string) Str::uuid(),
            'period' => '2026-12',
            'branch_id' => $branchId,
            'user_id' => $barista->id,
            'amount' => 80000,
            'reason' => 'Thưởng bổ sung sau chốt kỳ',
        ])->assertCreated();

        $supRes = $this->actingAs($owner)->postJson('/mgmt/d07/runs', [
            'request_key' => (string) Str::uuid(),
            'period' => '2026-12',
            'branch_id' => $branchId,
            'is_supplement' => true,
            'note' => 'Kỳ bổ sung thưởng tháng 12',
        ])->assertCreated();

        $supRes->assertJsonPath('data.period', '2026-12#S1')
            ->assertJsonPath('data.total_gross', 80000)
            ->assertJsonPath('data.total_net', 80000);

        // 7) Kiểm tra phiếu lương cá nhân (D07.16): chính chủ, owner, accountant xem được; nhân viên khác -> 403
        $this->actingAs($barista)->get('/mgmt/d07/my-payslips')->assertOk()->assertSee('2026-12');
        $this->actingAs($barista)->get("/mgmt/d07/runs/{$runId}/payslips/{$barista->id}")->assertOk()->assertSee('260.000');
        $this->actingAs($owner)->get("/mgmt/d07/runs/{$runId}/payslips/{$barista->id}")->assertOk();
        $this->actingAs($accountant)->get("/mgmt/d07/runs/{$runId}/payslips/{$barista->id}")->assertOk();
        $this->actingAs($otherStaff)->get("/mgmt/d07/runs/{$runId}/payslips/{$barista->id}")->assertForbidden();

        // 8) Kiểm tra tra cứu lịch sử trả lương (D07.17) & xuất CSV (D07.18)
        $this->actingAs($accountant)->get('/mgmt/d07/history?period=2026-12')
            ->assertOk()
            ->assertSee('Pha chế Tâm')
            ->assertSee('260.000');

        $csvRes = $this->actingAs($accountant)->get("/mgmt/d07/runs/{$runId}/export");
        $csvRes->assertOk();
        $csv = $csvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Pha chế Tâm', $csv);
        $this->assertStringContainsString('260000', $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd07.payroll_exported', 'subject_id' => $runId]);
    }

    public function test_d07_02_03_05_07_09_10_shift_monthly_allowances_deduction_cap_tip_split_and_warnings(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán', 'management');
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý', 'management');
        $staffShift = $this->createStaffUser('barista', $branchId, 'Nhân viên Lương Ca', 'barista');
        $staffMonthly = $this->createStaffUser('cashier', $branchId, 'Nhân viên Lương Tháng', 'cashier');
        $staffWaiter = $this->createStaffUser('waiter', $branchId, '=Phục vụ Công thức', 'waiter');

        $dayShiftId = $this->createWorkShift($branchId, 'CA-NGAY', 'Ca ngày', '08:00', '12:00');
        $nightShiftId = $this->createWorkShift($branchId, 'CA-DEM-D07', 'Ca đêm', '22:00', '02:00', overnight: true);

        // Nhân viên lương ca: làm 1 ca ngày (120k) + 1 ca đêm (160k) = 280.000 đ
        $this->recordAttendanceViaD06($staffShift, $manager, $branchId, $dayShiftId, '2026-12-02', '2026-12-02 08:00:00', '2026-12-02 12:00:00');
        $this->recordAttendanceViaD06($staffShift, $manager, $branchId, $nightShiftId, '2026-12-03', '2026-12-03 22:00:00', '2026-12-04 02:00:00');

        // Nhân viên lương tháng: làm 13 ngày trong chuẩn 26 ngày, lương tháng 5.200.000 đ -> 2.600.000 đ
        for ($d = 1; $d <= 13; $d++) {
            $date = sprintf('2026-12-%02d', $d);
            $this->recordAttendanceViaD06($staffMonthly, $manager, $branchId, $dayShiftId, $date, $date.' 08:00:00', $date.' 12:00:00');
        }

        // Nhân viên phục vụ: có 1 ca chưa checkout + 1 yêu cầu điều chỉnh pending -> phát cảnh báo D07.10
        $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'Asia/Ho_Chi_Minh'));
        $ciRes = $this->actingAs($staffWaiter)->postJson('/mgmt/d06/attendance/check-in')->assertCreated();
        $openAttId = (int) $ciRes->json('data.id');
        $this->travelBack();

        $this->actingAs($staffWaiter)->postJson('/mgmt/d06/attendance/adjustments', [
            'attendance_record_id' => $openAttId,
            'proposed_check_in_at' => '2026-12-05 08:00:00',
            'proposed_check_out_at' => '2026-12-05 12:00:00',
            'reason' => 'Quên check-out ca sáng ngày 05/12',
        ])->assertCreated();

        // Thiết lập lương ca theo mã ca (D07.02) & lương tháng (D07.03)
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/rates', [
            'user_id' => $staffShift->id,
            'pay_basis' => 'shift',
            'shift_rate' => 120000,
            'shift_rates' => ['CA-DEM-D07' => 160000],
            'effective_date' => '2026-12-01',
        ])->assertCreated();

        $this->actingAs($owner)->postJson('/mgmt/d07/rules/rates', [
            'user_id' => $staffMonthly->id,
            'pay_basis' => 'monthly',
            'monthly_salary' => 5200000,
            'standard_days' => 26,
            'monthly_proration' => 'days',
            'effective_date' => '2026-12-01',
        ])->assertCreated();

        // Phụ cấp chuyên cần yêu cầu tối thiểu 5 ca: staffMonthly (13 ca) ĐƯỢC hưởng, staffShift (2 ca) KHÔNG được hưởng
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/allowances', [
            'period' => '2026-12',
            'branch_id' => $branchId,
            'allowance_type' => 'diligence',
            'title' => 'Chuyên cần >= 5 ca',
            'amount' => 200000,
            'min_shifts' => 5,
        ])->assertCreated();

        // Khấu trừ vượt trần % cho phép -> chặn 422 (D07.07)
        // staffShift thu nhập 280.000 đ, trần 30% = 84.000 đ -> gửi 100.000 đ phải trả 422!
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/deductions', [
            'period' => '2026-12',
            'branch_id' => $branchId,
            'user_id' => $staffShift->id,
            'amount' => 100000,
            'basis' => 'Làm vỡ bình pha chế',
            'max_percent_cap' => 30,
        ])->assertStatus(422);

        // Khấu trừ hợp lệ 50.000 đ (<= 84.000 đ) -> thành công
        $this->actingAs($owner)->postJson('/mgmt/d07/rules/deductions', [
            'period' => '2026-12',
            'branch_id' => $branchId,
            'user_id' => $staffShift->id,
            'amount' => 50000,
            'basis' => 'Khấu trừ hợp lệ trong giới hạn 30%',
            'max_percent_cap' => 30,
        ])->assertCreated();

        // Chia đều tiền tip 100.000 đ cho 3 người (D07.09): kiểm tra phép chia nguyên + bù dư từng đồng
        $alloc = PayrollRuleService::allocateTipInteger(100000, [
            $staffShift->id => 1,
            $staffMonthly->id => 1,
            $staffWaiter->id => 1,
        ]);
        $this->assertSame(100000, array_sum($alloc));
        $this->assertSame(33334, min($alloc) + 1);

        $this->actingAs($owner)->postJson('/mgmt/d07/rules/tips', [
            'period' => '2026-12',
            'branch_id' => $branchId,
            'total_amount' => 100000,
            'distribution_rule' => 'equal',
            'eligible_user_ids' => [$staffShift->id, $staffMonthly->id, $staffWaiter->id],
        ])->assertCreated();

        // Kiểm tra cảnh báo thiếu dữ liệu tại màn preview D07.10
        $previewRes = $this->actingAs($owner)->getJson("/mgmt/d07/runs/create?period=2026-12&branch_id={$branchId}")->assertOk();
        $warnings = collect($previewRes->json('warnings'));
        $this->assertTrue($warnings->contains('type', 'unclosed_checkout'));
        $this->assertTrue($warnings->contains('type', 'adjustment_pending'));

        // Tạo bảng lương nháp
        $runRes = $this->actingAs($owner)->postJson('/mgmt/d07/runs', [
            'period' => '2026-12',
            'branch_id' => $branchId,
        ])->assertCreated();

        $runId = (int) $runRes->json('data.id');
        $items = collect($runRes->json('data.items'))->keyBy('user_id');

        // Kiểm tra staffShift: base = 280.000, allowance = 0, deduction = 50.000, tip = 33.334 (hoặc 33.333)
        $shiftItem = $items->get($staffShift->id);
        $this->assertSame(280000, $shiftItem['base_amount']);
        $this->assertSame(0, $shiftItem['allowance_amount']);
        $this->assertSame(50000, $shiftItem['deduction_amount']);

        // Kiểm tra staffMonthly: base = 2.600.000, allowance = 200.000
        $monthItem = $items->get($staffMonthly->id);
        $this->assertSame(2600000, $monthItem['base_amount']);
        $this->assertSame(200000, $monthItem['allowance_amount']);

        // Tổng tip chia khớp chính xác 100.000 đ
        $this->assertSame(100000, $items->sum('tip_amount'));

        // Kiểm tra chống CSV formula injection khi xuất file (=Phục vụ Công thức -> '=Phục vụ Công thức)
        $csvRes = $this->actingAs($owner)->get("/mgmt/d07/runs/{$runId}/export")->assertOk();
        $this->assertStringContainsString("'=Phục vụ Công thức", $csvRes->streamedContent());
    }

    public function test_d07_rbac_403_blocks_non_payroll_roles_and_allows_owner_and_accountant(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán', 'management');
        $accountant = $this->createStaffUser('accountant', $branchId, 'Kế toán', 'accountant');
        $worker = $this->createStaffUser('barista', $branchId, 'Pha chế', 'barista');

        $shiftId = $this->createWorkShift($branchId, 'CA-RBAC-D07', 'Ca RBAC');
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý', 'management');
        $this->recordAttendanceViaD06($worker, $manager, $branchId, $shiftId, '2026-12-10', '2026-12-10 08:00:00', '2026-12-10 12:00:00');

        $this->actingAs($owner)->postJson('/mgmt/d07/rules/rates', [
            'user_id' => $worker->id,
            'pay_basis' => 'hourly',
            'hourly_rate' => 30000,
            'effective_date' => '2026-12-01',
        ])->assertCreated();

        $runRes = $this->actingAs($accountant)->postJson('/mgmt/d07/runs', [
            'period' => '2026-12',
            'branch_id' => $branchId,
        ])->assertCreated();
        $runId = (int) $runRes->json('data.id');

        $this->actingAs($accountant)->postJson("/mgmt/d07/runs/{$runId}/approve")->assertOk();

        // Owner & Accountant truy cập đầy đủ
        $this->actingAs($owner)->get('/mgmt/d07')->assertOk();
        $this->actingAs($accountant)->get('/mgmt/d07/rules')->assertOk();
        $this->actingAs($accountant)->get("/mgmt/d07/runs/{$runId}")->assertOk();
        $this->actingAs($accountant)->get('/mgmt/d07/history')->assertOk();

        // Toàn bộ 6 vai trò không có payroll.manage bị chặn 403 trên mọi endpoint quản lý tiền lương
        foreach (['manager', 'warehouse', 'cashier', 'waiter', 'barista', 'marketing'] as $role) {
            $actor = $role === 'manager'
                ? $manager
                : $this->createStaffUser($role, $branchId, "Nhân sự {$role}", 'waiter');

            $this->actingAs($actor)->get('/mgmt/d07')->assertForbidden();
            $this->actingAs($actor)->get('/mgmt/d07/runs/create')->assertForbidden();
            $this->actingAs($actor)->get('/mgmt/d07/rules')->assertForbidden();
            $this->actingAs($actor)->get('/mgmt/d07/history')->assertForbidden();
            $this->actingAs($actor)->get("/mgmt/d07/runs/{$runId}")->assertForbidden();
            $this->actingAs($actor)->get("/mgmt/d07/runs/{$runId}/export")->assertForbidden();
            $this->actingAs($actor)->get("/mgmt/d07/runs/{$runId}/payslips/{$worker->id}")->assertForbidden();

            $this->actingAs($actor)->postJson('/mgmt/d07/runs', [
                'period' => '2026-11',
                'branch_id' => $branchId,
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/rates', [
                'user_id' => $worker->id,
                'pay_basis' => 'hourly',
                'hourly_rate' => 40000,
                'effective_date' => '2026-12-01',
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/overtime-policy', [
                'overtime_multiplier_pct' => 150,
                'standard_days' => 26,
                'standard_hours' => 208,
                'deduction_cap_pct' => 30,
                'effective_date' => '2026-12-01',
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/allowances', [
                'period' => '2026-12',
                'allowance_type' => 'meal',
                'title' => 'Phụ cấp lậu',
                'amount' => 10000,
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/bonuses', [
                'period' => '2026-12',
                'user_id' => $worker->id,
                'amount' => 10000,
                'reason' => 'Thưởng lậu',
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/deductions', [
                'period' => '2026-12',
                'user_id' => $worker->id,
                'amount' => 1000,
                'basis' => 'Trừ lậu',
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/advances', [
                'period' => '2026-12',
                'user_id' => $worker->id,
                'amount' => 10000,
            ])->assertForbidden();
            $this->actingAs($actor)->postJson('/mgmt/d07/rules/tips', [
                'period' => '2026-12',
                'total_amount' => 10000,
                'distribution_rule' => 'equal',
            ])->assertForbidden();
            $this->actingAs($actor)->postJson("/mgmt/d07/runs/{$runId}/recalculate")->assertForbidden();
            $this->actingAs($actor)->postJson("/mgmt/d07/runs/{$runId}/approve")->assertForbidden();
            $this->actingAs($actor)->postJson("/mgmt/d07/runs/{$runId}/lock")->assertForbidden();
            $this->actingAs($actor)->postJson("/mgmt/d07/runs/{$runId}/pay", [
                'user_id' => $worker->id,
                'amount' => 10000,
                'method' => 'cash',
            ])->assertForbidden();

            // Nhưng mọi nhân viên active vẫn được truy cập danh sách phiếu lương cá nhân của chính mình
            $this->actingAs($actor)->get('/mgmt/d07/my-payslips')->assertOk();
        }
    }

    public function test_staff_accounts_without_a_branch_are_paid_at_the_default_branch(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán', 'management');
        $newcomer = User::factory()->create(['name' => 'Nhân viên chưa gắn cơ sở', 'role' => 'cashier', 'branch_id' => null, 'active' => true]);
        $otherBranchId = (int) DB::table('branches')->insertGetId(['name' => 'Cơ sở hai', 'code' => 'CS2', 'timezone' => 'Asia/Ho_Chi_Minh', 'active' => true, 'is_default' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->get('/mgmt/d07/rules')->assertOk()->assertSee($newcomer->name);
        $this->get("/mgmt/d06?branch_id={$branchId}")->assertOk()->assertSee($newcomer->name);

        $this->postJson('/mgmt/d07/rules/bonuses', ['period' => '2026-12', 'branch_id' => $branchId, 'user_id' => $newcomer->id, 'amount' => 100000, 'reason' => 'Thưởng lễ'])->assertCreated();
        $items = collect($this->postJson('/mgmt/d07/runs', ['period' => '2026-12', 'branch_id' => $branchId])->assertCreated()->json('data.items'));
        $this->assertContains($newcomer->id, $items->pluck('user_id')->all());

        $this->get("/mgmt/d07/rules?branch_id={$otherBranchId}")->assertOk()->assertDontSee($newcomer->name);
    }
}
