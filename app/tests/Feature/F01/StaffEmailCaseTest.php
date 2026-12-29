<?php

namespace Tests\Feature\F01;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SQLite tells "An@" from "an@", MySQL does not: a staff email is stored and looked up in lower case on both.
 */
class StaffEmailCaseTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner', 'email' => 'chu.quan@example.com', 'two_factor_confirmed_at' => now()]);
    }

    public function test_staff_sign_in_whatever_the_letter_case_they_type(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'email' => 'thu.ngan@example.com', 'password' => 'mat-khau-dung']);

        $this->post('/login', ['email' => 'Thu.Ngan@Example.COM', 'password' => 'mat-khau-dung'])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($cashier);
    }

    public function test_a_new_account_is_stored_in_lower_case_and_the_same_address_is_refused_a_second_time(): void
    {
        $new = ['name' => 'Lan', 'email' => 'Lan.PhaChe@Example.com', 'password' => 'mat-khau-dai-12', 'role' => 'barista'];

        $this->actingAs($this->owner())->post('/admin/users', $new)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'lan.phache@example.com', 'role' => 'barista']);

        $this->post('/admin/users', ['name' => 'Lan khác', 'email' => 'LAN.phache@example.com'] + $new)->assertSessionHasErrors('email');
        $this->assertSame(1, User::query()->where('name', 'like', 'Lan%')->count());
    }

    /**
     * Before, the duplicate check read the address as typed and the save then failed on the unique index with an error page.
     */
    public function test_an_address_someone_else_uses_is_refused_in_any_letter_case(): void
    {
        User::factory()->create(['email' => 'da.co@example.com']);
        $cashier = User::factory()->create(['role' => 'cashier', 'email' => 'thu.ngan@example.com', 'password' => 'mat-khau-dung', 'phone' => null]);

        $this->actingAs($this->owner())->post(route('admin.users.profile', $cashier->id), ['name' => 'Thu', 'email' => 'Da.Co@example.com'])->assertSessionHasErrors('email');
        $this->actingAs($cashier)->post(route('f01.profile.update'), ['name' => 'Thu', 'email' => 'DA.CO@example.com', 'current_password' => 'mat-khau-dung'])->assertSessionHasErrors('email');

        $this->assertSame('thu.ngan@example.com', DB::table('users')->where('id', $cashier->id)->value('email'));
    }

    public function test_any_account_saved_through_the_model_gets_a_lower_case_email(): void
    {
        $this->assertSame('moi@example.com', User::factory()->create(['email' => ' Moi@Example.com '])->fresh()->email);
    }
}
