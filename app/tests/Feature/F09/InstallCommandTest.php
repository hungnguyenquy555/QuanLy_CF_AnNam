<?php

namespace Tests\Feature\F09;

use App\Models\User;
use App\Support\ShopSettings;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Setting up a new shop writes its own keys, data and owner, and never touches a computer that already has a shop.
 */
class InstallCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'mot-mat-khau-dai';

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('framework/testing/cai-dat-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->folder);
        $this->app->useEnvironmentPath($this->folder);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_a_new_shop_gets_its_own_keys_settings_and_owner(): void
    {
        $this->artisan('cafe:install')
            ->expectsQuestion('Tên quán', "Tiệm Lá & Gió's")
            ->expectsQuestion('Địa chỉ quán', '12 Phố Mẫu')
            ->expectsQuestion('Điện thoại quán', '')
            ->expectsQuestion('Ngân hàng nhận chuyển khoản', 'MB Bank')
            ->expectsQuestion('Số tài khoản', '0000 000 000')
            ->expectsQuestion('Tên chủ tài khoản', 'TIEM LA')
            ->expectsQuestion('Email đăng nhập của chủ quán', 'khong-phai-email')
            ->expectsQuestion('Email đăng nhập của chủ quán', 'Chu@TiemLa.test')
            ->expectsQuestion('Đặt mật khẩu đăng nhập, từ 12 ký tự (gõ không hiện ra màn hình)', self::PASSWORD)
            ->expectsQuestion('Gõ lại mật khẩu', self::PASSWORD)
            ->doesntExpectOutputToContain('base64:')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->expectsOutputToContain('Đã cài xong cho Tiệm Lá')
            ->assertSuccessful();

        $env = $this->environment();
        $this->assertSame("Tiệm Lá & Gió's", $env['APP_NAME']);
        $this->assertSame(['production', 'false', 'http://localhost:8001', 'false'], [$env['APP_ENV'], $env['APP_DEBUG'], $env['APP_URL'], $env['CAFE_DEMO_LOGIN']]);
        foreach (['APP_KEY', 'CAFE_BACKUP_KEY'] as $key) {
            $this->assertSame(32, strlen((string) base64_decode(substr($env[$key], 7), true)), $key);
        }
        $this->assertNotSame($env['APP_KEY'], $env['CAFE_BACKUP_KEY']);

        $this->assertSame(["Tiệm Lá & Gió's", '12 Phố Mẫu', '970422', 'MB Bank', '0000 000 000'], array_map(ShopSettings::get(...), ['shop_name', 'shop_address', 'bank_bin', 'bank_name', 'bank_account_number']));
        $owner = User::sole();
        $this->assertSame(['chu@tiemla.test', 'owner', true], [$owner->email, $owner->role, (bool) $owner->active]);
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->password));
        $this->assertSame(0, DB::table('orders')->count() + DB::table('products')->count() + DB::table('customers')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'system.installed', 'user_id' => $owner->id]);
        $this->assertDatabaseHas('branches', ['is_default' => true, 'address' => '12 Phố Mẫu']);

        $this->post('/login', ['email' => 'chu@tiemla.test', 'password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($owner);
    }

    public function test_a_computer_that_already_has_accounts_is_left_exactly_as_it_is(): void
    {
        User::factory()->create(['role' => 'cashier']);
        $settings = DB::table('settings')->get();

        $this->artisan('cafe:install', ['--name' => 'Quán khác'])->expectsOutputToContain('đã cài cho một quán rồi')->assertFailed();

        $this->assertSame([], File::files($this->folder, true));
        $this->assertSame(1, User::count());
        $this->assertEquals($settings, DB::table('settings')->get());
    }

    public function test_answers_that_do_not_fit_change_nothing(): void
    {
        $given = ['--name' => 'Tiệm Lá', '--address' => '', '--phone' => '', '--bank' => 'Để sau', '--email' => 'chu@tiemla.test'];
        $this->artisan('cafe:install', ['--email' => 'khong-phai-email'] + $given)->assertFailed();
        $this->artisan('cafe:install', ['--bank' => 'Ngân hàng lạ'] + $given)->expectsOutputToContain('trong danh sách')->assertFailed();
        $ask = 'Đặt mật khẩu đăng nhập, từ 12 ký tự (gõ không hiện ra màn hình)';
        $this->artisan('cafe:install', $given)
            ->expectsQuestion($ask, 'ngan')
            ->expectsQuestion($ask, self::PASSWORD)->expectsQuestion('Gõ lại mật khẩu', 'khac-han-mat-khau')
            ->expectsQuestion($ask, '')
            ->expectsOutputToContain('Chưa thay đổi gì')->assertFailed();

        $this->assertSame([], File::files($this->folder, true));
        $this->assertSame(0, User::count());
        $this->assertSame(ShopSettings::DEFAULTS['shop_name'], ShopSettings::get('shop_name'));
    }

    public function test_keys_that_are_already_there_are_kept(): void
    {
        $keys = ['APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'CAFE_BACKUP_KEY' => 'base64:'.base64_encode(random_bytes(32))];
        file_put_contents($this->folder.'/.env', "APP_KEY={$keys['APP_KEY']}\nCAFE_BACKUP_KEY={$keys['CAFE_BACKUP_KEY']}\nMY_OWN_LINE=giu\n");

        $this->artisan('cafe:install', ['--name' => 'Tiệm Lá', '--address' => '', '--phone' => '', '--bank' => 'Để sau', '--email' => 'chu@tiemla.test', '--port' => '8010'])
            ->expectsQuestion('Đặt mật khẩu đăng nhập, từ 12 ký tự (gõ không hiện ra màn hình)', self::PASSWORD)
            ->expectsQuestion('Gõ lại mật khẩu', self::PASSWORD)
            ->assertSuccessful();

        $env = $this->environment();
        $this->assertSame($keys, array_intersect_key($env, $keys));
        $this->assertSame(['giu', 'http://localhost:8010'], [$env['MY_OWN_LINE'], $env['APP_URL']]);
        $this->assertSame('', ShopSettings::get('bank_bin'));
    }

    /**
     * @return array<string, string|null>
     */
    private function environment(): array
    {
        return Dotenv::parse((string) file_get_contents($this->folder.'/.env'));
    }
}
