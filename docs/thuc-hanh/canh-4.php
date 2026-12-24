<?php

/** Chương 4 — bày sẵn các tình huống hay gặp. Biến dùng chung lấy từ dung.php. */
use Illuminate\Support\Facades\DB;

// Tình huống 1: bàn 103 đang uống, sẽ bấm gọi nhân viên.
$goiMon('Bàn 103', [$mon('Trà chanh', 2)], 'giao', 30);

// Tình huống 2: bàn 104 vừa gọi 2 cà phê kem trứng bằng QR, nhưng kho chỉ còn 1 quả trứng.
$luc(3);
$gui(null, '/qr/'.$ban('Bàn 104')->qr_token.'/order', ['request_key' => $khoa(), 'items' => [$mon('Cà phê kem trứng', 2)]]);
DB::table('ingredients')->where('name', 'Trứng gà')->update(['stock_milli' => 1000]);

// Tình huống 3: bàn 105 gọi 2 món, chưa pha, khách muốn bỏ bớt một món.
$goiMon('Bàn 105', [$mon('Cà phê bạc xỉu'), $mon('Sinh tố xoài')], 'cho', 4);

// Tình huống 4: bàn 106 món đã pha xong nhưng bị đổ khi mang ra.
$goiMon('Bàn 106', [$mon('Trà đào cam sả/cam quế')], 'xong', 9);

// Tình huống 5: bàn 107 đã chờ 13 phút chưa ai pha.
$goiMon('Bàn 107', [$mon('Nước ép ổi', 2)], 'cho', 13);

// Tình huống 6: bàn 108 muốn chuyển lên bàn 201.
$goiMon('Bàn 108', [$mon('Cà phê bạc xỉu', 2)], 'giao', 25);

// Tình huống 7 và 8: bàn 202 xin giảm giá rồi trả bằng chuyển khoản.
$goiMon('Bàn 202', [$mon('Cà phê kem muối', 2), $mon('Trà chanh')], 'giao', 28);
