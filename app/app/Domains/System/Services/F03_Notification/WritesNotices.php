<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Domains\Shared\MoneyService;
use App\Support\OrderLedger;
use App\Support\TableGroup;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Wording and links the notice writers share. Links leave out the web address, because staff open the web both on this
 * computer and over the shop's Wi-Fi.
 */
trait WritesNotices
{
    /**
     * Columns of an order that say where it belongs; withPlace() joins the tables they come from.
     */
    private const PLACE = ['o.id as order_id', 'o.channel', 'o.pickup_number', 'o.branch_id', 't.name as table_name'];

    /**
     * Something that changed within the last hours is among the newest rows of its table; reading a year of them every
     * few seconds would be slow.
     */
    private const NEWEST_ROWS = 5000;

    /**
     * Leave out all but the newest rows.
     */
    private function newest(Builder $query, string $table, string $alias): Builder
    {
        return $query->where($alias.'.id', '>', (int) DB::table($table)->max('id') - self::NEWEST_ROWS);
    }

    /**
     * @param  Builder  $query  a query that already has the orders as "o"
     */
    private function withPlace(Builder $query): Builder
    {
        return $query->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id');
    }

    private function place(object $row): string
    {
        $order = (object) ['id' => $row->order_id, 'channel' => $row->channel, 'pickup_number' => $row->pickup_number];

        return OrderLedger::label($order, $row->table_name !== null ? TableGroup::label($row->table_name) : null);
    }

    private function to(string $route, mixed $parameters = []): string
    {
        return route($route, $parameters, absolute: false);
    }

    /**
     * Same choice as StaffMenu::orderRoute(), without a database call for each person.
     */
    private function orderPage(NotificationRecipient $person, int $orderId): ?string
    {
        return match (true) {
            $person->opens('orders') => $this->to('staff.orders.show', $orderId),
            $person->can('orders.view') => $this->to('b04.show', $orderId),
            default => null,
        };
    }

    private function vnd(int $amount): string
    {
        return MoneyService::formatVnd($amount);
    }

    /**
     * The first few lines and how many more there are.
     *
     * @param  array<int, string>  $lines
     */
    private function listed(array $lines, int $shown = 5): string
    {
        $rest = count($lines) - $shown;

        return implode(', ', array_slice($lines, 0, $shown)).($rest > 0 ? ' và '.$rest.' mục khác' : '');
    }
}
