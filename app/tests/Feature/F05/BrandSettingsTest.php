<?php

namespace Tests\Feature\F05;

use App\Models\User;
use App\Support\Brand;
use App\Support\ShopSettings;
use App\Support\TableQrCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * One shop's name, logo and colours reach every page frame, and a shop that chose nothing keeps the bundled look.
 */
class BrandSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->owner = User::factory()->create(['role' => 'owner']);
        DB::table('cafe_tables')->insert(['name' => 'Bàn 1', 'live_name' => 'Bàn 1', 'qr_token' => 'ban-mot', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_shop_that_chose_nothing_keeps_the_bundled_look(): void
    {
        foreach ($this->pages() as $frame => $html) {
            $this->assertStringContainsString(Brand::DEFAULT_LOGO, $html, $frame);
            $this->assertStringNotContainsString('brand.css', $html, $frame);
            $this->assertStringNotContainsString('--brand:', $html, $frame);
        }
        $this->assertStringContainsString(Brand::DEFAULT_COLOR, $this->tableCard());
    }

    public function test_name_logo_and_colour_reach_every_page_frame(): void
    {
        ShopSettings::save(['shop_name' => 'Tiệm Lá & Gió']);
        $this->save(['brand_short_name' => 'Lá & Gió', 'brand_color' => '#1F5C3A', 'brand_accent' => '#F2B705', 'brand_logo' => $this->png()])->assertSessionHasNoErrors();
        $logo = ShopSettings::get('brand_logo');
        Storage::disk('public')->assertExists(substr($logo, strlen('storage/')));

        foreach ($this->pages() as $frame => $html) {
            $this->assertStringContainsString('L&aacute;', htmlentities($html), $frame);
            $this->assertStringContainsString('Gió', $html, $frame);
            $this->assertStringContainsString($logo, $html, $frame);
            $this->assertStringContainsString('brand.css', $html, $frame);
            $this->assertStringContainsString('--brand:#1f5c3a', $html, $frame);
            $this->assertStringNotContainsString(Brand::DEFAULT_LOGO, $html, $frame);
            $this->assertStringNotContainsString('Quán của tôi', $html, $frame);
        }
        $card = $this->tableCard();
        $this->assertStringContainsString('#1f5c3a', $card);
        $this->assertStringContainsString('Tiệm Lá &amp; Gió', $card);
        $this->assertStringNotContainsString(Brand::DEFAULT_COLOR, $card);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.brand_updated', 'user_id' => $this->owner->id]);
    }

    public function test_a_colour_too_light_for_white_text_is_refused_with_a_darker_one_to_use(): void
    {
        $this->save(['brand_color' => '#ffd54f'])->assertSessionHasErrors('brand_color');
        $this->assertSame('', ShopSettings::get('brand_color'));
        $suggestion = Brand::readableOnWhite('#ffd54f');
        $this->assertStringContainsString($suggestion, session('errors')->first('brand_color'));

        $this->save(['brand_color' => $suggestion])->assertSessionHasNoErrors();
        $this->assertSame($suggestion, Brand::color());
    }

    public function test_the_default_colours_count_as_nothing_chosen(): void
    {
        $this->save(['brand_color' => Brand::DEFAULT_COLOR, 'brand_accent' => strtoupper(Brand::DEFAULT_ACCENT)])->assertSessionHasNoErrors();
        $this->assertFalse(Brand::isCustomized());

        $this->save(['brand_color' => '#0b3d91'])->assertSessionHasNoErrors();
        $this->assertTrue(Brand::hasOwnColors());
        $this->save(['brand_color' => '#0b3d91', 'reset_colors' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('', Brand::css());
    }

    public function test_replacing_or_removing_the_logo_deletes_the_old_file(): void
    {
        $this->save(['brand_logo' => $this->png()])->assertSessionHasNoErrors();
        $first = substr(ShopSettings::get('brand_logo'), strlen('storage/'));
        $this->save(['brand_logo' => $this->png(), 'brand_favicon' => $this->png()])->assertSessionHasNoErrors();
        $second = substr(ShopSettings::get('brand_logo'), strlen('storage/'));
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->assertStringEndsWith(ShopSettings::get('brand_favicon'), Brand::faviconUrl());

        // Saving something else leaves the pictures alone.
        $this->save(['brand_short_name' => 'Gió'])->assertSessionHasNoErrors();
        Storage::disk('public')->assertExists($second);

        $this->save(['remove_logo' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([], Storage::disk('public')->allFiles('brand'));
        $this->assertStringEndsWith(Brand::DEFAULT_LOGO, Brand::logoUrl());
    }

    public function test_the_website_shows_the_name_as_a_wordmark_with_the_light_logo(): void
    {
        ShopSettings::save(['shop_name' => 'Lá Gió Coffee']);
        $this->save(['brand_logo' => $this->png()])->assertSessionHasNoErrors();
        $this->assertSame(Brand::logoUrl(), Brand::lightLogoUrl());

        $this->save(['brand_logo_light' => $this->png()])->assertSessionHasNoErrors();
        $light = ShopSettings::get('brand_logo_light');
        Storage::disk('public')->assertExists(substr($light, strlen('storage/')));
        $this->get('/')->assertOk()->assertSee($light)->assertSee('<span class="s-mark-name">Lá Gió</span></span> <span class="s-mark-tail">Coffee</span>', false);
        $this->get('/login')->assertOk()->assertDontSee($light)->assertSee(ShopSettings::get('brand_logo'));

        // A name that is not "something Coffee" stays whole.
        ShopSettings::save(['shop_name' => 'Trà']);
        $this->assertSame(['Trà', null], Brand::nameParts());
        $this->save(['brand_logo_light' => $this->png(20)])->assertSessionHasErrors('brand_logo_light');
    }

    public function test_only_a_real_picture_sent_by_the_owner_is_accepted(): void
    {
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->save(['brand_logo' => $svg])->assertSessionHasErrors('brand_logo');
        $this->save(['brand_logo' => UploadedFile::fake()->createWithContent('logo.png', '<?php echo 1;')])->assertSessionHasErrors('brand_logo');
        $this->save(['brand_logo' => $this->png(20)])->assertSessionHasErrors('brand_logo');
        $this->save(['brand_color' => 'red;}</style>'])->assertSessionHasErrors('brand_color');

        foreach (['manager', 'cashier', 'barista'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->post(route('admin.settings.brand'), ['brand_color' => '#1f5c3a'])->assertForbidden();
        }
        $this->assertFalse(Brand::isCustomized());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_settings_page_says_which_version_runs_and_who_helps_with_it(): void
    {
        $this->actingAs($this->owner)->get(route('admin.settings'))->assertOk()->assertSeeText('Phần mềm quản lý quán · bản '.config('product.version'))->assertDontSeeText('Hỗ trợ:');

        config(['product.name' => 'Phần Mềm Thử', 'product.support_phone' => '0900 000 999']);
        $this->get(route('admin.settings'))->assertOk()->assertSeeText('Phần Mềm Thử · bản '.config('product.version').' · Hỗ trợ: 0900 000 999');
    }

    public function test_a_broken_stored_colour_never_reaches_the_page(): void
    {
        ShopSettings::save(['brand_color' => 'red;}</style><script>', 'brand_accent' => '#12345']);
        $this->assertSame('', Brand::css());
        $this->assertSame(Brand::DEFAULT_COLOR, Brand::color());
    }

    /**
     * One page of every frame: website, table menu, sign-in, account help, staff and admin, and an error page.
     *
     * @return array<string, string>
     */
    private function pages(): array
    {
        $this->post('/logout');
        $pages = [
            'website' => $this->get('/')->assertOk()->getContent(),
            'menu at the table' => $this->get('/qr/ban-mot')->assertOk()->getContent(),
            'sign in' => $this->get('/login')->assertOk()->getContent(),
            'forgotten password' => $this->get('/sys/f01/forgot-password')->assertOk()->getContent(),
            'not found' => $this->get('/khong-co-trang-nay')->assertNotFound()->getContent(),
        ];
        $this->actingAs($this->owner);

        return $pages + ['staff' => $this->get('/staff')->assertOk()->getContent(), 'settings' => $this->get('/admin/settings')->assertOk()->getContent()];
    }

    private function tableCard(): string
    {
        return TableQrCard::svg(DB::table('cafe_tables')->first(), null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(array $data): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('admin.settings.brand'), $data);
    }

    /**
     * A small real PNG, written by hand so the test does not need PHP's gd extension.
     */
    private function png(int $size = 96): UploadedFile
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $pixels = str_repeat("\0".str_repeat("\x1f\x5c\x3a", $size), $size);

        return UploadedFile::fake()->createWithContent('logo.png', "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress($pixels)).$chunk('IEND', ''));
    }
}
