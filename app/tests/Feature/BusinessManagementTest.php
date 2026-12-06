<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_open_business_core_and_record_expense_debt_and_attendance(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'two_factor_confirmed_at' => now(),
        ]);

        $this->actingAs($owner)
            ->get('/admin/business')
            ->assertOk()
            ->assertSee('Quản trị kinh doanh');

        $this->post('/admin/business/expenses', [
            'occurred_at' => now()->format('Y-m-d\TH:i'),
            'category' => 'Điện',
            'amount' => 500000,
            'description' => 'Tiền điện tháng',
            'payment_method' => 'cash',
        ])->assertRedirect();
        $this->assertDatabaseHas('business_expenses', [
            'category' => 'Điện',
            'amount' => 500000,
            'description' => 'Tiền điện tháng',
        ]);

        $this->post('/admin/business/debts', [
            'party_name' => 'Công ty ABC',
            'kind' => 'payable',
            'amount' => 2000000,
            'paid_amount' => 500000,
            'due_on' => now()->addMonth()->toDateString(),
            'status' => 'open',
            'note' => 'Thanh toán nguyên liệu',
        ]);
        $this->assertDatabaseHas('business_debts', [
            'party_name' => 'Công ty ABC',
            'kind' => 'payable',
            'paid_amount' => 500000,
        ]);

        $this->post('/admin/business/attendance', [
            'user_id' => $owner->id,
            'work_date' => now()->toDateString(),
            'action' => 'in',
            'note' => 'Ca sáng',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $owner->id,
            'work_date' => now()->toDateString(),
            'status' => 'present',
        ]);
    }
}
