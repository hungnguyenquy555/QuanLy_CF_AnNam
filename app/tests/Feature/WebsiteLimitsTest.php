<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Booking links open with their short code alone (SRS A07.07), so wrong codes are limited per address
 * while the real link keeps working for every guest on the same Wi-Fi.
 */
class WebsiteLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_wrong_booking_codes_are_limited_per_address_while_real_codes_keep_opening(): void
    {
        DB::table('reservations')->insert([
            'code' => 'DB-ABCDEF', 'name' => 'Lan', 'phone' => '0901234567', 'reserved_at' => now()->addDay()->setTime(19, 0),
            'guests' => 2, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        for ($visit = 1; $visit <= 15; $visit++) {
            $this->get('/dat-ban/DB-ABCDEF')->assertOk();
        }
        for ($guess = 1; $guess <= 10; $guess++) {
            $this->get('/dat-ban/DB-SAI'.$guess.'XX')->assertNotFound();
        }

        $this->get('/dat-ban/DB-ABCDEF')->assertTooManyRequests();
        $this->post('/dat-ban/DB-ABCDEF/huy')->assertSessionHasErrors('action');
        $this->assertDatabaseHas('reservations', ['code' => 'DB-ABCDEF', 'status' => 'pending']);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->get('/dat-ban/DB-ABCDEF')->assertOk();
    }
}
