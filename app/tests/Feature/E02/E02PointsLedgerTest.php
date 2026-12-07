<?php

namespace Tests\Feature\E02;

use App\Domains\Crm\Services\E02_Loyalty\PointsService;
use App\Domains\Shared\PaymentService;
use App\Support\Loyalty;
use App\Support\OrderLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class E02PointsLedgerTest extends TestCase
{
    use E02LoyaltyTestHelpers;
    use RefreshDatabase;

    /**
     * Nghiệm thu module + E02.07, E02.14, E02.15: đơn 100k cộng điểm một lần, gọi lặp không cộng lại, hoàn 50k thu hồi đúng.
     */
    public function test_order_earns_points_once_and_partial_refund_reverses_proportionally(): void
    {
        $owner = $this->makeStaff('owner');
        $customerId = $this->customer();
        $orderId = $this->completedOrder($customerId, 100_000);

        $this->assertSame(100, $this->balance($customerId));
        $this->assertSame(100, app(PointsService::class)->awardForOrder($orderId));
        Loyalty::awardForCompletedOrder($orderId);
        $this->assertSame(1, DB::table('loyalty_transactions')->where('kind', 'earn')->count());
        $this->assertSame(100, $this->balance($customerId));

        PaymentService::recordRefund($orderId, [
            'method' => 'transfer',
            'amount' => 50_000,
            'reason' => 'Khách trả lại một phần',
            'request_key' => (string) Str::uuid(),
        ], $owner->id);

        $this->assertSame(50, $this->balance($customerId));
        $this->assertDatabaseHas('loyalty_transactions', ['customer_id' => $customerId, 'kind' => 'refund', 'points' => -50]);
        $this->assertBalanceMatchesLedger($customerId);

        $history = $this->actingAs($owner)->getJson('/crm/e02/members/'.$customerId)->assertOk()->json('history');
        $this->assertCount(2, $history);
        $this->assertSame('refund', $history[0]['kind']);
        $this->assertSame(50, $history[0]['balance_after']);
        $this->assertSame('Đơn #'.$orderId, $history[1]['source_label']);
        $this->assertSame(100, $history[1]['balance_after']);
        $this->actingAs($owner)->get('/crm/e02/members/'.$customerId)->assertOk()->assertSee('Thu hồi khi hoàn tiền')->assertSee('Tích điểm từ đơn');
    }

    /**
     * E02.13: điều chỉnh có lý do, người duyệt, quyền, audit, chống trùng và không để số dư âm.
     */
    public function test_manual_adjustment_requires_reason_permission_and_is_idempotent(): void
    {
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $customerId = $this->customer();
        $key = (string) Str::uuid();
        $adjust = fn ($user, array $data) => $this->actingAs($user)->postJson('/crm/e02/members/'.$customerId.'/adjust', $data);

        $adjust($owner, ['direction' => 'add', 'points' => 50, 'request_key' => $key])->assertStatus(422)->assertJsonValidationErrors('reason');
        $adjust($owner, ['direction' => 'add', 'points' => 1.5, 'reason' => 'Bù điểm đơn lỗi', 'request_key' => $key])->assertStatus(422);
        $adjust($manager, ['direction' => 'add', 'points' => 50, 'reason' => 'Bù điểm đơn lỗi', 'request_key' => $key])->assertForbidden();

        $adjust($owner, ['direction' => 'add', 'points' => 50, 'reason' => 'Bù điểm đơn lỗi', 'request_key' => $key])
            ->assertCreated()->assertJsonPath('data.balance_after', 50);
        $adjust($owner, ['direction' => 'add', 'points' => 50, 'reason' => 'Bù điểm đơn lỗi', 'request_key' => $key])->assertOk();
        $adjust($owner, ['direction' => 'add', 'points' => 70, 'reason' => 'Bù điểm đơn lỗi', 'request_key' => $key])->assertStatus(409);
        $this->assertSame(1, DB::table('loyalty_transactions')->where('kind', 'adjust')->count());

        $adjust($owner, ['direction' => 'subtract', 'points' => 51, 'reason' => 'Thu hồi nhầm', 'request_key' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame(50, $this->balance($customerId));

        DB::table('role_permissions')->insert(['role' => 'manager', 'permission' => 'loyalty.adjust', 'allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $adjust($manager, ['direction' => 'subtract', 'points' => 20, 'reason' => 'Thu hồi điểm tặng nhầm', 'request_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.points', -20);

        $this->assertSame(30, $this->balance($customerId));
        $this->assertBalanceMatchesLedger($customerId);
        $row = DB::table('loyalty_transactions')->where('points', -20)->first();
        $this->assertStringContainsString('Thu hồi điểm tặng nhầm', $row->note);
        $this->assertStringContainsString($manager->name, $row->note);
        $this->assertSame($manager->id, (int) $row->created_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'loyalty.points.adjusted', 'subject_id' => $customerId, 'reason' => 'Thu hồi điểm tặng nhầm', 'user_id' => $manager->id]);
    }

    /**
     * E02.08: đổi điểm lấy voucher cá nhân, kiểm tra số dư, chống trùng.
     */
    public function test_redeem_points_for_personal_voucher(): void
    {
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');
        $customerId = $this->customer();
        $this->completedOrder($customerId, 120_000);
        $redeem = fn ($user, int $points, string $key) => $this->actingAs($user)->postJson('/crm/e02/members/'.$customerId.'/redeem-voucher', [
            'points' => $points, 'request_key' => $key,
        ]);

        $redeem($cashier, 50, (string) Str::uuid())->assertForbidden();
        $redeem($owner, 5, (string) Str::uuid())->assertStatus(422);
        $redeem($owner, 121, (string) Str::uuid())->assertStatus(422);

        $key = (string) Str::uuid();
        $response = $redeem($owner, 50, $key)->assertCreated()->assertJsonPath('data.value', 5_000)->assertJsonPath('data.balance_after', 70);
        $redeem($owner, 50, $key)->assertOk();

        $voucher = DB::table('marketing_vouchers')->where('code', $response->json('data.voucher_code'))->first();
        $this->assertSame('fixed', $voucher->type);
        $this->assertSame(5_000, (int) $voucher->value);
        $this->assertSame(1, (int) $voucher->usage_limit);
        $this->assertSame($customerId, (int) $voucher->assigned_customer_id);
        $this->assertSame(1, DB::table('marketing_vouchers')->count());
        $this->assertDatabaseHas('loyalty_transactions', ['kind' => 'redeem', 'points' => -50, 'source_key' => 'e02:voucher:'.$voucher->id]);
        $this->assertSame(70, $this->balance($customerId));
        $this->assertBalanceMatchesLedger($customerId);
    }

    /**
     * E02.10: dùng điểm giảm giá trên đơn có giới hạn %, giữ điểm, hoàn khi bỏ, hoàn khi đơn hủy.
     */
    public function test_points_discount_is_capped_held_released_and_returned_on_cancel(): void
    {
        $owner = $this->makeStaff('owner');
        $customerId = $this->customer();
        $this->completedOrder($customerId, 300_000);
        $this->assertSame(300, $this->balance($customerId));
        $orderId = $this->openOrder($customerId, 100_000);
        $apply = fn (int $points, string $key) => $this->actingAs($owner)->postJson('/crm/e02/orders/'.$orderId.'/points', ['points' => $points, 'request_key' => $key]);

        $apply(600, (string) Str::uuid())->assertStatus(422);
        $key = (string) Str::uuid();
        $apply(200, $key)->assertCreated()->assertJsonPath('data.discount', 20_000)->assertJsonPath('data.balance_after', 100);
        $apply(200, $key)->assertOk();
        $apply(100, (string) Str::uuid())->assertStatus(409);

        $order = DB::table('orders')->find($orderId);
        $this->assertSame(20_000, (int) $order->points_discount);
        $this->assertSame(80_000, OrderLedger::summary($order)['payable']);
        $this->assertSame(100, $this->balance($customerId));

        $this->actingAs($owner)->postJson('/crm/e02/orders/'.$orderId.'/points/release', [])->assertStatus(422);
        $this->actingAs($owner)->postJson('/crm/e02/orders/'.$orderId.'/points/release', ['reason' => 'Khách đổi ý không dùng điểm'])
            ->assertOk()->assertJsonPath('data.points', 200);
        $this->assertSame(0, (int) DB::table('orders')->where('id', $orderId)->value('points_discount'));
        $this->assertSame(300, $this->balance($customerId));

        $apply(100, (string) Str::uuid())->assertCreated();
        $this->assertSame(200, $this->balance($customerId));
        DB::table('orders')->where('id', $orderId)->update(['status' => 'cancelled']);
        $this->actingAs($owner)->postJson('/crm/e02/reconcile-cancellations')->assertOk()->assertJsonPath('data.released', 100);
        $this->actingAs($owner)->postJson('/crm/e02/reconcile-cancellations')->assertOk()->assertJsonPath('data.released', 0);
        $this->assertSame(300, $this->balance($customerId));
        $this->assertBalanceMatchesLedger($customerId);
    }

    /**
     * E02.14: đơn hoàn tất bị hủy → thu hồi phần điểm còn lại; khách thiếu điểm → chính sách thu hồi tối đa số dư.
     */
    public function test_cancelled_order_points_are_reversed_once_with_shortfall_policy(): void
    {
        $owner = $this->makeStaff('owner');
        $customerId = $this->customer();
        $orderId = $this->completedOrder($customerId, 100_000);
        $this->actingAs($owner)->postJson('/crm/e02/members/'.$customerId.'/redeem-voucher', ['points' => 80, 'request_key' => (string) Str::uuid()])->assertCreated();
        DB::table('orders')->where('id', $orderId)->update(['status' => 'cancelled']);

        $this->actingAs($owner)->postJson('/crm/e02/reconcile-cancellations')->assertOk()
            ->assertJsonPath('data.reversed', 20)->assertJsonPath('data.shortfall', 80);
        $this->actingAs($owner)->postJson('/crm/e02/reconcile-cancellations')->assertOk()->assertJsonPath('data.reversed', 0);

        $this->assertSame(0, $this->balance($customerId));
        $this->assertSame(1, DB::table('loyalty_transactions')->where('kind', 'reverse')->count());
        $this->assertStringContainsString('thiếu 80 điểm', (string) DB::table('loyalty_transactions')->where('kind', 'reverse')->value('note'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'loyalty.points.reversed_cancel', 'subject_id' => $orderId]);
        $this->assertBalanceMatchesLedger($customerId);
    }

    /**
     * E02.12: hết hạn theo lô FIFO, ghi ledger expire, không xóa lịch sử, chạy lại không trừ thêm.
     */
    public function test_points_expire_per_lot_fifo_without_deleting_history(): void
    {
        $owner = $this->makeStaff('owner');
        $customerId = $this->customer();
        $adjust = fn (string $direction, int $points) => $this->actingAs($owner)->postJson('/crm/e02/members/'.$customerId.'/adjust', [
            'direction' => $direction, 'points' => $points, 'reason' => 'Dữ liệu kiểm thử hết hạn', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->travelTo(now()->setDate(2025, 1, 10));
        $adjust('add', 100);
        $this->travelTo(now()->setDate(2025, 6, 10));
        $adjust('add', 50);
        $this->travelTo(now()->setDate(2025, 7, 10));
        $adjust('subtract', 30);

        $this->travelTo(now()->setDate(2026, 2, 1));
        $this->actingAs($owner)->postJson('/crm/e02/expire', ['valid_months' => 0])->assertStatus(422);
        $this->actingAs($owner)->postJson('/crm/e02/expire', ['valid_months' => 12])->assertOk()
            ->assertJsonPath('data.points', 70)->assertJsonPath('data.transactions', 1);
        $this->actingAs($owner)->postJson('/crm/e02/expire', ['valid_months' => 12])->assertOk()->assertJsonPath('data.points', 0);

        $this->assertSame(50, $this->balance($customerId));
        $this->assertSame(4, DB::table('loyalty_transactions')->where('customer_id', $customerId)->count());
        $this->assertDatabaseHas('loyalty_transactions', ['kind' => 'expire', 'points' => -70]);
        $this->assertBalanceMatchesLedger($customerId);
    }

    /**
     * E02.18, E02.19: thưởng sinh nhật một lần mỗi năm; thưởng sự kiện một lần mỗi khách và có giới hạn người nhận.
     */
    public function test_birthday_and_event_bonuses_are_granted_once_within_limits(): void
    {
        $owner = $this->makeStaff('owner');
        $birthdayToday = $this->customer('Khách Sinh Nhật', ['birthday' => '1995-12-07']);
        $birthdayLater = $this->customer('Khách Cuối Tháng', ['birthday' => '1990-12-25']);
        $other = $this->customer('Khách Tháng Khác', ['birthday' => '1990-03-01']);
        $merged = $this->customer('Khách Đã Gộp', ['birthday' => '1990-12-07', 'merged_into_id' => $other]);

        $this->actingAs($owner)->postJson('/crm/e02/bonus/birthday', ['points' => 20, 'mode' => 'day', 'date' => '2026-12-07'])
            ->assertOk()->assertJsonPath('data.granted', 1);
        $this->actingAs($owner)->postJson('/crm/e02/bonus/birthday', ['points' => 20, 'mode' => 'month', 'date' => '2026-12-20'])
            ->assertOk()->assertJsonPath('data.granted', 1)->assertJsonPath('data.skipped', 1);
        $this->assertSame(20, $this->balance($birthdayToday));
        $this->assertSame(20, $this->balance($birthdayLater));
        $this->assertSame(0, $this->balance($other));
        $this->assertSame(0, $this->balance($merged));

        $event = fn (array $ids, string $key) => $this->actingAs($owner)->postJson('/crm/e02/bonus/event', [
            'event_code' => 'KHAI-TRUONG', 'event_name' => 'Khai trương cơ sở mới', 'points' => 30,
            'customer_ids' => $ids, 'max_recipients' => 2, 'request_key' => $key,
        ]);
        $event([$birthdayToday, $birthdayLater, $other], (string) Str::uuid())->assertCreated()
            ->assertJsonPath('data.granted', 2)->assertJsonPath('data.over_limit', 1);
        $event([$birthdayToday, $other], (string) Str::uuid())->assertCreated()
            ->assertJsonPath('data.granted', 0)->assertJsonPath('data.duplicate', 1)->assertJsonPath('data.over_limit', 1);
        $this->assertSame(50, $this->balance($birthdayToday));
        $this->assertSame(0, $this->balance($other));
        foreach ([$birthdayToday, $birthdayLater, $other] as $customerId) {
            $this->assertBalanceMatchesLedger($customerId);
        }
    }
}
