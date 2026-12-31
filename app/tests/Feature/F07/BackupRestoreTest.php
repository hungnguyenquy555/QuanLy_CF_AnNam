<?php

namespace Tests\Feature\F07;

use App\Domains\System\Services\F07_SecurityBackup\BackupService;
use App\Models\User;
use App\Support\BackupVault;
use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Backups of a real SQLite file: what goes in must come back out, and a bad backup must never touch live data (F07).
 */
class BackupRestoreTest extends TestCase
{
    private static ?string $migratedDatabase = null;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = str_replace('\\', '/', storage_path('framework/testing/sao-luu-'.bin2hex(random_bytes(4))));
        File::ensureDirectoryExists($this->folder);
        config([
            'cafe.backup.path' => $this->folder.'/ban-sao-luu', 'cafe.backup.key' => null, 'cafe.backup.disk' => null,
            'database.connections.sao_luu' => ['database' => $this->folder.'/quan.sqlite'] + config('database.connections.sqlite'),
            'database.default' => 'sao_luu',
        ]);
        self::$migratedDatabase ??= $this->migrateOnce();
        file_put_contents($this->folder.'/quan.sqlite', self::$migratedDatabase);
        Storage::fake('public');
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        DB::purge('sao_luu');
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    /**
     * The empty, migrated database as file contents, so each test starts from it without migrating again.
     */
    private function migrateOnce(): string
    {
        touch($this->folder.'/quan.sqlite');
        Artisan::call('migrate', ['--force' => true]);
        DB::purge('sao_luu');

        return (string) file_get_contents($this->folder.'/quan.sqlite');
    }

    private function useEncryptedOffsiteCopies(): void
    {
        config(['cafe.backup.key' => 'base64:'.base64_encode(random_bytes(32)), 'cafe.backup.disk' => 'offsite']);
        Storage::fake('offsite');
    }

    public function test_restore_brings_back_data_and_uploaded_files_and_keeps_the_replaced_state(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'name' => 'Chủ quán']);
        Storage::disk('public')->put('products/nau-lac.jpg', 'anh nau lac');
        Storage::disk('local')->put('hr-contracts/1.pdf', 'hop dong');
        Storage::disk('local')->put('backups/ban-sao-cu.zip', 'ban sao cu');
        $this->artisan('cafe:backup')->expectsOutputToContain('mới chỉ nằm trên máy này')->assertFailed();
        $zip = new ZipArchive;
        $zip->open((string) BackupVault::latestLocal());
        $this->assertNotFalse($zip->locateName('files/local/hr-contracts/1.pdf'));
        $this->assertFalse($zip->locateName('files/local/backups/ban-sao-cu.zip'));
        $zip->close();

        $owner->update(['name' => 'Tên sai']);
        User::factory()->create(['email' => 'moi@annam.test']);
        DB::table('sessions')->insert(['id' => 'phien-cu', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        Storage::disk('public')->delete('products/nau-lac.jpg');
        Storage::disk('local')->put('hr-contracts/1.pdf', 'bi ghi de');

        $this->artisan('cafe:restore', ['--force' => true])->expectsOutputToContain('Đã khôi phục xong')->assertSuccessful();

        $this->assertSame(['Chủ quán'], DB::table('users')->pluck('name')->all());
        $this->assertSame('anh nau lac', Storage::disk('public')->get('products/nau-lac.jpg'));
        $this->assertSame('hop dong', Storage::disk('local')->get('hr-contracts/1.pdf'));
        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'system.backup_restored')->count());

        // The state from just before the restore is the newest backup, so the restore can be undone.
        $this->artisan('cafe:restore', ['--force' => true])->assertSuccessful();
        $this->assertSame(['Tên sai'], DB::table('users')->where('id', $owner->id)->pluck('name')->all());
        $this->assertSame(1, DB::table('users')->where('email', 'moi@annam.test')->count());
    }

    public function test_encrypted_backup_reaches_the_offsite_disk_and_opens_only_with_its_key(): void
    {
        $this->useEncryptedOffsiteCopies();
        User::factory()->create(['email' => 'khach-bi-mat@annam.test']);

        $this->artisan('cafe:backup')->assertSuccessful();

        $local = (string) BackupVault::latestLocal();
        $this->assertStringEndsWith('.zip.enc', $local);
        $this->assertCount(1, BackupVault::localFiles());
        $this->assertSame(file_get_contents($local), Storage::disk('offsite')->get(basename($local)));
        foreach (['PK', 'manifest.json', (string) config('app.key')] as $readable) {
            $this->assertStringStartsNotWith($readable, (string) file_get_contents($local));
        }
        $this->assertStringNotContainsString('manifest.json', (string) file_get_contents($local));
        $this->artisan('cafe:restore', ['--check' => true])->expectsOutputToContain('Bản sao lưu dùng được')->assertSuccessful();

        config(['cafe.backup.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('cafe:restore', ['--check' => true])->expectsOutputToContain('Sai khóa')->assertFailed();
    }

    public function test_restoring_on_another_computer_shows_the_application_key_it_needs(): void
    {
        $this->useEncryptedOffsiteCopies();
        $originalKey = (string) config('app.key');
        $this->artisan('cafe:backup')->assertSuccessful();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->artisan('cafe:restore', ['--force' => true])->expectsOutputToContain('APP_KEY='.$originalKey)->assertSuccessful();
    }

    public function test_damaged_backup_is_refused_and_live_data_stays(): void
    {
        User::factory()->create(['name' => 'Bản cũ']);
        Storage::disk('public')->put('products/a.jpg', random_bytes(3000));
        $this->artisan('cafe:backup');
        DB::table('users')->update(['name' => 'Đang dùng']);
        $backup = (string) BackupVault::latestLocal();
        $bytes = (string) file_get_contents($backup);
        $middle = intdiv(strlen($bytes), 2);
        file_put_contents($backup, substr_replace($bytes, strrev(substr($bytes, $middle, 200)), $middle, 200));

        $this->artisan('cafe:restore', ['--force' => true])->assertFailed();

        $this->assertSame(['Đang dùng'], DB::table('users')->pluck('name')->all());
        $this->assertSame([], File::glob($this->folder.'/ban-sao-luu/tam-*'));
    }

    public function test_restore_works_when_the_live_database_is_unreadable(): void
    {
        User::factory()->create(['name' => 'Còn trong bản sao lưu']);
        $this->artisan('cafe:backup');
        DB::purge('sao_luu');
        file_put_contents($this->folder.'/quan.sqlite', str_repeat('hong', 5000));

        $this->artisan('cafe:restore', ['--force' => true])->assertSuccessful();

        $this->assertSame(['Còn trong bản sao lưu'], DB::table('users')->pluck('name')->all());
        $this->assertCount(1, File::glob($this->folder.'/ban-sao-luu/du-lieu-hong-*.sqlite'));
    }

    public function test_catch_up_backs_up_once_a_day_and_resends_a_missing_offsite_copy(): void
    {
        $this->useEncryptedOffsiteCopies();
        $this->travelTo('2026-12-23 09:10:00');
        $this->artisan('cafe:backup', ['--if-missing' => true])->assertSuccessful();
        $this->artisan('cafe:backup', ['--if-missing' => true])->assertSuccessful();
        $this->assertCount(1, BackupVault::localFiles());

        $name = basename((string) BackupVault::latestLocal());
        Storage::disk('offsite')->delete($name);
        $this->artisan('cafe:backup', ['--if-missing' => true])->assertSuccessful();
        Storage::disk('offsite')->assertExists($name);
        $this->assertCount(1, BackupVault::localFiles());

        $this->travelTo('2026-12-24 09:10:00');
        $this->artisan('cafe:backup', ['--if-missing' => true, '--keep' => 1])->assertSuccessful();
        $this->assertStringContainsString('sao-luu-20261224-', (string) BackupVault::localFiles()->sole());
        $this->assertCount(1, Storage::disk('offsite')->files());
    }

    public function test_backups_with_the_old_file_name_are_still_listed_restored_and_cleaned_up_by_age(): void
    {
        $this->useEncryptedOffsiteCopies();
        $this->travelTo('2026-12-23 09:10:00');
        User::factory()->create(['email' => 'cu@quan.test']);
        $this->artisan('cafe:backup')->assertSuccessful();
        $new = (string) BackupVault::latestLocal();
        $old = dirname($new).DIRECTORY_SEPARATOR.str_replace('sao-luu-', 'an-nam-', basename($new));
        rename($new, $old);
        Storage::disk('offsite')->move(basename($new), basename($old));
        $this->assertTrue(BackupVault::hasBackupFromToday());

        // "an-nam-" sorts before "sao-luu-" as text, so an older backup with the new name must still count as older.
        $older = dirname($old).DIRECTORY_SEPARATOR.'sao-luu-20261201-090000-aaaaaa.zip.enc';
        copy($old, $older);
        Storage::disk('offsite')->put(basename($older), 'cũ hơn');
        $this->assertSame([basename($older), basename($old)], BackupVault::localFiles()->map(fn (string $path): string => basename($path))->all());
        $this->assertSame(1, BackupVault::pruneRemote(1));
        $this->assertSame(1, BackupVault::pruneLocal(1));
        $this->assertSame([basename($old)], Storage::disk('offsite')->files());
        $this->assertSame($old, BackupVault::latestLocal());

        DB::table('users')->where('email', 'cu@quan.test')->delete();
        $this->artisan('cafe:restore', ['file' => $old, '--force' => true])->assertSuccessful();
        $this->assertSame(1, DB::table('users')->where('email', 'cu@quan.test')->count());
    }

    public function test_owners_are_told_once_when_the_offsite_place_is_unreachable(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        User::factory()->create(['role' => 'cashier']);
        file_put_contents($this->folder.'/khong-phai-thu-muc', '');
        config([
            'cafe.backup.key' => 'base64:'.base64_encode(random_bytes(32)), 'cafe.backup.disk' => 'offsite',
            'filesystems.disks.offsite.root' => $this->folder.'/khong-phai-thu-muc/usb',
        ]);
        Storage::forgetDisk('offsite');

        $this->artisan('cafe:backup')->expectsOutputToContain('Chưa gửi được bản sao ra ngoài máy')->assertFailed();
        $this->artisan('cafe:backup')->assertFailed();

        $this->assertCount(2, BackupVault::localFiles());
        $this->assertSame([$owner->id], DB::table('system_notifications')->where('title', BackupService::ALERT_TITLE)->pluck('user_id')->all());
    }

    public function test_owner_backs_up_from_the_system_page_and_sees_the_scheduler_status(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cashier']))->post(route('admin.system.backup'))->assertForbidden();
        $this->assertCount(0, BackupVault::localFiles());

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->get(route('admin.system'))->assertOk()->assertSee('Không chạy')->assertSee('Chưa có bản nào');
        $this->actingAs($owner)->post(route('admin.system.backup'))
            ->assertRedirect(route('admin.system').'#tab=sao-luu')->assertSessionHas('success');
        SchedulerHeartbeat::beat();

        $this->actingAs($owner)->get(route('admin.system'))->assertOk()
            ->assertSee(basename((string) BackupVault::localFiles()->sole()))->assertSee('Đang chạy')->assertSee('Đã sao lưu hôm nay');
    }

    public function test_setup_command_stores_the_place_and_a_new_key_without_printing_the_key(): void
    {
        File::put($this->folder.'/.env', "APP_NAME=Cafe\nCAFE_BACKUP_KEY=\nCAFE_BACKUP_DISK=\n");
        $originalPath = $this->app->environmentPath();
        $this->app->useEnvironmentPath($this->folder);
        $usb = sys_get_temp_dir().'/usb an nam '.bin2hex(random_bytes(4));
        try {
            $exitCode = Artisan::call('cafe:backup-setup', ['folder' => $usb]);
            $output = Artisan::output();
            $env = File::get($this->folder.'/.env');
            $copies = File::glob($usb.'/sao-luu-*.zip.enc');
        } finally {
            $this->app->useEnvironmentPath($originalPath);
            File::deleteDirectory($usb);
        }

        $this->assertSame(0, $exitCode, $output);
        $this->assertCount(1, $copies);
        $this->assertStringContainsString("APP_NAME=Cafe\n", $env);
        $this->assertStringContainsString('CAFE_BACKUP_DISK=offsite', $env);
        $this->assertStringContainsString("CAFE_BACKUP_OFFSITE_PATH='".str_replace('\\', '/', $usb)."'", $env);
        $this->assertSame(1, preg_match('/^CAFE_BACKUP_KEY=(base64:\S{44})$/m', $env, $matches));
        $this->assertStringNotContainsString($matches[1], $output);
    }

    public function test_setup_command_refuses_a_folder_inside_the_project(): void
    {
        $this->artisan('cafe:backup-setup', ['folder' => $this->folder.'/trong-du-an'])->expectsOutputToContain('nằm trong chính dự án')->assertFailed();
    }
}
