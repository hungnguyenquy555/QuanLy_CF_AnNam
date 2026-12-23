<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\BackupVault;
use App\Support\DashboardStats;
use App\Support\OrderLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The four fixes: refunds counted once, discount shared over lines, items cancelled after preparation are a loss,
 * backups encrypted and copied off the shop computer.
 */
class MoneyAndBackupFixesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A completed takeaway order with the given lines ([price, status]) and one cash payment.
     */
    private function completedOrder(array $lines, int $paid, int $discount = 0): int
    {
        $productId = DB::table('products')->insertGetId(['name' => 'Bạc xỉu', 'category' => 'Cà phê', 'price' => 35000, 'available' => true, 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId(['status' => 'completed', 'channel' => 'takeaway', 'is_demo' => false, 'discount_amount' => $discount, 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $batchId = DB::table('order_batches')->insertGetId(['order_id' => $orderId, 'status' => 'confirmed', 'receipt_token' => Str::random(40), 'request_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ($lines as [$price, $status]) {
            DB::table('order_items')->insert(['order_batch_id' => $batchId, 'product_id' => $productId, 'name_snapshot' => 'Bạc xỉu', 'unit_price' => $price, 'quantity' => 1, 'line_total' => $price, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('payments')->insert(['order_id' => $orderId, 'user_id' => User::factory()->create(['role' => 'cashier'])->id, 'method' => 'cash', 'amount' => $paid, 'request_key' => (string) Str::uuid(), 'status' => 'succeeded', 'created_at' => now(), 'updated_at' => now()]);

        return $orderId;
    }

    private function refund(User $owner, int $orderId, int $amount): void
    {
        $this->actingAs($owner)->post('/staff/orders/'.$orderId.'/refund', ['method' => 'transfer', 'amount' => $amount, 'reason' => 'Thử', 'request_key' => (string) Str::uuid()])->assertRedirect();
    }

    private function reportSummary(User $owner): array
    {
        return $this->actingAs($owner)->get('/admin/reports')->assertOk()->viewData('summary');
    }

    public function test_refund_of_a_cancelled_paid_item_is_not_subtracted_twice(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        // 2 × 35k, guest paid 70k, then one item was cancelled: 35k is the guest's credit, not a sale.
        $orderId = $this->completedOrder([[35000, 'served'], [35000, 'cancelled']], 70000);
        $this->refund($owner, $orderId, 35000);

        $this->assertDatabaseHas('refunds', ['order_id' => $orderId, 'amount' => 35000, 'revenue_adjustment' => 0]);
        $summary = $this->reportSummary($owner);
        $this->assertSame([35000, 0, 35000, 35000], [$summary['gross'], $summary['refunds'], $summary['refunds_paid'], $summary['net_sales']]);
        $this->assertSame(35000, DashboardStats::build()['today']['revenue']);
    }

    public function test_goodwill_refund_on_a_settled_order_lowers_revenue_once_and_keeps_it_settled(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $orderId = $this->completedOrder([[60000, 'served'], [40000, 'served']], 100000);
        $this->refund($owner, $orderId, 20000);

        $this->assertDatabaseHas('refunds', ['order_id' => $orderId, 'revenue_adjustment' => 20000]);
        $ledger = OrderLedger::summary(DB::table('orders')->find($orderId));
        $this->assertSame([100000, 20000, 80000, 0, 0], [$ledger['payable'], $ledger['revenue_refunds'], $ledger['net_paid'], $ledger['outstanding'], $ledger['credit']]);
        $this->assertSame(80000, $this->reportSummary($owner)['net_sales']);
        $this->assertSame(80000, DashboardStats::build()['today']['revenue']);
    }

    public function test_order_discount_is_shared_over_lines_and_product_revenue_matches_net_sales(): void
    {
        $lines = fn (array $totals) => collect($totals)->map(fn (int $total, int $i) => (object) ['id' => $i + 1, 'line_total' => $total]);
        $this->assertSame([1 => 6000, 2 => 4000], OrderLedger::allocateDiscount($lines([60000, 40000]), 10000));
        $this->assertSame([1 => 3334, 2 => 3333, 3 => 3333], OrderLedger::allocateDiscount($lines([10000, 10000, 10000]), 10000));
        $this->assertSame([1 => 0, 2 => 0], OrderLedger::allocateDiscount($lines([5000, 5000]), 0));

        $owner = User::factory()->create(['role' => 'owner']);
        $this->completedOrder([[60000, 'served'], [40000, 'served']], 90000, 10000);
        $page = $this->actingAs($owner)->get('/admin/reports')->assertOk();
        $this->assertSame(90000, $page->viewData('summary')['net_sales']);
        $this->assertSame(90000, $page->viewData('products')->sum('revenue'));
        $csv = $this->actingAs($owner)->get('/admin/reports?export=products')->streamedContent();
        $this->assertStringContainsString('"Bạc xỉu",2,100000,90000', $csv);
    }

    public function test_item_cancelled_after_preparation_is_a_loss_not_cost_of_goods_sold(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $orderId = $this->completedOrder([[35000, 'served'], [35000, 'cancelled']], 35000);
        $ingredientId = DB::table('ingredients')->insertGetId(['name' => 'Cà phê hạt', 'unit' => 'g', 'stock_milli' => 1000000, 'created_at' => now(), 'updated_at' => now()]);
        $items = DB::table('order_items')->orderBy('id')->pluck('id');
        foreach ($items as $itemId) {
            // 20 g at 300 ₫/g = 6,000 ₫ each.
            DB::table('stock_movements')->insert(['ingredient_id' => $ingredientId, 'type' => 'consume', 'order_item_id' => $itemId, 'change_milli' => -20000, 'unit_cost' => 300, 'reason' => 'Pha chế', 'created_at' => now(), 'updated_at' => now()]);
        }

        $summary = $this->reportSummary($owner);
        $this->assertSame([6000, 6000, 23000], [$summary['cogs'], $summary['cancelled_after_prep'], $summary['gross_profit']]);
        $this->assertSame(1, DB::table('stock_movements')->where('order_item_id', $items[1])->count(), 'không xuất kho lần hai');
        $this->assertNotNull($orderId);
    }

    public function test_backup_is_encrypted_copied_off_site_verified_and_restorable(): void
    {
        $key = random_bytes(32);
        config(['cafe.backup.key' => 'base64:'.base64_encode($key), 'cafe.backup.disk' => 'offsite']);
        Storage::fake('offsite');
        $directory = $this->temporaryFolder();
        // Longer than two encryption blocks, so the block boundaries are covered too.
        $dump = "CREATE TABLE orders (id int);\n".str_repeat("INSERT INTO orders VALUES (1);\n", 80000);
        file_put_contents($directory.'/dump.sql', $dump);

        foreach (['20261201', '20261202', '20261203'] as $day) {
            BackupVault::encryptFile($directory.'/dump.sql', $directory.'/an-nam-'.$day.'-000000-aaaaaa.zip.enc', (string) BackupVault::key());
            BackupVault::ship($directory.'/an-nam-'.$day.'-000000-aaaaaa.zip.enc');
        }
        $sealed = (string) Storage::disk('offsite')->get('an-nam-20261203-000000-aaaaaa.zip.enc');
        $this->assertStringNotContainsString('INSERT INTO', $sealed);
        $this->assertSame(1, BackupVault::pruneRemote(2));
        Storage::disk('offsite')->assertMissing('an-nam-20261201-000000-aaaaaa.zip.enc');

        $out = $directory.'/restored.sql';
        $this->artisan('cafe:backup-decrypt', ['file' => $directory.'/an-nam-20261203-000000-aaaaaa.zip.enc', '--out' => $out])->assertSuccessful();
        $this->assertSame($dump, file_get_contents($out));

        $lastBlock = 5 + 8 + 2 * (20 + 1048576);
        $this->assertDecryptFails($sealed, random_bytes(32));
        $this->assertDecryptFails(substr($sealed, 0, $lastBlock), $key);
        $this->assertDecryptFails(substr($sealed, 0, -1), $key);
    }

    public function test_backups_in_the_first_encrypted_format_still_open(): void
    {
        $key = random_bytes(32);
        $iv = random_bytes(12);
        $cipher = openssl_encrypt((string) gzencode('CREATE TABLE orders (id int);'), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'ANBK1');
        $directory = $this->temporaryFolder();
        file_put_contents($directory.'/an-nam-20261201-000000-aaaaaa.sql.gz.enc', 'ANBK1'.$iv.$tag.$cipher);

        BackupVault::decryptFile($directory.'/an-nam-20261201-000000-aaaaaa.sql.gz.enc', $directory.'/restored.sql', $key);

        $this->assertSame('CREATE TABLE orders (id int);', file_get_contents($directory.'/restored.sql'));
    }

    /**
     * A folder of its own for every test run, since several test runs may share this computer.
     */
    private function temporaryFolder(): string
    {
        $directory = storage_path('framework/testing/backups-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

        return $directory;
    }

    private function assertDecryptFails(string $sealed, string $key): void
    {
        $directory = $this->temporaryFolder();
        file_put_contents($directory.'/hong.enc', $sealed);
        try {
            BackupVault::decryptFile($directory.'/hong.enc', $directory.'/hong.sql', $key);
            $this->fail('Khóa sai hoặc tệp bị cắt phải báo lỗi.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Sai khóa', $exception->getMessage());
            $this->assertFileDoesNotExist($directory.'/hong.sql');
        }
    }
}
