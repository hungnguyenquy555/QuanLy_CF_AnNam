<?php

namespace App\Console\Commands;

use App\Support\HandoverPackage;
use FilesystemIterator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Packs the last saved version of the software for a new shop. Files come from Git, never from the working folder, so the
 * data, keys and backups of the shop on this computer cannot get in.
 */
#[Signature('cafe:package
    {--out= : Nơi đặt tệp .zip, bỏ trống thì vào storage/app/ban-giao}
    {--no-libraries : Không kèm thư viện vendor, chỉ để thử}')]
#[Description('Đóng gói phần mềm để cài cho quán khác, không kèm dữ liệu của quán nào')]
class CafePackage extends Command
{
    private const INSTRUCTIONS = 'HUONG-DAN-CAI-DAT.txt';

    public function handle(): int
    {
        $commit = trim($this->git('rev-parse', '--short=7', 'HEAD')->output());
        $files = array_filter(explode("\0", $this->git('ls-tree', '-r', '-z', '--name-only', 'HEAD')->output()), HandoverPackage::allows(...));
        if ($commit === '' || $files === []) {
            $this->error('Chỉ đóng gói được từ thư mục mã nguồn có Git.');

            return self::FAILURE;
        }
        $included = array_values(array_filter(HandoverPackage::INCLUDED, fn (string $path): bool => collect($files)->contains(fn (string $file): bool => $file === $path || str_starts_with($file, $path.'/'))));
        $unsaved = array_filter(explode("\n", trim($this->git('status', '--porcelain', '--', ...$included)->output())));
        if ($unsaved !== []) {
            $this->warn('Có '.count($unsaved).' tệp đã sửa mà chưa lưu vào Git, nên bản sửa đó không có trong gói:');
            $this->line(implode("\n", array_slice($unsaved, 0, 5)));
        }

        $folder = rtrim(str_replace('\\', '/', $this->option('out') ?: storage_path('app/ban-giao')), '/');
        File::ensureDirectoryExists($folder);
        $package = $folder.'/'.Str::slug(HandoverPackage::name()).'-'.config('product.version').'-'.$commit.'.zip';
        $unfinished = $package.'.dang-lam';
        File::delete([$unfinished, $package]);
        if (! $this->git('archive', '--format=zip', '-o', $unfinished, 'HEAD', '--', ...$included)->successful() || ! $this->fill($unfinished)) {
            File::delete($unfinished);
            $this->error('Chưa đóng gói được.');

            return self::FAILURE;
        }
        $problems = $this->problems($unfinished, array_values($files));
        if ($problems !== []) {
            File::delete($unfinished);
            $this->error('Đã bỏ gói này vì có tệp không được giao: '.implode(', ', array_slice($problems, 0, 5)));

            return self::FAILURE;
        }
        File::move($unfinished, $package);

        $this->info('Đã đóng gói bản '.config('product.version').' ('.$commit.'): '.$package);
        $this->line('  '.number_format(filesize($package) / 1_048_576, 1, ',', '.').' MB · SHA-256 '.hash_file('sha256', $package));
        $this->line('  Đã mở lại để soát: không có dữ liệu, khóa, bản sao lưu hay ảnh riêng của quán nào.');

        return self::SUCCESS;
    }

    /**
     * Takes out what the list does not allow, then adds the libraries, which are not kept in Git, and the instructions.
     */
    private function fill(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }
        for ($index = $zip->numFiles - 1; $index >= 0; $index--) {
            if (! HandoverPackage::allows((string) $zip->getNameIndex($index))) {
                $zip->deleteIndex($index);
            }
        }
        if (! $this->option('no-libraries')) {
            $vendor = base_path('vendor');
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS)) as $file) {
                $name = str_replace('\\', '/', substr($file->getPathname(), strlen($vendor)));
                if ($file->isFile() && ! str_contains($name, '/.git/')) {
                    $zip->addFile($file->getPathname(), 'app/vendor'.$name);
                }
            }
        }
        $zip->addFromString(self::INSTRUCTIONS, HandoverPackage::instructions());

        return $zip->close();
    }

    /**
     * Opens the finished package again: every file must be allowed, and nothing a shop needs may be missing.
     *
     * @param  array<int, string>  $expected
     * @return array<int, string>
     */
    private function problems(string $path, array $expected): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['không mở lại được'];
        }
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }
        $zip->close();
        $foreign = array_filter($names, fn (string $name): bool => $name !== self::INSTRUCTIONS && ! str_starts_with($name, 'app/vendor/') && ! HandoverPackage::allows($name));
        $needed = [...$expected, ...($this->option('no-libraries') ? [] : ['app/vendor/autoload.php'])];

        return [...array_values($foreign), ...array_map(fn (string $name): string => 'thiếu '.$name, array_values(array_diff($needed, $names)))];
    }

    private function git(string ...$arguments): ProcessResult
    {
        return Process::path(dirname(base_path()))->timeout(300)->run(['git', '-c', 'core.quotePath=false', ...$arguments]);
    }
}
