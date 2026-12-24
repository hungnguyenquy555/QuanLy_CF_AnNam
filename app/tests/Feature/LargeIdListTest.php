<?php

namespace Tests\Feature;

use App\Domains\Crm\Services\E01_Crm\CustomerDirectoryService;
use App\Domains\Crm\Services\E01_Crm\CustomerGroupService;
use App\Domains\Crm\Services\E01_Crm\CustomerInsightService;
use App\Domains\Crm\Services\E03_Promotion\PromotionService;
use App\Domains\Crm\Services\E04_Voucher\VoucherStatsService;
use App\Domains\Management\Services\D02_Product\ProductCatalogService;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * SQLite refuses a query with too many "?" values (999 on older versions), so long lists of ids must go into the query
 * as plain whole numbers.
 */
class LargeIdListTest extends TestCase
{
    use RefreshDatabase;

    private const SQLITE_VARIABLE_LIMIT = 999;

    private const LONG_LIST = 1200;

    private function withFewVariables(Closure $work): mixed
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $work();
        $counts = array_map(fn (array $query): int => count($query['bindings']), DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertNotEmpty($counts);
        $this->assertLessThan(self::SQLITE_VARIABLE_LIMIT, max($counts));

        return $result;
    }

    public function test_customer_groups_work_with_more_members_than_sqlite_takes_variables(): void
    {
        $customers = array_map(fn (int $n): array => ['name' => 'Khách '.$n, 'email' => "khach{$n}@example.test", 'created_at' => now(), 'updated_at' => now()], range(1, self::LONG_LIST));
        foreach (array_chunk($customers, 100) as $chunk) {
            DB::table('customers')->insert($chunk);
        }
        $ids = DB::table('customers')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $groups = app(CustomerGroupService::class);
        $full = (int) DB::table('crm_segments')->insertGetId(['name' => 'Khách VIP', 'kind' => 'vip', 'created_at' => now(), 'updated_at' => now()]);
        $empty = (int) DB::table('crm_segments')->insertGetId(['name' => 'Chưa có ai', 'kind' => 'vip', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(self::LONG_LIST, $this->withFewVariables(fn (): int => $groups->addMembers($full, $ids)));
        $this->assertSame(0, $this->withFewVariables(fn (): int => $groups->addMembers($empty, [])));
        $this->assertCount(self::LONG_LIST, $this->withFewVariables(fn (): array => app(CustomerInsightService::class)->vipGroupMembers($ids)));

        $directory = app(CustomerDirectoryService::class);
        $this->assertNotEmpty($this->withFewVariables(fn (): array => $directory->search(['group_id' => $full], true)));
        // An empty group lists nobody, not everybody.
        $this->assertSame([], $this->withFewVariables(fn (): array => $directory->search(['group_id' => $empty], true)));
    }

    public function test_product_promotion_and_voucher_lists_stay_below_the_limit(): void
    {
        $ids = range(1, self::LONG_LIST);

        $preview = $this->withFewVariables(fn (): array => app(ProductCatalogService::class)->bulkPreview(['product_ids' => $ids, 'action' => 'change_category']));
        $this->assertSame(self::LONG_LIST, $preview['error_count']);

        $promotion = (object) ['name' => 'Giảm 10%', 'kind' => 'percent', 'value' => 10, 'starts_at' => null, 'ends_at' => null, 'max_discount' => null, 'budget_limit' => null, 'usage_limit' => null];
        $refusal = $this->withFewVariables(function () use ($promotion, $ids): ?string {
            try {
                app(PromotionService::class)->validateForActivation($promotion, ['product_ids' => $ids]);
            } catch (HttpException $exception) {
                return $exception->getMessage();
            }

            return null;
        });
        $this->assertSame('Có sản phẩm áp dụng không tồn tại.', $refusal);

        $creator = User::factory()->create(['role' => 'owner'])->id;
        $vouchers = array_map(fn (int $n): array => ['code' => 'LON'.$n, 'name' => 'Voucher '.$n, 'type' => 'fixed', 'value' => 10000, 'usage_limit' => 5, 'created_by' => $creator, 'created_at' => now(), 'updated_at' => now()], $ids);
        foreach (array_chunk($vouchers, 100) as $chunk) {
            DB::table('marketing_vouchers')->insert($chunk);
        }
        $summary = $this->withFewVariables(fn (): array => app(VoucherStatsService::class)->summary('2026-12-01', '2026-12-31'));
        $this->assertSame(self::LONG_LIST, $summary['limited_vouchers_count']);
        $this->assertSame(0, $summary['limited_redeemed_count']);
    }
}
