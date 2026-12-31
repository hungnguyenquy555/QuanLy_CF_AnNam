<?php

namespace Tests\Feature\F09;

use App\Support\HandoverPackage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * The package goes to another shop, so it may carry only what is on the list.
 */
class PackageCommandTest extends TestCase
{
    public function test_the_list_lets_the_software_in_and_keeps_everything_else_out(): void
    {
        foreach (['app/artisan', 'app/.env.example', 'app/app/Support/Brand.php', 'app/config/cafe.php', 'app/database/migrations/2026_01_01_000000_x.php', 'app/public/menu-images/thumbs/p01.jpg',
            'app/storage/logs/.gitignore', 'app/resources/lang/vi/validation.php', 'chay-web.bat', 'chay-web.ps1'] as $path) {
            $this->assertTrue(HandoverPackage::allows($path), $path);
        }
        foreach (['app/.env', 'app/.env.backup', 'app/config/.env.production', 'app/database/database.sqlite', 'app/database/database.sqlite-wal', 'app/database/migrations/x.sqlite', 'app/storage/app/private/backups/sao-luu-20261231-023000-abcdef.zip.enc',
            'app/storage/app/demo/khoa.txt', 'app/storage/logs/laravel.log', 'app/storage/framework/sessions/abc', 'app/public/storage/logo.png', 'app/public/menu-images/provided-ca-phe-bac-xiu.png', 'app/public/menu-images/thumbs/provided-ca-phe-bac-xiu.jpg',
            'app/public/video.mp4', 'app/resources/bao-cao.pdf', 'app/app/x.sql', 'app/tests/TestCase.php', 'app/database/seeders/DemoCafeSeeder.php', 'app/app/Support/CleanDemo.php', 'app/app/Console/Commands/CafePackage.php',
            'app/application/x.php', 'docs/reports/F09.md', '_tep_trung/x.docx', '.git/config', 'app/app/.git/config', 'CLAUDE.md', 'README_AN_NAM.md', 'mo-ban-demo.bat', ''] as $path) {
            $this->assertFalse(HandoverPackage::allows($path), $path);
        }
    }

    public function test_the_finished_package_holds_the_software_and_nothing_of_a_shop(): void
    {
        $folder = str_replace('\\', '/', sys_get_temp_dir()).'/package-'.Str::random(10);
        try {
            $this->artisan('cafe:package', ['--out' => $folder, '--no-libraries' => true])->expectsOutputToContain('Đã mở lại để soát')->assertSuccessful();
            $files = glob($folder.'/*');
            $this->assertCount(1, $files, 'no unfinished file is left behind');
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($files[0]));
            $names = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
            $guide = $zip->getFromName('HUONG-DAN-CAI-DAT.txt');
            $zip->close();
        } finally {
            File::deleteDirectory($folder);
        }

        $this->assertGreaterThan(600, count($names));
        foreach (['app/artisan', 'app/.env.example', 'app/public/index.php', 'app/bootstrap/app.php', 'app/bootstrap/cache/.gitignore', 'app/storage/framework/views/.gitignore', 'app/routes/web.php', 'chay-web.bat', 'chay-web.ps1'] as $needed) {
            $this->assertContains($needed, $names);
        }
        $this->assertSame([], preg_grep('#provided-|\.env$|\.sqlite|\.enc$|\.log$|\.pdf$|\.mp4$|(^|/)\.git/|^docs/|^_tep_trung/|^app/tests/|seeders|CleanDemo|/$#i', $names));
        foreach (['winget install --id PHP.PHP.8.4 -e', 'chay-web.bat', 'CAFE_BACKUP_KEY', 'không thay hóa đơn điện tử'] as $text) {
            $this->assertStringContainsString($text, $guide);
        }
        $this->assertDoesNotMatchRegularExpression('/base64:/', $guide, 'no key in the instructions');
    }
}
