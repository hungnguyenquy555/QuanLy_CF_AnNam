<?php

namespace App\Console\Commands;

use App\Support\CleanDemo;
use App\Support\CleanDemoShop;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The part of cafe:make-clean-demo that runs in the demo's own process. It refuses to run anywhere else.
 */
#[Signature('cafe:fill-clean-demo {days} {seed} {until}')]
#[Description('Bước bên trong của cafe:make-clean-demo')]
class CafeFillCleanDemo extends Command
{
    protected $hidden = true;

    public function handle(): int
    {
        CleanDemo::assertOwnProcess();
        if ($this->callSilently('migrate', ['--force' => true]) !== self::SUCCESS || DB::table('users')->exists()) {
            $this->error('Quán mẫu phải bắt đầu từ một tệp trống.');

            return self::FAILURE;
        }
        $shop = new CleanDemoShop($this->laravel, (int) $this->argument('days'), (int) $this->argument('seed'), Carbon::parse((string) $this->argument('until')));
        $shop->build(function (int $day, int $days): void {
            if ($day % 10 === 0 || $day === $days) {
                $this->line("  Xong ngày $day/$days");
            }
        });

        $problems = CleanDemo::problems();
        foreach ($problems as $problem) {
            $this->error($problem);
        }
        if ($problems !== []) {
            return self::FAILURE;
        }
        $this->line(sprintf('  Đã soát: %d món, %d nhân viên, %d khách, %d đơn, thu %s ₫. Không có dữ liệu thật.', DB::table('products')->count(), DB::table('users')->count(), DB::table('customers')->count(),
            DB::table('orders')->count(), number_format((int) DB::table('payments')->where('status', 'succeeded')->sum('amount'), 0, ',', '.')));

        return self::SUCCESS;
    }
}
