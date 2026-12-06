<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class ReceiptSnapshot
{
    public static function capture(int $orderId): void
    {
        $order = DB::table('orders')->find($orderId);
        if (! $order || $order->status !== 'completed') {
            return;
        }
        $context = OrderLedger::context($order);
        $items = $context['batches']->where('status', 'confirmed')
            ->flatMap(fn ($batch) => $context['items'][$batch->id] ?? collect())->where('status', '!=', 'cancelled')->values();
        $payload = [
            'order' => $order, 'shop' => ShopSettings::all(), 'items' => $items,
            'summary' => $context['summary'], 'payments' => $context['payments'], 'refunds' => $context['refunds'],
            'issued_at' => $order->completed_at,
            'place' => OrderLedger::label($order, $order->table_session_id ? DB::table('table_sessions as s')->join('cafe_tables as t', 't.id', '=', 's.cafe_table_id')->where('s.id', $order->table_session_id)->value('t.name') : null),
        ];
        DB::table('receipt_snapshots')->insertOrIgnore([
            'order_id' => $orderId, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
