<?php

namespace Tests\Feature\F09;

use App\Support\CleanDemo;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * The demo is opened to strangers, so it may hold nothing of a real shop and may never touch a real shop's data.
 */
class CleanDemoTest extends TestCase
{
    use RefreshDatabase;

    private const UNTIL = '2026-12-30 15:30:00';

    /**
     * Two demos with the same number, built once for the whole class: a build takes a few seconds.
     *
     * @var array<int, string>
     */
    private static array $folders = [];

    /** @var array<int, string> */
    private static array $output = [];

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = str_replace('\\', '/', sys_get_temp_dir()).'/clean-demo-'.Str::random(10);
        File::ensureDirectoryExists($this->scratch);
        if (self::$folders === []) {
            foreach ([0, 1] as $copy) {
                self::$folders[$copy] = $this->scratch.'-'.$copy;
                $running[$copy] = Process::path(base_path())->timeout(170)->start([PHP_BINARY, 'artisan', 'cafe:make-clean-demo', self::$folders[$copy], '--days=2', '--seed=7', '--until='.self::UNTIL]);
            }
            foreach ($running as $copy => $process) {
                self::$output[$copy] = $process->wait()->output();
            }
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$folders as $folder) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($folder);
        }
        self::$folders = self::$output = [];
        parent::tearDownAfterClass();
    }

    public function test_the_demo_is_a_whole_shop_with_nothing_real_in_it(): void
    {
        $this->assertStringContainsString('Không có dữ liệu thật.', self::$output[0]);
        $demo = $this->open(0);
        $this->assertSame('Cà phê Mẫu', $demo->query("select value from settings where key = 'shop_name'")->fetchColumn());
        $this->assertSame([6, 6, 40, 28], array_map(fn (string $table): int => (int) $demo->query("select count(*) from $table")->fetchColumn(), ['users', 'employees', 'customers', 'products']));
        $this->assertSame([], $demo->query("select name from products where image_path is null or image_path like '%provided-%'")->fetchAll(PDO::FETCH_COLUMN), 'every dish has a freely licensed photo');

        $texts = 0;
        foreach ($demo->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            foreach ($demo->query("select * from \"$table\"", PDO::FETCH_ASSOC) as $row) {
                foreach (array_filter($row, is_string(...)) as $column => $text) {
                    $texts++;
                    $this->assertDoesNotMatchRegularExpression('/(?<!\p{L})an[ _-]?nam(?!\p{L})|annam/iu', $text, "$table.$column");
                    foreach (preg_match_all('/@([\w-]+(?:\.[\w-]+)+)/', $text, $found) ? $found[1] : [] as $domain) {
                        $this->assertContains($domain, ['quanmau.test', 'example.com'], "$table.$column");
                    }
                }
            }
        }
        $this->assertGreaterThan(3000, $texts, 'the scan must really read the demo');
        foreach (['users' => null, 'employees' => 'phone', 'customers' => 'phone', 'suppliers' => 'phone', 'reservations' => 'phone', 'contact_messages' => 'phone'] as $table => $column) {
            foreach ($column ? $demo->query("select $column from $table where $column is not null")->fetchAll(PDO::FETCH_COLUMN) : [] as $phone) {
                $this->assertMatchesRegularExpression('/^0900 ?000 ?\d{3}$/', $phone, $table);
            }
        }
    }

    public function test_its_money_and_stock_agree(): void
    {
        $demo = $this->open(0);
        $number = fn (string $query): int => (int) $demo->query($query)->fetchColumn();

        $this->assertGreaterThan(12, $number("select count(*) from orders where status = 'completed'"));
        $this->assertSame(0, $number("select count(*) from orders o where status = 'completed' and not exists (select 1 from payments p where p.order_id = o.id and p.status = 'succeeded')"));
        $this->assertSame(0, $number('select count(*) from ingredients i where i.stock_milli <> (select coalesce(sum(m.change_milli), 0) from stock_movements m where m.ingredient_id = i.id)'));
        $this->assertSame(0, $number('select count(*) from ingredients where stock_milli < 0 or reserved_milli < 0'));
        $this->assertSame([1, 1], [$number('select count(*) from cash_shifts where closed_at is not null'), $number('select count(*) from cash_shifts where closed_at is null')], 'yesterday is closed, today is open');
        $this->assertSame(0, $number('select count(*) from orders where created_at > \''.self::UNTIL.'\''), 'nothing happens in the future');
    }

    public function test_the_same_number_gives_the_same_figures(): void
    {
        foreach (['select id, channel, source, status, created_at, completed_at from orders order by id', 'select order_id, method, amount, status from payments order by id', 'select name, stock_milli, reserved_milli from ingredients order by id',
            'select name, phone, email from customers order by id', 'select user_id, check_in_at, check_out_at from attendance_records order by id'] as $query) {
            $rows = $this->open(0)->query($query)->fetchAll(PDO::FETCH_ASSOC);
            $this->assertNotSame([], $rows, $query);
            $this->assertSame($rows, $this->open(1)->query($query)->fetchAll(PDO::FETCH_ASSOC), $query);
        }
    }

    public function test_it_stops_before_touching_the_data_in_use_or_a_folder_with_other_files(): void
    {
        $shop = $this->scratch.'/quan-mau.sqlite';
        file_put_contents($shop, 'the real shop');
        config(['database.connections.sqlite.database' => str_replace('/', '\\', strtoupper($shop))]);
        $this->artisan('cafe:make-clean-demo', ['folder' => $this->scratch])->expectsOutputToContain('đang là dữ liệu của quán')->assertFailed();

        config(['database.connections.sqlite.database' => ':memory:']);
        $this->artisan('cafe:make-clean-demo', ['folder' => $this->scratch])->expectsOutputToContain('đang có tệp khác')->assertFailed();

        $this->assertSame(['quan-mau.sqlite'], array_values(array_diff(scandir($this->scratch), ['.', '..'])));
        $this->assertSame('the real shop', file_get_contents($shop));
    }

    public function test_a_hard_link_to_the_data_in_use_is_recognised(): void
    {
        file_put_contents($this->scratch.'/shop.sqlite', 'the real shop');
        link($this->scratch.'/shop.sqlite', $this->scratch.'/quan-mau.sqlite');
        config(['database.connections.sqlite.database' => $this->scratch.'/shop.sqlite']);

        $this->artisan('cafe:make-clean-demo', ['folder' => $this->scratch])->expectsOutputToContain('đang là dữ liệu của quán')->assertFailed();
    }

    public function test_the_inner_step_refuses_to_fill_any_other_database(): void
    {
        $before = collect(Schema::getTables())->mapWithKeys(fn (array $table): array => [$table['name'] => DB::table($table['name'])->count()])->all();

        $this->assertThrows(fn () => $this->artisan('cafe:fill-clean-demo', ['days' => 1, 'seed' => 1, 'until' => self::UNTIL])->run(), \RuntimeException::class, 'chỉ chạy bên trong');

        $this->assertSame($before, collect(Schema::getTables())->mapWithKeys(fn (array $table): array => [$table['name'] => DB::table($table['name'])->count()])->all());
    }

    public function test_the_check_finds_real_people_and_the_real_shop(): void
    {
        foreach (['chu@gmail.com', 'Gọi 0912345678', '0912 345 678', '+84 912.345.678', '84912345678', 'SĐT:0987-654-321.', 'Quán An Nam Café', 'an-nam-logo', 'https://annam.vn'] as $text) {
            $this->assertNotNull(CleanDemo::foreignText($text), $text);
        }
        foreach (['khachmau01@example.com', 'lan@quanmau.test', '0900 000 201', '+84900000304', 'Lê Hoàng Nam', '2026-12-30 15:30:00', 'PO-B1-20261228-00001', '{"total":1090000000}', (string) Str::uuid()] as $text) {
            $this->assertNull(CleanDemo::foreignText($text), $text);
        }

        DB::table('settings')->insert(['key' => 'note', 'value' => 'Gọi chị Hoa 0912 345 678', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['settings.value: số điện thoại lạ 0912 345 678'], CleanDemo::problems());
    }

    public function test_only_a_demo_made_here_can_be_opened(): void
    {
        $this->assertSame(self::UNTIL, CleanDemo::until(self::$folders[0])->toDateTimeString());
        $this->assertNull(CleanDemo::until($this->scratch), 'nothing there');

        $shop = new PDO('sqlite:'.$this->scratch.'/quan-mau.sqlite');
        $shop->exec('create table settings (key text, value text)');
        $shop->exec("insert into settings values ('shop_name', 'Quán thật')");
        $this->assertNull(CleanDemo::until($this->scratch), 'a real shop has no mark');
    }

    /**
     * public/storage is a link to the real shop's uploads; Windows has many spellings that lead to it.
     */
    public function test_the_demo_never_serves_the_uploads_of_the_real_shop(): void
    {
        foreach (['public/css', 'shop-uploads', 'demo/app/public/logo'] as $part) {
            File::ensureDirectoryExists($this->scratch.'/'.$part);
        }
        file_put_contents($this->scratch.'/public/index.php', '<?php echo "APP";');
        file_put_contents($this->scratch.'/public/css/a.css', 'css');
        file_put_contents($this->scratch.'/shop-uploads/secret.txt', 'REAL');
        file_put_contents($this->scratch.'/demo/app/public/logo/a.txt', 'DEMO');
        app('files')->link($this->scratch.'/shop-uploads', $this->scratch.'/public/storage');
        $this->assertSame('REAL', file_get_contents($this->scratch.'/public/storage/secret.txt'), 'the link works');

        $answers = $this->askRouter(['/css/a.css', '/storage/logo/a.txt', '/', '/login', '/storage/secret.txt', '/Storage/secret.txt', '//storage/secret.txt', '/css/../storage/secret.txt', '/storage%2Fsecret.txt', '/storage./secret.txt', '/storage%20/secret.txt',
            '/storage::$INDEX_ALLOCATION/secret.txt', '/storage:$I30:$INDEX_ALLOCATION/secret.txt', '/storage/secret.txt::$DATA', '/storage/secret.txt%20', '/%5cstorage%5csecret.txt', '/storage/../../shop-uploads/secret.txt', '/storage/%2e%2e/%2e%2e/%2e%2e/shop-uploads/secret.txt']);

        $this->assertSame(['static', 'DEMO', 'APP', 'APP'], array_values(array_slice($answers, 0, 4)));
        foreach (array_slice($answers, 4) as $address => $answer) {
            $this->assertContains($answer, ['', 'APP'], $address);
        }
    }

    /**
     * Through a real web server, because PHP's own one hides the folder names from Laravel's usual place to look: a logo
     * sent to the opened demo once landed among the uploads of the shop installed here.
     */
    public function test_a_picture_sent_to_the_opened_demo_stays_in_the_demo(): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) Str::afterLast(stream_socket_get_name($free, false), ':');
        fclose($free);
        $server = CleanDemo::server(self::$folders[1], $port, '127.0.0.1')->start();

        try {
            $cookies = new CookieJar;
            $visitor = fn () => Http::baseUrl("http://127.0.0.1:$port")->withOptions(['cookies' => $cookies])->timeout(20)->retry(40, 250, throw: false);
            $token = fn (string $page): string => preg_match('/name="_token" value="([^"]+)"/', $page, $found) === 1 ? $found[1] : '';
            $page = $visitor()->get('/login')->body();
            $this->assertStringContainsString(CleanDemo::SHOP_NAME, $page);
            $visitor()->asForm()->post('/login/demo/owner', ['_token' => $token($page)]);
            $settings = $visitor()->get('/admin/settings')->body();
            $this->assertStringContainsString('brand_logo', $settings, 'signed in as the made-up owner');

            $row = "\0".str_repeat("\x1f\x5c\x3a", 96);
            $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
            $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 96, 96, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress(str_repeat($row, 96))).$chunk('IEND', '');
            $visitor()->attach('brand_logo', $png, 'logo.png')->post(route('admin.settings.brand', absolute: false), ['_token' => $token($settings)]);

            $logo = (string) $this->open(1)->query("select value from settings where key = 'brand_logo'")->fetchColumn();
            $this->assertMatchesRegularExpression('#^storage/brand/\w+\.png$#', $logo);
            $file = substr($logo, strlen('storage/'));
            $strays = array_filter([storage_path('app/public/'.$file), base_path('storage/app/public/'.$file)], is_file(...));
            array_map(unlink(...), array_unique($strays));
            $this->assertSame([], $strays, 'nothing was written among the uploads of the shop installed here');
            $this->assertSame($png, file_get_contents(self::$folders[1].'/kho/app/public/'.$file));
            $this->assertSame($png, $visitor()->get('/'.$logo)->body());
        } finally {
            $server->stop();
        }
    }

    /**
     * @param  array<int, string>  $addresses
     * @return array<string, string>
     */
    private function askRouter(array $addresses): array
    {
        $script = $this->scratch.'/ask.php';
        file_put_contents($script, '<?php foreach (json_decode($argv[3]) as $uri) { $_SERVER["DOCUMENT_ROOT"] = $argv[1]; $_SERVER["REQUEST_URI"] = $uri; ob_start(); $sent = require $argv[2]; $body = ob_get_clean(); $answers[$uri] = $sent === false ? "static" : $body; } echo json_encode($answers);');
        $result = Process::env(['LARAVEL_STORAGE_PATH' => $this->scratch.'/demo'])->run([PHP_BINARY, $script, $this->scratch.'/public', base_path('../scripts/demo-router.php'), json_encode($addresses)]);

        return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function open(int $copy): PDO
    {
        return new PDO('sqlite:'.CleanDemo::database(self::$folders[$copy]), options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    }
}
