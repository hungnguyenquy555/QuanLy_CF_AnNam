<?php

/** Chương 3 — đơn ngoài bàn: một đơn đặt trên website, một đơn giao đã pha xong, một yêu cầu đặt bàn cho hôm nay. */
use App\Support\Website;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Chị Thảo (khách bịa) đặt 2 bạc xỉu trên website, sẽ ghé lấy.
$luc(2);
$khung = Website::pickupSlots(CarbonImmutable::now());
$gui(null, '/dat-mon', [
    'request_key' => $khoa(), 'items' => [$mon('Cà phê bạc xỉu', 2)], 'name' => 'Chị Thảo', 'phone' => '0900000001',
    'pickup_at' => $khung[0]->format('Y-m-d H:i'), 'pay_method' => 'cash', 'expected_total' => 70000,
]);

// Đơn giao cho anh Tuấn: món đã pha xong, đang chờ người giao tới lấy.
$luc(18);
$gui($lan, '/ops/c08/orders', [
    'request_key' => $khoa(), 'items' => [$mon('Trà đào cam sả/cam quế', 2)], 'recipient' => 'Anh Tuấn', 'phone' => '0900000002',
    'address' => '25 Phố Hoa Sữa', 'delivery_zone_id' => DB::table('delivery_zones')->where('name', 'Dưới 2 km')->value('id'), 'address_verified' => '1',
]);
$luot = (int) DB::table('order_batches')->max('id');
$luc(16);
$gui($minh, "/staff/batches/$luot/advance", ['status' => 'preparing']);
$luc(11);
$gui($minh, "/staff/batches/$luot/advance", ['status' => 'ready']);

// Yêu cầu đặt bàn cho hôm nay, khách tới sau khoảng một tiếng.
$den = $lucNay->copy()->addHour()->startOfHour();
DB::table('reservations')->where('code', 'DB-MAU002')->update([
    'name' => 'Chị Mai', 'phone' => '0900000003', 'guests' => 4, 'status' => 'pending',
    'reserved_at' => ($den->isSameDay($lucNay) ? $den : $lucNay->copy()->endOfDay()->subMinutes(5))->toDateTimeString(),
]);
