<?php

namespace Tests\Feature\D06;

use App\Domains\Management\Services\D06_Attendance\AttendanceQrService;
use App\Domains\Management\Services\D06_Attendance\AttendanceService;
use App\Models\User;
use App\Support\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class D06AttendanceQrTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        $branchId = (int) (DB::table('branches')->where('code', 'MAIN')->value('id') ?? DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe', 'code' => 'MAIN', 'timezone' => 'Asia/Ho_Chi_Minh', 'active' => true, 'is_default' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $user = User::factory()->create(['role' => $role, 'branch_id' => $branchId, 'active' => true, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
        DB::table('employees')->insert([
            'user_id' => $user->id, 'branch_id' => $branchId, 'code' => 'NV-'.Str::upper(Str::random(6)), 'full_name' => $user->name,
            'department' => 'barista', 'employment_type' => 'full_time', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    /**
     * Ca tối 17:00–22:00 ngày 2026-12-16 cho nhân viên.
     */
    private function eveningShift(User $user): void
    {
        $shiftId = (int) (DB::table('work_shifts')->where('code', 'TOI')->value('id') ?? DB::table('work_shifts')->insertGetId([
            'branch_id' => $user->branch_id, 'code' => 'TOI', 'name' => 'Ca tối', 'start_time' => '17:00', 'end_time' => '22:00',
            'overnight' => false, 'break_minutes' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        DB::table('work_schedules')->insert([
            'user_id' => $user->id, 'work_shift_id' => $shiftId, 'branch_id' => $user->branch_id, 'work_date' => '2026-12-16',
            'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 '.$time, 'Asia/Ho_Chi_Minh'));
    }

    private function scanIn(User $user, string $token): TestResponse
    {
        return $this->actingAs($user)->post('/mgmt/d06/scan', ['token' => $token, 'request_key' => (string) Str::uuid()]);
    }

    public function test_scanning_the_counter_qr_checks_in_once_and_records_late_minutes(): void
    {
        $cashier = $this->staff('cashier');
        $barista = $this->staff('barista');
        $this->eveningShift($barista);
        $this->at('17:06:00');

        $this->actingAs($cashier)->get('/mgmt/d06/qr')->assertOk()->assertSee('Mã QR chấm công');
        $token = app(AttendanceQrService::class)->current()['token'];

        $this->actingAs($barista)->get('/mgmt/d06/scan/'.$token)->assertOk()->assertSee('Đang báo danh');
        $this->scanIn($barista, $token)->assertRedirect(route('d06.me'))->assertSessionHas('success', 'Đã báo danh lúc 17:06. Ghi nhận đi muộn 6 phút.');

        $record = DB::table('attendance_records')->where('user_id', $barista->id)->first();
        $this->assertSame('2026-12-16 17:06:00', $record->check_in_at);
        $this->assertSame('late', $record->status);

        // Scanning again keeps the open session and does not check out.
        $this->scanIn($barista, $token)->assertRedirect(route('d06.me'));
        $this->assertSame(1, DB::table('attendance_records')->where('user_id', $barista->id)->count());
        $this->assertNull(DB::table('attendance_records')->where('user_id', $barista->id)->value('check_out_at'));

        $this->actingAs($barista)->get('/mgmt/d06/me')->assertOk()->assertSee('Đã báo danh')->assertSee('17:06');
    }

    public function test_expired_codes_and_phones_off_the_shop_network_cannot_check_in(): void
    {
        $barista = $this->staff('barista');
        $this->at('17:06:00');
        $service = app(AttendanceQrService::class);
        $stale = $service->tokenFor($service->window() - AttendanceQrService::GRACE_WINDOWS - 1);

        $this->scanIn($barista, $stale)->assertRedirect()->assertSessionHasErrors();
        $this->actingAs($barista)->get('/mgmt/d06/scan/'.$stale)->assertOk()->assertSee('Mã QR đã hết hạn');

        ShopSettings::save(['attendance_allowed_ips' => '192.168.1.']);
        $token = $service->current()['token'];
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5']);
        $this->scanIn($barista, $token)->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20']);
        $this->scanIn($barista, $token)->assertRedirect(route('d06.me'));
        $this->assertSame(1, DB::table('attendance_records')->where('user_id', $barista->id)->count());
    }

    public function test_shift_closes_itself_at_the_end_time_and_waits_for_manager_review(): void
    {
        $barista = $this->staff('barista');
        $this->eveningShift($barista);
        $this->at('17:06:00');
        $this->scanIn($barista, app(AttendanceQrService::class)->current()['token'])->assertRedirect();

        // Still within the shift: nothing closes.
        $this->at('21:30:00');
        $this->artisan('cafe:attendance-auto-close')->assertSuccessful();
        $this->assertNull(DB::table('attendance_records')->where('user_id', $barista->id)->value('check_out_at'));

        $this->at('22:40:00');
        $this->artisan('cafe:attendance-auto-close')->assertSuccessful();
        $record = DB::table('attendance_records')->where('user_id', $barista->id)->first();
        $this->assertSame('2026-12-16 22:00:00', $record->check_out_at);
        $this->assertSame(294, (int) $record->minutes);
        $this->assertSame(1, DB::table('attendance_adjustments')->where('attendance_record_id', $record->id)->where('status', 'pending')->count());

        // Running again does not close twice or add a second review.
        $this->artisan('cafe:attendance-auto-close')->assertSuccessful();
        $this->assertSame(1, DB::table('attendance_adjustments')->where('attendance_record_id', $record->id)->count());

        $this->actingAs($barista)->get('/mgmt/d06/me')->assertOk()->assertSee('Tự đóng ca · chờ quản lý xác nhận');
    }

    public function test_locked_and_deleted_accounts_do_not_stop_other_shifts_from_closing(): void
    {
        Log::spy();
        [$locked, $deleted, $barista] = [$this->staff('cashier'), $this->staff('warehouse'), $this->staff('barista')];
        $this->at('17:00:00');
        foreach ([$locked, $deleted, $barista] as $user) {
            $this->eveningShift($user);
            $this->scanIn($user, app(AttendanceQrService::class)->current()['token'])->assertRedirect(route('d06.me'));
        }
        DB::table('users')->where('id', $locked->id)->update(['active' => false]);
        DB::table('users')->where('id', $deleted->id)->update(['deleted_at' => now()]);

        $this->at('22:05:00');
        $this->assertSame(1, app(AttendanceService::class)->autoCloseEndedShifts());

        $records = DB::table('attendance_records')->get()->keyBy('user_id');
        $this->assertSame('2026-12-16 22:00:00', $records[$barista->id]->check_out_at);
        $this->assertSame(300, (int) $records[$barista->id]->minutes);
        $this->assertNull($records[$locked->id]->check_out_at);
        $this->assertNull($records[$deleted->id]->check_out_at);

        // It runs every minute: the command still succeeds and each skipped record is logged once a day, with the reason.
        $this->at('22:06:00');
        $this->artisan('cafe:attendance-auto-close')->expectsOutputToContain('Bỏ qua 2 ca')->assertSuccessful();
        foreach ([$locked, $deleted] as $user) {
            Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['record_id'] === (int) $records[$user->id]->id
                && $context['user_id'] === $user->id && $context['reason'] === 'Tài khoản nhân viên không tồn tại hoặc đang bị khóa.')->once();
        }

        // The counter QR board closes shifts too, so it must open as well.
        $this->actingAs($this->staff('manager'))->get('/mgmt/d06/qr')->assertOk();
    }

    public function test_one_failing_record_is_reported_while_the_next_one_still_closes(): void
    {
        [$broken, $barista] = [$this->staff('cashier'), $this->staff('barista')];
        $this->at('17:00:00');
        foreach ([$broken, $barista] as $user) {
            $this->eveningShift($user);
            $this->scanIn($user, app(AttendanceQrService::class)->current()['token'])->assertRedirect(route('d06.me'));
        }
        // An unexpected failure on the first record: its close key was already used with other data.
        $brokenRecord = (int) DB::table('attendance_records')->where('user_id', $broken->id)->value('id');
        DB::table('idempotency_records')->insert([
            'scope' => 'd06.attendance.checkout', 'idempotency_key' => 'd06-auto-close-'.$brokenRecord, 'actor_guard' => 'web', 'actor_id' => $broken->id,
            'payload_hash' => str_repeat('0', 64), 'status_code' => 200, 'response_payload' => '{}', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->at('22:05:00');
        Log::spy();
        $this->artisan('cafe:attendance-auto-close')->expectsOutputToContain('1 ca không đóng được')->assertFailed();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['record_id'] === $brokenRecord && $context['user_id'] === $broken->id)->once();

        $this->assertNull(DB::table('attendance_records')->where('id', $brokenRecord)->value('check_out_at'));
        $this->assertSame('2026-12-16 22:00:00', DB::table('attendance_records')->where('user_id', $barista->id)->value('check_out_at'));
    }

    public function test_the_scheduler_log_says_so_when_a_scheduled_task_fails(): void
    {
        $this->expectOutputRegex('/LỖI  Việc thử: hỏng rồi/u');

        event(new ScheduledTaskFailed(Schedule::command('cafe:attendance-auto-close')->description('Việc thử'), new RuntimeException('hỏng rồi.')));
    }

    public function test_only_counter_roles_see_the_qr_board(): void
    {
        $barista = $this->staff('barista');

        $this->actingAs($barista)->get('/mgmt/d06/qr')->assertForbidden();
        $this->actingAs($barista)->get('/mgmt/d06/me')->assertOk()->assertSee('Chưa báo danh');
    }

    public function test_scanning_again_after_the_day_is_closed_explains_instead_of_crashing(): void
    {
        $barista = $this->staff('barista');
        $this->eveningShift($barista);
        $this->at('17:06:00');
        $this->scanIn($barista, app(AttendanceQrService::class)->current()['token'])->assertRedirect();
        $this->at('22:40:00');
        $this->artisan('cafe:attendance-auto-close')->assertSuccessful();

        $this->at('22:41:00');
        $this->scanIn($barista, app(AttendanceQrService::class)->current()['token'])
            ->assertRedirect(route('d06.me'))
            ->assertSessionHasErrors(['scan' => 'Hôm nay bạn đã chấm công rồi (vào 17:06, ra 22:00). Mỗi ngày chỉ có một lượt chấm công. Nếu bạn lỡ bấm ra ca, hãy gửi yêu cầu điều chỉnh giờ ra để quản lý duyệt.']);
        $this->assertSame(1, DB::table('attendance_records')->where('user_id', $barista->id)->count());
    }
}
