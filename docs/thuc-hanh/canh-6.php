<?php

/** Chương 6 — kho: một đơn mua 1.100.000 đ và một đơn 22.000.000 đ đang chờ duyệt, một đơn sữa đặc đã duyệt chờ nhận hàng. */
use Illuminate\Support\Facades\DB;

$robusta = DB::table('ingredients')->where('name', 'Cà phê Robusta rang xay')->first();
DB::table('purchase_orders')->where('code', 'PO-MAU-03')->update(['supplier_id' => DB::table('purchase_orders')->where('code', 'PO-MAU-01')->value('supplier_id')]);
DB::table('purchase_order_lines')->where('purchase_order_id', DB::table('purchase_orders')->where('code', 'PO-MAU-03')->value('id'))
    ->update(['ingredient_id' => $robusta->id, 'quantity_milli' => 100_000_000, 'total_cost' => 22_000_000]);
// Một món đang chờ pha để thấy cột "Đang giữ" khác 0.
$goiMon('Bàn 105', [$mon('Cà phê bạc xỉu', 2)], 'cho', 3);
