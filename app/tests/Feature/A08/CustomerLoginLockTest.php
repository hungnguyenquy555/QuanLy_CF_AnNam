<?php

namespace Tests\Feature\A08;

use App\Domains\System\Services\F01_Auth\LoginAttemptService;
use App\Domains\System\Services\F04_Audit\AuditNames;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerLoginLockTest extends TestCase
{
    use RefreshDatabase;

    private const RIGHT = 'mat-khau-123';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-24 08:00:00'));
        $this->customer = Customer::create(['name' => 'Lan', 'email' => 'lan@example.com', 'password' => self::RIGHT, 'terms_accepted_at' => now()]);
    }

    /**
     * One sign-in a minute, so the per-minute limit of the page never answers instead of the lock.
     */
    private function signIn(string $password): TestResponse
    {
        $this->travel(61)->seconds();

        return $this->post('/tai-khoan/dang-nhap', ['email' => 'lan@example.com', 'password' => $password]);
    }

    private function wrongPassword(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->signIn('sai-mat-khau')->assertSessionHasErrors('email');
        }
    }

    private function row(): object
    {
        return DB::table('customers')->find($this->customer->id);
    }

    public function test_wrong_passwords_lock_the_account_for_15_30_then_60_minutes(): void
    {
        foreach ([[5, 15], [10, 30], [15, 60], [20, 60]] as [$count, $minutes]) {
            $this->wrongPassword(4);
            $this->assertSame($count - 1, (int) $this->row()->failed_login_count);
            $this->assertNull($this->row()->locked_until);

            $this->wrongPassword(1);
            $this->assertStringContainsString('tạm khóa', session('errors')->first('email'));
            $this->assertStringNotContainsString('chủ quán', session('errors')->first('email'));
            $this->assertSame(now()->addMinutes($minutes)->timestamp, Carbon::parse($this->row()->locked_until)->timestamp);

            // The right password is refused too, and trying during the lock does not count.
            $this->signIn(self::RIGHT)->assertSessionHasErrors('email');
            $this->wrongPassword(1);
            $this->assertGuest('customer');
            $this->assertSame($count, (int) $this->row()->failed_login_count);
            $this->travel($minutes)->minutes();
        }

        $logs = DB::table('audit_logs')->where('action', 'auth.customer_temp_locked')->get();
        $this->assertCount(4, $logs);
        $this->assertSame([null, 'customer', $this->customer->id], [$logs[0]->user_id, $logs[0]->subject_type, (int) $logs[0]->subject_id]);
        $this->assertStringNotContainsString('lan@example.com', $logs[0]->details);
        $this->signIn(self::RIGHT)->assertRedirect('/tai-khoan');
    }

    public function test_the_right_password_starts_the_count_again(): void
    {
        $this->wrongPassword(4);
        $this->signIn(self::RIGHT)->assertRedirect('/tai-khoan');
        $this->assertSame(0, (int) $this->row()->failed_login_count);

        $this->post('/tai-khoan/dang-xuat');
        $this->wrongPassword(4);
        $this->assertNull($this->row()->locked_until);
    }

    public function test_a_wrong_password_sent_while_another_one_locks_leaves_that_lock_alone(): void
    {
        $this->wrongPassword(5);
        $lock = $this->row()->locked_until;

        $answer = app(LoginAttemptService::class)->countCustomerFailure($this->customer->id, 'Mozilla/5.0');

        $this->assertSame(Carbon::parse($lock)->timestamp, $answer?->timestamp);
        $this->assertSame([5, $lock], [(int) $this->row()->failed_login_count, $this->row()->locked_until]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.customer_temp_locked')->count());
    }

    public function test_a_new_password_opens_the_account(): void
    {
        $this->wrongPassword(5);
        $this->post('/tai-khoan/dat-lai-mat-khau', [
            'token' => Password::broker('customers')->createToken($this->customer), 'email' => 'lan@example.com',
            'password' => 'mat-khau-moi-2', 'password_confirmation' => 'mat-khau-moi-2',
        ])->assertRedirect('/tai-khoan/dang-nhap');
        $this->assertSame([0, null], [(int) $this->row()->failed_login_count, $this->row()->locked_until]);
        $this->signIn('mat-khau-moi-2')->assertRedirect('/tai-khoan');

        DB::table('customers')->where('id', $this->customer->id)->update(['failed_login_count' => 3]);
        $this->post('/tai-khoan/mat-khau', ['current_password' => 'mat-khau-moi-2', 'password' => 'mat-khau-moi-3', 'password_confirmation' => 'mat-khau-moi-3'])->assertSessionHasNoErrors();
        $this->assertSame(0, (int) $this->row()->failed_login_count);
    }

    public function test_a_staff_account_with_the_same_email_is_not_touched(): void
    {
        $staff = User::factory()->create(['email' => 'lan@example.com', 'role' => 'cashier']);
        $this->wrongPassword(5);

        $this->assertSame([0, null], [(int) $staff->fresh()->failed_login_count, $staff->fresh()->locked_until]);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'auth.account_temp_locked')->count());
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
    }

    public function test_the_owner_opens_a_locked_account_and_the_customer_signs_in_at_once(): void
    {
        $this->wrongPassword(5);
        $this->signIn(self::RIGHT)->assertSessionHasErrors('email');
        $owner = $this->staff('owner');
        $unlock = route('e01.customers.unlock-login', $this->customer->id);

        $this->actingAs($owner)->get(route('e01.customers.show', $this->customer->id))->assertOk()
            ->assertSee('Khóa tạm đến '.substr($this->row()->locked_until, 11, 5))->assertSee('Mở khóa đăng nhập')->assertSee($unlock);
        $this->post($unlock)->assertRedirect(route('e01.customers.show', $this->customer->id))->assertSessionHas('success', 'Đã mở khóa đăng nhập website cho khách.');

        $this->assertSame([0, null], [(int) $this->row()->failed_login_count, $this->row()->locked_until]);
        $log = DB::table('audit_logs')->where('action', 'auth.customer_unlocked')->get();
        $this->assertSame([[$owner->id, 'customer', $this->customer->id]], $log->map(fn (object $row): array => [(int) $row->user_id, $row->subject_type, (int) $row->subject_id])->all());
        $this->assertSame(['Khóa tạm tài khoản khách do sai mật khẩu', 'Mở khóa đăng nhập cho khách'], array_map(AuditNames::action(...), ['auth.customer_temp_locked', 'auth.customer_unlocked']));

        $this->signIn(self::RIGHT)->assertSessionHasNoErrors()->assertRedirect('/tai-khoan');
    }

    public function test_the_button_also_takes_back_wrong_passwords_that_have_not_locked_the_account_and_a_second_press_does_nothing(): void
    {
        $this->wrongPassword(3);
        $page = route('e01.customers.show', $this->customer->id);
        $unlock = route('e01.customers.unlock-login', $this->customer->id);

        $this->actingAs($this->staff('owner'))->get($page)->assertOk()->assertSee('Nhập sai mật khẩu 3 lần')->assertDontSee('Khóa tạm đến')->assertSee($unlock);
        $this->postJson($unlock)->assertOk()->assertJsonPath('data.unlocked', true);
        $this->postJson($unlock)->assertOk()->assertJsonPath('data.unlocked', false);

        $this->assertSame(0, (int) $this->row()->failed_login_count);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.customer_unlocked')->count());
        $this->get($page)->assertOk()->assertDontSee('Đăng nhập website')->assertDontSee($unlock);
        $this->postJson(route('e01.customers.unlock-login', 999999))->assertNotFound();
    }

    public function test_only_staff_who_may_edit_customers_can_open_an_account(): void
    {
        $this->wrongPassword(5);
        $page = route('e01.customers.show', $this->customer->id);
        $unlock = route('e01.customers.unlock-login', $this->customer->id);
        $this->post($unlock)->assertRedirect('/login');

        // Quản lý và marketing chỉ có quyền xem: thấy đang khóa nhưng không có nút.
        foreach (['manager', 'marketing'] as $role) {
            $this->actingAs($this->staff($role))->get($page)->assertOk()->assertSee('Khóa tạm đến')->assertDontSee($unlock);
        }
        foreach (['manager', 'marketing', 'cashier', 'barista', 'waiter', 'warehouse', 'accountant'] as $role) {
            $this->actingAs($this->staff($role))->post($unlock)->assertForbidden();
        }
        $this->assertSame([5, 0], [(int) $this->row()->failed_login_count, DB::table('audit_logs')->where('action', 'auth.customer_unlocked')->count()]);

        // Chủ quán cấp quyền sửa hồ sơ khách (F02) thì quản lý mở được.
        DB::table('role_permissions')->insert(['role' => 'manager', 'permission' => 'crm.edit', 'allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->staff('manager'))->post($unlock)->assertRedirect($page);
        $this->assertNull($this->row()->locked_until);
    }

    /**
     * The web runs on the new code as soon as it is copied, before the owner has run the migration.
     */
    public function test_customers_still_sign_in_before_the_migration_has_run(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['failed_login_count', 'locked_until']));

        $this->wrongPassword(6);
        $this->assertSame('Email hoặc mật khẩu chưa đúng.', session('errors')->first('email'));
        $this->signIn(self::RIGHT)->assertRedirect('/tai-khoan');

        $this->actingAs($this->staff('owner'))->get(route('e01.customers.show', $this->customer->id))->assertOk()->assertDontSee('Đăng nhập website');
        $this->postJson(route('e01.customers.unlock-login', $this->customer->id))->assertOk()->assertJsonPath('data.unlocked', false);
    }
}
