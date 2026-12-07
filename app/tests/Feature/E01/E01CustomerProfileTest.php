<?php

namespace Tests\Feature\E01;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * E01.01..E01.06, E01.16, E01.18, E01.21 — Hồ sơ khách, mã, liên hệ, ngày sinh, nhãn, ghi chú, đồng ý quảng cáo.
 */
class E01CustomerProfileTest extends TestCase
{
    use E01CrmTestHelpers;
    use RefreshDatabase;

    public function test_create_minimal_profile_assigns_code_normalizes_contact_and_is_idempotent(): void
    {
        $owner = $this->makeStaff('owner');
        $key = (string) Str::uuid();
        $payload = ['name' => 'Trần Thị Bình', 'phone' => '+84 901 234 567', 'email' => '  Binh.Tran@Mail.COM ', 'request_key' => $key];

        $response = $this->actingAs($owner)->postJson('/crm/e01/customers', $payload)->assertCreated();
        $id = (int) $response->json('data.resource_id');
        $customer = DB::table('customers')->find($id);
        $this->assertSame('0901234567', $customer->phone);
        $this->assertSame('binh.tran@mail.com', $customer->email);
        $this->assertSame($response->json('data.code'), $customer->code);
        $this->assertStringStartsWith('KH-', $customer->code);
        $this->assertFalse((bool) $customer->marketing_email);
        $this->assertFalse((bool) $customer->marketing_sms);
        $this->assertDatabaseHas('audit_logs', ['action' => 'e01.customer.created', 'subject_id' => $id]);

        // Gửi lại cùng khóa: không tạo hồ sơ thứ hai.
        $this->actingAs($owner)->postJson('/crm/e01/customers', $payload)->assertOk()->assertJsonPath('data._replayed', true);
        $this->assertSame(1, DB::table('customers')->count());

        // Mã khách thứ hai khác mã thứ nhất.
        $second = $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'Lê Văn Cường', 'email' => 'cuong@example.com', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertNotSame($customer->code, $second->json('data.code'));
    }

    public function test_duplicate_phone_is_flagged_duplicate_email_and_bad_phone_are_rejected(): void
    {
        $owner = $this->makeStaff('owner');
        $existing = $this->customer(['phone' => '0912345678', 'email' => 'an@example.com', 'code' => 'KH-000099']);

        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'An Nguyễn', 'phone' => '0912 345 678', 'email' => 'an.khac@example.com', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(409)->assertJsonPath('duplicate.id', $existing);

        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'An Nguyễn', 'phone' => '0912345678', 'email' => 'AN@example.com', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'An Nguyễn', 'phone' => '12345', 'email' => 'an2@example.com', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422);

        // Xác nhận vẫn tạo: hồ sơ trùng được tạo để hợp nhất sau (E01.20) và audit ghi nhận việc xác nhận.
        $created = $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'An Nguyễn', 'phone' => '0912345678', 'email' => 'an.khac@example.com', 'allow_duplicate' => true, 'request_key' => (string) Str::uuid(),
        ])->assertCreated();
        $log = DB::table('audit_logs')->where('action', 'e01.customer.created')->where('subject_id', $created->json('data.resource_id'))->first();
        $this->assertTrue(json_decode($log->details, true)['duplicate_phone_confirmed']);
        $this->assertStringNotContainsString('0912345678', (string) $log->details);
    }

    public function test_birthday_is_optional_and_only_collected_with_declared_purpose(): void
    {
        $owner = $this->makeStaff('owner');

        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'Phạm Dung', 'email' => 'dung@example.com', 'birthday' => '1995-05-20', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonValidationErrors('birthday_purpose');

        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'Phạm Dung', 'email' => 'dung@example.com', 'birthday' => '2999-01-01', 'birthday_purpose' => '1', 'request_key' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonValidationErrors('birthday');

        $id = $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'Phạm Dung', 'email' => 'dung@example.com', 'birthday' => '1995-05-20', 'birthday_purpose' => '1', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.resource_id');
        $this->assertSame('1995-05-20', (string) DB::table('customers')->where('id', $id)->value('birthday'));

        // Không có ngày sinh vẫn tạo được.
        $this->actingAs($owner)->postJson('/crm/e01/customers', [
            'name' => 'Võ Em', 'email' => 'em@example.com', 'request_key' => (string) Str::uuid(),
        ])->assertCreated();
    }

    public function test_update_audits_masked_changes_and_resets_email_verification(): void
    {
        $owner = $this->makeStaff('owner');
        $id = $this->customer(['phone' => '0901111222', 'email' => 'old@example.com', 'email_verified_at' => now(), 'code' => 'KH-000010']);

        $this->actingAs($owner)->putJson('/crm/e01/customers/'.$id, [
            'name' => 'Nguyễn Văn An (VP)', 'phone' => '0903 333 444', 'email' => 'New@Example.com',
        ])->assertOk();

        $customer = DB::table('customers')->find($id);
        $this->assertSame('0903333444', $customer->phone);
        $this->assertSame('new@example.com', $customer->email);
        $this->assertNull($customer->email_verified_at);
        $this->assertSame('KH-000010', $customer->code);

        $log = DB::table('audit_logs')->where('action', 'e01.customer.updated')->where('subject_id', $id)->first();
        $this->assertNotNull($log);
        $details = json_decode($log->details, true);
        $this->assertArrayHasKey('name', $details['changes']);
        $this->assertStringNotContainsString('0903333444', (string) $log->details);
        $this->assertStringNotContainsString('new@example.com', (string) $log->details);

        // Email đã thuộc khách khác → từ chối.
        $this->customer(['email' => 'taken@example.com']);
        $this->actingAs($owner)->putJson('/crm/e01/customers/'.$id, ['email' => 'taken@example.com'])->assertStatus(422);
    }

    public function test_contact_is_masked_for_view_only_roles_and_full_for_editors(): void
    {
        $owner = $this->makeStaff('owner');
        $manager = $this->makeStaff('manager');
        $id = $this->customer(['phone' => '0987654321', 'email' => 'hoa@example.com', 'code' => 'KH-000001']);

        $masked = $this->actingAs($manager)->getJson('/crm/e01/customers/'.$id)->assertOk();
        $this->assertSame('098****321', $masked->json('data.phone'));
        $this->assertStringNotContainsString('hoa@example.com', (string) $masked->getContent());
        $this->assertStringNotContainsString('0987654321', (string) $masked->getContent());

        $this->actingAs($manager)->getJson('/crm/e01?q=KH-000001')->assertOk()->assertJsonPath('data.0.phone', '098****321');

        $this->actingAs($owner)->getJson('/crm/e01/customers/'.$id)->assertOk()
            ->assertJsonPath('data.phone', '0987654321')->assertJsonPath('data.email', 'hoa@example.com');

        // Quyền xem không cho sửa.
        $this->actingAs($manager)->putJson('/crm/e01/customers/'.$id, ['name' => 'Đổi tên'])->assertForbidden();
        $this->actingAs($manager)->postJson('/crm/e01/customers', ['name' => 'X', 'email' => 'x@example.com', 'request_key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_tags_block_sensitive_information_and_notes_are_permission_limited(): void
    {
        $owner = $this->makeStaff('owner');
        $marketing = $this->makeStaff('marketing');
        $cashier = $this->makeStaff('cashier');
        $id = $this->customer();

        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/tags', ['tags' => ['Bệnh tiểu đường']])->assertStatus(422);
        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/tags', ['tags' => ['CCCD 012345678']])->assertStatus(422);
        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/tags', ['tags' => 'Khách văn phòng, thích ít đá, khách văn phòng'])
            ->assertOk()->assertJsonPath('data.tags', ['khách văn phòng', 'thích ít đá']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'e01.customer.tags_updated', 'subject_id' => $id]);

        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/notes', ['kind' => 'note', 'note' => 'Hay ngồi bàn gần cửa sổ'])->assertCreated();
        $this->assertDatabaseHas('crm_interactions', ['customer_id' => $id, 'kind' => 'note', 'created_by' => $owner->id]);

        $this->actingAs($marketing)->postJson('/crm/e01/customers/'.$id.'/notes', ['kind' => 'note', 'note' => 'X'])->assertForbidden();
        $this->actingAs($marketing)->postJson('/crm/e01/customers/'.$id.'/tags', ['tags' => ['vip']])->assertForbidden();
        $this->actingAs($marketing)->getJson('/crm/e01/customers/'.$id)->assertOk()->assertJsonPath('notes.0.note', 'Hay ngồi bàn gần cửa sổ');
        // Thu ngân chỉ tra cứu, không xem ghi chú/hồ sơ chi tiết.
        $this->actingAs($cashier)->getJson('/crm/e01/customers/'.$id)->assertForbidden();
    }

    public function test_marketing_consent_is_recorded_per_channel_with_source_version_and_can_be_withdrawn(): void
    {
        $owner = $this->makeStaff('owner');
        $marketing = $this->makeStaff('marketing');
        $id = $this->customer();

        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/consent', ['channel' => 'email', 'action' => 'grant', 'source' => 'counter'])
            ->assertStatus(422)->assertJsonValidationErrors('version');

        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/consent', [
            'channel' => 'email', 'action' => 'grant', 'source' => 'paper_form', 'version' => 'CS-2026.1',
        ])->assertOk()->assertJsonPath('data.marketing_email', true)->assertJsonPath('data.marketing_sms', false);
        $customer = DB::table('customers')->find($id);
        $this->assertTrue((bool) $customer->marketing_email);
        $this->assertNotNull($customer->marketing_consent_at);
        $log = DB::table('audit_logs')->where('action', 'e01.consent.granted')->where('subject_id', $id)->first();
        $this->assertSame(['channel' => 'email', 'source' => 'paper_form', 'version' => 'CS-2026.1'], json_decode($log->details, true));

        $this->actingAs($owner)->postJson('/crm/e01/customers/'.$id.'/consent', [
            'channel' => 'email', 'action' => 'withdraw', 'source' => 'phone', 'version' => 'CS-2026.1',
        ])->assertOk();
        $customer = DB::table('customers')->find($id);
        $this->assertFalse((bool) $customer->marketing_email);
        $this->assertNull($customer->marketing_consent_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'e01.consent.withdrawn', 'subject_id' => $id]);

        $this->actingAs($marketing)->postJson('/crm/e01/customers/'.$id.'/consent', [
            'channel' => 'sms', 'action' => 'grant', 'source' => 'counter', 'version' => 'v1',
        ])->assertForbidden();
    }

    public function test_legacy_customers_without_code_get_a_stable_unique_code(): void
    {
        $owner = $this->makeStaff('owner');
        $a = $this->customer();
        $b = $this->customer();

        $this->actingAs($owner)->postJson('/crm/e01/customers/assign-codes')->assertOk()->assertJsonPath('count', 2);
        $codeA = DB::table('customers')->where('id', $a)->value('code');
        $codeB = DB::table('customers')->where('id', $b)->value('code');
        $this->assertNotNull($codeA);
        $this->assertNotSame($codeA, $codeB);

        // Chạy lại không đổi mã.
        $this->actingAs($owner)->postJson('/crm/e01/customers/assign-codes')->assertOk()->assertJsonPath('count', 0);
        $this->assertSame($codeA, DB::table('customers')->where('id', $a)->value('code'));
    }
}
