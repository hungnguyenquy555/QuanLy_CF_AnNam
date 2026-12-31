<?php

namespace App\Console\Commands;

use App\Support\CleanDemo;
use App\Support\ShopNetwork;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;

/**
 * Opens the demo shop on its own port, so it can be shown while the real shop keeps running on the same computer.
 */
#[Signature('cafe:open-demo
    {folder? : Nơi cất quán mẫu, bỏ trống thì lấy storage/app/demo}
    {--port=8126 : Cổng mở web}
    {--browser : Mở luôn trình duyệt trên máy này}')]
#[Description('Mở quán mẫu cho người khác xem, kể cả bằng điện thoại cùng Wi-Fi')]
class CafeOpenDemo extends Command
{
    public function handle(): int
    {
        $folder = CleanDemo::folder($this->argument('folder'));
        $port = filter_var($this->option('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
        if ($port === false) {
            $this->error('Cổng phải là số từ 1024 đến 65535.');

            return self::FAILURE;
        }
        $until = CleanDemo::until($folder);
        if ($until === null || ($until->lt(now()->subHour()) && $this->confirm('Số liệu mẫu đang dừng ở '.$until->format('H:i \n\g\à\y d/m/Y').'. Dựng lại đến bây giờ, mất khoảng 2 phút?', true))) {
            $this->call('cafe:make-clean-demo', ['folder' => $folder]);
            if (CleanDemo::until($folder) === null) {
                return self::FAILURE;
            }
        }
        if ($taken = @fsockopen('127.0.0.1', $port, timeout: 1)) {
            fclose($taken);
            $this->error("Cổng $port đang có chương trình khác dùng. Đóng cửa sổ đang mở quán mẫu, hoặc thêm --port=".($port + 1).'.');

            return self::FAILURE;
        }

        $server = CleanDemo::process($folder, CleanDemo::database($folder), ['-S', '0.0.0.0:'.$port, '-t', public_path(), base_path('../scripts/demo-router.php')], $port)
            ->forever()->quietly()->start();
        $here = "http://localhost:$port/login";
        if (! $this->showsTheDemo($server, $port)) {
            $server->stop();
            $this->error('Chưa mở được quán mẫu, nên mình đã tắt cổng này.');

            return self::FAILURE;
        }
        $this->info('Quán mẫu đang mở, không dính tới dữ liệu quán thật.');
        $this->line('  Màn nhân viên trên máy này:       '.$here);
        $lanIp = ShopNetwork::lanIp();
        if ($lanIp !== null) {
            $this->line("  Trang khách trên điện thoại:      http://$lanIp:$port");
        }
        $this->line('  Ai dùng chung Wi-Fi cũng vào được quán mẫu này. Đóng cửa sổ này để tắt.');
        if ($this->option('browser') && PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start "" "'.$here.'"', 'r'));
        }
        $server->wait();

        return self::SUCCESS;
    }

    /**
     * Waits for the first page and looks at the shop name on it: nothing else may ever be offered on this port.
     */
    private function showsTheDemo(InvokedProcess $server, int $port): bool
    {
        for ($try = 0; $try < 60 && $server->running(); $try++) {
            $page = @file_get_contents("http://127.0.0.1:$port/login", context: stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]));
            if ($page !== false) {
                return str_contains($page, CleanDemo::SHOP_NAME);
            }
            usleep(250_000);
        }

        return false;
    }
}
