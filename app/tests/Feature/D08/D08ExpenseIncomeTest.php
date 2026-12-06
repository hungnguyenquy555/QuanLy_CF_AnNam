<?php

namespace Tests\Feature\D08;

use App\Domains\Management\Services\D08_ExpenseIncome\VoucherService;
use App\Domains\Shared\PaymentService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class D08ExpenseIncomeTest extends TestCase
{
    use RefreshDatabase;

    private function defaultBranchId(): int
    {
        $existing = DB::table('branches')->where('is_default', true)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('branches')->insertGetId([
            'name' => 'An Nam Cafe - Chính',
            'code' => 'MAIN',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeStaff(string $role, ?int $branchId = null): User
    {
        $branchId ??= $this->defaultBranchId();

        return User::factory()->create([
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'two_factor_confirmed_at' => $role === 'owner' ? now() : null,
        ]);
    }

    private function createCategory(User $actor, string $code, string $name, string $direction, string $nature): int
    {
        $this->actingAs($actor)
            ->postJson('/mgmt/d08/categories', [
                'code' => $code,
                'name' => $name,
                'direction' => $direction,
                'nature' => $nature,
                'request_key' => (string) Str::uuid(),
            ])
            ->assertCreated();

        return (int) DB::table('finance_categories')->where('code', strtoupper($code))->value('id');
    }

    public function test_d08_01_02_category_crud_empty_state_idempotency_and_blocks_manual_sales_revenue(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');

        // Trạng thái trống hiển thị "Chưa có dữ liệu"
        $this->actingAs($owner)->get('/mgmt/d08')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/mgmt/d08/categories')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/mgmt/d08/vouchers')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/mgmt/d08/recurring')->assertOk()->assertSee('Chưa có dữ liệu');
        $this->actingAs($owner)->get('/mgmt/d08/summary')->assertOk()->assertSee('Chưa có dữ liệu');

        // Chặn tạo danh mục doanh thu bán hàng (D08.05) -> 422
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories', [
            'code' => 'SALES_REVENUE',
            'name' => 'Doanh thu bán hàng tay',
            'direction' => 'in',
            'nature' => 'other_income',
        ])->assertStatus(422);

        $this->actingAs($accountant)->postJson('/mgmt/d08/categories', [
            'code' => 'MY_SALES',
            'name' => 'Thu bán hàng',
            'direction' => 'in',
            'nature' => 'sales_revenue',
        ])->assertStatus(422);

        // Chặn lệch hướng (in nhưng chọn nature của out) -> 422
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories', [
            'code' => 'BAD_DIR',
            'name' => 'Sai hướng',
            'direction' => 'in',
            'nature' => 'rent',
        ])->assertStatus(422);

        // Tạo danh mục thu/chi với idempotency
        $key = (string) Str::uuid();
        $payload = [
            'code' => 'RENT',
            'name' => 'Chi phí mặt bằng',
            'direction' => 'out',
            'nature' => 'rent',
            'request_key' => $key,
        ];
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories', $payload)
            ->assertCreated()
            ->assertJsonPath('data.code', 'RENT')
            ->assertJsonPath('data.nature', 'rent');

        // Replay cùng key + cùng payload -> 201 không tạo trùng
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories', $payload)->assertCreated();
        $this->assertSame(1, DB::table('finance_categories')->where('code', 'RENT')->count());

        // Cùng key nhưng khác payload -> 409
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories', array_merge($payload, ['name' => 'Mặt bằng khác']))
            ->assertStatus(409);

        $catId = (int) DB::table('finance_categories')->where('code', 'RENT')->value('id');

        // Cập nhật tên & bật/tắt danh mục
        $this->actingAs($owner)->postJson("/mgmt/d08/categories/{$catId}", [
            'name' => 'Thuê mặt bằng cơ sở chính',
            'direction' => 'out',
            'nature' => 'rent',
        ])->assertOk()->assertJsonPath('data.name', 'Thuê mặt bằng cơ sở chính');

        $this->actingAs($owner)->postJson("/mgmt/d08/categories/{$catId}/toggle")
            ->assertOk()->assertJsonPath('data.active', false);
        $this->actingAs($owner)->postJson("/mgmt/d08/categories/{$catId}/toggle")
            ->assertOk()->assertJsonPath('data.active', true);

        // Khởi tạo danh mục chuẩn (idempotent)
        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();
        $this->assertDatabaseHas('finance_categories', ['code' => 'CAPITAL_IN', 'nature' => 'capital_in']);
        $this->assertDatabaseHas('finance_categories', ['code' => 'CAPITAL_OUT', 'nature' => 'capital_out']);
        $this->assertDatabaseHas('finance_categories', ['code' => 'INVENTORY_PURCHASE', 'nature' => 'inventory_purchase']);
    }

    public function test_d08_03_to_16_voucher_lifecycle_single_row_posting_and_blocks_sales_manual(): void
    {
        $accountant = $this->makeStaff('accountant');
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        // Chặn tạo phiếu thu tay mang mã sales/sales_revenue -> 422
        $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'in',
            'category_code' => 'sales_revenue',
            'amount' => 500000,
            'fund' => 'cash',
            'description' => 'Nhập tay doanh thu bán hàng',
        ])->assertStatus(422);

        // Chặn số tiền float -> 422
        $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'UTILITIES',
            'amount' => '150000.5',
            'fund' => 'bank',
            'description' => 'Tiền điện',
        ])->assertStatus(422);

        // Tạo phiếu nháp điện nước với metadata (kỳ sử dụng, mã hóa đơn) + idempotency
        $createKey = (string) Str::uuid();
        $payload = [
            'direction' => 'out',
            'category_code' => 'UTILITIES',
            'amount' => 1450000,
            'fund' => 'bank',
            'occurred_at' => '2026-12-05',
            'counterparty' => 'EVN TP.HCM',
            'description' => 'Tiền điện tháng 12/2026',
            'expense_period' => '2026-12',
            'invoice_no' => 'EVN-2026-9988',
            'action' => 'draft',
            'request_key' => $createKey,
        ];

        $res = $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.expense_period', '2026-12')
            ->assertJsonPath('data.invoice_no', 'EVN-2026-9988');

        $voucherId = (int) $res->json('data.id');

        // Replay cùng request_key -> không tạo bản ghi thứ 2
        $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', $payload)->assertCreated();
        $this->assertSame(1, DB::table('finance_vouchers')->count());
        $this->assertSame(0, DB::table('finance_cash_book')->count());

        // Gửi duyệt -> pending_approval
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}/submit")
            ->assertOk()->assertJsonPath('data.status', 'pending_approval');

        // Ghi sổ (post) 2 lần với cùng idempotency key -> VẪN CHỈ CÓ 1 dòng finance_vouchers và 1 dòng finance_cash_book!
        $postKey = (string) Str::uuid();
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}/post", ['request_key' => $postKey])
            ->assertOk()->assertJsonPath('data.status', 'posted');
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}/post", ['request_key' => $postKey])
            ->assertOk()->assertJsonPath('data.status', 'posted');

        $this->assertSame(1, DB::table('finance_vouchers')->count());
        $this->assertSame(1, DB::table('finance_cash_book')->count());
        $voucherRow = DB::table('finance_vouchers')->find($voucherId);
        $this->assertDatabaseHas('finance_cash_book', [
            'source_key' => 'voucher:'.$voucherRow->source_key,
            'amount' => 1450000,
            'fund' => 'bank',
            'direction' => 'out',
        ]);

        // Tạo phiếu chi marketing, bảo trì, vận chuyển, chi phí phát sinh
        $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'MARKETING',
            'amount' => 400000,
            'fund' => 'bank',
            'campaign_code' => 'TET-2027',
            'description' => 'Chạy quảng cáo Tết',
            'action' => 'post',
        ])->assertCreated()->assertJsonPath('data.campaign_code', 'TET-2027');

        $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'MAINTENANCE',
            'amount' => 350000,
            'fund' => 'cash',
            'equipment_name' => 'Máy pha Espresso Nuova',
            'description' => 'Thay gioăng máy pha',
            'action' => 'post',
        ])->assertCreated()->assertJsonPath('data.equipment_name', 'Máy pha Espresso Nuova');
    }

    public function test_d08_19_manager_approval_limit_and_capital_guard(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $manager = $this->makeStaff('manager');

        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        // Manager được phép tạo và post khoản chi <= 2.000.000 ₫
        $smallRes = $this->actingAs($manager)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'OTHER_EXPENSE',
            'amount' => VoucherService::MANAGER_APPROVAL_LIMIT,
            'fund' => 'cash',
            'description' => 'Mua văn phòng phẩm trong hạn mức',
            'reason' => 'Bổ sung giấy in bill',
            'action' => 'post',
        ])->assertCreated()->assertJsonPath('data.status', 'posted');

        $this->assertDatabaseHas('finance_cash_book', [
            'amount' => VoucherService::MANAGER_APPROVAL_LIMIT,
        ]);

        // Manager tạo khoản chi > 2.000.000 ₫ với action = 'auto' -> bắt buộc chuyển pending_approval
        $largeRes = $this->actingAs($manager)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => VoucherService::MANAGER_APPROVAL_LIMIT + 1,
            'fund' => 'bank',
            'expense_period' => '2026-12',
            'description' => 'Tiền thuê mặt bằng vượt hạn mức quản lý',
            'action' => 'auto',
        ])->assertCreated()->assertJsonPath('data.status', 'pending_approval');

        $largeId = (int) $largeRes->json('data.id');

        // Manager cố tự post phiếu vượt hạn mức -> 403
        $this->actingAs($manager)->postJson("/mgmt/d08/vouchers/{$largeId}/post")
            ->assertStatus(403);

        // Manager cố tạo & post trực tiếp vượt hạn mức -> 403
        $this->actingAs($manager)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => 5000000,
            'fund' => 'bank',
            'description' => 'Cố vượt hạn mức',
            'action' => 'post',
        ])->assertStatus(403);

        // Manager cố post góp vốn / rút vốn -> 403
        $this->actingAs($manager)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'in',
            'category_code' => 'CAPITAL_IN',
            'amount' => 1000000,
            'fund' => 'cash',
            'description' => 'Góp vốn',
            'action' => 'post',
        ])->assertStatus(403);

        // Manager không được từ chối phiếu chờ duyệt -> 403
        $this->actingAs($manager)->postJson("/mgmt/d08/vouchers/{$largeId}/reject", ['reason' => 'Thử từ chối'])
            ->assertStatus(403);

        // Accountant duyệt/post phiếu vượt hạn mức thành công
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$largeId}/post")
            ->assertOk()->assertJsonPath('data.status', 'posted');

        // Kiểm tra luồng reject bởi Owner
        $rejectDraft = $this->actingAs($manager)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'OTHER_EXPENSE',
            'amount' => 3000000,
            'fund' => 'cash',
            'description' => 'Khoản chi chưa hợp lý',
            'action' => 'submit',
        ])->assertCreated();

        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers/'.$rejectDraft->json('data.id').'/reject', [
            'reason' => 'Thiếu hóa đơn hợp lệ',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_d08_20_posted_voucher_is_immutable_and_reversal_creates_compensating_entry(): void
    {
        $accountant = $this->makeStaff('accountant');
        $manager = $this->makeStaff('manager');
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $res = $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => 4500000,
            'fund' => 'bank',
            'occurred_at' => '2026-12-06',
            'description' => 'Thuê mặt bằng ghi nhầm số tiền',
            'action' => 'post',
        ])->assertCreated();

        $voucherId = (int) $res->json('data.id');

        // Chặn sửa trực tiếp & chặn xóa phiếu đã post -> 409
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}", [
            'amount' => 4000000,
            'description' => 'Sửa lén',
        ])->assertStatus(409);

        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}/delete")
            ->assertStatus(409);
        $this->actingAs($accountant)->deleteJson("/mgmt/d08/vouchers/{$voucherId}")
            ->assertStatus(409);

        // Manager không được đảo chứng từ -> 403
        $this->actingAs($manager)->postJson("/mgmt/d08/vouchers/{$voucherId}/reverse", [
            'reason' => 'Thử đảo',
        ])->assertStatus(403);

        // Accountant lập chứng từ đảo toàn bộ
        $revRes = $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}/reverse", [
            'mode' => 'reverse',
            'occurred_at' => '2026-12-06',
            'reason' => 'Nhập nhầm số tiền 4.5tr thay vì 4.0tr',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'in')
            ->assertJsonPath('data.amount', 4500000)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.reversal_of_id', $voucherId);

        // Chặn đảo toàn bộ lần 2 -> 409
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucherId}/reverse", [
            'mode' => 'reverse',
            'reason' => 'Đảo lần 2',
        ])->assertStatus(409);

        // Tổng hợp sau đảo: chi phí mặt bằng ròng = 0, dòng tiền ròng = 0
        $summary = $this->actingAs($accountant)->getJson('/mgmt/d08/summary?from_date=2026-12-06&to_date=2026-12-06')
            ->assertOk();
        $summary->assertJsonPath('pnl.operating_expenses.rent', 0);
        $summary->assertJsonPath('cash_flow.net', 0);

        // Nhật ký audit ghi nhận đầy đủ
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd08.voucher_reversed',
            'subject_type' => 'finance_voucher',
            'subject_id' => (int) $revRes->json('data.id'),
        ]);

        // Tạo chứng từ bù (mode = adjust) cho 1 phiếu đã post khác
        $baseRes = $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => 4000000,
            'fund' => 'bank',
            'occurred_at' => '2026-12-07',
            'description' => 'Mặt bằng cơ sở',
            'action' => 'post',
        ])->assertCreated();
        $baseId = (int) $baseRes->json('data.id');

        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$baseId}/reverse", [
            'mode' => 'adjust',
            'direction' => 'out',
            'amount' => 500000,
            'occurred_at' => '2026-12-07',
            'reason' => 'Bù phần phụ thu vệ sinh mặt bằng',
        ])->assertCreated()
            ->assertJsonPath('data.amount', 500000)
            ->assertJsonPath('data.reversal_of_id', $baseId);

        $this->actingAs($accountant)->getJson('/mgmt/d08/summary?from_date=2026-12-07&to_date=2026-12-07')
            ->assertOk()
            ->assertJsonPath('pnl.operating_expenses.rent', 4500000);
    }

    public function test_d08_17_recurring_templates_generate_draft_only_without_cash_book(): void
    {
        $owner = $this->makeStaff('owner');
        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $dueDate = now()->toDateString();
        $recRes = $this->actingAs($owner)->postJson('/mgmt/d08/recurring', [
            'title' => 'Tiền thuê mặt bằng cố định',
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => 10000000,
            'fund' => 'bank',
            'frequency' => 'monthly',
            'next_due_date' => $dueDate,
            'counterparty' => 'Bà Lan chủ nhà',
            'description' => 'Thuê mặt bằng hàng tháng',
        ])->assertCreated()->assertJsonPath('data.is_due', true);

        $recId = (int) $recRes->json('data.id');

        // Sinh phiếu nháp đến hạn -> tạo voucher status = 'draft', KHÔNG ghi finance_cash_book!
        $this->actingAs($owner)->postJson('/mgmt/d08/recurring/generate-due')
            ->assertCreated()
            ->assertJsonPath('data.0.status', 'draft')
            ->assertJsonPath('data.0.amount', 10000000);

        $this->assertSame(1, DB::table('finance_vouchers')->where('status', 'draft')->count());
        $this->assertSame(0, DB::table('finance_cash_book')->count());

        // Gọi lại generate-due không sinh thêm nháp mới vì next_due_date đã sang tháng sau
        $this->actingAs($owner)->postJson('/mgmt/d08/recurring/generate-due')
            ->assertOk();
        $this->assertSame(1, DB::table('finance_vouchers')->count());

        // Bật / tắt định kỳ
        $this->actingAs($owner)->postJson("/mgmt/d08/recurring/{$recId}/toggle")
            ->assertOk()->assertJsonPath('data.active', false);
    }

    public function test_d08_18_private_attachment_upload_and_authorized_download(): void
    {
        Storage::fake('local');

        $accountant = $this->makeStaff('accountant');
        $manager = $this->makeStaff('manager');
        $cashier = $this->makeStaff('cashier');
        $this->actingAs($accountant)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $pdf = UploadedFile::fake()->create('hoa-don-dien.pdf', 30, 'application/pdf');

        $res = $this->actingAs($accountant)->post('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'UTILITIES',
            'amount' => 750000,
            'fund' => 'bank',
            'description' => 'Hóa đơn điện có đính kèm',
            'action' => 'draft',
            'attachment' => $pdf,
        ]);
        $res->assertRedirect('/mgmt/d08/vouchers');

        $voucher = DB::table('finance_vouchers')->orderByDesc('id')->first();
        $doc = DB::table('document_records')
            ->where('file_path', 'like', 'd08-attachments/vouchers/'.$voucher->id.'/%')
            ->first();
        $this->assertNotNull($doc);
        Storage::disk('local')->assertExists((string) $doc->file_path);

        // Đính kèm thêm 1 ảnh PNG bằng binary 1x1 (không cần GD)
        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $png = UploadedFile::fake()->createWithContent('bien-lai.png', $pngBinary);

        $attRes = $this->actingAs($manager)->postJson("/mgmt/d08/vouchers/{$voucher->id}/attachments", [
            'doc_kind' => 'receipt',
            'title' => 'Biên lai chuyển khoản',
            'file' => $png,
        ])->assertCreated();

        $pngDocId = (int) $attRes->json('document_id');

        // Chặn tệp không hợp lệ (.txt) -> 422
        $badFile = UploadedFile::fake()->create('virus.txt', 5, 'text/plain');
        $this->actingAs($accountant)->postJson("/mgmt/d08/vouchers/{$voucher->id}/attachments", [
            'file' => $badFile,
        ])->assertStatus(422);

        // Tải về có kiểm tra quyền
        $this->actingAs($accountant)->get("/mgmt/d08/documents/{$doc->id}/download")->assertOk();
        $this->actingAs($manager)->get("/mgmt/d08/documents/{$pngDocId}/download")->assertOk();
        $this->actingAs($cashier)->get("/mgmt/d08/documents/{$doc->id}/download")->assertStatus(403);
    }

    public function test_d08_srs_acceptance_reconciliation_cash_flow_vs_pnl_no_double_counting_and_csv_export(): void
    {
        $owner = $this->makeStaff('owner');
        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $today = now()->toDateString();

        // 1. Giao dịch bán hàng POS (payments - refunds)
        $shiftId = (int) DB::table('cash_shifts')->insertGetId([
            'opened_by' => $owner->id,
            'opened_at' => now(),
            'opening_cash' => 200000,
            'status' => 'open',
            'open_marker' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = (int) DB::table('orders')->insertGetId([
            'table_session_id' => null,
            'channel' => 'takeaway',
            'pickup_date' => $today,
            'pickup_number' => 1,
            'is_demo' => false,
            'status' => 'completed',
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('payments')->insert([
            [
                'order_id' => $orderId,
                'user_id' => $owner->id,
                'cash_shift_id' => $shiftId,
                'method' => 'cash',
                'amount' => 600000,
                'request_key' => (string) Str::uuid(),
                'status' => 'succeeded',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'order_id' => $orderId,
                'user_id' => $owner->id,
                'cash_shift_id' => $shiftId,
                'method' => 'transfer',
                'amount' => 400000,
                'request_key' => (string) Str::uuid(),
                'status' => 'succeeded',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('refunds')->insert([
            'order_id' => $orderId,
            'cash_shift_id' => $shiftId,
            'user_id' => $owner->id,
            'method' => 'cash',
            'amount' => 100000,
            'revenue_adjustment' => 100000,
            'reason' => 'Hoàn tiền 1 món',
            'status' => 'succeeded',
            'request_key' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Đơn demo phải bị loại hoàn toàn
        $demoOrderId = (int) DB::table('orders')->insertGetId([
            'table_session_id' => null,
            'channel' => 'takeaway',
            'pickup_date' => $today,
            'pickup_number' => 99,
            'is_demo' => true,
            'status' => 'completed',
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payments')->insert([
            'order_id' => $demoOrderId,
            'user_id' => $owner->id,
            'cash_shift_id' => $shiftId,
            'method' => 'cash',
            'amount' => 9999999,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Kho: Nhập kho (tài sản, không phải chi phí) + Tiêu hao (200k) + Hao hụt (50k) + Hủy sau pha (30k không cộng trùng)
        $ingId = (int) DB::table('ingredients')->insertGetId([
            'name' => 'Hạt Arabica',
            'unit' => 'g',
            'stock_milli' => 2000000,
            'reserved_milli' => 0,
            'avg_cost' => '1000.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('stock_movements')->insert([
            [
                'ingredient_id' => $ingId,
                'user_id' => $owner->id,
                'type' => 'purchase',
                'change_milli' => 2000000,
                'unit_cost' => '1000.0000',
                'reason' => 'Nhập kho đầu kỳ',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'ingredient_id' => $ingId,
                'user_id' => $owner->id,
                'type' => 'consume',
                'change_milli' => -200000,
                'unit_cost' => '1000.0000',
                'reason' => 'Pha chế bán hàng',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'ingredient_id' => $ingId,
                'user_id' => $owner->id,
                'type' => 'waste',
                'change_milli' => -50000,
                'unit_cost' => '1000.0000',
                'reason' => 'Hao hụt đổ vỡ',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $prodId = (int) DB::table('products')->insertGetId([
            'name' => 'Latte nóng',
            'category' => 'Cà phê',
            'price' => 45000,
            'available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batchId = (int) DB::table('order_batches')->insertGetId([
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'receipt_token' => Str::random(48),
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $cancelledItemId = (int) DB::table('order_items')->insertGetId([
            'order_batch_id' => $batchId,
            'product_id' => $prodId,
            'name_snapshot' => 'Latte nóng',
            'unit_price' => 45000,
            'quantity' => 1,
            'line_total' => 45000,
            'status' => 'cancelled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cancelledConsumeMvId = (int) DB::table('stock_movements')->insertGetId([
            'ingredient_id' => $ingId,
            'user_id' => $owner->id,
            'type' => 'consume',
            'change_milli' => -30000,
            'unit_cost' => '1000.0000',
            'reason' => 'Pha món rồi khách hủy',
            'order_batch_id' => $batchId,
            'order_item_id' => $cancelledItemId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('waste_classifications')->insert([
            'order_item_id' => $cancelledItemId,
            'ingredient_id' => $ingId,
            'stock_movement_id' => $cancelledConsumeMvId,
            'kind' => 'cancelled_after_prep',
            'quantity_milli' => 30000,
            'cost_amount' => 30000,
            'reason' => 'Hủy sau pha',
            'source_key' => 'cancel-waste:test:1',
            'recorded_by' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Chi trả tiền nhập hàng (2.000.000 bank) + Vận chuyển mua hàng (150.000 cash) -> chỉ giảm quỹ, KHÔNG vào chi phí P&L
        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'INVENTORY_PURCHASE',
            'amount' => 2000000,
            'fund' => 'bank',
            'occurred_at' => $today,
            'description' => 'Thanh toán tiền nhập hạt cà phê',
            'action' => 'post',
        ])->assertCreated();

        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'SHIPPING_OPS',
            'amount' => 150000,
            'fund' => 'cash',
            'occurred_at' => $today,
            'shipping_scope' => 'purchase',
            'description' => 'Cước vận chuyển nhập hàng kho',
            'action' => 'post',
        ])->assertCreated();

        // 4. Trả lương từ D07 qua PaymentService::postFinanceVoucher (3.000.000 bank)
        $salaryId = (int) DB::table('salary_payments')->insertGetId([
            'user_id' => $owner->id,
            'period' => substr($today, 0, 7),
            'amount' => 3000000,
            'method' => 'transfer',
            'paid_at' => now(),
            'created_by' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PaymentService::postFinanceVoucher('out', 'salary', 3000000, 'bank', 'Chi lương nhân viên', 'salary:'.$salaryId, $owner->id);

        // 5. Góp vốn (5.000.000 bank) & Rút vốn (1.000.000 cash) -> chỉ vào Dòng tiền, KHÔNG vào P&L
        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'in',
            'category_code' => 'CAPITAL_IN',
            'amount' => 5000000,
            'fund' => 'bank',
            'occurred_at' => $today,
            'description' => 'Chủ quán góp thêm vốn',
            'action' => 'post',
        ])->assertCreated();

        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'CAPITAL_OUT',
            'amount' => 1000000,
            'fund' => 'cash',
            'occurred_at' => $today,
            'description' => 'Chủ quán rút vốn',
            'action' => 'post',
        ])->assertCreated();

        // 6. Chi mặt bằng (2.500.000 bank) & Thu nhập khác (300.000 cash) + Phiếu nháp (999.000 không được tính!)
        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => 2500000,
            'fund' => 'bank',
            'occurred_at' => $today,
            'expense_period' => substr($today, 0, 7),
            'description' => 'Thuê mặt bằng tháng',
            'action' => 'post',
        ])->assertCreated();

        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'in',
            'category_code' => 'OTHER_INCOME',
            'amount' => 300000,
            'fund' => 'cash',
            'occurred_at' => $today,
            'description' => '=SUM(1+1) Bán thùng carton cũ',
            'action' => 'post',
        ])->assertCreated();

        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'MARKETING',
            'amount' => 999000,
            'fund' => 'cash',
            'occurred_at' => $today,
            'description' => 'NHAP_KHONG_TINH_BAO_CAO',
            'action' => 'draft',
        ])->assertCreated();

        // Kiểm tra tổng hợp Dòng tiền vs P&L
        $res = $this->actingAs($owner)->getJson("/mgmt/d08/summary?from_date={$today}&to_date={$today}")
            ->assertOk();

        // Dòng tiền:
        // In: POS 1.000.000 + Góp vốn 5.000.000 + Thu khác 300.000 = 6.300.000
        // Out: Hoàn POS 100.000 + Nhập hàng (2.000.000 + 150.000) + Lương 3.000.000 + Rút vốn 1.000.000 + Mặt bằng 2.500.000 = 8.750.000
        // Net: -2.450.000
        $res->assertJsonPath('cash_flow.total_in', 6300000)
            ->assertJsonPath('cash_flow.total_out', 8750000)
            ->assertJsonPath('cash_flow.net', -2450000)
            ->assertJsonPath('cash_flow.by_fund.cash.in', 900000)   // 600k POS + 300k thu khác
            ->assertJsonPath('cash_flow.by_fund.cash.out', 1250000) // 100k refund + 150k ship mua hàng + 1000k rút vốn
            ->assertJsonPath('cash_flow.by_fund.bank.in', 5400000)  // 400k POS + 5000k góp vốn
            ->assertJsonPath('cash_flow.by_fund.bank.out', 7500000); // 2000k nhập hàng + 3000k lương + 2500k mặt bằng

        // P&L (không cộng trùng nhập kho, không tính góp/rút vốn, tách COGS và hao hụt):
        // Doanh thu POS ròng = 1.000.000 - 100.000 = 900.000
        // COGS tiêu hao = 200.000; Hao hụt = 50.000 + 30.000 = 80.000
        // Lợi nhuận gộp = 900.000 - 200.000 - 80.000 = 620.000
        // Chi phí hoạt động = Lương 3.000.000 + Mặt bằng 2.500.000 = 5.500.000
        // Thu nhập khác = 300.000
        // Lợi nhuận hoạt động = 620.000 - 5.500.000 + 300.000 = -4.580.000
        $res->assertJsonPath('pnl.sales_revenue', 900000)
            ->assertJsonPath('pnl.cogs_material', 200000)
            ->assertJsonPath('pnl.waste_cost', 80000)
            ->assertJsonPath('pnl.gross_profit', 620000)
            ->assertJsonPath('pnl.operating_expenses.payroll', 3000000)
            ->assertJsonPath('pnl.operating_expenses.rent', 2500000)
            ->assertJsonPath('pnl.operating_expenses_total', 5500000)
            ->assertJsonPath('pnl.other_income', 300000)
            ->assertJsonPath('pnl.operating_profit', -4580000)
            ->assertJsonPath('non_pnl.capital_in', 5000000)
            ->assertJsonPath('non_pnl.capital_out', 1000000)
            ->assertJsonPath('non_pnl.inventory_purchase_paid', 2150000);

        // Xuất CSV UTF-8 BOM: chỉ chứa phiếu posted, loại bỏ nháp, chống CSV formula injection
        $csvRes = $this->actingAs($owner)->get("/mgmt/d08/summary/export?from_date={$today}&to_date={$today}");
        $csvRes->assertOk();
        $content = $csvRes->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString("'=SUM(1+1) Bán thùng carton cũ", $content);
        $this->assertStringNotContainsString('NHAP_KHONG_TINH_BAO_CAO', $content);

        $this->assertDatabaseHas('audit_logs', ['action' => 'd08.summary_exported']);
    }

    public function test_d08_21_22_voucher_search_and_filters(): void
    {
        $owner = $this->makeStaff('owner');
        $accountant = $this->makeStaff('accountant');
        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'RENT',
            'amount' => 3000000,
            'fund' => 'bank',
            'occurred_at' => '2026-11-15',
            'counterparty' => 'Công ty Bất động sản A',
            'description' => 'Thuê mặt bằng tháng 11',
            'action' => 'post',
        ])->assertCreated();

        $this->actingAs($accountant)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'UTILITIES',
            'amount' => 500000,
            'fund' => 'cash',
            'occurred_at' => '2026-12-01',
            'counterparty' => 'Cấp nước Sài Gòn',
            'description' => 'Tiền nước tháng 12',
            'action' => 'draft',
        ])->assertCreated();

        $this->actingAs($owner)
            ->getJson('/mgmt/d08/vouchers?category_code=RENT&fund=bank&status=posted&from_date=2026-11-01&to_date=2026-11-30&q=Bất+động+sản')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.category_code', 'RENT');

        $this->actingAs($owner)
            ->getJson('/mgmt/d08/vouchers?created_by='.$accountant->id.'&status=draft&fund=cash')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.category_code', 'UTILITIES');
    }

    public function test_d08_rbac_403_blocks_non_finance_staff_across_all_routes(): void
    {
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $this->actingAs($owner)->postJson('/mgmt/d08/categories/seed-defaults')->assertOk();

        $catId = (int) DB::table('finance_categories')->value('id');
        $voucherRes = $this->actingAs($owner)->postJson('/mgmt/d08/vouchers', [
            'direction' => 'out',
            'category_code' => 'OTHER_EXPENSE',
            'amount' => 100000,
            'fund' => 'cash',
            'description' => 'Phiếu test RBAC',
            'action' => 'post',
        ])->assertCreated();
        $voucherId = (int) $voucherRes->json('data.id');

        // Manager được xem nhưng bị 403 khi tạo/sửa danh mục hoặc tạo lịch định kỳ
        $this->actingAs($manager)->get('/mgmt/d08')->assertOk();
        $this->actingAs($manager)->get('/mgmt/d08/vouchers')->assertOk();
        $this->actingAs($manager)->get('/mgmt/d08/summary')->assertOk();
        $this->actingAs($manager)->postJson('/mgmt/d08/categories', [
            'code' => 'MGR_CAT',
            'name' => 'Thử tạo danh mục',
            'direction' => 'out',
            'nature' => 'other_expense',
        ])->assertStatus(403);
        $this->actingAs($manager)->postJson("/mgmt/d08/categories/{$catId}", ['name' => 'Đổi tên'])->assertStatus(403);
        $this->actingAs($manager)->postJson("/mgmt/d08/categories/{$catId}/toggle")->assertStatus(403);
        $this->actingAs($manager)->postJson('/mgmt/d08/categories/seed-defaults')->assertStatus(403);
        $this->actingAs($manager)->postJson('/mgmt/d08/recurring', [
            'title' => 'Thử tạo định kỳ',
            'direction' => 'out',
            'category_code' => 'OTHER_EXPENSE',
            'amount' => 100000,
            'fund' => 'cash',
            'frequency' => 'monthly',
            'next_due_date' => now()->toDateString(),
        ])->assertStatus(403);

        // Cashier, waiter, barista, warehouse, marketing bị 403 trên toàn bộ route D08
        foreach (['cashier', 'waiter', 'barista', 'warehouse', 'marketing'] as $role) {
            $staff = $this->makeStaff($role);

            $this->actingAs($staff)->get('/mgmt/d08')->assertStatus(403);
            $this->actingAs($staff)->get('/mgmt/d08/categories')->assertStatus(403);
            $this->actingAs($staff)->get('/mgmt/d08/vouchers')->assertStatus(403);
            $this->actingAs($staff)->get('/mgmt/d08/recurring')->assertStatus(403);
            $this->actingAs($staff)->get('/mgmt/d08/summary')->assertStatus(403);
            $this->actingAs($staff)->get('/mgmt/d08/summary/export')->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d08/categories', [
                'code' => 'X_'.$role,
                'name' => 'Không quyền',
                'direction' => 'out',
                'nature' => 'other_expense',
            ])->assertStatus(403);
            $this->actingAs($staff)->postJson('/mgmt/d08/vouchers', [
                'direction' => 'out',
                'category_code' => 'OTHER_EXPENSE',
                'amount' => 50000,
                'fund' => 'cash',
                'description' => 'Không quyền',
            ])->assertStatus(403);
            $this->actingAs($staff)->postJson("/mgmt/d08/vouchers/{$voucherId}/post")->assertStatus(403);
            $this->actingAs($staff)->postJson("/mgmt/d08/vouchers/{$voucherId}/reverse", ['reason' => 'Không quyền'])->assertStatus(403);
        }
    }
}
