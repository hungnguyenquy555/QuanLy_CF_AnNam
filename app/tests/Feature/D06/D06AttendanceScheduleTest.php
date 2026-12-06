<?php

namespace Tests\Feature\D06;

use App\Domains\Shared\RbacService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class D06AttendanceScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function createBranch(string $name = 'An Nam Cafe - Chính', string $code = 'MAIN', bool $default = true): int
    {
        $existingId = DB::table('branches')->where('code', $code)->value('id');
        if ($existingId !== null) {
            return (int) $existingId;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => $name,
            'code' => $code,
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => $default,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

    public function test_d06_01_02_shift_templates_overnight_22h_to_02h_equals_240_minutes_before_break_and_separate_from_cash_shifts(): void
    {
        $branchId = $this->createBranch();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán', 'management');

        $key = (string) Str::uuid();
        $payload = [
            'request_key' => $key,
            'code' => 'CA-DEM',
            'name' => 'Ca đêm 22h–02h',
            'branch_id' => $branchId,
            'start_time' => '22:00',
            'end_time' => '02:00',
            'break_minutes' => 0,
        ];

        $res = $this->actingAs($owner)->postJson('/mgmt/d06/shifts', $payload);
        $res->assertCreated()
            ->assertJsonPath('data.code', 'CA-DEM')
            ->assertJsonPath('data.overnight', true)
            ->assertJsonPath('data.gross_minutes', 240)
            ->assertJsonPath('data.net_minutes', 240);

        // Idempotency replay & conflict
        $this->actingAs($owner)->postJson('/mgmt/d06/shifts', $payload)->assertCreated();
        $this->assertSame(1, DB::table('work_shifts')->where('code', 'CA-DEM')->count());

        $this->actingAs($owner)->postJson('/mgmt/d06/shifts', [
            'request_key' => $key,
            'code' => 'CA-DEM',
            'name' => 'Ca đêm khác dữ liệu',
            'branch_id' => $branchId,
            'start_time' => '22:00',
            'end_time' => '03:00',
            'break_minutes' => 0,
        ])->assertStatus(409);

        // Tách biệt hoàn toàn với cash_shifts
        $this->assertSame(0, DB::table('cash_shifts')->count());

        $shiftId = (int) DB::table('work_shifts')->where('code', 'CA-DEM')->value('id');

        // Cập nhật có nghỉ giữa ca 30 phút -> 240p trước nghỉ, 210p sau nghỉ
        $this->actingAs($owner)->postJson("/mgmt/d06/shifts/{$shiftId}", [
            'code' => 'CA-DEM',
            'name' => 'Ca đêm 22h–02h (Nghỉ 30p)',
            'branch_id' => $branchId,
            'start_time' => '22:00',
            'end_time' => '02:00',
            'overnight' => true,
            'break_minutes' => 30,
        ])->assertOk()
            ->assertJsonPath('data.gross_minutes', 240)
            ->assertJsonPath('data.break_minutes', 30)
            ->assertJsonPath('data.net_minutes', 210);

        // Từ chối khi khai báo end_time < start_time nhưng cố tình tắt overnight = false
        $this->actingAs($owner)->postJson('/mgmt/d06/shifts', [
            'name' => 'Ca sai quy tắc',
            'branch_id' => $branchId,
            'start_time' => '22:00',
            'end_time' => '02:00',
            'overnight' => false,
            'break_minutes' => 0,
        ])->assertStatus(422);

        $this->actingAs($owner)->get('/mgmt/d06/shifts')->assertOk()->assertSee('Ca đêm 22h–02h');
    }

    public function test_d06_03_schedule_assignment_blocks_overnight_overlap_422_and_supports_idempotency(): void
    {
        $branchId = $this->createBranch();
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý', 'management');
        $barista = $this->createStaffUser('barista', $branchId, 'Pha chế Lan', 'barista');

        $nightShiftId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'CA-2202',
            'name' => 'Ca đêm',
            'start_time' => '22:00',
            'end_time' => '02:00',
            'overnight' => true,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $earlyMorningOverlapId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'CA-0105',
            'name' => 'Ca rạng sáng',
            'start_time' => '01:00',
            'end_time' => '05:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $nextMorningValidId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'CA-0206',
            'name' => 'Ca nối tiếp',
            'start_time' => '02:00',
            'end_time' => '06:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignKey = (string) Str::uuid();
        $assignPayload = [
            'request_key' => $assignKey,
            'user_id' => $barista->id,
            'work_shift_id' => $nightShiftId,
            'work_date' => '2026-12-01',
            'status' => 'scheduled',
        ];

        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', $assignPayload)->assertCreated();
        // Idempotent replay
        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', $assignPayload)->assertCreated();
        $this->assertSame(1, DB::table('work_schedules')->where('user_id', $barista->id)->count());

        // Trùng trực tiếp cùng ngày
        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', [
            'user_id' => $barista->id,
            'work_shift_id' => $nightShiftId,
            'work_date' => '2026-12-01',
        ])->assertStatus(422);

        // Ca qua ngày 22:00 01/12 -> 02:00 02/12 chạm ca 01:00–05:00 ngày 02/12 -> 422!
        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', [
            'user_id' => $barista->id,
            'work_shift_id' => $earlyMorningOverlapId,
            'work_date' => '2026-12-02',
        ])->assertStatus(422);

        // Ca nối tiếp đúng mốc 02:00 -> 06:00 ngày 02/12 -> hợp lệ (201)
        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', [
            'user_id' => $barista->id,
            'work_shift_id' => $nextMorningValidId,
            'work_date' => '2026-12-02',
        ])->assertCreated();
    }

    public function test_d06_04_to_08_calendar_views_copy_schedule_and_staff_self_registration(): void
    {
        $branchId = $this->createBranch();
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý', 'management');
        $waiter = $this->createStaffUser('waiter', $branchId, 'Phục vụ Minh', 'waiter');
        $cashier = $this->createStaffUser('cashier', $branchId, 'Thu ngân Hà', 'cashier');

        $morningId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'CA-SANG',
            'name' => 'Ca sáng',
            'start_time' => '07:00',
            'end_time' => '11:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D06.08: Nhân viên tự đăng ký ca cho chính mình
        $this->actingAs($waiter)->postJson('/mgmt/d06/schedules/register', [
            'work_shift_id' => $morningId,
            'work_date' => '2026-12-07',
            'note' => 'Em xin đăng ký ca sáng thứ Hai',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'registered');

        // Trùng giờ -> 422
        $this->actingAs($waiter)->postJson('/mgmt/d06/schedules/register', [
            'work_shift_id' => $morningId,
            'work_date' => '2026-12-07',
        ])->assertStatus(422);

        // Nhân viên thường đăng ký hộ người khác -> 403
        $this->actingAs($waiter)->postJson('/mgmt/d06/schedules/register', [
            'user_id' => $cashier->id,
            'work_shift_id' => $morningId,
            'work_date' => '2026-12-08',
        ])->assertForbidden();

        // Quản lý duyệt lịch đăng ký & phân thêm lịch cho thu ngân
        $regId = (int) DB::table('work_schedules')->where('user_id', $waiter->id)->value('id');
        $this->actingAs($manager)->postJson("/mgmt/d06/schedules/{$regId}/approve")->assertOk();
        $this->assertDatabaseHas('work_schedules', ['id' => $regId, 'status' => 'scheduled']);

        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', [
            'user_id' => $cashier->id,
            'work_shift_id' => $morningId,
            'work_date' => '2026-12-07',
        ])->assertCreated();

        // D06.04..D06.06: Xem lịch day / week / month & lọc department
        $this->actingAs($manager)->get('/mgmt/d06?view=day&date=2026-12-07')->assertOk()->assertSee('Phục vụ Minh');
        $this->actingAs($manager)->get('/mgmt/d06?view=week&date=2026-12-07&department=waiter')
            ->assertOk()
            ->assertSee('Phục vụ Minh')
            ->assertSee('1 lượt ca');
        $this->actingAs($manager)->getJson('/mgmt/d06?view=week&date=2026-12-07&department=waiter')
            ->assertOk()
            ->assertJsonCount(1, 'calendar.schedules')
            ->assertJsonFragment(['user_name' => 'Phục vụ Minh'])
            ->assertJsonMissing(['user_name' => 'Thu ngân Hà']);
        $this->actingAs($manager)->get('/mgmt/d06?view=month&date=2026-12-07')->assertOk()->assertSee('Ca sáng');

        // D06.07: Sao chép lịch sang tuần sau (có sẵn 1 ca trùng ở tuần sau để test skip)
        $this->actingAs($manager)->postJson('/mgmt/d06/schedules', [
            'user_id' => $waiter->id,
            'work_shift_id' => $morningId,
            'work_date' => '2026-12-14',
        ])->assertCreated();

        $copyRes = $this->actingAs($manager)->postJson('/mgmt/d06/schedules/copy', [
            'source_start_date' => '2026-12-07',
            'source_end_date' => '2026-12-13',
            'target_start_date' => '2026-12-14',
            'conflict_mode' => 'skip',
        ]);

        $copyRes->assertCreated()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped_count', 1);

        $this->assertDatabaseHas('work_schedules', [
            'user_id' => $cashier->id,
            'work_date' => '2026-12-14',
            'status' => 'draft',
        ]);

        // Xuất bản lịch nháp
        $this->actingAs($manager)->postJson('/mgmt/d06/schedules/publish', [
            'start_date' => '2026-12-14',
            'end_date' => '2026-12-20',
        ])->assertOk()->assertJsonPath('published_count', 1);

        $this->assertDatabaseHas('work_schedules', [
            'user_id' => $cashier->id,
            'work_date' => '2026-12-14',
            'status' => 'scheduled',
        ]);
    }

    public function test_d06_09_to_12_atomic_shift_swap_conflict_guard_and_leave_approval_updates_schedules(): void
    {
        $branchId = $this->createBranch();
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý', 'management');
        $staffA = $this->createStaffUser('barista', $branchId, 'Pha chế A', 'barista');
        $staffB = $this->createStaffUser('barista', $branchId, 'Pha chế B', 'barista');

        $shiftMorning = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'S1',
            'name' => 'Ca sáng',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shiftAfternoon = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'C1',
            'name' => 'Ca chiều',
            'start_time' => '13:00',
            'end_time' => '17:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $schA = (int) DB::table('work_schedules')->insertGetId([
            'user_id' => $staffA->id,
            'work_shift_id' => $shiftMorning,
            'branch_id' => $branchId,
            'work_date' => '2026-12-10',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $schB = (int) DB::table('work_schedules')->insertGetId([
            'user_id' => $staffB->id,
            'work_shift_id' => $shiftAfternoon,
            'branch_id' => $branchId,
            'work_date' => '2026-12-10',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D06.09: A yêu cầu đổi ca 2 chiều với B
        $swapRes = $this->actingAs($staffA)->postJson('/mgmt/d06/swaps', [
            'work_schedule_id' => $schA,
            'swap_with_user_id' => $staffB->id,
            'target_schedule_id' => $schB,
            'reason' => 'Có lịch khám bệnh buổi sáng',
        ])->assertCreated();

        $swapId = (int) $swapRes->json('data.id');
        $this->assertDatabaseHas('work_schedules', ['id' => $schA, 'status' => 'pending_swap']);
        $this->assertDatabaseHas('work_schedules', ['id' => $schB, 'status' => 'pending_swap']);

        // D06.10: Quản lý duyệt đổi ca nguyên tử
        $this->actingAs($manager)->postJson("/mgmt/d06/swaps/{$swapId}/review", [
            'decision' => 'approve',
            'review_note' => 'Đồng ý hoán đổi ca',
        ])->assertOk();

        $this->assertDatabaseHas('work_schedules', ['id' => $schA, 'user_id' => $staffB->id, 'status' => 'scheduled']);
        $this->assertDatabaseHas('work_schedules', ['id' => $schB, 'user_id' => $staffA->id, 'status' => 'scheduled']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd06.shift_swap_approved', 'subject_id' => $swapId]);

        // Trường hợp đổi ca 1 chiều bị trùng lịch đối phương -> chặn 422 và giữ nguyên
        $schBExtra = (int) DB::table('work_schedules')->insertGetId([
            'user_id' => $staffA->id,
            'work_shift_id' => $shiftMorning,
            'branch_id' => $branchId,
            'work_date' => '2026-12-11',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('work_schedules')->insert([
            'user_id' => $staffB->id,
            'work_shift_id' => $shiftMorning,
            'branch_id' => $branchId,
            'work_date' => '2026-12-11',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $badSwap = $this->actingAs($staffA)->postJson('/mgmt/d06/swaps', [
            'work_schedule_id' => $schBExtra,
            'swap_with_user_id' => $staffB->id,
            'reason' => 'Nhờ bạn làm giúp ca sáng 11/12',
        ])->assertCreated();

        $this->actingAs($manager)->postJson('/mgmt/d06/swaps/'.$badSwap->json('data.id').'/review', [
            'decision' => 'approve',
        ])->assertStatus(422);

        $this->assertDatabaseHas('work_schedules', ['id' => $schBExtra, 'user_id' => $staffA->id, 'status' => 'pending_swap']);

        // D06.11 & D06.12: Xin nghỉ phép bắt buộc lý do >= 5 ký tự & duyệt cập nhật work_schedules
        $this->actingAs($staffA)->postJson('/mgmt/d06/leaves', [
            'kind' => 'annual',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'reason' => 'Bận',
        ])->assertStatus(422);

        $leaveRes = $this->actingAs($staffA)->postJson('/mgmt/d06/leaves', [
            'kind' => 'personal',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'reason' => 'Về quê giải quyết việc gia đình',
        ])->assertCreated();

        $leaveId = (int) $leaveRes->json('data.id');
        $this->actingAs($manager)->postJson("/mgmt/d06/leaves/{$leaveId}/review", [
            'decision' => 'approve',
        ])->assertOk();

        $this->assertDatabaseHas('leave_requests', ['id' => $leaveId, 'status' => 'approved']);
        $this->assertDatabaseHas('work_schedules', ['id' => $schB, 'user_id' => $staffA->id, 'status' => 'leave_approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd06.leave_approved', 'subject_id' => $leaveId]);
    }

    public function test_d06_13_to_19_checkin_checkout_overnight_break_late_early_overtime_and_absent(): void
    {
        $branchId = $this->createBranch();
        $manager = $this->createStaffUser('manager', $branchId, 'Quản lý', 'management');
        $barista = $this->createStaffUser('barista', $branchId, 'Pha chế Tâm', 'barista');
        $waiter = $this->createStaffUser('waiter', $branchId, 'Phục vụ Tú', 'waiter');

        // 1) Ca qua ngày 22:00–02:00 (240p trước nghỉ, break 30p -> 210p sau nghỉ)
        $nightShiftId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'DEM-30',
            'name' => 'Ca đêm có nghỉ',
            'start_time' => '22:00',
            'end_time' => '02:00',
            'overnight' => true,
            'break_minutes' => 30,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('work_schedules')->insert([
            'user_id' => $barista->id,
            'work_shift_id' => $nightShiftId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-01',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-01 22:00:00', 'Asia/Ho_Chi_Minh'));
        $ciKey = (string) Str::uuid();
        $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-in', [
            'request_key' => $ciKey,
            'note' => 'Vào ca đêm',
        ])->assertCreated();

        // Idempotent replay không lỗi 409
        $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-in', [
            'request_key' => $ciKey,
            'note' => 'Vào ca đêm',
        ])->assertCreated();

        // Check-in trùng với khóa khác khi đang mở ca -> 409
        $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-in', [
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Check-out lúc 02:00 hôm sau: 240p trước nghỉ - 30p nghỉ = 210p
        $this->travelTo(CarbonImmutable::parse('2026-12-02 02:00:00', 'Asia/Ho_Chi_Minh'));
        $coRes = $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-out')->assertOk();
        $coRes->assertJsonPath('data.minutes', 210)
            ->assertJsonPath('data.meta.gross_minutes', 240)
            ->assertJsonPath('data.meta.break_minutes', 30)
            ->assertJsonPath('data.status', 'present');

        // 2) Ca sáng 08:00–12:00: test đi muộn 15p + tăng ca 60p + xác nhận tăng ca
        $dayShiftId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'SANG-OT',
            'name' => 'Ca sáng',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('work_schedules')->insert([
            'user_id' => $barista->id,
            'work_shift_id' => $dayShiftId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-03',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 08:15:00', 'Asia/Ho_Chi_Minh'));
        $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-in')->assertCreated()
            ->assertJsonPath('data.meta.late_minutes', 15);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 13:00:00', 'Asia/Ho_Chi_Minh'));
        $otCheckOut = $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-out')->assertOk();
        $otRecId = (int) $otCheckOut->json('data.id');
        $otCheckOut->assertJsonPath('data.status', 'late')
            ->assertJsonPath('data.minutes', 285)
            ->assertJsonPath('data.meta.overtime_minutes', 45)
            ->assertJsonPath('data.meta.overtime_status', 'pending');

        // Quản lý xác nhận tăng ca
        $this->actingAs($manager)->postJson("/mgmt/d06/attendance/{$otRecId}/overtime/confirm", [
            'decision' => 'confirm',
            'reason' => 'Quán đông khách trưa',
        ])->assertOk()
            ->assertJsonPath('data.meta.overtime_status', 'confirmed')
            ->assertJsonPath('data.meta.overtime_minutes', 45);

        $this->assertDatabaseHas('audit_logs', ['action' => 'd06.overtime_confirmed', 'subject_id' => $otRecId]);

        // 3) Về sớm (D06.17) + Đánh dấu vắng mặt (D06.19)
        $earlySch = (int) DB::table('work_schedules')->insertGetId([
            'user_id' => $waiter->id,
            'work_shift_id' => $dayShiftId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-03',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-03 08:00:00', 'Asia/Ho_Chi_Minh'));
        $this->actingAs($waiter)->postJson('/mgmt/d06/attendance/check-in')->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 11:30:00', 'Asia/Ho_Chi_Minh'));
        $this->actingAs($waiter)->postJson('/mgmt/d06/attendance/check-out')->assertOk()
            ->assertJsonPath('data.status', 'early_leave')
            ->assertJsonPath('data.meta.early_leave_minutes', 30);

        $absentSch = (int) DB::table('work_schedules')->insertGetId([
            'user_id' => $waiter->id,
            'work_shift_id' => $dayShiftId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-04',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager)->postJson('/mgmt/d06/attendance/mark-absent', [
            'work_date' => '2026-12-04',
        ])->assertOk()->assertJsonPath('data.marked_count', 1);

        $this->assertDatabaseHas('work_schedules', ['id' => $absentSch, 'status' => 'absent']);
        $this->assertDatabaseHas('attendance_records', ['user_id' => $waiter->id, 'work_date' => '2026-12-04', 'status' => 'absent', 'minutes' => 0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd06.marked_absent']);
    }

    public function test_d06_20_to_23_forgot_checkout_adjustment_preserves_raw_record_and_summary_csv_export(): void
    {
        $branchId = $this->createBranch();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán', 'management');
        $barista = $this->createStaffUser('barista', $branchId, 'Pha chế An', 'barista');

        $nightShiftId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'DEM-00',
            'name' => 'Ca đêm 22h–02h',
            'start_time' => '22:00',
            'end_time' => '02:00',
            'overnight' => true,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('work_schedules')->insert([
            'user_id' => $barista->id,
            'work_shift_id' => $nightShiftId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-05',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Trang tổng hợp khi chưa có dữ liệu phải hiển thị "Chưa có dữ liệu"
        $this->actingAs($owner)->get('/mgmt/d06/summary?from_date=2026-12-01&to_date=2026-12-31')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu');

        // Nhân viên vào ca 22:00 ngày 05/12 và quên check-out
        $this->travelTo(CarbonImmutable::parse('2026-12-05 22:00:00', 'Asia/Ho_Chi_Minh'));
        $ciRes = $this->actingAs($barista)->postJson('/mgmt/d06/attendance/check-in')->assertCreated();
        $attId = (int) $ciRes->json('data.id');

        // Gửi yêu cầu điều chỉnh bổ sung giờ ra 02:00 ngày 06/12
        $adjRes = $this->actingAs($barista)->postJson('/mgmt/d06/attendance/adjustments', [
            'attendance_record_id' => $attId,
            'proposed_check_in_at' => '2026-12-05 22:00:00',
            'proposed_check_out_at' => '2026-12-06 02:00:00',
            'reason' => 'Quên bấm check-out khi đóng quầy ca đêm',
        ])->assertCreated();

        $adjId = (int) $adjRes->json('data.id');
        $this->assertSame(240, (int) $adjRes->json('data.proposed_minutes'));

        // Quản lý phê duyệt điều chỉnh
        $this->actingAs($owner)->postJson("/mgmt/d06/attendance/adjustments/{$adjId}/review", [
            'decision' => 'approve',
            'review_note' => 'Đã kiểm tra camera lúc 02:00',
        ])->assertOk();

        // Kiểm tra: attendance_adjustments đã duyệt = 240p, audit_logs có bản ghi duyệt, VÀ bản gốc attendance_records VẪN GIỮ NGUYÊN!
        $this->assertDatabaseHas('attendance_adjustments', [
            'id' => $adjId,
            'status' => 'approved',
            'proposed_minutes' => 240,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd06.adjustment_approved',
            'subject_type' => 'attendance_adjustment',
            'subject_id' => $adjId,
        ]);
        $rawRecord = DB::table('attendance_records')->where('id', $attId)->first();
        $this->assertSame('2026-12-05 22:00:00', $rawRecord->check_in_at);
        $this->assertNull($rawRecord->check_out_at);
        $this->assertSame(0, (int) $rawRecord->minutes);

        // D06.22: Tổng hợp công sử dụng 240 phút (4.00 giờ) từ điều chỉnh đã duyệt
        $sumRes = $this->actingAs($owner)->getJson('/mgmt/d06/summary?from_date=2026-12-01&to_date=2026-12-31')->assertOk();
        $sumRes->assertJsonPath('has_data', true)
            ->assertJsonPath('rows.0.regular_minutes', 240)
            ->assertJsonPath('rows.0.regular_hours', '4.00')
            ->assertJsonPath('rows.0.adjustment_count', 1);

        // D06.23: Xuất CSV UTF-8 BOM cho bảng lương D07
        $csvRes = $this->actingAs($owner)->get('/mgmt/d06/summary/export?from_date=2026-12-01&to_date=2026-12-31');
        $csvRes->assertOk();
        $content = $csvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString('Pha chế An', $content);
        $this->assertStringContainsString('4.00', $content);
        $this->assertDatabaseHas('audit_logs', ['action' => 'd06.timesheet_exported']);
    }

    public function test_d06_rbac_403_blocks_non_managers_from_admin_endpoints_and_other_users_data(): void
    {
        $branchId = $this->createBranch();
        $owner = $this->createStaffUser('owner', $branchId, 'Chủ quán', 'management');
        $targetUser = $this->createStaffUser('barista', $branchId, 'Pha chế Mục Tiêu', 'barista');

        $shiftId = (int) DB::table('work_shifts')->insertGetId([
            'branch_id' => $branchId,
            'code' => 'CA-RBAC',
            'name' => 'Ca chuẩn',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'overnight' => false,
            'break_minutes' => 0,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $targetScheduleId = (int) DB::table('work_schedules')->insertGetId([
            'user_id' => $targetUser->id,
            'work_shift_id' => $shiftId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-15',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $targetAttId = (int) DB::table('attendance_records')->insertGetId([
            'user_id' => $targetUser->id,
            'work_date' => '2026-12-15',
            'check_in_at' => '2026-12-15 08:00:00',
            'check_out_at' => null,
            'minutes' => 0,
            'status' => 'open',
            'created_by' => $targetUser->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pendingSwapId = (int) DB::table('leave_requests')->insertGetId([
            'user_id' => $targetUser->id,
            'kind' => 'shift_swap',
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-15',
            'swap_with_user_id' => $owner->id,
            'reason' => json_encode(['note' => 'Test', 'schedule_id' => $targetScheduleId], JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pendingLeaveId = (int) DB::table('leave_requests')->insertGetId([
            'user_id' => $targetUser->id,
            'kind' => 'annual',
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-20',
            'reason' => 'Nghỉ phép kiểm thử RBAC',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pendingAdjId = (int) DB::table('attendance_adjustments')->insertGetId([
            'attendance_record_id' => $targetAttId,
            'requested_by' => $targetUser->id,
            'proposed_check_in_at' => '2026-12-15 08:00:00',
            'proposed_check_out_at' => '2026-12-15 12:00:00',
            'proposed_minutes' => 240,
            'reason' => 'Điều chỉnh kiểm thử RBAC',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['waiter', 'barista', 'cashier', 'warehouse', 'accountant', 'marketing'] as $role) {
            $staff = $this->createStaffUser($role, $branchId, "Nhân viên {$role}", 'waiter');

            // Được phép xem lịch & yêu cầu của chính mình
            $this->actingAs($staff)->get('/mgmt/d06')->assertOk();
            $this->actingAs($staff)->get('/mgmt/d06/requests')->assertOk();

            // Chặn 403 khi xem hoặc tác động lên user_id / bản ghi của người khác
            $this->actingAs($staff)->get("/mgmt/d06?user_id={$targetUser->id}")->assertForbidden();
            $this->actingAs($staff)->get("/mgmt/d06/requests?user_id={$targetUser->id}")->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/schedules/register', [
                'user_id' => $targetUser->id,
                'work_shift_id' => $shiftId,
                'work_date' => '2026-12-16',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/swaps', [
                'work_schedule_id' => $targetScheduleId,
                'swap_with_user_id' => $staff->id,
                'reason' => 'Thử đổi ca hộ người khác',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/leaves', [
                'user_id' => $targetUser->id,
                'kind' => 'annual',
                'start_date' => '2026-12-22',
                'end_date' => '2026-12-22',
                'reason' => 'Xin nghỉ hộ người khác',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/attendance/check-in', [
                'user_id' => $targetUser->id,
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/attendance/check-out', [
                'user_id' => $targetUser->id,
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/attendance/adjustments', [
                'attendance_record_id' => $targetAttId,
                'proposed_check_out_at' => '2026-12-15 12:00:00',
                'reason' => 'Sửa chấm công hộ người khác',
            ])->assertForbidden();

            // Chặn 403 toàn bộ endpoint quản trị
            $this->actingAs($staff)->get('/mgmt/d06/shifts')->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/shifts', [
                'name' => 'Ca lậu',
                'start_time' => '08:00',
                'end_time' => '12:00',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/shifts/{$shiftId}", [
                'name' => 'Sửa ca lậu',
                'start_time' => '08:00',
                'end_time' => '12:00',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/schedules', [
                'user_id' => $targetUser->id,
                'work_shift_id' => $shiftId,
                'work_date' => '2026-12-18',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/schedules/copy', [
                'source_start_date' => '2026-12-15',
                'source_end_date' => '2026-12-15',
                'target_start_date' => '2026-12-22',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/schedules/publish', [
                'start_date' => '2026-12-15',
                'end_date' => '2026-12-22',
            ])->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/schedules/{$targetScheduleId}/approve")->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/schedules/{$targetScheduleId}/cancel")->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/schedules/{$targetScheduleId}/absent")->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/swaps/{$pendingSwapId}/review", ['decision' => 'approve'])->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/leaves/{$pendingLeaveId}/review", ['decision' => 'approve'])->assertForbidden();
            $this->actingAs($staff)->postJson('/mgmt/d06/attendance/mark-absent', ['work_date' => '2026-12-15'])->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/attendance/{$targetAttId}/overtime/confirm", ['decision' => 'confirm'])->assertForbidden();
            $this->actingAs($staff)->postJson("/mgmt/d06/attendance/adjustments/{$pendingAdjId}/review", ['decision' => 'approve'])->assertForbidden();
            $this->actingAs($staff)->get('/mgmt/d06/summary')->assertForbidden();
            $this->actingAs($staff)->get('/mgmt/d06/summary/export')->assertForbidden();
        }
    }
}
