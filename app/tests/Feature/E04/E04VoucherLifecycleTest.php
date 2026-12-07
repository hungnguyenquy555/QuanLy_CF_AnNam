<?php

namespace Tests\Feature\E04;

use App\Support\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class E04VoucherLifecycleTest extends TestCase
{
    use E04TestHelpers;
    use RefreshDatabase;

    /**
     * E04.01, E04.03–E04.08: Tạo voucher đơn lẻ, kiểm tra validation số nguyên, múi giờ, idempotency và audit.
     */
    public function test_create_single_voucher_with_validation_idempotency_and_timezone(): void
    {
        $marketing = $this->makeStaff('marketing');

        $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'BADFLOAT',
            'name' => 'Lỗi số thập phân',
            'type' => 'fixed',
            'value' => 10.5,
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonValidationErrors('value');

        $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'OVERPCT',
            'name' => 'Quá 100%',
            'type' => 'percent',
            'value' => 101,
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $key = (string) Str::uuid();
        $payload = [
            'code' => 'annam20',
            'name' => 'Giảm 20% cuối tuần',
            'type' => 'percent',
            'value' => 20,
            'max_discount' => 15_000,
            'min_order' => 50_000,
            'usage_limit' => 10,
            'per_customer_limit' => 2,
            'starts_at' => '2026-01-01',
            'expires_at' => '2030-12-31',
            'restore_on_cancel' => true,
            'request_key' => $key,
        ];

        $created = $this->actingAs($marketing)->postJson('/crm/e04', $payload)
            ->assertCreated()
            ->assertJsonPath('data.code', 'ANNAM20');

        $voucherId = (int) $created->json('data.resource_id');

        // Gửi lại cùng request_key + cùng payload -> replay 200, không tạo trùng
        $this->actingAs($marketing)->postJson('/crm/e04', $payload)->assertOk();
        // Cùng request_key + khác payload -> 409
        $this->actingAs($marketing)->postJson('/crm/e04', ['value' => 25] + $payload)->assertStatus(409);
        // Khác request_key + trùng code (không phân biệt hoa thường) -> 422
        $this->actingAs($marketing)->postJson('/crm/e04', ['code' => 'AnNam20', 'request_key' => (string) Str::uuid()] + $payload)
            ->assertStatus(422);

        $this->assertSame(1, DB::table('marketing_vouchers')->count());
        $voucher = DB::table('marketing_vouchers')->find($voucherId);
        $this->assertSame('ANNAM20', $voucher->code);
        $this->assertSame(15_000, (int) $voucher->max_discount);
        $this->assertSame(50_000, (int) $voucher->min_order);
        $this->assertSame(10, (int) $voucher->usage_limit);
        $this->assertSame(2, (int) $voucher->per_customer_limit);
        $this->assertTrue((bool) $voucher->restore_on_cancel);
        $this->assertDatabaseHas('audit_logs', ['action' => 'e04.voucher.created', 'subject_id' => $voucherId]);

        $this->actingAs($marketing)->get('/crm/e04')->assertOk()->assertSee('ANNAM20');
        $this->actingAs($marketing)->get('/crm/e04/create')->assertOk()->assertSee('Tạo 1 mã voucher');
        $this->actingAs($marketing)->get('/crm/e04/'.$voucherId)->assertOk()->assertSee('ANNAM20');
    }

    /**
     * E04.02: Phát hành hàng loạt mã không trùng trong transaction với idempotency.
     */
    public function test_batch_create_vouchers_is_atomic_unique_and_idempotent(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)->postJson('/crm/e04/batch', [
            'prefix' => 'TET26',
            'quantity' => 201,
            'name' => 'Quá giới hạn',
            'type' => 'fixed',
            'value' => 10_000,
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $key = (string) Str::uuid();
        $payload = [
            'prefix' => 'tet26',
            'quantity' => 15,
            'code_length' => 8,
            'name' => 'Lì xì Tết 2026',
            'type' => 'fixed',
            'value' => 20_000,
            'min_order' => 60_000,
            'usage_limit' => 1,
            'request_key' => $key,
        ];

        $res = $this->actingAs($owner)->postJson('/crm/e04/batch', $payload)
            ->assertCreated()
            ->assertJsonPath('data.quantity', 15);

        $codes = $res->json('data.codes');
        $this->assertCount(15, $codes);
        $this->assertCount(15, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertStringStartsWith('TET26-', $code);
        }

        // Replay trả về 200 và không sinh thêm dòng
        $this->actingAs($owner)->postJson('/crm/e04/batch', $payload)->assertOk();
        $this->assertSame(15, DB::table('marketing_vouchers')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'e04.voucher.batch_created']);
    }

    /**
     * Sửa quy tắc voucher: cho sửa khi chưa dùng, khóa đổi giá trị sau khi đã giữ chỗ/sử dụng nhưng vẫn cho gia hạn.
     */
    public function test_update_voucher_locks_discount_rules_after_use_and_logs_flat_diff(): void
    {
        $owner = $this->makeStaff('owner');
        $id = (int) $this->actingAs($owner)->postJson('/crm/e04', [
            'code' => 'EDIT10',
            'name' => 'Ưu đãi 10k',
            'type' => 'fixed',
            'value' => 10_000,
            'usage_limit' => 2,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');

        $this->actingAs($owner)->putJson('/crm/e04/'.$id, [
            'name' => 'Ưu đãi 15k',
            'type' => 'fixed',
            'value' => 15_000,
            'usage_limit' => 3,
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'e04.voucher.updated', 'subject_id' => $id]);

        // Giữ chỗ trên đơn đang mở
        $c1 = $this->makeCustomer('Khách Giữ');
        $orderId = $this->makeOpenOrder($c1, 100_000);
        $this->actingAs($owner)->postJson('/crm/e04/orders/'.$orderId.'/hold', ['code' => 'EDIT10'])->assertOk();

        // Đổi giá trị giảm sau khi đã giữ chỗ -> 409
        $this->actingAs($owner)->putJson('/crm/e04/'.$id, [
            'name' => 'Ưu đãi 20k',
            'type' => 'fixed',
            'value' => 20_000,
            'usage_limit' => 3,
        ])->assertStatus(409);

        // Gia hạn / tăng tổng lượt vẫn thành công
        $this->actingAs($owner)->putJson('/crm/e04/'.$id, [
            'name' => 'Ưu đãi 15k mở rộng',
            'type' => 'fixed',
            'value' => 15_000,
            'usage_limit' => 5,
            'expires_at' => '2031-01-31 23:59:59',
        ])->assertOk();
        $this->assertSame(5, (int) DB::table('marketing_vouchers')->where('id', $id)->value('usage_limit'));
    }

    /**
     * E04.04, E04.09, E04.10, E04.12: Tương thích tuyệt đối App\Support\Voucher::validateCode() & calculate(),
     * chặn gán cho khách đã gộp, chặn khách sai/khách ngoài nhóm và tính đúng trần max_discount.
     */
    public function test_compatibility_with_support_voucher_for_customer_segment_merged_and_max_discount(): void
    {
        $marketing = $this->makeStaff('marketing');
        $c1 = $this->makeCustomer('Khách Một');
        $c2 = $this->makeCustomer('Khách Hai');
        $mergedCustomer = $this->makeCustomer('Khách Đã Gộp', ['merged_into_id' => $c1]);

        // Chặn gán cho hồ sơ đã hợp nhất
        $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'MERGEDERR',
            'name' => 'Lỗi gán merged',
            'type' => 'fixed',
            'value' => 10_000,
            'assigned_customer_id' => $mergedCustomer,
            'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        // Voucher cá nhân có trần max_discount
        $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'VIPONLY',
            'name' => 'Riêng khách 1',
            'type' => 'percent',
            'value' => 25,
            'max_discount' => 18_000,
            'min_order' => 50_000,
            'assigned_customer_id' => $c1,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        // Kiểm tra tương thích trực tiếp App\Support\Voucher::validateCode()
        $supportOk = Voucher::validateCode('VIPONLY', 100_000, $c1);
        $this->assertTrue($supportOk['ok']);
        $this->assertSame(18_000, $supportOk['discount']);
        $this->assertFalse(Voucher::validateCode('VIPONLY', 100_000, $c2)['ok']);
        $this->assertFalse(Voucher::validateCode('VIPONLY', 100_000, null)['ok']);

        // E04 validate API cho kết quả khớp
        $this->actingAs($marketing)->postJson('/crm/e04/validate', [
            'code' => 'VIPONLY',
            'subtotal' => 100_000,
            'customer_id' => $c1,
        ])->assertOk()->assertJsonPath('data.discount', 18_000);

        $this->actingAs($marketing)->postJson('/crm/e04/validate', [
            'code' => 'VIPONLY',
            'subtotal' => 100_000,
            'customer_id' => $c2,
        ])->assertStatus(422);

        $this->actingAs($marketing)->postJson('/crm/e04/validate', [
            'code' => 'VIPONLY',
            'subtotal' => 100_000,
        ])->assertStatus(422);

        // Voucher gán nhóm khách hàng
        $segmentId = $this->makeSegment('Nhóm Vàng', [$c1]);
        $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'SEGVANG',
            'name' => 'Ưu đãi nhóm Vàng',
            'type' => 'fixed',
            'value' => 12_000,
            'assigned_segment_id' => $segmentId,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $this->assertTrue(Voucher::validateCode('SEGVANG', 50_000, $c1)['ok']);
        $this->assertFalse(Voucher::validateCode('SEGVANG', 50_000, $c2)['ok']);

        $this->actingAs($marketing)->postJson('/crm/e04/validate', [
            'code' => 'SEGVANG',
            'subtotal' => 50_000,
            'customer_id' => $c1,
        ])->assertOk()->assertJsonPath('data.discount', 12_000);

        $this->actingAs($marketing)->postJson('/crm/e04/validate', [
            'code' => 'SEGVANG',
            'subtotal' => 50_000,
            'customer_id' => $c2,
        ])->assertStatus(422);

        // Hồ sơ đã hợp nhất không được dùng voucher
        $this->actingAs($marketing)->postJson('/crm/e04/validate', [
            'code' => 'SEGVANG',
            'subtotal' => 50_000,
            'customer_id' => $mergedCustomer,
        ])->assertStatus(422);
    }

    /**
     * E04.11: Phát hành tự động theo trigger (first_order, birthday, segment), chống phát trùng cho cùng khách & trigger.
     */
    public function test_auto_issue_by_triggers_prevents_duplicates_per_customer_and_trigger(): void
    {
        $marketing = $this->makeStaff('marketing');
        $newCustomer = $this->makeCustomer('Khách Mới', ['birthday' => '1995-05-15']);
        $repeatCustomer = $this->makeCustomer('Khách Cũ', ['birthday' => '1990-08-20']);
        $this->makeCompletedOrder($repeatCustomer, 50_000, $marketing->id);
        $this->makeCompletedOrder($repeatCustomer, 60_000, $marketing->id);

        // 1. Trigger first_order -> chỉ cấp cho khách mới
        $this->actingAs($marketing)->postJson('/crm/e04/auto-issue', [
            'trigger' => 'first_order',
            'type' => 'fixed',
            'value' => 15_000,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.issued', 1)
            ->assertJsonPath('data.ineligible', 1);

        // Gọi lại với request_key MỚI -> chống phát trùng 2 lần cho cùng khách & trigger!
        $this->actingAs($marketing)->postJson('/crm/e04/auto-issue', [
            'trigger' => 'first_order',
            'type' => 'fixed',
            'value' => 15_000,
            'request_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.issued', 0)
            ->assertJsonPath('data.skipped_duplicate', 1);

        // 2. Trigger birthday theo ngày 2026-05-15
        $this->actingAs($marketing)->postJson('/crm/e04/auto-issue', [
            'trigger' => 'birthday',
            'type' => 'percent',
            'value' => 20,
            'max_discount' => 30_000,
            'date' => '2026-05-15',
            'mode' => 'day',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.issued', 1);

        $this->actingAs($marketing)->postJson('/crm/e04/auto-issue', [
            'trigger' => 'birthday',
            'type' => 'percent',
            'value' => 20,
            'max_discount' => 30_000,
            'date' => '2026-05-15',
            'mode' => 'day',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.issued', 0)
            ->assertJsonPath('data.skipped_duplicate', 1);

        // 3. Trigger segment
        $segmentId = $this->makeSegment('Nhóm Sinh Nhật', [$newCustomer, $repeatCustomer]);
        $this->actingAs($marketing)->postJson('/crm/e04/auto-issue', [
            'trigger' => 'segment',
            'segment_id' => $segmentId,
            'type' => 'fixed',
            'value' => 10_000,
            'campaign_tag' => 'DEC26',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.issued', 2);

        $this->actingAs($marketing)->postJson('/crm/e04/auto-issue', [
            'trigger' => 'segment',
            'segment_id' => $segmentId,
            'type' => 'fixed',
            'value' => 10_000,
            'campaign_tag' => 'DEC26',
            'request_key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.issued', 0)
            ->assertJsonPath('data.skipped_duplicate', 2);

        $this->assertSame(4, DB::table('marketing_vouchers')->count());
        $this->assertSame(3, DB::table('marketing_vouchers')->where('assigned_customer_id', $newCustomer)->count());
        $this->assertSame(1, DB::table('marketing_vouchers')->where('assigned_customer_id', $repeatCustomer)->count());
    }

    /**
     * E04.13: Thu hồi voucher vô hiệu mọi lượt chưa dùng nhưng giữ nguyên hoàn toàn đơn & lịch sử redemption cũ.
     */
    public function test_revoke_voucher_blocks_new_uses_while_preserving_old_orders_and_redemptions(): void
    {
        $marketing = $this->makeStaff('marketing');
        $c1 = $this->makeCustomer('Khách Đã Dùng');
        $c2 = $this->makeCustomer('Khách Sau Thu Hồi');

        $voucherId = (int) $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'STOP50',
            'name' => 'Giảm 20k',
            'type' => 'fixed',
            'value' => 20_000,
            'usage_limit' => 5,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');

        $order1 = $this->makeOpenOrder($c1, 80_000);
        $this->actingAs($marketing)->postJson('/crm/e04/orders/'.$order1.'/hold', ['code' => 'STOP50'])->assertOk();
        $this->actingAs($marketing)->postJson('/crm/e04/orders/'.$order1.'/commit', [
            'request_key' => (string) Str::uuid(),
        ])->assertOk();

        $this->actingAs($marketing)->postJson('/crm/e04/'.$voucherId.'/revoke', [
            'reason' => 'Ngừng chiến dịch sớm',
        ])->assertOk();

        $this->assertFalse((bool) DB::table('marketing_vouchers')->where('id', $voucherId)->value('active'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'e04.voucher.revoked',
            'subject_id' => $voucherId,
            'reason' => 'Ngừng chiến dịch sớm',
        ]);

        // Đơn mới không thể kiểm tra/giữ chỗ voucher đã thu hồi
        $order2 = $this->makeOpenOrder($c2, 80_000);
        $this->actingAs($marketing)->postJson('/crm/e04/orders/'.$order2.'/hold', ['code' => 'STOP50'])->assertStatus(422);

        // Đơn cũ & lịch sử redemption được giữ nguyên vẹn
        $this->assertDatabaseHas('orders', [
            'id' => $order1,
            'voucher_id' => $voucherId,
            'voucher_code' => 'STOP50',
            'voucher_discount' => 20_000,
        ]);
        $this->assertDatabaseHas('voucher_redemptions', [
            'voucher_id' => $voucherId,
            'order_id' => $order1,
            'discount_amount' => 20_000,
        ]);
    }

    /**
     * E04.15–E04.17: Lịch sử sử dụng, thống kê tỷ lệ sử dụng bằng basis points (trống -> "Chưa có dữ liệu")
     * và danh sách voucher chưa sử dụng / sắp hết hạn.
     */
    public function test_stats_history_and_unused_expiring_list_with_empty_state_and_basis_points(): void
    {
        $marketing = $this->makeStaff('marketing');

        // Trạng thái rỗng hiển thị "Chưa có dữ liệu"
        $this->actingAs($marketing)->get('/crm/e04/stats')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($marketing)->getJson('/crm/e04/stats')->assertOk()
            ->assertJsonPath('summary.usage_rate_label', 'Chưa có dữ liệu')
            ->assertJsonPath('summary.usage_rate_bps', null);

        $c1 = $this->makeCustomer('Nguyễn Văn An');
        $voucherUsedId = (int) $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => 'STAT4',
            'name' => 'Voucher thống kê',
            'type' => 'fixed',
            'value' => 10_000,
            'usage_limit' => 4,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');

        $expiringCode = 'SOON2';
        $this->actingAs($marketing)->postJson('/crm/e04', [
            'code' => $expiringCode,
            'name' => 'Voucher sắp hết hạn',
            'type' => 'fixed',
            'value' => 5_000,
            'usage_limit' => 4,
            'expires_at' => now('Asia/Ho_Chi_Minh')->addDays(2)->format('Y-m-d H:i:s'),
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();

        $order1 = $this->makeOpenOrder($c1, 50_000);
        $this->actingAs($marketing)->postJson('/crm/e04/orders/'.$order1.'/hold', ['code' => 'STAT4'])->assertOk();
        $this->actingAs($marketing)->postJson('/crm/e04/orders/'.$order1.'/commit', [
            'request_key' => (string) Str::uuid(),
        ])->assertOk();

        // 1 lượt dùng / (4 + 4 = 8 lượt giới hạn) = 1250 bps = 12.50%
        $statsRes = $this->actingAs($marketing)->getJson('/crm/e04/stats?code=STAT4')->assertOk();
        $statsRes->assertJsonPath('summary.period_redeemed_count', 1)
            ->assertJsonPath('summary.period_discount_amount', 10_000)
            ->assertJsonPath('summary.usage_rate_bps', 1250)
            ->assertJsonPath('summary.usage_rate_label', '12.50%')
            ->assertJsonCount(1, 'history');

        // Chi tiết voucher STAT4 có tỷ lệ riêng 1/4 = 25.00%
        $this->actingAs($marketing)->getJson('/crm/e04/'.$voucherUsedId)->assertOk()
            ->assertJsonPath('data.voucher.usage_rate_bps', 2500)
            ->assertJsonPath('data.voucher.usage_rate_label', '25.00%');

        // Danh sách chưa dùng / sắp hết hạn trả về SOON2
        $this->actingAs($marketing)->getJson('/crm/e04/unused?mode=expiring&days=7')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', $expiringCode);

        $this->actingAs($marketing)->get('/crm/e04/unused')->assertOk()->assertSee($expiringCode);
    }
}
