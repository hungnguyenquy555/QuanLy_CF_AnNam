<?php

/** Chương 7 — quản trị: Minh chưa báo danh hôm nay; quán đã có thêm vài đơn hoàn tất để báo cáo có số. */
use Illuminate\Support\Facades\DB;

foreach ([['Bàn 201', 'Cà phê bạc xỉu', 2, 70000, 'cash', 95], ['Bàn 204', 'Matcha latte Machiato', 1, 45000, 'transfer', 80], ['Sân 04', 'Trà chanh', 3, 90000, 'cash', 65]] as [$o, $ten, $sl, $tien, $cach, $phut]) {
    $luot = $goiMon($o, [$mon($ten, $sl)], 'giao', $phut);
    $thuTien($donCua($luot), $cach, (int) DB::table('order_items')->where('order_batch_id', $luot)->sum('line_total'), $phut - 20);
}
DB::table('attendance_records')->where('user_id', $minh->id)->where('work_date', $lucNay->toDateString())->delete();
