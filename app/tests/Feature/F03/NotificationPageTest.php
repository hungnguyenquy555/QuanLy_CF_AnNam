<?php

namespace Tests\Feature\F03;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationPageTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
    }

    private function notify(User $user, string $title, ?string $link = null): int
    {
        return (int) DB::table('system_notifications')->insertGetId([
            'user_id' => $user->id, 'event' => 'order.new', 'title' => $title, 'message' => 'Chi tiết', 'level' => 'warning', 'link' => $link,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_everyone_sees_and_marks_only_their_own_notifications(): void
    {
        [$waiter, $barista] = [User::factory()->create(['role' => 'waiter']), User::factory()->create(['role' => 'barista'])];
        $mine = $this->notify($waiter, 'Việc của phục vụ');
        $theirs = $this->notify($barista, 'Việc của pha chế');

        $this->actingAs($waiter)->get(route('f03.index'))->assertOk()->assertSee('Việc của phục vụ')->assertDontSee('Việc của pha chế');
        $this->actingAs($waiter)->getJson(route('f03.feed'))->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('latest.0.title', 'Việc của phục vụ');
        $this->actingAs($waiter)->post(route('f03.open', $theirs))->assertNotFound();
        $this->actingAs($waiter)->post(route('f03.read-all'))->assertRedirect();

        $this->assertNotNull(DB::table('system_notifications')->where('id', $mine)->value('read_at'));
        $this->assertNull(DB::table('system_notifications')->where('id', $theirs)->value('read_at'));
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function links(): array
    {
        return [
            'a page of this web' => ['/ops/c01?station=BAR#ready', '/ops/c01?station=BAR#ready'],
            'an older full address of this web' => ['http://annam.test:8001/ops/c01', '/ops/c01'],
            'another site' => ['https://example.com/ops/c01', '/sys/f03'],
            'another site without its scheme' => ['//example.com/ops/c01', '/sys/f03'],
            'another site behind a backslash' => ['/\\example.com', '/sys/f03'],
            'a script' => ['javascript:alert(1)', '/sys/f03'],
            'no page' => [null, '/sys/f03'],
        ];
    }

    #[DataProvider('links')]
    public function test_opening_marks_it_read_and_never_leaves_this_web(?string $link, string $page): void
    {
        config(['app.url' => 'http://annam.test']);
        $barista = User::factory()->create(['role' => 'barista']);
        $id = $this->notify($barista, 'Có việc mới', $link);

        $this->actingAs($barista)->post(route('f03.open', $id))->assertRedirect($page);
        $this->assertNotNull(DB::table('system_notifications')->where('id', $id)->value('read_at'));
    }

    public function test_a_message_to_everyone_gives_each_person_a_copy_to_read(): void
    {
        $owner = $this->owner();
        $waiter = User::factory()->create(['role' => 'waiter']);
        User::factory()->create(['role' => 'cashier']);
        $gone = User::factory()->create(['role' => 'barista', 'active' => false]);
        $message = ['title' => 'Họp quán', 'message' => '15:00 chiều nay', 'level' => 'info'];

        $this->actingAs($owner)->post(route('admin.system.notifications'), $message + ['link' => 'https://example.com'])->assertSessionHasErrors('link');
        $this->actingAs($owner)->post(route('admin.system.notifications'), $message)->assertSessionHas('success', 'Đã gửi tin cho 3 người.');
        $this->assertDatabaseMissing('system_notifications', ['user_id' => $gone->id]);

        $this->actingAs($waiter)->post(route('f03.read-all'));
        $this->actingAs($owner)->get(route('f03.settings'))->assertOk()->assertSee('Họp quán')->assertSee('1/3 người đã đọc');
        $this->actingAs($owner)->get(route('admin.system'))->assertOk()->assertSee('1/3 người đã đọc');
    }

    public function test_the_feed_does_not_keep_an_idle_session_alive(): void
    {
        config(['session.driver' => 'database']);
        $waiter = User::factory()->create(['role' => 'waiter']);

        $this->actingAs($waiter)->getJson(route('f03.feed'))->assertOk();
        $this->assertDatabaseCount('sessions', 0);
        $this->actingAs($waiter)->get(route('f03.index'))->assertOk();
        $this->assertDatabaseCount('sessions', 1);
    }

    public function test_notifications_need_a_sign_in_and_only_the_owner_sets_them_up(): void
    {
        $this->getJson(route('f03.feed'))->assertUnauthorized();
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager)->get(route('f03.settings'))->assertForbidden();
        $this->actingAs($manager)->post(route('f03.settings.save'), [])->assertForbidden();
        $this->actingAs($manager)->get('/staff/notifications')->assertRedirect(route('f03.index'));
    }
}
