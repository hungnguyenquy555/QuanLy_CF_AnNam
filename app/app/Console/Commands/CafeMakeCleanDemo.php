<?php

namespace App\Console\Commands;

use App\Support\CleanDemo;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Builds the demo shop from an empty file. There is no way to start from a real shop's data, on purpose.
 */
#[Signature('cafe:make-clean-demo
    {folder? : Nơi cất quán mẫu, bỏ trống thì vào storage/app/demo}
    {--days=60 : Số ngày bán hàng, từ 1 đến 120}
    {--seed=2026 : Cùng một số thì ra cùng số liệu}
    {--until= : Có số liệu đến lúc nào, bỏ trống là lúc này}')]
#[Description('Dựng quán mẫu để cho người khác xem: thực đơn, nhân viên, khách và doanh thu đều là giả')]
class CafeMakeCleanDemo extends Command
{
    public function handle(): int
    {
        $options = ['days' => $this->option('days'), 'seed' => $this->option('seed'), 'until' => $this->option('until') ?? now()->toDateTimeString()];
        $check = Validator::make($options, ['days' => ['required', 'integer', 'between:1,120'], 'seed' => ['required', 'integer', 'between:0,2147483647'], 'until' => ['required', 'date']],
            [], ['days' => 'số ngày', 'seed' => 'số gieo', 'until' => 'thời điểm']);
        if ($check->fails()) {
            $this->error($check->errors()->first());

            return self::FAILURE;
        }
        $folder = CleanDemo::folder($this->argument('folder'));
        $refusal = CleanDemo::refusal($folder);
        if ($refusal !== null) {
            $this->error($refusal.' Không thay đổi gì.');

            return self::FAILURE;
        }

        CleanDemo::prepareFolder($folder);
        $new = $folder.'/quan-mau-moi.sqlite';
        $this->discard($new);
        touch($new);
        $this->info('Đang dựng quán mẫu với '.$options['days'].' ngày bán hàng. 60 ngày mất vài phút.');
        $started = microtime(true);
        $run = CleanDemo::process($folder, $new, ['artisan', 'cafe:fill-clean-demo', (string) $options['days'], (string) $options['seed'], Carbon::parse($options['until'])->toDateTimeString()])
            ->timeout(3600)->run(output: fn (string $type, string $text) => $this->output->write($text));
        if (! $run->successful()) {
            $this->discard($new);
            $this->error('Chưa dựng được quán mẫu. Bản cũ, nếu có, vẫn giữ nguyên.');

            return self::FAILURE;
        }
        $this->discard(CleanDemo::database($folder));
        if (is_file(CleanDemo::database($folder)) || ! rename($new, CleanDemo::database($folder))) {
            $this->discard($new);
            $this->error('Quán mẫu cũ đang mở. Hãy đóng cửa sổ của nó rồi chạy lại.');

            return self::FAILURE;
        }
        $this->info('Đã dựng xong trong '.round(microtime(true) - $started).' giây: '.CleanDemo::database($folder));

        return self::SUCCESS;
    }

    private function discard(string $database): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($database.$suffix)) {
                @unlink($database.$suffix);
            }
        }
    }
}
