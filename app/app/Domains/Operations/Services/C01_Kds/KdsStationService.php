<?php

namespace App\Domains\Operations\Services\C01_Kds;

use App\Domains\Shared\AuditService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C01.09: bar stations that lines are routed to (by the line's own station code, else the product's).
 * Stations are never deleted; a manager turns one off instead so old tickets keep their label.
 */
class KdsStationService
{
    /**
     * @return Collection<int, object>
     */
    public function all(): Collection
    {
        return DB::table('kitchen_stations')->orderByDesc('active')->orderBy('name')->get();
    }

    /**
     * Create a station or update the one with the same code.
     *
     * @param  array{code: string, name: string, sla_minutes: int, active?: bool}  $data
     */
    public function save(array $data): object
    {
        return DB::transaction(function () use ($data): object {
            $code = mb_strtolower(trim($data['code']));
            $values = [
                'name' => trim($data['name']),
                'sla_minutes' => (int) $data['sla_minutes'],
                'active' => (bool) ($data['active'] ?? true),
                'updated_at' => now(),
            ];
            $before = DB::table('kitchen_stations')->where('code', $code)->lockForUpdate()->first();
            if ($before) {
                DB::table('kitchen_stations')->where('id', $before->id)->update($values);
                $id = (int) $before->id;
            } else {
                $id = (int) DB::table('kitchen_stations')->insertGetId(['code' => $code, 'created_at' => now()] + $values);
            }
            AuditService::record(
                $before ? 'kds.station.updated' : 'kds.station.created',
                'kitchen_station',
                $id,
                ['code' => $code],
                $before ? ['name' => $before->name, 'sla_minutes' => (int) $before->sla_minutes, 'active' => (bool) $before->active] : null,
                ['name' => $values['name'], 'sla_minutes' => $values['sla_minutes'], 'active' => $values['active']]
            );

            return DB::table('kitchen_stations')->find($id);
        }, 3);
    }
}
