<?php

namespace Tests\Feature\C04;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Shared fixtures for C04 feature tests (real DB rows, no fake business data in production code).
 */
trait InteractsWithC04Stock
{
    protected function c04User(string $role = 'owner'): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    protected function mainWarehouseId(): int
    {
        return (int) DB::table('warehouses')->orderBy('id')->value('id');
    }

    protected function secondWarehouseId(): int
    {
        return (int) DB::table('warehouses')->insertGetId([
            'name' => 'Kho quầy bar',
            'code' => 'BAR',
            'active' => true,
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function ingredient(string $name, string $unit = 'g', array $attributes = []): int
    {
        return (int) DB::table('ingredients')->insertGetId($attributes + [
            'name' => $name,
            'unit' => $unit,
            'stock_milli' => 0,
            'reserved_milli' => 0,
            'low_stock_milli' => 0,
            'avg_cost' => '0',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $extra
     */
    protected function receive(int $ingredientId, string $quantity, int $totalCost, ?int $warehouseId = null, array $line = [], array $extra = []): TestResponse
    {
        return $this->postJson('/ops/c04/documents', $extra + [
            'kind' => 'receipt',
            'warehouse_id' => $warehouseId ?? $this->mainWarehouseId(),
            'reason' => 'Nhập hàng NCC',
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [$line + ['ingredient_id' => $ingredientId, 'quantity' => $quantity, 'total_cost' => $totalCost]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function outbound(string $kind, int $ingredientId, string $quantity, array $extra = []): TestResponse
    {
        return $this->postJson('/ops/c04/documents', $extra + [
            'kind' => $kind,
            'warehouse_id' => $this->mainWarehouseId(),
            'reason' => 'Xuất kiểm thử',
            'request_key' => (string) Str::uuid(),
            'post_now' => true,
            'lines' => [['ingredient_id' => $ingredientId, 'quantity' => $quantity]],
        ]);
    }

    protected function stockOf(int $ingredientId): int
    {
        return (int) DB::table('ingredients')->where('id', $ingredientId)->value('stock_milli');
    }
}
