<?php

namespace App\Domains\Pos\Services\B02_TableArea;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Area and floor structure management (SRS B02.01..B02.04).
 */
final class AreaFloorService
{
    /**
     * List areas for a branch ordered by floor, sort_order, and name.
     *
     * @return Collection<int, object>
     */
    public function listAreas(int $branchId, bool $includeInactive = true): Collection
    {
        return DB::table('areas')
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->when(! $includeInactive, fn ($q) => $q->where('active', true))
            ->orderByRaw('floor is null')
            ->orderBy('floor')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * B02.01 — Create an area with unique name and unique code within the branch.
     *
     * @param  array<string, mixed>  $data
     */
    public function createArea(array $data, int $branchId): object
    {
        $name = trim((string) $data['name']);
        $floor = isset($data['floor']) && trim((string) $data['floor']) !== '' ? trim((string) $data['floor']) : null;
        $code = $this->resolveAreaCode($data['code'] ?? null, $name, $branchId);

        abort_if(
            DB::table('areas')->where('name', $name)->exists(),
            422,
            'Tên khu vực đã tồn tại.'
        );

        return DB::transaction(function () use ($name, $code, $floor, $data, $branchId): object {
            $sortOrder = isset($data['sort_order'])
                ? (int) $data['sort_order']
                : ((int) DB::table('areas')->max('sort_order') + 1);

            $id = DB::table('areas')->insertGetId([
                'branch_id' => $branchId,
                'code' => $code,
                'floor' => $floor,
                'name' => $name,
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'sort_order' => $sortOrder,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $area = DB::table('areas')->find($id);
            AuditService::record(
                'b02.area.created',
                'area',
                $id,
                ['code' => $code, 'name' => $name, 'floor' => $floor],
                null,
                (array) $area,
                branchId: $branchId
            );

            return $area;
        }, 3);
    }

    /**
     * B02.02 — Update an area and synchronize cached area names on tables while preserving history.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateArea(int $id, array $data, int $branchId): object
    {
        return DB::transaction(function () use ($id, $data, $branchId): object {
            $area = DB::table('areas')->where('id', $id)->lockForUpdate()->first();
            abort_unless($area, 404, 'Không tìm thấy khu vực.');
            $resolvedBranch = (int) ($area->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            $name = trim((string) $data['name']);
            $floor = array_key_exists('floor', $data)
                ? (trim((string) $data['floor']) !== '' ? trim((string) $data['floor']) : null)
                : $area->floor;
            $code = array_key_exists('code', $data) && trim((string) $data['code']) !== ''
                ? $this->resolveAreaCode($data['code'], $name, $resolvedBranch, $id)
                : ($area->code ?: $this->resolveAreaCode(null, $name, $resolvedBranch, $id));

            abort_if(
                DB::table('areas')->where('name', $name)->where('id', '!=', $id)->exists(),
                422,
                'Tên khu vực đã tồn tại.'
            );

            $updates = [
                'branch_id' => $resolvedBranch,
                'code' => $code,
                'floor' => $floor,
                'name' => $name,
                'description' => array_key_exists('description', $data)
                    ? (trim((string) $data['description']) ?: null)
                    : $area->description,
                'sort_order' => array_key_exists('sort_order', $data) ? (int) $data['sort_order'] : (int) $area->sort_order,
                'updated_at' => now(),
            ];

            DB::table('areas')->where('id', $id)->update($updates);
            DB::table('cafe_tables')->where('area_id', $id)->update([
                'area' => $name,
                'updated_at' => now(),
            ]);

            $after = DB::table('areas')->find($id);
            AuditService::record(
                'b02.area.updated',
                'area',
                $id,
                ['changes' => AuditService::diff($area, (array) $after)],
                (array) $area,
                (array) $after,
                branchId: $resolvedBranch
            );

            return $after;
        }, 3);
    }

    /**
     * B02.03 — Deactivate or reactivate an area after ensuring no open sessions remain in that area.
     */
    public function toggleAreaActive(int $id, int $branchId): object
    {
        return DB::transaction(function () use ($id, $branchId): object {
            $area = DB::table('areas')->where('id', $id)->lockForUpdate()->first();
            abort_unless($area, 404, 'Không tìm thấy khu vực.');
            $resolvedBranch = (int) ($area->branch_id ?? $branchId);
            RbacService::requireBranchAccess($resolvedBranch);

            $nextActive = ! (bool) $area->active;
            if (! $nextActive) {
                $openInArea = DB::table('cafe_tables as t')
                    ->where('t.area_id', $id)
                    ->whereNull('t.deleted_at')
                    ->where(function ($query): void {
                        $query->whereExists(function ($sub): void {
                            $sub->from('table_sessions as s')
                                ->whereColumn('s.cafe_table_id', 't.id')
                                ->whereNull('s.closed_at');
                        })->orWhereExists(function ($sub): void {
                            $sub->from('table_sessions as js')
                                ->whereColumn('js.id', 't.joined_session_id')
                                ->whereNull('js.closed_at');
                        });
                    })
                    ->exists();

                abort_if($openInArea, 409, 'Khu vực vẫn còn bàn đang phục vụ hoặc đang ghép phiên. Hãy xử lý hết phiên đang mở trước khi ngừng sử dụng.');
            }

            DB::table('areas')->where('id', $id)->update([
                'active' => $nextActive,
                'updated_at' => now(),
            ]);

            $after = DB::table('areas')->find($id);
            AuditService::record(
                $nextActive ? 'b02.area.activated' : 'b02.area.deactivated',
                'area',
                $id,
                ['active' => $nextActive],
                (array) $area,
                (array) $after,
                branchId: $resolvedBranch
            );

            return $after;
        }, 3);
    }

    /**
     * B02.04 — Manage floors, assign areas to floors, and update display order atomically.
     *
     * @param  array<int, array{area_id: int, floor?: string|null, sort_order: int}>  $assignments
     */
    public function updateFloorLayout(array $assignments, int $branchId): void
    {
        DB::transaction(function () use ($assignments, $branchId): void {
            $areaIds = array_map(fn (array $row): int => (int) $row['area_id'], $assignments);
            $areas = DB::table('areas')
                ->whereIn('id', $areaIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            abort_unless($areas->count() === count(array_unique($areaIds)), 404, 'Có khu vực không tồn tại.');

            foreach ($assignments as $row) {
                $area = $areas->get((int) $row['area_id']);
                $resolvedBranch = (int) ($area->branch_id ?? $branchId);
                RbacService::requireBranchAccess($resolvedBranch);

                $floor = isset($row['floor']) && trim((string) $row['floor']) !== ''
                    ? trim((string) $row['floor'])
                    : null;

                DB::table('areas')->where('id', $area->id)->update([
                    'floor' => $floor,
                    'sort_order' => max(0, (int) $row['sort_order']),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                'b02.floors.updated',
                'branch',
                $branchId,
                ['assignments' => $assignments],
                branchId: $branchId
            );
        }, 3);
    }

    private function resolveAreaCode(?string $rawCode, string $name, int $branchId, ?int $ignoreId = null): string
    {
        $trimmed = trim((string) $rawCode);
        if ($trimmed !== '') {
            $normalized = mb_substr(Str::upper($trimmed), 0, 30);
            $duplicate = DB::table('areas')
                ->where('code', $normalized)
                ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists();
            abort_if($duplicate, 422, 'Mã khu vực đã tồn tại trong cơ sở.');

            return $normalized;
        }

        $base = Str::upper(Str::slug($name, ''));
        $prefix = 'KV-'.($base !== '' ? substr($base, 0, 8) : 'AREA');
        $candidate = $prefix;
        $seq = 1;

        while (DB::table('areas')
            ->where('code', $candidate)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $seq++;
            $candidate = substr($prefix, 0, 24).'-'.$seq;
        }

        return $candidate;
    }
}
