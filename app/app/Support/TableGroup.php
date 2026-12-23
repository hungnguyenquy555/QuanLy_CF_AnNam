<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tables pushed together for one party. The host table owns the open session; joined tables point at it
 * through cafe_tables.joined_session_id, so a QR order from any of them lands on the same bill.
 */
class TableGroup
{
    /**
     * A table as people say it: "Bàn 5" for one named "5", but a full name such as "Vỉa hè 101" or "Bàn 201" as it is.
     */
    public static function label(string $name): string
    {
        return str_contains($name, ' ') ? $name : 'Bàn '.$name;
    }

    /**
     * The open session a table orders into: its own, or the one it is joined to.
     */
    public static function openSessionFor(int $tableId, bool $lock = false): ?object
    {
        $own = DB::table('table_sessions')->where('cafe_table_id', $tableId)->whereNull('closed_at');
        $own = $lock ? $own->lockForUpdate()->first() : $own->first();
        if ($own) {
            return $own;
        }
        $joinedSessionId = DB::table('cafe_tables')->where('id', $tableId)->value('joined_session_id');
        if (! $joinedSessionId) {
            return null;
        }
        $joined = DB::table('table_sessions')->where('id', $joinedSessionId)->whereNull('closed_at');

        return $lock ? $joined->lockForUpdate()->first() : $joined->first();
    }

    /**
     * The table that holds the bill for this table: the host when joined, otherwise the table itself.
     */
    public static function hostTableId(int $tableId): int
    {
        return (int) (self::openSessionFor($tableId)?->cafe_table_id ?? $tableId);
    }

    /**
     * Tables currently joined to a session, by name.
     *
     * @return Collection<int, object>
     */
    public static function joinedTo(int $sessionId): Collection
    {
        return DB::table('cafe_tables')->where('joined_session_id', $sessionId)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'qr_token']);
    }

    /**
     * Whether a table is part of another table's open session.
     */
    public static function isJoined(int $tableId): bool
    {
        $sessionId = DB::table('cafe_tables')->where('id', $tableId)->value('joined_session_id');

        return $sessionId !== null && DB::table('table_sessions')->where('id', $sessionId)->whereNull('closed_at')->exists();
    }

    /**
     * Free every table joined to a session that is closing or being merged away.
     */
    public static function release(int $sessionId): void
    {
        DB::table('cafe_tables')->where('joined_session_id', $sessionId)->update(['joined_session_id' => null, 'updated_at' => now()]);
    }

    /**
     * Point the tables joined to one session at another (used when two serving tables are merged).
     */
    public static function moveJoined(int $fromSessionId, int $toSessionId): void
    {
        DB::table('cafe_tables')->where('joined_session_id', $fromSessionId)->update(['joined_session_id' => $toSessionId, 'updated_at' => now()]);
    }

    /**
     * Short label for a party, e.g. "Bàn 4 + Bàn 5", keyed by open session id.
     *
     * @param  iterable<int, int>  $sessionIds
     * @return array<int, string>
     */
    public static function labels(iterable $sessionIds): array
    {
        $ids = collect($sessionIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $hosts = DB::table('table_sessions as s')->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')->whereIn('s.id', $ids)->pluck('t.name', 's.id');
        $joined = DB::table('cafe_tables')->whereIn('joined_session_id', $ids)->whereNull('deleted_at')->orderBy('name')->get(['joined_session_id', 'name'])->groupBy('joined_session_id');

        return $hosts->map(fn ($name, $sessionId) => collect([$name])->merge(($joined[$sessionId] ?? collect())->pluck('name'))->implode(' + '))->all();
    }
}
