<?php

namespace Tests\Feature\E01;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E01.20 (hợp nhất hồ sơ trùng), E01.22 (nhập file), E01.23 (xuất theo quyền) và nghiệm thu module E01.
 */
class E01MergeTransferTest extends TestCase
{
    use E01CrmTestHelpers;
    use RefreshDatabase;

    public function test_srs_acceptance_duplicate_phone_then_merge_keeps_orders_points_and_history(): void
    {
        $owner = $this->makeStaff('owner');
        $product = $this->product();

        // Hồ sơ A (tài khoản website) và hồ sơ B tạo tại quầy trùng số điện thoại.
        $primary = $this->customer(['name' => 'Nguyễn An', 'phone' => '0901234567', 'email' => 'an@example.com', 'code' => 'KH-000001', 'marketing_email' => true, 'marketing_consent_at' => now()]);
        $this->loyalty($primary, 30);
        $this->order($primary, $product, 1, 30000);

        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'An Nguyễn', 'phone' => '0901 234 567', 'email' => 'an.quay@example.com', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(409);
        $secondary = (int) $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'An Nguyễn', 'phone' => '0901 234 567', 'email' => 'an.quay@example.com', 'birthday' => '1990-01-02',
            'birthday_purpose' => '1', 'allow_duplicate' => true, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');
        $secondaryCode = DB::table('customers')->where('id', $secondary)->value('code');
        $this->loyalty($secondary, 50);
        $secondaryOrder = $this->order($secondary, $product, 2, 30000);
        DB::table('customer_addresses')->insert(['customer_id' => $secondary, 'recipient_name' => 'An', 'phone' => '0901234567', 'address_line' => '1 Lê Lợi', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_favorites')->insert([
            ['customer_id' => $secondary, 'product_id' => $product, 'created_at' => now()],
            ['customer_id' => $primary, 'product_id' => $product, 'created_at' => now()],
        ]);
        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$secondary.'/notes', ['kind' => 'note', 'note' => 'Ghi chú ở hồ sơ phụ'])->assertCreated();

        // Phát hiện trùng và xem trước.
        $duplicates = $this->actingAs($owner)->getJson('/crm/e01/duplicates')->assertOk()->json('data');
        $this->assertSame('Trùng số điện thoại', $duplicates[0]['reason']);
        $this->assertEqualsCanonicalizing([$primary, $secondary], array_column($duplicates[0]['customers'], 'id'));

        $preview = $this->actingAs($owner)->getJson('/crm/e01/merge/preview?primary_id='.$primary.'&secondary_id='.$secondary)->assertOk()->json('data');
        $this->assertSame(1, $preview['moves']['orders']['count']);
        $this->assertSame(1, $preview['moves']['loyalty_transactions']['count']);
        $this->assertSame(80, $preview['points']['after']);
        $this->assertContains('birthday', $preview['fills']);
        $this->assertSame(1, DB::table('orders')->where('customer_id', $secondary)->count(), 'Xem trước không được thay đổi dữ liệu.');

        $key = (string) Str::uuid();
        $merge = ['primary_id' => $primary, 'secondary_id' => $secondary, 'reason' => 'Khách tạo 2 hồ sơ cùng SĐT', 'request_key' => $key];
        $this->actingAs($owner)->postJson('/crm/e01/merge', $merge)->assertCreated()->assertJsonPath('data.points.points', 80);

        // Đơn, điểm, địa chỉ, ghi chú chuyển sang hồ sơ chính; hồ sơ phụ giữ nguyên, không bị xóa.
        $this->assertSame(2, DB::table('orders')->where('customer_id', $primary)->count());
        $this->assertSame($primary, (int) DB::table('orders')->where('id', $secondaryOrder)->value('customer_id'));
        $this->assertSame(80, (int) DB::table('customer_loyalty')->where('customer_id', $primary)->value('points'));
        $this->assertSame(80, (int) DB::table('loyalty_transactions')->where('customer_id', $primary)->sum('points'));
        $this->assertSame(0, (int) DB::table('customer_loyalty')->where('customer_id', $secondary)->value('points'));
        $this->assertSame(1, DB::table('customer_addresses')->where('customer_id', $primary)->count());
        $this->assertSame(1, DB::table('crm_interactions')->where('customer_id', $primary)->count());
        $this->assertSame(1, DB::table('customer_favorites')->where('customer_id', $primary)->count());
        $secondaryRow = DB::table('customers')->find($secondary);
        $this->assertNotNull($secondaryRow);
        $this->assertSame($primary, (int) $secondaryRow->merged_into_id);
        $this->assertSame($secondaryCode, $secondaryRow->code);
        $this->assertFalse((bool) $secondaryRow->marketing_email);
        $primaryRow = DB::table('customers')->find($primary);
        $this->assertSame('KH-000001', $primaryRow->code);
        $this->assertSame('1990-01-02', (string) $primaryRow->birthday);
        $this->assertTrue((bool) $primaryRow->marketing_email);
        $this->assertDatabaseHas('audit_logs', ['action' => 'e01.customer.merged', 'subject_id' => $primary, 'reason' => 'Khách tạo 2 hồ sơ cùng SĐT']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'e01.customer.merged_into', 'subject_id' => $secondary]);

        // Chỉ số khách chính tính cả đơn của hồ sơ phụ.
        $this->actingAs($owner)->getJson('/crm/e01/customers/'.$primary)->assertOk()->assertJsonPath('data.orders_count', 2)->assertJsonPath('data.net_spend', 90000);

        // Gửi lại cùng khóa: không cộng điểm lần 2. Khóa mới: hồ sơ đã hợp nhất → 409.
        $this->actingAs($owner)->postJson('/crm/e01/merge', $merge)->assertOk()->assertJsonPath('data._replayed', true);
        $this->assertSame(80, (int) DB::table('customer_loyalty')->where('customer_id', $primary)->value('points'));
        $this->actingAs($owner)->postJson('/crm/e01/merge', ['request_key' => (string) Str::uuid()] + $merge)->assertStatus(409);
        $this->actingAs($owner)->postJson('/crm/e01/merge', ['secondary_id' => $primary, 'request_key' => (string) Str::uuid()] + $merge)->assertStatus(422);

        // Mã cũ vẫn tra cứu được và trỏ về hồ sơ chính; hồ sơ phụ không còn trong danh sách mặc định.
        $this->actingAs($owner)->getJson('/crm/e01/lookup?q='.$secondaryCode)->assertOk()->assertJsonPath('data.id', $primary);
        $this->assertSame([$primary], array_column($this->actingAs($owner)->getJson('/crm/e01')->json('data'), 'id'));
        $this->assertSame([], $this->actingAs($owner)->getJson('/crm/e01/duplicates')->json('data'));
        $this->actingAs($owner)->putJson('/crm/e01/customers/'.$secondary, ['name' => 'Sửa hồ sơ phụ'])->assertStatus(409);
    }

    public function test_merge_and_duplicate_screens_require_merge_permission(): void
    {
        $a = $this->customer(['phone' => '0911111111']);
        $b = $this->customer(['phone' => '0911111111']);
        $payload = ['primary_id' => $a, 'secondary_id' => $b, 'reason' => 'Trùng', 'request_key' => (string) Str::uuid()];

        foreach (['manager', 'marketing', 'cashier', 'accountant'] as $role) {
            $user = $this->makeStaff($role);
            $this->actingAs($user)->postJson('/crm/e01/merge', $payload)->assertForbidden();
            $this->actingAs($user)->getJson('/crm/e01/merge/preview?primary_id='.$a.'&secondary_id='.$b)->assertForbidden();
            $this->actingAs($user)->getJson('/crm/e01/duplicates')->assertForbidden();
        }
        $this->assertNull(DB::table('customers')->where('id', $b)->value('merged_into_id'));

        // Quyền được cấp tường minh qua ma trận F02 thì được hợp nhất.
        DB::table('role_permissions')->insert(['role' => 'manager', 'permission' => 'crm.merge', 'allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->makeStaff('manager'))->postJson('/crm/e01/merge', $payload)->assertCreated();
    }

    public function test_import_validates_previews_and_never_defaults_marketing_consent(): void
    {
        $owner = $this->makeStaff('owner');
        $this->customer(['phone' => '0933333333', 'email' => 'cu@example.com', 'code' => 'KH-000050']);
        $csv = "\xEF\xBB\xBFHọ tên,Số điện thoại,Email,Ngày sinh,Nhãn,Đồng ý email\n"
            ."Phạm Lan,0944 444 444,Lan@Example.com,1992-03-04,khách sỉ|văn phòng,1\n"
            .",0955555555,khongten@example.com,,,1\n"
            ."Hồ Trùng,0933333333,trung@example.com,,,1\n"
            ."Sai Email,0966666666,khong-phai-email,,,1\n"
            ."Lan Lặp,0977777777,lan@example.com,,,1\n";
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('khach.csv', $csv);

        $preview = $this->actingAs($owner)->post('/crm/e01/import/preview', ['file' => $file()], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame(['total' => 5, 'ok' => 1, 'error' => 3, 'duplicate' => 1], $preview['summary']);
        $this->assertStringContainsString('KHÔNG đồng ý', implode(' ', $preview['warnings']));
        $this->assertSame('0944444444', $preview['rows'][0]['phone']);
        $this->assertNull($preview['rows'][0]['birthday'], 'Không thu ngày sinh khi chưa xác nhận mục đích.');
        $this->assertSame(1, DB::table('customers')->count(), 'Xem trước không ghi dữ liệu.');

        $key = (string) Str::uuid();
        $this->actingAs($owner)->post('/crm/e01/import', ['file' => $file(), 'birthday_purpose' => '1', 'request_key' => $key], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.created', 1);
        $lan = DB::table('customers')->where('email', 'lan@example.com')->first();
        $this->assertNotNull($lan);
        $this->assertSame('0944444444', $lan->phone);
        $this->assertSame('1992-03-04', (string) $lan->birthday);
        $this->assertFalse((bool) $lan->marketing_email);
        $this->assertFalse((bool) $lan->marketing_sms);
        $this->assertNull($lan->marketing_consent_at);
        $this->assertStringStartsWith('KH-', (string) $lan->code);
        $this->assertSame(['khách sỉ', 'văn phòng'], json_decode((string) $lan->tags, true));
        $this->assertDatabaseHas('audit_logs', ['action' => 'e01.customer.imported']);

        // Gửi lại cùng khóa: không nhập lặp.
        $this->actingAs($owner)->post('/crm/e01/import', ['file' => $file(), 'birthday_purpose' => '1', 'request_key' => $key], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(2, DB::table('customers')->count());

        $this->actingAs($this->makeStaff('marketing'))->post('/crm/e01/import/preview', ['file' => $file()], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_export_is_minimal_by_default_logged_and_restricted_by_permission(): void
    {
        $owner = $this->makeStaff('owner');
        $product = $this->product();
        $id = $this->customer(['name' => 'Đỗ Minh', 'code' => 'KH-000007', 'phone' => '0922222222', 'email' => 'minh@example.com', 'marketing_sms' => true]);
        $this->order($id, $product, 2, 30000);
        $this->customer(['name' => '=HYPERLINK("x")', 'code' => 'KH-000008']);

        $minimal = $this->actingAs($owner)->get('/crm/e01/export')->assertOk();
        $content = $minimal->streamedContent();
        $this->assertStringContainsString('"Mã khách","Họ tên",Hạng,', $content);
        $this->assertMatchesRegularExpression('/KH-000007,"?Đỗ Minh"?,/u', $content);
        $this->assertStringContainsString(',60000,', $content);
        $this->assertStringNotContainsString('0922222222', $content);
        $this->assertStringNotContainsString('minh@example.com', $content);
        $this->assertStringContainsString("'=HYPERLINK", $content);
        $log = DB::table('audit_logs')->where('action', 'e01.customer.exported')->latest('id')->first();
        $this->assertSame(2, json_decode($log->details, true)['count']);
        $this->assertFalse(json_decode($log->details, true)['include_contact']);

        $full = $this->actingAs($owner)->get('/crm/e01/export?include_contact=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Số điện thoại",Email,', $full);
        $this->assertStringContainsString('0922222222', $full);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'e01.customer.exported')->count());

        foreach (['manager', 'marketing', 'cashier', 'accountant'] as $role) {
            $this->actingAs($this->makeStaff($role))->get('/crm/e01/export')->assertForbidden();
        }
        // Được cấp quyền xuất nhưng không có quyền sửa → không được xuất kèm liên hệ.
        DB::table('role_permissions')->insert(['role' => 'marketing', 'permission' => 'crm.export', 'allowed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $marketing = $this->makeStaff('marketing');
        $this->actingAs($marketing)->get('/crm/e01/export')->assertOk();
        $this->actingAs($marketing)->get('/crm/e01/export?include_contact=1')->assertForbidden();
    }
}
