<?php

namespace Tests\Feature\B05;

use App\Domains\Pos\Services\B05_Invoice\LanPrinter;
use App\Domains\Pos\Services\B05_Invoice\PrinterException;
use App\Domains\Pos\Services\B05_Invoice\ReceiptImage;
use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Models\User;
use App\Support\ShopNetwork;
use App\Support\ShopSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LanPrinterTest extends TestCase
{
    use RefreshDatabase;

    private LanPrinter $printer;

    protected function setUp(): void
    {
        parent::setUp();
        if (! ReceiptImage::supported()) {
            $this->markTestSkipped('PHP chưa bật extension gd.');
        }
        $this->printer = new class extends LanPrinter
        {
            /** @var list<array{drawer: bool, document: string|null}> */
            public array $sent = [];

            public ?string $problem = null;

            /** @var list<string> */
            public array $found = [];

            public function send(bool $openDrawer, ?string $document): void
            {
                if ($this->problem !== null) {
                    throw new PrinterException($this->problem);
                }
                $this->sent[] = ['drawer' => $openDrawer, 'document' => $document];
            }

            public function search(string $ownIp, int $port): array
            {
                return $this->found;
            }
        };
        $this->app->instance(LanPrinter::class, $this->printer);
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'two_factor_confirmed_at' => $role === 'owner' ? now() : null]);
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function turnOn(array $extra = []): void
    {
        ShopSettings::save($extra + ['printer_enabled' => '1', 'printer_host' => '192.168.1.50', 'printer_auto_ticket' => '0']);
    }

    /**
     * An open takeaway order of 70.000 ₫ with a cash shift open.
     */
    private function order(User $cashier): int
    {
        $product = DB::table('products')->insertGetId(['name' => 'Cà phê kem muối', 'category' => 'Cà phê', 'price' => 35000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 2]]])->assertRedirect();

        return (int) DB::table('orders')->value('id');
    }

    private function pay(int $order, int $amount, string $method = 'cash', ?string $key = null)
    {
        return $this->post("/staff/orders/{$order}/pay", ['method' => $method, 'amount' => $amount, 'request_key' => $key ?? (string) Str::uuid(), 'transfer_verified' => '1']);
    }

    public function test_full_cash_payment_prints_once_and_opens_the_drawer(): void
    {
        $this->turnOn();
        $order = $this->order($this->staff('cashier'));
        $key = (string) Str::uuid();

        $this->pay($order, 70000, key: $key)->assertRedirect()->assertSessionMissing('warning');
        $this->pay($order, 70000, key: $key)->assertRedirect();

        $this->assertCount(1, $this->printer->sent);
        $this->assertTrue($this->printer->sent[0]['drawer']);
        $this->assertStringStartsWith("\x1B@\x1Dv0\x00".pack('v', 72), $this->printer->sent[0]['document']);
        $this->assertStringEndsWith("\x1DVB\x00", $this->printer->sent[0]['document']);
        $this->assertDatabaseHas('print_jobs', ['reference_type' => 'order', 'reference_id' => $order, 'status' => 'printed', 'job_type' => 'receipt']);
    }

    public function test_part_payment_only_opens_the_drawer_and_transfer_only_prints(): void
    {
        $this->turnOn();
        $order = $this->order($this->staff('cashier'));

        $this->pay($order, 20000)->assertRedirect();
        $this->pay($order, 50000, 'transfer')->assertRedirect();

        $this->assertSame([true, false], array_column($this->printer->sent, 'drawer'));
        $this->assertNull($this->printer->sent[0]['document']);
        $this->assertNotNull($this->printer->sent[1]['document']);
    }

    public function test_payment_through_the_shared_service_prints_too(): void
    {
        $this->turnOn();
        $cashier = $this->staff('cashier');
        $order = $this->order($cashier);

        $this->actingAs($cashier)->postJson("/pos/b04/orders/{$order}/collect", ['method' => 'cash', 'amount' => 70000, 'request_key' => (string) Str::uuid()])->assertCreated();

        $this->assertCount(1, $this->printer->sent);
        $this->assertNotNull($this->printer->sent[0]['document']);
    }

    public function test_printer_problem_keeps_the_payment_and_warns_then_the_receipt_can_be_printed_again(): void
    {
        $this->turnOn();
        $order = $this->order($this->staff('cashier'));
        $this->printer->problem = 'Máy in hết giấy. Thay giấy rồi in lại.';

        $this->pay($order, 70000)->assertRedirect()->assertSessionHas('success')
            ->assertSessionHas('warning', fn (string $text) => str_contains($text, 'hết giấy'));
        $this->assertDatabaseHas('payments', ['order_id' => $order, 'amount' => 70000, 'status' => 'succeeded']);
        $this->assertDatabaseHas('print_jobs', ['reference_id' => $order, 'status' => 'failed', 'last_error' => $this->printer->problem]);

        $this->printer->problem = null;
        $key = (string) Str::uuid();
        $this->post("/staff/orders/{$order}/print", ['request_key' => $key])->assertSessionHas('success');
        $this->post("/staff/orders/{$order}/print", ['request_key' => $key]);
        $this->assertCount(1, $this->printer->sent);
        $this->assertFalse($this->printer->sent[0]['drawer'], 'In lại không được mở két.');
    }

    public function test_rejected_payment_and_disabled_printer_print_nothing(): void
    {
        $order = $this->order($this->staff('cashier'));
        $this->turnOn();
        $this->pay($order, 90000)->assertSessionHasErrors();
        ShopSettings::save(['printer_enabled' => '0']);
        $this->pay($order, 70000)->assertRedirect()->assertSessionMissing('warning');

        $this->assertSame([], $this->printer->sent);
        $this->assertSame(0, DB::table('print_jobs')->count());
    }

    public function test_only_the_owner_sets_up_the_printer_and_only_with_a_shop_network_address(): void
    {
        $data = ['printer_enabled' => '1', 'printer_host' => '192.168.110.50', 'printer_port' => 9100, 'printer_paper_mm' => '58', 'printer_auto_receipt' => '1', 'printer_auto_ticket' => '1', 'printer_open_drawer' => '0'];
        $this->actingAs($this->staff('cashier'))->post('/admin/settings/printer', $data)->assertForbidden();
        $this->post('/admin/settings/printer/test')->assertForbidden();

        $this->actingAs($this->staff('owner'));
        foreach (['8.8.8.8', '127.0.0.1', 'example.com', ''] as $host) {
            $this->post('/admin/settings/printer', ['printer_host' => $host] + $data)->assertSessionHasErrors('printer_host');
        }
        $this->post('/admin/settings/printer', $data)->assertSessionHasNoErrors();
        $this->assertSame(58, ReceiptPrinter::paperMm());
        $this->get('/admin/settings')->assertOk()->assertSee('Máy in hóa đơn')->assertSee('192.168.110.50');

        $this->post('/admin/settings/printer/test', ['open_drawer' => '1'])->assertSessionHas('success');
        $this->assertTrue($this->printer->sent[0]['drawer']);
        $this->assertStringStartsWith("\x1B@\x1Dv0\x00".pack('v', 48), $this->printer->sent[0]['document']);
    }

    public function test_owner_finds_the_printer_without_typing_its_address(): void
    {
        config(['app.lan_ip' => '192.168.110.145']);
        $this->actingAs($this->staff('cashier'))->post('/admin/settings/printer/find')->assertForbidden();
        $this->actingAs($this->staff('owner'));

        $this->followingRedirects()->post('/admin/settings/printer/find')->assertOk()
            ->assertSee('Chưa thấy máy in nào trong mạng 192.168.110.x')->assertSee('Không tìm thấy máy in?');

        ShopSettings::save(['printer_port' => '9178']);
        $this->printer->found = ['192.168.110.50', '192.168.110.7'];
        $this->followingRedirects()->post('/admin/settings/printer/find')->assertOk()
            ->assertSee('Đã thấy máy in ở 192.168.110.50')->assertSee('Còn thấy 192.168.110.7')->assertSee('value="192.168.110.50"', false)->assertSee('value="9100"', false);
        $this->assertSame('', ShopSettings::get('printer_host'), 'Chưa bấm lưu thì chưa đổi cài đặt.');
        $this->assertFalse(LanPrinter::enabled());
        $this->assertSame([], $this->printer->sent);
    }

    public function test_order_page_offers_the_printer_and_browser_pages_follow_the_paper_width(): void
    {
        $order = $this->order($this->staff('cashier'));
        $this->get("/staff/orders/{$order}")->assertOk()->assertSee('In phiếu tạm tính')->assertSee('/print?auto=1', false)->assertDontSee('Xem phiếu trên màn hình');
        $this->turnOn(['printer_paper_mm' => '58']);
        $this->get("/staff/orders/{$order}")->assertOk()->assertSee('In phiếu tạm tính')->assertSee('Xem phiếu trên màn hình')->assertDontSee('auto=1', false);
        $this->get("/staff/orders/{$order}/print")->assertOk()->assertSee('size:58mm auto', false)->assertSee('Cà phê kem muối');
        $this->get('/staff/orders/999999/print')->assertNotFound();
    }

    public function test_sending_dishes_prints_one_bar_ticket_at_once(): void
    {
        $this->turnOn(['printer_auto_ticket' => '1']);
        $cashier = $this->staff('cashier');
        $order = $this->order($cashier);
        $batch = (int) DB::table('order_batches')->value('id');
        $this->assertCount(1, $this->printer->sent);
        $this->assertFalse($this->printer->sent[0]['drawer']);
        $this->assertDatabaseHas('print_jobs', ['job_key' => 'ticket-'.$batch, 'job_type' => 'ticket', 'reference_type' => 'order_batch', 'reference_id' => $batch, 'status' => 'printed']);

        $product = DB::table('products')->value('id');
        $table = DB::table('cafe_tables')->insertGetId(['name' => 'Bàn in phiếu', 'qr_token' => Str::random(40), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $data = ['request_key' => (string) Str::uuid(), 'items' => [['product_id' => $product, 'quantity' => 1]]];
        $this->post("/staff/tables/{$table}/order", $data)->assertSessionHasNoErrors();
        $this->post("/staff/tables/{$table}/order", $data)->assertSessionHasNoErrors();
        $this->assertCount(2, $this->printer->sent, 'Bấm hai lần chỉ ra một phiếu.');

        $line = ['product_id' => $product, 'quantity' => 1];
        $this->postJson('/pos/b01/send', ['request_key' => (string) Str::uuid(), 'channel' => 'takeaway', 'lines' => [$line]])->assertCreated()->assertJsonPath('print_warning', null);
        $this->assertCount(3, $this->printer->sent);

        ShopSettings::save(['printer_auto_ticket' => '0']);
        $this->post('/staff/takeaway', ['request_key' => (string) Str::uuid(), 'items' => [$line]])->assertRedirect();
        $this->assertCount(3, $this->printer->sent);
    }

    public function test_guest_order_prints_its_ticket_only_when_staff_confirm_it(): void
    {
        $order = $this->order($this->staff('cashier'));
        $this->turnOn(['printer_auto_ticket' => '1']);
        $batch = (int) DB::table('order_batches')->where('order_id', $order)->value('id');
        DB::table('order_batches')->where('id', $batch)->update(['status' => 'pending', 'source' => 'qr']);
        $this->post("/staff/batches/{$batch}/print", ['request_key' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame([], $this->printer->sent);

        $this->post("/staff/batches/{$batch}/confirm")->assertSessionHas('success');
        $this->assertCount(1, $this->printer->sent);
    }

    public function test_printer_problem_keeps_the_dishes_and_the_ticket_can_be_printed_again(): void
    {
        $this->turnOn(['printer_auto_ticket' => '1']);
        $this->printer->problem = 'Máy in hết giấy. Thay giấy rồi in lại.';
        $this->order($this->staff('cashier'));
        $this->assertStringContainsString('hết giấy', session('warning'));
        $batch = (int) DB::table('order_batches')->where('status', 'confirmed')->value('id');
        $line = ['product_id' => DB::table('products')->value('id'), 'quantity' => 1];
        $answer = $this->postJson('/pos/b01/send', ['request_key' => (string) Str::uuid(), 'channel' => 'takeaway', 'lines' => [$line]])->assertCreated();
        $this->assertStringContainsString('hết giấy', $answer->json('print_warning'));

        $this->printer->problem = null;
        $this->actingAs($this->staff('barista'));
        $data = ['request_key' => (string) Str::uuid()];
        $this->post("/staff/batches/{$batch}/print", $data)->assertSessionHas('success');
        $this->post("/staff/batches/{$batch}/print", $data);
        $this->assertCount(1, $this->printer->sent);
    }

    public function test_ticket_includes_notes_and_refuses_an_unknown_batch(): void
    {
        $this->turnOn();
        $this->order($this->staff('cashier'));
        DB::table('order_items')->update(['note' => 'Ít đá, mang ra cùng bánh', 'toppings_snapshot' => json_encode([['name' => 'Trân châu trắng', 'price' => 5000]])]);
        $batch = (int) DB::table('order_batches')->value('id');
        $withNote = imagesy(app(ReceiptPrinter::class)->ticket($batch)->draw());
        DB::table('order_items')->update(['note' => null]);
        $this->assertLessThan($withNote, imagesy(app(ReceiptPrinter::class)->ticket($batch)->draw()));
        $this->expectException(PrinterException::class);
        app(ReceiptPrinter::class)->ticket(999999);
    }

    public function test_invoice_screen_prints_on_paper_too(): void
    {
        $order = $this->order($this->staff('cashier'));
        $this->pay($order, 70000)->assertRedirect();
        DB::table('order_items')->update(['status' => 'served']);
        DB::table('orders')->where('id', $order)->update(['status' => 'completed']);
        $invoice = $this->postJson("/pos/b05/orders/{$order}/issue")->json('data.id');
        $this->assertNotNull($invoice);
        $this->turnOn();
        $data = ['request_key' => (string) Str::uuid()];
        $this->post(route('b05.print', $invoice), $data)->assertSessionHas('status', 'Đã gửi phiếu tới máy in.');
        $this->post(route('b05.print', $invoice), $data);

        $this->assertCount(1, $this->printer->sent);
        $this->assertDatabaseHas('print_jobs', ['reference_type' => 'invoice', 'reference_id' => $invoice, 'status' => 'printed']);
        $this->printer->problem = 'Nắp máy in đang mở. Đóng nắp rồi in lại.';
        $this->post(route('b05.print', $invoice), ['request_key' => (string) Str::uuid()])->assertSessionHas('warning', $this->printer->problem);
    }

    /**
     * Talks to a stand-in printer in another process over the real network address of this machine.
     */
    public function test_real_connection_delivers_every_byte_and_reports_paper_and_network_problems(): void
    {
        $host = ShopNetwork::detectedIp();
        if ($host === null) {
            $this->markTestSkipped('Máy không có địa chỉ mạng nội bộ.');
        }
        $document = str_repeat(random_bytes(1000), 150);
        foreach (['ready' => null, 'silent' => null, 'paper' => 'hết giấy', 'cover' => 'Nắp máy in'] as $mode => $problem) {
            [$process, $pipes, $port] = $this->standIn($host, $mode);
            ShopSettings::save(['printer_host' => $host, 'printer_port' => (string) $port]);
            $message = null;
            try {
                (new LanPrinter)->send(true, $document);
            } catch (PrinterException $error) {
                $message = $error->getMessage();
            }
            $received = base64_decode((string) stream_get_contents($pipes[1]));
            proc_close($process);

            $this->assertStringStartsWith("\x1Bp\x00", $received, "Két phải mở trước ({$mode}).");
            if ($problem === null) {
                $this->assertNull($message, $mode);
                $this->assertTrue(str_ends_with($received, $document), "Mất dữ liệu ({$mode}).");
            } else {
                $this->assertStringContainsString($problem, (string) $message);
                $this->assertLessThan(20, strlen($received));
            }
        }

        $this->expectExceptionMessage('Không kết nối được máy in');
        (new LanPrinter)->send(false, $document);
    }

    /**
     * Two stand-ins share one port on loopback addresses, so the search meets nothing else of this machine or its network.
     */
    public function test_search_puts_the_receipt_printer_before_other_machines(): void
    {
        [$printer, $printerPipes, $port] = $this->standIn('127.0.0.9', 'ready', 0, 2);
        [$other, $otherPipes] = $this->standIn('127.0.0.5', 'silent', $port, 2);

        $this->assertSame(['127.0.0.9', '127.0.0.5'], (new LanPrinter)->search('127.0.0.1', $port));

        $this->assertSame("\x10\x04\x02", base64_decode((string) stream_get_contents($printerPipes[1])), 'Tìm máy in không được làm ra giấy.');
        stream_get_contents($otherPipes[1]);
        proc_close($printer);
        proc_close($other);
        $this->assertSame([], (new LanPrinter)->search('127.0.0.1', $port));
    }

    /**
     * @return array{0: resource, 1: array<int, resource>, 2: int}
     */
    private function standIn(string $host, string $mode, int $port = 0, int $visits = 1): array
    {
        $code = <<<'PHP'
            [, $host, $mode, $port, $visits] = $argv;
            $server = stream_socket_server("tcp://$host:$port");
            fwrite(STDERR, substr(strrchr(stream_socket_get_name($server, false), ':'), 1)."\n");
            $all = '';
            while ($visits-- > 0 && ($client = stream_socket_accept($server, 10))) {
                while (($part = fread($client, 65536)) !== '' && $part !== false) {
                    $all .= $part;
                    if ($mode !== 'silent' && strlen($all) < 20) {
                        if (str_ends_with($part, "\x10\x04\x02")) { fwrite($client, $mode === 'cover' ? "\x16" : "\x12"); }
                        if (str_ends_with($part, "\x10\x04\x04")) { fwrite($client, $mode === 'paper' ? "\x72" : "\x12"); }
                    }
                }
            }
            echo base64_encode($all);
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $host, $mode, (string) $port, (string) $visits], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $port = (int) fgets($pipes[2]);
        $this->assertGreaterThan(0, $port);

        return [$process, $pipes, $port];
    }
}
