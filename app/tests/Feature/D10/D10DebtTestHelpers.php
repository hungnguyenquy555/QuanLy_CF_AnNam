<?php

namespace Tests\Feature\D10;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait D10DebtTestHelpers
{
    private function defaultBranchId(): int
    {
        $existing = DB::table('branches')->where('is_default', true)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Chính',
            'code' => 'MAIN',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'branch_id' => $this->defaultBranchId(),
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createDebt(User $actor, array $overrides = []): TestResponse
    {
        return $this->actingAs($actor)->postJson('/mgmt/d10/debts', $overrides + [
            'kind' => 'receivable',
            'party_name' => 'Công ty ABC',
            'amount' => 1_000_000,
            'note' => 'HĐ 0001 - khách mua chịu',
            'request_key' => (string) Str::uuid(),
        ]);
    }

    private function payDebt(User $actor, int $debtId, int $amount, ?string $key = null, string $method = 'transfer'): TestResponse
    {
        return $this->actingAs($actor)->postJson('/mgmt/d10/debts/'.$debtId.'/payments', [
            'amount' => $amount,
            'method' => $method,
            'request_key' => $key ?? (string) Str::uuid(),
        ]);
    }

    private function supplier(string $code = 'NCC01', string $name = 'Cà Phê Cao Nguyên'): int
    {
        return (int) DB::table('suppliers')->insertGetId([
            'code' => $code,
            'name' => $name,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Phiếu nhập kho đã post của NCC (hình thành công nợ phải trả theo C06.12).
     */
    private function postedReceipt(int $supplierId, int $totalCost, User $actor, ?string $poDueOn = null, string $kind = 'receipt'): int
    {
        $ingredientId = (int) (DB::table('ingredients')->value('id') ?? DB::table('ingredients')->insertGetId([
            'name' => 'Cà phê hạt',
            'unit' => 'kg',
            'stock_milli' => 0,
            'reserved_milli' => 0,
            'low_stock_milli' => 0,
            'avg_cost' => '0',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        $poId = null;
        if ($poDueOn !== null) {
            $poId = (int) DB::table('purchase_orders')->insertGetId([
                'supplier_id' => $supplierId,
                'user_id' => $actor->id,
                'status' => 'received',
                'request_key' => (string) Str::uuid(),
                'due_on' => $poDueOn,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $docId = (int) DB::table('stock_documents')->insertGetId([
            'kind' => $kind,
            'status' => 'posted',
            'warehouse_id' => (int) DB::table('warehouses')->value('id'),
            'purchase_order_id' => $poId,
            'supplier_id' => $supplierId,
            'user_id' => $actor->id,
            'request_key' => (string) Str::uuid(),
            'reason' => 'Nhập hàng NCC',
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('stock_document_lines')->insert([
            'stock_document_id' => $docId,
            'ingredient_id' => $ingredientId,
            'quantity_milli' => 1000,
            'total_cost' => $totalCost,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $docId;
    }
}
