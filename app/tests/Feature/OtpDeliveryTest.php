<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TwoFactorEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OtpDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_free_email_codes_turn_on_two_factor_and_work_at_sign_in(): void
    {
        config(['mail.default' => 'log']);
        $this->assertFalse(TwoFactorEmail::configured());
        config(['mail.default' => 'array', 'mail.from.address' => 'annamcafe@gmail.com']);
        $this->assertFalse(TwoFactorEmail::configured());
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.username' => 'annamcafe@gmail.com', 'mail.mailers.smtp.password' => 'app-password']);
        $this->assertTrue(TwoFactorEmail::configured());
        $codes = [];
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$codes) {
            preg_match('/(\d{6})/', $text, $match);
            $codes[] = $match[1];

            return null;
        });

        $owner = User::factory()->create(['role' => 'owner', 'email' => 'admin@annam.local', 'password' => 'mat-khau-chu-quan-dai']);
        $this->actingAs($owner)->get('/account/two-factor')->assertOk()->assertSee('Miễn phí');
        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'chuquan@gmail.com', 'current_password' => 'sai-mat-khau'])->assertSessionHasErrors('current_password');
        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'chuquan@gmail.com', 'current_password' => 'mat-khau-chu-quan-dai'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post('/account/two-factor/email/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($owner)->post('/account/two-factor/email/verify', ['code' => end($codes)])->assertSessionHas('recovery_codes');
        $owner->refresh();
        $this->assertSame('chuquan@gmail.com', $owner->two_factor_email);
        $this->assertNotNull($owner->two_factor_confirmed_at);
        $this->post('/logout');

        $this->withSession(['two_factor.email_code' => ['user_id' => $owner->id], 'two_factor.email_sent_at' => now()->timestamp])
            ->post('/login', ['email' => 'admin@annam.local', 'password' => 'mat-khau-chu-quan-dai'])
            ->assertRedirect(route('two-factor.challenge'))
            ->assertSessionMissing('two_factor.email_code')
            ->assertSessionMissing('two_factor.email_sent_at');
        $this->get(route('two-factor.challenge'))->assertOk()->assertSee('ch•••@gmail.com');
        $this->post(route('two-factor.email'))->assertSessionHasNoErrors();
        $this->post('/login/two-factor', ['code' => '111111'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/two-factor', ['code' => end($codes)])->assertRedirect();
        $this->assertAuthenticatedAs($owner);

        $this->artisan('cafe:otp-status')->assertSuccessful();
        $this->artisan('cafe:otp-test chuquan@gmail.com')->assertSuccessful();
        $this->artisan('cafe:reset-owner-2fa')->expectsQuestion('Mật khẩu mới', '')->assertSuccessful();
        $this->assertNull($owner->fresh()->two_factor_email);
    }
}
