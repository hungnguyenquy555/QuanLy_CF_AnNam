<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chief contract for D07 / D08 (docs/contract-requests/D07.md, D08.md, 2026-12-06).
 * Payroll rules and period entries move out of audit_logs; finance voucher metadata and recurring
 * templates move out of document_records. Money is integer VND (BR-02).
 */
return new class extends Migration
{
    public function up(): void
    {
        // D07.01..D07.04 — effective-dated pay rate per employee (scope=employee) or branch policy (scope=branch).
        Schema::create('payroll_employee_rules', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 10)->default('employee');
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('pay_basis', 10)->nullable();
            $table->unsignedBigInteger('hourly_rate')->default(0);
            $table->unsignedBigInteger('shift_rate')->default(0);
            $table->json('shift_rates')->nullable();
            $table->unsignedBigInteger('monthly_salary')->default(0);
            $table->unsignedSmallInteger('standard_days')->nullable();
            $table->unsignedSmallInteger('standard_hours')->nullable();
            $table->string('monthly_proration', 10)->nullable();
            $table->unsignedSmallInteger('overtime_multiplier_pct')->nullable();
            $table->unsignedTinyInteger('deduction_cap_pct')->nullable();
            $table->date('effective_date');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['scope', 'branch_id', 'user_id', 'effective_date'], 'payroll_rules_lookup_idx');
        });

        // D07.05..D07.09 — allowances, bonuses, deductions, advances and tip pools of a pay period.
        Schema::create('payroll_period_entries', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            $table->string('period', 7);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->unsignedBigInteger('amount');
            $table->string('allowance_type', 20)->nullable();
            $table->string('title', 120)->nullable();
            $table->unsignedSmallInteger('min_shifts')->default(0);
            $table->unsignedSmallInteger('max_late_count')->nullable();
            $table->string('reason', 255)->nullable();
            $table->unsignedTinyInteger('max_percent_cap')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('distribution_rule', 20)->nullable();
            $table->json('eligible_user_ids')->nullable();
            $table->date('advanced_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->string('status', 12)->default('active');
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['branch_id', 'kind', 'period', 'status'], 'payroll_entries_period_idx');
            $table->index(['user_id', 'kind']);
        });

        // D08.17 — recurring income / expense templates that generate draft vouchers.
        Schema::create('finance_recurring_templates', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('title', 160);
            $table->string('direction', 10);
            $table->string('category_code', 40);
            $table->unsignedBigInteger('amount');
            $table->string('fund', 20);
            $table->string('frequency', 12);
            $table->date('next_due_date');
            $table->string('counterparty', 120)->nullable();
            $table->string('description', 255)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('generated_count')->default(0);
            $table->timestamp('last_generated_at')->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['active', 'next_due_date']);
        });

        // D08.03..D08.22 — voucher metadata as real columns (searchable, filterable by date in SQL).
        Schema::table('finance_vouchers', function (Blueprint $table) {
            $table->string('voucher_code', 40)->nullable()->unique()->after('id');
            $table->string('nature', 30)->nullable()->after('category_code');
            $table->date('occurred_at')->nullable()->after('status');
            $table->date('paid_at')->nullable()->after('occurred_at');
            $table->string('counterparty', 120)->nullable();
            $table->string('expense_period', 30)->nullable();
            $table->string('invoice_no', 60)->nullable();
            $table->string('campaign_code', 60)->nullable();
            $table->string('equipment_name', 120)->nullable();
            $table->string('shipping_scope', 30)->nullable();
            $table->string('reason', 255)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->foreignId('reversal_of_id')->nullable()->constrained('finance_vouchers')->nullOnDelete();
            $table->foreignId('reversed_by_id')->nullable()->constrained('finance_vouchers')->nullOnDelete();
            $table->string('reversal_mode', 20)->nullable();
            $table->foreignId('recurring_template_id')->nullable()->constrained('finance_recurring_templates')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->json('extra')->nullable();
            $table->index(['occurred_at', 'direction']);
            $table->index('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('finance_vouchers', function (Blueprint $table) {
            $table->dropIndex(['occurred_at', 'direction']);
            $table->dropIndex(['paid_at']);
            $table->dropUnique(['voucher_code']);
            foreach (['approved_by', 'rejected_by', 'reversal_of_id', 'reversed_by_id', 'recurring_template_id', 'branch_id'] as $foreign) {
                $table->dropConstrainedForeignId($foreign);
            }
            $table->dropColumn([
                'voucher_code', 'nature', 'occurred_at', 'paid_at', 'counterparty', 'expense_period', 'invoice_no',
                'campaign_code', 'equipment_name', 'shipping_scope', 'reason', 'approved_at', 'rejected_at',
                'reject_reason', 'reversal_mode', 'extra',
            ]);
        });
        Schema::dropIfExists('finance_recurring_templates');
        Schema::dropIfExists('payroll_period_entries');
        Schema::dropIfExists('payroll_employee_rules');
    }
};
