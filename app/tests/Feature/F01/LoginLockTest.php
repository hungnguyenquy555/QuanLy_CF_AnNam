<?php

namespace Tests\Feature\F01;

use App\Domains\System\Services\F01_Auth\LoginAttemptService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LoginLockTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(User|string $account, string $password): TestResponse
    {
        // The per-minute limit is tested elsewhere: keep clear of it so only the account lock is at work.
        $this->travel(61)->seconds();

        return $this->post('/login', ['email' => is_string($account) ? $account : $account->email, 'password' => $password]);
    }

    public function test_five_wrong_passwords_lock_the_account_for_15_minutes_even_for_the_right_password(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'password' => 'mat-khau-dung']);
        $barista = User::factory()->create(['role' => 'barista', 'password' => 'mat-khau-dung']);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->signIn($cashier, 'sai-mat-khau')->assertSessionHasErrors(['email' => 'Email hoặc mật khẩu chưa đúng.']);
        }
        $locked = 'Tài khoản đang tạm khóa vì nhập sai mật khẩu nhiều lần. Hãy thử lại sau %d phút, bấm "Quên mật khẩu?" hoặc nhờ chủ quán mở khóa.';
        $this->signIn($cashier, 'sai-mat-khau')->assertSessionHasErrors(['email' => sprintf($locked, 15)]);
        $this->signIn($cashier, 'mat-khau-dung')->assertSessionHasErrors(['email' => sprintf($locked, 14)]);
        $this->assertGuest();
        $this->assertSame(5, (int) $cashier->fresh()->failed_login_count);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.account_temp_locked')->where('subject_id', $cashier->id)->count());

        // Only this account waits; the others sign in as usual.
        $this->signIn($barista, 'mat-khau-dung')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($barista);
        auth()->logout();

        $this->travel(15)->minutes();
        $this->signIn($cashier, 'mat-khau-dung')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($cashier);
        $this->assertSame(0, (int) $cashier->fresh()->failed_login_count);
        $this->assertNull($cashier->fresh()->locked_until);
    }

    /**
     * SQLite tells "Cashier@" from "cashier@", MySQL does not: whatever the letter case, it is one account with one count.
     */
    public function test_wrong_passwords_in_mixed_letter_case_share_one_count_and_capitals_still_sign_in_after_the_lock(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'email' => 'cashier@example.test', 'password' => 'mat-khau-dung']);
        $other = User::factory()->create(['role' => 'cashier', 'password' => 'mat-khau-dung']);

        foreach (['Cashier@Example.Test', 'cashier@example.test', 'Cashier@Example.Test', 'cashier@example.test'] as $email) {
            $this->signIn($email, 'sai-mat-khau')->assertSessionHasErrors(['email' => 'Email hoặc mật khẩu chưa đúng.']);
        }
        $this->assertNull($cashier->fresh()->locked_until);
        $this->signIn('Cashier@Example.Test', 'sai-mat-khau')->assertSessionHasErrors('email');

        $this->assertSame(5, (int) $cashier->fresh()->failed_login_count);
        $this->assertSame(now()->addMinutes(15)->toDateTimeString(), (string) $cashier->fresh()->locked_until);
        $this->assertSame(0, (int) $other->fresh()->failed_login_count);
        $this->assertSame([$cashier->id], DB::table('audit_logs')->where('action', 'auth.account_temp_locked')->pluck('subject_id')->map(fn ($id): int => (int) $id)->all());

        $this->signIn('CASHIER@EXAMPLE.TEST', 'mat-khau-dung')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->travel(15)->minutes();
        $this->signIn('CASHIER@EXAMPLE.TEST', 'mat-khau-dung')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($cashier);
        $this->assertSame(0, (int) $cashier->fresh()->failed_login_count);
    }

    public function test_the_limit_of_five_tries_a_minute_counts_mixed_letter_case_as_one_email(): void
    {
        User::factory()->create(['role' => 'cashier', 'email' => 'cashier@example.test', 'password' => 'mat-khau-dung']);

        foreach (['Cashier@Example.Test', 'cashier@example.test', 'CASHIER@example.test', ' cashier@EXAMPLE.test ', 'Cashier@example.test'] as $email) {
            $this->post('/login', ['email' => $email, 'password' => 'sai-mat-khau'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'cashier@Example.test', 'password' => 'mat-khau-dung'])->assertSessionHasErrors(['action' => 'Bạn thao tác quá nhanh. Hãy chờ một chút rồi thử lại.']);

        $this->assertGuest();
    }

    public function test_after_a_lock_runs_out_it_takes_five_new_wrong_passwords_to_lock_again(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'password' => 'mat-khau-dung']);
        $wrong = 'Email hoặc mật khẩu chưa đúng.';
        $locked = 'Tài khoản đang tạm khóa vì nhập sai mật khẩu nhiều lần. Hãy thử lại sau %d phút, bấm "Quên mật khẩu?" hoặc nhờ chủ quán mở khóa.';

        // Attempts 5, 10 and 15 lock for 15, 30 and 60 minutes; the four attempts before each of them only say "wrong".
        foreach ([5 => 15, 10 => 30, 15 => 60] as $lockingAttempt => $minutes) {
            for ($attempt = $lockingAttempt - 4; $attempt < $lockingAttempt; $attempt++) {
                $this->signIn($cashier, 'sai-mat-khau')->assertSessionHasErrors(['email' => $wrong]);
                $this->assertSame($attempt, (int) $cashier->fresh()->failed_login_count);
                $this->assertNull($cashier->fresh()->locked_until, "Lần sai {$attempt} không được khóa tài khoản.");
            }
            $this->signIn($cashier, 'sai-mat-khau')->assertSessionHasErrors(['email' => sprintf($locked, $minutes)]);
            // While the lock runs, right and wrong passwords are both refused and neither is counted.
            $this->signIn($cashier, 'mat-khau-dung')->assertSessionHasErrors(['email' => sprintf($locked, $minutes - 1)]);
            $this->signIn($cashier, 'sai-mat-khau')->assertSessionHasErrors(['email' => sprintf($locked, $minutes - 2)]);
            $this->assertGuest();
            $this->assertSame($lockingAttempt, (int) $cashier->fresh()->failed_login_count);
            $this->travel($minutes)->minutes();
        }
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'auth.account_temp_locked')->where('subject_id', $cashier->id)->count());

        $this->signIn($cashier, 'mat-khau-dung')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($cashier);
        $this->assertSame(0, (int) $cashier->fresh()->failed_login_count);
        $this->assertNull($cashier->fresh()->locked_until);
    }

    public function test_a_wrong_password_sent_at_the_same_moment_does_not_lift_the_running_lock(): void
    {
        $until = now()->addMinutes(15)->startOfSecond();
        $cashier = User::factory()->create(['role' => 'cashier', 'failed_login_count' => 5, 'locked_until' => $until]);

        $this->assertTrue($until->equalTo(app(LoginAttemptService::class)->countFailure($cashier->id, null)));
        $this->assertSame(5, (int) $cashier->fresh()->failed_login_count);
        $this->assertTrue($until->equalTo($cashier->fresh()->locked_until));
    }

    public function test_a_new_password_from_the_owner_opens_the_account_at_once(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'password' => 'mat-khau-dung', 'failed_login_count' => 5, 'locked_until' => now()->addHour()]);

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/password', ['password' => 'mat-khau-moi-2026', 'password_confirmation' => 'mat-khau-moi-2026'])->assertSessionHasNoErrors();
        auth()->logout();

        $this->signIn($cashier, 'mat-khau-moi-2026')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_a_successful_sign_in_starts_the_count_again(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'password' => 'mat-khau-dung']);

        foreach ([1, 2] as $round) {
            for ($attempt = 1; $attempt <= 4; $attempt++) {
                $this->signIn($cashier, 'sai-mat-khau')->assertSessionHasErrors(['email' => 'Email hoặc mật khẩu chưa đúng.']);
            }
            $this->signIn($cashier, 'mat-khau-dung')->assertSessionHasNoErrors();
            auth()->logout();
        }
        $this->assertSame(0, (int) $cashier->fresh()->failed_login_count);
    }
}
