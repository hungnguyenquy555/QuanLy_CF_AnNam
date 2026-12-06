<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chief contract for D09 / D10 (docs/contract-requests/D09.md, D10.md, 2026-12-06).
 * Fund custodians, opening-balance requests and reconciliation cases move out of settings / audit_logs;
 * debts get real links (customer, order, document, approver) and payments get reversal / voucher links.
 * Money is integer VND (BR-02); financial rows are never cascade-deleted (BR-04).
 */
return new class extends Migration
{
    public function up(): void
    {
        // D09.01, D09.02 — fund custodian, full account number (encrypted cast in code), POS default routing.
        Schema::table('finance_accounts', function (Blueprint $table) {
            $table->foreignId('custodian_user_id')->nullable()->after('kind')->constrained('users')->nullOnDelete();
            $table->text('account_number_encrypted')->nullable()->after('account_number_masked');
            $table->string('pos_default_for', 20)->nullable()->after('account_number_encrypted');
        });

        // D09.03 — opening balance requests awaiting approval (posted to finance_cash_book only once approved).
        Schema::create('finance_opening_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('finance_account_id')->constrained('finance_accounts')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamp('occurred_at');
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->timestamps();
            $table->index(['finance_account_id', 'status']);
        });

        // D09.07, D09.08, D09.09 — cash count / bank statement reconciliation cases and their resolution.
        Schema::create('finance_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('finance_account_id')->constrained('finance_accounts')->restrictOnDelete();
            $table->string('type', 10);
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->bigInteger('book_balance');
            $table->bigInteger('counted_or_statement');
            $table->bigInteger('difference');
            $table->json('payload')->nullable();
            $table->string('note', 255)->nullable();
            $table->string('status', 20);
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution', 20)->nullable();
            $table->string('resolution_note', 255)->nullable();
            $table->foreignId('adjust_voucher_id')->nullable()->constrained('finance_vouchers')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['type', 'status']);
        });

        // D10.01, D10.03 — who owes, which order / document, who approved, which branch.
        Schema::table('business_debts', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('party_name')->constrained('customers')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->after('customer_id')->constrained('orders')->nullOnDelete();
            $table->string('document_ref', 60)->nullable()->after('order_id');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->index(['kind', 'status', 'due_on']);
        });

        // D10.03 — credit limit in VND; null = no credit sales allowed.
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_limit')->nullable();
        });

        // D10.05, BR-04 — reversal link, voucher link, and payments can no longer vanish with their debt.
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->dropForeign(['business_debt_id']);
        });
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->foreign('business_debt_id')->references('id')->on('business_debts')->restrictOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->after('business_debt_id')->unique()->constrained('debt_payments')->restrictOnDelete();
            $table->foreignId('finance_voucher_id')->nullable()->after('reversal_of_id')->constrained('finance_vouchers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('finance_voucher_id');
            $table->dropUnique(['reversal_of_id']);
            $table->dropConstrainedForeignId('reversal_of_id');
            $table->dropForeign(['business_debt_id']);
        });
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->foreign('business_debt_id')->references('id')->on('business_debts')->cascadeOnDelete();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });
        Schema::table('business_debts', function (Blueprint $table) {
            $table->dropIndex(['kind', 'status', 'due_on']);
            foreach (['customer_id', 'order_id', 'approved_by', 'branch_id'] as $foreign) {
                $table->dropConstrainedForeignId($foreign);
            }
            $table->dropColumn(['document_ref', 'approved_at']);
        });
        Schema::dropIfExists('finance_reconciliations');
        Schema::dropIfExists('finance_opening_requests');
        Schema::table('finance_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('custodian_user_id');
            $table->dropColumn(['account_number_encrypted', 'pos_default_for']);
        });
    }
};
