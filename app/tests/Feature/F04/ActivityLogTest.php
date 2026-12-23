<?php

namespace Tests\Feature\F04;

use App\Domains\System\Services\F04_Audit\AuditDetails;
use App\Domains\System\Services\F04_Audit\AuditNames;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function codes(): array
    {
        return [
            'older screen' => ['order.paid', 'Thu tiền'],
            'sentence of its own' => ['shift.handover', 'Bàn giao ca'],
            'subject and verb' => ['d04.combo.deleted', 'Xóa combo'],
            'joined by underscores' => ['d10.debt_payment_recorded', 'Ghi lần trả nợ'],
            'longer subject' => ['purchase.receipt_posted', 'Ghi sổ phiếu nhập hàng'],
            'meaning of one module' => ['d08.category_created', 'Tạo nhóm thu chi'],
            'same word elsewhere' => ['category.created', 'Tạo nhóm món'],
            'older name under a module code' => ['c08.delivery.failed', 'Giao hàng không thành công'],
            'sign-in history name' => ['f01.session_revoked', 'Thu hồi phiên từ xa'],
            'no name yet' => ['rocket.launched', 'rocket.launched'],
        ];
    }

    #[DataProvider('codes')]
    public function test_an_activity_is_named_in_vietnamese(string $code, string $name): void
    {
        $this->assertSame($name, AuditNames::action($code));
    }

    /**
     * @return array<string, array{string, array<string, mixed>|null, string}>
     */
    public static function notes(): array
    {
        return [
            'nothing noted' => ['auth.logout', null, ''],
            'money and way of paying' => ['order.paid', ['method' => 'cash', 'amount' => 25000, 'tendered' => 50000, 'change' => 25000], 'Cách trả: Tiền mặt · Số tiền: 25.000 ₫ · Khách đưa: 50.000 ₫ · Tiền thối: 25.000 ₫'],
            'empty fields are left out' => ['order.paid', ['method' => 'transfer', 'amount' => 123000, 'tendered' => null], 'Cách trả: Chuyển khoản · Số tiền: 123.000 ₫'],
            'discount in percent' => ['order.discounted', ['from' => 0, 'to' => 29900, 'type' => 'percent', 'value' => 10], 'Đổi: 0 ₫ → 29.900 ₫ · Loại: Theo phần trăm · Mức giảm: 10%'],
            'role' => ['user.role_changed', ['from' => 'barista', 'to' => 'owner'], 'Đổi: Pha chế → Chủ quán'],
            'stored in thousandths' => ['recipe.updated', ['ingredient_id' => 2, 'from' => 50000, 'to' => 23400], 'Đổi: 50 → 23,4 · Nguyên liệu: #2'],
            'a new name keeps the old one' => ['product.updated', ['name' => 'Nâu lắc', 'changes' => ['name' => ['from' => 'Nâu', 'to' => 'Nâu lắc']]], 'Tên: Nâu lắc · Tên: Nâu → Nâu lắc'],
            'date and answer' => ['d06.checked_in', ['work_date' => '2026-12-16', 'late_minutes' => 7, 'demo' => false], 'Ngày làm: 16/12/2026 · Đi muộn: 7 phút · Đăng nhập thử: không'],
            'field without a name stays visible' => ['rocket.launched', ['fuel_left' => 3], 'fuel_left: 3'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    #[DataProvider('notes')]
    public function test_what_was_noted_is_told_in_vietnamese(string $code, ?array $details, string $text): void
    {
        $this->assertSame($text, AuditDetails::text($code, $details));
    }

    public function test_the_owner_reads_names_and_filters_by_kind_of_activity(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_confirmed_at' => now()]);
        foreach ([['d04.combo.deleted', 'combo_deal', 5], ['d08.voucher_deleted', 'finance_voucher', 6], ['shift.opened', 'cash_shift', 7]] as [$action, $type, $id]) {
            DB::table('audit_logs')->insert(['user_id' => $owner->id, 'action' => $action, 'subject_type' => $type, 'subject_id' => $id, 'details' => '{"opening_cash":500000}', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($owner)->get(route('admin.audit-logs'))->assertOk()
            ->assertSeeText(['Xóa combo', 'Combo #5', 'Xóa phiếu thu chi', 'Phiếu thu chi #6', 'Mở ca', 'Ca bán #7', 'Tiền đầu ca: 500.000 ₫'])
            ->assertDontSeeText('opening_cash')->assertDontSeeText('d04.combo.deleted')->assertDontSeeText('cash_shift');
        $this->actingAs($owner)->get(route('admin.audit-logs', ['group' => 'delete']))->assertOk()
            ->assertSeeText(['Combo #5', 'Phiếu thu chi #6'])->assertDontSeeText('Ca bán #7');
        $this->actingAs($owner)->get(route('admin.audit-logs', ['group' => 'nothing']))->assertSessionHasErrors('group');
    }
}
