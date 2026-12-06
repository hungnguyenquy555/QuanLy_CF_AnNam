<?php

namespace Tests\Feature\D05;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeProfileTest extends TestCase
{
    use RefreshDatabase;

    private function createOwner(): User
    {
        return User::factory()->create([
            'role' => 'owner',
            'active' => true,
            'two_factor_confirmed_at' => now(),
        ]);
    }

    public function test_d05_01_to_09_and_13_create_update_code_contact_hire_position_department_type_branch(): void
    {
        $owner = $this->createOwner();
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'Cơ sở Quận 1',
            'code' => 'Q1',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D05.01 + D05.03 (auto code via DocumentSequenceService) + D05.05..D05.09 + D05.13
        $response = $this->actingAs($owner)->post('/mgmt/d05/employees', [
            'full_name' => 'Nguyễn Văn An',
            'phone' => '0909123456',
            'email' => 'an.nguyen@annam.test',
            'branch_id' => $branchId,
            'hire_date' => '2026-01-15',
            'position' => 'Pha chế trưởng',
            'department' => 'barista',
            'employment_type' => 'full_time',
            'hourly_rate' => 35000,
            'shift_rate' => 280000,
            'monthly_salary' => 9500000,
            'status' => 'active',
        ]);

        $employee = DB::table('employees')->where('full_name', 'Nguyễn Văn An')->first();
        $this->assertNotNull($employee);
        $this->assertStringStartsWith('NV-B'.$branchId.'-', $employee->code);
        $response->assertRedirect(route('d05.employees.show', $employee->id));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd05.employee_created',
            'subject_type' => 'employee',
            'subject_id' => $employee->id,
        ]);

        // D05.02 + D05.03 + D05.06..D05.09 edit profile & stable code
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employee->id}", [
            'code' => 'NV-AN-01',
            'full_name' => 'Nguyễn Văn An (Cập nhật)',
            'phone' => '0909999888',
            'email' => 'an.updated@annam.test',
            'branch_id' => $branchId,
            'hire_date' => '2026-02-01',
            'position' => 'Quản lý ca',
            'department' => 'management',
            'employment_type' => 'part_time',
            'hourly_rate' => 45000,
            'shift_rate' => 320000,
            'monthly_salary' => 11000000,
            'status' => 'probation',
            'reason' => 'Điều chỉnh ngày nhận việc chính thức',
        ])->assertRedirect();

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'code' => 'NV-AN-01',
            'full_name' => 'Nguyễn Văn An (Cập nhật)',
            'hire_date' => '2026-02-01',
            'position' => 'Quản lý ca',
            'department' => 'management',
            'employment_type' => 'part_time',
            'monthly_salary' => 11000000,
            'status' => 'probation',
        ]);

        // D05.13 reassign branch
        $newBranchId = DB::table('branches')->where('is_default', true)->value('id') ?? $branchId;
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employee->id}/branch", [
            'branch_id' => $newBranchId,
            'reason' => 'Điều chuyển về cơ sở chính',
        ])->assertRedirect();

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'branch_id' => $newBranchId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd05.branch_assigned',
            'subject_type' => 'employee',
            'subject_id' => $employee->id,
        ]);
    }

    public function test_d05_01_create_employee_idempotency_replay_and_conflict(): void
    {
        $owner = $this->createOwner();
        $key = (string) Str::uuid();
        $branchId = DB::table('branches')->where('is_default', true)->value('id');

        $payload = [
            'request_key' => $key,
            'code' => 'NV-IDEM-01',
            'full_name' => 'Trần Thị Bình',
            'branch_id' => $branchId,
            'employment_type' => 'full_time',
            'status' => 'active',
        ];

        $this->actingAs($owner)->post('/mgmt/d05/employees', $payload)->assertRedirect();
        $this->assertEquals(1, DB::table('employees')->where('code', 'NV-IDEM-01')->count());

        // Same key + same payload => replay without creating duplicate
        $this->actingAs($owner)->post('/mgmt/d05/employees', $payload)->assertRedirect();
        $this->assertEquals(1, DB::table('employees')->where('code', 'NV-IDEM-01')->count());

        // Same key + different payload => 409 Conflict (JSON) and error flash (Web)
        $payload['full_name'] = 'Trần Thị Khác';
        $this->actingAs($owner)->post('/mgmt/d05/employees', $payload)->assertSessionHasErrors('action');
        $this->actingAs($owner)->postJson('/mgmt/d05/employees', $payload)->assertStatus(409);
    }

    public function test_d05_04_and_d05_10_private_avatar_and_contract_documents(): void
    {
        Storage::fake('local');
        $owner = $this->createOwner();

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-DOC-01',
            'full_name' => 'Lê Minh Châu',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D05.04 upload private avatar (1x1 valid PNG without requiring GD extension)
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/avatar", [
            'avatar' => UploadedFile::fake()->createWithContent('avatar.png', $pngBytes),
        ])->assertRedirect();

        $avatarPath = DB::table('employees')->where('id', $employeeId)->value('avatar_path');
        $this->assertNotNull($avatarPath);
        Storage::disk('local')->assertExists($avatarPath);

        $this->actingAs($owner)->get("/mgmt/d05/employees/{$employeeId}/avatar")->assertOk();

        // D05.10 upload private contract
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/contracts", [
            'kind' => 'contract',
            'title' => 'Hợp đồng thử việc 2026',
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-05-01',
            'review_note' => 'Lưu nội bộ',
            'file' => UploadedFile::fake()->create('hdld.pdf', 50, 'application/pdf'),
        ])->assertRedirect();

        $doc = DB::table('document_records')->where('title', 'Hợp đồng thử việc 2026')->first();
        $this->assertNotNull($doc);
        Storage::disk('local')->assertExists($doc->file_path);

        $this->actingAs($owner)
            ->get("/mgmt/d05/employees/{$employeeId}/contracts/{$doc->id}")
            ->assertOk();

        // Regular staff cannot access private avatar or contract
        $cashier = User::factory()->create(['role' => 'cashier', 'active' => true]);
        $this->actingAs($cashier)->get("/mgmt/d05/employees/{$employeeId}/avatar")->assertForbidden();
        $this->actingAs($cashier)->get("/mgmt/d05/employees/{$employeeId}/contracts/{$doc->id}")->assertForbidden();
    }

    public function test_d05_20_export_omits_sensitive_fields_by_default(): void
    {
        $owner = $this->createOwner();

        DB::table('employees')->insert([
            'code' => 'NV-EXP-01',
            'full_name' => 'Phạm Quốc Dũng',
            'phone' => '0987654321',
            'email' => 'secret.dung@annam.test',
            'position' => 'Thu ngân',
            'department' => 'cashier',
            'employment_type' => 'full_time',
            'hourly_rate' => 42000,
            'shift_rate' => 300000,
            'monthly_salary' => 12345678,
            'contract_note' => 'Ghi chú lương bí mật',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get('/mgmt/d05/export');
        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('NV-EXP-01', $csv);
        $this->assertStringContainsString('Phạm Quốc Dũng', $csv);
        // Sensitive fields MUST NOT appear in default export
        $this->assertStringNotContainsString('0987654321', $csv);
        $this->assertStringNotContainsString('secret.dung@annam.test', $csv);
        $this->assertStringNotContainsString('12345678', $csv);
        $this->assertStringNotContainsString('Ghi chú lương bí mật', $csv);
        $this->assertStringNotContainsString('Lương tháng', $csv);
    }
}
