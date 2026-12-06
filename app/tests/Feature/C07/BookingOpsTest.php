<?php

declare(strict_types=1);

namespace Tests\Feature\C07;

use App\Models\User;
use App\Support\CashDrawer;
use App\Support\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingOpsTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function createArea(string $name, int $sortOrder = 1): int
    {
        return (int) DB::table('areas')->insertGetId([
            'name' => $name,
            'sort_order' => $sortOrder,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTable(string $name, int $capacity, ?int $areaId = null, ?string $areaName = null): int
    {
        return (int) DB::table('cafe_tables')->insertGetId([
            'area_id' => $areaId,
            'area' => $areaName,
            'name' => $name,
            'live_name' => $name,
            'capacity' => $capacity,
            'qr_token' => Str::random(40),
            'active' => true,
            'is_demo' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertReservation(array $overrides = []): int
    {
        $defaults = [
            'code' => 'DB-'.strtoupper(Str::random(6)),
            'name' => 'Nguyễn Văn An',
            'phone' => '0901234567',
            'reserved_at' => now()->addHours(2)->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => null,
            'cafe_table_id' => null,
            'deposit_required' => 0,
            'deposit_paid' => 0,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return (int) DB::table('reservations')->insertGetId($overrides + $defaults);
    }

    public function test_c07_01_06_website_requests_schedule_filters_day_and_week(): void
    {
        $waiter = $this->makeStaff('waiter');
        $areaIn = $this->createArea('Trong nhà', 1);
        $areaOut = $this->createArea('Sân vườn', 2);
        $this->createTable('Bàn 1', 4, $areaIn, 'Trong nhà');
        $this->createTable('Bàn 2', 6, $areaOut, 'Sân vườn');

        $anchor = CarbonImmutable::now()->isSunday() ? CarbonImmutable::now()->addDay() : CarbonImmutable::now();
        $today = $anchor->startOfDay()->addHours(14);
        $tomorrow = $today->addDay();

        $pendingId = $this->insertReservation([
            'code' => 'DB-WEB001',
            'name' => 'Trần Minh Châu',
            'phone' => '0912000111',
            'reserved_at' => $today->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaIn,
            'status' => 'pending',
            'note' => 'Ngồi gần cửa sổ',
        ]);
        $this->insertReservation([
            'code' => 'DB-CNF002',
            'name' => 'Lê Hoàng Nam',
            'phone' => '0988777666',
            'reserved_at' => $tomorrow->format('Y-m-d H:i:s'),
            'guests' => 5,
            'area_id' => $areaOut,
            'status' => 'confirmed',
        ]);

        // Màn hình HTML hiển thị yêu cầu chờ từ website và hỗ trợ trạng thái rỗng khi lọc không khớp.
        $this->actingAs($waiter)
            ->get('/ops/c07?date='.$today->toDateString())
            ->assertOk()
            ->assertSee('DB-WEB001')
            ->assertSee('Trần Minh Châu')
            ->assertSee('Ngồi gần cửa sổ');

        $this->actingAs($waiter)
            ->get('/ops/c07?date='.$today->toDateString().'&q=KHONGTONTAI')
            ->assertOk()
            ->assertSee('Chưa có dữ liệu');

        // Lọc JSON theo khu vực + trạng thái + từ khóa.
        $this->actingAs($waiter)
            ->getJson('/ops/c07?view=day&date='.$today->toDateString().'&area_id='.$areaIn.'&status=pending&q=WEB001')
            ->assertOk()
            ->assertJsonCount(1, 'data.reservations')
            ->assertJsonPath('data.reservations.0.id', $pendingId);

        // Chế độ xem tuần trả về 7 ngày gồm cả lịch ngày mai.
        $weekRes = $this->actingAs($waiter)
            ->getJson('/ops/c07?view=week&date='.$today->toDateString())
            ->assertOk();
        $this->assertCount(7, $weekRes->json('data.week_days'));
        $this->assertGreaterThanOrEqual(2, count($weekRes->json('data.reservations')));
    }

    public function test_c07_02_direct_counter_booking_with_idempotency_and_sequence_code(): void
    {
        $waiter = $this->makeStaff('waiter');
        $areaId = $this->createArea('Tầng 1');
        $this->createTable('Bàn A1', 6, $areaId, 'Tầng 1');

        $key = (string) Str::uuid();
        $at = now()->addHours(3)->format('Y-m-d H:i:s');
        $payload = [
            'name' => 'Phạm Thu Hà',
            'phone' => '0909888777',
            'reserved_at' => $at,
            'guests' => 4,
            'area_id' => $areaId,
            'deposit_required' => 50000,
            'note' => 'Sinh nhật nhỏ',
            'staff_request_key' => $key,
        ];

        $res = $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('_replayed', false)
            ->assertJsonPath('data.name', 'Phạm Thu Hà')
            ->assertJsonPath('data.deposit_required', 50000);

        $code = (string) $res->json('data.code');
        $this->assertStringStartsWith('DB-', $code);

        // Gửi lại cùng key + payload -> replay, không tạo thêm bản ghi.
        $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('_replayed', true)
            ->assertJsonPath('data.code', $code);

        $this->assertSame(1, DB::table('reservations')->where('staff_request_key', $key)->count());

        // Cùng key nhưng khác payload -> 409 Conflict.
        $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings', array_merge($payload, ['guests' => 5]))
            ->assertStatus(409);

        // Thời gian trong quá khứ -> 422.
        $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings', array_merge($payload, [
                'staff_request_key' => (string) Str::uuid(),
                'reserved_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
            ]))
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'reservation.staff_created',
            'subject_type' => 'reservation',
        ]);
    }

    public function test_c07_03_capacity_check_by_area_and_time_window_with_buffer(): void
    {
        $cashier = $this->makeStaff('cashier');
        $areaA = $this->createArea('Khu A', 1);
        $areaB = $this->createArea('Khu B', 2);
        $this->createTable('A1', 4, $areaA, 'Khu A');
        $this->createTable('A2', 4, $areaA, 'Khu A');
        $this->createTable('B1', 6, $areaB, 'Khu B');

        ShopSettings::save(['booking_duration_minutes' => '90']);
        DB::table('settings')->updateOrInsert(
            ['key' => 'c07.buffer_minutes'],
            ['value' => '15', 'created_at' => now(), 'updated_at' => now()]
        );

        $baseAt = CarbonImmutable::now()->addHours(4)->startOfMinute();

        // Đặt 6 khách tại Khu A (tổng 8 chỗ) -> hợp lệ.
        $this->actingAs($cashier)->postJson('/ops/c07/bookings', [
            'name' => 'Khách A1',
            'phone' => '0901111222',
            'reserved_at' => $baseAt->format('Y-m-d H:i:s'),
            'guests' => 6,
            'area_id' => $areaA,
            'staff_request_key' => (string) Str::uuid(),
        ])->assertCreated();

        // Kiểm tra endpoint sức chứa: Khu A còn 2 chỗ.
        $this->actingAs($cashier)
            ->getJson('/ops/c07/capacity?reserved_at='.urlencode($baseAt->format('Y-m-d H:i:s')).'&area_id='.$areaA)
            ->assertOk()
            ->assertJsonPath('data.window_minutes', 105)
            ->assertJsonPath('data.areas.0.capacity', 8)
            ->assertJsonPath('data.areas.0.used_seats', 6)
            ->assertJsonPath('data.areas.0.available_seats', 2);

        // Đặt thêm 4 khách tại Khu A trong vùng đệm (T + 95 phút < 105 phút) -> 409 hết chỗ.
        $this->actingAs($cashier)->postJson('/ops/c07/bookings', [
            'name' => 'Khách A2',
            'phone' => '0901111333',
            'reserved_at' => $baseAt->addMinutes(95)->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaA,
            'staff_request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Cùng giờ nhưng tại Khu B (6 chỗ trống) -> thành công.
        $this->actingAs($cashier)->postJson('/ops/c07/bookings', [
            'name' => 'Khách B1',
            'phone' => '0901111444',
            'reserved_at' => $baseAt->addMinutes(95)->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaB,
            'staff_request_key' => (string) Str::uuid(),
        ])->assertCreated();

        // Ngoài cửa sổ 105 phút (T + 120 phút) tại Khu A -> thành công.
        $this->actingAs($cashier)->postJson('/ops/c07/bookings', [
            'name' => 'Khách A3',
            'phone' => '0901111555',
            'reserved_at' => $baseAt->addMinutes(120)->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaA,
            'staff_request_key' => (string) Str::uuid(),
        ])->assertCreated();
    }

    public function test_c07_04_05_confirm_reject_assign_multiple_tables_and_block_double_booking_409(): void
    {
        $cashier = $this->makeStaff('cashier');
        $areaId = $this->createArea('Tầng trệt');
        $t1 = $this->createTable('Bàn 1', 4, $areaId, 'Tầng trệt');
        $t2 = $this->createTable('Bàn 2', 4, $areaId, 'Tầng trệt');
        $t3 = $this->createTable('Bàn 3', 4, $areaId, 'Tầng trệt');

        $at = now()->addHours(3)->format('Y-m-d H:i:s');
        $b1 = $this->insertReservation(['guests' => 6, 'area_id' => $areaId, 'reserved_at' => $at]);
        $b2 = $this->insertReservation(['guests' => 4, 'area_id' => $areaId, 'reserved_at' => $at]);
        $b3 = $this->insertReservation(['guests' => 2, 'area_id' => $areaId, 'reserved_at' => $at]);

        // Phân 1 bàn 4 chỗ cho nhóm 6 khách -> 409 không đủ sức chứa.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/tables', ['table_ids' => [$t1]])
            ->assertStatus(409);

        // Phân ghép 2 bàn [Bàn 1, Bàn 2] (8 chỗ) -> 200.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/tables', ['table_ids' => [$t1, $t2]])
            ->assertOk()
            ->assertJsonPath('data.table_ids', [$t1, $t2]);

        // Xác nhận B1 nguyên tử.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/confirm', ['request_key' => (string) Str::uuid()])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        // B2 thử xác nhận cùng khung giờ vào Bàn 2 (bàn ghép của B1) -> 409 trùng lịch!
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b2.'/confirm', ['table_ids' => [$t2]])
            ->assertStatus(409);

        // B2 xác nhận vào Bàn 3 (bàn trống) -> 200.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b2.'/confirm', ['table_ids' => [$t3]])
            ->assertOk();

        // Từ chối B3 không có lý do -> 422; có lý do -> 200.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b3.'/reject', ['staff_note' => ''])
            ->assertStatus(422);

        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b3.'/reject', ['staff_note' => 'Hết bàn khung giờ cao điểm'])
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'rejected');
    }

    public function test_c07_07_deposit_collect_apply_on_checkin_refund_and_no_double_revenue(): void
    {
        $cashier = $this->makeStaff('cashier');
        $manager = $this->makeStaff('manager');
        $areaId = $this->createArea('Phòng lạnh');
        $t1 = $this->createTable('VIP 1', 6, $areaId, 'Phòng lạnh');

        $sameDayAt = now()->hour >= 22 ? now()->startOfMinute() : now()->addHours(1);
        $b1 = $this->insertReservation([
            'code' => 'DB-DEP001',
            'guests' => 4,
            'area_id' => $areaId,
            'reserved_at' => $sameDayAt->format('Y-m-d H:i:s'),
            'deposit_required' => 100000,
            'status' => 'confirmed',
        ]);

        // Chưa mở ca bán hàng mà thu cọc tiền mặt -> 409.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/deposit', [
                'amount' => 50000,
                'method' => 'cash',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertStatus(409);

        // Mở ca với 500.000 đ đầu ca.
        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 500000])->assertRedirect();

        // Thu cọc tiền mặt 50.000 đ (có idempotency).
        $cashKey = (string) Str::uuid();
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/deposit', [
                'amount' => 50000,
                'method' => 'cash',
                'request_key' => $cashKey,
            ])
            ->assertCreated()
            ->assertJsonPath('data.deposit_paid', 50000);

        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/deposit', [
                'amount' => 50000,
                'method' => 'cash',
                'request_key' => $cashKey,
            ])
            ->assertOk()
            ->assertJsonPath('data._replayed', true);

        $this->assertSame(1, DB::table('cash_movements')->where('type', 'in')->count());
        $shift = CashDrawer::current();
        $this->assertSame(550000, CashDrawer::summary($shift)['expected']);

        // Thu thêm 50.000 đ qua chuyển khoản.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/deposit', [
                'amount' => 50000,
                'method' => 'transfer',
                'reference' => 'VCB-20261206-001',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.deposit_paid', 100000);

        // Tiền cọc là khoản nhận trước -> chưa tạo đơn/doanh thu bán hàng nào.
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('finance_vouchers')->count());

        // Check-in -> áp dụng 100.000 đ vào orders.deposit_amount.
        $checkIn = $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/check-in', [
                'table_ids' => [$t1],
                'request_key' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('data.deposit_amount', 100000);

        $orderId = (int) $checkIn->json('data.order_id');
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'deposit_amount' => 100000, 'status' => 'open']);

        // Đã check-in thì không hoàn cọc trực tiếp trên booking nữa (409).
        $this->actingAs($manager)
            ->postJson('/ops/c07/bookings/'.$b1.'/deposit/refund', [
                'amount' => 50000,
                'method' => 'cash',
                'reason' => 'Thử hoàn sau check-in',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertStatus(409);

        // Booking khác: thu cọc 80.000 đ rồi quản lý hoàn cọc tiền mặt 80.000 đ.
        $b2 = $this->insertReservation([
            'code' => 'DB-DEP002',
            'guests' => 2,
            'reserved_at' => now()->addHours(2)->format('Y-m-d H:i:s'),
            'status' => 'confirmed',
        ]);
        $this->actingAs($cashier)->postJson('/ops/c07/bookings/'.$b2.'/deposit', [
            'amount' => 80000,
            'method' => 'cash',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $refundKey = (string) Str::uuid();
        $this->actingAs($manager)->postJson('/ops/c07/bookings/'.$b2.'/deposit/refund', [
            'amount' => 80000,
            'method' => 'cash',
            'reason' => 'Khách đổi kế hoạch trước giờ hẹn',
            'request_key' => $refundKey,
        ])->assertOk()->assertJsonPath('data.deposit_paid', 0);

        // Hoàn lại lần nữa với cùng key -> replay, két không bị trừ 2 lần.
        $this->actingAs($manager)->postJson('/ops/c07/bookings/'.$b2.'/deposit/refund', [
            'amount' => 80000,
            'method' => 'cash',
            'reason' => 'Khách đổi kế hoạch trước giờ hẹn',
            'request_key' => $refundKey,
        ])->assertOk()->assertJsonPath('data._replayed', true);

        $this->assertSame(550000, CashDrawer::summary(CashDrawer::current())['expected']);
    }

    public function test_c07_08_reschedule_checks_conflict_and_records_history(): void
    {
        $cashier = $this->makeStaff('cashier');
        $areaId = $this->createArea('Khu chính');
        $t1 = $this->createTable('Bàn 10', 4, $areaId, 'Khu chính');

        $tAt1 = CarbonImmutable::now()->addHours(2)->startOfMinute();
        $tAt2 = CarbonImmutable::now()->addHours(5)->startOfMinute();
        $tAt3 = CarbonImmutable::now()->addHours(8)->startOfMinute();

        $b1 = $this->insertReservation(['reserved_at' => $tAt1->format('Y-m-d H:i:s'), 'guests' => 4, 'area_id' => $areaId, 'cafe_table_id' => $t1, 'status' => 'confirmed']);
        $this->insertReservation(['reserved_at' => $tAt2->format('Y-m-d H:i:s'), 'guests' => 4, 'area_id' => $areaId, 'cafe_table_id' => $t1, 'status' => 'confirmed']);

        // Đổi B1 sang giờ trùng với B2 trên cùng bàn -> 409.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/reschedule', [
                'reserved_at' => $tAt2->format('Y-m-d H:i:s'),
                'reason' => 'Khách xin dời giờ',
            ])
            ->assertStatus(409);

        // Đổi B1 sang giờ trống T3 -> 200 + lưu lịch sử.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/reschedule', [
                'reserved_at' => $tAt3->format('Y-m-d H:i:s'),
                'guests' => 3,
                'reason' => 'Khách báo đến muộn',
            ])
            ->assertOk()
            ->assertJsonPath('data.reservation.guests', 3)
            ->assertJsonCount(1, 'data.history');

        $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.rescheduled', 'subject_id' => $b1]);
    }

    public function test_c07_09_cancel_releases_tables_and_enforces_refund_permission(): void
    {
        $cashier = $this->makeStaff('cashier');
        $manager = $this->makeStaff('manager');
        $areaId = $this->createArea('Ban công');
        $t1 = $this->createTable('BC1', 4, $areaId, 'Ban công');

        $this->actingAs($cashier)->post('/staff/shift/open', ['opening_cash' => 200000])->assertRedirect();

        $at = now()->addHours(3)->format('Y-m-d H:i:s');
        $b1 = $this->insertReservation([
            'reserved_at' => $at, 'guests' => 4, 'area_id' => $areaId, 'cafe_table_id' => $t1,
            'status' => 'confirmed', 'deposit_paid' => 60000,
        ]);

        // Thu ngân thử hủy kèm hoàn cọc -> 403.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/cancel', [
                'reason' => 'Khách hủy',
                'deposit_action' => 'refund',
            ])
            ->assertStatus(403);

        // Thu ngân hủy giữ trạng thái cọc -> giải phóng bàn.
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b1.'/cancel', [
                'reason' => 'Khách hủy hẹn',
                'deposit_action' => 'keep',
            ])
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'cancelled')
            ->assertJsonPath('data.reservation.cafe_table_id', null);

        // Bàn BC1 đã được giải phóng, booking mới đặt cùng khung giờ được ngay.
        $b2 = $this->insertReservation(['reserved_at' => $at, 'guests' => 4, 'area_id' => $areaId, 'deposit_paid' => 50000]);
        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$b2.'/confirm', ['table_ids' => [$t1]])
            ->assertOk();

        // Quản lý hủy kèm hoàn cọc tiền mặt -> 200, deposit_paid = 0.
        $this->actingAs($manager)
            ->postJson('/ops/c07/bookings/'.$b2.'/cancel', [
                'reason' => 'Quán hỗ trợ hoàn cọc',
                'deposit_action' => 'refund',
                'refund_method' => 'cash',
                'request_key' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('data.reservation.deposit_paid', 0);
    }

    public function test_c07_10_check_in_opens_table_session_and_order_with_multi_table_join(): void
    {
        $waiter = $this->makeStaff('waiter');
        $cashier = $this->makeStaff('cashier');
        $areaId = $this->createArea('Sảnh chính');
        $t1 = $this->createTable('S1', 4, $areaId, 'Sảnh chính');
        $t2 = $this->createTable('S2', 4, $areaId, 'Sảnh chính');

        $sameDayAt = now()->hour >= 23 ? now()->startOfMinute() : now()->addMinutes(30);
        $b1 = $this->insertReservation([
            'reserved_at' => $sameDayAt->format('Y-m-d H:i:s'),
            'guests' => 6,
            'area_id' => $areaId,
            'status' => 'confirmed',
        ]);

        $this->actingAs($cashier)->postJson('/ops/c07/bookings/'.$b1.'/tables', ['table_ids' => [$t1, $t2]])->assertOk();

        $checkInKey = (string) Str::uuid();
        $res = $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings/'.$b1.'/check-in', ['request_key' => $checkInKey])
            ->assertOk()
            ->assertJsonPath('data.status', 'arrived')
            ->assertJsonPath('data._replayed', false);

        $sessionId = (int) $res->json('data.table_session_id');
        $this->assertGreaterThan(0, $sessionId);
        $this->assertDatabaseHas('table_sessions', ['id' => $sessionId, 'cafe_table_id' => $t1, 'status' => 'active', 'guests_count' => 6]);
        $this->assertDatabaseHas('cafe_tables', ['id' => $t2, 'joined_session_id' => $sessionId]);
        $this->assertDatabaseHas('orders', ['table_session_id' => $sessionId, 'channel' => 'dine_in', 'source' => 'pos', 'status' => 'open']);

        // Replay check-in cùng key -> không mở phiên thứ 2.
        $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings/'.$b1.'/check-in', ['request_key' => $checkInKey])
            ->assertOk()
            ->assertJsonPath('data._replayed', true);
        $this->assertSame(1, DB::table('table_sessions')->count());

        // Booking khác thử check-in vào bàn S2 đang ghép phiên -> 409.
        $b2 = $this->insertReservation([
            'reserved_at' => $sameDayAt->format('Y-m-d H:i:s'),
            'guests' => 2,
            'area_id' => $areaId,
            'status' => 'pending',
        ]);
        $this->actingAs($waiter)
            ->postJson('/ops/c07/bookings/'.$b2.'/check-in', ['table_ids' => [$t2]])
            ->assertStatus(409);
    }

    public function test_c07_11_no_show_releases_table_and_forfeits_deposit(): void
    {
        $cashier = $this->makeStaff('cashier');
        $areaId = $this->createArea('Khu VIP');
        $t1 = $this->createTable('V1', 4, $areaId, 'Khu VIP');

        // Booking chưa tới giờ hẹn -> 409 (đặt cách 4 giờ để không giao cửa sổ với lịch hiện tại).
        $futureId = $this->insertReservation([
            'reserved_at' => now()->addHours(4)->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaId,
            'cafe_table_id' => $t1,
            'status' => 'confirmed',
        ]);
        $this->actingAs($cashier)->postJson('/ops/c07/bookings/'.$futureId.'/no-show')->assertStatus(409);

        // Booking đã quá giờ hẹn 25 phút, có cọc chuyển khoản 100.000 đ -> ghi nhận no_show, giải phóng bàn, thu giữ cọc.
        $pastId = $this->insertReservation([
            'code' => 'DB-NOSHOW1',
            'reserved_at' => now()->subMinutes(25)->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaId,
            'cafe_table_id' => $t1,
            'status' => 'confirmed',
            'deposit_paid' => 100000,
        ]);

        $this->actingAs($cashier)
            ->postJson('/ops/c07/bookings/'.$pastId.'/no-show', ['reason' => 'Quá 25 phút không liên lạc được'])
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'no_show')
            ->assertJsonPath('data.reservation.cafe_table_id', null);

        $this->assertNotNull(DB::table('reservations')->where('id', $pastId)->value('no_show_at'));
        $this->assertDatabaseHas('finance_vouchers', [
            'source_key' => 'c07:forfeit:'.$pastId,
            'category_code' => 'other_income',
            'amount' => 100000,
        ]);

        // Bàn V1 đã trống để xác nhận cho khách khác.
        $otherId = $this->insertReservation([
            'reserved_at' => now()->format('Y-m-d H:i:s'),
            'guests' => 4,
            'area_id' => $areaId,
        ]);
        $this->actingAs($cashier)->postJson('/ops/c07/bookings/'.$otherId.'/confirm', ['table_ids' => [$t1]])->assertOk();
    }

    public function test_c07_12_waiting_guests_lifecycle(): void
    {
        $waiter = $this->makeStaff('waiter');
        $t1 = $this->createTable('W1', 4);

        $created = $this->actingAs($waiter)
            ->postJson('/ops/c07/waiting', [
                'name' => 'Đỗ Gia Bảo',
                'phone' => '0933444555',
                'guests' => 3,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'waiting');

        $guestId = (int) $created->json('data.id');

        $this->actingAs($waiter)
            ->postJson('/ops/c07/waiting/'.$guestId, ['status' => 'called'])
            ->assertOk()
            ->assertJsonPath('data.waiting_guest.status', 'called');

        $seated = $this->actingAs($waiter)
            ->postJson('/ops/c07/waiting/'.$guestId, ['status' => 'seated', 'cafe_table_id' => $t1])
            ->assertOk()
            ->assertJsonPath('data.waiting_guest.status', 'seated');

        $this->assertNotNull($seated->json('data.table_session_id'));
        $this->assertDatabaseHas('orders', ['table_session_id' => $seated->json('data.table_session_id'), 'status' => 'open']);

        // Đã xếp bàn rồi thì không thể chuyển sang hủy nữa -> 409.
        $this->actingAs($waiter)
            ->postJson('/ops/c07/waiting/'.$guestId, ['status' => 'cancelled'])
            ->assertStatus(409);
    }

    public function test_c07_13_table_utilization_stats_from_real_sessions_and_empty_state(): void
    {
        $waiter = $this->makeStaff('waiter');
        $t1 = $this->createTable('T1', 4);
        ShopSettings::save(['open_time' => '07:00', 'close_time' => '22:00', 'closed_dates' => '']);

        $today = CarbonImmutable::now()->toDateString();

        // Chưa có phiên bàn nào -> hiển thị "Chưa có dữ liệu", không tạo số giả.
        $this->actingAs($waiter)
            ->get('/ops/c07/stats?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertSee('Chưa có dữ liệu');

        $this->actingAs($waiter)
            ->getJson('/ops/c07/stats?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('data.has_data', false)
            ->assertJsonPath('data.utilization_display', 'Chưa có dữ liệu');

        // Tạo 1 phiên thực tế kéo dài đúng 180 phút trong ngày (180 / 900 = 20.00%).
        $start = CarbonImmutable::now()->startOfDay()->addHours(9);
        $end = $start->addMinutes(180);
        DB::table('table_sessions')->insert([
            'cafe_table_id' => $t1,
            'guests_count' => 2,
            'status' => 'closed',
            'closed_at' => $end->format('Y-m-d H:i:s'),
            'created_at' => $start->format('Y-m-d H:i:s'),
            'updated_at' => $end->format('Y-m-d H:i:s'),
        ]);

        $this->actingAs($waiter)
            ->getJson('/ops/c07/stats?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('data.has_data', true)
            ->assertJsonPath('data.sessions_count', 1)
            ->assertJsonPath('data.occupied_minutes', 180)
            ->assertJsonPath('data.available_minutes', 900)
            ->assertJsonPath('data.utilization_display', '20.00%');
    }

    public function test_c07_rbac_server_side_enforcement(): void
    {
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');

        $bookingId = $this->insertReservation(['deposit_paid' => 50000, 'status' => 'confirmed']);
        $waitingId = (int) DB::table('waiting_guests')->insertGetId([
            'name' => 'Khách test', 'guests' => 2, 'status' => 'waiting', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Vai trò ngoài phạm vi C07 bị chặn 403 trên toàn bộ route.
        foreach (['barista', 'warehouse', 'marketing', 'accountant'] as $deniedRole) {
            $user = $this->makeStaff($deniedRole);
            $this->actingAs($user)->getJson('/ops/c07')->assertStatus(403);
            $this->actingAs($user)->getJson('/ops/c07/capacity')->assertStatus(403);
            $this->actingAs($user)->getJson('/ops/c07/stats')->assertStatus(403);
            $this->actingAs($user)->getJson('/ops/c07/bookings/'.$bookingId)->assertStatus(403);
            $this->actingAs($user)->postJson('/ops/c07/bookings', [])->assertStatus(403);
            $this->actingAs($user)->postJson('/ops/c07/bookings/'.$bookingId.'/confirm')->assertStatus(403);
            $this->actingAs($user)->postJson('/ops/c07/bookings/'.$bookingId.'/deposit/refund')->assertStatus(403);
            $this->actingAs($user)->postJson('/ops/c07/waiting', [])->assertStatus(403);
        }

        // Waiter được xem và tạo/check-in/khách chờ, nhưng bị 403 khi xác nhận/hủy/no-show/thu cọc/hoàn cọc/đóng cưỡng bức.
        $this->actingAs($waiter)->getJson('/ops/c07')->assertOk();
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/confirm')->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/reject', ['staff_note' => 'x'])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/tables', ['table_ids' => [1]])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/reschedule', ['reserved_at' => now()->addHour()->format('Y-m-d H:i:s')])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/cancel', ['reason' => 'x'])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/force-cancel', ['reason' => 'x'])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/no-show')->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/deposit', ['amount' => 10000, 'method' => 'cash', 'request_key' => 'k'])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/bookings/'.$bookingId.'/deposit/refund', ['amount' => 10000, 'method' => 'cash', 'reason' => 'x', 'request_key' => 'k'])->assertStatus(403);
        $this->actingAs($waiter)->postJson('/ops/c07/waiting/'.$waitingId, ['status' => 'called'])->assertOk();

        // Cashier bị 403 khi hoàn cọc hoặc đóng cưỡng bức (chỉ owner & manager được phép).
        $this->actingAs($cashier)->postJson('/ops/c07/bookings/'.$bookingId.'/deposit/refund', [
            'amount' => 10000, 'method' => 'transfer', 'reason' => 'Hoàn cọc', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(403);
        $this->actingAs($cashier)->postJson('/ops/c07/bookings/'.$bookingId.'/force-cancel', ['reason' => 'Đóng cưỡng bức'])->assertStatus(403);

        // Manager & Owner được phép hoàn cọc và đóng cưỡng bức.
        $this->actingAs($manager)->postJson('/ops/c07/bookings/'.$bookingId.'/deposit/refund', [
            'amount' => 50000, 'method' => 'transfer', 'reason' => 'Quản lý duyệt hoàn cọc', 'request_key' => (string) Str::uuid(),
        ])->assertOk();
        $this->actingAs($owner)->postJson('/ops/c07/bookings/'.$bookingId.'/force-cancel', [
            'reason' => 'Chủ quán đóng cưỡng bức',
        ])->assertOk();
    }
}
