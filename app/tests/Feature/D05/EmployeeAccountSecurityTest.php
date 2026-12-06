<?php

namespace Tests\Feature\D05;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeAccountSecurityTest extends TestCase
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

    public function test_regular_staff_receive_403_across_d05_while_manager_and_users_manage_allowed(): void
    {
        $owner = $this->createOwner();
        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-SEC-01',
            'full_name' => 'Nhân viên kiểm thử',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['accountant', 'warehouse', 'marketing', 'cashier', 'waiter', 'barista'] as $role) {
            $staff = User::factory()->create(['role' => $role, 'active' => true]);
            $this->actingAs($staff)->get('/mgmt/d05')->assertForbidden();
            $this->actingAs($staff)->get('/mgmt/d05/export')->assertForbidden();
            $this->actingAs($staff)->get('/mgmt/d05/export?include_sensitive=1')->assertForbidden();
            $this->actingAs($staff)->post('/mgmt/d05/employees', [
                'full_name' => 'Không được phép',
                'employment_type' => 'full_time',
            ])->assertForbidden();
            $this->actingAs($staff)->get("/mgmt/d05/employees/{$employeeId}")->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}", [])->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/avatar", [])->assertForbidden();
            $this->actingAs($staff)->get("/mgmt/d05/employees/{$employeeId}/avatar")->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/contracts", [])->assertForbidden();
            $this->actingAs($staff)->get("/mgmt/d05/employees/{$employeeId}/contracts/1")->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/account", [])->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/roles", [])->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/branch", [])->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/lock", [])->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/unlock", [])->assertForbidden();
            $this->actingAs($staff)->post("/mgmt/d05/employees/{$employeeId}/resign", [])->assertForbidden();
        }

        // Manager is allowed
        $manager = User::factory()->create(['role' => 'manager', 'active' => true]);
        $this->actingAs($manager)->get('/mgmt/d05')->assertOk();

        // Non-manager with explicit users.manage permission is allowed
        $hrCashier = User::factory()->create(['role' => 'cashier', 'active' => true]);
        DB::table('role_permissions')->updateOrInsert(
            ['role' => 'cashier', 'permission' => 'users.manage'],
            ['allowed' => true, 'created_at' => now(), 'updated_at' => now()]
        );
        $this->actingAs($hrCashier)->get('/mgmt/d05')->assertOk();

        // Clean up permission override
        DB::table('role_permissions')->where('role', 'cashier')->where('permission', 'users.manage')->update(['allowed' => false]);

        // Manager cannot assign owner role or modify/lock/resign an owner account (403)
        $ownerEmployeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-OWN-01',
            'user_id' => $owner->id,
            'full_name' => $owner->name,
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($manager)->post("/mgmt/d05/employees/{$ownerEmployeeId}/lock", ['reason' => 'Thử'])->assertForbidden();
        $this->actingAs($manager)->post("/mgmt/d05/employees/{$ownerEmployeeId}/resign", ['resigned_at' => '2026-12-06'])->assertForbidden();
        $this->actingAs($manager)->post("/mgmt/d05/employees/{$ownerEmployeeId}/roles", ['role' => 'cashier'])->assertForbidden();
        $this->actingAs($manager)->post("/mgmt/d05/employees/{$ownerEmployeeId}", [
            'full_name' => 'Đổi tên chủ quán',
            'employment_type' => 'full_time',
        ])->assertForbidden();
        $this->actingAs($manager)->post("/mgmt/d05/employees/{$employeeId}/account", [
            'email' => 'escalate@annam.test',
            'password' => 'SecretPass1234',
            'role' => 'owner',
        ])->assertForbidden();
    }

    public function test_d05_11_and_12_create_account_hashes_password_and_assigns_roles_with_idempotency(): void
    {
        $owner = $this->createOwner();
        $branchId = DB::table('branches')->where('is_default', true)->value('id');

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-ACC-01',
            'branch_id' => $branchId,
            'full_name' => 'Hoàng Lan Anh',
            'phone' => '0911222333',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $rawPassword = 'MatKhauAnToan123!';
        $key = (string) Str::uuid();

        $payload = [
            'request_key' => $key,
            'email' => 'lan.anh@annam.test',
            'password' => $rawPassword,
            'role' => 'waiter',
            'extra_roles' => ['barista'],
        ];

        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/account", $payload)->assertRedirect();

        // Replay with same key
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/account", $payload)->assertRedirect();
        $this->assertEquals(1, DB::table('users')->where('email', 'lan.anh@annam.test')->count());

        // Same key with different payload => 409 Conflict
        $conflictPayload = $payload;
        $conflictPayload['email'] = 'khac.email@annam.test';
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/account", $conflictPayload)->assertSessionHasErrors('action');
        $this->actingAs($owner)->postJson("/mgmt/d05/employees/{$employeeId}/account", $conflictPayload)->assertStatus(409);

        $user = DB::table('users')->where('email', 'lan.anh@annam.test')->first();
        $this->assertNotNull($user);
        $this->assertNotEquals($rawPassword, $user->password);
        $this->assertTrue(Hash::check($rawPassword, $user->password));
        $this->assertDatabaseHas('employees', ['id' => $employeeId, 'user_id' => $user->id]);
        $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_code' => 'waiter']);
        $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_code' => 'barista']);

        // Ensure raw password is never logged in audit_logs
        $audit = DB::table('audit_logs')->where('action', 'd05.account_created')->where('subject_id', $user->id)->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($rawPassword, (string) $audit->details);
        $this->assertStringNotContainsString($rawPassword, (string) $audit->after_snapshot);

        // D05.12 reassign roles
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/roles", [
            'role' => 'cashier',
            'extra_roles' => ['waiter'],
            'reason' => 'Chuyển sang thu ngân kiêm phục vụ',
        ])->assertRedirect();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'role' => 'cashier']);
        $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_code' => 'cashier']);
        $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_code' => 'waiter']);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $user->id, 'role_code' => 'barista']);
    }

    public function test_d05_14_and_15_lock_revokes_sessions_and_unlock_strips_out_of_scope_roles(): void
    {
        $owner = $this->createOwner();
        $branchA = DB::table('branches')->where('is_default', true)->value('id');
        $branchB = DB::table('branches')->insertGetId([
            'name' => 'Cơ sở phụ',
            'code' => 'SUB',
            'timezone' => 'Asia/Ho_Chi_Minh',
            'active' => true,
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $staff = User::factory()->create([
            'role' => 'cashier',
            'branch_id' => $branchA,
            'active' => true,
            'password' => 'MatKhauNhanVien123!',
            'remember_token' => 'token-bi-thu-hoi',
        ]);

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-LOCK-01',
            'user_id' => $staff->id,
            'branch_id' => $branchA,
            'full_name' => $staff->name,
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Seed active session + an out-of-scope branch role + an owner role escalation in user_roles
        DB::table('sessions')->insert([
            'id' => 'sess-lock-test-1',
            'user_id' => $staff->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => $staff->id, 'role_code' => 'cashier', 'branch_id' => $branchA, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $staff->id, 'role_code' => 'warehouse', 'branch_id' => $branchB, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $staff->id, 'role_code' => 'owner', 'branch_id' => $branchA, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // D05.14 Lock account
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/lock", [
            'reason' => 'Tạm khóa kiểm tra giao ca',
        ])->assertRedirect();

        $this->assertDatabaseHas('users', ['id' => $staff->id, 'active' => false, 'remember_token' => null]);
        $this->assertDatabaseHas('employees', ['id' => $employeeId, 'status' => 'suspended']);
        $this->assertEquals(0, DB::table('sessions')->where('user_id', $staff->id)->count());

        // Locked account cannot log in
        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'MatKhauNhanVien123!',
        ])->assertSessionHasErrors('email');

        // D05.15 Unlock account => reactivates but strips out-of-scope roles (branchB warehouse & unauthorized owner)
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/unlock", [
            'reason' => 'Đã kiểm tra xong',
        ])->assertRedirect();

        $this->assertDatabaseHas('users', ['id' => $staff->id, 'active' => true, 'role' => 'cashier']);
        $this->assertDatabaseHas('employees', ['id' => $employeeId, 'status' => 'active']);
        $this->assertDatabaseHas('user_roles', ['user_id' => $staff->id, 'role_code' => 'cashier', 'branch_id' => $branchA]);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $staff->id, 'role_code' => 'warehouse']);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $staff->id, 'role_code' => 'owner']);
    }

    public function test_d05_16_resign_revokes_sessions_blocks_login_and_preserves_history(): void
    {
        $owner = $this->createOwner();
        $branchId = DB::table('branches')->where('is_default', true)->value('id');

        $staff = User::factory()->create([
            'role' => 'waiter',
            'branch_id' => $branchId,
            'active' => true,
            'password' => 'MatKhauPhucVu123!',
            'remember_token' => 'token-nghi-viec',
        ]);

        $employeeId = DB::table('employees')->insertGetId([
            'code' => 'NV-RESIGN-01',
            'user_id' => $staff->id,
            'branch_id' => $branchId,
            'full_name' => 'Võ Thành Nam',
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Historical session, order, and payment
        DB::table('sessions')->insert([
            'id' => 'sess-resign-1',
            'user_id' => $staff->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);
        $tableId = DB::table('cafe_tables')->insertGetId([
            'name' => 'Bàn T1', 'qr_token' => Str::random(32), 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $tableSessionId = DB::table('table_sessions')->insertGetId([
            'cafe_table_id' => $tableId, 'status' => 'closed', 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'table_session_id' => $tableSessionId,
            'waiter_id' => $staff->id,
            'branch_id' => $branchId,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payments')->insert([
            'order_id' => $orderId,
            'user_id' => $staff->id,
            'method' => 'cash',
            'amount' => 55000,
            'request_key' => (string) Str::uuid(),
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // D05.16 Resign
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/resign", [
            'resigned_at' => '2026-12-06',
            'handover_note' => 'Đã bàn giao thẻ nhân viên và đồng phục',
            'reason' => 'Nghỉ việc theo nguyện vọng',
        ])->assertRedirect();

        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'status' => 'resigned',
            'resigned_at' => '2026-12-06',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $staff->id,
            'active' => false,
            'remember_token' => null,
        ]);
        $this->assertEquals(0, DB::table('sessions')->where('user_id', $staff->id)->count());

        // Historical records remain intact
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'waiter_id' => $staff->id]);
        $this->assertDatabaseHas('payments', ['order_id' => $orderId, 'user_id' => $staff->id, 'amount' => 55000]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'd05.employee_resigned',
            'subject_type' => 'employee',
            'subject_id' => $employeeId,
        ]);

        // Cannot unlock a resigned employee directly
        $this->actingAs($owner)->postJson("/mgmt/d05/employees/{$employeeId}/unlock", [
            'reason' => 'Thử mở lại',
        ])->assertStatus(422);

        // Resigned staff cannot log in
        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'MatKhauPhucVu123!',
        ])->assertSessionHasErrors('email');
    }

    public function test_d05_srs_acceptance_create_waiter_block_profit_and_resign(): void
    {
        $owner = $this->createOwner();

        // 1. Tạo nhân viên
        $this->actingAs($owner)->post('/mgmt/d05/employees', [
            'code' => 'NV-ACPT-01',
            'full_name' => 'Lý Phục Vụ',
            'department' => 'waiter',
            'employment_type' => 'full_time',
            'status' => 'active',
        ])->assertRedirect();

        $employeeId = (int) DB::table('employees')->where('code', 'NV-ACPT-01')->value('id');

        // 2. Cấp tài khoản với quyền phục vụ (waiter)
        $password = 'PhucVuAnToan123!';
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/account", [
            'email' => 'phucvu.accept@annam.test',
            'password' => $password,
            'role' => 'waiter',
        ])->assertRedirect();

        $waiterUser = User::where('email', 'phucvu.accept@annam.test')->firstOrFail();

        // 3. Thử xem báo cáo/lợi nhuận và quản lý nhân viên bị chặn (403)
        $this->assertFalse(\App\Domains\Shared\RbacService::allowed('reports.profit', $waiterUser));
        $this->actingAs($waiterUser)->get('/admin/reports')->assertForbidden();
        $this->actingAs($waiterUser)->get('/mgmt/d05')->assertForbidden();

        // 4. Ghi nhận nghỉ việc => không đăng nhập lại được
        $this->actingAs($owner)->post("/mgmt/d05/employees/{$employeeId}/resign", [
            'resigned_at' => '2026-12-06',
            'reason' => 'Nghỉ việc cuối năm',
        ])->assertRedirect();

        $this->post('/login', [
            'email' => 'phucvu.accept@annam.test',
            'password' => $password,
        ])->assertSessionHasErrors('email');
    }

    public function test_d05_14_to_16_blocks_self_lock_self_resign_and_last_active_owner(): void
    {
        $owner1 = $this->createOwner();
        $owner1EmpId = DB::table('employees')->insertGetId([
            'code' => 'NV-OWN-SELF',
            'user_id' => $owner1->id,
            'full_name' => $owner1->name,
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Cannot self-lock or self-resign
        $this->actingAs($owner1)->postJson("/mgmt/d05/employees/{$owner1EmpId}/lock", ['reason' => 'Tự khóa'])->assertStatus(422);
        $this->actingAs($owner1)->postJson("/mgmt/d05/employees/{$owner1EmpId}/resign", ['resigned_at' => '2026-12-06'])->assertStatus(422);

        // Cannot demote the last active owner
        $this->actingAs($owner1)->postJson("/mgmt/d05/employees/{$owner1EmpId}/roles", ['role' => 'manager'])->assertStatus(422);

        // With a second active owner, owner2 CAN lock/resign owner1; then owner2 is the last active owner and cannot be demoted
        $owner2 = $this->createOwner();
        $owner2EmpId = DB::table('employees')->insertGetId([
            'code' => 'NV-OWN-TWO',
            'user_id' => $owner2->id,
            'full_name' => $owner2->name,
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner2)->post("/mgmt/d05/employees/{$owner1EmpId}/lock", ['reason' => 'Chuyển giao'])->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $owner1->id, 'active' => false]);

        // Now owner2 is the only active owner => cannot demote owner2
        $this->actingAs($owner2)->postJson("/mgmt/d05/employees/{$owner2EmpId}/roles", ['role' => 'manager'])->assertStatus(422);
    }
}
