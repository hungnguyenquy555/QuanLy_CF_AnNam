<?php

namespace Tests\Feature\D11;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait D11AssetTestHelpers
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
     * Quản lý được Chủ quán cấp quyền `assets.manage` qua F02 (role_permissions) — không mở rộng quyền mặc định.
     */
    private function grantAssetsToManagers(): void
    {
        DB::table('role_permissions')->insert([
            'role' => 'manager',
            'permission' => 'assets.manage',
            'allowed' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createAsset(User $actor, array $overrides = []): TestResponse
    {
        return $this->actingAs($actor)->postJson('/mgmt/d11/assets', $overrides + [
            'name' => 'Máy pha La Marzocco Linea',
            'category' => 'espresso_machine',
            'acquired_on' => now()->subMonths(2)->toDateString(),
            'quantity' => 1,
            'cost' => 60_000_000,
            'residual_value' => 0,
            'status' => 'in_use',
            'payment' => 'none',
            'note' => 'Quầy bar chính',
            'request_key' => (string) Str::uuid(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function scheduleMaintenance(User $actor, int $assetId, array $overrides = []): TestResponse
    {
        return $this->actingAs($actor)->postJson('/mgmt/d11/assets/'.$assetId.'/maintenances', $overrides + [
            'kind' => 'maintenance',
            'scheduled_on' => now()->addDays(3)->toDateString(),
            'note' => 'Vệ sinh group head, thay gioăng',
            'request_key' => (string) Str::uuid(),
        ]);
    }
}
