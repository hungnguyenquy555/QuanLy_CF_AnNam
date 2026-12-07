<?php

namespace Tests\Feature\E04;

use App\Domains\Shared\PaymentService;
use App\Support\OrderLedger;
use App\Support\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class E04ConcurrencyAndRbacTest extends TestCase
{
    use E04TestHelpers;
    use RefreshDatabase;

    /**
     * Nghiệm thu SRS E04: Hai đơn tranh voucher 1 lượt -> chỉ 1 đơn giữ được, đơn sau bị chặn;
     * thanh toán thất bại -> giải phóng hold cho đơn khác dùng và chốt redemption đúng 1 lần.
     */
    public function test_srs_acceptance_two_orders_compete_for_single_use_voucher_and_release_on_payment_failure(): void
    {
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');

        $this->actingAs($owner)->postJson('/crm/e04', [
            'code' => 'ONLYONE',
            'name' => 'Voucher 1 lượt duy nhất',
            'type' => 'fixed',
            'value' => 25_000,
            'min_order' => 50_000,
            'usage_limit' => 1,
            'per_customer_limit' => 1,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $c1 = $this->makeCustomer('Khách A');
        $c2 = $this->makeCustomer('Khách B');
        $c3 = $this->makeCustomer('Khách C');

        $order1 = $this->makeOpenOrder($c1, 100_000);
        $order2 = $this->makeOpenOrder($c2, 100_000);
        $order3 = $this->makeOpenOrder($c3, 100_000);

        // Đơn 1 giữ được voucher (200)
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/hold', [
            'code' => 'ONLYONE',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.discount', 25_000);

        // Đơn 2 kiểm tra hoặc tranh giữ voucher cùng lúc -> bị chặn 409
        $this->actingAs($cashier)->postJson('/crm/e04/validate', [
            'code' => 'ONLYONE',
            'order_id' => $order2,
        ])->assertStatus(409);

        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order2.'/hold', [
            'code' => 'ONLYONE',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);

        // Thanh toán đơn 1 thất bại -> giải phóng giữ chỗ
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/release', [
            'reason' => 'Thanh toán chuyển khoản thất bại',
        ])->assertOk()->assertJsonPath('data.released', true);

        $this->assertNull(DB::table('orders')->where('id', $order1)->value('voucher_id'));
        $this->assertSame(0, (int) DB::table('orders')->where('id', $order1)->value('discount_amount'));

        // Sau khi đơn 1 giải phóng, đơn 2 giữ được và chốt thanh toán thành công
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order2.'/hold', [
            'code' => 'ONLYONE',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.discount', 25_000);

        $commitKey = (string) Str::uuid();
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order2.'/commit', [
            'request_key' => $commitKey,
        ])->assertOk()->assertJsonPath('data.discount_amount', 25_000);

        // Gọi lại commit (idempotency) -> không ghi thêm dòng voucher_redemptions
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order2.'/commit', [
            'request_key' => $commitKey,
        ])->assertOk();
        $this->assertSame(1, DB::table('voucher_redemptions')->count());

        // Đơn 3 không thể giữ voucher đã chốt hết lượt
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order3.'/hold', [
            'code' => 'ONLYONE',
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);
    }

    /**
     * E04.14: Hủy / hoàn toàn phần đơn kiểm tra chính xác cờ restore_on_cancel = true vs false,
     * giữ bất biến voucher_redemptions, chống chạy lặp khôi phục 2 lần và không khôi phục khi hoàn một phần.
     */
    public function test_cancel_and_full_refund_respects_restore_on_cancel_policy_and_is_idempotent(): void
    {
        $owner = $this->makeStaff('owner');
        $cashier = $this->makeStaff('cashier');

        // A. restore_on_cancel = true
        $this->actingAs($owner)->postJson('/crm/e04', [
            'code' => 'RESTOREYES',
            'name' => 'Cho phép khôi phục khi hủy/hoàn',
            'type' => 'fixed',
            'value' => 20_000,
            'usage_limit' => 1,
            'per_customer_limit' => 1,
            'restore_on_cancel' => true,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $c1 = $this->makeCustomer('Khách Hoàn Đơn');
        $order1 = $this->makeOpenOrder($c1, 100_000);
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/hold', ['code' => 'RESTOREYES'])->assertOk();
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/commit', ['request_key' => (string) Str::uuid()])->assertOk();

        // Thanh toán 80k và hoàn tiền một phần 30k khi đơn chưa hủy -> KHÔNG khôi phục
        DB::table('payments')->insert([
            'order_id' => $order1, 'user_id' => $cashier->id, 'method' => 'transfer',
            'amount' => 80_000, 'request_key' => (string) Str::uuid(), 'status' => 'succeeded',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::transaction(fn () => OrderLedger::tryComplete($order1));
        PaymentService::recordRefund($order1, [
            'method' => 'transfer', 'amount' => 30_000, 'reason' => 'Hoàn một phần', 'request_key' => (string) Str::uuid(),
        ], $owner->id);

        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/cancel-handle', [
            'event_type' => 'refund',
            'reason' => 'Hoàn tiền một phần',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.restored', false);

        // Hoàn phần còn lại 50k (hoàn toàn phần) -> khôi phục lượt
        PaymentService::recordRefund($order1, [
            'method' => 'transfer', 'amount' => 50_000, 'reason' => 'Hoàn phần còn lại', 'request_key' => (string) Str::uuid(),
        ], $owner->id);

        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/cancel-handle', [
            'event_type' => 'full_refund',
            'reason' => 'Khách trả toàn bộ đơn',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.restored', true);

        // Chạy lặp lại với request_key MỚI -> tuyệt đối không cộng lượt lần 2
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order1.'/cancel-handle', [
            'event_type' => 'full_refund',
            'reason' => 'Gọi lặp khôi phục',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.action', 'already_handled');

        // Bảng voucher_redemptions bất biến vẫn giữ dòng lịch sử của đơn 1
        $this->assertSame(1, DB::table('voucher_redemptions')->where('order_id', $order1)->count());
        // Tổng usage_limit được bù thành 2 (1 đã redeem cũ + 1 còn lại), không tăng lên 3
        $this->assertSame(2, (int) DB::table('marketing_vouchers')->where('code', 'RESTOREYES')->value('usage_limit'));

        // Cùng khách C1 dùng lại được mã RESTOREYES trên đơn 2 (và tương thích App\Support\Voucher)
        $this->assertTrue(Voucher::validateCode('RESTOREYES', 100_000, $c1)['ok']);
        $order2 = $this->makeOpenOrder($c1, 100_000);
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order2.'/hold', ['code' => 'RESTOREYES'])->assertOk();
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order2.'/commit', ['request_key' => (string) Str::uuid()])->assertOk();

        // B. restore_on_cancel = false
        $this->actingAs($owner)->postJson('/crm/e04', [
            'code' => 'RESTORENO',
            'name' => 'Không khôi phục khi hủy/hoàn',
            'type' => 'fixed',
            'value' => 20_000,
            'usage_limit' => 1,
            'per_customer_limit' => 1,
            'restore_on_cancel' => false,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $c2 = $this->makeCustomer('Khách Hủy Không Khôi Phục');
        $order3 = $this->makeOpenOrder($c2, 100_000);
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order3.'/hold', ['code' => 'RESTORENO'])->assertOk();
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order3.'/commit', ['request_key' => (string) Str::uuid()])->assertOk();

        DB::table('orders')->where('id', $order3)->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order3.'/cancel-handle', [
            'event_type' => 'cancel',
            'reason' => 'Hủy đơn sau khi đã xác nhận thanh toán',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.restored', false);

        // Không được dùng lại mã RESTORENO
        $c3 = $this->makeCustomer('Khách Khác');
        $order4 = $this->makeOpenOrder($c3, 100_000);
        $this->actingAs($cashier)->postJson('/crm/e04/orders/'.$order4.'/hold', ['code' => 'RESTORENO'])->assertStatus(409);
        $this->assertFalse(Voucher::validateCode('RESTORENO', 100_000, $c3)['ok']);
    }

    /**
     * BR-05: Kiểm tra đầy đủ ma trận phân quyền trên server (403) cho tất cả 8 vai trò.
     */
    public function test_server_side_rbac_matrix_enforces_403_across_all_roles(): void
    {
        $owner = $this->makeStaff('owner');
        $marketing = $this->makeStaff('marketing');
        $manager = $this->makeStaff('manager');
        $cashier = $this->makeStaff('cashier');
        $waiter = $this->makeStaff('waiter');
        $barista = $this->makeStaff('barista');
        $warehouse = $this->makeStaff('warehouse');
        $accountant = $this->makeStaff('accountant');

        $voucherId = (int) $this->actingAs($owner)->postJson('/crm/e04', [
            'code' => 'RBAC10',
            'name' => 'Voucher kiểm tra quyền',
            'type' => 'fixed',
            'value' => 10_000,
            'usage_limit' => 10,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');

        $c1 = $this->makeCustomer('Khách RBAC');
        $orderId = $this->makeOpenOrder($c1, 80_000);

        // 1. Quyền XEM (index, show, stats, unused): owner, marketing, manager -> 200; còn lại -> 403
        foreach ([$owner, $marketing, $manager] as $allowedReader) {
            $this->actingAs($allowedReader)->getJson('/crm/e04')->assertOk();
            $this->actingAs($allowedReader)->getJson('/crm/e04/'.$voucherId)->assertOk();
            $this->actingAs($allowedReader)->getJson('/crm/e04/stats')->assertOk();
            $this->actingAs($allowedReader)->getJson('/crm/e04/unused')->assertOk();
        }
        foreach ([$cashier, $waiter, $barista, $warehouse, $accountant] as $deniedReader) {
            $this->actingAs($deniedReader)->getJson('/crm/e04')->assertForbidden();
            $this->actingAs($deniedReader)->getJson('/crm/e04/'.$voucherId)->assertForbidden();
            $this->actingAs($deniedReader)->getJson('/crm/e04/stats')->assertForbidden();
            $this->actingAs($deniedReader)->getJson('/crm/e04/unused')->assertForbidden();
        }

        // 2. Quyền TẠO / SỬA / PHÁT HÀNH / THU HỒI: CHỈ owner & marketing -> OK; manager & các vai trò khác -> 403
        foreach ([$manager, $cashier, $waiter, $barista, $warehouse, $accountant] as $deniedManager) {
            $this->actingAs($deniedManager)->get('/crm/e04/create')->assertForbidden();
            $this->actingAs($deniedManager)->postJson('/crm/e04', [
                'code' => 'NOPE'.Str::random(4), 'name' => 'No', 'type' => 'fixed', 'value' => 5_000, 'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($deniedManager)->postJson('/crm/e04/batch', [
                'prefix' => 'NO', 'quantity' => 2, 'name' => 'No', 'type' => 'fixed', 'value' => 5_000, 'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($deniedManager)->putJson('/crm/e04/'.$voucherId, [
                'name' => 'Hack', 'type' => 'fixed', 'value' => 5_000,
            ])->assertForbidden();
            $this->actingAs($deniedManager)->postJson('/crm/e04/auto-issue', [
                'trigger' => 'first_order', 'type' => 'fixed', 'value' => 5_000, 'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($deniedManager)->postJson('/crm/e04/'.$voucherId.'/revoke', [
                'reason' => 'Không đủ quyền',
            ])->assertForbidden();
        }

        // 3. Quyền ÁP DỤNG TRÊN ĐƠN (validate, hold, commit, release, cancel-handle): owner, marketing, cashier, manager -> OK; waiter, barista, warehouse, accountant -> 403
        foreach ([$owner, $marketing, $cashier, $manager] as $allowedOrderActor) {
            $this->actingAs($allowedOrderActor)->postJson('/crm/e04/validate', [
                'code' => 'RBAC10',
                'subtotal' => 80_000,
            ])->assertOk();
        }
        foreach ([$waiter, $barista, $warehouse, $accountant] as $deniedOrderActor) {
            $this->actingAs($deniedOrderActor)->postJson('/crm/e04/validate', [
                'code' => 'RBAC10',
                'subtotal' => 80_000,
            ])->assertForbidden();
            $this->actingAs($deniedOrderActor)->postJson('/crm/e04/orders/'.$orderId.'/hold', [
                'code' => 'RBAC10',
            ])->assertForbidden();
            $this->actingAs($deniedOrderActor)->postJson('/crm/e04/orders/'.$orderId.'/commit', [
                'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($deniedOrderActor)->postJson('/crm/e04/orders/'.$orderId.'/release', [
                'reason' => 'Thử giải phóng trái phép',
            ])->assertForbidden();
            $this->actingAs($deniedOrderActor)->postJson('/crm/e04/orders/'.$orderId.'/cancel-handle', [
                'event_type' => 'cancel',
                'reason' => 'Thử khôi phục trái phép',
                'request_key' => (string) Str::uuid(),
            ])->assertForbidden();
        }
    }
}
