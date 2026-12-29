<?php

namespace App\Support;

use App\Http\Controllers\KitchenController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything printed on a bar ticket, for the browser page and the network printer alike.
 */
class TicketData
{
    /**
     * @return array{batch: object, items: Collection<int, object>}|null null when the batch is not confirmed
     */
    public static function find(int $batchId): ?array
    {
        $batch = DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.id', $batchId)->where('b.status', 'confirmed')
            ->select('b.*', 't.name as table_name', 'o.channel', 'o.pickup_number', 'o.source', 'o.pickup_at')->first();
        if (! $batch) {
            return null;
        }
        $batch->place = OrderLedger::label($batch, $batch->table_name).KitchenController::onlineNote($batch);

        return [
            'batch' => $batch,
            'items' => DB::table('order_items')->where('order_batch_id', $batchId)->where('status', '!=', 'cancelled')->get(),
        ];
    }
}
