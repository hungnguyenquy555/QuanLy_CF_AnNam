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

    public function test_d05_05_10_20_salary_contracts_and_sensitive_export_require_owner_or_users_manage(): void
    {
        Storage::fake('local');
        $owner = $this->createOwner();
        $branchId = DB::table('branches')->where('is_default', true)->value('id');

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-SENS-01',
            'branch_id' => $branchId,
            'full_name' => 'Nguyễn Bảo Mật',
            'phone' => '0909111222',
            'email' => 'baomat@annam.test',
            'employment_type' => 'full_time',
            'hourly_rate' => 55000,
            'shift_rate' => 350000,
            'monthly_salary' => 15500000,
            'contract_note' => 'Hợp đồng bí mật 2026',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Owner uploads contract document
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/contracts", [
            'kind' => 'contract',
            'title' => 'HĐLĐ Chính Thức 2026',
            'file' => UploadedFile::fake()->create('hdld-chinh-thuc.pdf', 30, 'application/pdf'),
        ])->assertRedirect();
        $docId = (int) DB::table('document_records')->where('title', 'HĐLĐ Chính Thức 2026')->value('id');

        // Manager WITHOUT users.manage cannot see/edit/upload/download/export sensitive compensation & contracts
        $manager = User::factory()->create(['role' => 'manager', 'branch_id' => $branchId, 'active' => true]);

        $showResponse = $this->actingAs($manager)->get("/mgmt/d05/employees/{$employeeId}");
        $showResponse->assertOk()
            ->assertDontSee('15500000')
            ->assertDontSee('350000')
            ->assertDontSee('Hợp đồng bí mật 2026')
            ->assertDontSee('HĐLĐ Chính Thức 2026');

        // Manager cannot set salary/contract_note on create
        $this->actingAs($manager)->post('/mgmt/d05/employees', [
            'code' => 'NV-MGR-ADD',
            'full_name' => 'Nhân viên do quản lý tạo',
            'branch_id' => $branchId,
            'employment_type' => 'full_time',
            'hourly_rate' => 99000,
            'shift_rate' => 880000,
            'monthly_salary' => 25000000,
            'contract_note' => 'Không được lưu',
            'status' => 'active',
        ])->assertRedirect();
        $this->assertDatabaseHas('employees', [
            'code' => 'NV-MGR-ADD',
            'hourly_rate' => 0,
            'shift_rate' => 0,
            'monthly_salary' => 0,
            'contract_note' => null,
        ]);

        // Manager cannot overwrite salary/contract_note on update
        $this->actingAs($manager)->post("/mgmt/d05/employees/{$employeeId}", [
            'code' => 'NV-SENS-01',
            'full_name' => 'Nguyễn Bảo Mật',
            'branch_id' => $branchId,
            'employment_type' => 'full_time',
            'hourly_rate' => 1000,
            'shift_rate' => 1000,
            'monthly_salary' => 1000,
            'contract_note' => 'Bị ghi đè trái phép',
        ])->assertRedirect();
        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'hourly_rate' => 55000,
            'shift_rate' => 350000,
            'monthly_salary' => 15500000,
            'contract_note' => 'Hợp đồng bí mật 2026',
        ]);

        $this->actingAs($manager)->post("/mgmt/d05/employees/{$employeeId}/contracts", [
            'kind' => 'contract',
            'title' => 'Trái phép',
            'file' => UploadedFile::fake()->create('illegal.pdf', 10, 'application/pdf'),
        ])->assertForbidden();
        $this->actingAs($manager)->get("/mgmt/d05/employees/{$employeeId}/contracts/{$docId}")->assertForbidden();
        $this->actingAs($manager)->get('/mgmt/d05/export?include_sensitive=1')->assertForbidden();

        // Grant users.manage to manager => allowed to view/download contracts & export sensitive CSV
        DB::table('role_permissions')->updateOrInsert(
            ['role' => 'manager', 'permission' => 'users.manage'],
            ['allowed' => true, 'created_at' => now(), 'updated_at' => now()]
        );

        $this->actingAs($manager)->get("/mgmt/d05/employees/{$employeeId}")
            ->assertOk()
            ->assertSee('15500000')
            ->assertSee('Hợp đồng bí mật 2026')
            ->assertSee('HĐLĐ Chính Thức 2026');

        $this->actingAs($manager)->get("/mgmt/d05/employees/{$employeeId}/contracts/{$docId}")->assertOk();

        $sensitiveExport = $this->actingAs($manager)->get('/mgmt/d05/export?include_sensitive=1');
        $sensitiveExport->assertOk();
        $sensitiveCsv = $sensitiveExport->streamedContent();
        $this->assertStringContainsString('0909111222', $sensitiveCsv);
        $this->assertStringContainsString('baomat@annam.test', $sensitiveCsv);
        $this->assertStringContainsString('15500000', $sensitiveCsv);
        $this->assertStringNotContainsString('Hợp đồng bí mật 2026', $sensitiveCsv);

        DB::table('role_permissions')->where('role', 'manager')->where('permission', 'users.manage')->update(['allowed' => false]);
    }

    public function test_d05_20_export_prevents_csv_formula_injection(): void
    {
        $owner = $this->createOwner();
        DB::table('employees')->insert([
            'code' => 'NV-CSV-01',
            'full_name' => '=CMD("calc")',
            'position' => '+SUM(A1:A2)',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $csv = $this->actingAs($owner)->get('/mgmt/d05/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=CMD(\"\"calc\"\")", $csv);
        $this->assertStringContainsString("'+SUM(A1:A2)", $csv);
    }

    public function test_d05_status_transition_guards_and_no_hard_delete(): void
    {
        $owner = $this->createOwner();
        $staff = User::factory()->create(['role' => 'waiter', 'active' => true]);
        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-GUARD-01',
            'user_id' => $staff->id,
            'full_name' => 'Phạm Trạng Thái',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Hard delete route is prohibited (405)
        $this->actingAs($owner)->delete("/mgmt/d05/employees/{$employeeId}")->assertStatus(405);

        // Cannot switch active -> resigned or suspended directly via update profile
        $this->actingAs($owner)->postJson("/mgmt/d05/employees/{$employeeId}", [
            'full_name' => 'Phạm Trạng Thái',
            'employment_type' => 'full_time',
            'status' => 'resigned',
        ])->assertStatus(422);

        $this->actingAs($owner)->postJson("/mgmt/d05/employees/{$employeeId}", [
            'full_name' => 'Phạm Trạng Thái',
            'employment_type' => 'full_time',
            'status' => 'suspended',
        ])->assertStatus(422);

        // Lock then try to reactivate via update (must use unlock)
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/lock")->assertRedirect();
        $this->actingAs($owner)->postJson("/mgmt/d05/employees/{$employeeId}", [
            'full_name' => 'Phạm Trạng Thái',
            'employment_type' => 'full_time',
            'status' => 'active',
        ])->assertStatus(422);

        // Resign then try to switch back to active via update
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/resign", [
            'resigned_at' => '2026-12-06',
        ])->assertRedirect();
        $this->actingAs($owner)->postJson("/mgmt/d05/employees/{$employeeId}", [
            'full_name' => 'Phạm Trạng Thái',
            'employment_type' => 'full_time',
            'status' => 'active',
        ])->assertStatus(422);
    }

    public function test_d05_branch_scope_blocks_cross_branch_manager_access(): void
    {
        $branchA = DB::table('branches')->where('is_default', true)->value('id')
            ?? DB::table('branches')->insertGetId([
                'name' => 'Chi nhánh A', 'code' => 'BRA', 'timezone' => 'Asia/Ho_Chi_Minh', 'active' => true, 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        $branchB = DB::table('branches')->insertGetId([
            'name' => 'Chi nhánh B', 'code' => 'BRB', 'timezone' => 'Asia/Ho_Chi_Minh', 'active' => true, 'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $managerA = User::factory()->create(['role' => 'manager', 'branch_id' => $branchA, 'active' => true]);
        $empB = DB::table('employees')->insertGetId([
            'code' => 'NV-BRB-01',
            'branch_id' => $branchB,
            'full_name' => 'Nhân viên Chi nhánh B',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($managerA)->get("/mgmt/d05/employees/{$empB}")->assertForbidden();
        $this->actingAs($managerA)->post("/mgmt/d05/employees/{$empB}", [
            'full_name' => 'Sửa chéo chi nhánh',
            'employment_type' => 'full_time',
        ])->assertForbidden();
        $this->actingAs($managerA)->post("/mgmt/d05/employees/{$empB}/branch", [
            'branch_id' => $branchA,
        ])->assertForbidden();
        $this->actingAs($managerA)->post('/mgmt/d05/employees', [
            'full_name' => 'Tạo chéo chi nhánh',
            'branch_id' => $branchB,
            'employment_type' => 'full_time',
        ])->assertForbidden();
    }
}
