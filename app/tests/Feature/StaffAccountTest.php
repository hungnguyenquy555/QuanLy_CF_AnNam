<?php

namespace Tests\Feature;

use App\Domains\Shared\RbacService;
use App\Models\User;
use App\Support\ShopMailbox;
use App\Support\ShopSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StaffAccountTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pretend the shop mailbox works and collect every email "sent".
     *
     * @return \ArrayObject<int, array{text: string}>
     */
    private function fakeMailbox(): \ArrayObject
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'annamcafe@gmail.com', 'mail.mailers.smtp.username' => 'annamcafe@gmail.com', 'mail.mailers.smtp.password' => 'app-password']);
        $sent = new \ArrayObject;
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use ($sent) {
            $sent[] = ['text' => $text];

            return null;
        });

        return $sent;
    }

    private function linkIn(string $text): string
    {
        preg_match('#https?://\S+#', $text, $match);

        return $match[0];
    }

    public function test_owner_gives_any_staff_role_and_the_previous_one_no_longer_counts(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->post('/admin/users', ['name' => 'Hà', 'email' => 'ha@annam.test', 'password' => 'mat-khau-moi-dai-du', 'role' => 'manager'])->assertSessionHas('success');
        $ha = User::query()->where('email', 'ha@annam.test')->firstOrFail();
        // The employee file writes the main role and any extra ones to this table.
        DB::table('user_roles')->insert([['user_id' => $ha->id, 'role_code' => 'manager'], ['user_id' => $ha->id, 'role_code' => 'waiter']]);
        $this->assertTrue(RbacService::allowed('reports.view', $ha));

        $this->actingAs($owner)->post('/admin/users/'.$ha->id.'/role', ['role' => 'warehouse'])->assertSessionHas('success');

        $this->assertEqualsCanonicalizing(['warehouse', 'waiter'], RbacService::rolesOf($ha->fresh()));
        $this->assertFalse(RbacService::allowed('reports.view', $ha->fresh()));
        $this->actingAs($owner)->get('/admin/users')->assertOk()->assertSee('Thủ kho')->assertSee('Kiêm: Phục vụ');
        $this->actingAs($owner)->post('/admin/users', ['name' => 'X', 'email' => 'x@annam.test', 'password' => 'mat-khau-moi-dai-du', 'role' => 'owner'])->assertSessionHasErrors('role');
    }

    public function test_owner_renames_staff_and_a_new_email_must_be_verified_again(): void
    {
        $sent = $this->fakeMailbox();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Lan', 'email' => 'lan@annam.test']);
        User::factory()->create(['role' => 'barista', 'email' => 'minh@annam.test']);

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/profile', ['name' => 'Lan', 'email' => 'minh@annam.test', 'managing' => $cashier->id])
            ->assertSessionHasErrors('email');

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/profile', ['name' => 'Nguyễn Thị Lan', 'email' => 'Lan.Moi@Gmail.com'])
            ->assertRedirect()->assertSessionHas('success');

        $cashier->refresh();
        $this->assertSame('Nguyễn Thị Lan', $cashier->name);
        $this->assertSame('lan.moi@gmail.com', $cashier->email);
        $this->assertNull($cashier->email_verified_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.profile_changed', 'subject_id' => $cashier->id, 'user_id' => $owner->id]);
        $this->assertCount(1, $sent);

        $this->post('/logout');
        $this->get(parse_url($this->linkIn($sent[0]['text']), PHP_URL_PATH).'?'.parse_url($this->linkIn($sent[0]['text']), PHP_URL_QUERY))
            ->assertOk()->assertSee('Đã xác thực email');
        $this->assertNotNull($cashier->fresh()->email_verified_at);
    }

    public function test_verification_link_is_rejected_when_tampered_or_after_the_email_changes(): void
    {
        $sent = $this->fakeMailbox();
        $owner = User::factory()->create(['role' => 'owner']);
        $barista = User::factory()->unverified()->create(['role' => 'barista', 'email' => 'thao@annam.test']);

        $this->actingAs($owner)->post('/admin/users/'.$barista->id.'/send-verification')->assertSessionHas('success');
        $link = $this->linkIn($sent[0]['text']);
        $path = parse_url($link, PHP_URL_PATH).'?'.parse_url($link, PHP_URL_QUERY);

        $this->post('/logout');
        $this->get(str_replace('signature=', 'signature=0', $path))->assertOk()->assertSee('Link không còn dùng được');
        $this->assertNull($barista->fresh()->email_verified_at);

        $barista->forceFill(['email' => 'thao-moi@annam.test'])->save();
        $this->get($path)->assertOk()->assertSee('Link không còn dùng được');
        $this->assertNull($barista->fresh()->email_verified_at);
    }

    public function test_owner_deletes_staff_by_archiving_the_account(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'password' => 'mat-khau-chu-quan-dai']);
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Hùng', 'email' => 'hung@annam.test', 'password' => 'mat-khau-thu-ngan-dai']);

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/delete', ['current_password' => 'sai-mat-khau'])
            ->assertSessionHasErrors('current_password');
        $this->assertNull($cashier->fresh()->deleted_at);

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/delete', ['current_password' => 'mat-khau-chu-quan-dai'])
            ->assertRedirect()->assertSessionHas('success');

        $archived = DB::table('users')->where('id', $cashier->id)->first();
        $this->assertNotNull($archived, 'The account row is kept for history, never hard-deleted.');
        $this->assertNotNull($archived->deleted_at);
        $this->assertFalse((bool) $archived->active);
        $this->assertSame('Hùng', $archived->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.deleted', 'subject_id' => $cashier->id, 'user_id' => $owner->id]);

        $this->actingAs($owner)->get('/admin/users')->assertOk()->assertDontSee('hung@annam.test')->assertSee('1 tài khoản đã xóa');
        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/toggle-active')->assertNotFound();

        // The freed email can be given to a new staff member.
        $this->actingAs($owner)->post('/admin/users', ['name' => 'Hùng mới', 'email' => 'hung@annam.test', 'password' => 'mat-khau-moi-dai-du', 'role' => 'cashier'])
            ->assertSessionHasNoErrors();

        $this->post('/logout');
        $this->post('/login', ['email' => $archived->email, 'password' => 'mat-khau-thu-ngan-dai'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_staff_with_an_open_cash_shift_cannot_be_deleted_and_owner_cannot_be_managed(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'password' => 'mat-khau-chu-quan-dai']);
        $otherOwner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        DB::table('cash_shifts')->insert(['opened_by' => $cashier->id, 'opened_at' => now(), 'opening_cash' => 500000, 'status' => 'open', 'open_marker' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->post('/admin/users/'.$cashier->id.'/delete', ['current_password' => 'mat-khau-chu-quan-dai'])
            ->assertSessionHasErrors('delete_'.$cashier->id);
        $this->assertNull($cashier->fresh()->deleted_at);

        $this->actingAs($owner)->post('/admin/users/'.$otherOwner->id.'/delete', ['current_password' => 'mat-khau-chu-quan-dai'])->assertForbidden();
        $this->actingAs($owner)->post('/admin/users/'.$otherOwner->id.'/profile', ['name' => 'X', 'email' => 'x@annam.test'])->assertForbidden();
        $this->actingAs($cashier)->post('/admin/users/'.$cashier->id.'/profile', ['name' => 'X', 'email' => 'x@annam.test'])->assertForbidden();
    }

    public function test_unverified_staff_cannot_sign_in_when_the_owner_requires_verification(): void
    {
        $sent = $this->fakeMailbox();
        ShopSettings::save(['require_staff_email_verification' => '1']);
        $barista = User::factory()->unverified()->create(['role' => 'barista', 'email' => 'thai@annam.test', 'password' => 'mat-khau-pha-che-dai']);

        $this->post('/login', ['email' => 'thai@annam.test', 'password' => 'mat-khau-pha-che-dai'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertCount(1, $sent);
        // A second attempt within 10 minutes does not send another email.
        $this->post('/login', ['email' => 'thai@annam.test', 'password' => 'mat-khau-pha-che-dai'])->assertSessionHasErrors('email');
        $this->assertCount(1, $sent);

        $link = $this->linkIn($sent[0]['text']);
        $this->get(parse_url($link, PHP_URL_PATH).'?'.parse_url($link, PHP_URL_QUERY))->assertSee('Đã xác thực email');
        $this->post('/login', ['email' => 'thai@annam.test', 'password' => 'mat-khau-pha-che-dai'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($barista->fresh());
    }

    public function test_owner_saves_the_gmail_mailbox_on_the_settings_page(): void
    {
        $this->fakeMailboxCapture($sent);
        config(['mail.default' => 'log']);
        $owner = User::factory()->create(['role' => 'owner', 'password' => 'mat-khau-chu-quan-dai']);
        $this->assertFalse(ShopMailbox::configured());
        $this->actingAs($owner)->get('/admin/settings')->assertOk()->assertSee('Chưa gửi được email');

        $this->actingAs($owner)->post('/admin/settings/mailbox', ['mail_address' => 'annam@yahoo.com', 'mail_app_password' => 'abcd efgh ijkl mnop', 'mailbox_current_password' => 'mat-khau-chu-quan-dai'])
            ->assertSessionHasErrors('mail_address');
        $this->actingAs($owner)->post('/admin/settings/mailbox', ['mail_address' => 'annamcafe@gmail.com', 'mail_app_password' => 'ngan-qua', 'mailbox_current_password' => 'mat-khau-chu-quan-dai'])
            ->assertSessionHasErrors('mail_app_password');
        $this->actingAs($owner)->post('/admin/settings/mailbox', ['mail_address' => 'annamcafe@gmail.com', 'mail_app_password' => 'abcd efgh ijkl mnop', 'mailbox_current_password' => 'sai'])
            ->assertSessionHasErrors('mailbox_current_password');

        $this->actingAs($owner)->post('/admin/settings/mailbox', ['mail_address' => 'AnNamCafe@gmail.com', 'mail_app_password' => 'abcd efgh ijkl mnop', 'mailbox_current_password' => 'mat-khau-chu-quan-dai'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $stored = DB::table('settings')->where('key', ShopMailbox::PASSWORD_KEY)->value('value');
        $this->assertNotSame('abcdefghijklmnop', $stored, 'The app password is stored encrypted.');
        $this->assertSame('annamcafe@gmail.com', config('mail.mailers.smtp.username'));
        $this->assertSame('abcdefghijklmnop', config('mail.mailers.smtp.password'));
        $this->assertTrue(ShopMailbox::configured());
        $this->assertCount(1, $sent, 'Saving sends a test email to the owner.');

        $this->actingAs($owner)->get('/admin/settings')->assertOk()->assertSee('Đang gửi được email')->assertDontSee('abcdefghijklmnop');
        $this->actingAs($owner)->get('/account/two-factor')->assertOk()->assertDontSee('Máy chủ chưa có hộp thư gửi mã');

        $this->actingAs($owner)->post('/admin/settings/mailbox/clear')->assertSessionHas('success');
        $this->assertNull(ShopMailbox::savedAddress());
    }

    public function test_app_password_copied_from_google_with_special_spaces_is_accepted(): void
    {
        $this->fakeMailboxCapture($sent);
        $owner = User::factory()->create(['role' => 'owner', 'password' => 'mat-khau-chu-quan-dai']);

        // Google's page separates the four groups with non-breaking and zero-width spaces when copied.
        $copied = "abcd\u{00A0}efgh\u{202F}ijkl\u{200B} mnop\n";
        $this->actingAs($owner)->post('/admin/settings/mailbox', ['mail_address' => 'annamcafe@gmail.com', 'mail_app_password' => $copied, 'mailbox_current_password' => 'mat-khau-chu-quan-dai'])
            ->assertSessionHasNoErrors();
        $this->assertSame('abcdefghijklmnop', config('mail.mailers.smtp.password'));

        $this->actingAs($owner)->post('/admin/settings/mailbox', ['mail_address' => 'annamcafe@gmail.com', 'mail_app_password' => 'MatKhauGmail@2026', 'mailbox_current_password' => 'mat-khau-chu-quan-dai'])
            ->assertSessionMissing('_old_input.mail_app_password')
            ->assertSessionMissing('_old_input.mailbox_current_password')
            ->assertSessionHasErrors(['mail_app_password' => 'Mật khẩu ứng dụng của Gmail annamcafe@gmail.com phải gồm đúng 16 chữ cái a–z (bạn đã nhập 17 ký tự). Đây không phải mật khẩu đăng nhập Gmail: đăng nhập đúng Gmail đó rồi mở myaccount.google.com/apppasswords để tạo.']);
    }

    /**
     * @param-out \ArrayObject<int, array{text: string}> $sent
     */
    private function fakeMailboxCapture(?\ArrayObject &$sent): void
    {
        $sent = new \ArrayObject;
        $bucket = $sent;
        Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use ($bucket) {
            $bucket[] = ['text' => $text];

            return null;
        });
    }
}
