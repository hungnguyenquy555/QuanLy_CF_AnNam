<?php

namespace Tests\Feature\C04;

use App\Domains\Operations\Services\C04_Inventory\StocktakeScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StocktakeScheduleTest extends TestCase
{
    use InteractsWithC04Stock;
    use RefreshDatabase;

    public function test_a_schedule_that_cannot_open_does_not_hold_back_the_next_one(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 08:00:00'));
        $this->ingredient('Cà phê hạt');
        $manager = $this->c04User('manager');
        [$broken, $good] = array_map(fn (int $warehouseId): int => (int) DB::table('stocktake_schedules')->insertGetId([
            'warehouse_id' => $warehouseId, 'frequency' => 'monthly', 'day_of_period' => 15, 'active' => true,
            'created_by' => $manager->id, 'created_at' => now(), 'updated_at' => now(),
        ]), [$this->mainWarehouseId(), $second = $this->secondWarehouseId()]);
        // Any database error, not only a refusal by the business rules.
        DB::statement('CREATE TRIGGER hong_kho BEFORE INSERT ON stocktakes WHEN NEW.warehouse_id = '.$this->mainWarehouseId()." BEGIN SELECT RAISE(ABORT, 'kho hỏng'); END");
        Log::spy();

        $this->assertSame(['opened' => 1, 'failed' => 1], app(StocktakeScheduleService::class)->runDue());
        $this->assertSame([$second], DB::table('stocktakes')->pluck('warehouse_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([null, '2026-12-15'], [
            DB::table('stocktake_schedules')->where('id', $broken)->value('last_opened_for'),
            substr((string) DB::table('stocktake_schedules')->where('id', $good)->value('last_opened_for'), 0, 10),
        ]);

        $this->artisan('cafe:stocktakes-open-due')->assertExitCode(1);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['schedule_id'] === $broken)->once();

        // Once the cause is gone the same day's session is still opened.
        DB::statement('DROP TRIGGER hong_kho');
        $this->artisan('cafe:stocktakes-open-due')->assertExitCode(0);
        $this->assertSame(2, DB::table('stocktakes')->count());
    }
}
