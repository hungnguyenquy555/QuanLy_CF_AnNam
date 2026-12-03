<?php

namespace App\Http\Controllers;

use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\Stock;
use App\Support\TableGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class KitchenController extends Controller
{
    /**
     * How long a cancelled item stays visible on the barista screen, in minutes.
     */
    public const CANCELLED_VISIBLE_MINUTES = 15;

    /**
     * Barista screen: confirmed batches still being made, oldest first, plus recently cancelled items.
     */
    public function index(): View
    {
        $this->role(['owner', 'cashier', 'barista']);
        $items = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'confirmed')->where('o.status', 'open')->whereIn('i.status', ['pending', 'preparing', 'ready'])
            ->select('i.*', 'b.order_id', 'b.confirmed_at', 'b.created_at as ordered_at', 'o.channel', 'o.pickup_number', 't.name as table_name', 's.id as session_id')
            ->orderBy('b.confirmed_at')->orderBy('b.id')->orderBy('i.id')->get();
        $firstBatchIds = DB::table('order_batches')->where('status', 'confirmed')->whereIn('order_id', $items->pluck('order_id')->unique())
            ->groupBy('order_id')->selectRaw('order_id, min(id) as first_id')->pluck('first_id', 'order_id');
        $partyLabels = TableGroup::labels($items->pluck('session_id'));
        $tickets = $items->groupBy('order_batch_id')->map(function ($batchItems) use ($firstBatchIds, $partyLabels): object {
            $first = $batchItems->first();

            return (object) [
                'batch_id' => $first->order_batch_id,
                'order_id' => $first->order_id,
                'place' => OrderLedger::label($first, $partyLabels[$first->session_id] ?? $first->table_name),
                'channel' => $first->channel,
                'confirmed_at' => $first->confirmed_at ?? $first->ordered_at,
                'is_add_on' => (int) ($firstBatchIds[$first->order_id] ?? $first->order_batch_id) !== (int) $first->order_batch_id,
                'items' => $batchItems,
            ];
        })->values();
        $cancelled = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')
            ->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('b.status', 'confirmed')->where('i.status', 'cancelled')
            ->where('i.cancelled_at', '>=', now()->subMinutes(self::CANCELLED_VISIBLE_MINUTES))
            ->select('i.*', 'o.channel', 'o.pickup_number', 't.name as table_name')->orderByDesc('i.cancelled_at')->get();
        foreach ($cancelled as $item) {
            $item->place = OrderLedger::label($item, $item->table_name);
        }

        return view('staff.kitchen', [
            'tickets' => $tickets,
            'cancelled' => $cancelled,
            'warnMinutes' => max(1, ShopSettings::int('kds_warn_minutes')),
        ]);
    }

    /**
     * Cheap fingerprint of everything shown on the live staff screens, polled every few seconds.
     */
    public function pulse(): JsonResponse
    {
        $this->role(['owner', 'cashier', 'barista']);
        $batches = DB::table('order_batches')->selectRaw('max(id) as max_id, max(confirmed_at) as confirmed, max(updated_at) as updated, sum(case when status = ? then 1 else 0 end) as pending', ['pending'])->first();
        $items = DB::table('order_items')->selectRaw('max(updated_at) as updated, max(cancelled_at) as cancelled')->first();
        $requests = DB::table('service_requests')->selectRaw('max(id) as max_id, max(updated_at) as updated, sum(case when status = ? then 1 else 0 end) as open', ['open'])->first();
        $alertKey = implode('|', [$batches->max_id, $batches->confirmed, $items->cancelled, $requests->max_id]);
        $state = implode('|', [
            $alertKey, $batches->updated, $batches->pending, $items->updated, $requests->updated, $requests->open,
            DB::table('orders')->max('updated_at'), DB::table('payments')->max('id'), DB::table('refunds')->max('id'),
            DB::table('table_sessions')->max('updated_at'), DB::table('cafe_tables')->max('updated_at'),
        ]);

        return response()->json(['state' => md5($state), 'alert' => md5($alertKey)]);
    }

    /**
     * Move every item of a confirmed batch one step forward at once (start all / all done).
     */
    public function advanceBatch(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier', 'barista']);
        $data = $request->validate(['status' => 'required|in:preparing,ready']);
        $from = $data['status'] === 'preparing' ? 'pending' : 'preparing';
        $count = DB::transaction(function () use ($id, $data, $from): int {
            $batch = DB::table('order_batches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch && $batch->status === 'confirmed', 409, 'Lượt gọi món này không còn ở màn pha chế.');
            $itemIds = DB::table('order_items')->where('order_batch_id', $id)->where('status', $from)->lockForUpdate()->pluck('id');
            abort_if($itemIds->isEmpty(), 409, 'Không còn món nào cần chuyển trạng thái trong lượt này.');
            DB::table('order_items')->whereIn('id', $itemIds)->update(['status' => $data['status'], 'updated_at' => now()]);
            if ($data['status'] === 'preparing') {
                $itemIds->each(fn (int $itemId) => Stock::consumeForItem($itemId));
            }
            $this->audit('batch.'.$data['status'], 'order_batch', $id, ['items' => $itemIds->all()]);

            return $itemIds->count();
        }, 3);

        return back()->with('success', ($data['status'] === 'preparing' ? 'Đã bắt đầu pha ' : 'Đã pha xong ').$count.' món.');
    }
}
