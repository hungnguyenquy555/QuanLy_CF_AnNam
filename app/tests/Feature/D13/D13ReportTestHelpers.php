<?php

namespace Tests\Feature\D13;

use App\Domains\Management\Services\D13_Report\ReportScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait D13ReportTestHelpers
{
    protected function defaultBranchId(): int
    {
        $id = DB::table('branches')->where('is_default', true)->value('id')
            ?? DB::table('branches')->orderBy('id')->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Cơ sở chính',
            'code' => 'MAIN',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function makeStaffUser(string $role, ?int $branchId = null, ?string $name = null): User
    {
        $unique = Str::lower(Str::random(8));
        $id = DB::table('users')->insertGetId([
            'name' => $name ?? ('User '.ucfirst($role).' '.$unique),
            'email' => $role.'-'.$unique.'@annam.test',
            'password' => Hash::make('Secret@123'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    protected function createCategory(string $name, ?string $code = null): int
    {
        $existing = DB::table('categories')->where('name', $name)->value('id');
        if ($existing) {
            return (int) $existing;
        }

        $row = [
            'name' => $name,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (ReportScope::hasColumn('categories', 'code')) {
            $row['code'] = $code ?? Str::upper(Str::slug($name, '_'));
        }
        if (ReportScope::hasColumn('categories', 'active')) {
            $row['active'] = true;
        }

        return (int) DB::table('categories')->insertGetId($row);
    }

    protected function createProduct(string $name, int $price, int $categoryId, string $categoryName): int
    {
        $row = [
            'name' => $name,
            'category_id' => $categoryId,
            'category' => $categoryName,
            'price' => $price,
            'available' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (ReportScope::hasColumn('products', 'sku')) {
            $row['sku'] = 'SKU-'.Str::upper(Str::random(6));
        }

        return (int) DB::table('products')->insertGetId($row);
    }

    protected function createIngredient(string $code, string $name, string $unit, int $stockMilli, int $reservedMilli, string $avgCost, int $lowStockMilli = 0): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'code' => $code,
            'name' => $name,
            'unit' => $unit,
            'stock_milli' => $stockMilli,
            'reserved_milli' => $reservedMilli,
            'avg_cost' => $avgCost,
            'low_stock_milli' => $lowStockMilli,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function createWarehouse(string $name = 'Kho chính', bool $isDefault = true): int
    {
        $existingByName = DB::table('warehouses')->where('name', $name)->value('id');
        if ($existingByName) {
            return (int) $existingByName;
        }

        if ($isDefault) {
            $existingDefault = DB::table('warehouses')->where('is_default', true)->value('id');
            if ($existingDefault) {
                return (int) $existingDefault;
            }
        }

        return (int) DB::table('warehouses')->insertGetId([
            'name' => $name,
            'code' => 'WH-'.Str::upper(Str::random(4)),
            'active' => true,
            'is_default' => $isDefault,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<array{product_id: int, name: string, unit_price: int, quantity: int, cogs_amount?: int|null, status?: string}>  $items
     * @param  array<string, mixed>  $overrides
     * @return array{order_id: int, batch_id: int, item_ids: list<int>}
     */
    protected function createCompletedOrder(array $items, array $overrides = []): array
    {
        $completedAt = $overrides['completed_at'] ?? now()->format('Y-m-d 10:00:00');
        $createdAt = $overrides['created_at'] ?? $completedAt;

        $orderRow = [
            'channel' => $overrides['channel'] ?? 'dine_in',
            'status' => $overrides['status'] ?? 'completed',
            'is_demo' => (bool) ($overrides['is_demo'] ?? false),
            'discount_amount' => (int) ($overrides['discount_amount'] ?? 0),
            'table_session_id' => $overrides['table_session_id'] ?? null,
            'completed_at' => ($overrides['status'] ?? 'completed') === 'completed' ? $completedAt : null,
            'created_at' => $createdAt,
            'updated_at' => $completedAt,
        ];
        foreach (['source', 'branch_id', 'waiter_id', 'customer_id', 'voucher_id', 'voucher_discount', 'surcharge_amount', 'tax_amount', 'delivery_fee', 'points_discount'] as $opt) {
            if (array_key_exists($opt, $overrides) && ReportScope::hasColumn('orders', $opt)) {
                $orderRow[$opt] = $overrides[$opt];
            }
        }
        $orderId = (int) DB::table('orders')->insertGetId($orderRow);

        $batchRow = [
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(32),
            'status' => 'confirmed',
            'confirmed_by' => $overrides['confirmed_by'] ?? null,
            'confirmed_at' => $createdAt,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];
        if (ReportScope::hasColumn('order_batches', 'source')) {
            $batchRow['source'] = $overrides['batch_source'] ?? ($overrides['source'] ?? 'pos');
        }
        $batchId = (int) DB::table('order_batches')->insertGetId($batchRow);

        $itemIds = [];
        foreach ($items as $item) {
            $qty = (int) $item['quantity'];
            $unitPrice = (int) $item['unit_price'];
            $itemRow = [
                'order_batch_id' => $batchId,
                'product_id' => (int) $item['product_id'],
                'name_snapshot' => (string) $item['name'],
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'line_total' => $unitPrice * $qty,
                'status' => $item['status'] ?? 'served',
                'served_at' => ($item['status'] ?? 'served') === 'served' ? $completedAt : null,
                'created_at' => $createdAt,
                'updated_at' => $completedAt,
            ];
            if (array_key_exists('cogs_amount', $item) && ReportScope::hasColumn('order_items', 'cogs_amount')) {
                $itemRow['cogs_amount'] = $item['cogs_amount'];
            }
            if (array_key_exists('discount_allocated', $item) && ReportScope::hasColumn('order_items', 'discount_allocated')) {
                $itemRow['discount_allocated'] = $item['discount_allocated'];
            }
            if (array_key_exists('cancel_reason', $item)) {
                $itemRow['cancel_reason'] = $item['cancel_reason'];
                $itemRow['cancelled_by'] = $item['cancelled_by'] ?? null;
                $itemRow['cancelled_at'] = $item['cancelled_at'] ?? $completedAt;
            }
            $itemIds[] = (int) DB::table('order_items')->insertGetId($itemRow);
        }

        return ['order_id' => $orderId, 'batch_id' => $batchId, 'item_ids' => $itemIds];
    }

    protected function addPayment(int $orderId, int $userId, string $method, int $amount, ?string $createdAt = null, ?int $shiftId = null): int
    {
        return (int) DB::table('payments')->insertGetId([
            'order_id' => $orderId,
            'user_id' => $userId,
            'cash_shift_id' => $shiftId,
            'method' => $method,
            'amount' => $amount,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => $createdAt ?? now()->format('Y-m-d 10:05:00'),
            'updated_at' => $createdAt ?? now()->format('Y-m-d 10:05:00'),
        ]);
    }

    protected function addRefund(int $orderId, int $userId, string $method, int $amount, int $revenueAdjustment, ?string $createdAt = null, ?int $itemId = null, string $reason = 'Khách đổi ý'): int
    {
        $row = [
            'order_id' => $orderId,
            'order_item_id' => $itemId,
            'user_id' => $userId,
            'method' => $method,
            'amount' => $amount,
            'revenue_adjustment' => $revenueAdjustment,
            'reason' => $reason,
            'request_key' => (string) Str::uuid(),
            'created_at' => $createdAt ?? now()->format('Y-m-d 11:00:00'),
            'updated_at' => $createdAt ?? now()->format('Y-m-d 11:00:00'),
        ];
        if (ReportScope::hasColumn('refunds', 'status')) {
            $row['status'] = 'succeeded';
        }

        return (int) DB::table('refunds')->insertGetId($row);
    }

    protected function readXlsxSheetRows(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'd13_test_xlsx_');
        file_put_contents($tmp, $binary);
        $zip = new \ZipArchive();
        $zip->open($tmp);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $sx = simplexml_load_string((string) $xml);
        $rows = [];
        foreach ($sx->sheetData->row as $row) {
            $line = [];
            foreach ($row->c as $c) {
                $t = (string) $c['t'];
                if ($t === 'inlineStr') {
                    $line[] = (string) ($c->is->t ?? '');
                } else {
                    $line[] = (string) ($c->v ?? '');
                }
            }
            $rows[] = $line;
        }

        return $rows;
    }
}
