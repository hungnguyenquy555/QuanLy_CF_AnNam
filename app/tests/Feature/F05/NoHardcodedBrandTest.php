<?php

namespace Tests\Feature\F05;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * The software is handed to several shops, so no file that goes with it may name one of them.
 */
class NoHardcodedBrandTest extends TestCase
{
    private const SHOP_NAME = '/(?<!\p{L})an[ _-]?nam(?!\p{L})|annam/iu';

    /**
     * Lines that must keep the old name, with the reason.
     *
     * @var array<string, array<int, string>>
     */
    private const ALLOWED = [
        // The mark that ties a backup to its application key: every backup made so far carries it.
        'app/Domains/System/Services/F07_SecurityBackup/BackupArchive.php' => ["'an-nam-app-key|'"],
        // Backups made before the neutral file name must still be found, restored and cleaned up.
        'app/Support/BackupVault.php' => ['start with "an-nam-"', '(?:sao-luu|an-nam)-'],
        // The demo shop looks for the name in its own data, to refuse it.
        'app/Support/CleanDemo.php' => ['return preg_match('],
    ];

    public function test_no_shop_is_named_in_the_files_that_are_handed_over(): void
    {
        $found = [];
        $count = 0;
        foreach ($this->files() as $path => $relative) {
            $count++;
            foreach (file($path) as $number => $line) {
                if (preg_match(self::SHOP_NAME, $line) === 1 && ! $this->isAllowed($relative, $line)) {
                    $found[] = $relative.':'.($number + 1).' '.trim(mb_substr($line, 0, 120));
                }
            }
        }

        $this->assertGreaterThan(400, $count, 'the scan must really read the source');
        $this->assertSame([], $found, "Tên một quán cụ thể còn nằm trong mã nguồn:\n".implode("\n", $found));
    }

    public function test_the_pattern_finds_every_spelling_and_nothing_else(): void
    {
        foreach (['An Nam Café', 'an-nam-cart', 'AN_NAM_OWNER', 'ban@annam.vn', 'E:\SaoLuuAnNam', 'của An Nam.'] as $text) {
            $this->assertSame(1, preg_match(self::SHOP_NAME, $text), $text);
        }
        foreach (['custodian_name', 'quán năm sao', 'human names', 'Bàn Nam', 'Ban an toàn'] as $text) {
            $this->assertSame(0, preg_match(self::SHOP_NAME, $text), $text);
        }
    }

    private function isAllowed(string $file, string $line): bool
    {
        return collect(self::ALLOWED[$file] ?? [])->contains(fn (string $part): bool => str_contains($line, $part));
    }

    /**
     * @return iterable<string, string>
     */
    private function files(): iterable
    {
        foreach (['app', 'bootstrap', 'config', 'database', 'public', 'resources', 'routes'] as $folder) {
            $tree = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator(base_path($folder), RecursiveDirectoryIterator::SKIP_DOTS),
                fn (SplFileInfo $file): bool => ! $file->isDir() || ! in_array($file->getFilename(), ['vendor', 'cache', 'build', 'storage'], true));
            foreach (new RecursiveIteratorIterator($tree) as $file) {
                if (in_array(strtolower($file->getExtension()), ['php', 'css', 'js', 'svg', 'html', 'txt', 'json', 'ps1', 'md'], true)) {
                    yield $file->getPathname() => str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                }
            }
        }
        foreach (['.env.example' => '.env.example', 'artisan' => 'artisan', '../chay-web.ps1' => 'chay-web.ps1'] as $path => $name) {
            if (is_file(base_path($path))) {
                yield base_path($path) => $name;
            }
        }
    }
}
