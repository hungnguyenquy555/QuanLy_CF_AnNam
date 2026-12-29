<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything printed on an order's receipt, for the browser page and the network printer alike. A completed order is
 * read from its frozen snapshot so later price or settings changes never alter it.
 */
class ReceiptData
{
    /**
     * @return array{order: object, items: Collection<int, object>, payments: Collection<int, object>, refunds: Collection<int, object>, summary: array<string, mixed>, receiptShop: array<string, string>, issuedAt: string|null, receiptNumber: string|null}|null
     */
    public static function find(int $orderId): ?array
    {
        ReceiptSnapshot::capture($orderId);
        $snapshot = DB::table('receipt_snapshots')->where('order_id', $orderId)->first();
        if ($snapshot) {
            $data = json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR);
            $order = (object) $data['order'];
            $order->place = $data['place'];
            $objects = static fn (array $rows): Collection => collect($rows)->map(fn ($row) => (object) $row);

            return [
                'order' => $order, 'items' => $objects($data['items']), 'payments' => $objects($data['payments']), 'refunds' => $objects($data['refunds']),
                'summary' => $data['summary'], 'receiptShop' => $data['shop'],
                'issuedAt' => $data['issued_at'], 'receiptNumber' => 'POS-'.str_pad((string) $snapshot->id, 8, '0', STR_PAD_LEFT),
            ];
        }
        $order = DB::table('orders as o')->leftJoin('table_sessions as s', 's.id', '=', 'o.table_session_id')
            ->leftJoin('cafe_tables as t', 't.id', '=', 's.cafe_table_id')
            ->where('o.id', $orderId)->select('o.*', 't.name as table_name')->first();
        if (! $order) {
            return null;
        }
        $partyName = $order->status === 'open' && $order->table_session_id ? (TableGroup::labels([$order->table_session_id])[$order->table_session_id] ?? null) : null;
        $order->place = OrderLedger::label($order, $partyName ?? $order->table_name);

        return [
            'order' => $order,
            'items' => DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->where('b.order_id', $orderId)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')
                ->select('i.*')->get(),
            'payments' => DB::table('payments')->where('order_id', $orderId)->where('status', 'succeeded')->get(),
            'refunds' => DB::table('refunds')->where('order_id', $orderId)->get(),
            'summary' => OrderLedger::summary($order), 'receiptShop' => ShopSettings::all(),
            'issuedAt' => null, 'receiptNumber' => null,
        ];
    }
}
