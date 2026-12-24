<?php

namespace Tests\Feature\F09;

use Exception;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ScheduledFailureLogTest extends TestCase
{
    public function test_a_scheduled_command_failing_every_minute_is_reported_once_a_day(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(8));
        Log::spy();
        foreach (range(1, 3) as $minute) {
            report(new Exception('Scheduled command [php artisan cafe:recipes-apply-due] failed with exit code [1].'));
        }
        report(new Exception('Scheduled command [php artisan cafe:backup] failed with exit code [1].'));
        report(new Exception('Lỗi khác'));
        report(new Exception('Lỗi khác'));

        Log::shouldHaveReceived('error')->times(4);
    }
}
