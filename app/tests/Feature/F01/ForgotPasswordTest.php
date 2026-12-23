<?php

namespace Tests\Feature\F01;

use App\Models\Customer;
use App\Models\User;
use App\Notifications\CustomerResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'MatKhauMoi2026';

    /** @var list<string> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://annamcafe.test']);
    }

    private function mailboxWorks(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'annamcafe@gmail.com', 'mail.mailers.smtp.username' => 'annamcafe@gmail.com', 'mail.mailers.smtp.password' => 'app-password']);
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text): void {
            $this->mails[] = $text;
        });
    }

    public function test_the_sign_in_page_offers_a_reset_only_when_email_can_be_sent(): void
    {
        $waiter = User::factory()->create(['role' => 'waiter']);
        $this->get('/login')->assertOk()->assertDontSee(route('f01.password.forgot'))->assertSee('Liên hệ chủ quán');
        $this->get(route('f01.password.forgot'))->assertOk()->assertSee('nhờ chủ quán cấp mật khẩu mới');
        $this->post(route('f01.password.forgot.send'), ['email' => $waiter->email])->assertSessionHasErrors('email');
        $this->assertDatabaseCount('password_reset_tokens', 0);

        $this->mailboxWorks();
        $this->get('/login')->assertOk()->assertSee(route('f01.password.forgot'));
        $this->get(route('f01.password.forgot'))->assertOk()->assertSee('Gửi liên kết');
    }

    public function test_a_staff_member_sets_a_new_password_once_with_the_link_from_the_email(): void
    {
        $this->mailboxWorks();
        $waiter = User::factory()->create(['role' => 'waiter', 'email' => 'lan@example.com']);
        DB::table('sessions')->insert(['id' => str_repeat('a', 40), 'user_id' => $waiter->id, 'payload' => '', 'last_activity' => now()->timestamp]);

        $this->post('http://ke-xau.test/sys/f01/forgot-password', ['email' => 'Lan@Example.com'])->assertSessionHas('success');
        $this->assertCount(1, $this->mails);
        $this->assertSame(1, preg_match('#https://annamcafe\.test(/sys/f01/reset-password/([A-Za-z0-9]{64}))#', $this->mails[0], $link));
        $this->assertStringNotContainsString('ke-xau.test', $this->mails[0]);

        $this->get($link[1])->assertOk()->assertSee('Đặt mật khẩu mới');
        $answer = ['token' => $link[2], 'email' => 'lan@example.com', 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];
        $this->post(route('f01.password.reset.submit'), $answer)->assertRedirect('/login')->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $waiter->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['user_id' => $waiter->id]);
        $this->post(route('f01.password.reset.submit'), $answer)->assertSessionHasErrors('email');
    }

    public function test_an_unknown_or_locked_account_gets_the_same_answer_and_no_email(): void
    {
        $this->mailboxWorks();
        $locked = User::factory()->create(['role' => 'waiter', 'active' => false]);
        $known = User::factory()->create(['role' => 'waiter']);

        $answers = collect([$known->email, $locked->email, 'khong-co@example.com'])
            ->map(fn (string $email): ?string => $this->post(route('f01.password.forgot.send'), ['email' => $email])->getSession()->get('success'));

        $this->assertNotNull($answers->first());
        $this->assertCount(1, $answers->unique());
        $this->assertCount(1, $this->mails);
    }

    public function test_a_guests_reset_link_also_uses_the_shops_own_address(): void
    {
        $customer = Customer::query()->forceCreate(['name' => 'Lan', 'email' => 'lan@example.com', 'phone' => '0900000001', 'password' => 'mat-khau-cu']);
        $this->app->instance('request', request()->create('http://ke-xau.test/tai-khoan/quen-mat-khau', 'POST'));

        $this->assertStringStartsWith('https://annamcafe.test/tai-khoan/dat-lai-mat-khau/abc', (new CustomerResetPassword('abc'))->toMail($customer)->actionUrl);
    }
}
