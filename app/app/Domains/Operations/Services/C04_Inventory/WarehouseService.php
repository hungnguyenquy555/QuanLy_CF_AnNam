<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C04.01 — Warehouses / storage areas: code, name, branch (cơ sở), default flag and active status.
 */
final class WarehouseService
{
    /**
     * @return Collection<int, object>
     */
    public function list(): Collection
    {
        $stock = DB::table('stock_lots')
            ->where('quantity_milli', '>', 0)
            ->selectRaw('warehouse_id, count(*) as lots_count, count(distinct ingredient_id) as ingredient_count')
            ->groupBy('warehouse_id')
            ->get()
            ->keyBy('warehouse_id');

        return DB::table('warehouses as w')
            ->leftJoin('branches as b', 'b.id', '=', 'w.branch_id')
            ->select('w.*', 'b.name as branch_name')
            ->orderByDesc('w.active')
            ->orderByDesc('w.is_default')
            ->orderBy('w.name')
            ->get()
            ->map(function (object $warehouse) use ($stock): object {
                $row = $stock->get($warehouse->id);
                $warehouse->lots_count = (int) ($row->lots_count ?? 0);
                $warehouse->ingredient_count = (int) ($row->ingredient_count ?? 0);

                return $warehouse;
            });
    }

    /**
     * @return Collection<int, object>
     */
    public function branches(): Collection
    {
        return DB::table('branches')->where('active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'code']);
    }

    /**
     * @param  array{code?: string|null, name: string, branch_id?: int|string|null, is_default?: bool}  $data
     */
    public function create(array $data): object
    {
        return DB::transaction(function () use ($data): object {
            $code = $this->normalizeCode($data['code'] ?? null);
            $name = trim($data['name']);
            abort_if(DB::table('warehouses')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists(), 422, 'Tên kho đã tồn tại.');
            if ($code !== null) {
                abort_if(DB::table('warehouses')->where('code', $code)->exists(), 422, 'Mã kho đã tồn tại.');
            }
            $branchId = $this->resolveBranch($data['branch_id'] ?? null);
            $isDefault = (bool) ($data['is_default'] ?? false);
            if ($isDefault) {
                DB::table('warehouses')->update(['is_default' => false, 'updated_at' => now()]);
            }

            $id = DB::table('warehouses')->insertGetId([
                'code' => $code,
                'name' => $name,
                'branch_id' => $branchId,
                'is_default' => $isDefault,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created = DB::table('warehouses')->find($id);
            AuditService::record('warehouse.created', 'warehouse', $id, [], null, (array) $created, branchId: $branchId);

            return $created;
        }, 3);
    }

    /**
     * @param  array{code?: string|null, name: string, branch_id?: int|string|null, is_default?: bool}  $data
     */
    public function update(int $id, array $data): object
    {
        return DB::transaction(function () use ($id, $data): object {
            $warehouse = DB::table('warehouses')->where('id', $id)->lockForUpdate()->first();
            abort_unless($warehouse, 404, 'Không tìm thấy kho.');
            $code = $this->normalizeCode($data['code'] ?? null);
            $name = trim($data['name']);
            abort_if(DB::table('warehouses')->where('id', '!=', $id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists(), 422, 'Tên kho đã tồn tại.');
            if ($code !== null) {
                abort_if(DB::table('warehouses')->where('id', '!=', $id)->where('code', $code)->exists(), 422, 'Mã kho đã tồn tại.');
            }
            $isDefault = (bool) ($data['is_default'] ?? false);
            abort_if($isDefault && ! $warehouse->active, 409, 'Kho đang ngừng hoạt động không thể đặt làm kho mặc định.');
            if ($isDefault) {
                DB::table('warehouses')->where('id', '!=', $id)->update(['is_default' => false, 'updated_at' => now()]);
            }
            $changes = [
                'code' => $code,
                'name' => $name,
                'branch_id' => $this->resolveBranch($data['branch_id'] ?? null),
                'is_default' => $isDefault,
            ];
            DB::table('warehouses')->where('id', $id)->update($changes + ['updated_at' => now()]);
            AuditService::record('warehouse.updated', 'warehouse', $id, AuditService::diff($warehouse, $changes), (array) $warehouse, $changes, branchId: $changes['branch_id']);

            return DB::table('warehouses')->find($id);
        }, 3);
    }

    /**
     * Activate or deactivate a warehouse. A warehouse that still holds stock or is the default cannot be deactivated.
     */
    public function setActive(int $id, bool $active, ?string $reason = null): object
    {
        return DB::transaction(function () use ($id, $active, $reason): object {
            $warehouse = DB::table('warehouses')->where('id', $id)->lockForUpdate()->first();
            abort_unless($warehouse, 404, 'Không tìm thấy kho.');
            if (! $active) {
                abort_if((bool) $warehouse->is_default, 409, 'Không thể ngừng kho mặc định. Hãy chọn kho mặc định khác trước.');
                $remaining = (int) DB::table('stock_lots')->where('warehouse_id', $id)->where('quantity_milli', '>', 0)->sum('quantity_milli');
                abort_if($remaining > 0, 409, 'Kho còn tồn hàng. Hãy chuyển hoặc xử lý hết tồn trước khi ngừng hoạt động.');
                abort_if(
                    DB::table('stock_documents')->where('status', 'draft')
                        ->where(fn ($query) => $query->where('warehouse_id', $id)->orWhere('target_warehouse_id', $id))->exists(),
                    409,
                    'Kho còn phiếu nháp chưa ghi sổ.'
                );
            }
            DB::table('warehouses')->where('id', $id)->update(['active' => $active, 'updated_at' => now()]);
            AuditService::record(
                $active ? 'warehouse.activated' : 'warehouse.deactivated',
                'warehouse',
                $id,
                [],
                ['active' => (bool) $warehouse->active],
                ['active' => $active],
                $reason,
                $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null
            );

            return DB::table('warehouses')->find($id);
        }, 3);
    }

    private function normalizeCode(?string $code): ?string
    {
        $clean = strtoupper(trim((string) $code));

        return $clean === '' ? null : $clean;
    }

    private function resolveBranch(int|string|null $branchId): int
    {
        if ($branchId === null || $branchId === '') {
            return RbacService::defaultBranchId();
        }
        abort_unless(DB::table('branches')->where('id', (int) $branchId)->exists(), 422, 'Cơ sở không tồn tại.');
        RbacService::requireBranchAccess((int) $branchId);

        return (int) $branchId;
    }
}
