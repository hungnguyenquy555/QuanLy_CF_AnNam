<?php

namespace Tests\Feature\D07;

use App\Domains\Management\Services\D07_Payroll\PayrollAutoService;
use App\Domains\Management\Services\D07_Payroll\PayrollService;
use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F03_Notification\NotificationScanner;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bảng lương tự lập (D07.11): mỗi tháng một bản nháp, luôn khớp giờ chấm công, người chỉ xem lại và duyệt.
 */
class D07AutoPayrollTest extends TestCase
{
    use RefreshDatabase;

    private int $branchId;

    private User $owner;

    private User $barista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 15:00:00'));
        $this->branchId = RbacService::defaultBranchId();
        $this->owner = $this->person('owner', 'Chủ quán', 0);
        $this->barista = $this->person('barista', 'Pha chế Tâm', 18_000);
    }

    private function person(string $role, string $name, int $hourlyRate): User
    {
        $user = User::factory()->create([
            'name' => $name, 'role' => $role, 'branch_id' => $this->branchId, 'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
        DB::table('employees')->insert([
            'user_id' => $user->id, 'branch_id' => $this->branchId, 'code' => 'NV-'.$user->id, 'full_name' => $name,
            'department' => 'barista', 'employment_type' => 'part_time', 'status' => 'active', 'hourly_rate' => $hourlyRate,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    private function worked(User $person, string $date, int $minutes): void
    {
        $in = CarbonImmutable::parse($date.' 08:00:00');
        DB::table('attendance_records')->insert([
            'user_id' => $person->id, 'work_date' => $date, 'check_in_at' => $in, 'check_out_at' => $in->addMinutes($minutes),
            'minutes' => $minutes, 'status' => 'present', 'created_by' => $person->id, 'created_at' => $in, 'updated_at' => $in,
        ]);
    }

    private function turnOn(): void
    {
        $this->actingAs($this->owner)->post('/mgmt/d07/auto', ['on' => 1])->assertRedirect(route('d07.index'));
    }

    private function scan(): void
    {
        app(NotificationScanner::class)->scanLive();
        app(NotificationScanner::class)->scanUpkeep();
    }

    private function payroll(string $period): ?object
    {
        return DB::table('payroll_runs')->where('period', $period)->first();
    }

    public function test_nothing_is_written_until_the_owner_turns_it_on(): void
    {
        $this->worked($this->barista, '2027-01-01', 300);
        Artisan::call('cafe:payroll-auto');
        $this->actingAs($this->owner)->get('/mgmt/d07')->assertOk()->assertSee('Bảng lương tự lập đang tắt')->assertSee('Chưa có dữ liệu bảng lương');
        $this->assertSame(0, DB::table('payroll_runs')->count());

        $accountant = $this->person('accountant', 'Kế toán Lan', 0);
        $this->actingAs($accountant)->postJson('/mgmt/d07/auto', ['on' => 1])->assertForbidden();
        $this->actingAs($this->barista)->postJson('/mgmt/d07/auto', ['on' => 1])->assertForbidden();
        $this->assertNull(app(PayrollAutoService::class)->setting());
    }

    public function test_the_month_gets_one_draft_that_follows_the_hours(): void
    {
        $this->worked($this->barista, '2026-12-31', 600);
        $this->turnOn();
        $this->actingAs($this->owner)->get('/mgmt/d07')->assertOk()->assertSee('Tháng này chưa ai chấm công');
        $this->assertSame(0, DB::table('payroll_runs')->count(), 'Tháng trước khi bật không được tự tạo.');

        $this->worked($this->barista, '2027-01-01', 300);
        $this->app['auth']->forgetGuards();
        Artisan::call('cafe:payroll-auto');
        $january = $this->payroll('2027-01');
        $this->assertSame('draft', $january->status);
        $this->assertSame(90_000, (int) $january->total_net);
        $this->assertSame($this->owner->id, (int) $january->created_by);
        $created = DB::table('audit_logs')->where('action', 'd07.payroll_created')->sole();
        $this->assertNull($created->user_id, 'Việc máy làm không được ghi tên người.');

        // Chạy lại khi không có gì đổi thì không ghi gì cả.
        $line = DB::table('payroll_items')->sole();
        $this->travel(10)->minutes();
        Artisan::call('cafe:payroll-auto');
        $this->assertEquals($line, DB::table('payroll_items')->sole());
        $this->assertEquals($january, $this->payroll('2027-01'));

        // Trang luôn hiện số mới nhất, không phải đợi lượt chạy tiếp theo.
        $this->travelTo(CarbonImmutable::parse('2027-01-02 20:00:00'));
        $this->worked($this->barista, '2027-01-02', 125);
        $this->actingAs($this->owner)->get('/mgmt/d07')->assertOk()->assertSee('Tự cập nhật')->assertSee('127.500');
        DB::table('employees')->where('user_id', $this->barista->id)->update(['hourly_rate' => 20_000]);
        $this->get('/mgmt/d07/runs/'.$january->id)->assertOk()
            ->assertSee('7 giờ 5 phút')->assertSee('20.000')->assertSee('141.667')
            ->assertSee('đến hết tháng 1/2027')->assertSee('Tháng 1/2027 chưa hết')->assertDontSee('Tính lại nháp');

        $events = array_column(json_decode((string) $this->payroll('2027-01')->snapshot, true)['history'], 'event');
        $this->assertSame(['created', 'auto_updated'], $events);
        $this->assertSame(1, DB::table('payroll_runs')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'd07.payroll_recalculated')->count());
    }

    public function test_the_owner_is_reminded_once_the_month_is_over_and_the_next_month_starts_by_itself(): void
    {
        $this->turnOn();
        $this->worked($this->barista, '2027-01-01', 300);
        Artisan::call('cafe:payroll-auto');
        $reminder = fn () => DB::table('system_notifications')->where('user_id', $this->owner->id)->where('title', 'like', '%bảng lương tháng 1/2027%');
        $this->scan();
        $this->assertFalse($reminder()->exists(), 'Chưa hết tháng thì chưa nhắc.');

        $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00:00'));
        $this->worked($this->barista, '2027-01-31', 60);
        $this->worked($this->barista, '2027-02-01', 120);
        Artisan::call('cafe:payroll-auto');
        $this->assertSame(108_000, (int) $this->payroll('2027-01')->total_net, 'Giờ công bổ sung sau khi hết tháng vẫn vào bảng tháng đó.');
        $this->assertSame(36_000, (int) $this->payroll('2027-02')->total_net);
        $this->scan();
        $this->assertTrue($reminder()->exists());
        $this->assertFalse(DB::table('system_notifications')->where('user_id', $this->barista->id)->where('title', 'like', '%bảng lương%')->exists());

        $january = $this->payroll('2027-01');
        $this->actingAs($this->owner)->get('/mgmt/d07/runs/'.$january->id)->assertOk()->assertSee('Tháng 1/2027 đã hết')->assertDontSee('chưa hết');
        $this->post('/mgmt/d07/runs/'.$january->id.'/approve', ['seen_total_net' => 108_000])->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->payroll('2027-01')->status);

        // Đã duyệt thì giữ nguyên, kể cả khi giờ công đổi sau đó.
        $this->worked($this->barista, '2027-01-30', 600);
        Artisan::call('cafe:payroll-auto');
        $this->assertSame(108_000, (int) $this->payroll('2027-01')->total_net);
        $this->assertSame(2, DB::table('payroll_runs')->count());
    }

    public function test_it_refuses_to_approve_a_figure_the_owner_has_not_seen(): void
    {
        $this->turnOn();
        $this->worked($this->barista, '2027-01-01', 300);
        Artisan::call('cafe:payroll-auto');
        $id = (int) $this->payroll('2027-01')->id;
        $this->worked($this->barista, '2027-01-02', 60);

        $this->actingAs($this->owner)->from('/mgmt/d07/runs/'.$id)->post('/mgmt/d07/runs/'.$id.'/approve', ['seen_total_net' => 90_000])
            ->assertRedirect('/mgmt/d07/runs/'.$id)->assertSessionHasErrors('action');
        $this->assertSame('draft', $this->payroll('2027-01')->status);
        $this->assertSame(108_000, (int) $this->payroll('2027-01')->total_net);
        $this->post('/mgmt/d07/runs/'.$id.'/approve', ['seen_total_net' => 108_000])->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->payroll('2027-01')->status);
    }

    public function test_amounts_added_by_hand_survive_and_a_payroll_that_cannot_be_worked_out_says_why(): void
    {
        $this->turnOn();
        $this->worked($this->barista, '2027-01-01', 300);
        $draft = app(PayrollService::class)->createPayrollRun([
            'period' => '2027-01', 'branch_id' => $this->branchId, 'manual_items' => [$this->barista->id => ['bonus_delta' => 50_000]],
        ], null, $this->owner->id);
        $this->assertSame(140_000, $draft->total_net);
        $this->worked($this->barista, '2027-01-02', 60);
        Artisan::call('cafe:payroll-auto');
        $this->assertSame(158_000, (int) $this->payroll('2027-01')->total_net);

        $this->actingAs($this->owner)->postJson('/mgmt/d07/rules/deductions', [
            'user_id' => $this->barista->id, 'period' => '2027-01', 'branch_id' => $this->branchId, 'basis' => 'Làm vỡ ly', 'amount' => 30_000, 'max_percent_cap' => 30,
        ])->assertSuccessful();
        $this->get('/mgmt/d07')->assertOk()->assertDontSee('Bảng lương chưa tính lại được');

        // Giờ công bị sửa giảm nên khoản trừ vượt trần: máy không đoán mà nói rõ chỗ vướng.
        DB::table('attendance_records')->where('work_date', 'like', '2027-01-01%')->update(['minutes' => 60]);
        $this->get('/mgmt/d07')->assertOk()->assertSee('Bảng lương chưa tính lại được')->assertSee('tháng 1/2027')->assertSee('vượt quá giới hạn trần');
        $this->postJson('/mgmt/d07/runs/'.$draft->id.'/approve')->assertStatus(422);
        $this->assertSame('draft', $this->payroll('2027-01')->status);
    }

    public function test_a_raise_in_the_new_month_leaves_the_month_that_is_waiting_for_approval_alone(): void
    {
        $this->turnOn();
        $this->worked($this->barista, '2027-01-01', 600);
        $this->actingAs($this->owner)->get('/mgmt/d07')->assertOk();
        $january = $this->payroll('2027-01');
        $this->assertSame(180000, (int) $january->total_net);

        // Đổi lương ngay trong tháng thì cả tháng tính theo mức mới
        DB::table('employees')->where('user_id', $this->barista->id)->update(['hourly_rate' => 21000]);
        $this->get('/mgmt/d07/runs/'.$january->id)->assertOk()->assertSee('210.000 ₫')->assertDontSee('Mức lương đã đổi sau khi hết');

        $this->travelTo(CarbonImmutable::parse('2027-02-03 15:00:00'));
        DB::table('employees')->where('user_id', $this->barista->id)->update(['hourly_rate' => 25000]);
        $this->worked($this->barista, '2027-02-02', 600);
        $this->get('/mgmt/d07/runs/'.$january->id)->assertOk()
            ->assertSee('Mức lương đã đổi sau khi hết tháng 1/2027')
            ->assertSee('Pha chế Tâm: 21.000 ₫/giờ, nay là 25.000 ₫/giờ');
        $this->assertSame(210000, (int) $this->payroll('2027-01')->total_net);
        $this->assertSame(250000, (int) $this->payroll('2027-02')->total_net);

        // Giờ công sửa thêm của tháng 1 vẫn vào bảng, theo mức của tháng 1
        $this->worked($this->barista, '2027-01-31', 60);
        $this->get('/mgmt/d07')->assertOk();
        $this->assertSame(231000, (int) $this->payroll('2027-01')->total_net);

        // Chủ quán muốn tính tháng 1 theo mức mới thì bấm nút, từ đó bảng giữ mức mới
        $this->post('/mgmt/d07/runs/'.$january->id.'/recalculate')->assertRedirect();
        $this->assertSame(275000, (int) $this->payroll('2027-01')->total_net);
        $this->get('/mgmt/d07/runs/'.$january->id)->assertOk()->assertSee('275.000 ₫')->assertDontSee('Mức lương đã đổi sau khi hết');
        $this->get('/mgmt/d07/rules')->assertOk()->assertSee('Theo hồ sơ');
    }

    public function test_a_shift_being_worked_right_now_is_not_reported_as_a_missing_check_out(): void
    {
        $this->turnOn();
        DB::table('attendance_records')->insert([
            'user_id' => $this->barista->id, 'work_date' => '2027-01-01', 'check_in_at' => '2027-01-01 14:00:00', 'minutes' => 0,
            'status' => 'open', 'created_by' => $this->barista->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->owner)->get('/mgmt/d07')->assertOk()->assertSee('Tự cập nhật')->assertDontSee('cảnh báo công');

        $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00:00'));
        $this->get('/mgmt/d07')->assertOk()->assertSee('1 cảnh báo công');
        $this->get('/mgmt/d07/runs/'.$this->payroll('2027-01')->id)->assertSee('Pha chế Tâm có 1 ca chưa check-out');
    }

    public function test_turning_it_off_keeps_the_payrolls_and_stops_the_updates(): void
    {
        $this->turnOn();
        $this->worked($this->barista, '2027-01-01', 300);
        Artisan::call('cafe:payroll-auto');
        $this->actingAs($this->owner)->post('/mgmt/d07/auto', ['on' => 0])->assertRedirect(route('d07.index'));
        $this->worked($this->barista, '2027-01-02', 60);
        Artisan::call('cafe:payroll-auto');
        $this->assertSame(90_000, (int) $this->payroll('2027-01')->total_net);
        $this->get('/mgmt/d07/runs/'.$this->payroll('2027-01')->id)->assertOk()->assertSee('Tính lại nháp');
        $this->assertSame(
            ['d07.auto_payroll_on', 'd07.auto_payroll_off'],
            DB::table('audit_logs')->where('action', 'like', 'd07.auto_payroll%')->orderBy('id')->pluck('action')->all()
        );
    }

    public function test_the_scheduler_runs_it_and_hours_read_naturally(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('cafe:payroll-auto')->assertSuccessful();
        $this->assertSame('9 giờ 3 phút', PayrollService::hours(543));
        $this->assertSame('8 giờ', PayrollService::hours(480));
        $this->assertSame('45 phút', PayrollService::hours(45));
        $this->assertSame('0 phút', PayrollService::hours(0));
    }
}
