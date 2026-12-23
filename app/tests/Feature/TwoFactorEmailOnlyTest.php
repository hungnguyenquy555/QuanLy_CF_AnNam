<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TwoFactorEmailOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_only_owner_can_get_a_code_to_change_email_or_turn_two_factor_off(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'annamcafe@gmail.com', 'mail.mailers.smtp.username' => 'annamcafe@gmail.com', 'mail.mailers.smtp.password' => 'app-password']);
        $codes = [];
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$codes) {
            preg_match('/(\d{6})/', $text, $match);
            $codes[] = $match[1];

            return null;
        });
        $owner = User::factory()->create([
            'role' => 'owner', 'password' => 'mat-khau-chu-quan-dai',
            'two_factor_email' => 'chuquan@gmail.com', 'two_factor_email_verified_at' => now(),
            'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => json_encode([]),
        ]);

        $this->actingAs($owner)->get('/account/two-factor')->assertOk()
            ->assertSee('Đang dùng: mỗi lần đăng nhập')
            ->assertSee('Đổi sang email nhận mã khác');

        // Without a code from the mailbox the change is refused, as before.
        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'moi@gmail.com', 'current_password' => 'mat-khau-chu-quan-dai', 'code' => '123456'])
            ->assertSessionHasErrors('code');

        $this->actingAs($owner)->post('/account/two-factor/email/code')->assertSessionHas('success');
        $this->assertCount(1, $codes);
        $this->actingAs($owner)->post('/account/two-factor/email', ['otp_email' => 'moi@gmail.com', 'current_password' => 'mat-khau-chu-quan-dai', 'code' => $codes[0]])
            ->assertSessionHasNoErrors();
        $this->assertCount(2, $codes, 'A confirmation code goes to the new email.');

        // Turning two-factor off also works with a code from the email.
        $this->travel(2)->minutes();
        $this->actingAs($owner)->post('/account/two-factor/email/code')->assertSessionHas('success');
        $this->actingAs($owner)->post('/account/two-factor/disable', ['current_password' => 'mat-khau-chu-quan-dai', 'code' => end($codes)])
            ->assertSessionHasNoErrors();
        $this->assertNull($owner->fresh()->two_factor_confirmed_at);
    }
}
