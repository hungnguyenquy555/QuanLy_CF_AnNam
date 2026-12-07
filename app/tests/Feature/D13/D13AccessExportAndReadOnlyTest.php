<?php

namespace Tests\Feature\D13;

use App\Domains\Management\Services\D13_Report\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class D13AccessExportAndReadOnlyTest extends TestCase
{
    use D13ReportTestHelpers;
    use RefreshDatabase;

    public function test_unauthorized_roles_receive_403_across_all_d13_endpoints(): void
    {
        $branchId = $this->defaultBranchId();

        foreach (['cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $user = $this->makeStaffUser($role, $branchId);
            $this->actingAs($user, 'web')->get('/mgmt/d13')->assertForbidden();
            $this->actingAs($user, 'web')->getJson('/mgmt/d13/sections/sales')->assertForbidden();
            $this->actingAs($user, 'web')->getJson('/mgmt/d13/compare')->assertForbidden();
            $this->actingAs($user, 'web')->get('/mgmt/d13/export?format=csv')->assertForbidden();
            $this->actingAs($user, 'web')->get('/mgmt/d13/print')->assertForbidden();
        }
    }

    public function test_manager_cannot_access_sensitive_financial_sections_or_include_cost_and_cannot_see_cost_in_exports(): void
    {
        $branchId = $this->defaultBranchId();
        $manager = $this->makeStaffUser('manager', $branchId);
        $catId = $this->createCategory('Cà phê');
        $prodId = $this->createProduct('Cà phê đen', 35000, $catId, 'Cà phê');
        $this->createIngredient('CF-D13', 'Cà phê rang', 'g', 5000, 1000, '300.0000');

        $this->createCompletedOrder([
            ['product_id' => $prodId, 'name' => 'Cà phê đen', 'unit_price' => 35000, 'quantity' => 2, 'cogs_amount' => 12000],
        ], [
            'branch_id' => $branchId,
            'completed_at' => '2026-10-10 10:00:00',
        ]);

        // Mọi section tài chính nhạy cảm phải trả 403 cho manager
        foreach (ReportService::SENSITIVE_SECTIONS as $sensitive) {
            $this->actingAs($manager, 'web')
                ->getJson('/mgmt/d13/sections/'.$sensitive.'?from=2026-10-01&to=2026-10-31')
                ->assertForbidden();
        }

        // Truyền include_cost=1 vào index, export hoặc print đều bị chặn 403
        $this->actingAs($manager, 'web')->get('/mgmt/d13?include_cost=1')->assertForbidden();
        $this->actingAs($manager, 'web')->get('/mgmt/d13/export?section=inventory&format=csv&include_cost=1')->assertForbidden();
        $this->actingAs($manager, 'web')->get('/mgmt/d13/export?section=inventory&format=xlsx&include_cost=1')->assertForbidden();
        $this->actingAs($manager, 'web')->get('/mgmt/d13/print?section=inventory&include_cost=1')->assertForbidden();

        // Overview & Inventory của manager được phép (200), nhưng TUYỆT ĐỐI không lộ trường tài chính/giá vốn
        $ov = $this->actingAs($manager, 'web')->getJson('/mgmt/d13?from=2026-10-01&to=2026-10-31');
        $ov->assertOk();
        $ovData = $ov->json('data');
        $this->assertFalse($ovData['can_view_cost']);
        $this->assertArrayNotHasKey('finance', $ovData);
        $this->assertArrayNotHasKey('payroll', $ovData['hr_customer']);

        $inv = $this->actingAs($manager, 'web')->getJson('/mgmt/d13/sections/inventory');
        $inv->assertOk();
        $invData = $inv->json('data.data');
        $this->assertArrayNotHasKey('total_value', $invData);
        $this->assertArrayNotHasKey('stock_value', $invData['rows'][0]);
        $this->assertArrayNotHasKey('avg_cost', $invData['rows'][0]);

        // Xuất CSV & XLSX của manager không được chứa cột Giá vốn / Giá trị tồn
        $csvRes = $this->actingAs($manager, 'web')->get('/mgmt/d13/export?section=inventory&format=csv');
        $csvRes->assertOk();
        $csvBody = $csvRes->getContent();
        $this->assertStringNotContainsString('Giá trị tồn', $csvBody);
        $this->assertStringNotContainsString('Giá vốn', $csvBody);

        $xlsxRes = $this->actingAs($manager, 'web')->get('/mgmt/d13/export?section=inventory&format=xlsx');
        $xlsxRes->assertOk();
        $rows = $this->readXlsxSheetRows($xlsxRes->getContent());
        $headerRow = $rows[5] ?? [];
        $this->assertNotContains('Giá trị tồn (VND)', $headerRow);
        $this->assertNotContains('Giá vốn BQ', $headerRow);
    }

    public function test_export_csv_and_xlsx_respect_filters_prevent_formula_injection_and_include_cost_for_owner(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId);
        $catId = $this->createCategory('Đặc biệt');
        // Tên món cố tình bắt đầu bằng '=' để kiểm thử chống CSV/Excel formula injection
        $prodFormula = $this->createProduct('=1+1 Trà đặc biệt', 45000, $catId, 'Đặc biệt');
        $prodOtherChannel = $this->createProduct('Món giao hàng', 60000, $catId, 'Đặc biệt');

        $this->createCompletedOrder([
            ['product_id' => $prodFormula, 'name' => '=1+1 Trà đặc biệt', 'unit_price' => 45000, 'quantity' => 2, 'cogs_amount' => 20000],
        ], [
            'channel' => 'dine_in',
            'branch_id' => $branchId,
            'completed_at' => '2026-10-10 10:00:00',
        ]);

        // Đơn kênh delivery -> phải bị loại khi lọc channel=dine_in
        $this->createCompletedOrder([
            ['product_id' => $prodOtherChannel, 'name' => 'Món giao hàng', 'unit_price' => 60000, 'quantity' => 1, 'cogs_amount' => 25000],
        ], [
            'channel' => 'delivery',
            'branch_id' => $branchId,
            'completed_at' => '2026-10-10 11:00:00',
        ]);

        // Xuất CSV lợi nhuận SP lọc channel=dine_in
        $csvRes = $this->actingAs($owner, 'web')
            ->get('/mgmt/d13/export?section=product_profit&from=2026-10-01&to=2026-10-31&channel=dine_in&format=csv');
        $csvRes->assertOk();
        $csv = $csvRes->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=1+1 Trà đặc biệt", $csv);
        $this->assertStringNotContainsString('Món giao hàng', $csv);
        $this->assertStringContainsString('90000', $csv); // Net revenue
        $this->assertStringContainsString('20000', $csv); // Actual COGS
        $this->assertStringContainsString('70000', $csv); // Gross profit

        // Xuất XLSX lợi nhuận SP lọc channel=dine_in
        $xlsxRes = $this->actingAs($owner, 'web')
            ->get('/mgmt/d13/export?section=product_profit&from=2026-10-01&to=2026-10-31&channel=dine_in&format=xlsx');
        $xlsxRes->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsxRes->headers->get('Content-Type')
        );
        $rows = $this->readXlsxSheetRows($xlsxRes->getContent());
        $flatText = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString("'=1+1 Trà đặc biệt", $flatText);
        $this->assertStringNotContainsString('Món giao hàng', $flatText);
        $this->assertContains('70000', $rows[6] ?? []);
    }

    public function test_print_view_and_strict_read_only_guarantee(): void
    {
        $branchId = $this->defaultBranchId();
        $owner = $this->makeStaffUser('owner', $branchId);
        $catId = $this->createCategory('Cà phê');
        $prodId = $this->createProduct('Bạc xỉu', 35000, $catId, 'Cà phê');
        $this->createCompletedOrder([
            ['product_id' => $prodId, 'name' => 'Bạc xỉu', 'unit_price' => 35000, 'quantity' => 1],
        ], [
            'branch_id' => $branchId,
            'completed_at' => '2026-10-10 09:00:00',
        ]);

        // Kiểm tra không có route ghi (POST/PUT/PATCH/DELETE) nào thuộc d13.*
        foreach (Route::getRoutes() as $route) {
            $name = (string) ($route->getName() ?? '');
            if (str_starts_with($name, 'd13.')) {
                $methods = array_diff($route->methods(), ['GET', 'HEAD']);
                $this->assertSame([], $methods, 'Route '.$name.' chỉ được phép dùng GET.');
            }
        }

        $auditBefore = DB::table('audit_logs')->count();
        $branchesBefore = DB::table('branches')->count();
        $ordersBefore = DB::table('orders')->count();
        $settingsBefore = DB::table('settings')->count();

        // Thực hiện tất cả thao tác: xem, chuyển section, so sánh, in, xuất CSV/XLSX
        $this->actingAs($owner, 'web')->get('/mgmt/d13?from=2026-10-01&to=2026-10-31')->assertOk();
        $this->actingAs($owner, 'web')->get('/mgmt/d13/sections/sales?from=2026-10-01&to=2026-10-31')->assertOk();
        $this->actingAs($owner, 'web')->get('/mgmt/d13/compare?from=2026-10-01&to=2026-10-31&compare_from=2026-09-01&compare_to=2026-09-30')->assertOk();

        $printRes = $this->actingAs($owner, 'web')->get('/mgmt/d13/print?section=overview&from=2026-10-01&to=2026-10-31');
        $printRes->assertOk();
        $cacheControl = (string) $printRes->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $printRes->assertSee('2026-10-01');
        $printRes->assertSee('2026-10-31');
        $printRes->assertSee('@media print', false);

        $this->actingAs($owner, 'web')->get('/mgmt/d13/export?section=overview&format=csv&from=2026-10-01&to=2026-10-31')->assertOk();
        $this->actingAs($owner, 'web')->get('/mgmt/d13/export?section=overview&format=xlsx&from=2026-10-01&to=2026-10-31')->assertOk();

        // Đảm bảo D13 chỉ đọc tuyệt đối: không ghi audit_logs, branches, orders, settings
        $this->assertSame($auditBefore, DB::table('audit_logs')->count());
        $this->assertSame($branchesBefore, DB::table('branches')->count());
        $this->assertSame($ordersBefore, DB::table('orders')->count());
        $this->assertSame($settingsBefore, DB::table('settings')->count());
    }
}
