<?php

namespace Tests\Feature\F01;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountPagesTest extends TestCase
{
    use RefreshDatabase;

    private const ANDROID_CHROME = 'Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    private function openSession(User $user, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'ip_address' => '192.168.1.20', 'user_agent' => self::ANDROID_CHROME,
            'payload' => '', 'last_activity' => now()->timestamp,
        ]);
    }

    public function test_every_account_page_opens_and_only_managers_reach_the_lock_page(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Lan']);
        $this->openSession($owner, str_repeat('a', 40));

        foreach (['f01.index', 'f01.profile', 'f01.sessions', 'f01.login-history'] as $page) {
            $this->actingAs($owner)->get(route($page))->assertOk()->assertSee('Khóa và mở khóa tài khoản');
            $this->actingAs($cashier)->get(route($page))->assertOk()->assertDontSee('Khóa và mở khóa tài khoản');
        }
        $this->actingAs($owner)->get(route('f01.security'))->assertOk()->assertSee('Lan');
        $this->actingAs($cashier)->get(route('f01.security'))->assertForbidden();
    }

    public function test_sign_ins_are_listed_with_device_and_address_and_staff_see_only_their_own(): void
    {
        $barista = User::factory()->create(['role' => 'barista', 'password' => 'mat-khau-dung']);
        $coworker = User::factory()->create(['role' => 'barista', 'password' => 'mat-khau-dung']);
        $this->withHeader('User-Agent', self::ANDROID_CHROME);

        $this->post('/login', ['email' => $coworker->email, 'password' => 'sai-mat-khau'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $barista->email, 'password' => 'sai-mat-khau'])->assertSessionHasErrors('email');
        $this->assertNull($barista->fresh()->last_login_at);
        $this->post('/login', ['email' => $barista->email, 'password' => 'mat-khau-dung'])->assertSessionHasNoErrors();
        $this->assertNotNull($barista->fresh()->last_login_at);

        $this->get(route('f01.login-history'))->assertOk()->assertViewHas('logs', function ($logs): bool {
            return $logs->pluck('action')->all() === ['auth.login', 'auth.login_failed']
                && $logs->pluck('device_label')->unique()->all() === ['Google Chrome trên Android']
                && $logs->pluck('ip_address')->unique()->all() === ['127.0.0.1'];
        });
        $this->get(route('f01.login-history', ['ip' => '10.9.9.9']))->assertViewHas('logs', fn ($logs): bool => $logs->isEmpty());
        $this->get(route('f01.login-history', ['user_id' => $coworker->id]))->assertForbidden();
    }

    public function test_your_photo_shows_in_the_top_bar_of_every_page(): void
    {
        Storage::fake('local');
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Lan']);
        $this->actingAs($cashier)->get('/staff')->assertOk()->assertDontSee('profile/avatar');

        $pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->post(route('f01.profile.update'), ['name' => 'Lan', 'email' => $cashier->email, 'avatar' => UploadedFile::fake()->createWithContent('lan.png', $pixel)])->assertSessionHasNoErrors();
        $url = $cashier->refresh()->ownAvatarUrl();
        $this->assertNotNull($url);
        $this->get('/staff')->assertOk()->assertSee($url, false);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');

        Storage::disk('local')->delete($cashier->avatar_path);
        $this->get('/staff')->assertOk()->assertDontSee('profile/avatar');
    }

    public function test_changing_your_own_email_needs_the_password_and_a_new_verification(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'annamcafe@gmail.com', 'mail.mailers.smtp.username' => 'annamcafe@gmail.com', 'mail.mailers.smtp.password' => 'app-password']);
        Mail::shouldReceive('raw')->once();
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Lan', 'email' => 'lan@annam.test', 'password' => 'mat-khau-dung']);
        $change = ['name' => 'Lan', 'email' => 'lan.moi@annam.test', 'phone' => '0901234567'];

        $this->actingAs($cashier)->post(route('f01.profile.update'), $change + ['current_password' => 'sai'])->assertSessionHasErrors('current_password');
        $this->assertSame('lan@annam.test', $cashier->fresh()->email);

        $this->actingAs($cashier)->post(route('f01.profile.update'), $change + ['current_password' => 'mat-khau-dung'])
            ->assertRedirect(route('f01.profile'))->assertSessionHas('success');
        $this->assertSame('lan.moi@annam.test', $cashier->fresh()->email);
        $this->assertNull($cashier->fresh()->email_verified_at);

        DB::table('users')->where('id', $cashier->id)->update(['email_verified_at' => now()]);
        $this->actingAs($cashier->fresh())->post(route('f01.profile.update'), ['name' => 'Nguyễn Thị Lan'] + $change)->assertSessionHasNoErrors();
        $this->assertSame('Nguyễn Thị Lan', $cashier->fresh()->name);
        $this->assertNotNull($cashier->fresh()->email_verified_at);
    }

    public function test_staff_sign_out_their_own_devices_but_not_someone_elses(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $barista = User::factory()->create(['role' => 'barista']);
        $this->openSession($cashier, str_repeat('c', 40));
        $this->openSession($barista, str_repeat('b', 40));

        $this->actingAs($cashier)->get(route('f01.sessions'))->assertOk()->assertSee('Google Chrome trên Android')->assertSee('192.168.1.20');
        $this->actingAs($cashier)->post(route('f01.sessions.revoke', str_repeat('b', 40)))->assertNotFound();
        $this->actingAs($cashier)->post(route('f01.sessions.revoke', str_repeat('c', 40)))->assertRedirect(route('f01.sessions'));

        $this->assertDatabaseMissing('sessions', ['id' => str_repeat('c', 40)]);
        $this->assertDatabaseHas('sessions', ['id' => str_repeat('b', 40)]);
    }

    public function test_owner_locks_an_account_with_a_reason_and_deleted_accounts_stay_closed(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'password' => 'mat-khau-dung']);
        $deleted = User::factory()->create(['role' => 'barista', 'name' => 'Đã nghỉ việc', 'active' => false]);
        DB::table('users')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        $this->openSession($cashier, str_repeat('c', 40));
        $this->openSession($cashier, str_repeat('d', 40));
        DB::table('sessions')->where('id', str_repeat('d', 40))->update(['last_activity' => now()->subDay()->timestamp]);

        $this->actingAs($owner)->get(route('f01.security'))
            ->assertViewHas('accounts', fn ($accounts): bool => $accounts->firstWhere('id', $cashier->id)->active_sessions === 1);
        $this->actingAs($owner)->post(route('f01.security.lock', $cashier->id))->assertSessionHasErrors('reason');
        $this->actingAs($owner)->post(route('f01.security.lock', $cashier->id), ['reason' => 'Mất điện thoại'])->assertRedirect(route('f01.security'));
        $this->assertFalse((bool) $cashier->fresh()->active);
        $this->assertDatabaseMissing('sessions', ['user_id' => $cashier->id]);

        $this->actingAs($owner)->get(route('f01.security'))->assertOk()->assertDontSee('Đã nghỉ việc');
        $this->actingAs($owner)->post(route('f01.security.unlock', $deleted->id), ['reason' => 'Thử mở lại'])->assertNotFound();
        $this->actingAs($owner)->post(route('f01.security.unlock', $cashier->id), ['reason' => 'Đã tìm lại điện thoại'])->assertRedirect(route('f01.security'));
        $this->assertTrue((bool) $cashier->fresh()->active);
    }
}
